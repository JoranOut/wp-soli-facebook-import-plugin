[![version](https://img.shields.io/github/package-json/v/JoranOut/wp-soli-facebook-import-plugin?label=version&color=3858e9)](https://github.com/JoranOut/wp-soli-facebook-import-plugin/releases)
[![nightly](https://img.shields.io/github/v/release/JoranOut/wp-soli-facebook-import-plugin?include_prereleases&label=nightly&color=fb8817)](https://github.com/JoranOut/wp-soli-facebook-import-plugin/releases)
[![requires](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FJoranOut%2Fwp-soli-facebook-import-plugin%2Fmain%2Fpackage.json&query=%24.wordpress.requiresAtLeast&label=requires&prefix=WP%20&color=40a8af)](https://wordpress.org/download/releases/)
[![license](https://img.shields.io/github/license/JoranOut/wp-soli-facebook-import-plugin?color=blue)](LICENSE)

# WP Soli Facebook import

Imports new posts from Soli's own Facebook Page into [soli.nl](https://www.soli.nl). A setting decides whether they arrive as **drafts** for an editor to publish, or are **published right away**.

<!-- Machine-readable markers. publish.js reads the plugin name to name the zip,
     and the release workflows rewrite the version here when packaging a build.
     Kept in a comment because a single tilde renders as strikethrough on GitHub;
     the badges above are the human-readable version. Do not reformat.
~Plugin Name: wp-soli-facebook-import-plugin~
~Current Version: 0.1.0~
-->

## What it does

- Polls `GET /{page-id}/posts` on WP-Cron (every 15 minutes, hourly, twice daily or daily) and on the "Run import now" button.
- Creates one post per Facebook post, dated at the Facebook publish time. With a Gemini API key, Gemini writes the title (see [Titles](#titles)). Without one, the title is the first sentence of the first line, without links, hashtags and emoji, at most 80 characters. A line in capitals ("MUZIEK OP SCHOOT") becomes "Muziek op schoot". A post without text gets "Facebook-bericht van {datum}".
- Copies every photo into the media library in its largest size. It never links to fbcdn, whose URLs are signed and expire.
  - One photo: featured image.
  - Several photos (album): the first is the featured image, and the post gets a `soli/image-carousel` block with all of them. The carousel needs [wp-soli-image-carousel-plugin](https://github.com/JoranOut/wp-soli-image-carousel-plugin).
  - Video: not imported. The post gets a link to the Facebook post.
- Imports each Facebook post once. Trashing or deleting an imported post does not bring it back.
- Updates a post when its Facebook post changes (text, photos or captions) within 30 days of posting, as often as it changes. The update replaces the content, featured image and carousel, and keeps the title, status and date. If someone changed the content or featured image in WordPress, the plugin leaves the post alone and lists it in the result of "Run import now". A new title or publishing the draft does not count as a change. Posts imported before this feature existed are never updated, because the plugin cannot tell whether someone edited them. The filter `soli_fb_import_update_days` changes the 30 days; 0 turns updates off.
- Moving "Import posts newer than" back in time makes the next run fetch the older posts as well.
- Shows failures on every admin screen and emails the import managers after three failed runs in a row.
- Only users with the capability `soli_fb_import_manage` see the settings page, the warnings and the emails. Administrators get it through their role when the plugin is activated. Give it to other users with the tool that manages roles and capabilities on the site; the plugin has no screen for it.

Outgoing posts from WordPress to Facebook and Instagram run through Jetpack Social and are out of scope here. The plugin tells Jetpack Social not to share imported posts (filter `wpas_submit_post?`), because they came from the Facebook Page and would appear there a second time. That applies whether the post is published by the import or later by an editor. The filter `soli_fb_import_allow_social_share` turns this off.

## Meta setup

The plugin reads Soli's own Page with Soli's own Meta app and a System User token. That token does not expire, and reading your own Page this way needs no App Review. Meta's docs state that "if your app will only be used by app users who have a role on the app itself, App Review is not required" ([App Review](https://developers.facebook.com/docs/app-review)). A System User in the Business portfolio that owns the app counts as such a user.

Meta's screens change often. Steps 1 and 3 to 5 follow Meta's docs as read on 2026-11-23. Where the docs do not name a button, the step says so.

You need admin rights on Soli's Business portfolio (business.facebook.com) and on the Facebook Page.

1. **Create the app.** Go to [developers.facebook.com/apps](https://developers.facebook.com/apps) and choose *Create app*. Pick the use case **"Manage everything on your Page"** ([Create an app](https://developers.facebook.com/docs/pages-api/create-an-app)). When asked for a business portfolio, select Soli's. The docs do not describe that screen; if the wizard skips it, link the app afterwards in Business settings → Accounts → Apps → *Add*.
2. **Add the read permissions to the use case.** In the app's use case settings, *Add* `pages_read_engagement` and `pages_read_user_content`. `pages_show_list` and `business_management` are there by default. Meta lists `pages_read_engagement` and `pages_read_user_content` as required for reading a Page feed, and `pages_show_list` as a dependency of both ([Page feed](https://developers.facebook.com/docs/graph-api/reference/page/feed), [Permissions](https://developers.facebook.com/docs/permissions)). Standard Access is enough; do not request Advanced Access.
3. **Create a System User.** In Business settings → Users → *System users* → *Add*. Give it a name such as `soli-website-import` and the role **Employee**. Meta advises against using the admin system user for this, because an Employee system user can only reach the assets you assign to it ([System users](https://developers.facebook.com/docs/business-management-apis/system-users/overview)).
4. **Assign assets to the System User.** With the System User selected, choose *Assign assets*:
   - *Apps*: Soli's new app, with full control (*Manage app*).
   - *Pages*: the Soli Page. Reading the feed requires a role that can create content, moderate or manage the Page ([Page feed](https://developers.facebook.com/docs/graph-api/reference/page/feed)). Meta does not document the exact label of that toggle; pick the content task, or full control.
5. **Generate the token.** Still on the System User, choose *Generate new token*, pick the app, set the expiry to **Never**, and tick `pages_show_list`, `pages_read_engagement` and `pages_read_user_content` ([Generate tokens](https://developers.facebook.com/docs/business-management-apis/system-users/install-apps-and-generate-tokens)). Copy the token. Meta shows it once.
6. **Find the Page ID.** Open `https://graph.facebook.com/v27.0/me/accounts?fields=id,name&access_token=TOKEN` in a browser. It lists each Page the token can reach with its numeric `id`. If Soli's Page is missing, step 4 did not take.
7. **Configure WordPress.** Settings → Facebook import. Fill in the Page ID and the token, pick the author and category, and set "Import posts newer than" to the date you want to start from. Otherwise the first run imports as far back as Facebook allows, ten posts per run. Save, then click *Run import now* and check the status table.

The plugin calls `/me/accounts` with the System User token on each run and uses the Page token it gets back for `/{page-id}/posts`. That is the route Meta documents for System Users ([API calls with system users](https://developers.facebook.com/docs/business-management-apis/system-users/guides/api-calls)). When the Page is missing from that list, it asks `/{page-id}?fields=access_token`. If neither answers, the plugin uses the token as entered, so a Page token pasted in directly also works.

### Connect with Facebook from the settings page

This route skips the System User and the Explorer. Someone who manages the Page logs in from the settings page, and the plugin stores the Page token itself. You need the app from steps 1 and 2.

1. In the app dashboard, under *App settings → Basic*, copy the **App ID** and the **App secret**.
2. Open Settings → Facebook import, enter the Page ID, App ID and App secret, and save.
3. Copy the URL in the "Connect with Facebook" section. It looks like `https://www.soli.nl/wp-admin/admin-post.php?action=soli_fb_import_oauth`. In the app dashboard, add it to **Valid OAuth Redirect URIs**. For a use-case app this sits in the login settings of the use case. Meta's docs do not name the exact screen. Meta compares the URL in full, query string included ([Login security](https://developers.facebook.com/docs/facebook-login/security/)), so paste it exactly. A local wp-env site needs its own entry, such as `http://localhost:8914/wp-admin/admin-post.php?action=soli_fb_import_oauth`. Meta does not document whether `http://localhost` is accepted.
4. Click **Connect with Facebook**, log in, and select Soli's Page when Facebook asks which Pages to share.

The plugin swaps the login code for a long-lived user token and then fetches the Page token ([Manual login flow](https://developers.facebook.com/docs/facebook-login/guides/advanced/manual-flow), [Long-lived tokens](https://developers.facebook.com/docs/facebook-login/guides/access-tokens/get-long-lived)). The Page token has no expiry date. Facebook does limit the app's *data access* to 90 days after the last login ([Data access expiration](https://developers.facebook.com/docs/facebook-login/auth-vs-data)). The status table shows that date, read from `debug_token`. Two weeks before it, the plugin shows a warning on every admin screen and emails the import managers once. Clicking *Connect with Facebook again* renews it. The plugin sends `auth_type=reauthorize`, which Meta names as the way to renew data access.

Meta does not document whether the 90-day limit applies to Page tokens. The plugin assumes it does. A System User token does not depend on anyone's personal login.

If the app uses a Facebook Login for Business configuration, enter its ID under *Login configuration ID*. The dialog then sends `config_id` instead of the permission list. Leave the field empty otherwise.

The App secret is stored in the database like the token and never shown again in full. To keep it out of the database, set it in `wp-config.php` instead (see [Secrets in wp-config.php](#secrets-in-wp-configphp)). The plugin does not send `appsecret_proof`, so leave *Require app secret* off.

### Shorter route: a Page token from the Graph API Explorer

Steps 3 to 5 take a while in Business settings. You can skip them and paste a Page token instead. You still need the app from steps 1 and 2.

1. Open the [Graph API Explorer](https://developers.facebook.com/tools/explorer/) and select the app.
2. Leave the *User or Page* dropdown on the user token. In the *Permissions* dropdown add `pages_show_list`, `pages_read_engagement` and `pages_read_user_content`, then generate the token, log in, and allow the Soli Page ([Graph API Explorer](https://developers.facebook.com/docs/graph-api/guides/explorer)). Meta's guide does not name the generate button. The token field now holds a short-lived user token.
3. Paste that token into the [Access Token Debugger](https://developers.facebook.com/tools/debug/accesstoken/) and click *Extend Access Token*. You get a long-lived user token.
4. Back in the Explorer, paste the long-lived user token, then request `me/accounts?fields=id,name,access_token`. The `access_token` next to Soli's Page has no expiry date ([Long-lived tokens](https://developers.facebook.com/docs/facebook-login/guides/access-tokens/get-long-lived)). If the list comes back empty, you probably reach the Page through a Business portfolio rather than a direct Page role. Request `{page-id}?fields=id,name,access_token` instead, with the Page ID from the token's *Granular scopes* in the Debugger. Check the Page token in the Debugger: *Expires* should say *Never*.
5. Enter that Page token and the Page `id` in WordPress (step 7).

The token belongs to your personal Facebook account. It stops working when you lose your role on the Page, change your password, or remove the app from your account settings. Someone with a Page role then repeats these steps. A System User token avoids that, so use the full route for the long term.

If the app has *Require app secret* switched on under Settings → Advanced, every call needs an `appsecret_proof`. The plugin does not send one, so leave that switch off.

## Secrets in wp-config.php

By default the settings page stores the access token, the App secret and the Gemini API key in the option `soli_fb_import_settings`, so they end up in every database dump. Define any of them in `wp-config.php` and the plugin uses the constant instead:

```php
define( 'SOLI_FB_IMPORT_ACCESS_TOKEN', 'EAA…' );
define( 'SOLI_FB_IMPORT_APP_SECRET', '0123456789abcdef0123456789abcdef' );
define( 'SOLI_FB_IMPORT_GEMINI_API_KEY', 'AIza…' );
```

For each constant you set, the settings page drops the field and says the value comes from `wp-config.php`, and saving the settings clears any copy left in the database. *Connect with Facebook* writes the token into the database, so it refuses to run while `SOLI_FB_IMPORT_ACCESS_TOKEN` is set. Use a System User token or a Page token for the constant.

## Images

The plugin downloads photos only over https from `fbcdn.net` and `facebook.com` hosts and their subdomains, and checks each redirect against the same list. It stops a download above 25 MB. Change the hosts with the filter `soli_fb_import_image_hosts` and the limit, in bytes, with `soli_fb_import_max_image_bytes`. A refused image counts as a failed download: the post waits for up to three runs and is then imported without it.

## Titles

Facebook posts have no title, so the plugin makes one. Start a Facebook post with a short headline line and the plugin uses that line as the title.

For better titles, add a Gemini API key on the settings page:

1. Sign in to [Google AI Studio](https://aistudio.google.com) with a Soli Google account and create an API key. If AI Studio is blocked, a Workspace admin has to switch it on for the organisation. The Gemini app in Soli's Workspace for Nonprofits plan does not include API access; the key is separate.
2. Paste the key into *Gemini API key* and save.

For each imported post, the plugin sends the post text to `gemini-3.8-flash` and asks for a Dutch title of at most 70 characters, returned as JSON (`{"title": "..."}`) through a response schema. When Flash returns an error or an answer that is not one line, the plugin asks `gemini-3.5-flash-lite`. When Gemini asks to wait a few seconds (the per-minute limit), the plugin waits and asks again, up to 90 seconds per import. When a model runs out of its daily quota (HTTP 429) or is overloaded (HTTP 503), the plugin skips it for the rest of that run. When both fail, the title comes from the first line and the import carries on; the status table shows the last Gemini error under *Titles by Gemini*. Gemini never makes an import fail.

The free tier caps requests per model per day and resets at 09:00 Dutch time. Google changes those caps without notice; AI Studio shows the current ones for your project. A few posts a week fit easily. A first import of many posts can use up Flash, and Flash-Lite then writes the rest.

Google may retire these model names. A retired model returns an error, and the plugin moves on to the next model or the rules. To change the models without a release, use the filter `soli_fb_import_gemini_models`. The filter `soli_fb_import_title` gets the final title, the post text, the timestamp and the source (model name or `rules`). The plugin strips HTML from whatever the filter returns.

The post meta `_soli_fb_title_source` records which model or rule wrote each title.

## When it fails

| Symptom on the settings page | Cause and fix |
|---|---|
| "The access token is invalid or has expired" (error 190) | The System User or its token was removed, or the token was set to expire. Generate a new token (step 5). |
| "No suitable role on this Page" (190/492) | The Page is not assigned to the System User. Repeat step 4. |
| "Lacks a required permission" (error 10, 200 to 299) | A permission is missing from the token. Generate a new one with the three permissions ticked. |
| "Check the Page ID and the Graph API version" (error 100) | Wrong Page ID, or a retired Graph API version in the settings field. |
| "Rate limiting" (4, 17, 32, 613, 80001) | Nothing to do. The next run tries again. |
| "has not run since…" warning | WP-Cron is not firing. With `DISABLE_WP_CRON`, add a system cron that calls `wp-cron.php`. |
| "Connecting with Facebook failed" with "could not be verified" | The login took longer than 15 minutes, or it came back for another user. Click the button again. |
| "Facebook did not grant access" | The login was cancelled, or a permission was refused. Click the button again and allow all three permissions. |
| "cannot reach Page …" | The account you logged in with has no role on the Page, or you did not select the Page in the dialog. |
| "Can't load URL" in the Facebook dialog | The redirect URL is missing from Valid OAuth Redirect URIs, or differs from the one on the settings page. |
| "Facebook ends the import's access…" warning | Data access ends within two weeks. Click *Connect with Facebook again*. |
| "Titles by Gemini: Failed on…" | Gemini refused or was out of quota, and the rules wrote the title. HTTP 400 or 401 means the key is wrong; HTTP 429 means a free-tier limit is reached (Flash allows 5 requests per minute, so a large first import runs into it); HTTP 503 means Google's model was overloaded and the next import tries again; HTTP 404 means Google retired the model. |
| An image fails to download | The plugin retries the post on the next two runs, then imports it without that image and says so. Add the image by hand. |

The Graph API version defaults to the plugin constant `SOLI_FACEBOOK_IMPORT__GRAPH_API_VERSION` (`v27.0`, released 2026-11-04). Meta retires each version about two years after release ([changelog](https://developers.facebook.com/docs/graph-api/changelog)). Bump the constant in a plugin release; the settings field is for an emergency override.

# Development

```sh
npm ci
npm run env:start        # dev on http://localhost:8914, tests on http://localhost:8915
npm run test:e2e
npm run i18n:build       # .pot and nl_NL .mo, through wp-env
```

`.wp-env.json` loads `../wp-soli-image-carousel-plugin`, so check that repo out next to this one and run `npm run build` in it. CI does the same. Admin login is admin/password.
