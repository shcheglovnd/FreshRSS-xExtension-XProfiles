<?php

declare(strict_types=1);

/**
 * Reads an X profile's latest original posts the way x.com's own web app does for logged-out visitors, used when
 * the profile page comes without them (since 2026-12-18 X often serves an empty, client-rendered page:
 * `"isSsrDisabled":true`).
 *
 * The web app asks for a guest token, then requests the persisted GraphQL query `UserOriginalsTimeline`, which
 * answers with the same timeline the server-rendered page embedded. Neither an account nor X's
 * `x-client-transaction-id` header is needed.
 *
 * The web app's bearer token, the query's ID and the variables it requires are built in; when X replaces them,
 * {@see discover()} reads the current ones from x.com's scripts, as a browser loads them.
 *
 * Independent of FreshRSS, so it can be used by the tests.
 *
 * @phpstan-type WebApp array{bearer:string,queryId:string,variables:list<string>}
 */
final class XProfilesApi {
	/** The bearer token of X's web app, the same for every visitor. */
	public const BEARER = 'AAAAAAAAAAAAAAAAAAAAANRILgAAAAAAnNwIzUejRCOuH5E6I8xnZz4puTs%3D1Zv7ttfk8LF81IUq16cHjhLTvJu4FA33AGWWjCpTnA';
	public const QUERY_ID = 'euyfzbawyBZd7kR4CF-oCw';
	public const OPERATION = 'UserOriginalsTimeline';
	public const GUEST_TOKEN_URL = 'https://api.x.com/1.1/guest/activate.json';
	/** A page of x.com that loads the web app's scripts. */
	public const DISCOVERY_URL = 'https://x.com/';
	public const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0';
	/** The values x.com's web app sends for a logged-out visitor. */
	private const PROVIDED_VARIABLES = [
		'xclientsfeaturesappviewerisloggedin' => false,
		'xclientsfeaturestweetcomponentssupplementaryframeenabled' => false,
		'replydownvoteenabled' => false,
		'xclientsfeaturestweetcomponentspostctapostctafetchenabled' => true,
		'xclientsfeaturestweetcomponentsgrokanalyzepost' => true,
		'xclientsfeaturestranslationgroktranslatedpostenabled' => true,
		'xclientsfeaturestranslationnoteautotranslationenabled' => true,
		'brandpartnerlabelenabled' => false,
		'brandpartnerreviewenabled' => false,
		'xclientsfeaturestweetcomponentsmediavideochaptersfetchenabled' => false,
		'composerv2enabled' => false,
		'xclientsfeaturestweetliveeventpostcontextliveeventpostcontextenabled' => true,
		'xclientsfeaturestweetsportspostcontextenabled' => true,
		'timelineuserbioautotranslation' => true,
	];
	/** Scripts downloaded at once while looking for the query. */
	private const PARALLEL = 16;

	/**
	 * The built-in bearer token, query ID and variable names.
	 * @return WebApp
	 */
	public static function builtIn(): array {
		return ['bearer' => self::BEARER, 'queryId' => self::QUERY_ID, 'variables' => array_keys(self::PROVIDED_VARIABLES)];
	}

	/**
	 * A web app description read back from storage, or null when it is not one.
	 * @return WebApp|null
	 */
	public static function webApp(mixed $data): ?array {
		if (!is_array($data) || !is_string($data['bearer'] ?? null) || !is_string($data['queryId'] ?? null)
			|| !is_array($data['variables'] ?? null) || preg_match('/^[\w%-]{20,300}$/D', $data['bearer']) !== 1
			|| preg_match('/^[\w-]{8,64}$/D', $data['queryId']) !== 1) {
			return null;
		}
		$variables = array_values(array_filter($data['variables'], fn($name) => is_string($name) && preg_match('/^\w{1,200}$/D', $name) === 1));
		return ['bearer' => $data['bearer'], 'queryId' => $data['queryId'], 'variables' => $variables];
	}

	/**
	 * @param WebApp|null $app null for the built-in one
	 * @return non-empty-string
	 */
	public static function timelineUrl(string $user, int $count = 20, ?array $app = null): string {
		$app ??= self::builtIn();
		$variables = ['screenName' => $user, 'count' => $count, 'cursor' => null, 'sortByMostLiked' => null];
		foreach ($app['variables'] as $name) {
			// A variable added by X since this was written: logged-out visitors get the plain variant of most features
			$variables['__relay_internal__pv__' . $name . 'relayprovider'] = self::PROVIDED_VARIABLES[$name] ?? false;
		}
		return 'https://api.x.com/graphql/' . rawurlencode($app['queryId']) . '/' . self::OPERATION
			. '?variables=' . rawurlencode((string)json_encode($variables));
	}

