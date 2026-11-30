# wp-soli-facebook-import-plugin

Imports new posts from Soli's own Facebook Page as draft or published posts (setting `post_status`) through the Graph API. No scraping. README.md has the Meta setup.

## Layout

```
wp-soli-facebook-import-plugin.php  header, constants (incl. SOLI_FACEBOOK_IMPORT__GRAPH_API_VERSION), wiring, updater config
inc/class-settings.php              option soli_fb_import_settings; validation; token masking
inc/class-status.php                option soli_fb_import_status: last run/success/error, failure streak, per-Page cursor, per-post attempts, failure mail
inc/class-graph-client.php          /me/accounts → Page token, /{page}/posts with paging, ?ids=…&fields=images for full-size photos
inc/class-graph-exception.php       Graph error codes → editor-facing messages
inc/class-media-importer.php        picks photos from attachments/subattachments, sideloads them, reuses by _soli_fb_media_key
inc/class-post-builder.php          rule-based title, paragraph blocks, soli/image-carousel block (serialize_block)
inc/class-title-writer.php          title through Gemini (Flash, then Flash-Lite), falling back to Post_Builder::title()
inc/class-importer.php              one run: lock, fetch, oldest first, dedupe, create post (draft or publish), advance cursor
inc/class-cron.php                  hook soli_fb_import_run, 15-minute schedule, self-heal, overdue detection
inc/class-admin-page.php            Settings → Facebook import, admin-post handlers soli_fb_import_save / soli_fb_import_run
inc/class-admin-notices.php         error / reconnect / overdue notice on every admin screen
inc/class-access.php                capability soli_fb_import_manage: administrator grant, mail recipients
inc/class-facebook-login.php        "Connect with Facebook" (OAuth code flow), data access date, reconnect reminder
e2e/fixtures/mu-plugins/            Graph + fbcdn mock and test-state REST routes, tests environment only
```

## Data

