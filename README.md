# X Profiles — FreshRSS extension

Follow **X (Twitter) profiles** in [FreshRSS](https://freshrss.org) directly: no Nitter,
RSS-Bridge or other proxy, no X account, no API keys. Paste a profile link into *Add a feed*.

X renders every public profile page (`https://x.com/<user>`) for logged-out visitors on its server,
and embeds the data of the latest posts in the page. Whenever FreshRSS refreshes such a
subscription, this extension downloads that page, decodes the embedded posts, and hands FreshRSS
a proper RSS document built from them. When X serves the page without its posts (it often does since
December 2026), the extension reads them from X’s web API with a guest token, as x.com does in your
browser.

## Why

X has no RSS. The usual workarounds depend on something else: public Nitter / xcancel mirrors are
frequently down or rate-limited (HTTP 429/503), and self-hosted Nitter or RSS-Bridge now needs real
X accounts. This extension needs nothing but FreshRSS itself.

## What you get

* **Each refresh sees the latest original posts of the profile**: currently about five, plus the
  pinned post. Replies and reposts are not included. FreshRSS keeps every post it has seen, so
  the feed grows over time; for accounts that post a lot, use a shorter refresh interval.
* **Text** with expanded links, `@mentions` and `#hashtags` linked, and line breaks kept. Long
  posts come in full.
* **Photos** at large size.
* **Videos and GIFs** as playable `<video>` with a poster image, plus a link to the post.
* **Quoted posts**, with their text and media, and **link cards** (site, title, description,
  image).
* **Titles** from the post’s first line. The author is shown as *Name (@user)*, the post date is
  exact, and the profile picture becomes the feed icon.

## Install

1. Download this repository into a folder named `xExtension-XProfiles`, either
   `git clone https://github.com/shcheglovnd/FreshRSS-xExtension-XProfiles.git xExtension-XProfiles`, or
   *Code → Download ZIP* and rename the extracted folder. FreshRSS accepts any folder name;
   `xExtension-…` is just the convention.
2. Put that folder into the `extensions/` directory of your FreshRSS. With the official Docker
   image that is the volume mounted at `/var/www/FreshRSS/extensions`.
3. In FreshRSS: *Settings → Extensions*, then enable **X Profiles**. It is a per-user extension.

Requires FreshRSS **1.28 or newer**.

## Use

*Subscription management → Add a feed*, then paste any of these:

* `https://x.com/Meta`
* `https://twitter.com/Meta`
* a link to a post, e.g. `https://x.com/Meta/status/123…`
* `@Meta` (where the form accepts it)
* a Nitter / xcancel URL such as `https://nitter.net/Meta/rss`

All of them are stored as `https://x.com/Meta`.

### Settings

*Settings → Extensions → X Profiles ⚙*:

* **Refresh interval for new profiles.** The default is 1 hour.
* **Read Nitter / xcancel feeds directly as well.** On by default. Subscriptions pointing at such
  mirrors are then read from x.com.
* **Convert existing feeds.** Rewrites your Nitter / xcancel subscriptions, and other forms of X
  profile URLs, into `https://x.com/<user>` subscriptions handled by this extension. Names and
  categories are kept. Posts already fetched through a mirror may appear once more, because
  mirrors use their own post links as IDs.

## Limitations

* **Public profiles only.** Protected and suspended accounts don’t work.
* **A handful of posts per refresh**, as explained above.
* **Tied to X’s logged-out page.** If X changes that page, or stops rendering posts for
  logged-out visitors, the extension needs an update. Feeds then show an error instead of silently
  going empty.
* **Media lives on X’s CDN** (`pbs.twimg.com`, `video.twimg.com`), and is loaded from there when you
  read.
* **Disabling the extension breaks these feeds.** `x.com/<user>` subscriptions stop working,
  because the page is not RSS on its own.
* **X’s terms.** Reading public pages this way is for personal use. Keep refresh intervals
  moderate.

## How it works

* `check_url_before_add` normalises every supported URL form to `https://x.com/<user>`.
* `simplepie_before_init` downloads the profile page with FreshRSS’s own HTTP client, so proxy
  settings, timeouts, caching and Retry-After handling are respected.
  * The page embeds the GraphQL response for the profile timeline, serialised by
    [seroval](https://github.com/lxsmnsyc/seroval) as a JavaScript literal.
    `XProfilesPage` decodes it with a small strict reader: no `eval`, and anything unexpected fails
    cleanly. Both embedded objects and JSON strings in `Result.Ok.value` are supported.
  * When the page comes without posts (an empty, client-rendered page with `"isSsrDisabled":true`),
    `XProfilesApi` does what x.com’s web app does for logged-out visitors: it gets a guest token
    (kept for 3 hours) and requests the persisted GraphQL query `UserOriginalsTimeline`, whose answer
    holds the same timeline. No account and no `x-client-transaction-id` header are needed.
  * When X rejects that request because it has replaced the query, its variables or the bearer
    token, `XProfilesApi::discover()` reads the current ones from x.com’s scripts the way a browser
    loads them (the page, its entry script, then the chunks loaded with profile pages), keeps them
    in the user’s extension data and retries. The scripts are read at most once an hour.
  * `XProfilesRss` renders RSS 2.0, and the result is given to SimplePie as the feed body, so FreshRSS
    then handles it like any other feed.
* `feed_before_insert` applies the refresh interval to newly added profiles.

## Development

Run the offline parser and RSS regression checks with `php tests/parser.php`.

`tests/preview.php` runs the parser without FreshRSS:

```sh
php tests/preview.php Meta                  # live https://x.com/Meta
php tests/preview.php saved-page.html Meta
php tests/preview.php Meta --rss            # print the generated RSS
```

## Automated checks

[Feed checks](https://github.com/shcheglovnd/FreshRSS-xExtension-XProfiles/actions/workflows/checks.yml)
runs every day at **13:23 UTC**, on pushes to `main`, and manually through **Run workflow**.
It checks the real logged-out pages for **deepseek_ai** and **Meta**. Each must produce at least
one post with content, author, a valid URL and date, and
valid RSS. No recent-post cutoff is used, so quiet accounts do not trigger false alarms.
Failed requests and responses without post data are retried twice. Captured public profile pages
and response metadata are available as diagnostic artifacts for 7 days.

Offline regression checks use the FreshRSS 1.30.0 image on GitHub-hosted runners,
including on pull requests. The dedicated `xprofiles-live` runner on minis fetches
pages for pushes, schedules and manual dispatches on this repository's `main` branch.
A GitHub-hosted job parses the saved responses in a container with networking disabled.
If every live request returns HTTP 403, GitHub records a warning and skips live validation
and automatic release for that run.

To run the live check locally, use `php tests/live.php` (requires cURL, DOM and mbstring),
or diagnose a saved response with `php tests/live.php --file page.html deepseek_ai`.

Failed runs appear in Actions. Enable failure notifications for Actions in your
[GitHub notification settings](https://github.com/settings/notifications) for email alerts.
GitHub can delay scheduled runs and automatically disables schedules in public repositories
after 60 days without repository activity; see the
[schedule documentation](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#schedule).

### Automated parser repairs

After a failed scheduled live check, [Repair X Profiles parser](https://github.com/shcheglovnd/FreshRSS-xExtension-XProfiles/actions/workflows/repair.yml)
replays the saved pages against the current parser. If a response with public posts still
fails, Gemini Helium proposes a parser change and a synthetic regression test. The workflow
requires passing results for fresh captures from both monitored profiles and the original and
updated regression suites. It then bumps the patch version, updates the changelog, and
publishes the tested commit on `main` as a GitHub release.

To enable model access, add `GEMINI_API_KEY` as a repository secret under
[Settings → Secrets and variables → Actions](https://github.com/shcheglovnd/FreshRSS-xExtension-XProfiles/settings/secrets/actions).
To retry a failure with diagnostics still available, choose **Run workflow** on the repair
workflow and enter the failed scheduled run's ID. Enable **historical_replay** to validate
the patch and prepare a release locally in the workflow using the failed revision.

## License

[MIT](LICENSE)
