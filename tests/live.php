<?php

declare(strict_types=1);

/** Daily live check, raw capture, and offline replay. */

ini_set('pcre.backtrack_limit', '10000');
libxml_use_internal_errors(true);

/** Check that a page produces usable posts, rather than merely parsing without an exception. */
function validateFeed(string $html, string $profile, ?string $diagnostics, string $prefix, string $apiJson = ''): int {
	// The page, or else X's web API, as the extension reads them
	$data = XProfilesPage::parse($html, $profile) ?? ($apiJson !== '' ? XProfilesPage::parseApi($apiJson, $profile) : null);
	if ($data === null) {
		throw new RuntimeException('No embedded timeline found; X may have changed the page or blocked the request');
	}
	if ($data['posts'] === []) {
		throw new RuntimeException('Timeline parsed but contains no usable posts');
	}
	foreach ($data['posts'] as $post) {
		if (preg_match('#^https://x\\.com/' . preg_quote($profile, '#') . '/status/\\d+$#i', $post['link']) !== 1
			|| $post['title'] === '' || $post['author'] === '' || $post['html'] === '') {
			throw new RuntimeException('A post has missing content, author, title, or an unexpected URL');
		}
		if ($post['date'] <= 0 || $post['date'] > time() + 86400) {
			throw new RuntimeException('A post has a missing or invalid publication date');
		}
	}
	$rss = XProfilesRss::build($data);
	if ($diagnostics !== null) {
		file_put_contents($diagnostics . '/' . $prefix . '.rss', $rss);
	}
	$xml = new DOMDocument();
	if (!$xml->loadXML($rss, LIBXML_NONET) || $xml->getElementsByTagName('item')->length !== count($data['posts'])) {
		throw new RuntimeException('Generated RSS is invalid or lost posts');
	}
	libxml_clear_errors();
	return count($data['posts']);
}

$args = array_slice($argv, 1);
$captureOnly = ($args[0] ?? '') === '--capture';
$captures = null;
$savedPage = null;
if ($captureOnly) {
	array_shift($args);
} elseif (($args[0] ?? '') === '--captures') {
	if (count($args) !== 2 || !is_dir($args[1])) {
		fwrite(STDERR, "usage: php tests/live.php --captures <directory>\n");
		exit(2);
	}
	$captures = $args[1];
	$args = [];
} elseif (($args[0] ?? '') === '--file') {
	if (count($args) !== 3 || !is_file($args[1])) {
		fwrite(STDERR, "usage: php tests/live.php --file <saved-page.html> <profile>\n");
		exit(2);
	}
	$savedPage = $args[1];
	$args = [$args[2]];
}
if (!$captureOnly) {
	require dirname(__DIR__) . '/lib/XProfilesPage.php';
	require dirname(__DIR__) . '/lib/XProfilesRss.php';
}
require dirname(__DIR__) . '/lib/XProfilesApi.php';
$profiles = array_values(array_unique($args === [] ? ['deepseek_ai', 'Meta'] : $args));
foreach ($profiles as $profile) {
	$pattern = $captureOnly ? '[A-Za-z0-9_]{1,15}' : XProfilesPage::USER_PATTERN;
	if (preg_match('/^' . $pattern . '$/D', $profile) !== 1) {
		fwrite(STDERR, "Invalid profile name\n");
		exit(2);
	}
}
$directory = getenv('XPROFILES_DIAGNOSTICS_DIR');
$diagnostics = is_string($directory) && $directory !== '' ? $directory : null;
if ($captureOnly && $diagnostics === null) {
	fwrite(STDERR, "Set XPROFILES_DIAGNOSTICS_DIR to save captured responses\n");
	exit(2);
}
if ($diagnostics !== null && !is_dir($diagnostics) && !mkdir($diagnostics, 0775, true)) {
	fwrite(STDERR, "Cannot create diagnostics directory\n");
	exit(2);
}