- Post meta: `_soli_fb_title_source` (Gemini model or `rules`), `_soli_fb_post_id` (dedupe key), `_soli_fb_permalink`, `_soli_fb_created_time`, `_soli_fb_missing_images` (only when imported without some images).
- Attachment meta: `_soli_fb_media_key` = `photo:{id}` or `url:{md5 of path}`.
- Options: `soli_fb_import_settings`, `soli_fb_import_status`, `soli_fb_import_lock` (atomic `add_option`, stale after 15 min). Transient `soli_fb_import_flash_{user}` carries the run result across the redirect.
- Settings also hold `app_id`, `app_secret`, `gemini_api_key` (both masked like the token) and `config_id`. Status also holds `connected_at`, `connected_by`, `data_access_expires`, `data_access_checked`, `reconnect_mailed`, `title_ok_time`, `title_ok_model`, `title_error`, `title_error_time`.
- Capability `soli_fb_import_manage`. Granted to the administrator role on activation, and once per `Access::VERSION` on `admin_init` (option `soli_fb_import_access_version`) for sites that updated without activating. Other users get it from outside the plugin: Soli manages user access with User Access Manager, so the plugin has no access screen (removed on 2026-11-27 at the owner's request). uninstall.php removes the capability from every role and user.
- Transient `soli_fb_import_oauth_{user}` holds the login `state` for 15 minutes.
- Filters: `soli_fb_import_mail_threshold` (default 3), `soli_fb_import_max_per_run` (default 10), `soli_fb_import_allow_social_share` (default false), `soli_fb_import_gemini_models` (default `Title_Writer::MODELS`), `soli_fb_import_title` (final title), `soli_fb_import_gemini_retry_sleep` (seconds to sleep before a retry).

## Decisions

- **Cursor per Page ID**, the `created_time` of the newest imported post. Posts are processed oldest first, and the cursor only moves past a post that was imported, so a failure never skips a post. Dedupe on `_soli_fb_post_id` (trash included) covers the overlap at the cursor. Saving a different "import posts newer than" date clears the cursor, so moving the date back fetches the older posts (found on 2026-11-27 with the real Page: moving the date back imported nothing).
- **`since` is sent but not trusted.** Meta does not document it for this edge, so `Graph_Client::posts_since()` also filters and stops paging once it reaches older posts.
- **Full-size photos come from the photo node** (`target.id` → `images`, largest by area). Meta does not document the size of `attachments.media.image`. If the photo lookup fails, the attachment image is used.
- **A failing image blocks the post for three attempts**, then the post is imported without it, so one broken photo cannot stop the import for good. Downloads that did succeed are kept and reused.
- **One failure mail per streak.** `failure_mailed` resets on the next successful run.
- **The Page token is fetched on every run** and not stored; Meta does not document how long a Page token derived from a System User token lives.
- **Carousel markup** matches what the carousel editor saves: self-closing `<!-- wp:soli/image-carousel {"images":[{"id","url","alt"}]} /-->`, `url` the medium size. Read `src/image-carousel/edit.js` (`toImage()`) and `block.json` in `wp-soli-image-carousel-plugin` before changing it.
- **Page token lookup has two steps.** `/me/accounts` first; it leaves out Pages a user reaches only through a Business portfolio (seen with a real token on 2026-11-27: right scopes and granular scope on the Page, empty list). Then `/{page-id}?fields=access_token`. Mock token `business-token` covers that path.
- **A Page token pasted directly works too** (the Graph API Explorer route in the README). `/me/accounts` with a Page token returns error 100, which `use_page_token()` swallows, so the token is used as entered. Covered by an e2e test.
- **Everything goes through `soli_fb_import_manage`**: the menu page, the admin-post handlers including the OAuth callback, the notices. Failure and reminder mails go to every user with the capability (`Access::recipients()`), falling back to `admin_email`.
- **Connect with Facebook** is the manual OAuth flow: `dialog/oauth` with `scope` (or `config_id` when set) and `auth_type=reauthorize`, then `oauth/access_token` → `fb_exchange_token` → Page token through `use_page_token()`. The callback is `admin-post.php?action=soli_fb_import_oauth`; Meta's Strict Mode compares it including the query string. `state` stands in for the nonce.
- **Data access date** comes from `debug_token` with the app token `{id}|{secret}`. It is refreshed after a save or connect and at most daily from the import run (`Facebook_Login::daily_check()`), which also sends the one reminder mail 14 days ahead. Meta does not document whether data access expiry applies to Page tokens; the plugin assumes it does.
- **Publishing** (setting `post_status` = `publish`): the post is inserted as a draft and published with `wp_update_post()` only after the attachments and featured image are set, so publish hooks see a complete post. The test checks that through a `transition_post_status` hook in the mock.
- **Jetpack Social never shares an imported post** (`wpas_submit_post?`, checked against `projects/packages/publicize/src/class-publicize-base.php` in Automattic/jetpack trunk on 2026-11-27). Sharing would put the Facebook post back on the Page. Proven by removing the filter: the test failed.
- **Titles through Gemini are optional and can never fail an import.** Requested by the owner on 2026-11-30 because Facebook posts have no title. Soli's Workspace for Nonprofits plan has the Gemini app but no API, so the key comes from the AI Studio free tier. Models are pinned (`gemini-3.8-flash`, then `gemini-3.5-flash-lite`): the `-latest` aliases could not be confirmed in the docs on 2026-11-30. A 429 (quota) or 503 (overloaded) marks the model as exhausted for the rest of the request; any other error tries the next model for the next post too. The 503 rule came from the first real run on 2026-11-30: Flash was overloaded, every post still asked it first, and those calls used up Flash's free-tier limit of 5 requests per minute. A 429 that asks to retry within 30 seconds (RetryInfo `retryDelay`, or "Please retry in 8.6s" in the message) is a per-minute limit: the plugin sleeps and asks the same model once more, up to 90 seconds of waiting per import. A daily limit asks for hours and ends the model's run. The prompt says an apostrophe is fine: with "no quotation marks" alone, Flash-Lite wrote "Soli s" for "Soli's" in 2 of its 9 titles in that run and 1 of 5 samples, and 0 of 8 samples with the hint. The key goes in the `x-goog-api-key` header, so it never appears in a URL or an error message. No `temperature` (ignored on Gemini 3.6+ and announced to become a 400) and no `thinkingConfig` (rejected by models without thinking); `maxOutputTokens` 1024 leaves room for thinking. JSON output through `responseMimeType: application/json` plus `responseJsonSchema` (`{title: string}`), the newer of the two schema fields, at the owner's choice. The schema has no `maxLength`: the docs read on 2026-11-30 say Gemini ignores it. Parts with `thought: true` are skipped. Invalid JSON counts as an unusable answer. `Title_Writer::clean()` rejects any title that is not one line of 3 to 100 characters. The prompt asks for a marketing headline, not a summary (owner, 2026-11-30: "Busy weekend for Soli", never "There were two concerts this weekend"), with three Dutch wrong/right pairs as examples. The examples carry no quotation marks so the model does not copy them into the answer. Exclamation marks stay forbidden. The rule-based fallback still uses the post's first line and is not marketing-styled. Gemini gets only the post's text, never its photos (owner, 2026-11-30). A test on the album fixture (Page 1003) checks the request body; adding a `fileData` part made it fail.
- **Rule-based titles**, from the real Page on 2026-11-30: the first line, without URLs, hashtags and emoji; an all-caps line goes to sentence case; a line longer than 80 characters is cut at the last comma or dash when that keeps at least half, otherwise at a word. Page 1008 in the mock holds posts shaped like the real ones.
- Cron runs with no user; `Importer::run()` switches to the configured author for the run.

## Testing

- Ports 8914 (dev) / 8915 (tests). `.wp-env.json` loads `../wp-soli-image-carousel-plugin`; CI checks it out and builds it there (`test.yml`). Without its `build/` the block does not register.
- The mock in `e2e/fixtures/mu-plugins/mock-facebook-graph.php` picks a fixture by Page ID (1001 to 1008, listed in its header). It also answers Gemini by API key (`gemini-key-good|perminute|flashquota|rambling|down…`) and records each call, header included, for `e2e/titles.spec.js`. Token `invalid-token` gets error 190. `/posts` only answers with `page-token-{id}`, so the tests prove the `/me/accounts` swap.
- Test-only REST routes `soli-fb-e2e/v1/state|reset|second-run` (manage_options), called through `?rest_route=`.
- `e2e/connect.spec.js` never reaches facebook.com: Playwright does not route redirects, so the test catches the plugin's own 302 to the dialog with `route.fetch( { maxRedirects: 0 } )`, and blocks every facebook.com request. The mock answers `oauth/access_token` and `debug_token` for app `123456`; see its header.
- `e2e/access.spec.js` creates the editor `fb-editor` through the test route `soli-fb-e2e/v1/user`, with `grant: true` giving it the capability directly.
- `runImport()` waits for either `admin-post.php` or the redirect, so PHP output during the import (which breaks the redirect) fails as a diagnostic, not a timeout. The cron test reads stdout and stderr of `wp cron event run`.
- PHP diagnostics proven on 2026-11-23: `echo $undefined_variable;` in `Admin_Page::render()` failed 16 of 17 tests; in `Post_Builder::content()` it failed the import specs and the cron test. Both reverted; 17 pass.
- PHP diagnostics on the new paths proven on 2026-11-27: the injection in the access section of the settings page (since removed) failed all 8 connect and access tests; in `Facebook_Login::connect()` it failed the 2 tests that complete a login, as a diagnostic (`connect()` in the spec waits for either URL, like `runImport()`). Reverted; 27 pass.
- PHP diagnostics in `Title_Writer::title()` proven on 2026-11-30: the injection failed the 5 title tests that import; removing the quota skip failed the 2 tests that count calls per model. Reverted; 35 pass.
- Real Gemini API: called on 2026-11-30 with the owner's AI Studio key on the dev site. The request shape (`x-goog-api-key` header, `systemInstruction`, `responseJsonSchema`) works: Flash-Lite returned `{"title": …}` JSON. Flash answered 503 (overloaded) at the time, and its free tier gave a 429 after 5 requests in a minute. AI Studio keys can contain a dot; the key check accepts any visible ASCII. Removing the retry call failed the per-minute test. Proof on 2026-11-30: going back to plain-text parsing failed the 3 tests that get a Gemini title.
- Real Graph API: a real Page token (Graph API Explorer route) was created on 2026-11-27 and `/me/accounts` came back empty for a user whose Page access runs through a Business portfolio, which led to the Page-node fallback. On 2026-11-30 the owner imported 14 real posts on the dev site. The OAuth flow has not run against the real API yet.

## Conventions

Everything else (versioning in 4 places, release flow, CI workflows, coding standards, translations) follows the root `/git/soli/CLAUDE.md`.
