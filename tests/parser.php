<?php

declare(strict_types=1);

require dirname(__DIR__) . '/lib/XProfilesPage.php';
require dirname(__DIR__) . '/lib/XProfilesRss.php';
require dirname(__DIR__) . '/lib/XProfilesApi.php';

// Match FreshRSS's PCRE limit. Script bodies can be much larger than this.
ini_set('pcre.backtrack_limit', '10000');

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/** A profile page with configurable stream message and result kinds. */
function page(mixed $value, int|string $kind = 1, int|string $resultKind = 'Result.Ok'): string {
	$encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG);
	return '<script>unrelated()</script><script>($R=>$R[19].next($R[21]={kind:' . json_encode($kind, JSON_THROW_ON_ERROR) . ','
		. 'requestId:1,key:"wxqk{\\"count\\":20,\\"screenName\\":\\"example\\"}",'
		. 'result:$R[22]={kind:' . json_encode($resultKind, JSON_THROW_ON_ERROR) . ',value:'
		. $encoded . '}}))($R["tsr"]);document.currentScript.remove()</script>';
}

$author = ['core' => ['name' => 'Example', 'screen_name' => 'example'],
	'avatar' => ['image_url' => 'https://pbs.twimg.com/example_normal.jpg']];
$tweet = ['__typename' => 'Tweet', 'rest_id' => '1234567890123456789',
	'core' => ['user_results' => ['result' => $author]],
	'details' => ['created_at_ms' => 1792226154000, 'full_text' => "We’re testing 🚀\n你好 <script>alert(1)</script> & \"quotes\""],
	'media_entities2' => [['type' => 'photo', 'media_url_https' => 'https://pbs.twimg.com/photo.jpg']]];
$entry = ['content' => ['content' => ['tweet_results' => ['result' => $tweet]]]];
$payload = ['data' => ['user_result_by_screen_name' => ['result' => ['profile_user_originals_timeline' => ['timeline' => [
	'instructions' => [
		['__typename' => 'TimelineAddEntries', 'entries' => [$entry]],
		['__typename' => 'TimelinePinEntry', 'entry' => $entry],
	],
]]]]]];
// Also exercise a large script body, without keeping scraped personal data as a fixture.
$payload['padding'] = str_repeat('x', 20000);

$object = XProfilesPage::parse(page($payload), 'example');
check($object !== null, 'Original object transport must still parse');
check(count($object['posts']) === 1, 'Pinned posts must be deduplicated');
check($object['title'] === 'Example (@example)', 'Feed title must use the profile author');
check($object['image'] === 'https://pbs.twimg.com/example_400x400.jpg', 'Profile image must be preserved');
$post = $object['posts'][0];
check($post['date'] === 1792226154, 'Post date must be preserved');
check(str_contains($post['html'], 'We’re testing 🚀'), 'Unicode text must survive decoding');
check(str_contains($post['html'], '你好 &lt;script&gt;'), 'Post HTML must be escaped');
check(str_contains($post['html'], 'https://pbs.twimg.com/photo.jpg?name=large'), 'Photos must be preserved');