$failed = false;
$summary = "## Live X profile checks\n\n| Profile | Result |\n| --- | --- |\n";
// Like the extension when X rejects the query: read the web app's current query from x.com's scripts
$app = null;
if ($savedPage === null && $captures === null) {
	$app = XProfilesApi::discover();
	if ($app === null) {
		$failed = true;
		$message = 'Could not read the web app\'s bearer token and timeline query from x.com\'s scripts';
		fwrite(STDERR, $message . "\n");
		$summary .= "| x.com scripts | Failed: $message |\n";
		if (getenv('GITHUB_ACTIONS') === 'true') {
			echo '::error title=X web app discovery failed::' . $message . "\n";
		}
	} else {
		$builtIn = XProfilesApi::builtIn();
		echo 'x.com scripts: query ' . $app['queryId'] . ($app['queryId'] === $builtIn['queryId'] ? ' (built in)' : ' (built in: ' . $builtIn['queryId'] . ')')
			. ', ' . count($app['variables']) . ' variables' . ($app['variables'] === $builtIn['variables'] ? '' : ' (changed)')
			. ', bearer token ' . ($app['bearer'] === $builtIn['bearer'] ? 'unchanged' : 'changed') . "\n";
		$summary .= '| x.com scripts | Query ' . $app['queryId'] . ($app === $builtIn ? ', as built in' : ', differs from the built-in one') . " |\n";
	}
}
foreach ($profiles as $profile) {
	$url = 'https://x.com/' . $profile;
	$attempts = $savedPage === null && $captures === null ? 3 : 1;
	for ($attempt = 1; $attempt <= $attempts; $attempt++) {
		try {
			$prefix = $profile . '-attempt-' . $attempt;
			$apiJson = '';
			if ($savedPage !== null) {
				$html = (string)file_get_contents($savedPage);
			} elseif ($captures !== null) {
				$html = '';
				foreach (array_reverse(glob($captures . '/' . $profile . '-attempt-*.json') ?: []) as $metadata) {
					$info = json_decode((string)file_get_contents($metadata), true);
					if (($info['status'] ?? 0) === 200) {
						$html = (string)file_get_contents(substr($metadata, 0, -5) . '.html');
						$apiFile = substr($metadata, 0, -5) . '.api.json';
						$apiJson = is_file($apiFile) ? (string)file_get_contents($apiFile) : '';
						break;
					}
				}
				if ($html === '') {
					throw new RuntimeException('No successful HTTP capture for this profile');
				}
			} else {
				$curl = curl_init($url);
				curl_setopt_array($curl, [
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_FOLLOWLOCATION => true,
					CURLOPT_MAXREDIRS => 3,
					CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
					CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
					CURLOPT_CONNECTTIMEOUT => 10,
					CURLOPT_TIMEOUT => 30,
					CURLOPT_ENCODING => '',
					CURLOPT_USERAGENT => 'FreshRSS/1.30.0 (Linux; https://freshrss.org)',
					CURLOPT_HTTPHEADER => ['Accept: application/json,application/feed+json,application/javascript;q=0.9,text/javascript;q=0.8,*/*;q=0.7'],
				]);
				$body = curl_exec($curl);
				$error = curl_error($curl);
				$info = curl_getinfo($curl);
				curl_close($curl);
				$html = is_string($body) ? $body : '';
				if ($diagnostics !== null) {
					file_put_contents($diagnostics . '/' . $prefix . '.html', $html);
					file_put_contents($diagnostics . '/' . $prefix . '.json', json_encode([
						'checked_at' => gmdate(DATE_ATOM), 'url' => $url,
						'status' => $info['http_code'], 'effective_url' => $info['url'],
						'content_type' => $info['content_type'], 'bytes' => strlen($html), 'curl_error' => $error,
					], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
				}
				if ($body === false || $info['http_code'] !== 200 || $html === '') {
					throw new RuntimeException('Fetch failed: HTTP ' . $info['http_code'] . ($error !== '' ? ', ' . $error : ''));
				}
			}
			// Like the extension: when the page comes without posts, read them from X's web API
			if ($savedPage === null && $captures === null && !str_contains($html, 'tweet_results')) {
				$bearer = ($app ?? XProfilesApi::builtIn())['bearer'];
				$token = XProfilesApi::guestToken(XProfilesApi::request(XProfilesApi::GUEST_TOKEN_URL, '', true, [], 20, $bearer)['body']);
				$api = $token === '' ? null : XProfilesApi::request(XProfilesApi::timelineUrl($profile, 20, $app), $token, false, [], 20, $bearer);
				$apiJson = $api !== null && $api['status'] === 200 ? $api['body'] : '';
				if ($diagnostics !== null && $api !== null) {
					file_put_contents($diagnostics . '/' . $prefix . '.api.json', $api['body']);
				}
				if ($apiJson === '') {
					throw new RuntimeException('No posts in the page, and X\'s web API failed: '
						. ($token === '' ? 'no guest token' : 'HTTP ' . ($api['status'] ?? 0)));
				}
			}
			if ($captureOnly) {
				if (stripos($html, '/' . $profile . '/status/') === false && !str_contains($html, 'tweet_results')
					&& !str_contains($apiJson, 'tweet_results')) {
					throw new RuntimeException('The fetched page contains no timeline or post links');
				}
				echo "Captured @$profile: " . strlen($html) . ' bytes' . ($apiJson !== '' ? ', web API ' . strlen($apiJson) . ' bytes' : '') . "\n";
				$summary .= "| [@$profile]($url) | Captured |\n";
				break;
			}
			$count = validateFeed($html, $profile, $diagnostics, $prefix, $apiJson);
			echo "PASS @$profile: $count posts, valid dates and RSS\n";
			$summary .= "| [@$profile]($url) | Passed: $count posts |\n";
			break;
		} catch (Throwable $error) {
			$message = $error->getMessage();
			fwrite(STDERR, "@$profile attempt $attempt/$attempts: $message\n");
			if ($attempt < $attempts) {
				sleep(10 * $attempt);
				continue;
			}
			$failed = true;
			$summary .= "| [@$profile]($url) | Failed: " . str_replace(["\r", "\n", '|'], [' ', ' ', '\\|'], $message) . " |\n";
			if (getenv('GITHUB_ACTIONS') === 'true') {
				echo '::error title=X profile check failed::@' . $profile . ': '
					. str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message) . "\n";
			}
		}
	}
}
$summaryPath = getenv('GITHUB_STEP_SUMMARY');
if (is_string($summaryPath) && $summaryPath !== '') {
	file_put_contents($summaryPath, $summary, FILE_APPEND);
}
exit($failed ? 1 : 0);
