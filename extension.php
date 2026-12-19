<?php

declare(strict_types=1);

/**
 * Follow X (Twitter) profiles in FreshRSS without Nitter, RSS-Bridge or an X account.
 *
 * A profile is subscribed to as https://x.com/<user>. X renders that page for logged-out visitors
 * with the latest original posts embedded; whenever FreshRSS loads such a feed, this extension
 * downloads the page, reads those posts ({@see XProfilesPage}) and hands SimplePie a ready RSS
 * document ({@see XProfilesRss}). When the page comes without them, the posts are read from X's web API
 * the way x.com's own app does for logged-out visitors ({@see XProfilesApi}).
 */
final class XProfilesExtension extends Minz_Extension {
	/** Refresh intervals offered for new profiles, in minutes; 0 keeps the FreshRSS default. */
	public const TTL_CHOICES = [0, 15, 30, 60, 120, 240, 480, 1440];
	private const TTL_DEFAULT_MINUTES = 60;

	/** A guest token is reused for this long, in seconds, like the web app does within a visit. */
	private const GUEST_TOKEN_LIFETIME = 3 * 3600;
	private const GUEST_TOKEN_FILE = 'guest-token.json';
	/** The web app's bearer token, query ID and variables last read from x.com's scripts. */
	private const WEB_APP_FILE = 'web-app.json';
	/** x.com's scripts are read again at most this often, in seconds, when X rejects the query. */
	private const DISCOVERY_INTERVAL = 3600;

	/** First path segments on x.com that are not profiles. */
	private const RESERVED = ['about', 'account', 'bookmarks', 'communities', 'compose', 'download', 'explore', 'grok', 'hashtag', 'home',
		'i', 'intent', 'jobs', 'lists', 'login', 'logout', 'messages', 'notifications', 'premium', 'privacy', 'rules', 'search', 'settings',
		'share', 'signup', 'topics', 'tos', 'verified'];

	#[\Override]
	public function init(): void {
		parent::init();
		require_once __DIR__ . '/lib/XProfilesPage.php';
		require_once __DIR__ . '/lib/XProfilesRss.php';
		require_once __DIR__ . '/lib/XProfilesApi.php';
		$this->registerTranslates();
		// Hook names as strings rather than Minz_HookType, to stay compatible with FreshRSS 1.28
		$this->registerHook('check_url_before_add', [$this, 'checkUrlBeforeAdd']);
		$this->registerHook('feed_before_insert', [$this, 'feedBeforeInsert']);
		$this->registerHook('simplepie_before_init', [$this, 'simplepieBeforeInit']);
	}

	/**
	 * “Add a feed” accepts https://x.com/<user>, twitter.com/<user>, a link to one of their posts, @<user>,
	 * or a Nitter / xcancel URL; all become https://x.com/<user>.
	 */
	public function checkUrlBeforeAdd(string $url): string {
		$user = $this->userFromUrl($url, allowHandle: true);
		return $user === null ? $url : XProfilesPage::profileUrl($user);
	}

	/** New profiles get the refresh interval chosen in this extension’s settings. */
	public function feedBeforeInsert(FreshRSS_Feed $feed): FreshRSS_Feed {
		if ($this->userFromUrl($this->plainUrl($feed)) !== null && $feed->ttl() === FreshRSS_Feed::TTL_DEFAULT) {
			$minutes = $this->ttlMinutes();
			if ($minutes > 0) {
				$feed->_ttl($minutes * 60);
			}
		}
		return $feed;
	}

	/**
	 * Before SimplePie fetches an X profile, give it the RSS built from the profile page.
	 * @throws FreshRSS_Feed_Exception when the page cannot be loaded or has no timeline
	 */
	public function simplepieBeforeInit(FreshRSS_SimplePieCustom $simplePie, FreshRSS_Feed $feed): void {
		if (!in_array($feed->kind(), [FreshRSS_Feed::KIND_RSS, FreshRSS_Feed::KIND_RSS_FORCED], true)) {
			return;
		}
		$url = $this->plainUrl($feed);
		$user = $this->userFromUrl($url);
		if ($user === null) {
			return;
		}

		$profileUrl = XProfilesPage::profileUrl($user);
		// As `json` rather than `html`: FreshRSS would re-serialise an HTML page through DOMDocument, which turns the
		// non-ASCII characters of the posts embedded in it into HTML entities (’ into &rsquo;). X serves the same page.
		$response = FreshRSS_http_Util::httpGet($profileUrl, $feed->cacheFilename($profileUrl), 'json', $feed->attributes(), $feed->curlOptions());
		$body = $response['body'];
		if ($response['fail'] || $body === '') {
			// `status` and `error` are only returned since FreshRSS 1.29
			$status = $response['status'] ?? 0;
			$status = is_int($status) ? abs($status) : 0;
			$error = $response['error'] ?? '';
			throw new FreshRSS_Feed_Exception(_t('ext.x_profiles.error.fetch', $profileUrl,
				$status > 0 ? 'HTTP ' . $status : (is_string($error) && $error !== '' ? $error : '?')), $status);
		}
		$data = XProfilesPage::parse($body, $user, $this->labels()) ?? $this->readApi($user, $feed);
		if ($data === null) {
			// Do not let FreshRSS’s cache serve this page again at the next refresh
			$cache = $feed->cacheFilename($profileUrl);
			if (is_file($cache)) {
				unlink($cache);
			}
			throw new FreshRSS_Feed_Exception(_t('ext.x_profiles.error.no_timeline', $user, $profileUrl));
		}

		// With a Content-Type rather than force_feed(true), which would make SimplePie cache the feed under another name
		// than the one FreshRSS reads the time of the last refresh from
		$response = (new \SimplePie\HTTP\RawTextResponse(XProfilesRss::build($data), $url))->with_header('content-type', 'application/rss+xml; charset=UTF-8');
		$file = \SimplePie\File::fromResponse($response);
		$simplePie->set_file($file);
	}

