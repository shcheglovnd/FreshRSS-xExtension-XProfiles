# Changelog

## 0.1.7 — 2026-12-18

* No more hand updates when X changes its web app: when X rejects the timeline query (a new query ID, new required variables or a new bearer token), the extension reads the current ones from x.com’s scripts the way a browser loads them, keeps them, and retries. It checks the scripts at most once an hour and usually needs about 30 small files (1–2 s).
* Built-in query ID updated to the one x.com uses now.
* The live check reads x.com’s scripts on every run and reports when the query differs from the built-in one, so a change in how X ships its scripts is noticed before the built-in ID stops working.

## 0.1.6 — 2026-12-18

* Fixed: since the afternoon of 2026-12-18, every profile reported “no posts found”. X now serves logged-out profile pages without their posts (`"isSsrDisabled":true`) and lets the browser load them. When the page has no posts, the extension now reads them from X’s web API the way x.com does for logged-out visitors: a guest token (reused for 3 hours) and the `UserOriginalsTimeline` query. Same posts, links and IDs as before, so no duplicates.
* The live check captures X’s web API answer as well when the page has no posts, and validates it.

## 0.1.5 — 2026-12-18

* Fixed profile timelines that X now marks with numeric success kind `0` and embeds posts under `itemContent`. The previous result and entry formats are still supported.

## 0.1.4 — 2026-11-01

* Fixed: since 2026-10-30, every profile reported “no posts found”. X changed the kind of the stream message that carries the timeline from `"GraphQLRequestStream.Completed"` to a number; the timeline itself is unchanged. The parser no longer depends on that name.
* Regression checks cover both message kinds.

## 0.1.3 — 2026-10-17

* Fixed: X changed the embedded timeline transport to a JSON string inside `Result.Ok.value`, causing new subscriptions and existing feeds to report “no posts found”. Both the original object format and the JSON-string format are now supported.
* Added offline regression checks for both transports, Unicode, photos, valid RSS, and malformed responses under FreshRSS’s PCRE limit.

## 0.1.2 — 2026-09-30

* Fixed: typographic characters and emoji in posts appeared as HTML entities, e.g. “We&rsquo;re” instead of “We’re”. FreshRSS’s HTTP client re-serialised the profile page as HTML, which encoded every non-ASCII character of the posts embedded in it; the page is now fetched as it is.
* FreshRSS now records the time of each refresh reliably. The feed is handed to SimplePie with a Content-Type instead of `force_feed`, which made SimplePie cache it under another name.

## 0.1.1 — 2026-09-29

* A page without posts is no longer kept in FreshRSS’s cache, so the next refresh fetches afresh instead of reusing it for up to ~13 minutes.

## 0.1.0 — 2026-09-29

First release.

* Follow a public X profile with “Add a feed” and its link (`https://x.com/<user>`, `twitter.com/<user>`, a post link, `@<user>`, a Nitter / xcancel URL).
* Posts are read from the page X renders for logged-out visitors; no Nitter, RSS-Bridge or X account.
* Content: text with expanded links, mentions and hashtags; full text of long posts; large photos; playable videos and GIFs; quoted posts; link cards.
* Nitter / xcancel subscriptions can be read directly as well, and converted to x.com in one click.
* Default refresh interval for new profiles (1 hour).
* English and Russian translations.
