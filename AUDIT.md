# BitStream Pre-Release Audit

Audit of the BitStream 4.0.0 (beta) codebase before its public release, 2026-12-15.
Scope: every PHP entry point (AJAX, REST, share target, settings forms, cron), the rendering and
escaping layer, the service worker, the main JS files and the release packaging. The riskiest
findings were checked against WordPress 7.2 core in the dev container.

Status legend: `[ ]` open · `[x]` fixed (with the date) · `[~]` partly fixed / mitigated.

---

## 1. Critical — fix before anyone else installs it

- [x] **C1 — Arbitrary file upload → RCE (share target).** `handle_single_file_upload()` passed
  `test_type => false` to `wp_handle_upload()`, which skips WordPress's file-type check entirely
  (core `wp-admin/includes/file.php`), so an Author could upload `shell.php` into `/uploads/`. The
  share-target POST also had no CSRF protection, so any site could make a logged-in author's
  browser do it. *(Fixed 2026-12-15: type check restored, only images/videos kept, cross-site
  share POSTs rejected via `Sec-Fetch-Site` / `Origin`.)*
- [x] **C2 — Unauthenticated SSRF + DoS via push subscriptions.** `bitstream_save_push_subscription`
  (nopriv, no nonce) stored arbitrary JSON (up to 5 000 entries, evicting real subscribers); on every
  publish cron `wp_remote_post`-ed each endpoint (internal hosts allowed) with the VAPID JWT.
  *(Fixed 2026-12-15: endpoints must be HTTPS on a known push service — filter
  `bitstream_push_service_hosts` — only `endpoint` + `keys` are stored, per-IP rate limit, no eviction
  when full, `wp_safe_remote_post` without redirects, stored subscriptions re-validated on send.)*
- [x] **C3 — Reflected XSS on the share debug page.** `/bitstream/new-rebit/?debug=1&x=<script>…`
  printed `print_r($_GET)` unescaped; it also appended to a public `debug-share.log` in the plugin
  folder, and `?bitstream_debug=test_share` served a test page to anyone. *(Fixed 2026-12-15: debug
  page, log file and test page removed.)*
- [x] **C4 — Fatal error: `create_attachment_from_url()` does not exist.** Posting a quote that also
  carries a link with an image threw an uncaught `Error` and left a half-saved post.
  *(Fixed 2026-12-15: the call is removed; the image URL is kept like for every other rebit.)*

## 2. High — permission & ownership gaps