	/**
	 * Request headers of the web app; without a guest token, those for getting one.
	 * @return list<string>
	 */
	public static function headers(string $guestToken = '', string $bearer = self::BEARER): array {
		$headers = [
			'Authorization: Bearer ' . $bearer,
			'Content-Type: application/json',
			'Origin: https://x.com',
			'Referer: https://x.com/',
			'X-Twitter-Active-User: yes',
			'X-Twitter-Client-Language: en',
		];
		if ($guestToken !== '') {
			$headers[] = 'X-Guest-Token: ' . $guestToken;
		}
		return $headers;
	}

	/** The guest token in X's answer to {@see GUEST_TOKEN_URL}, or an empty string. */
	public static function guestToken(string $json): string {
		$data = json_decode($json, true);
		$token = is_array($data) ? ($data['guest_token'] ?? '') : '';
		return is_string($token) && preg_match('/^\d{5,30}$/', $token) === 1 ? $token : '';
	}

	/**
	 * Fetches a URL with the web app's headers.
	 * @param array<int,mixed> $curlOptions extra cURL options (proxy, …)
	 * @return array{status:int,body:string,error:string}
	 */
	public static function request(string $url, string $guestToken, bool $post = false, array $curlOptions = [], int $timeout = 20,
		string $bearer = self::BEARER): array {
		$curl = curl_init($url);
		if ($curl === false) {
			return ['status' => 0, 'body' => '', 'error' => 'curl_init'];
		}
		curl_setopt_array($curl, self::curlOptions($curlOptions, $timeout));
		curl_setopt($curl, CURLOPT_HTTPHEADER, self::headers($guestToken, $bearer));
		if ($post) {
			curl_setopt($curl, CURLOPT_POST, true);
			curl_setopt($curl, CURLOPT_POSTFIELDS, '');
		}
		$body = curl_exec($curl);
		$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		$error = curl_error($curl);
		curl_close($curl);
		return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error];
	}

	/**
	 * Reads the web app's current bearer token, query ID and variables from x.com's scripts, the way a browser loads
	 * them: x.com's page, its entry script, the scripts that one imports and, until the query turns up, the chunks
	 * loaded with profile pages first and then the others (some 30 MB if all of them must be read).
	 * @param array<int,mixed> $curlOptions
	 * @return WebApp|null null when they cannot be found
	 */
	public static function discover(array $curlOptions = [], int $timeout = 20): ?array {
		$page = self::fetchMany([self::DISCOVERY_URL], $curlOptions, $timeout)[self::DISCOVERY_URL] ?? '';
		$bearer = '';
		$query = null;
		$chunks = [];
		$seen = [];
		$scripts = self::scriptUrls($page);
		for ($depth = 0; $depth < 2 && $scripts !== []; $depth++) {
			$next = [];
			foreach (self::fetchMany($scripts, $curlOptions, $timeout) as $url => $js) {
				$seen[$url] = true;
				$bearer = $bearer !== '' ? $bearer : self::bearer($js);
				$query ??= self::query($js);
				$chunks = array_merge($chunks, self::chunks($js, $url));
				$next = array_merge($next, self::imports($js, $url));
			}
			$scripts = array_values(array_unique(array_filter($next, fn($url) => !isset($seen[$url]))));
		}
		if ($bearer === '') {
			return null;
		}
		$chunks = array_values(array_unique(array_filter($chunks, fn($url) => !isset($seen[$url]))));
		for ($i = 0; $query === null && $i < count($chunks); $i += self::PARALLEL) {
			foreach (self::fetchMany(array_slice($chunks, $i, self::PARALLEL), $curlOptions, $timeout) as $js) {
				$query ??= self::query($js);
			}
		}
		return $query === null ? null : ['bearer' => $bearer] + $query;
	}

	/**
	 * Scripts of x.com's web app that a page of x.com loads.
	 * @return list<string>
	 */
	public static function scriptUrls(string $html): array {
		preg_match_all('#https://abs\.twimg\.com/[\w./-]+\.js\b#', $html, $matches);
		return array_values(array_unique($matches[0]));
	}

	/**
	 * Scripts a script imports by relative path, as absolute URLs.
	 * @return list<string>
	 */
	public static function imports(string $js, string $url): array {
		$directory = substr($url, 0, (int)strrpos($url, '/') + 1);
		preg_match_all('#["\'`]\./([\w/-]+(?:\.[\w-]+)*\.js)["\'`]#', $js, $matches);
		return array_values(array_unique(array_map(fn($path) => $directory . $path, $matches[1])));
	}

	/**
	 * The chunks a script lists for later loading (Vite's `__vite__mapDeps`), as absolute URLs: first those loaded with
	 * profile pages, which hold the timeline query, then the others.
	 * @return list<string>
	 */
	public static function chunks(string $js, string $url): array {
		if (preg_match('/__vite__mapDeps=\(i,m=__vite__mapDeps,d=\(m\.f\|\|\(m\.f=\[([^\]]*)\]/', $js, $list) !== 1) {
			return [];
		}
		$directory = substr($url, 0, (int)strrpos($url, '/') + 1);
		preg_match_all('#["\'`](?:[\w-]+/)*([\w-]+\.js)["\'`]#', $list[1], $names);
		$names = $names[1];
		$first = [];
		preg_match_all('/__vite__mapDeps\(\[([\d,]+)\]\)/', $js, $calls, PREG_OFFSET_CAPTURE);
		foreach ($calls[1] as [$indexes, $offset]) {
			if (preg_match('/[`"\']profile[`"\']/', substr($js, max(0, $offset - 400), min(400, $offset))) === 1) {
				foreach (explode(',', $indexes) as $index) {
					if (isset($names[(int)$index])) {
						$first[] = $names[(int)$index];
					}
				}
			}
		}
		return array_values(array_unique(array_map(fn($name) => $directory . $name, array_merge($first, $names))));
	}

	/** The web app's bearer token in a script, or an empty string. */
	public static function bearer(string $js): string {
		return preg_match('/Bearer (AAAAAAAAAAAAAAAAAAAAA[A-Za-z0-9%]{40,200})/', $js, $match) === 1 ? $match[1] : '';
	}

	/**
	 * The ID of the timeline query and the variables it requires, in the script that defines it (a compiled Relay
	 * artifact: `params:{id:…,metadata:{},name:UserOriginalsTimeline,…,providedVariables:{…}}`), or null.
	 * @return array{queryId:string,variables:list<string>}|null
	 */
	public static function query(string $js): ?array {
		$quote = '[`"\']';
		if (preg_match('/params:\{id:' . $quote . '([\w-]{8,64})' . $quote . ',metadata:\{[^{}]*\},name:' . $quote . self::OPERATION . $quote
			. '((?:[^{}]|\{[^{}]*\})*)\}/', $js, $match) !== 1) {
			return null;
		}
		preg_match('/providedVariables:\{([^{}]*)\}/', $match[2], $provided);
		preg_match_all('/__relay_internal__pv__(\w+?)relayprovider/', $provided[1] ?? '', $variables);
		return ['queryId' => $match[1], 'variables' => array_values(array_unique($variables[1]))];
	}

	/**
	 * Downloads URLs at once, without the web app's headers.
	 * @param list<string> $urls
	 * @param array<int,mixed> $curlOptions
	 * @return array<string,string> the bodies of those that answered 200, by URL
	 */
	public static function fetchMany(array $urls, array $curlOptions = [], int $timeout = 20): array {
		$multi = curl_multi_init();
		$handles = [];
		foreach ($urls as $url) {
			$curl = curl_init($url);
			if ($curl === false) {
				continue;
			}
			curl_setopt_array($curl, self::curlOptions($curlOptions, $timeout));
			curl_multi_add_handle($multi, $curl);
			$handles[$url] = $curl;
		}
		do {
			$status = curl_multi_exec($multi, $running);
			if ($running > 0) {
				curl_multi_select($multi, 1.0);
			}
		} while ($running > 0 && $status === CURLM_OK);
		$bodies = [];
		foreach ($handles as $url => $curl) {
			$body = curl_multi_getcontent($curl);
			if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 && is_string($body) && $body !== '') {
				$bodies[$url] = $body;
			}
			curl_multi_remove_handle($multi, $curl);
			curl_close($curl);
		}
		curl_multi_close($multi);
		return $bodies;
	}

	/**
	 * @param array<int,mixed> $curlOptions
	 * @return array<int,mixed>
	 */
	private static function curlOptions(array $curlOptions, int $timeout): array {
		return $curlOptions + [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_ENCODING => '',
			CURLOPT_USERAGENT => self::USER_AGENT,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		];
	}
}
