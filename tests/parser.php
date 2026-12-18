<?php

declare(strict_types=1);

require dirname(__DIR__) . '/lib/XProfilesPage.php';
require dirname(__DIR__) . '/lib/XProfilesRss.php';

// Match FreshRSS's PCRE limit. Script bodies can be much larger than this.
ini_set('pcre.backtrack_limit', '10000');

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/** A profile page; the stream message's kind was "GraphQLRequestStream.Completed" until 2026-10-30, then 1. */
function page(mixed $value, int|string $kind = 1, int|string $resultKind = 'Result.Ok'): string {
	$encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG);
	return '<script>unrelated()</script><script>($R=>$R[19].next($R[21]={kind:' . json_encode($kind, JSON_THROW_ON_ERROR) . ','
		. 'requestId:1,key:"wxqk{\\"count\\":20,\\"screenName\\":\\"example\\"}",'
		. 'result:$R[22]={kind:' . json_encode($resultKind, JSON_THROW_ON_ERROR) . ',value:' . $encoded . '}}))($R["tsr"]);document.currentScript.remove()</script>';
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
$named = XProfilesPage::parse(page(json_encode($payload, JSON_THROW_ON_ERROR), 'GraphQLRequestStream.Completed'), 'example');
check($named === $object, 'The former message kind must still parse');
// Literal Unicode, quotes, newlines and backslashes pass through two encoding layers.
$unicode = XProfilesPage::parse(page(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'example');
check($unicode === $object, 'Literal Unicode in JSON transport must survive decoding');

$xml = new DOMDocument();
check($xml->loadXML(XProfilesRss::build($json), LIBXML_NONET), 'Generated RSS must be valid XML');
check($xml->getElementsByTagName('item')->length === 1, 'RSS must contain the decoded post');
check(XProfilesPage::parse(page('{broken JSON'), 'example') === null, 'Malformed JSON must fail cleanly');
check(XProfilesPage::parse(page('{"data":null}'), 'example') === null, 'Missing timeline must fail cleanly');
check(XProfilesPage::parse(page('null'), 'example') === null, 'Scalar JSON must fail cleanly');
check(XProfilesPage::parse(page('"{}"'), 'example') === null, 'Nested strings must not be decoded recursively');
check(XProfilesPage::parse('<html>Log in</html>', 'example') === null, 'Login pages must fail cleanly');
check(XProfilesPage::parse(str_replace('value:[]', 'value:(function(){throw new Error("executed")})()', page([])), 'example') === null,
	'Unsupported JavaScript must never be evaluated');

// Numeric result kind (0) and TimelineTimelineItem.itemContent entry layout.
$itemEntry = ['content' => ['__typename' => 'TimelineTimelineItem', 'itemContent' => ['tweet_results' => ['result' => $tweet]]]];
$itemPayload = ['data' => ['user_result_by_screen_name' => ['result' => ['profile_user_originals_timeline' => ['timeline' => [
	'instructions' => [
		['__typename' => 'TimelineClearCache'],
		['__typename' => 'TimelineAddEntries', 'entries' => [$itemEntry]],
		['__typename' => 'TimelinePinEntry', 'entry' => $itemEntry],
	],
]]]]]];
$itemPayload['padding'] = str_repeat('x', 20000);
$numeric = XProfilesPage::parse(page(json_encode($itemPayload, JSON_THROW_ON_ERROR), 1, 0), 'example');
check($numeric === $object, 'Numeric result kind with itemContent entry must produce the same feed');
check(XProfilesPage::parse(page('{broken "instructions"', 1, 0), 'example') === null, 'Malformed JSON with numeric result kind must fail cleanly');
check(XProfilesPage::parse(page(json_encode(['kind' => 0, 'value' => json_encode($itemPayload, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR), 1, 0), 'example') === null,
	'Nested kind:0 strings must not be decoded');
check(XProfilesPage::parse(page(json_encode($itemPayload, JSON_THROW_ON_ERROR), 1, 1), 'example') === null,
	'Unknown numeric result kind must not be decoded');

echo "Parser transport and RSS regression checks passed\n";