- [x] **Contributors could publish.** The composer only checked `edit_posts`. *(Fixed: publishing or
  scheduling needs the `bit` type's `publish_posts` capability.)*
- [x] **No ownership check on attachments.** Anyone with `edit_posts` could attach other users' media
  to their bit (re-parenting it, and deleting the bit could delete it), crop someone else's image
  (deleting their unused original), or reference any media in the generated gallery markup.
  *(Fixed: attachment IDs must be editable by the user, or already belong to the bit being edited.)*
- [x] **OG meta written to any post.** `handle_fetch_og_data` wrote `_bitstream_og_*` to any `post_id`
  without `edit_post` (and read cached meta of any post). *(Fixed.)*
- [x] **Any subscriber could replace any bit's share image**, with unbounded, unvalidated data.
  *(Fixed: needs `edit_post` on the bit; decoded data must be a real PNG of at most 8 MB.)*
- [x] **Unpublished bits leaked** through `handle_get_quoted_bit` to any `edit_posts` user.
  *(Fixed: published, non-password bits, or bits the user can read.)*
- [x] **Arbitrary transient read/delete, unauthenticated.** `handle_shared_key_restoration` ran on
  `admin_init` (fires for logged-out `admin-ajax.php`) and the composer accepted any `shared_key`.
  *(Fixed: key must start with `bitstream_shared_`, user must be able to `edit_posts`.)*
- [x] **Unauthenticated transient flood** from logged-out share POSTs. *(Fixed: per-IP rate limit,
  field lengths capped, cross-site POSTs rejected.)*

## 3. Medium — privacy, compatibility, data integrity

- [x] **Service worker registered under two URLs** — the head script used `?bitstream_sw=main&v=…` and the
  push button `?bitstream_sw=main`, so each replaced the other's worker mid-navigation and pages hung
  after posting (found while fixing the failing E2E test 05). *(Fixed 2026-12-15: single
  `BitStream_PWA_Manager::service_worker_url()`, passed to JS as `bitstream_ajax.sw_url`.)*
- [x] **Service worker unregisters every root-scoped SW on the site** (other plugins' too) —
  `class-pwa-manager.php` registration script. Also caches the logged-in feed HTML (nonces, drafts)
  that survives logout, never prunes its cache, and has a leftover `/pup-coupons/` exception (`sw.js`).
  *(Fixed 2026-12-15: only workers whose script is `?bitstream_sw=` outside BitStream's scope are
  removed; cache name follows the served version (`BITSTREAM_CACHE_VERSION`); only same-origin plugin
  and `wp-includes` files are cached, one copy per file, at most 80 runtime entries; the composer
  pages are no longer precached; on logout a `bitstream_sw_purge` cookie (and the "logged out" login
  screen) makes the next page delete the `bitstream-*` caches; `/pup-coupons/` and the 480 status
  are gone.)*
- [x] **Every front-end page loads BitStream** — `BitStream_Block_Editor::enqueue_frontend_assets()`
  enqueues 240 KB of CSS (763 `!important`), ~600 KB unminified JS, ~10 nonces and a hashtag query
  site-wide, and globally sets `window.$ = jQuery`. *(Fixed: `BitStream_Shortcodes::is_bitstream_request()`
  (single bits, bit archive, shortcode pages, `/bitstream/` URLs; filter
  `bitstream_is_bitstream_request`) gates the assets and PWA head tags; shortcodes rendered elsewhere
  enqueue late; `window.$` is no longer set — no BitStream script used it.)*
- [x] **Metadata stripping is site-wide and incomplete** (`bitstream.php`): re-encodes every image
  uploaded anywhere (quality loss; animated GIFs likely flattened by Imagick), misses
  `original_image` (the > 2560 px original keeps its GPS at a guessable URL). `upload_mimes` adds
  mkv/avi site-wide. *(Fixed: only BitStream uploads (its AJAX actions, the share target, media-modal
  uploads on BitStream pages via a `bitstream_upload` plupload param, attachments of bits; filter
  `bitstream_strip_image_metadata`); `original_image` stripped too; GIFs skipped, animated images keep
  every frame; photos auto-oriented before the Orientation tag goes; mkv/avi only for BitStream
  uploads.)*
- [x] **Likes**: unsalted `md5(IP)` (reversible, GDPR), one shared IP behind proxies/CDNs,
  non-atomic read-modify-write, unbounded `_bitstream_liked_by`. *(Fixed: one `_bitstream_like_voter`
  row per voter, count recomputed under a MySQL named lock; old arrays migrated on the next like;
  anonymous voters identified by a random `bitstream_voter` cookie, stored only as an HMAC, so
  visitors behind one IP each count; per-IP rate limit (60/hour) and same-origin check.)*
- [x] **Public nonces break under page caching** (`load_more`, `like` for logged-out visitors).
  *(Fixed: logged-out requests no longer need a nonce for these two; logged-in ones still do.)*
- [x] **Live previews insert and delete a real draft post** every time (save hooks, title counter
  gaps, fetches). *(Fixed: `BitStream_Content_Display::render_link_card()` renders from values.)*
- [x] **Front-end delete bypasses the Trash** (`wp_delete_post($id, true)`). *(Fixed: `wp_trash_post`;
  media is cleaned up when the Trash is emptied.)*
- [x] **Settings are saved inside shortcode render functions** — move to `admin_post_*` handlers.
  *(Fixed: `includes/class-settings-actions.php`, `admin_post_bitstream_settings`, post/redirect/get
  with a one-time notice per tab. The ReBit Mappings form is shared with WP Admin and still saves in
  place.)*
- [x] **Logger**: argument order reversed at every call site (`log('error', $msg)`); Debug Logs page
  is never hooked; `clear_logs` nonce is never generated. *(Fixed: call sites corrected; the unused
  page and AJAX action removed — logs are viewed and cleared in Settings → Advanced.)*
- [x] **OG fetcher**: no `limit_response_size`; spoofs a Chrome user agent. *(Fixed: 1 MB cap (2 MB
  default for embed fetches); honest `BitStream/<version>` bot UA, filter `bitstream_og_user_agent`.)*
- [x] **Push without a payload** — the SW fetches "latest post", so two quick posts show the same
  notification. *(Fixed: `includes/class-push-crypto.php` encrypts `{"post_id":…}` per subscription
  (RFC 8291 aes128gcm); the SW asks for that bit and tags the notification with it. Subscriptions
  without keys, or servers without `openssl_pkey_derive`, still get payload-free pushes. Protected
  bits no longer appear in notifications.)*
- [x] **Push subscribe has no nonce** (by design for cached pages; mitigated by the host allow-list
  and rate limit in C2). *(Accepted: a nonce would break cached pages; the remaining risk is bounded.)*
- [x] **Search filter** OR-merges into core's search SQL, which may bypass the password-protected
  exclusion for logged-out visitors (`BitStream_Post_Type::search_posts()`); multi-word meta search
  requires a single meta row to match all words. *(Fixed: the clause is built whole — each term must
  match title, excerpt, content or a meta field via `EXISTS`; `-term` exclusions and the logged-out
  password exclusion kept; no more JOIN/DISTINCT.)*
- [x] **Auto title** runs for drafts/previews too, so the daily counter has gaps; > 999 bits/day
  break the title regex. *(Fixed: numbered only when published/scheduled/private; next number =
  highest used that day + 1 under a named lock; 1000+ accepted.)*

## 3b. Second audit (2026-12-15) — bugs found after phase 1 and section 3

Found by probing the running site (restricted bits vs. every public endpoint, browser sweep for JS
errors, reproductions in Playwright/PHP) plus code review. Release packaging is out of scope here.

**Fix plan** (by importance; each phase tested before the next):

1. **Phase A — High** (data loss, content leaks): leave-edit guard, password gating, rebit link-card
   edits, Trash media. Backend tests "Second audit, phase A"; E2E `18-edit-leave-guard`.
2. **Phase B — Medium**: child pages under `/bitstream/`, upload size cap and media-only types,
   server-side like state, author counts on others' edits, no push for protected bits. Backend tests
   "Second audit, phases B and C"; E2E `19-like-state`.
3. **Phase C — Low**: attachment read check, mood-rename cache flush, `textContent` for the rebit note.

All three phases are done: backend 329/329, desktop E2E 52/52, mobile 2/2.

### High — data loss or content leaks (all reproduced)

- [x] **Leaving the page while editing a published bit unpublishes it.** The composer's auto-save
  beacon (`bitstream-composer.js`, `beforeunload`) sends the whole form, including `edit_post_id`,
  with `is_auto_draft=1`; `handle_submit_composer` then updates that bit with status `draft` and the
  unfinished text. Reproduced: published bit → `draft` with " unsaved change" appended. Scheduled
  bits lose their schedule the same way.
  *Fixed:* the beacon is only sent for drafts (other edits ask before leaving), and the server refuses
  auto-saves to anything but a draft.
- [x] **Password-protected bits are shown in full** in the feed, `?highlight_bit=`, hashtag pages,
  "load more", and inside the quote card of any bit quoting them (which also reaches the core RSS feed
  and the WP REST list). `render_card()` / `render_nested_quoted_card()` never call
  `post_password_required()`. (Private, scheduled and draft bits did not leak anywhere probed.)
  *Fixed:* cards show the password form only; quotes of them show "This bit is password protected."
- [x] **Re-saving a rebit overwrites the author's link-card edits.** `save_rebit_og_data()`
  (`save_post_bit`) refetches link data whenever the rebit has no image, replacing the edited
  description and restoring a removed image — e.g. when a scheduled rebit publishes (reproduced with
  `wp_publish_post`), on WP Admin edits, quick edit. It also makes a blocking HTTP request inside
  every such save.
  *Fixed:* link data is only fetched when missing or when the URL changed, and only fills empty fields.
- [x] **Media of trashed bits is deleted by the weekly cleanup** (regression from section 3, which
  moved deletes to the Trash): `is_attachment_used()` treats a trashed parent as unused, so restoring
  the bit from the Trash brings back broken images.
  *Fixed:* a trashed bit's media counts as used; it is removed when the Trash is emptied.

### Medium

- [x] **Pages under the feed's address return 404** (e.g. `/bitstream/settings/`): the `bit` post
  type's rewrite (`slug => bitstream`) claims `bitstream/<anything>`. Found by the browser sweep.
  *Fixed:* `BitStream_Post_Type::resolve_child_pages()` serves the page when no bit has that slug.
- [x] **Uploads have no size limit**: chunked uploads (`handle_upload_media_chunk`, up to 1000 × 5 MB)
  bypass `upload_max_filesize` and `wp_max_upload_size()`; neither upload handler restricts types to
  images/videos (the composer accepts PDFs, documents… if WordPress allows them).
  *Fixed:* both handlers cap the size (`max(wp_max_upload_size(), 256 MB)`, filter
  `bitstream_max_upload_size`; also checked in the browser) and accept image/video types only.
  Duplicate uploader functions in `bitstream-uploader.js` were removed.
- [x] **Like state is per browser, not per user**: kept only in `localStorage`, so a shared device shows
  another person's likes and a new device shows nothing liked; the server never renders the liked
  state and the client assumes the toggle succeeded instead of using the returned `liked`.
  *Fixed:* signed-in users' liked state is rendered by the server and the client uses the returned
  `liked`; logged-out visitors keep `localStorage` (their pages may be cached).
- [x] **Editing someone else's bit acts on the editor**: `persist_common_metadata()` receives the
  current user, so the mood is added to the editor's mood list and post counts are refreshed for the
  editor instead of the author.
  *Fixed:* counts are refreshed for the bit's author (and the editor). A new mood still goes to the
  editor's own mood list, since it is the editor's picker.
- [x] **Publishing a password-protected bit sends a push notification** (which now shows another bit).
  *Fixed:* not scheduled for protected bits, and re-checked when the job runs.

### Low

- [x] `handle_get_attachment_data` returns URLs/size of any attachment to any `edit_posts` user (no
  `read_post` check, e.g. media of private posts). *Fixed:* requires `read_post`.
- [x] Renaming a mood does not flush `bitstream_emotion_counts` (sidebar stale up to an hour). *Fixed.*
- [x] Rebit preview text is built with `innerHTML` from the URL input (`bitstream-composer.js` ~2182,
  ~3854); safe only because `esc_url_raw` strips `<>"` — use `textContent`. *Fixed.*

### Checked and fine

- Every AJAX action checks a nonce (except the documented public ones) and a capability; all SQL with
  input is prepared; stored embed HTML goes through `wp_kses` allow-lists.
- Private, scheduled and draft bits: not exposed by the feed, highlight, search, hashtags, month
  archive, BitStream and core feeds, WP and BitStream REST, load more, notifications or sitemaps.
- No JS errors or failed requests on 11 pages × logged in/out × desktop/mobile (except the 404 above).
- No PHP warnings from current code; every literal regex compiles.
- Feed page: ~0.3 s, 103 queries (57 ms).

## 3c. Third audit (2026-12-15) — bugs, security and improvements after section 3b

Method: probe bits (password-protected, with comments, hashtags, moods) checked against cards,
`?highlight_bit=`, permalinks, RSS, REST and the sidebar; Playwright page-weight, accessibility and
comment-reply checks on the feed (visitor and admin); code review of public endpoints, redirects,
outbound HTTP, schedule/timezone handling, rate limiting and the upload chunk store. Probe data was
deleted afterwards.

**Fix plan and status** *(done 2026-12-15)*: High → Medium → Low, then the improvements that fall out
of them. Backend tests "Third audit" (21), E2E `20-comment-reply` and a UTC check in
`02-composer-popovers`. Backend 349/349, desktop E2E 53/53, mobile 2/2.

### High — privacy (reproduced)

- [x] **Comments on password-protected bits are shown in full.** `render_card()` now hides the bit's
  text, but still prints its approved comments and comment form below the password form (feed,
  `?highlight_bit=`, the bit's permalink). Reproduced: a comment on a protected bit was readable
  logged out. *Fixed:* locked cards show neither comments nor the comment button.
- [x] **The BitStream RSS feed publishes author email addresses.** `class-rss-feeds.php` writes
  `<author>user_email (Name)</author>` for every item, falling back to the admin email, at the public
  `/bitstream/feed/` URLs. Reproduced on the dev site. *Fixed:* `<dc:creator>` with the display name.

### Medium

- [x] **Replying to a comment does not work.** Every card prints a full `comment_form()`, so a feed
  page has 10 copies of `#respond`, `#commentform`, `#author`, `#email`, `#comment_post_ID`…
  `comment-reply.js` uses the first one: clicking *Reply* on a comment of the second bit left the form
  in another bit's card with `comment_parent=0` (reproduced in Playwright). The duplicate IDs also
  break label/field pairing; the comment textarea has no label (58 unlabelled inputs on the visitor
  feed). *Fixed:* cards hold an empty slot; one form (`print_comment_form()`, footer) is moved into
  the opened bit and points at it; the comment field has a label.
- [x] **Shared text and links are cut off.** The Share Target redirects (`class-pwa-manager.php`,
  `class-block-editor.php`) pass `shared_text`, `shared_title` and `shared_url` to `add_query_arg()`
  without encoding, so `&`, `#`, `+` and `%` end or corrupt the value: "Tom & Jerry" arrives as
  "Tom ", and a shared link with several query parameters keeps only the first.
  *Fixed:* values are URL-encoded (also in `get_feed_page_url()` for every caller).
- [x] **Hashtag filter matches the wrong bits.** `posts_where` uses `LIKE '%#tag%'`, so `#cat` also
  shows bits tagged `#category` and links with a `#cat` fragment; the sidebar count (from
  `_bitstream_hashtag` meta) disagrees with the results. Reproduced. *Fixed:* filters on the
  indexed tag, like the counts.
- [x] **Password-protected bits still show up in aggregates.** They are listed in the RSS feeds (with
  a garbled password form), their hashtags and moods are counted in the sidebar (and filtering by
  one reveals which bit it was), and the WP REST API returns their `bitstream_rebit_url` meta.
  *Fixed:* excluded from the feeds, counts and hashtag/mood filters; REST blanks the meta unless
  the request may edit the bit.
- [x] **RSS items have wrong titles and times.** Titles are built from `post_id % 1000`, not the bit's
  number (`Bit #…:640` for a bit titled `…:258`); `pubDate` is the site's local time labelled
  `+0000` (3 h off on the dev site) and uses translated day/month names on non-English sites; the date
  part comes from `strtotime(get_the_date())`, which fails for translated date formats.
  *Fixed:* the bit's title; `pubDate` from the GMT date in English.
- [x] **Scheduling ignores the writer's timezone.** The picker's value is read in the site's timezone
  (`build_schedule_args()`), but the composer shows it with the browser's `toLocaleString()`; someone
  in another timezone schedules at the wrong time without any hint. *Fixed:* the composer also sends
  the moment in UTC (`bit_schedule_utc`), and edits get it back (`schedule_datetime_utc`).
- [x] **Rate limits break behind a proxy or CDN.** `BitStream_Rate_Limit` keys on `REMOTE_ADDR`, so
  behind Cloudflare or a reverse proxy every visitor shares one bucket: after 60 logged-out likes per
  hour site-wide, likes fail for everyone. Each hit also restarts the window (`set_transient()`
  resets the expiry), so the limit only lifts after an hour without requests. *Fixed:* fixed window;
  the client IP can be set with the `bitstream_client_ip` filter (REMOTE_ADDR stays the default,
  since forwarded headers can be forged when the site is reachable without the proxy).

### Low

- [x] Abandoned chunk uploads (`uploads/bitstream-chunks/`) are only removed by the weekly cleanup;
  a writer can start any number of uploads, each under the size cap, and fill the disk meanwhile.
  *Fixed:* at most 5 active per user; their unfinished uploads older than a day are removed.
- [x] *Reset everything* skips bits in the Trash (`post_status => any` excludes `trash`) and deletes
  composer-uploaded media even when other posts use it. *Fixed.*
- [x] *Send test notification* picks the latest bit even if it is protected (then silently sends
  nothing but reports "dispatched") and sends synchronously in the request. *Fixed* (picks the
  latest unprotected bit; still synchronous, see section 5).
- [x] Push subscriptions live in one option array: two subscriptions at the same time can overwrite
  each other. *Fixed:* `update_push_subscriptions()` (named lock).
- [x] Mastodon cards load the original image (a 982 KB file on the dev feed) instead of
  `preview_url`. *Fixed:* `srcset` with the preview for new cards.
- [x] Every page sends visitors the full hashtag list in `bitstream_ajax.hashtags` (grows without
  bound). *Fixed:* only writers get it (top 500).
- [x] The backend test suite leaves its users and bits behind when it crashes mid-run (7 test users
  were left on the dev site, listed by `/wp/v2/users`); clean up in a shutdown handler. *Fixed.*

### Improvements

- Comments are rendered for every card on page load (`get_comments()` + a full comment form per
  card): the logged-in feed is 471 KB of HTML with 2,889 DOM nodes and 95 KB of inline script. Load a
  bit's comments when they are opened and use one shared form. *One shared form: done* (removes the
  nine repeated forms). Loading comment lists on demand is left for the Phase 3 rewrite.
- `wp.media` / plupload (`moxie.js`, 248 KB) load on every logged-in feed view; load them when the
  media library is opened. *Left for Phase 3* (needs the composer's media picker reworked).

### Checked and fine

- Public endpoints (like, load more, push subscribe, latest notification, `bitstream/v1/bits`) only
  return published, unprotected bits; all outbound HTTP uses `wp_safe_remote_*`.
- Settings actions require `manage_options` + a nonce and redirect with `wp_safe_redirect()`; colour
  input is reduced to a hex value; embed cards escape every field.
- Chunk uploads: `upload_id` is a sanitized key in a per-user folder and the total size is capped.
- No images without `alt`, no unnamed buttons on the feed.

## 4. Release blockers (packaging & WordPress.org)

- [x] No `readme.txt`, no `LICENSE`, no `License:` header in `bitstream.php`; `README.md` is excluded
  from the zip, so the shipped plugin has no readme or licence at all. *Fixed 2026-12-26:* all three
  added (GPL-2.0-or-later), with backend tests "Licence and readme".
- [x] No `uninstall.php` (options, user meta, post meta, transients, `bitstream-shares/`,
  `bitstream-chunks/`, cron events stay). Deactivation leaves the push cron.
  *Fixed 2026-12-18:* `uninstall.php` → `BitStream_Uninstaller` removes options, transients, user
  meta, share images, both cache folders, scheduled events and rewrite rules on every site; bits,
  their meta and media are kept (Reset removes them). Deactivation already cleared every event.
  Backend tests "Uninstall".
- [x] Test suite not in git (`tests/`, `package.json`, `playwright.config.ts` are git-ignored); tests
  assume the local Docker stack and one private test site; no CI. *Fixed (except CI):* committed, with
  settings in `tests/.env`, runners in `tools/test/`, CONTRIBUTING.md; the backend runner refuses
  HTTP requests (it could be started from the web).
- [x] `/bitstream/` path hard-coded ~65 times (PHP, JS, SW, manifest). *Fixed:* every address follows
  the feed page (`includes/class-addresses.php`); backend tests "Addresses".
- [ ] i18n: no `load_plugin_textdomain`, ~115 translatable strings, JS strings hard-coded English,
  no `wp.i18n`.
- [ ] `Requires at least: 5.8` is untested (colour resolution uses 5.9+ APIs).

## 5. Code quality & maintainability

- [x] Monoliths: `bitstream.css` (9.7k lines), `bitstream-composer.js` (4.2k), `bitstream-timeline.js`
  (3.7k), `class-ajax-handlers.php` (3k), `class-shortcodes.php` (2.8k, mostly HTML-in-PHP).
  Split by concern (see ARCHITECTURE.md): no source file is over ~1k lines.
- [ ] Duplicated and dead code: moved to section 5b.
- [ ] Project rules not followed in older code: 177 hex colours in PHP, 46 in `bitstream.css`
  (e.g. `#dc3545`), 168 inline `style=` in PHP, 10 inline `<script>` blocks.
- [x] Debug noise: 47 `error_log`, 80 `console.log`. *Fixed 2026-12-18:* `error_log` only inside
  `BitStream_Error_Logger` (`WP_DEBUG` / `WP_DEBUG_LOG`), no `console.log` left; `console.warn`/`error`
  remain on real failures only.
- [x] Hashtags stored as post meta and filtered with `LIKE '%#tag%'`; should be a taxonomy. First
  page load after install re-indexes every bit in one front-end request. *Fixed 2026-12-18:* hidden
  `bitstream_hashtag` taxonomy (one term per tag, matched by slug); existing bits are indexed by a
  background job, 200 at a time, while the feed keeps reading the old meta, which is then removed.
- [x] Scale: `is_attachment_used` full-table `LIKE` per attachment; weekly cleanup loads every
  attachment (`posts_per_page => -1`); synchronous push sending. *Fixed 2026-12-18:*
  `BitStream_Media::used_attachment_ids()` checks many attachments with one content scan and one meta
  query per 500 (dev site, 274 attachments: 709 queries / 7.4 s → 10 / 0.1 s, same result); the
  cleanup loads attachments 200 at a time; push goes out in background batches of 500, 50 requests
  at a time.
- [ ] Minor DOM-XSS hardening: mood names via `innerHTML` (`bitstream-composer.js`) → `textContent`.
- [ ] `bit` post type uses the `post` capability type; give it its own capabilities.

## 5b. Duplicated & dead code (audit 2026-12-15)

Found with a duplicate-block scan of all PHP and JS, then read by hand. The aim is one copy of each
piece of logic, so a fix lands everywhere at once. Line numbers are as of commit `686cf10`.
**All done 2026-12-15** (`bitstream-timeline.js` 3,689 → ~2,100 lines). Backend 361/361 (12 new
tests in the `Duplicate code cleanup` section), desktop E2E 54/54 (new `21-open-quoting-draft`),
mobile 2/2.

### Dead code

- [x] **Old timeline edit modal**: `initTimelineEditModal()` (~1,560 lines), its stubs and exports,
  every `.bs-edit-*` rule in `bitstream.css` and the `.bs-edit-modal` notes in AGENTS.md,
  ARCHITECTURE.md and the z-index ladder removed.
- [x] `handle_get_draft_data` and `handle_get_post_data` (and their AJAX actions) removed: the
  composer uses `bitstream_get_post_edit_data` for everything.
- [x] `render_media_modals()`, `render_media_field()`, `get_primary_attachment_id()`,
  `get_editable_text_content()`, `render_quote_preview_card()` (`class-shortcodes.php`) removed.
- [x] `render_og_card()`, `format_quoted_date()` and the unreachable fallback in
  `display_quoted_content()` removed.
- [x] `get_youtube_video_id_from_url`, `assign_attachment_to_bit`, `render_settings_moods`,
  `render_timeline_edit_modal` removed.
- [x] Also found: `scaleAndCompressImage` (uploader, unused; so the "image downscaling" duplicate
  below was dead code), `renderComposerMediaPreview` (timeline) and the `.bs-edit-*` selector
  fallbacks in the uploader.

### Backend (PHP)

- [x] **Edit data**: one `build_edit_data($post)` behind `handle_get_post_edit_data`.
- [x] **Removing images from bit text**: `BitStream_Ajax_Handlers::editable_text()` with a
  nesting-aware gallery remover.
- [x] **Bit vs rebit save**: `read_attachment_ids()`, `resolve_save_status()`, `save_bit_post()`,
  `save_quoted_bit()`; the mood is read once.
- [x] **Feed query**: `BitStream_Feed_Query::read_filters()` + `build_args()`
  (`includes/class-feed-query.php`), used by `render_feed` and `handle_load_more`.
- [x] **Feed sidebar markup**: `BitStream_Feed_Sidebar` (`includes/class-feed-sidebar.php`): types,
  search, archive, hashtags, moods and filter-chip URLs.
- [x] **Card markup**: `card_parts()`, `card_meta_html()`, `card_body_html()` shared by
  `render_card` and `render_nested_quoted_card`.
- [x] **File type from extension**: `BitStream_Ajax_Handlers::filename_with_extension()` (uploads and
  PWA share target).

### Frontend (JS)

- [x] **AJAX calls**: `assets/js/bitstream-ajax.js` → `BitStream.ajax(action, fields, options)`,
  used by composer, timeline, cropper and settings. Raw `fetch` is kept where the reply is not JSON
  (load more), the body is JSON (push subscription) or the URL is not admin-ajax.
- [x] **Rebit fields**: `clearRebitFields()` and `appendRebitFields(fd, url)`.
- [x] **Mood creator toggle**: `showMoodView('creator' | 'reactions')`; also `makeEmojiButton()`.
- [x] **Paste-media handler**: `BitStream.Editor.getClipboardMedia()`.
- [x] **Lightbox list from a preview grid**: `BitStream.Lightbox.openFromPreviewItem()`.
- [x] **Bottom-nav "unsaved composer" check**: `leaveComposer()` (it also read `.value` of the
  contenteditable text box, which threw).
- [x] **After-save redirect**: went away with the dead modal.
- [x] Also merged: `readComposerState()` (5 "is the composer empty?" checks), `applyEditData()`
  (Edit and opening drafts/scheduled bits), `showComposer()`, `showConfirmDialog()` (delete and
  discard dialogs), `pulseIcon()`, `isProtectedImage()`, `mergeAttachments()` (uploader).

### Bugs found while merging (fixed)

- Opening a draft or scheduled bit that quotes another bit from the Drafts/Scheduled list dropped
  the quote when it was saved (the old draft endpoint did not return it).
- A rebit draft opened from the list lost its chosen image (wrong field).
- The rebit URL in the edit data was HTML-escaped (`&` → `&#038;`).
- Editing a bit with 5+ images put the gallery's "+N" overlay text into the text box.
- Feed filter links broke when the search contained `&` or `#` (values were not encoded).
- The Edit button showed an alert while the page was already navigating to the editor.

---

## 5c. Same job, different code (audit 2026-12-15)

Pieces of code that are not copies of each other but do the same job, often with different rules.
Found by listing every PHP and JS function and following each feature through all files. Line
numbers are as of commit `bda0e58`. Several have already caused bugs (marked **Bug**).

**Done 2026-12-16**: all items below (notes where something was kept on purpose). Backend 383/383,
desktop E2E 55/55, mobile 2/2.

### Bugs caused by this

- [x] **Quoted cards re-register hooks.** `render_nested_quoted_card()` runs
  `new BitStream_Content_Display()` (`class-content-display.php` 585) just to call
  `linkify_hashtags()`. Each new object adds its 3 `the_content` filters and 2 `save_post_bit` hooks
  again: after rendering 5 quoting bits there are 18 filters instead of 3 (checked with WP-CLI). Same
  pattern: `new BitStream_PWA_Manager()` and `new BitStream_Admin_Interface()` ×2 in
  `class-settings-actions.php` (118, 143, 159) and `render_settings_mappings()` (`class-shortcodes.php` 1828).
- [x] **Gallery text leaks.** Five places turn a bit into plain text, each its own way. Only
  `editable_text()` removes the gallery's "+N" overlay and "Attached media" fallback text. So
  "+N" shows up in:
  - push notifications (`handle_get_latest_notification`, `strip_tags`);
  - bits embedded on other BitStream sites (`BitStream_Bit_API::content_and_media`);
  - the Drafts/Scheduled list preview, where a 5+ image draft shows "+2" instead of "(Empty draft)"
    (`render_composer_item_preview`).
- [x] **Feed URL hard-coded.** `get_feed_page_url()` finds the page with `[bitstream]`, but these
  use `home_url('/bitstream/')`, so they open the wrong page when the feed lives elsewhere:
  - quoted-bit links (`class-content-display.php` 228, 666);
  - the comment link (861);
  - hashtag links (256);
  - the single-bit "Back" link (126);
  - `bitstream_ajax.feed_url` (`class-ajax-handlers.php` 125);
  - the notification fallback URL and the shortcut fallbacks (`class-pwa-manager.php` 981, 1323).
- [x] **Classic editor drops quotes.** `show_quoted_preview()` prints the quote nonce on every bit
  but the hidden field only with `?quoted_bit=` (which nothing links to). `save_quoted_meta()` then
  deletes `_bitstream_quoted_bit` (`class-admin-interface.php` 685–734). So with the Classic Editor,
  updating a quoting bit in WP Admin removes its quote.
- [x] **Share-sheet uploads skip the composer's rules.** `handle_single_file_upload()`
  (`class-pwa-manager.php` 784) creates attachments itself, so shared HEIC photos are not converted
  to JPEG. `create_media_attachment_from_upload()` (`class-ajax-handlers.php` 312) does convert them.
- [x] **"Force update" clears other sites' data.** In Settings it deletes *every* cache and
  unregisters *every* service worker on the origin (`bitstream-composer.js` 3800). The logout purge
  and the head script only touch BitStream's (`bitstream-` caches, `bitstream_sw=` workers).
- [x] **Stale embeddable check.** The composer's `isEmbeddableRebitUrl()` (2250) is a hard-coded
  YouTube/X/Instagram list. The server's providers also handle Bluesky, Mastodon, TikTok, Threads,
  Spotify, articles and bits, and already return `is_embeddable`. The JS list still decides
  `openRebitMetaEditor()` and the offline fallback.

### Dead code found on the way

- [x] **Block editor "new bit" flows.** `post-new.php?post_type=bit` always redirects to the
  composer (`redirect_new_bit_creation`), so everything that only runs on a new post never runs:
  - `bitstream-block.js` 217–731: shared-URL prefill, `?quoted_bit` preview, `?rebit` shortcut,
    `media_ids` insertion;
  - `class-block-editor.php`: `default_rebit_content`, `handle_shared_content_meta`, and
    `inject_shared_url_script` (with inline copies of `insertMediaBlocks`/`waitForEditor`);
  - `media_ids` in `enqueue_block_editor_assets`;
  - the `bitstream_get_quoted_bit` endpoint, used only by that flow;
  - `show_quoted_preview`.

  Also `handle_shared_key_restoration` repeats the composer's own `shared_key` handling
  (`class-shortcodes.php` 405). The `bitstream/rebit-url` block itself (1–216) is live.
- [x] **Mapping form handlers.** `rebit_mappings_page()` handles form posts (save, add preset,
  import) that no form sends. The mappings screen uses the AJAX handlers.
- [x] **Unreachable login branch.** The second "not logged in" branch of
  `handle_shortcut_requests()` `new-rebit` (`class-pwa-manager.php` 921–945) cannot run: the user
  was already sent to the login screen at the top.
- [x] **Link meta nothing reads.** These are written but never read: `_bitstream_og_avatar`,
  `_bitstream_og_images`, `_bitstream_og_img_width/height`, `_bitstream_og_fetched`,
  `_bitstream_rebit_embed_html`. The OG fetcher never returns avatar, images or sizes either.
- [x] **Audio leftovers.** Audio uploads are not allowed, but these remain: the audio preview in the
  uploader (`renderMediaPreview`, `buildAudioMetaBlock`) and the audio branch of the media-session
  code (`bitstream-timeline.js` 738).
  *Kept on purpose:* bits saved by 3.0–3.1 have `.bitstream-audio-embed` markup in their content, so
  the uploader preview, the media-session audio branch and the audio CSS still show them.
- [x] **Unused modal.** `.bitstream-rebit-editor-modal` is not printed anywhere, but it still has
  CSS, a JS selector and a z-index ladder row.
- [x] **Unused helpers.** `window.bitstreamEnsureFileExtension` has no caller. The composer's
  `isWebFn` (845) is unnecessary: the server's `full_web_url` already is the web-safe URL.
- [x] **Legacy folder.** Nothing writes `uploads/bitstream-artwork/` any more, but cleanup and reset
  still look for it. Keep it only if old sites need it.
  *Kept on purpose* for sites upgraded from old versions; it is now one rule
  (`bitstream_media_ids()`) shared by cleanup and Reset.

### Backend (PHP)

- [x] **Saving a rebit's link data: 4 paths, 4 rule sets.** These all decide title, description,
  image, embed card and image attachment, with different rules for "keep the user's edits",
  re-fetching and removed images:
  - the bit-with-link branch and the rebit branch of `handle_submit_composer()` (1418–1600);
  - `handle_fetch_og_data()` with a `post_id`;
  - `save_rebit_og_data()` on `save_post_bit`.

  Fix: one `save_link_data($post_id, $url, $manual)`.
- [x] **Two web-page parsers.** `BitStream_OG_Fetcher` re-implements what
  `BitStream_Embed_Provider_Article` already does better: `meta_tags`, `json_ld_article`,
  `<title>`, `absolute()`, charset handling, and HTTP through `BitStream_Embeds::http_get` (with a
  different user agent). The fetcher joins relative image paths wrongly (`page/` + `img.png`).
  Rebuild the fetcher on the article provider's helpers.
- [x] **Reading a bit's data.** Code repeats the same meta reads with small differences:
  - attachment ids: 6 places (`collect_bit_attachment_ids`, `build_edit_data`,
    `render_composer_item_preview`, `content_and_media`, `card_parts`; the push notification even
    uses the thumbnail/`get_attached_media` instead);
  - "is it a rebit": ~10 places;
  - mood: 6 places;
  - "X is feeling 😀 y" text: 4 places (RSS, push, card ×2).

  Fix: a small `BitStream_Bit` reader with `text()` (fixes the gallery leak), `media_ids()`,
  `is_rebit()`, `mood()` and `quote_id()`.
- [x] **Feed queries.** `generate_rss_feed()` (`class-rss-feeds.php` 97) builds the bits/rebits/moods
  meta query again. The notification query does too. Use `BitStream_Feed_Query`.
- [x] **URLs.** There are three composer-URL wrappers: `get_composer_url()` in
  `class-admin-interface.php` 60 and `class-pwa-manager.php` 47, plus the
  `get_composer_page_url()` alias, and their fallbacks encode differently.
  - The "highlight a bit" link is built in 6 places, while `BitStream_Bit_API::bit_url()` exists.
  - "Is this URL on this site" is checked 3 times: `local_post_id`, `local_id` and
    `is_trusted_share_request`.
- [x] **Quoted-bit box.** The `<div class="bitstream-quoted-preview" data-permalink>` wrapper is
  built 4 times (`class-content-display.php` 228, 666; `class-embed-renderer.php` 34;
  `class-ajax-handlers.php` 2254). A quoted bit's preview has 3 renderers:
  - `render_nested_quoted_card`;
  - the `get_quoted_bit` JSON used by block.js (dead);
  - the admin metabox.
- [x] **Creating attachments.** Four places create them, with different rules (HEIC conversion,
  allowed types, `_bitstream_upload_created_at`): upload, share target, crop and rebit-image
  sideload. Four places build the attachment JSON (`id, url, full_web_url, preview_url, width,
  height, mime`). Fix: `create_attachment()` + `attachment_payload($id)`.
- [x] **"Which media is BitStream's".** Three definitions:
  - `is_bitstream_attachment()`;
  - the cleanup's own queries (composer flag + bit parent + artwork folder);
  - `perform_bitstream_reset()` (composer flag + bit parent, no artwork).

  Also, share-image clearing is split: per bit in `BitStream_Ajax_Handlers`, all of them in
  `BitStream_Shortcodes`. Reset does not clear share images or most options; the future
  `uninstall.php` will need the same list.
- [x] **Share hand-off.** The POST share target (`handle_media_share`) and the GET `new-rebit`
  shortcut each store the share for after login, with different TTLs (15 vs 10 min), raw vs cleaned
  text and different key lengths. Each also builds the composer redirect.
  - The composer reads `shared_url/text/title` and `media_ids` twice: on the server
    (`render_composer_form` 379–434) and in JS (`bitstream-composer.js` 3087–3230, 3527–3580).
  - URL/text extraction exists in PHP (`extract_share_url`) and in JS (`extractShareUrl`, for shares
    with files).
- [x] **Release-channel branding.** The name, logo and theme colour for nightly/beta are chosen in
  6 places: `pwa_assets`, `serve_manifest`, `handle_get_latest_notification`,
  `BitStream_Embed_Renderer::logo_url`, the share watermark in `render_card`, and `sw.js`.
  Fix: one `BitStream_PWA_Manager::branding()`.
- [x] **Loading assets.** `bitstream-css` is enqueued with its full URL in 5 places, with different
  dependencies (with and without Font Awesome).
  - `bitstream_ajax` is localized 4 times; the last one wins.
  - Three front-end loaders run: `enqueue_shortcode_assets`, the block editor's
    `enqueue_frontend_assets` (same gate) and `handle_single_bit_display`.
  - `BITSTREAM_VERSION . '.' . filemtime(...)` is repeated 20 times.

  Fix: register the stylesheet once and add a `bitstream_asset_version()` helper.
- [x] **Debug logging: three styles.** 45 `if (WP_DEBUG) error_log(...)` (37 in the PWA manager), 5
  `BitStream_Error_Logger::log()`, and the block editor's own `debug_log()`.
- [x] **Cron.** The weekly cleanup is scheduled by two identical functions
  (`bitstream_schedule_weekly_media_cleanup`, `ensure_weekly_media_cleanup_scheduled`).
  Deactivation does not clear the push job, and reset clears one hook only. Keep one list of
  BitStream's scheduled events.
- [x] **Hashtags.** The hashtag pattern appears 4 times in PHP and once in JS.
  `index_existing_hashtags()` repeats `save_post_hashtags()`, and `get_hashtag_counts()` repeats
  `ensure_hashtags_indexed()`.
- [x] **Preset moods** are listed in PHP (`maybe_save_custom_mood_to_list`) and in JS
  (`PRELOADED_MOODS`). Send the PHP list to the browser.
- [x] **Link-card label.** `render_link_card()` re-implements `BitStream_Embed_Renderer::label()`
  (domain mapping → icon + text).
- [x] **Drafts and Scheduled lists.** Their modals are printed twice, with the same tabs and rows
  (`class-shortcodes.php` 862–1050). Use one function with a `$kind`.

### Frontend (JS)

- [x] **Messages to the user.** These all show messages, each their own way:
  - `setStatus()` ×3 (composer, cropper, timeline) and `setRebitStatus()`;
  - 4 toast styles (mood undo, mapping undo, mapping status, card "Deleted");
  - 25 `alert()` calls;
  - 1 native `confirm()` (mapping reset), while `showConfirmDialog()` exists.

  Fix: one `BitStream.notify()`, and use `showConfirmDialog` for confirmations.
- [x] **Undo after delete** is built twice: moods (composer) and mappings (settings).
- [x] **Drafts / Scheduled / bit delete.** The filter tabs, "open in composer" and delete handlers
  are written twice in `bitstream-composer.js` (2849–2905 / 3020–3070), and a third delete is in
  the timeline. The empty-state classes also differ (`-drafts-empty` vs `-scheduled-empty`).
  *Done:* one `bindPostListModal()` for both lists. The timeline's card delete stays separate (it
  removes a card in place) but uses the same confirmation.
- [x] **Positioning popovers.** Four ways to anchor a popup to a button or caret and keep it on
  screen: emoji picker `positionPicker`, composer `positionPopover`, share popover, hashtag
  autocomplete. Closing on outside click/Escape is also handled separately in each.
- [x] **Removing URL parameters** is done 8 separate times (`replaceState`), besides
  `cleanupUrlParams()`.
- [x] **Media types and limits.** The known image/video types and extensions are listed in:
  - `getUploadMimeType`, `ensureFileExtension`, `isWebImage` ×2 (JS);
  - `filter_upload_mimes`, `allowed_media_mimes`, `filename_with_extension`, the web-format list in
    `get_highest_res_web_url` (PHP);
  - the share fallback names in `sw.js`.

  AVI is `video/avi` in PHP but `video/x-msvideo` in JS. The 10-media limit is only checked in the
  browser. Send one list (and the limit) from PHP and check it on the server.
- [x] **Two ways to reach each module.** Scripts expose 29 `window.foo` globals *and*
  `window.BitStream.X` namespaces; callers mix both, often with `a || b` fallbacks.
- [x] **Small helpers repeated:**
  - "busy button" (spinner, then restore) ×5;
  - copy to clipboard ×4 (only one has the fallback);
  - `window.innerWidth < 1024` ×20 (`isMobileLayout()`);
  - the Twemoji base URL and the broken-emoji fallback ×2;
  - the hashtag list (`getHashtags` and the editor's own copy);
  - the lightbox's "open" block and element → media list ×2.
- [x] **Settings code in the composer.** The Settings tab switching, "Force update" and RSS
  "Copy" buttons live in `bitstream-composer.js`; the rest of Settings is in `bitstream-settings.js`.
- [x] **Colour parsing/contrast.** `bitstream-colors-settings.js` mirrors `BitStream_Colors`
  (needed for the live preview). Keep it, but add a test that both agree.
  *Done:* both are checked against `tests/fixtures/colors.json`.
- [x] **CSS.** The cropper dialog has its own header/body/footer classes instead of the modal design
  system. There are 4 toast styles (see above).

---

## 5d. Fourth pass: same job, dead code (audit 2026-12-16)

Found by checking every selector the scripts look up against the markup PHP prints, every CSS class
against the source, every PHP function against its callers, and the remaining repeated patterns.
Line numbers are as of commit `be91bf7`.

**Done 2026-12-16**: all items below. Backend 398/398 ("More duplicate and dead code" block), plus
an E2E check that destructive Settings buttons ask first. CSS changes were checked by comparing
the computed style of every element before and after.

### Bugs caused by this

- [x] **Media Library replaces the attached media.** The composer's *WordPress Media Library* button
  has its own picker (`bitstream-composer.js` 2516). It replaces what is already attached instead
  of adding to it, ignores the 10-item limit and sends no `preview_url`/size. The uploader's
  `openMediaLibrary()` (`bitstream-uploader.js` 679) does all of that, but nothing calls it.
  Already in 3.4.1.
  *Done:* the button calls `BitStream.Media.openMediaLibrary()`, which now takes an `onSelect`
  callback. Checked in a browser: an uploaded image stays and the picked one is added.
- [x] **Draft count stops at 50.** The draft and scheduled counts are worked out three ways:
  - `get_quick_actions()` with `found_posts`;
  - `render_composer_form()` with the list query's `post_count`, which is capped at 50 and then
    cached in user meta;
  - `build_composer_response()` with its own SQL `COUNT(*)`.

  So a writer with more than 50 drafts can see "50". Fix: one
  `BitStream_Shortcodes::user_bit_count($author_id, $status)`. Already in 3.4.1.
  *Done:* `user_bit_count()` counts with one SQL query and caches in the same user meta. All three
  places use it.

### Dead code

- [x] **The old modal composer.** The media, mood, rebit and link-details modals were replaced by
  popovers, but about 100 lines of JS still serve them:
  - `bitstream-composer.js`: 51–57, the `name === 'media' | 'rebit' | 'rebit-meta' | 'mood'` branches of
    `openModal()`/`closeModal()` (280–340, 752–760) and 513–523;
  - `bitstream-uploader.js` 725–790: the dropzone, file-input and library-button handlers for
    `.bitstream-media-dropzone`, `.bitstream-media-file`, `.bitstream-media-library`;
  - `bitstream-cropper.js`: `#bitstream-rebit-og-image(-removed)`.

  None of these elements is printed.
  *Done.* Also removed: the always-`null` `previewDraft`, `previewDraftLabel` and
  `composerSaveDraftBtn`, the uploader's unused `renderMediaPreview()` and empty `Uploader.init()`,
  the cropper's `handleMediaSelection`/`refreshRebitEditorImagePreview` fallbacks (both callers pass
  `onComplete`), and the timeline's `adjustCardMediaDimensions()`, which nothing called (even in
  3.4.1), with its `.bit-image-portrait/-landscape` CSS.
- [x] **Quick actions.** `get_quick_actions()` and `render_quick_action_links()` only call each
  other. The text branch of `updateQuickActionCounter()` (`bitstream.js`) only served their links.
  *Done.*
- [x] **Other unused PHP:**
  - `BitStream_ReBit_Mappings::save_mappings()` (for the removed form handlers);
  - `bitstream_render_rebit_section()` and `bitstream_render_nested_quoted_card()`. Unlike
    `bitstream_render_card()` and `bitstream_comment_callback()`, they are not `function_exists`
    templates for themes.
  *Done.* No theme or plugin on the dev site calls the wrappers.
- [x] **Unused CSS (about 100 classes)** from earlier designs, for example:
  - the old link card (`.bitstream-og-*`) and the old rebit preview (`.bitstream-rebit-preview-card/
    -content/-description/-image/-embed`, `-refresh-preview`, `-live-preview-*`, `-url-row`,
    `-presets-shelf`, `.bitstream-presets-*`);
  - the old mood grid and manager (`.bitstream-mood-btn*`, `-mood-grid`, `-mood-manage-*`,
    `.bitstream-saved-moods-*`);
  - the old schedule and scheduled list (`.bitstream-schedule-datetime/-options/-radio/-toggle`,
    `.bitstream-scheduled-actions/-delete/-edit/-filter*/-preview`);
  - the old drafts list (`.bitstream-composer-draft-*`, `-drafts-empty`, `-drafts-actions`,
    `-preview-draft*`);
  - the old quote preview (`.bitstream-composer-quote-preview*`) and `-editing-banner`;
  - `.bitstream-media-controls`, `-media-select`, `-fetch-og`, `.bitstream-post-options*`,
    `.bs-hashtag-*`, `.quickbit-*` and others.

  The gallery classes (`.bitstream-gallery-2/3/4`) stay: old bits have that markup in their content.
  Theme and WordPress classes (`.entry-*`, `.form-table`, comment classes) stay too.
  *Done:* a script dropped every selector that names one of these classes (177 rules, 44 more
  selectors out of selector lists), plus `#bitstream-floating-quickbit` and comments left with no
  rule. `.bitstream-composer-draft-item`/`-scheduled-item` are live (built from a prefix) and stay.
  Checked by comparing every element's computed style on the feed (desktop, phone, logged out) and
  a single bit before and after: no differences.
- [x] **CSS selectors defined twice.** 54 selectors have two or more rules in the same context (e.g.
  `.bitstream-composer` ×5, `.bitstream-composer-submit` ×3, `.bit-card` ×3, `.bitstream-og-*` ×2).
  Merge each into one rule, or drop the dead one.
  *Done where safe:* after the clean-up 10 duplicates were left in the same context. Three were
  merged (`.bitstream-composer`, `.bitstream-feed-sidebar-panel`, `.comment-list .children`). The
  other seven stay: a rule between the two copies sets the same property, so merging them changes
  what wins (the computed-style check showed it).

### Backend (PHP)

- [x] **Settings buttons and fields.** The Settings screen has 97 inline styles. The buttons come in
  five inline styles, four with hard-coded colours (`#666`, `#007cba`, `#ccc`, `#dc3545`) that ignore
  dark mode and the colour tokens. Fields, labels and tables repeat their own inline styles. The
  Colours section already uses a class (`.bitstream-settings-save-btn`). Fix: button and field
  classes (primary, secondary, danger) built on the tokens.
  *Done:* `button-primary/-secondary/-danger`, `.bitstream-settings-field/-check/-actions/-box/
  -log/-code/-help` on the tokens; a new `--bitstream-danger-contrast` token (text on a danger fill,
  dark grey in dark mode). The push "Subscribe" button and the confirm dialog's delete button use the
  same classes/tokens instead of `#dc3545`/`#e67e22`/`#d32f2f`. Only the push "unsupported" box keeps
  `display: none` (shown by script). Checked in a browser in light and dark.
- [x] **Native `confirm()` in Settings.** *Delete unused media* and *Reset* use `onclick="return
  confirm(...)"`, while `BitStream.confirm()` exists.
  *Done:* `data-bitstream-confirm` buttons (media delete, reset, and also *Regenerate VAPID keys*) ask
  with `BitStream.confirm()` and then submit (`bitstream-settings.js`).
- [x] **"Is this bit public / quotable".** Checked by hand in several places:
  - public (published, no password): `BitStream_Bit_API::is_public_bit()`, the like handler, push;
  - quotable (published bit): composer prefill, `save_quoted_bit()`, the quote preview,
    `render_nested_quoted_card()`.

  Move both to `BitStream_Bit`.
  *Done:* `BitStream_Bit::is_published()` and `is_public()`. The like handler and quoted cards still
  add `post_password_required()` (it depends on the visitor's password cookie). The push job now
  also stops when the bit was deleted (it sent before).
- [x] **"Get a bit the user may edit, or stop".** The same `get_post` + `post_type === 'bit'` +
  `current_user_can()` + `wp_send_json_error` steps appear in about six AJAX handlers. Fix: one
  private helper.
  *Done:* `bit_user_can_or_stop($post_id, $cap)` in the save, delete and load-for-edit handlers
  (the other places check different things). Its permission error now has HTTP status 403.
- [x] **Empty feed message** is printed twice with different inline styles (feed, preview mode).
  *Done:* `render_empty_feed()` + `.bitstream-feed-empty`.

### Frontend (JS)

- [x] **One more toast.** `bitstream.js` builds its own "Content shared to BitStream!" toast. Use
  `BitStream.notify()`.
  *Done.*
- [x] **Opening and closing modals.** The composer modals, Share-as-image, About, the icon picker and
  the confirm dialog each set `hidden`, lock page scrolling (`body.style.overflow` or a class),
  wire their close buttons and handle Escape their own way. About has no Escape at all. Fix: a
  small `BitStream.modal(el)` helper in `bitstream-helpers.js`.
  *Done:* `BitStream.modal(el, opts)` and `BitStream.lockScroll()` (`bitstream-helpers.js`), used by
  the confirm dialog, Share as image, About (which now also closes on Escape) and the icon picker.
  The scroll lock is counted, so closing the confirm dialog over another dialog no longer unlocks
  the page. The composer's own modals (Settings, Drafts, Scheduled) keep `openModal()`/
  `closeModal()`: they double as phone screens.
- [x] **HTML escaping ×2.** `escapeHTML()` (editor) and `escapeHtml()` (settings). Also, four
  template strings put mood names and emoji into `innerHTML` unescaped (`bitstream-composer.js` 110,
  1541, 1817, 1874). The server strips tags from mood names, so this is hardening, not an open hole.
  Add `BitStream.escapeHtml()` and use `textContent` there.
  *Done:* `BitStream.escapeHtml()` in `bitstream-helpers.js`; the mood HTML is escaped.
- [x] **Two writers of `body.bitstream-composer-open`.** The composer sets it only on phones, then
  calls `syncBottomNav()`, which sets it on every screen size. It is harmless today (the CSS is
  phone-only); keep one writer.
  *Done:* only `syncBottomNav()` sets it (the composer's write was overwritten right after anyway).

## 5e. Fifth pass: hard-coded colours, inline styles, dead code (audit 2026-12-16)

Found by searching CSS, JS and PHP for literal colours and `style="…"`, and by checking the
remaining script selectors against the markup. Line numbers are as of commit `26dd822`.

**Done 2026-12-16**: all items below. Backend 406/406 ("More dead code and hard-coded colours"
block). The class moves were checked by comparing the computed style of every element before and
after (feed, phone feed, logged-out feed, single bit). The only changes are the ones listed.

### Bugs caused by this

- [x] **White single-bit card in dark mode.** `.bitstream-single-wrapper .bit-card` used
  `background: white` and `border: #e1e1e1`, so a bit's own page showed light text on a white card
  when dark mode was on. *Done:* uses `--bitstream-surface` and `--bitstream-border`. (Dark mode is
  new in 4.0, so this is not in the changelog.)
- [x] **About text in dark mode.** The About box used the theme's `--wp--preset--color--secondary`
  with a `#666` fallback: grey on black in dark mode. *Done:* `.bitstream-about-box` uses
  `--bitstream-text-secondary`.

### Hard-coded colours

- [x] `bitstream.css`: the back link hover, editor URL colour, drop overlay, notice borders, mood
  delete badge, skin-tone toggle hover, share-preview image border, the compose button icon and
  the preset status pill used literals; seven `rgba(200, 30, 30, x)` reds. *Done:* all on tokens
  (`color-mix()` with `--bitstream-danger` for the translucent reds).
- [x] **Settings notices ×2.** `BitStream_Settings_Actions::render_notice()` printed inline
  colours, while `bitstream.css` already styles `.bitstream-settings .notice-*` on the tokens.
  *Done:* the notice prints the classes only.
- [x] Share as image: the *Copy link* button had an inline `#64748b`. *Done:* uses the modal's
  Cancel button class.
- [x] **Status colours ×2.** `BitStream.setStatus()` set an inline colour, so the
  `.bitstream-rebit-popover-status` colours in the CSS never applied. *Done:* it toggles
  `.is-error`/`.is-success` and the CSS colours each status line (same colours as before).
- [x] JS-built markup: the confirm dialog's message and *Save Draft* button, the icon picker's
  empty state, the composer's "Rebit: <url>" note and the Share as image icons used inline styles.
  *Done:* classes (`.bitstream-confirm-message`, `.bitstream-confirm-save-draft`,
  `.bitstream-composer-rebit-note`); the *Save Draft* button is shown with `hidden`.

### Inline styles moved to classes

- [x] `class-shortcodes.php`: the composer title, text box, emoji button, submit row, post-list
  tabs, About box and About modal body, the post-type sidebar, the composer container, the filter
  chip icons and the scroll trigger. *Done:* the same values as CSS rules (the emoji and filter-chip
  icon rules also target `svg.svg-inline--fa`). Only JS-toggled `display: none` remains.
- [x] `class-content-display.php`: the link-preview fallback (title, description) and the
  *Original Bit unavailable* card. *Done:* `.bit-rebit-preview-title`, `.bit-rebit-preview-desc`,
  `.bit-card.bit-card-quoted-unavailable`.

### Dead code

- [x] `applyCommentStyles()` (`bitstream-timeline.js`) styled `.bit-comments-list`, which nothing
  prints, not even in 3.4.1. *Done:* removed.
- [x] `bitstream-uploader.js` still looked for `.bitstream-media-remove`, `.bitstream-media-crop`
  and `.bitstream-media-progress-container`, which the old media modal printed. *Done:* removed.
- [x] The audio title lookup also tried `.bitstream-rebit-preview-title`, which is never printed.
  *Done:* removed.

### Kept on purpose

- `BitStream.Composer.cancelEdit` and `BitStream.setColorScheme`: small public API.
- `BitStream_Colors::reset_cache()` / `contrast_ratio()`: used by the tests.
- Skin-tone swatches, the colour-wheel swatch, the block editor's WordPress colour and the share
  image's iframe placeholder (`#1e293b`, part of the captured picture): literal on purpose.
- Shadows and backdrops (`rgba(0, 0, 0, x)`) and always-dark UI (lightbox, toasts, cropper).
- `style="display: none;"` on the push widget, the file input and the unsupported-device box:
  JS shows them.

## 5f. Sixth pass: same job, leftovers (audit 2026-12-16)

Found by listing every rewrite flush, post meta key, option read, AJAX action, `console.log` and
stacked docblock. Line numbers are as of commit `2851985`.

**Done 2026-12-16**: all items below. Backend 412/412 ("One rewrite refresh path" block), desktop
E2E 57/57, mobile 2/2.

### Bugs caused by this

- [x] **"Permalink issues detected" after every update.** Rewrite rules are refreshed three ways:
  - `BitStream_PWA_Manager::maybe_flush_rewrites()`, automatically once per version
    (`bitstream_flushed_version`);
  - the admin notice's *Fix Permalinks* button (`class-admin-interface.php` 396–466), which tracks
    its own option, `bitstream_permalinks_flushed`;
  - two `?bitstream_debug=flush_rewrite` handlers (the notice and
    `BitStream_PWA_Manager::handle_debug_requests()`), with no nonce.

  The notice did not know the rules were already refreshed, so admins saw the warning after every
  update. Already in 3.4.1. *Done:* the notice, its AJAX action and both debug handlers are
  removed. The automatic refresh stays, and so does Settings → Advanced → *Flush Rewrite Rules*.
  The stale option is deleted on the next version change. The unused
  `BitStream_RSS_Feeds::flush_feeds()` is also removed.

### Same job, two places

- [x] **Link summary meta ×2 writers, ×8 readers.** `BitStream_Embeds::attach_to_post()` and
  `BitStream_Link_Data::save()` each stored `_bitstream_og_title/_desc/_image`, and eight places
  read the keys one by one. *Done:* `BitStream_Link_Data::save_summary()` (sanitizes and stores)
  and `get_summary()`, used everywhere.
- [x] **Push subject ×2.** Sending and the Settings field each worked out "the Settings value, or
  `mailto:` + the admin email". *Done:* `BitStream_PWA_Manager::push_subject()`.
- [x] `persist_common_metadata()` repeated `assign_attachments_to_bit()`'s "no media" branch.
  *Done:* it calls `assign_attachments_to_bit()` only.
- [x] **Block editor script.** It loaded the old `wp-editor` package as a fallback for
  `wp.blockEditor`, which every supported WordPress version has. *Done:* depends on
  `wp-block-editor`. Checked in the bit editor: the ReBit URL block registers with no errors.

### Dead code

- [x] Debug `console.log` calls: seven in `bitstream-block.js` (one printed the nonce) and one in
  the composer's share handler. *Done:* removed.
- [x] Docblocks left over from removed code (`class-pwa-manager.php` "Handle media sharing",
  `class-ajax-handlers.php` ×2 above `build_media_markup()` and `assign_attachments_to_bit()`,
  `class-colors.php`). *Done:* removed.

### Kept on purpose

- `collect_bit_attachment_ids()` reads both media keys, the thumbnail, child attachments and the
  content: it decides what to delete with a bit, so it errs on the side of finding more.
- The composer's `paste` listener next to the editor's: it only acts on pastes the editor did not
  handle (outside the text box).
- `style.display` toggles in the scripts: many elements have CSS `display` rules that would beat
  the `hidden` attribute.
- The push subscription request (JSON body) and *load more* (HTML reply) keep their own `fetch()`;
  `BitStream.ajax()` sends form data and expects JSON.

## 5g. Seventh pass: code nothing reaches (audit 2026-12-16)

Found by checking every JS method against its callers, every `getElementById`/`#id` and
`[data-…]` lookup against the markup, every CSS class, id and `@keyframes` against the source, and
every PHP function against its callers. Line numbers are as of commit `60e4164`.

**Done 2026-12-16**: all items below. Backend 414/414 ("Code nothing reaches" block), desktop
E2E 57/57, mobile 2/2. The CSS changes were checked by comparing the computed style of every
element with the old and new stylesheet on the same content: no differences.

### Dead code

- [x] **One-click preset endpoint.** `BitStream_Ajax_Handlers::handle_add_rebit_preset()`
  (`wp_ajax_bitstream_add_rebit_preset`) and `addPreset()` in `bitstream-settings.js` were left
  from the old preset shelf; the preset pills now fill in the Add/Edit drawer. With them:
  `removePresetPillByDomain()`, `checkPresetsShelf()` (its `presetsShelf` was never set),
  `getAjaxUrl()` and the `bitstream-rebit-presets-pills` fallback id. *Done:* removed.
- [x] **Bottom nav.** `initBottomNavAndSheets()` looked for `#bs-nav-drafts` (with a 20-line
  handler) and `#bs-nav-compose`, which the page no longer prints. *Done:* removed.
- [x] **CSS.** `.bitstream-media-remove`, `.bitstream-rebit-presets-pills`,
  `.bitstream-rebit-preview-title` and `.bitstream-preset-pill.is-loading` (their markup or script
  is gone), `@keyframes bitstream-fetch-spin` (unused) and a generic `.embed-container` rule
  BitStream never printed (it could restyle a theme's own embeds). *Done:* removed.
- [x] **Composer button ×3.** `.bitstream-composer-submit` was styled in three rules; the later two
  overrode the first one's padding and corners. *Done:* one rule with the values that applied.

### Kept on purpose

- Classes built at run time (`bitstream-gallery-N`, `bitstream-composer-modal-{name}`,
  `{prefix}-item`, `is-{kind}`, `notice-{type}`) and WordPress/theme classes the stylesheet
  adjusts (`entry-*`, `wp-block-post-*`, `comment-reply-title`, `#wpadminbar`…).
- `BitStream_Colors::reset_cache()` / `contrast_ratio()`: used by the tests.

## 5h. Eighth pass: what each side sends and reads (audit 2026-12-16)

Found by comparing what the server sends with what the scripts read (AJAX replies, feed
attributes, shortcode attributes) and by listing the globals the scripts leave on `window` in a
browser. Line numbers are as of commit `3057107`.

**Done 2026-12-16**: all items below. Backend 418/418 ("Feed paging and the composer reply"
block), desktop E2E 57/57, mobile 2/2.

### Bugs caused by this

- [x] **Load more skips bits.** The first page uses the shortcode's `posts_per_page`, but
  `handle_load_more()` always asked for 10 per page. With `posts_per_page="5"`, page 2 started at
  bit 11, so bits 6–10 never showed. Already in 3.4.1. *Done:* the feed prints `data-per-page`,
  the script sends it, the server uses it (capped at 100).

### Same job, two places / unused

- [x] **Composer reply.** `build_composer_response()` sent `rendered_html` (a full card render on
  every save), `draft_count` (a count query), `custom_moods`, `permalink`, `view_url`,
  `edit_url`, `is_draft`, `was_updated` and, for rebits, `og`. The script reads only `message`,
  `post_id` and `is_scheduled`, then opens the feed. *Done:* the reply holds those three.
- [x] `handle_load_more()` read a `preview_mode` field that no script sends. *Done:* removed.

### Globals

- [x] `bitstream.js` declared `bsMobileAutoResize()` and `updateQuickActionCounter()` at the top
  level, and the composer assigned `openRebitMetaEditor` and `updateRebitEditVisibility` without
  declaring them, so all four ended up on `window` (two composers would also overwrite each
  other's). `bitstream-embeds.js` exported `window.BitStreamEmbeds`, which nothing reads.
  *Done:* scoped or declared; the export is removed. A browser check now finds only
  `window.BitStream` and `window.bitstream_ajax`.

### Kept on purpose

- `collect_bit_attachment_ids()` and the other items kept in 5f and 5g.

## 5i. Ninth pass: request fields (audit 2026-12-16)

Found by listing every `$_POST`/`$_REQUEST` key the server reads and every field the scripts send,
and matching the two lists. Line numbers are as of commit `34ad895`.

**Done 2026-12-16**: all items below. Backend 419/419, desktop E2E 58/58 (new: "renaming a mood
asks the server to update earlier bits too"), mobile 2/2.

### Bugs caused by this

- [x] **Renamed moods no longer updated earlier bits.** The README promises that changing a custom
  mood's label updates the author's earlier bits, and `handle_save_custom_moods()` still does it
  from an `edits` field. But since the mood editor moved into the popover (`42ed64e`), the script
  sent only `moods`. Already in 3.4.1. *Done:* the in-place mood editor sends the rename as
  `edits` again.

### Fields only one side knows

- [x] `build_schedule_args($enabled_key, $datetime_key)` read `rebit_schedule_enabled`,
  `_datetime` and `_utc` as fallbacks; the form only has `bit_schedule_*` (bits and rebits).
  *Done:* it reads `bit_schedule_*` only and takes no arguments.
- [x] The rebit save read `rebit_commentary` before `bit_content`; only the link preview request
  sent `rebit_commentary`, and that endpoint ignores it. *Done:* the save reads `bit_content`; the
  preview request no longer sends the text.

### Kept on purpose

- `text`/`title` (the browser's share target POST), `chunk`/`media` (`$_FILES`), `filter_*`
  (read through `BitStream_Feed_Query::read_filters()` with a prefix) and URL parameters such as
  `show_drafts`.

## 5j. Tenth pass: one of each on a page (audit 2026-12-16)

Found by listing every element ID that appears more than once on the feed (desktop and mobile,
signed in and out), Settings and a single bit's page, and by matching the keys of
`get_localized_data()` against what the scripts read. Line numbers are as of commit `33a97ab`.

**Done 2026-12-16**: all items below. Backend 424/424, desktop E2E 59/59 (new: "a bit's page has
one comment form, in the card"), mobile 2/2.

### Two comment forms on a bit's page

- [x] A single bit's page printed the theme's comments area (the `core/comments` block or
  `comments.php`) as well as BitStream's shared comment form, so `respond`, `commentform`,
  `comment_post_ID` and the rest appeared twice. Opening the card's comments moved the theme's
  form into the card and left an empty "Comments" section below. New in 4.0 (the shared form), so
  not in the changelog. *Done:* `handle_single_bit_display()` swaps the theme's comments template
  for the empty `includes/no-comments-template.php` and empties the `core/comments`,
  `core/post-comments` and `core/post-comments-form` blocks. The card opens its comments
  (`render_card()` option `comments_open`), and the timeline puts the form in it on load. A theme
  group left empty by this is hidden (`.wp-site-blocks > .wp-block-group:empty`).

### Repeated or unused

- [x] The push notification widget printed `id="bitstream-push-widget-container"` once for each
  place it appears (three on the feed). The script finds it by class. *Done:* the ID is gone.
- [x] `get_localized_data()` sent `admin_url`; no script reads it (they use `ajax_url`).
  *Done:* removed.

### Kept on purpose

- No other ID repeats on any of the pages checked.

## 5k. Eleventh pass: same job, one way (audit 2026-12-16)

Found by matching every option read against its writers, every AJAX / `admin-post` action and nonce
against its callers, every CSS class against the markup, every PHP function against its callers,
and every request field read outside the AJAX handlers. Line numbers are as of commit `33a97ab`.

**Done 2026-12-16**: all items below. Backend 430/430, desktop E2E 60/60 (new: "shared text keeps
its line breaks"; the accent test also checks the redirect and notice), mobile 2/2.

### Bugs caused by this

- [x] **Shared text lost its line breaks.** `clean_share_text()` (and its browser copy in
  `bitstream-composer.js`) collapsed all whitespace to tidy the gap left by the removed link, so a
  multi-line note shared from another app became one line. Already in 3.4.1. *Done:* both collapse
  only spaces and tabs, trim each line and keep at most one empty line.

### Same job, two ways

- [x] The Colours form posted to the page itself and was saved on `init` by
  `BitStream_Colors::maybe_save_settings()`, with its own "Colours updated." flag and notice; every
  other Settings form posts to `admin-post.php` through `BitStream_Settings_Actions` and redirects
  back (a reload repeats nothing). *Done:* the Colours form uses `form_open()`, `dispatch()` saves it
  (`BitStream_Colors::save_settings_from_post()`), and the tab shows the notice through
  `render_notice()`. The `init` hook and `$just_saved` are gone.
- [x] The share's text, title and URL were read from the request in three places (logged-out share,
  logged-in share, the `new-rebit` shortcut), with length caps only in the first and a one-line text
  in the last. *Done:* `read_share_request($_POST|$_GET)`.
- [x] "Find the link, then the text without it" was written out three times (logged-out hand-off,
  `share_composer_url()`, `render_composer_form()`). *Done:* `share_fields()`.

### Kept on purpose

- Options, AJAX and `admin-post` actions, nonces and stylesheet classes all match (classes built from
  a prefix, such as `bs-embed--{provider}` or `bitstream-gallery-{n}`, and theme classes styled on a
  bit's page are used). `BitStream_Colors::reset_cache()` and `contrast_ratio()` are only called by
  tests; they are small and keep the tests free of reflection.
- The browser copy of the share rule in `bitstream-composer.js` stays: files shared through the
  service worker never reach the server as a share.

## 5l. Twelfth pass: one helper per job (audit 2026-12-16)

Found by listing functions defined in more than one script, every direct `fetch()` and hand-made
status or escaping code, and the composer's request reading. Line numbers are as of commit `58e8b4e`.

**Done 2026-12-16**: all items below. Backend 433/433, desktop E2E 62/62 (new: "a shared link keeps
its own %-escapes", "clearing a status message hides its box"), mobile 2/2.

### Bugs caused by this

- [x] **Shared links lost their %-escapes.** The composer read `shared_url`/`shared_title`/
  `shared_text` itself and ran `urldecode()` on values PHP had already decoded (a left-over from
  when the share link was built without encoding). `https://example.com/?q=a%26b` reached the
  composer as `?q=a&b`. 3.4.1 broke the same links another way (unencoded query values). *Done:* the
  composer uses `BitStream_PWA_Manager::read_share_request($_GET, 'shared_')`, the same reader as
  the share target and the shortcut, which decodes nothing.

### Same job, two ways

- [x] The composer's modal status box and the rebit popover status set `.is-error`/`.is-success`
  and cleared themselves by hand, because `BitStream.setStatus()` marked an empty message as a
  success (which shows an empty box for `.bitstream-modal-status`). *Done:* `setStatus()` clears
  both classes for an empty message; the composer calls it for every status line.

### Kept on purpose

- Direct `fetch()` calls that do not fit `BitStream.ajax()`: Load more (HTML reply), the push
  subscription (JSON body), the block editor script (does not load `bitstream-ajax.js`), and static
  files (emoji data, icon catalogue, cached share images, the feed check).
- `getTextContent()` and `setCaretOffset()` in `bitstream-editor.js` each walk the editor, for
  different results; the timeline and cropper `setStatus()` are one-line wrappers naming their
  status element.
- All AJAX handlers check their nonce the same way (`check_ajax_referer(..., 'nonce')`), and all
  HTML escaping in scripts goes through `BitStream.escapeHtml()`.

## 5m. Thirteenth pass: URL parameters (audit 2026-12-16)

Found by counting every `$_GET` key read in `includes/` and comparing the readers of each.
Line numbers are as of commit `b881c04`.

**Done 2026-12-16**: all items below. Backend 435/435, desktop E2E 62/62, mobile 2/2.

### Bugs caused by this

- [x] **Hashtag links inside bits.** `linkify_hashtags()` read the type, month and search filters
  from `$_GET` itself and added them with `add_query_arg()`, while the sidebar builds the same links
  with `BitStream_Feed_Sidebar::url()`. So the in-bit links dropped the mood filter, cut a search
  containing "&", and lost every filter in bits added by Load more (which sends `filter_*` fields).
  Already in 3.4.1. *Done:* the filters come from `BitStream_Feed_Query::read_filters()` (`$_GET` or,
  during Load more, `$_POST`) and the link from `BitStream_Feed_Sidebar::url()`.

### Repeated

- [x] `render_feed()` read `highlight_bit` twice. *Done:* once.
- [x] The composer section printed `class="bitstream-composer bitstream-composer"`. *Done:* once.

### Kept on purpose

- `composer_tab`, `post_type` and `post` are read by unrelated screens (the wp-admin "Add New"
  redirect, the block editor, the composer); every other parameter has one reader.

## 5n. Fourteenth pass: code that never runs (audit 2026-12-16)

Found by matching post/user meta keys, transients and scheduled events against their readers and
writers (all match), listing click selectors handled by more than one script, and listing CSS
declarations that a later rule for the same selector overrides (or an `!important` one beats).
Line numbers are as of commit `e57a961`.

**Done 2026-12-16**: all items below. Backend 437/437, desktop E2E 62/62 (the media test now also
opens the lightbox from the composer preview), mobile 2/2. Computed styles on the feed (desktop,
mobile, signed in and out) and the Scheduled/Drafts screens are the same before and after (the only
differences are images still loading, in both directions).

### Same job, two ways

- [x] The lightbox's page-wide click handler had a branch for composer preview items, but the
  uploader binds the preview itself, opens the lightbox and stops the click, so the branch never
  ran. *Done:* removed; the uploader's handler (which also keeps the click from the composer) stays.

### CSS declarations that never apply

- [x] `.bit-card` was set up in two top-level rules: the later one's `border` and `max-width` lost
  to the earlier `!important` ones, and both set `margin`, `width` and `box-sizing`. *Done:* each
  property once.
- [x] `.bitstream-quoted-preview img` / `.bit-card-quoted-nested img` repeated the card image rule
  word for word; the quoted video rule repeated it except for the margin. *Done:* the image rule is
  gone and the video rule keeps only its margin.
- [x] `.bitstream-composer-scheduled-info` and `.bit-timestamp` each had a second rule overriding
  the first (`flex`, `cursor`). *Done:* one rule each, with the value that applied.
- [x] On phones, `.bitstream-feed-layout` padding (0.5rem, then 0 a few lines later) and `.bit-card`
  `max-width` were set twice in the same media query. *Done:* once.
- [x] `bitstream-embeds.css`: the media, player and audio image rules repeated the width, height and
  corner values the `!important` rule at the top already forces. *Done:* removed.

### Kept on purpose

- `.bitstream-settings table th` after `th, td`, and `.bit-rebit-label img.bs-embed-logo` after the
  shared logo rule: a shared rule, then one override.

## 5o. Fifteenth pass: copied blocks (audit 2026-12-16)

Found by comparing every run of six normalized lines (strings and numbers blanked) across the PHP
and JS files. Line numbers are as of commit `f5bb299`.

**Done 2026-12-16**: all items below. Backend 437/437, desktop E2E 63/63 (new: "the submit button
names what it will do"), mobile 2/2.

### Bugs caused by this

- [x] **The composer's button label.** Thirteen places set the submit button's text, each with its
  own rule: removing the quote gave "Publish Rebit", removing the link left it there, attaching a
  link or clearing a schedule on a new rebit gave "Post Bit", and the label for an edited bit was
  decided twice (before and after its data loaded). Already in 3.4.1. *Done:* `updateSubmitLabel()`
  holds the rule and `syncPreviewArea()`, which runs after every composer change, calls it.

### Copied blocks

- [x] `fetchAndAttachRebit()` attached the link with the same eleven lines in its success and
  failure paths. *Done:* one local `attach(editable, message)`.
- [x] The shared-image capture drew the same play button for videos and embeds. *Done:*
  `sharePlayOverlay()`.
- [x] Bluesky, Instagram, Threads and TikTok each had `matches($url) { return self::parse_url($url)
  !== null; }`. *Done:* the base provider answers for any provider with a static `parse_url()`.

### Kept on purpose

- Hook lists (`add_action` blocks, `require_once` lists), the cropper's eight handles, and the
  sidebar and mobile search screen, which print the same filter blocks with different wrappers
  through `BitStream_Feed_Sidebar`.

## 5p. Sixteenth pass: smaller copies (audit 2026-12-16)

The 5o scan with four-line windows. Line numbers are as of commit `1c8ea98`.

**Done 2026-12-16**: all items below. Backend 440/440, desktop E2E 64/64 (new: "leaving with an
unsent new bit sends it as an auto-draft"), mobile 2/2.

### Copied blocks

- [x] The composer built its save request three times (Save Draft, the leave-page auto-draft and
  publishing), each with its own copy of the "quote → bit, link → rebit" rule. *Done:*
  `requestType(state)` and `composerRequest(state, type)`; publishing adds only its bare-URL rule.
- [x] `build_media_markup()` built the image tag (full URL, alt, `?t=` cache buster) for single
  images and again for gallery items. *Done:* one builder (the buster is added with
  `add_query_arg()`).
- [x] `get_best_preview_url()` and `get_highest_res_web_url()` each looped over image sizes to find
  the first the image has. *Done:* `first_size_url()` (the unregistered `scaled` size is dropped).

### Markup

- [x] Gallery items past the fourth were hidden with an inline `display: none` next to a
  `bitstream-gallery-item-hidden` class that had no CSS, and every image or video carried a
  `data-mime` of `image/jpeg` or `video/mp4`, which the lightbox works out from the tag anyway.
  *Done:* the class is styled and the inline style and `data-mime` are gone (bits saved before keep
  theirs, which still work).

### Kept on purpose

- The media session `play`/`pause`/`ended` listeners and the cropper's pointer/mouse/touch
  listener pairs: one line per event.

## 5q. Seventeenth pass: what modules offer each other (audit 2026-12-16)

Found by listing every `window.BitStream.*` export and member against its callers, the registered
scripts and styles against their users, the `@keyframes` against their animations, the z-index
values against the ladder, and the AJAX error messages. Line numbers are as of commit `10d36e6`.

**Done 2026-12-16**: all items below. Backend 442/442, desktop E2E 64/64, mobile 2/2.

### Unused

- [x] `bitstream-js` depended on jQuery for one `jQuery(document).ready()` wrapper inside
  `bindTimelineEvents()`, which already runs after `DOMContentLoaded`. *Done:* the wrapper and the
  dependency are gone; visitors' pages no longer load jQuery for BitStream (signed-in pages still get
  it from the media library). In the changelog under "Changed".
- [x] Exports nothing calls: `Editor.getTextContent`/`setTextContent` (the same as
  `getEditorValue`/`setEditorValue`), `Media.getExistingAttachmentIds`, `getPreviewElement`,
  `renderMultiplePreviews`, `Lightbox.open`, `close`, `openWithVideo`, `Cropper.close` and
  `BitStream.setColorScheme`. *Done:* removed from the namespaces (the functions stay where they are
  used inside their file).

### Same message, two wordings

- [x] The push subscription rate limit answered "Too many requests", the like rate limit "Too many
  requests. Please try again later.". *Done:* the second wording for both.

### Documentation

- [x] The z-index ladder in `bitstream.css` (and its copy in AGENTS.md) lacked the composer
  popovers, emoji picker, hashtag autocomplete, icon picker, desktop modals and share popover.
  *Done:* listed.

### Kept on purpose

- `BitStream.parseColor()` / `contrastText()` (used by the colour-parity test), every registered
  script and style, all seven `@keyframes`, and "Insufficient permissions." as the one permission
  message.

## 5r. Eighteenth pass: rules with the same declarations (audit 2026-12-16)

Found by grouping the rules in `bitstream.css` by their declarations (same media query, same
properties and values) and checking each group in the browser: computed styles of every element on
the feed, Settings, Scheduled and Drafts, desktop and mobile, before and after. Line numbers are as of
commit `e003764`.

**Done 2026-12-16**: all items below. Backend 444/444, desktop E2E 64/64, mobile 2/2.

### Same declarations, written twice

- [x] `.bitstream-schedule-custom-row label` and `.bitstream-rebit-popover-row label`, the composer
  modal input focus and the Settings text input focus, `.bitstream-composer-scheduled-actions` and
  `.bitstream-rebit-item-actions`, `.bitstream-mobile-screen-close` and
  `.bitstream-bottom-sheet-close` (mobile), `.bitstream-settings-actions` and
  `.bitstream-settings-subscribe`. *Done:* one rule each, with both selectors.
- [x] The composer preview's thumbnails had their own `img`/`video` rule, the same `!important`
  declarations as the uploader's `.bitstream-media-preview-item img, video` rule that already applies
  to them. *Done:* removed.

### Kept on purpose

- `.bitstream-composer-modal-header h3` and `.bitstream-rebit-drawer-header h3`: the same
  declarations, but moving the first next to the second makes it win over a later header rule, which
  turned a modal title the accent colour.
- `style.display` and `hidden` both show and hide elements in the scripts; changing one to the other
  needs CSS for each element, and the two work the same.

## 5s. Nineteenth pass: checks that are always true (audit 2026-12-16)

Found by listing every `class_exists()`, `method_exists()`, `function_exists()` and `defined()` in
the PHP and checking what it can see. `load_includes()` loads every BitStream class on
`plugins_loaded`, before any request, activation or deactivation code runs. Line numbers are as of
commit `e003764`.

**Done 2026-12-16**: all items below. Backend 445/445, desktop E2E 64/64, mobile 2/2.

### Checks for classes that are always loaded

- [x] 42 `class_exists('BitStream_…')` checks in `bitstream.php`, the AJAX handlers, shortcodes,
  settings actions, PWA manager, content display, link data, admin interface and embeds, each with a
  fallback that never ran (some different from the real value: `'/bitstream/'` as the service
  worker scope, `#2c6e49` as the theme colour, `home_url('/')` as the redirect).
  `render_nested_quoted_card()` checked for its own class. *Done:* removed; a backend test keeps them
  out.

### Other checks that are always true

- [x] `defined('BITSTREAM_VERSION')` (defined at the top of `bitstream.php`), `method_exists()` on
  the `WP_Query` that `posts_search` passes and on the components the activation hook calls,
  `is_object($wpdb)` around the archive query, `function_exists('getimagesizefromstring')` (part of
  PHP) and `class_exists('WP_Http')` (always loaded by WordPress). *Done:* removed. The archive query now falls back to
  no months when the database fails, instead of an error.

### Kept on purpose

- The `class-wp-oembed.php` include before `_wp_oembed_get_object()` (WordPress's own pattern),
  `function_exists('wp_get_global_settings')` (WordPress 5.9; BitStream supports 5.8), and the
  checks for PHP extensions (OpenSSL, GD, Imagick, mbstring, DOM, fileinfo).
- `function_exists()` around `bitstream_comment_callback()` and `bitstream_render_card()`, so a
  theme can replace them; `method_exists(static::class, 'parse_url')` in the embed provider base
  (some providers have no `parse_url()`); `defined('BITSTREAM_NIGHTLY')`/`BITSTREAM_BETA` (set only
  on test sites); the Imagick `autoOrient()` check (older Imagick lacks it).

## 5t. Twentieth pass: checks for modules that are always loaded (audit 2026-12-16)

Found by listing every `window.BitStream && …` and `typeof window.BitStream.X?.y === 'function'` in
the scripts and checking when `y` is attached. `bitstream-js` depends on every module, so each one is
loaded on any page with BitStream's scripts. Line numbers are as of commit `e003764`.

**Done 2026-12-16**: all items below. Backend 446/446, desktop E2E 64/64, mobile 2/2.

### Checks that are always true

- [x] About 40 checks in the composer, editor, lightbox, uploader, timeline and `bitstream.js` for
  `BitStream.Editor`, `Media`, `Lightbox`, `UI` and `Timeline.parseEmojis` /
  `showDiscardConfirmation`, which their files attach when they load, and for the five modules
  `bitstream.js` starts. Six of them came with fallbacks that never ran (setting `textarea.value`
  instead of the editor's value, `document.execCommand` instead of `insertAtCaret`). *Done:* removed;
  a backend test keeps them out.
- [x] `Cropper.open` (also attached when its file loads) was checked three times before opening
  the cropper, twice with an "Image cropper is unavailable." message that could not show. *Done:*
  removed.
- [x] 22 `typeof fn === 'function'` checks in the composer and timeline for their own functions
  (`openModal`, `setStatus`, `togglePopover`, `closeAllPopovers`, `fetchAndAttachRebit`,
  `exitMoodEditMode`, `closeAllBsEmojiPickers`, `parseEmojis`), which are declared in the same
  scope. Six came with fallbacks that never ran: opening the composer by syncing the bottom nav and
  showing a link preview without attaching it. *Done:* removed.

### Kept on purpose

- `renderRebitLivePreview`, `updateModalImagePreview`, `openRebitMetaEditor` and
  `closeRebitMetaEditor` are assigned partway through the composer's set-up, so their checks stay.
- `Timeline.syncBottomNav`, `closeMore` and `closeSearch` are attached when the timeline starts,
  which is after the composer starts, and the composer can call them before that.
- `Composer.openEdit`, `openQuote`, `closeModal` and the others are attached only when the page has a
  composer, which visitors don't.

## 5u. Twenty-first pass: data read before it is printed (audit 2026-12-16)

Found while checking the `window.bitstream_ajax` guards of 5t. WordPress prints a script's localized
data just before that script's own tag, so `bitstream_ajax` comes after every module `bitstream-js`
depends on. A module that reads it when its file loads gets nothing. Line numbers are as of commit
`e003764`.

**Done 2026-12-16**: all items below. Backend 447/447, desktop E2E 64/64, mobile 2/2.

### Read too early (both new in 4.0, so not in the changelog)

- [x] `bitstream-uploader.js:15-16` read `media_types` and `max_media` when it loaded, so the
  extension list was always empty. A file the browser gave no type got none, and a pasted file with
  no name was always named `.jpg`/`.mp4`. *Done:* read when used.
- [x] `bitstream-embeds.js:15` read the "Show more"/"Show less" strings when it loaded, so they were
  never translated. *Done:* read when used.
- [x] A backend test checks that no module reads `bitstream_ajax` in a top-level declaration.

### Kept on purpose

- The `window.bitstream_ajax && …` checks inside functions. They run after the data is printed and
  are always true, but removing them would touch some 25 lines for no change in behaviour.

## 5v. Twenty-second pass: last copies (audit 2026-12-16)

Found by running the copy finder again after 5r-5u with a five-line window. Line numbers are as of
commit `6499731`.

**Done 2026-12-16**: all items below. Backend 449/449, desktop E2E 64/64, mobile 2/2.

### Same job, two places

- [x] `get_best_preview_url()` and `get_highest_res_web_url()` (`class-ajax-handlers.php:1084`,
  `:1128`) each looked up the original URL and the MIME type again and returned early for videos.
  Their only caller, `attachment_payload()`, already has both. *Done:* it checks once and calls
  them only for images.

### Kept on purpose

- The desktop sidebar and the mobile Search screen print the same filter sections
  (`class-shortcodes.php:1103`, `:1304`) through the same `BitStream_Feed_Sidebar` methods. Only
  the wrappers differ.
- Threads and Instagram start `parse_url()` with the same two lines (host check, path); the
  patterns differ.
- The timeline's `play`, `pause` and `ended` handlers for media sessions, and the composer's Save
  Draft and submit handlers, look alike but do different things.

---

## 6. Speed, smoothness and glitches (audit 2026-12-17)

Measured on the dev site as a logged-out visitor: the server rendered the feed in ~34 ms with 26
queries (fine), but every BitStream page loaded 29 scripts and 17 stylesheets (~660 KB unminified),
mobile layout shift was 0.37 ("poor" is > 0.25), and long-open pages broke after their nonces
expired. All fixed 2026-12-17; backend tests "Speed and smoothness", E2E `23-speed-and-smoothness`.

- [x] **Visitors downloaded the writer's tools** (composer, cropper, uploader, editor, settings:
  ~300 KB JS, ~125 KB CSS). *Fixed:* reading / writer / admin lists in `bitstream.php`; visitors'
  BitStream files went from 661 KB to 264 KB (source), 117 KB minified.
- [x] **No minified build.** *Fixed:* `tools/build/assets.mjs` bundles each list into the release
  zip only (a development copy keeps loading the sources, so bundles can never be stale).
- [x] **Work on every page of the site**: `bitstream_ajax` (10 nonces, settings) was built on every
  front-end and admin page; with no `[bitstream]` page, `get_feed_page_url()` read every page and
  post on every request (the "not found" result was never saved). *Fixed:* data only where
  `bitstream-js` loads; one LIKE query; the fallback address is cached too.
- [x] **Infinite scroll pushed the footer down on screen** (mobile CLS 0.37): loading started 100 px
  before the end. *Fixed:* 1 500 px ahead, spinner, re-check after each page, retry after errors.
  Mobile CLS now 0, desktop 0.03 (was 0.07).
- [x] **Load More repeated or skipped bits** when one was posted or deleted while reading (page
  numbers), and never removed duplicates. *Fixed:* continues after the last bit shown
  (`before_id`, ties by ID); duplicates skipped.
- [x] **Expired nonces in long-open pages / the installed app**: everything failed with "-1".
  *Fixed:* `bitstream_refresh_nonces` + one automatic retry; refresh when returning after 6 hours.
- [x] **One lost chunk failed a large upload.** *Fixed:* up to 4 retries with backoff.
- [x] **Upload chunks in a public folder** with no index / deny rules. *Fixed.*
- [x] **Installed app: no network timeout** (blank screen on weak connections), no navigation
  preload. *Fixed:* saved feed after 4 s; preload enabled.
- [ ] Hosting (not the plugin): the dev site serves HTTP/1.1 without `Cache-Control` on static
  files. Enable HTTP/2 and long-lived caching of versioned assets in nginx.

## 7. Security audit: unauthorised access (2026-12-19)

Method: every entry point again (AJAX incl. `nopriv`, REST, share target, `admin-post`, service
worker, cron), output escaping, SQL, file writes/deletes, outbound HTTP, the JS sinks (`innerHTML`),
and the dev site from outside (what the web server serves from the plugin folder). Nothing in the
plugin code gives a logged-out visitor access; the serious hole was in the dev setup.

### Critical — dev site (contained 2026-12-19)

- [x] **The saved admin login was downloadable.** The dev site serves the whole repo as the plugin
  folder, so `https://<dev site>/wp-content/plugins/bitstream/tests/.auth/admin.json` (Playwright's
  saved session, file mode 644) returned the `test_admin` **administrator** cookies to anyone: full
  admin, and from there code execution. *Contained:* the session was destroyed server-side, the file
  removed; `tests/e2e/global-setup.ts` now saves it as 600 in a 700 folder (403 over HTTP). The
  nginx logs kept (14 rotations) show no request for it except this audit's.
- [x] **Other dev files were served** from the plugin folder: `.git/` (config, index, logs,
  packed-refs → the source and history), `docker-compose.dev.yml` (DB passwords, proxy layout),
  `dev-env/proxy.py`, `node_modules/`, `AUDIT.md` (this list of weaknesses). `tests/.env` is only
  safe because it happens to be mode 600. Fix in nginx for the dev vhost, e.g.
  `location ~ ^/wp-content/plugins/bitstream/(\.git|tests|tools|dev-env|node_modules|docker-compose|AUDIT\.md|CONTRIBUTING\.md|AGENTS\.md|ARCHITECTURE\.md) { return 404; }`
  plus a general `location ~ /\.(?!well-known) { deny all; }`. (The release zip is clean.)
  *Fixed 2026-12-19 in the nightly vhost (`return 404` for dotfiles and those paths).*

### Medium

- [x] **Anyone can fill the push list** (`bitstream_save_push_subscription`, `nopriv`, no nonce by
  design): 20/hour per IP, but up to 5 000 entries, after which real readers get "Subscription limit
  reached". Fake endpoints on an allowed host (e.g. `fcm.googleapis.com/fcm/send/<junk>`) can answer
  400/403 (not checked against each service), which are never pruned (only 404/410 are), so they stay forever and every publish sends
  them a request. Fix: also drop a subscription after N consecutive 400/403 answers (or a 400
  saying the token is invalid); count the rate limit per IPv6 /64 (next item).
- [x] **Rate limits count each IPv6 address separately** (`BitStream_Rate_Limit::client_id()`); any
  IPv6 client has a /64 (2^64 addresses), so the push, share-hand-off and anonymous-like limits do
  not hold. Key IPv6 by its /64 prefix.
- [x] **No clickjacking protection from the plugin.** Feed pages hold logged-in actions (delete a
  bit, publish, Settings → *Reset everything*). WordPress only sends `X-Frame-Options` for wp-admin
  and the login page, and its auth cookies have no `SameSite`, so a site without that header at the
  server (the dev site has it from nginx) can be framed. Call `send_frame_options_header()` on
  BitStream requests for logged-in users.
- [x] **Editing a private bit in the composer publishes it** (`resolve_save_status()`): any status
  other than draft/publish/scheduled is saved as `publish` with the current date. Keep `private`
  (and refuse `pending`/`trash`) when editing.

### Low / hardening

- [x] `BitStream_Share_Images::clear_share_image_cache()` unlinks whatever path its post meta holds
  (also built from the URL meta with `str_replace`, so `../` works). The keys are protected (`_`), so
  only code can set them today; check the real path is inside `uploads/bitstream-shares/` first.
- [x] If a site adds SVG to its upload types, the composer accepts `image/svg+xml`
  (`BitStream_Media::allowed_media_mimes()`), which is script-capable when opened directly. Leave
  SVG out: the composer only needs photos and videos.
- [x] `bitstream_rebit_url` (REST meta) has no `sanitize_callback` and its `auth_callback` ignores
  the post. Core's post-level `edit_post` check and `esc_url` on output keep it safe; add
  `esc_url_raw` and `current_user_can('edit_post', $object_id)` anyway.
- [x] Logged-in users (any role, e.g. Subscribers if registration is open) can find which
  password-protected bits contain a word through search (same as core: only logged-out searches
  exclude them). Exclude protected bits from searches by users who cannot edit them.
- [x] The service worker keeps the logged-in feed (draft list, nonces) until an explicit logout; a
  session that simply expires leaves it, and on a shared device the next person can see it briefly on
  a slow connection. Purge it when the page loads logged out with a cached logged-in copy.
- [x] Anonymous likes accept requests with no `Sec-Fetch-Site`/`Origin`/`Referer` (scripts), bounded
  only by the per-IP limit above.
- [x] Hashtag autocomplete puts `m.tag` in `data-tag` without escaping (`bitstream-editor.js`); safe
  only because tags match `HASHTAG_NAME`. Escape it.

*All fixed 2026-12-19, with backend tests "Audit7" (13). Backend 562/562, desktop E2E 72/72, mobile 2/2.*

### Checked and fine

- Every state-changing AJAX action checks a nonce and a capability, and object-level permission
  (`edit_post` / `delete_post` / attachment claim rules) where it acts on one post.
- All SQL with input is prepared; search terms are `esc_like`'d.
- Outbound HTTP (OG, embeds, crop import via `download_url`, push) is SSRF-safe; uploads are limited
  to image/video types checked by WordPress; chunk folders are per user and sanitized.
- Bit text, comments, cards, RSS and embed HTML are escaped or `wp_kses`'d; no reflected
  parameters are printed unescaped; settings need `manage_options` + nonce and redirect safely.
- The public REST route and notification endpoint only return published, unprotected bits.

## Plan

**Phase 1 — security** *(done 2026-12-15)*: C1–C4 and all High items above, with 28 new backend
tests (`Security hardening` section of `tests/backend/run-backend-tests.php`; verified to fail on the
old code). Backend 271/271, desktop E2E 49/49, mobile 2/2.

Phase 1 design notes:
- Media: users may *reference* any attachment they can read (as in the WordPress media library) but
  only *claim* (re-parent, delete with the bit, crop-and-delete) attachments they can edit, or that
  already belong to the bit being edited.
- Contributors get an error when publishing/scheduling rather than an automatic switch to "pending".
- Push subscribe still has no nonce (cached pages would break it); the host allow-list removes the SSRF
  and the rate limit bounds flooding.

**Section 3 — medium items** *(done 2026-12-15)*: all items above, with 35 new backend tests
(`Audit section 3` section) and E2E `17-settings-forms.spec.ts`. Backend 306/306, desktop E2E 50/50,
mobile 2/2.

**Phase 2 — release readiness**: `readme.txt`, licence, `uninstall.php`, text domain; commit tests and
add CI (PHPCS WordPress standard, PHPStan, Playwright).

**Phase 3 — rewrites**: per-feature controllers (ideally REST routes with `permission_callback`)
instead of the AJAX monolith; templates instead of HTML-in-PHP; hashtags as a taxonomy and own `bit`
capabilities; split `bitstream.css` and the large JS files; `wp.i18n`.