$json = XProfilesPage::parse(page(json_encode($payload, JSON_THROW_ON_ERROR)), 'example');
check($json === $object, 'JSON-string transport must produce the same feed as object transport');
$numericResult = XProfilesPage::parse(page(json_encode($payload, JSON_THROW_ON_ERROR), resultKind: 0), 'example');
check($numericResult === $object, 'Numeric success kind must produce the same feed as Result.Ok');
$item = ['content' => ['__typename' => 'TimelineTimelineItem', 'itemContent' => $entry['content']['content']]];
$currentPayload = $payload;
$currentPayload['data']['user_result_by_screen_name']['result']['profile_user_originals_timeline']['timeline']['instructions'] = [
	['__typename' => 'TimelineAddEntries', 'entries' => [$item]],
	['__typename' => 'TimelinePinEntry', 'entry' => $item],
];
$current = XProfilesPage::parse(page(json_encode($currentPayload, JSON_THROW_ON_ERROR), resultKind: 0), 'example');
check($current === $object, 'Posts in itemContent must produce the same feed as the former content field');
$named = XProfilesPage::parse(page(json_encode($payload, JSON_THROW_ON_ERROR), 'GraphQLRequestStream.Completed'), 'example');
check($named === $object, 'The former message kind must still parse');
// Literal Unicode, quotes, newlines and backslashes pass through two encoding layers.
$unicode = XProfilesPage::parse(page(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'example');
check($unicode === $object, 'Literal Unicode in JSON transport must survive decoding');

$xml = new DOMDocument();
check($xml->loadXML(XProfilesRss::build($json), LIBXML_NONET), 'Generated RSS must be valid XML');
check($xml->getElementsByTagName('item')->length === 1, 'RSS must contain the decoded post');
check(XProfilesPage::parse(page('{broken JSON'), 'example') === null, 'Malformed JSON must fail cleanly');
check(XProfilesPage::parse(page($payload, resultKind: 1), 'example') === null, 'Unknown result kinds must not produce a feed');
check(XProfilesPage::parse(page('{"data":null}'), 'example') === null, 'Missing timeline must fail cleanly');
check(XProfilesPage::parse(page('null'), 'example') === null, 'Scalar JSON must fail cleanly');
check(XProfilesPage::parse(page('"{}"'), 'example') === null, 'Nested strings must not be decoded recursively');
check(XProfilesPage::parse('<html>Log in</html>', 'example') === null, 'Login pages must fail cleanly');

// X's web API answers with the same timeline, as plain JSON
check(XProfilesPage::parseApi(json_encode($currentPayload, JSON_THROW_ON_ERROR), 'example') === $object,
	'The web API timeline must produce the same feed as the embedded one');
check(XProfilesPage::parseApi('{"data":{"user_result_by_screen_name":{"result":{"__typename":"User","id":"VXNlcjox"}}}}', 'example') === null,
	'A web API answer without a timeline must fail cleanly');
check(XProfilesPage::parseApi('{broken', 'example') === null, 'Malformed web API JSON must fail cleanly');
check(XProfilesApi::guestToken('{"guest_token":"2134073449470000000"}') === '2134073449470000000', 'Guest tokens must be read');
check(XProfilesApi::guestToken('{"errors":[{"code":239}]}') === '', 'A refused guest token must read as none');
$timelineUrl = XProfilesApi::timelineUrl('example');
parse_str((string)parse_url($timelineUrl, PHP_URL_QUERY), $query);
$variables = json_decode(is_string($query['variables'] ?? null) ? $query['variables'] : '', true);
check(str_starts_with($timelineUrl, 'https://api.x.com/graphql/' . XProfilesApi::QUERY_ID . '/UserOriginalsTimeline?')
	&& is_array($variables) && $variables['screenName'] === 'example'
	&& $variables['__relay_internal__pv__xclientsfeaturesappviewerisloggedinrelayprovider'] === false,
	'The timeline request must name the profile as a logged-out visitor');
// Reading the web app's bearer token, query and variables from x.com's scripts
$base = 'https://abs.twimg.com/x-web/x-web/';
check(XProfilesApi::scriptUrls('<link rel="modulepreload" href="' . $base . 'entry-client-logged-out-ce040b5a8833c.js" crossorigin>'
	. '<link rel="stylesheet" href="' . $base . 'assets/styles-cb8549404fc0d.css">') === [$base . 'entry-client-logged-out-ce040b5a8833c.js'],
	'The entry script must be found in x.com\'s page');
check(XProfilesApi::imports('import{a as e}from"./assets/startup-c99064b86f113.js";const t=()=>import(`./assets/c35b64e70fd7e.js`);',
	$base . 'entry-client-logged-out-ce040b5a8833c.js') === [$base . 'assets/startup-c99064b86f113.js', $base . 'assets/c35b64e70fd7e.js'],
	'Imported scripts must be resolved against the importing script');
$dynamic = 'const __vite__mapDeps=(i,m=__vite__mapDeps,d=(m.f||(m.f=["assets/c0000000000a.js","assets/c0000000000b.js","assets/c0000000000c.js"])))=>i.map(i=>d[i]);'
	. 'a=()=>H(()=>import(`./c0000000000a.js`),__vite__mapDeps([0]));scribe:{page:`profile`,section:`media`}},'
	. 'b=()=>H(()=>import(`./c0000000000b.js`),__vite__mapDeps([1,2]))';
check(XProfilesApi::chunks($dynamic, $base . 'assets/startup-dynamic-c28e48f80c93a.js')
	=== [$base . 'assets/c0000000000b.js', $base . 'assets/c0000000000c.js', $base . 'assets/c0000000000a.js'],
	'Chunks loaded with profile pages must be read first');
$fakeBearer = str_repeat('A', 21) . str_repeat('x1%', 20);
check(XProfilesApi::bearer('r.set(`Authorization`,`Bearer ' . $fakeBearer . '`)') === $fakeBearer, 'The bearer token must be found');
check(XProfilesApi::bearer('`Bearer ${t}`') === '', 'A bearer template must not be taken for the token');
$artifact = 'kind:`Operation`,name:`UserOriginalsTimeline`,selections:[]},params:{id:`euyfzbawyBZd7kR4CF-oCw`,metadata:{},'
	. 'name:`UserOriginalsTimeline`,operationKind:`query`,text:null,providedVariables:{__relay_internal__pv__xclientsfeaturesappviewerisloggedinrelayprovider:v,'
	. '__relay_internal__pv__somethingnewrelayprovider:y}}}})();';
$query = XProfilesApi::query($artifact);
check($query === ['queryId' => 'euyfzbawyBZd7kR4CF-oCw', 'variables' => ['xclientsfeaturesappviewerisloggedin', 'somethingnew']],
	'The query ID and its variables must be read from the compiled query');
check(XProfilesApi::query(str_replace('UserOriginalsTimeline', 'UserTweets', $artifact)) === null, 'Other queries must not be taken');
$app = XProfilesApi::webApp(['bearer' => $fakeBearer] + $query);
parse_str((string)parse_url(XProfilesApi::timelineUrl('example', 20, $app), PHP_URL_QUERY), $query);
$variables = json_decode(is_string($query['variables'] ?? null) ? $query['variables'] : '', true);
check(is_array($variables) && $variables['__relay_internal__pv__somethingnewrelayprovider'] === false
	&& !array_key_exists('__relay_internal__pv__timelineuserbioautotranslationrelayprovider', $variables),
	'The timeline request must send the variables the discovered query requires');
check(XProfilesApi::webApp(['bearer' => 'x y', 'queryId' => 'a', 'variables' => []]) === null, 'A malformed saved web app must be ignored');
check(XProfilesPage::parse(str_replace('value:[]', 'value:(function(){throw new Error("executed")})()', page([])), 'example') === null,
	'Unsupported JavaScript must never be evaluated');

echo "Parser transport and RSS regression checks passed\n";
