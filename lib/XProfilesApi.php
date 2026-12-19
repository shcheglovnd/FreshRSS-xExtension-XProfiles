<?php

declare(strict_types=1);

/**
 * Reads an X profile's latest original posts the way x.com's own web app does for logged-out visitors, used when
 * the profile page comes without them (since 2026-12-18 X often serves an empty, client-rendered page:
 * `"isSsrDisabled":true`).
 *
 * The web app asks for a guest token, then requests the persisted GraphQL query `UserOriginalsTimeline`, which
 * answers with the same timeline the server-rendered page embedded. Neither an account nor X's
 * `x-client-transaction-id` header is needed. The query ID and the bearer token below are the web app's own; when X
 * replaces the query, the request fails and they must be updated from X's scripts (`abs.twimg.com/x-web/…`).
 *
 * Independent of FreshRSS, so it can be used by the tests.
 */
final class XProfilesApi {
	/** The bearer token of X's web app, the same for every visitor. */
	public const BEARER = 'AAAAAAAAAAAAAAAAAAAAANRILgAAAAAAnNwIzUejRCOuH5E6I8xnZz4puTs%3D1Zv7ttfk8LF81IUq16cHjhLTvJu4FA33AGWWjCpTnA';
	public const GUEST_TOKEN_URL = 'https://api.x.com/1.1/guest/activate.json';
	public const TIMELINE_QUERY = 'Gt9no05_46biS7Yii6fUvQ/UserOriginalsTimeline';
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

	/** @return non-empty-string */
	public static function timelineUrl(string $user, int $count = 20): string {
		$variables = ['screenName' => $user, 'count' => $count, 'cursor' => null, 'sortByMostLiked' => null];
		foreach (self::PROVIDED_VARIABLES as $name => $value) {
			$variables['__relay_internal__pv__' . $name . 'relayprovider'] = $value;
		}
		return 'https://api.x.com/graphql/' . self::TIMELINE_QUERY . '?variables=' . rawurlencode((string)json_encode($variables));
	}

	/**
	 * Request headers of the web app; without a guest token, those for getting one.
	 * @return list<string>
	 */
	public static function headers(string $guestToken = ''): array {
		$headers = [
			'Authorization: Bearer ' . self::BEARER,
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
		string $userAgent = 'Mozilla/5.0 (X11; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0'): array {
		$curl = curl_init($url);
		if ($curl === false) {
			return ['status' => 0, 'body' => '', 'error' => 'curl_init'];
		}
		curl_setopt_array($curl, $curlOptions + [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_ENCODING => '',
			CURLOPT_USERAGENT => $userAgent,
		]);
		curl_setopt($curl, CURLOPT_HTTPHEADER, self::headers($guestToken));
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
}