	/**
	 * The posts of a profile from X's web API, or null when it has none to show.
	 * @return array{title:string,description:string,image:string,link:string,
	 *   posts:list<array{link:string,title:string,author:string,date:int,html:string,image:string}>}|null
	 * @throws FreshRSS_Feed_Exception when X does not answer
	 */
	private function readApi(string $user, FreshRSS_Feed $feed): ?array {
		$curlOptions = $feed->curlOptions() + FreshRSS_Context::systemConf()->curl_options;
		$timeout = $feed->attributeInt('timeout') ?: 20;
		$app = $this->webApp(false, $curlOptions, $timeout) ?? XProfilesApi::builtIn();
		$renewToken = false;
		$rediscovered = false;
		while (true) {
			$token = $this->guestToken($renewToken, $app['bearer'], $curlOptions, $timeout);
			$url = XProfilesApi::timelineUrl($user, 20, $app);
			$response = $token === '' ? ['status' => 0, 'body' => '', 'error' => 'no guest token']
				: XProfilesApi::request($url, $token, false, $curlOptions, $timeout, $app['bearer']);
			$status = $response['status'];
			if ($status === 200) {
				break;
			}
			// An expired or overused guest token: a new one is tried once
			if (!$renewToken && in_array($status, [401, 403, 429], true)) {
				$renewToken = true;
				continue;
			}
			// X has replaced the query (404 Query not found), its variables (422) or the bearer token (no guest token):
			// the current ones are read from x.com's scripts
			if (!$rediscovered && ($token === '' || in_array($status, [400, 401, 403, 404, 422], true))) {
				$rediscovered = true;
				$found = $this->webApp(true, $curlOptions, $timeout);
				if ($found !== null && $found !== $app) {
					$app = $found;
					$renewToken = true;
					continue;
				}
			}
			throw new FreshRSS_Feed_Exception(_t('ext.x_profiles.error.fetch', $token === '' ? XProfilesApi::GUEST_TOKEN_URL : $url,
				$status > 0 ? 'HTTP ' . $status : ($response['error'] !== '' ? $response['error'] : '?')), $status);
		}
		return XProfilesPage::parseApi($response['body'], $user, $this->labels());
	}

	/**
	 * The web app's bearer token, query ID and variables: those last read from x.com's scripts, otherwise the built-in
	 * ones; with $rediscover, those read from x.com's scripts now, or null when they cannot be read or were just read.
	 * @param array<int,mixed> $curlOptions
	 * @return array{bearer:string,queryId:string,variables:list<string>}|null
	 */
	private function webApp(bool $rediscover, array $curlOptions, int $timeout): ?array {
		$file = $this->getExtensionUserPath() . '/' . self::WEB_APP_FILE;
		$saved = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
		$saved = is_array($saved) ? $saved : [];
		$app = XProfilesApi::webApp($saved['app'] ?? null);
		if (!$rediscover) {
			return $app;
		}
		$checked = $saved['checked'] ?? 0;
		if (is_int($checked) && time() - $checked < self::DISCOVERY_INTERVAL) {
			// Read recently: when it was found then, it is already in use
			return null;
		}
		$found = XProfilesApi::discover($curlOptions, $timeout);
		if (!is_dir(dirname($file))) {
			@mkdir(dirname($file), 0770, true);
		}
		@file_put_contents($file, json_encode(['app' => $found ?? $app, 'checked' => time()]), LOCK_EX);
		if ($found === null) {
			Minz_Log::warning('X Profiles: could not read the web app’s query from x.com’s scripts');
		} elseif ($found !== $app) {
			Minz_Log::notice('X Profiles: X’s web app now uses query ' . $found['queryId']);
		}
		return $found;
	}

