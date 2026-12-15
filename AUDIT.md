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

## 4. Release blockers (packaging & WordPress.org)

- [ ] No `readme.txt`, no `LICENSE`, no `License:` header in `bitstream.php`; `README.md` is excluded
  from the zip, so the shipped plugin has no readme or licence at all.
- [ ] No `uninstall.php` (options, user meta, post meta, transients, `bitstream-shares/`,
  `bitstream-chunks/`, cron events stay). Deactivation leaves the push cron.
- [ ] Test suite not in git (`tests/`, `package.json`, `playwright.config.ts` are git-ignored); tests
  assume the local Docker stack and `nightly.chaozz.ar`; no CI.
- [ ] `/bitstream/` path hard-coded ~65 times (PHP, JS, SW, manifest).
- [ ] i18n: no `load_plugin_textdomain`, ~115 translatable strings, JS strings hard-coded English,
  no `wp.i18n`.
- [ ] `Requires at least: 5.8` is untested (colour resolution uses 5.9+ APIs).

## 5. Code quality & maintainability

- [ ] Monoliths: `bitstream.css` (9.7k lines), `bitstream-composer.js` (4.2k), `bitstream-timeline.js`
  (3.7k), `class-ajax-handlers.php` (3k), `class-shortcodes.php` (2.8k, mostly HTML-in-PHP).
- [ ] Duplication: three near-identical edit-data handlers (`get_draft_data`, `get_post_data`,
  `get_post_edit_data`); media-stripping regex ×3; bit/rebit save branches; extension guessing ×3.
- [ ] Dead code: `get_youtube_video_id_from_url`, `assign_attachment_to_bit`,
  `render_timeline_edit_modal`, `render_settings_moods`.
- [ ] Project rules not followed in older code: 177 hex colours in PHP, 46 in `bitstream.css`
  (e.g. `#dc3545`), 168 inline `style=` in PHP, 10 inline `<script>` blocks.
- [ ] Debug noise: 47 `error_log`, 80 `console.log`.
- [ ] Hashtags stored as post meta and filtered with `LIKE '%#tag%'`; should be a taxonomy. First
  page load after install re-indexes every bit in one front-end request.
- [ ] Scale: `is_attachment_used` full-table `LIKE` per attachment; weekly cleanup loads every
  attachment (`posts_per_page => -1`); synchronous push sending.
- [ ] Minor DOM-XSS hardening: mood names via `innerHTML` (`bitstream-composer.js`) → `textContent`.
- [ ] `bit` post type uses the `post` capability type; give it its own capabilities.

---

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