	/**
	 * A guest token for X's web API: the one saved in this user's extension data while it is fresh, otherwise a new one.
	 * @param array<int,mixed> $curlOptions
	 */
	private function guestToken(bool $renew, string $bearer, array $curlOptions, int $timeout): string {
		$file = $this->getExtensionUserPath() . '/' . self::GUEST_TOKEN_FILE;
		$saved = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
		// A token belongs to the bearer token it was got with
		$key = substr(hash('sha256', $bearer), 0, 16);
		if (!$renew && is_array($saved) && is_string($saved['token'] ?? null) && is_int($saved['time'] ?? null)
			&& ($saved['bearer'] ?? $key) === $key && time() - $saved['time'] < self::GUEST_TOKEN_LIFETIME) {
			return $saved['token'];
		}
		$response = XProfilesApi::request(XProfilesApi::GUEST_TOKEN_URL, '', true, $curlOptions, $timeout, $bearer);
		$token = XProfilesApi::guestToken($response['body']);
		if ($token !== '') {
			if (!is_dir(dirname($file))) {
				@mkdir(dirname($file), 0770, true);
			}
			@file_put_contents($file, json_encode(['token' => $token, 'time' => time(), 'bearer' => $key]), LOCK_EX);
		}
		return $token;
	}

	/**
	 * The X username a URL points at, or null.
	 * @param bool $allowHandle also accept a bare `@user`
	 * @param bool|null $mirrors also recognise Nitter / xcancel URLs (null: per the user’s setting)
	 */
	public function userFromUrl(string $url, bool $allowHandle = false, ?bool $mirrors = null): ?string {
		$url = trim($url);
		$name = XProfilesPage::USER_PATTERN;
		$tail = '(?:/(?:status/\d+[^?\#]*|with_replies|media|highlights)(?:/rss)?|/rss)?/?(?:[?\#].*)?$';
		if ($allowHandle && preg_match('/^@(' . $name . ')$/', $url, $matches) === 1) {
			return $matches[1];
		}
		if (preg_match('#^(?:https?://)?(?:www\.|mobile\.)?(?:x|twitter)\.com/(' . $name . ')' . $tail . '#i', $url, $matches) !== 1
			&& (!($mirrors ?? $this->mirrorsEnabled())
				|| preg_match('#^https?://(?:[^/?\#]*nitter[^/?\#]*|xcancel\.com|twiiit\.com)/(' . $name . ')' . $tail . '#i', $url, $matches) !== 1)) {
			return null;
		}
		return in_array(strtolower($matches[1]), self::RESERVED, true) ? null : $matches[1];
	}

	/**
	 * Points this user’s existing X feeds at https://x.com/<user> and hands them to this extension:
	 * Nitter / xcancel subscriptions and other forms of X profile URLs. Names, categories and articles are kept.
	 * @return int number of feeds changed
	 */
	public function convertFeeds(bool $dryRun = false): int {
		$dao = FreshRSS_Factory::createFeedDao();
		$changed = 0;
		foreach ($dao->listFeeds() as $feed) {
			$user = $this->userFromUrl($this->plainUrl($feed), mirrors: true);
			if ($user === null) {
				continue;
			}
			$values = [];
			$profileUrl = XProfilesPage::profileUrl($user);
			if ($this->plainUrl($feed) !== $profileUrl && $dao->searchByUrl($profileUrl) === null) {
				$values['url'] = $profileUrl;
			}
			if (!in_array($feed->kind(), [FreshRSS_Feed::KIND_RSS, FreshRSS_Feed::KIND_RSS_FORCED], true)) {
				$values['kind'] = FreshRSS_Feed::KIND_RSS;
			}
			if ($feed->website() !== $profileUrl) {
				$values['website'] = $profileUrl;
			}
			if ($values !== [] && ($dryRun || $dao->updateFeed($feed->id(), $values))) {
				$changed++;
			}
		}
		return $changed;
	}

	#[\Override]
	public function handleConfigureAction(): void {
		$this->registerTranslates();
		if (!Minz_Request::isPost()) {
			return;
		}
		$minutes = Minz_Request::paramInt('ttl_minutes');
		$this->setUserConfiguration([
			'ttl_minutes' => in_array($minutes, self::TTL_CHOICES, true) ? $minutes : self::TTL_DEFAULT_MINUTES,
			'mirrors' => Minz_Request::paramBoolean('mirrors'),
		]);
		if (Minz_Request::paramString('x_action') === 'convert') {
			$changed = $this->convertFeeds();
			Minz_Request::good(_t('ext.x_profiles.convert.done', $changed),
				['c' => 'extension', 'a' => 'configure', 'params' => ['e' => $this->getName()]]);
		}
	}

	// getUserConfigurationValue() rather than the typed getters, which need FreshRSS 1.29
	public function ttlMinutes(): int {
		$minutes = $this->getUserConfigurationValue('ttl_minutes');
		return is_int($minutes) ? $minutes : self::TTL_DEFAULT_MINUTES;
	}

	public function mirrorsEnabled(): bool {
		$enabled = $this->getUserConfigurationValue('mirrors');
		return is_bool($enabled) ? $enabled : true;
	}

	/** @return array<string,string> labels for generated content, in the user’s language */
	private function labels(): array {
		$labels = [];
		foreach (array_keys(XProfilesPage::LABELS) as $key) {
			$labels[$key] = _t('ext.x_profiles.label.' . $key);
		}
		return $labels;
	}

	private function plainUrl(FreshRSS_Feed $feed): string {
		return htmlspecialchars_decode($feed->url(), ENT_QUOTES);
	}
}
