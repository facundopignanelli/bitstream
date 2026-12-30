# BitStream Architecture Index & Detailed File Directory

This index serves as the primary map for understanding the backend and frontend architecture of the BitStream WordPress plugin. It outlines how components interact and provides a detailed file-by-file breakdown to assist in targeting modifications.

---

## 1. Core Entry Point

### [bitstream.php](bitstream.php)
* **Description**: The primary entry file for the BitStream plugin. It handles plugin bootstrapping, constants definition, global assets registration, and core helper functions for rendering posts.
* **Component Interactions**: Loads all required files from the `includes/` directory and instantiates their classes within `BitStream_Plugin`.
* **Classes & Functions**:
  * `BitStream_Plugin`: Core class handling lifecycle and boot.
    * `__construct()`: Hooks into `wp_enqueue_scripts`, `admin_enqueue_scripts`, and `plugins_loaded`.
    * `init()`: Runs initialization steps, loads files via `load_includes()`, and instantiates components via `init_components()`.
    * `strip_image_metadata_on_upload($metadata, $attachment_id)`: Strips image metadata (EXIF/GPS) from BitStream uploads only (`is_bitstream_upload()`; filter `bitstream_strip_image_metadata`): the attached file, `original_image` (WordPress's kept original of large photos) and generated sub-sizes. GIFs are skipped.
    * `is_bitstream_upload($attachment_id = 0)` (static): True while a BitStream AJAX action runs (`wp_ajax_bitstream_*`), for the share target (`bitstream_before_share_upload` action fired), media-modal uploads on BitStream pages (`bitstream_upload` plupload param, only with a valid `media-form` nonce), or attachments whose parent is a bit.
    * `strip_metadata_from_file($file_path)`: Uses `Imagick` (preferred; auto-orients single images, strips every frame of animated images) or `GD` (fallback) to clean metadata from JPEGs, PNGs, and WebPs.
    * `register_global_assets()`: Registers every script and style once; loaders only enqueue `bitstream-css` and `bitstream-js`. Files come from the ordered lists `STYLE_PARTS` / `WRITER_STYLE_PARTS` and `READER_SCRIPTS` / `WRITER_SCRIPTS` / `ADMIN_SCRIPTS` (one-line constants, also read by [tools/build/assets.mjs](tools/build/assets.mjs)). Visitors get the reading parts only: `bitstream-css` leaves out `WRITER_STYLE_PARTS` unless `is_writer()`; `bitstream-js` (bitstream.js, after the other reading scripts) is followed by `bitstream-writer` (composer, cropper, uploader, editor) and `bitstream-admin` (settings), which `enqueue_role_scripts()` adds. In the release zip, `use_bundles()` registers the same handles from the minified files in `assets/build/` instead.
    * `is_writer()` (static): Logged in with `edit_posts` (filter `bitstream_load_writer_assets`): gets the composer's styles and scripts.
    * `use_bundles()` (static): The minified bundles exist (release zip only) and `SCRIPT_DEBUG` is off (filter `bitstream_use_asset_bundles`).
    * `script_handle($file)` (static): Handle of a source script (`bitstream.js` → `bitstream-js`, `composer-edit.js` → `bitstream-composer-edit`, `bitstream-timeline.js` → `bitstream-timeline`).
    * `enqueue_role_scripts()`: Just before scripts print, if `bitstream-js` is enqueued: localizes `bitstream_ajax` (so other pages build no nonces) and enqueues `bitstream-writer` / `bitstream-admin` for writers / administrators.
    * `filter_upload_mimes($mimes)`: For BitStream uploads only, adds the video formats in `BitStream_Media::EXTRA_VIDEO_MIMES` for the composer and PWA Web Share Target.
  * `bitstream_component($name)`: The plugin's own instance of a component (`'content_display'`, `'pwa_manager'`, `'admin_interface'`, …), or null. Use it instead of `new BitStream_*()`, which would register every hook again.
  * `bitstream_asset_version($relative_path)`: `BITSTREAM_VERSION . '.' . filemtime()` for a plugin file, used as every asset's version string.
  * `bitstream_lower($text)`: Lower case for any script (`mb_strtolower()` when PHP has it).
  * `bitstream_vendor($library, $key = 'version')`: Returns bundled third-party library info (`version`, `package`) from the generated [includes/vendor-manifest.php](includes/vendor-manifest.php). Used for asset version strings and localized vendor URLs.
  * `bitstream_vendor_url($library, $file)`: Public URL of a file in `assets/vendor/<library>/`, with `?ver=<library version>` for cache busting.
  * `bitstream_comment_callback($comment, $args, $depth)`: Delegation wrapper calling `BitStream_Comments::comment_callback($comment, $args, $depth)`.
  * `bitstream_render_card($post_id, $skip_content_filter, $options)`: Delegation wrapper calling `BitStream_Content_Display::render_card($post_id, $skip_content_filter, $options)`.
  * `bitstream_plugin_activate()`: Triggered on plugin activation; flushes rewrite rules, maps default domains, and schedules crons.
  * `bitstream_plugin_deactivate()`: Triggered on deactivation; calls `BitStream_Uninstaller::unschedule_events()` and flushes rewrite rules.
* **Registered Hooks**:
  * Action: `wp_enqueue_scripts` -> `register_global_assets` (priority 5)
  * Action: `admin_enqueue_scripts` -> `register_global_assets` (priority 5)
  * Action: `wp_print_scripts`, `wp_print_footer_scripts`, `admin_print_scripts`, `admin_print_footer_scripts` -> `enqueue_role_scripts` (priority 1)
  * Filter: `wp_generate_attachment_metadata` -> `strip_image_metadata_on_upload`
  * Filter: `upload_mimes` -> `filter_upload_mimes`

---

### [uninstall.php](uninstall.php)
* **Description**: Runs when the plugin is deleted from Plugins (guarded by `WP_UNINSTALL_PLUGIN`). The plugin is not loaded then: it loads only `class-files.php`, `class-share-images.php`, `embeds/class-embeds.php` and `class-uninstaller.php`, and calls `BitStream_Uninstaller::uninstall()`.

## 2. Backend Includes & Components ([includes/](includes/))

### [includes/class-addresses.php](includes/class-addresses.php)
* **Description**: Where BitStream lives on the site. Everything follows the page the feed is on: bits at `<feed page>/<slug>/`, RSS at `<feed page>/feed/`, shortcuts at `<feed page>/new-bit/`. No other file may build these addresses itself (a backend test looks for `/bitstream/` in the shipped code).
* **Component Interactions**: Reads the feed page from `BitStream_Shortcodes::get_feed_page_url()`. Used by `class-post-type.php` (bit rewrite slug), `class-rss-feeds.php`, `class-pwa-manager.php` (manifest, worker), the settings and the sidebar.
* **Classes & Functions**:
  * `BitStream_Addresses` (component `addresses`), all static except the hooks that answer a request:
    * `ENDPOINTS`: every address under the base (`feed`, `feed/bits`, …, `new-bit`, `new-rebit`) and its query.
    * `base()`: the path everything is under, for rewrite rules (`notes`, `about/notes`). `url($endpoint = '')`: a full address (`?bitstream_feed=…` with plain permalinks, `index.php/` where the site needs it). `path($url)`: an address without its host.
    * `follow_feed_page()`: At `init` 1, takes the feed page's path as the base (filter `bitstream_url_base`). The base stays as it is while the feed has no path of its own: no page yet (`DEFAULT_BASE`, `bitstream`), on the front page, plain permalinks. The option `bitstream_url_bases` holds the current base and up to `MAX_FORMER` former ones.
    * `add_rewrite_rules()` / `maybe_flush_rewrites()`: The rules of `ENDPOINTS`; rules are rebuilt once per plugin version and base (`bitstream_flushed_version`), which also prunes old flags (including 3.x's `bitstream_permalinks_flushed`). Does nothing while the plugin is being activated: `bitstream_plugin_activate()` saves the rules once, after all of them are registered, or the general bit rule would hide the feed and `new-bit` addresses. The manual way is Settings → Advanced → *Flush Rewrite Rules*.
    * `resolve_request($query_vars)`: `request` filter. The `bit` rewrite claims every address under the base; when no bit has that slug, `match_without_bits()` answers as WordPress would without it (pages under the feed page, posts of a category with the same name). RSS and shortcut addresses of a former base answer directly: feed readers and installed apps have them saved.
    * `redirect_old_address()`: On a "not found" page only, sends a former address of the feed or a bit to the current one (301, not cached, query kept). `current_url($url)` does the same for `url_to_postid()`, so rebits of this site's old links are still recognised.
    * `is_own_request()`: Whether the page being answered is at the base or below it, without being an unrelated page or post.
* **Registered Hooks**:
  * Action: `init` -> `follow_feed_page` (1), `add_rewrite_rules`, `maybe_flush_rewrites` (99)
  * Filter: `request` -> `resolve_request`
  * Filter: `url_to_postid` -> `current_url`
  * Action: `template_redirect` -> `redirect_old_address` (5)

### [includes/class-post-type.php](includes/class-post-type.php)
* **Description**: Establishes the core data structure of BitStream. Registers the custom post type and custom taxonomies, and modifies search queries.
* **Component Interactions**: Provides the data base for `class-shortcodes.php` and the AJAX endpoints in `includes/ajax/`.
* **Classes & Functions**:
  * `BitStream_Post_Type`: Class managing the 'bit' post type.
    * `__construct()`: Hooks into custom post registration, saving actions, comments default state, and search queries.
    * `register_post_type()`: Defines the labels, options, and REST attributes for the `bit` post type. The rewrite slug is `BitStream_Addresses::base()`, without the permalink structure's front; `'has_archive' => false` leaves that address to the feed page.
    * `auto_generate_title($post_id)`: Numbers bits per day (e.g., `Bit #2026-07-18:001`) when published, scheduled or private (never drafts/autosaves): highest number used that day + 1, under a MySQL named lock; 1000+ allowed.
    * `enable_comments($data, $postarr)`: Hook to open comments by default on newly created posts.
    * `is_bit_search_query($query)`: Helper to identify active search actions on the 'bit' custom post type.
    * `search_posts($search, $query)`: Replaces the search clause of Bit searches: each term (or `-term` exclusion) must match title, excerpt, content or one of `SEARCH_META_KEYS` (OG title/description, ReBit URL, mood) via an `EXISTS` subquery (content is also matched against the HTML-escaped term, since bit text is stored escaped: "R&D" finds `R&amp;D`); leaves out password-protected bits except for users who can edit others' bits (and each author's own), so search cannot reveal a locked bit's words.
* **Registered Hooks**:
  * Action: `init` -> `register_post_type`
  * Action: `save_post` -> `auto_generate_title`
  * Filter: `wp_insert_post_data` -> `enable_comments`
  * Filter: `posts_search` -> `search_posts`

### [includes/class-client-data.php](includes/class-client-data.php)
* **Description**: The data every BitStream script receives as `bitstream_ajax` (localized on `bitstream-js` by `BitStream_Plugin::enqueue_role_scripts()`, only on pages that load it, and on the block editor script).
* **Classes & Functions**:
  * `BitStream_Client_Data`
    * `NONCE_ACTIONS` / `nonces()` (static): The nonces the scripts use (`bitstream_ajax` key => nonce action), also sent fresh by `bitstream_refresh_nonces`.
    * `get_localized_data()` (static): Generates localized parameters (AJAX URLs, nonces, settings, `preset_moods` (`PRESET_MOODS`) and the user's moods, `sw_url` / `sw_scopes` from `BitStream_PWA_Manager`, `max_upload_bytes`, `upload_part_bytes` (how much one request may carry: 5 MB or PHP's own limit), `max_media` (`MAX_MEDIA`, 10), `media_types` (`media_types_by_extension()`), `is_logged_in`) for outputting to frontend scripts. Includes a `vendor` map (`emoji_data`, `fa_icons`, `html_to_image`) so scripts never hardcode library URLs or versions, and `font_awesome` (provider info from `BitStream_Font_Awesome::client_data()`).

### [includes/class-media.php](includes/class-media.php)
* **Description**: Static media helpers shared by uploads, the composer, crops and the PWA share target: accepted types and sizes, creating attachments, the attachment JSON, which attachments a user may use or claim, and the media markup stored in a bit.
* **Component Interactions**: Used by the classes in `includes/ajax/`, `BitStream_Bit_Media`, `BitStream_PWA_Manager` and `bitstream.php` (`filter_upload_mimes`).
* **Classes & Functions**:
  * `BitStream_Media`
    * Constants: `MAX_MEDIA` (10, sent as `bitstream_ajax.max_media`), `EXTRA_VIDEO_MIMES`, `WEB_IMAGE_EXTENSIONS`, `MAX_PARALLEL_UPLOADS` (5).
    * `get_valid_attachment_id($id, $context_post_id)` / `parse_attachment_ids($raw, $context_post_id)` (static): Attachment IDs the user may show in a bit (readable, or already attached to the bit being edited).
    * `can_claim_attachment($id, $post_id)` (static): Whether the user may take ownership of an attachment (re-parent it, let deleting the bit delete it): editable by the user, or already attached to that bit.
    * `create_attachment($file_path, ...)` (static): The one way BitStream turns a file into an attachment (type check against `allowed_media_mimes()`, HEIC → JPEG, metadata, `mark_as_bitstream_media()`); used by uploads, the share target, crops and rebit-image imports. `attachment_payload($id)` (static) is the one attachment JSON (`id, url, full_web_url, preview_url, width, height, mime`).
    * `max_upload_bytes()` (static): `max(wp_max_upload_size(), 256 MB)`, filterable with `bitstream_max_upload_size`. `allowed_media_mimes()` (static): WordPress's allowed types limited to `image/*` and `video/*`, never SVG (`create_attachment()` refuses it too). `media_types_by_extension()` (static): extension → MIME for those plus `EXTRA_VIDEO_MIMES`, sent to the browser. `WEB_IMAGE_EXTENSIONS`: types shown as they are (others, such as HEIC, through a JPEG size).
    * `get_best_preview_url($attachment_id, $fallback_url)`: Resolves highest-quality browser-safe preview image URL for media attachments. `get_highest_res_web_url()` gives the full-size web image (HEIC: largest JPEG size); both pick sizes with `first_size_url($attachment_id, $sizes)`.
    * `build_media_markup($attachment_ids)` (static): The media stored in a bit's content: one image (one image-tag builder with the `?t=` cache buster) or video, or a gallery whose items past the fourth carry `.bitstream-gallery-item-hidden` (styled in CSS; no inline styles or `data-mime`).
    * `filename_with_extension($filename, $mime)` (static): Adds the extension of an allowed MIME type (`.mp4` for unknown videos); shared by the uploader and the PWA share target.
    * `is_attachment_used($attachment_id, $exclude_post_ids)` (static): Whether an attachment is still referenced (as a parent, in a meta value or inline in post content: its exact `wp-image-ID` class or its file URL); media cleanup and crops only delete unused files. Posts of `usage_ignored_post_types()` do not count. Calls `used_attachment_ids()`.
    * `used_attachment_ids($attachment_ids, $exclude_post_ids)` (static): The same check for many attachments at once (weekly cleanup, Reset, deleting a bit): parents primed 200 at a time, one meta query per 500, post content read once in pages of 200 (narrowed with `LIKE` on the exact IDs/URLs for up to 20 attachments, otherwise on `wp-image-` and the uploads URL).
    * `usage_ignored_post_types()` (static): Post types that hold copies of posts (the ActivityPub plugin's `ap_outbox`, `ap_inbox`, `ap_tombstone`, `ap_post`, `ap_actor`); filter `bitstream_media_usage_ignored_post_types`.

### [includes/class-bit-media.php](includes/class-bit-media.php)
* **Description**: Which attachments belong to a bit: records them when the bit is saved and deletes BitStream uploads when it is permanently deleted.
* **Classes & Functions**:
  * `BitStream_Bit_Media`
    * `assign_attachments_to_bit($post_id, $attachment_ids)` (static): Records the bit's media; only claimable attachments are re-parented to the bit (others' media is shown, never taken over).
    * `cleanup_bit_attachments($post_id)` (static; `collect_bit_attachment_ids()` lists them): On bit deletion, deletes unused media whose parent is that bit (never borrowed media).
    * `handle_before_delete_post($post_id)`: Runs `cleanup_bit_attachments()` for bits.
* **Registered Hooks**:
  * Action: `before_delete_post` -> `handle_before_delete_post`

### [includes/class-share-images.php](includes/class-share-images.php)
* **Description**: Cached "share as image" cards.
* **Component Interactions**: Settings → Advanced, Reset and uninstall call `clear_all_share_images()`; the composer clears a bit's image when saving it.
* **Classes & Functions**:
  * `BitStream_Share_Images`
    * `clear_all_share_images()` (static): Deletes cached share-image PNGs and their meta (Settings → Advanced, Reset).
    * `handle_save_share_image()`: Receives client-side canvas-drawn cards (users who can edit the bit; decoded data must be a real PNG ≤ `MAX_SHARE_IMAGE_BYTES`, 8 MB), stores them in `/uploads/bitstream-shares/`, and links them via post meta.
    * `clear_share_image_cache($post_id)` / `clear_share_image_cache_for_quoters($post_id)` (static): Delete a bit's cached share image (and those of bits quoting it); run when a bit is saved, updated or permanently deleted. Only a `bit-ID-TIME.png` inside `uploads/bitstream-shares/` is ever unlinked (`is_share_image_file()`), whatever the meta holds.
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_save_share_image`
  * Action: `post_updated` -> `handle_post_updated`
  * Action: `save_post_bit` (20) -> `handle_save_post_bit`
  * Action: `before_delete_post` -> `handle_before_delete_post`

### [includes/class-uninstaller.php](includes/class-uninstaller.php)
* **Description**: Removing BitStream's data. Deleting the plugin removes settings, caches, temporary files, per-user data and scheduled events, and keeps bits and their media (Reset removes those). Needs nothing from the plugin but `BitStream_Share_Images` and `BitStream_Embeds`, so `uninstall.php` can load it alone.
* **Component Interactions**: Called by `uninstall.php`, by deactivation (`unschedule_events()`) and by Reset (`remove_site_data()`, `remove_user_data()`).
* **Classes & Functions**:
  * `BitStream_Uninstaller`
    * `CACHE_FOLDERS`: `uploads/bitstream-shares`, `uploads/bitstream-chunks`.
    * `uninstall()` (static): `remove_site_data()` on every site (multisite: each site in turn), then `remove_user_data()`.
    * `remove_site_data()` (static): Scheduled events, every `bitstream_*` option and transient (settings, push subscriptions and VAPID keys, ReBit mappings, colours, logs, caches), cached share images (`clear_all_share_images()`), the `CACHE_FOLDERS` with their contents, and the `rewrite_rules` option.
    * `remove_user_data()` (static): User meta starting with `_bitstream_` (custom moods, draft and scheduled counts).
    * `unschedule_events()` (static): The one list of BitStream's scheduled events (weekly media cleanup, push jobs, embed refresh/migration via `BitStream_Embeds::unschedule_events()`).

### [includes/class-activitypub.php](includes/class-activitypub.php)
* **Description**: Bits in the fediverse through the ActivityPub plugin (when it is active and `bit` is one of its post types). BitStream does not federate by itself; without the plugin none of these hooks runs.
* **Component Interactions**: Removes `BitStream_Single_Bit::single_bit_content` and `BitStream_Content_Display::display_quoted_content` from `the_content` while ActivityPub builds a bit's content, and puts them back after; uses `BitStream_Bit` (quote, rebit URL) and `BitStream_Hashtags::post_tags()`.
* **Classes & Functions**:
  * `BitStream_ActivityPub`
    * `content_template($template, $post)`: `[ap_content]` for bits (no "Bit #…" title, hashtags already in the text).
    * `before_content($post)` / `after_content($content, $post)`: Leave out the bit page card and quote card; then append `RE: <quoted bit URL>` (public quoted bits only) and the rebit's shared link (once).
    * `hashtags($tags, $post)`: Adds the bit's hashtags as `Hashtag` tags linking to their BitStream feed.
* **Registered Hooks**:
  * Filter: `activitypub_object_content_template` -> `content_template`
  * Action: `activitypub_before_get_content` -> `before_content`
  * Filter: `activitypub_the_content` -> `after_content`
  * Filter: `activitypub_transform_set_tag` -> `hashtags`

### [includes/class-likes.php](includes/class-likes.php)
* **Description**: Likes and their counts.
* **Classes & Functions**:
  * `BitStream_Likes`
    * `handle_like()`: Like/unlike. Logged-in users need the like nonce; logged-out visitors need none (cached pages) but must pass `BitStream_Share_Target::is_trusted_share_request()` and the `like` rate limit (60/hour per IP), and are identified by a random `bitstream_voter` cookie stored only as an HMAC. `apply_like($post_id, $identifier, $like)` (static) keeps one `_bitstream_like_voter` meta row per voter and recounts `_bitstream_likes` under a MySQL named lock; `migrate_legacy_likes()` converts the pre-4.0 `_bitstream_liked_by` array. `render_card()` adds `liked` to the button for the signed-in user who liked it; the timeline uses the returned `liked` and keeps `localStorage` only for logged-out visitors (cached pages).
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_like`, `wp_ajax_nopriv_bitstream_like`

### [includes/class-moods.php](includes/class-moods.php)
* **Description**: Preset and custom moods.
* **Classes & Functions**:
  * `BitStream_Moods`
    * `PRESET_MOODS`: The moods every composer offers (sent as `bitstream_ajax.preset_moods`).
    * `handle_save_custom_moods()`: Persists user-defined emotion overrides; the list arrives as `moods[]` ("emoji|emotion") with `mood_count`, and is refused when PHP dropped some (`max_input_vars`); a rename (`old_mood`, `new_mood`) updates the author's bits and clears `bitstream_emotion_counts`.
    * `maybe_save_custom_mood_to_list($user_id, $emoji, $emotion)` (static): Adds a mood used in a bit to its author's custom moods (called when a bit is saved).
    * `get_emotion_counts()` (static): Mood counts for the sidebar (published, unprotected bits; cached in `bitstream_emotion_counts`).
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_save_custom_moods`

### AJAX endpoints ([includes/ajax/](includes/ajax/))
* **Description**: One class per area, each registering its own `wp_ajax_*` hooks in its constructor (components created in `BitStream_Plugin::init_components()`: `composer_ajax`, `media_ajax`, `feed_ajax`, `link_preview_ajax`, `rebit_mappings_ajax`). Requests come from the scripts in `assets/js/` through `BitStream.ajax()`.

### [includes/ajax/class-composer-ajax.php](includes/ajax/class-composer-ajax.php)
* **Description**: Saving a bit or rebit (new, edited, draft, scheduled), loading a bit into the composer, and deleting a bit.
* **Component Interactions**: Uses `BitStream_Media`, `BitStream_Bit_Media`, `BitStream_Share_Images`, `BitStream_Moods`, `BitStream_Link_Data`.
* **Classes & Functions**:
  * `BitStream_Composer_Ajax`
    * `ensure_can_publish($post_status)`: Stops composer saves that would publish or schedule without the `bit` type's `publish_posts` capability (Contributors save drafts only).
    * `handle_submit_composer()`: Bit text is plain text: `bit_content` is unslashed and HTML-escaped (`htmlspecialchars`, quotes kept), so a `<` is kept and typed tags stay text (`BitStream_Bit::text()` decodes it back for editing).
    * `assemble_post_content($content, $attachment_ids)`: Appends media gallery markup to post content.
    * `persist_common_metadata($post_id, $author_id, $attachment_ids, $mood_emoji, $mood_emotion)`: Handles attachment ownership, mood meta, and post-count cache invalidation.
    * `build_composer_response($post_id, $is_update, $save_as_draft, $schedule, $item_label)`: Sends the composer's reply: `message`, `post_id`, `is_scheduled` (all the script reads; it then opens the feed or the Scheduled list).
    * `handle_submit_composer()`: Validates and saves incoming post submissions as published, scheduled, or drafts.
    * `handle_delete_post()`: Moves a bit the user may delete to the Trash (`wp_trash_post`); media is cleaned up by `handle_before_delete_post` when the Trash is emptied.
    * `read_link_fields($post_id)` (static; also used by the live rebit preview): The composer's link fields (title, description, image, removed flag, validated image attachment) for `BitStream_Link_Data`.
    * `handle_get_post_edit_data()`: Edit data for a bit the user can edit (`build_edit_data()`): used by Edit, Quote-editing and by opening a draft or scheduled bit from the Drafts/Scheduled lists.
    * `bit_user_can_or_stop($post_id, $cap)` (private): The bit if the user has `$cap` (`edit_post`/`delete_post`) on it, otherwise an AJAX error ("Post not found." / "Insufficient permissions.", 403). Used by save (editing), delete and load-for-edit.
    * `build_edit_data($post)` (private): One payload for all composer loads: text (`BitStream_Bit::text()`), status, attachments, schedule, mood, rebit URL/OG values/`rebit_attachment_id`, and `quote_post_id` + `quote_preview_html`.
    * `read_attachment_ids($edit_post_id)` (at most `MAX_MEDIA`), `resolve_save_status($schedule, $as_draft, $editing_post)`, `save_bit_post(...)`, `save_quoted_bit($post_id, $quote_post_id, $clear_if_none)` (private): The save steps shared by the bit and rebit branches of `handle_submit_composer()`. `resolve_save_status()` keeps a private bit private; bits in the Trash are refused.
    * `build_schedule_args(array $input)`, `read_link_fields(array $input, $post_id)`, `read_attachment_ids(array $input, $edit_post_id)`: Read the composer's fields from `$_POST`, passed in after the nonce check. Post status and dates from the composer's schedule fields (`bit_schedule_utc` preferred).
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_submit_composer`, `wp_ajax_bitstream_get_post_edit_data`, `wp_ajax_bitstream_delete_post`

### [includes/ajax/class-media-ajax.php](includes/ajax/class-media-ajax.php)
* **Description**: Uploads (whole and chunked), attachment data and cropping.
* **Classes & Functions**:
  * `BitStream_Media_Ajax`
    * `handle_upload_media()` / `handle_upload_media_chunk()`: Accepts chunked multi-part files for large file uploading. A new chunked upload needs a free slot (`prepare_chunk_slot()`: at most `MAX_PARALLEL_UPLOADS` = 5 active in the last hour per user; that user's unfinished uploads older than a day are deleted). Both refuse files over `max_upload_bytes()` (chunked uploads check the parts received so far) and pass `allowed_media_mimes()` as the `mimes` override. The chunk folders get an empty `index.php` and a deny-all `.htaccess` (`protect_chunk_folders()`), so unfinished uploads are not listed or served. The script sends each chunk up to 5 times after a lost connection or server error.
    * `handle_crop_media()`: Crops images based on client coordinates using GD or Imagick.
    * `handle_get_attachment_data()` / `handle_prepare_rebit_image_for_crop()`: The composer payload of an attachment, and a rebit's link image imported for cropping.
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_upload_media`, `wp_ajax_bitstream_upload_media_chunk`, `wp_ajax_bitstream_get_attachment_data`, `wp_ajax_bitstream_prepare_rebit_image_for_crop`, `wp_ajax_bitstream_crop_media`

### [includes/ajax/class-feed-ajax.php](includes/ajax/class-feed-ajax.php)
* **Description**: Load More / infinite scroll and the quote preview.
* **Classes & Functions**:
  * `BitStream_Feed_Ajax`
    * `handle_load_more()`: Renders paginated masonry cards, `per_page` at a time (the feed's `data-per-page`, from `[bitstream posts_per_page]`, capped at 100), starting after `before_id` (the last bit shown) when given, else at `page`. Read-only, so only logged-in requests check the nonce (cached pages keep working for visitors).
    * `handle_get_quote_preview()`: The quoted bit's card for the composer's quote preview (published, unprotected bits, or bits the user can read).
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_load_more`, `wp_ajax_nopriv_bitstream_load_more`, `wp_ajax_bitstream_get_quote_preview`
  * Filter: `posts_where` -> `BitStream_Feed_Query::filter_where_before`

### [includes/ajax/class-session-ajax.php](includes/ajax/class-session-ajax.php)
* **Description**: Fresh nonces for a page left open longer than they last (12–24 hours), e.g. the installed app.
* **Classes & Functions**:
  * `BitStream_Session_Ajax`
    * `handle_refresh_nonces()`: Sends `BitStream_Client_Data::nonces()` for the current user (logged-in only; needs no nonce itself, like core's `wp-refresh-post-nonces`). Called by `BitStream.refreshNonces()` (`bitstream-ajax.js`) after a "-1" reply, then the request is repeated once.
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_refresh_nonces`

### [includes/ajax/class-link-preview-ajax.php](includes/ajax/class-link-preview-ajax.php)
* **Description**: A bit's link in the composer: metadata and the live rebit preview.
* **Component Interactions**: Uses `BitStream_Embeds`, `BitStream_Link_Data`, `BitStream_OG_Fetcher`.
* **Classes & Functions**:
  * `BitStream_Link_Preview_Ajax`
    * `sanitize_live_preview_markup($markup)`: Strips recursive elements (like comments and forms) to ensure safe live card pre-rendering inside the composer.
    * `handle_fetch_og_data()`: Link metadata for the composer (a `post_id` is only read/written when the user can edit that bit, through `BitStream_Link_Data::save()`): the embed card summary when a provider handles the URL (`BitStream_Embeds::fetch_card`), otherwise OpenGraph.
    * `handle_render_rebit_preview()`: Live rebit preview: renders the embed card directly (`BitStream_Embed_Renderer`), or for plain links `BitStream_Content_Display::render_link_card()` from `BitStream_Link_Data::resolve()` (nothing is written to the database).
    * `get_rebit_embed_preview_data($url)` (private): `is_embeddable` / `embed_type` (provider id) for the composer, from `BitStream_Embeds::provider_for()`.
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_fetch_og_data`, `wp_ajax_bitstream_render_rebit_preview`

### [includes/ajax/class-rebit-mappings-ajax.php](includes/ajax/class-rebit-mappings-ajax.php)
* **Description**: The ReBit Mappings hub (data in `BitStream_ReBit_Mappings`).
* **Classes & Functions**:
  * `BitStream_Rebit_Mappings_Ajax`
    * `handle_save_rebit_mapping()`: Validates and saves new or edited ReBit domain mappings.
    * `handle_delete_rebit_mapping()`: Removes custom ReBit domain mappings.
    * `handle_reset_rebit_mappings()`: Restores factory default domain mappings.
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_save_rebit_mapping`, `wp_ajax_bitstream_delete_rebit_mapping`, `wp_ajax_bitstream_reset_rebit_mappings`

### [includes/class-shortcodes.php](includes/class-shortcodes.php)
* **Description**: The `[bitstream]` feed shortcode, front-end asset loading and the feed page URL. The parts it prints live in `includes/shortcodes/` (below).
* **Component Interactions**: Integrates with [assets/js/bitstream.js](assets/js/bitstream.js) and [assets/css/bitstream/](assets/css/bitstream/) for client rendering.
* **Classes & Functions**:
  * `BitStream_Shortcodes`: Core layout compiler. `enqueue_shortcode_assets()` loads the assets on BitStream pages and, for people who can write, switches off WordPress's emoji script there (it moves the cursor in the composer). Before WordPress 6.2 it does so for everyone, because the script ignores the marker on BitStream's emoji.
    * `__construct()`: Registers `[bitstream]`, the front-end assets, the mobile admin-bar filter and the feed-page cache reset.
    * `register_shortcodes()`: Registers `[bitstream]` (`[bitstream_settings]` is `BitStream_Settings_Page`).
    * `is_bitstream_request()` (static): Whether the current front-end request is a BitStream page (single bit, bit archive, singular content with `[bitstream]`/`[bitstream_settings]`, or `BitStream_Addresses::is_own_request()`); filter `bitstream_is_bitstream_request`. Gates `enqueue_shortcode_assets()` and `BitStream_PWA_Manager::pwa_assets()`.
    * `enqueue_shortcode_assets()`: On BitStream pages, loads styles, `bitstream-js`, `comment-reply` and (for editors) WP media frames, tagging their uploads with the `bitstream_upload` plupload param. `render_feed()`/`BitStream_Settings_Page::render_settings()` call the public `ensure_assets_enqueued()` so shortcodes rendered elsewhere still load them (late, in the footer).
    * `render_feed($atts)`: Reads the filters with `BitStream_Feed_Query::read_filters($_GET, 'bitstream_')`, queries with `build_args()`, and prints the filter blocks through `BitStream_Feed_Sidebar` and the mobile nav, Search screen and More sheet through `BitStream_Feed_Mobile`. Outputs the complete microblogging timeline layout (filters, search, composer modals, scheduled drawers, profiles, and hashtag widgets). The composer form wraps its actions toolbar, status message, and submit button inside a `.bitstream-composer-bottom-bar` container, which becomes a sticky footer on mobile to keep controls visible when tall preview cards overflow the viewport.
    * `get_feed_page_url($args = [])` (static): The page with `[bitstream]` (the one feed/composer URL; all "open the composer" and "highlight a bit" links use it), cached in `bitstream_feed_page_url` until a page or post changes (`clear_feed_page_url_cache()`). The search is one query over published pages and posts whose text contains `[bitstream`; when none has the feed, `BitStream_Addresses::url()` is cached too. The page in use (`bitstream_feed_page_id`) stays the feed page while it holds the feed, so another page with it does not move every address; pages come before posts. `learn_feed_page()` remembers a page whose own text has no shortcode (page builders) when the feed is shown on it.
    * `render_feed_preview()`: The `[bitstream mode="preview"]` grid.
    * `hide_mobile_admin_bar($show)`: Hides standard administrative bars on mobile timeline layouts.
    * `send_frame_options_header()` (static): Sends `X-Frame-Options: SAMEORIGIN` (core `send_frame_options_header()`) on BitStream pages for logged-in users, against clickjacking.
* **Registered Hooks**:
  * Action: `wp_enqueue_scripts` -> `enqueue_shortcode_assets`
  * Filter: `show_admin_bar` -> `hide_mobile_admin_bar`
  * Action: `clean_post_cache` -> `clear_feed_page_url_cache`
  * Action: `template_redirect` -> `send_frame_options_header`

### [includes/shortcodes/class-composer-form.php](includes/shortcodes/class-composer-form.php)
* **Description**: The composer markup printed by the feed, its Drafts and Scheduled lists, and the cached draft/scheduled counts on their buttons.
* **Classes & Functions**:
  * `BitStream_Composer_Form` (component `composer_form`)
    * `print_composer_form()` (static): Prints the composer. Reads shares from the URL or a `shared_key` hand-off (read with `BitStream_Share_Target::read_share_request($_GET, 'shared_')`; a link inside shared text becomes the link: `BitStream_Share_Target::share_fields()`), and prefills the text box, link field and media; the browser only reacts to those fields.
    * `render_post_list_modal($kind, $query, $highlight_id)` (static): Prints the Drafts (`'drafts'`) and Scheduled (`'scheduled'`) list modals (same tabs, rows and empty state).
    * `render_composer_item_preview($post_id, $context)` (static): One row of those lists (text trimmed after escaping, badges, `time.bitstream-local-time` for the schedule/modified time).
    * `user_bit_count($author_id, $status)` (static): How many of an author's bits are `draft` or `future` (one SQL count, cached in `_bitstream_draft_count`/`_bitstream_scheduled_count` user meta until one of their bits changes: `flush_user_post_counts()`). Used for the composer's Drafts/Scheduled badges.
* **Registered Hooks**:
  * Action: `transition_post_status` -> `flush_user_post_counts_on_transition`
  * Action: `before_delete_post` -> `flush_user_post_counts_on_delete`

### [includes/shortcodes/class-settings-page.php](includes/shortcodes/class-settings-page.php)
* **Description**: The `[bitstream_settings]` shortcode and its tabs.
* **Classes & Functions**:
  * `BitStream_Settings_Page` (component `settings_page`)
    * `print_settings()` (`render_settings()` returns it for the shortcode; also printed in the feed's Settings modal): Emits settings interface panels (personalization, domain mappings, RSS, notifications, advanced options). Markup uses classes on the colour tokens (`button-primary`/`-secondary`/`-danger`, `.bitstream-settings-field`, `-check`, `-actions`, `-box`, `-log`, `-code`, `-help`), not inline styles; destructive buttons carry `data-bitstream-confirm`. It only renders: forms post to `admin-post.php` through `BitStream_Settings_Actions` (see below) and each tab shows its one-time notice with `BitStream_Settings_Actions::render_notice()`.
    * `render_settings_personalisation()`, `render_settings_mappings()`, `render_settings_rss()`, `render_settings_push()`, `render_settings_advanced()` (private): One tab each.
* **Registered Hooks**:
  * Shortcode: `bitstream_settings` -> `render_settings`

### [includes/shortcodes/class-feed-widgets.php](includes/shortcodes/class-feed-widgets.php)
* **Description**: Small blocks printed around the feed.
* **Classes & Functions**:
  * `BitStream_Feed_Widgets` (static)
    * `print_about_box()`: Prints the About box (sidebar and the mobile About modal).
    * `get_public_rss_links()` / `print_public_rss_links()`: The public RSS feed links.
    * `push_public_key()` / `print_push_subscription_button()`: The "Get Notifications" button, when there is a key.
    * `render_empty_feed($message)` (static): The "no bits" card of the feed and the preview grid (`.bitstream-feed-empty`).

### [includes/shortcodes/class-feed-mobile.php](includes/shortcodes/class-feed-mobile.php)
* **Description**: The feed's mobile chrome, printed by `render_feed()` after the desktop layout and run by `assets/js/timeline/timeline-nav.js`.
* **Classes & Functions**:
  * `BitStream_Feed_Mobile` (static)
    * `render($sidebar, $base_filter_url, $has_active_filters, $highlight_id, $archive_rows, $hashtag_counts, $emotion_counts, $push_button, $rss_links)`: Prints, in order, the bottom nav bar (Home becomes Back on a single shared bit; `data-filters-active`), the Search screen (search, type, date, hashtag and emotion filters through `BitStream_Feed_Sidebar`), the More sheet (log in, notifications, RSS, the visitor Appearance switch, Settings, About), the About dialog and the compose button (users who can `edit_posts`).

### [includes/class-settings-actions.php](includes/class-settings-actions.php)
* **Description**: Handles the front-end Settings forms (colours, feed intro, RSS flush, push settings/VAPID/test push, share-image cache, debug logs, media cleanup, reset) before any output, then redirects back (post/redirect/get).
* **Classes & Functions**:
  * `BitStream_Settings_Actions`:
    * `form_open($class = '')` (static): prints the `<form>` tag posting to `admin-post.php` with `action=bitstream_settings`; the forms keep their existing nonce fields and button names.
    * `handle()`: Requires `manage_options`, runs `dispatch()` (nonce-checked per form), stores the result in a per-user transient and redirects to the referring page with `settings_tab=<tab>&show_settings=1` (reset redirects to the feed).
    * `render_notice($tab)` (static): Prints, once, the result of the last action on that tab, as `.notice.notice-{error|info|success}` (coloured by the `.bitstream-settings .notice-*` rules, no inline styles).
* **Registered Hooks**:
  * Action: `admin_post_bitstream_settings` -> `handle`

### [includes/class-og-fetcher.php](includes/class-og-fetcher.php)
* **Description**: OpenGraph scraper for ordinary links (social networks, video and music services are handled by the embed providers in `includes/embeds/`).
* **Component Interactions**: Used by `BitStream_Link_Preview_Ajax` / `BitStream_Composer_Ajax` (composer fetch, preview, save) and `save_rebit_og_data()` for links no embed provider handles.
* **Classes & Functions**:
  * `BitStream_OG_Fetcher`: Metadata fetch utility.
    * `fetch_og_data($url)`: Queries a 24h transient, then WordPress core oEmbed, then an SSRF-protected HTTP GET (user agent `BitStream_Embeds::USER_AGENT`, filter `bitstream_og_user_agent`). The page is parsed with the article provider's helpers (`BitStream_Embed_Provider_Article::meta_tags()`, `json_ld_article()`, `ld_image()`, `absolute()`): OpenGraph, then Twitter, then JSON-LD, then `<title>`. Non-UTF-8 pages are converted with `mb_convert_encoding()`; common labels mbstring lacks are mapped (`ISO-8859-8-I`, `ks_c_5601-1987`) and a charset PHP does not know is read as is (no `ValueError`).

### Social Embeds ([includes/embeds/](includes/embeds/))
Turns a shared URL into a normalized **card** stored on the rebit and rendered with one layout for every network. Media is hotlinked; cards whose signed media links expire (Instagram `oe=`, TikTok `x-expires=`) are refreshed in the background.
* **[includes/embeds/class-embeds.php](includes/embeds/class-embeds.php)** — `BitStream_Embeds` (facade, storage, refresh). The card format is documented in the file header.
  * `provider_for($url)`, `get_providers()` (filter `bitstream_embed_providers`), `fetch_card($url, $force)` (transient `bitstream_embed_{md5}`, 6h; URLs no provider claims are read once by private `discover()`: BitStream discovery link, then article metadata; misses are remembered for an hour in `bitstream_embed_miss_{md5}`), `normalize($card)` (sanitizes every field, max 10 media), `summary($card)` (title/description/image for feeds and notifications).
  * `get_post_card($post_id)`, `attach_to_post($post_id, $url, $card = null)` (writes the card plus `_bitstream_og_title` / `_desc` / `_image` summary meta), `clear_post($post_id)`.
  * `maybe_schedule_refresh($post_id, $card)` (called on render when media expired), `refresh_post($post_id)` (with exponential backoff), `sweep_expiring()` (daily, cards expiring within a day), `migrate_batch()` (converts pre-4.0 rebits, 10 per run, until option `bitstream_embeds_migrated` is set), `schedule_events()` / `unschedule_events()`.
  * Helpers for providers: `http_get()` / `http_get_json()` (`wp_safe_remote_get`, user agent `USER_AGENT`), `is_this_site($url)` (same host as the site; used by the article and BitStream providers and the share-target trust check), `detect_expiry()`, `kses_text_html()`, `kses_widget_html()`, `status_html()`, `to_timestamp()`, `host()`.
  * **Post meta**: `_bitstream_embed` (card), `_bitstream_embed_expires`, `_bitstream_embed_retry_at`, `_bitstream_embed_failures`, `_bitstream_embed_checked` (migration).
  * **Hooks**: Actions `bitstream_embed_refresh` (single event per post), `bitstream_embed_refresh_sweep` (daily), `bitstream_embed_migrate`; `init` -> `schedule_events`. Filter `bitstream_embed_providers`.
* **[includes/embeds/class-embed-renderer.php](includes/embeds/class-embed-renderer.php)** — `BitStream_Embed_Renderer`: images with a smaller preview of known width (`thumb_width`, e.g. Mastodon `preview_url`) get a `srcset` (`print_srcset()`); `render($post_id, $card, $rebit_url)` (label line + card; bits on this site render live through `render_nested_quoted_card()` inside `.bitstream-quoted-preview.bs-embed-local`), `label($card, $url)` (ReBit Mappings win over the provider's label/icon, except for bits: "shared a bit" / "shared a rebit", checked live for local bits, with BitStream's logo via `logo_url()`, from `BitStream_PWA_Manager::branding()`), `card($card)` (post / article / click-to-load player / official widget; articles on this site are rebuilt live from `local_post`). Classes: `.bs-embed`, `.bs-embed-article` (`-cover`, `-site`, `-site-icon`, `-title`, `-excerpt`, `-meta`), `.bs-embed--{provider}`, `.bs-embed-post`, `.bs-embed-header`, `.bs-embed-text`, `.bs-embed-media`, `.bs-embed-link`, `.bs-embed-quote`, `.bs-embed-footer`, `.bs-embed-player`, `.bs-embed-widget`.
* **[includes/embeds/class-bitstream-api.php](includes/embeds/class-bitstream-api.php)** — `BitStream_Bit_API`: public read-only REST route `GET /wp-json/bitstream/v1/bits/{id}` (published, non-password bits only; filter `bitstream_bit_api_data`), and a `<link rel="alternate" type="application/vnd.bitstream.bit+json">` discovery tag in `wp_head` on single bits and on `?highlight_bit=` pages. Helpers `bit_data()`, `bit_url()`, `is_public_bit()`, `current_bit_id()`.
* **[includes/embeds/providers/](includes/embeds/providers/)** — one class per network extending `BitStream_Embed_Provider` (`matches($url)`, `fetch($url)`; the base `matches()` answers for providers with a static `parse_url($url)`; parsing in separate static methods so it can be tested offline), checked in this order:
  * `class-provider-bitstream.php` — bits on this site (by id, rendered live) and `?highlight_bit=` URLs on other sites (`discover($url, $page = null)` reads the discovery link, `parse($data)`).
  * `class-provider-x.php` — X/Twitter via FxTwitter API v2 → v1 → `publish.x.com` oEmbed (text only). `parse_status()`.
  * `class-provider-bluesky.php` — `public.api.bsky.app` (`resolveHandle`, `getPosts`); images, video, external links, quotes, `recordWithMedia`; `text_to_html()` applies rich-text facets (byte offsets).
  * `class-provider-instagram.php` — posts/reels via fxinstagram → FixEmbed (Mastodon-format status APIs; counts stripped by `strip_counts()`) → Meta tokenless oEmbed widget. Stories (`/stories/{user}/{id}`): fxinstagram, else `story_card()` (account name and avatar from the fxinstagram profile page, plus a link to the story).
  * `class-provider-threads.php` — Threads tokenless oEmbed widget (click-to-load).
  * `class-provider-tiktok.php` — TikTok oEmbed + `tiktok.com/player/v1/{id}`.
  * `class-provider-oembed.php` — YouTube (`youtube-nocookie.com`), Vimeo, Spotify, SoundCloud via WordPress core oEmbed; `service()`, `youtube_id()`, `parse()`.
  * `class-provider-mastodon.php` — any fediverse server by URL shape (`/@user/id`, `/users/u/statuses/id`, `/notice/id`, Pixelfed `/p/user/id`), confirmed by `/api/v1/statuses/{id}`. `parse_status()` is shared with the Instagram fixers.
  * `class-provider-article.php` — blog posts and articles (card type `article`, provider `article`). `matches()` claims Medium URLs and published posts on this site (`local_post_id()`, filter `bitstream_article_post_types`, default `['post']`); `local_card()`; Medium via RSS (`medium_feeds()`, `parse_medium_feed()`, `medium_fallback()`); any other page via `from_page($url, $html)`: requires og:type `article`, a JSON-LD Article/BlogPosting/NewsArticle (`json_ld_article()`, `@id` refs resolved) or a WordPress REST post link (`wp_rest_link()`, same host, then `apply_wp_post()` with `_embed`). `platform()` detects WordPress / Blogger / Ghost / Substack for the label ("shared a blog post" vs "shared an article") and icon (`platform_icon()`); `site_icon()`, `excerpt()`, `minutes()`.

### [includes/class-bit.php](includes/class-bit.php)
* **Description**: `BitStream_Bit`, the one reader of a bit's data (static): `is_published($post)` (a published bit, password or not: what can be quoted, liked or share-imaged), `is_public($post)` (published and no password: embeds, the bit API, push), `is_rebit()`, `rebit_url()`, `url($id, $extra)` (feed page + `highlight_bit`), `quote_id()`, `mood()` (`['emoji', 'emotion']`), `feeling_text()`, `media_ids()`, `strip_media()` / `text()` (plain text without the gallery's "+N" overlay or fallback text). Used by cards, RSS, push notifications, the bit API and the Drafts list.

### [includes/class-link-data.php](includes/class-link-data.php)
* **Description**: `BitStream_Link_Data`, one rule set for a bit's link (rebit): `save($post_id, $url, $manual, $card)` (embed card when a provider handles the URL, otherwise a link card from the author's fields filled in from the page), `resolve($url, $manual)` (the link card values, writes nothing; also the live preview), `clear($post_id)`, `fetch_og($url)`, `save_summary($post_id, $summary)` / `get_summary($post_id)` (the only writer and reader of the `_bitstream_og_title/_desc/_image` summary meta, also for embed cards; read by feeds, push, search, the bit API, the composer lists and link cards). Used by both composer save branches, `handle_fetch_og_data()` and `save_rebit_og_data()`.

### [includes/class-error-logger.php](includes/class-error-logger.php)
* **Description**: BitStream error log (active only with `WP_DEBUG_LOG`). Nothing is written to the PHP error log.
* **Classes & Functions**:
  * `BitStream_Error_Logger`:
    * `log($message, $level = 'error')` (static): Keeps the last 50 entries in the `bitstream_debug_logs` option (not autoloaded), shown and cleared in Settings → Advanced → Debug Logs.

### [includes/class-redirect.php](includes/class-redirect.php)
* **Description**: `BitStream_Redirect` (static): `to($url, $trusted_url)` is `wp_safe_redirect()` that also accepts the host of an address WordPress itself gave (single sign-on login page, WP Admin on another host); `to_login($url)` goes to the login page and back.

### [includes/class-files.php](includes/class-files.php)
* **Description**: File work WordPress has no direct function for. Delete files with `wp_delete_file()`, not `unlink()`.
* **Classes & Functions**:
  * `BitStream_Files` (static): `remove_empty_folder($dir)`; `folder_filter($dir)` and `part_overrides($name)` (save one part of a chunked upload with `wp_handle_upload()`); `join($parts, $dest)` (appends the parts into one file, one part in memory at a time). Used by the chunked upload, the media cleanup, Reset and uninstalling.

### [includes/class-rate-limit.php](includes/class-rate-limit.php)
* **Description**: Per-client counter for public endpoints that store data, so they cannot flood the database.
* **Classes & Functions**:
  * `BitStream_Rate_Limit::hit($bucket, $limit, $window)`: Counts one request from the current client (user ID, or the remote address hashed with `wp_salt('nonce')`) in a `bitstream_rl_*` transient; returns false once `$limit` is exceeded within a fixed `$window` (started by the first request, not extended by later ones). The visitor IP can be replaced with the `bitstream_client_ip` filter (reverse proxies/CDNs); IPv6 clients are counted per /64 (`network_of()`). Used by push subscriptions (`push_subscription`, 20/hour), logged-out share hand-offs (`share`, 20/hour) and logged-out likes (`like`, 60/hour).

### [includes/class-feed-query.php](includes/class-feed-query.php)
* **Description**: The feed's filters and query, shared by the first page (`render_feed()`) and "load more" (`handle_load_more()`).
* **Classes & Functions**:
  * `BitStream_Feed_Query`:
    * `read_filters(array $source, $prefix)` (static): Sanitised `type`, `emotion`, `month`, `search`, `hashtag` from `$_GET` (`bitstream_`) or `$_POST` (`filter_`).
    * `build_args($filters, $per_page, $paged, $highlight_id = 0, $before_id = 0)` (static): `WP_Query` args (newest first, ties by ID; type meta, month date query, search, the hashtag term (or, while a site upgrades, the old hashtag meta: `BitStream_Hashtags::terms_ready()`), no protected bits for hashtag/emotion filters). With `$before_id` (a bit), the page starts right after that bit (`BEFORE_VAR` query arg), so bits posted or deleted while reading neither repeat nor skip one.
    * `filter_where_before($where, $query)` (static, `posts_where`): Adds the `BEFORE_VAR` condition (older date, or same date and lower ID).

### [includes/class-feed-sidebar.php](includes/class-feed-sidebar.php)
* **Description**: Filter blocks printed in the desktop sidebar, the mobile filter screen and the search screen.
* **Classes & Functions**:
  * `BitStream_Feed_Sidebar($filters, $base_url)`:
    * `url(array $changes)`: Feed URL with the current filters changed (values are encoded, so a search with `&` or `#` survives).
    * `type_links()`, `search_form()`, `archive_list($rows, $open)`, `hashtag_links($counts)`, `emotion_links($counts)`: Print the filter blocks.

### [includes/class-admin-interface.php](includes/class-admin-interface.php)
* **Description**: Oversees WordPress backend administration pages, redirects, metaboxes, and weekly cron operations.
* **Classes & Functions**:
  * `BitStream_Admin_Interface`:
    * `__construct()`: Maps admin actions, notice flags, cron registrations, and post save handles.
    * `register_cron_schedules($schedules)`: Registers a custom weekly cron interval.
    * `redirect_new_bit_creation()`: Intercepts standard post editors to forward authors to frontend composers.
    * `add_admin_menus()` / `remove_default_add_new()`: Manages custom admin sidebar layouts.
    * `run_bitstream_media_cleanup($perform_delete)`: Runs sweeps to delete unattached media items uploaded during draft edits (attachments read 200 at a time; uploads younger than 30 minutes kept; usage checked for all at once with `BitStream_Media::used_attachment_ids()`).
    * `bitstream_media_ids($bit_statuses = 'any')` (private): The one definition of BitStream's media: uploaded through the composer (`_bitstream_upload_created_at`), attached to a bit, or in the legacy `uploads/bitstream-artwork/` folder (old sites). Used by the cleanup and by Reset.
    * `perform_bitstream_reset()`: Settings → Advanced → Reset. Deletes every bit in any status (Trash included), then BitStream's media unless `used_attachment_ids()` finds another post still using it, the hashtag terms, BitStream's upload markers on media that is kept, the legacy artwork folder, then everything deleting the plugin removes (`BitStream_Uninstaller::remove_site_data()` and `remove_user_data()`: settings, caches, unfinished uploads, user meta, scheduled events), and re-imports the default ReBit mappings.
    * `rebit_mappings_page()`: Prints `BitStream_ReBit_Mappings_Page::render()` (changes are saved through the mappings AJAX handlers).
* **Registered Hooks**:
  * Action: `admin_menu` -> `add_admin_menus`
  * Action: `admin_menu` -> `remove_default_add_new` (priority 99)
  * Filter: `post_row_actions` -> `add_quote_action`
  * Action: `admin_init` -> `redirect_new_bit_creation`
  * Filter: `cron_schedules` -> `register_cron_schedules`
  * Action: `init` -> `ensure_weekly_media_cleanup_scheduled`
  * Action: `bitstream_weekly_media_cleanup_event` -> `run_weekly_media_cleanup`

### [includes/class-block-editor.php](includes/class-block-editor.php)
* **Description**: Gutenberg integrations. Registers meta fields and editor hooks.
* **Classes & Functions**:
  * `BitStream_Block_Editor`:
    * `register_meta_and_block()`: Exposes `bitstream_rebit_url` meta to REST (sanitized with `esc_url_raw`; writable only with `edit_post` on that bit).
    * `hide_locked_rest_meta($response, $post, $request)` (`rest_prepare_bit`): blanks `bitstream_rebit_url` for password-protected bits unless the request may edit them (`context=edit`).
    * `enqueue_block_editor_assets()`: Registers and enqueues the block editor script (the `bitstream/rebit-url` block). New bits always open in the composer (`redirect_new_bit_creation`), so there is no new-post flow here.
* **Registered Hooks**:
  * Action: `init` -> `register_meta_and_block`
  * Action: `enqueue_block_editor_assets` -> `enqueue_block_editor_assets`
  * Filter: `rest_prepare_bit` -> `hide_locked_rest_meta`

### [includes/class-pwa-manager.php](includes/class-pwa-manager.php)
* **Description**: The installable app: branding, head tags, manifest, service worker and their rewrites. Shares and shortcuts are in `includes/pwa/class-share-target.php`, push in `includes/pwa/class-push-notifications.php` (below).
* **Component Interactions**: Intercepts queries to render [manifest.json](manifest.json) or [sw.js](sw.js).
* **Classes & Functions**:
  * `BitStream_PWA_Manager` (component `pwa_manager`)
    * `release_channel()`: `'nightly'`, `'beta'` or `''` (stable), opt-in only via the `BITSTREAM_NIGHTLY` / `BITSTREAM_BETA` constants in `wp-config.php` (never derived from the host name).
    * `branding()` (static): The one place that picks the release channel's name, app name, logos (192/512/SVG) and theme colour; used by the head tags, manifest, notifications, service worker (`BITSTREAM_BRAND_NAME` / `BITSTREAM_BRAND_LOGO`), the embed label logo and the share-image watermark.
    * `pwa_assets()`: On BitStream pages (`BitStream_Shortcodes::is_bitstream_request()`), prints manifest URLs, apple touch icons and theme colors (the service worker is registered by `assets/js/bitstream-service-worker.js`).
    * `flag_cache_purge()` / `print_cache_purge_script()`: On `wp_logout`, sets the `bitstream_sw_purge` cookie; the next page (or the "logged out" login screen) deletes the `bitstream-*` Cache Storage entries and clears the cookie. `mark_cache_owner()` sets `bitstream_sw_owner` on logged-in BitStream pages; a later logged-out page with that cookie (expired login, shared device) purges the same way.
    * `service_worker_version()`: Plugin version + `sw.js` mtime; used in the worker URL and served as `BITSTREAM_CACHE_VERSION` (the cache name).
    * `service_worker_url()` / `service_worker_scopes()`: The single service worker script URL (`?bitstream_sw=main&v=<version>.<mtime>`) and the paths it may control, best first: the feed page (the whole site when it is the front page), then `BitStream_Addresses::url()`, for sites where another plugin's worker has the first.
    * `serve_service_worker()` / `serve_manifest()`: Answer on query matches. The worker address prints BitStream's constants, then loads `sw.js` with `importScripts()`.
    * `note_logged_out_screen($errors)` (static, filter `wp_login_errors`): Tells `print_cache_purge_script()` that the login page shows "You are now logged out".
* **Registered Hooks**:
  * Action: `wp_head` -> `pwa_assets`
  * Action: `wp_logout` -> `flag_cache_purge`
  * Action: `login_footer` / `wp_footer` -> `print_cache_purge_script`
  * Action: `template_redirect` -> `mark_cache_owner`
  * Action: `init` -> `add_service_worker_rewrite`
  * Action: `template_redirect` -> `serve_service_worker`
  * Action: `template_redirect` -> `serve_manifest`
  * Filter: `query_vars` -> `add_query_vars`

### [includes/pwa/class-share-target.php](includes/pwa/class-share-target.php)
* **Description**: The Web Share Target and the app shortcuts (`new-bit`, `new-rebit` in `BitStream_Addresses::ENDPOINTS`).
* **Classes & Functions**:
  * `BitStream_Share_Target` (component `share_target`)
    * `is_trusted_share_request()`: Share-target POSTs must come from the OS share sheet (`Sec-Fetch-Site: none`) or this site (`same-origin`); without Fetch Metadata, by Origin/Referer host. With none of these headers it is accepted for shares (old share sheets) but not for logged-out likes (`is_trusted_share_request(false)`).
    * `handle_shortcut_requests()`: Intercepts shortcut paths to load the composer.
    * `handle_media_share()` / `handle_single_file_upload()`: Processes Web Share Target upload items (cross-site POSTs refused; files go through `BitStream_Media::create_attachment()`; logged-out hand-offs rate-limited and stored in `bitstream_shared_*` transients with the extracted link and cleaned text).
    * `share_composer_url($url, $title, $text, $media_ids, $default_tab)` (private): The composer link for a share (POST share target and the `new-rebit` shortcut). `read_share_request($_POST|$_GET, $prefix)` (static): the share's text/title/url (`{$prefix}text` first), sanitized and capped (5000/500/2000 characters) and never decoded twice, for the share target (logged in or out), the `new-rebit` shortcut and the composer (`shared_*`). `share_fields($url, $title, $text)` (static): the share as the composer takes it (also used by `render_composer_form()`). `extract_share_url()` / `clean_share_text()` (static): the share's link (trailing sentence punctuation and unbalanced brackets dropped by `trim_url_punctuation($url)`) and the text without it or the punctuation after it, line breaks kept (also used by the composer; the browser copy in `assets/js/composer/composer-share.js` handles files shared through the service worker).
    * `trim_url_punctuation($url)` (static): Drops sentence punctuation and unbalanced closing brackets after a shared link.
* **Registered Hooks**:
  * Action: `template_redirect` -> `handle_shortcut_requests`

### [includes/pwa/class-push-notifications.php](includes/pwa/class-push-notifications.php)
* **Description**: Web push: VAPID keys and JWTs (`sign_jwt()`, `der_to_p1363()`, `base64url_encode()`/`_decode()`), browser subscriptions and sending (payload encryption in `BitStream_Push_Crypto`).
* **Classes & Functions**:
  * `BitStream_Push_Notifications` (component `push_notifications`; `MAX_PUSH_SUBSCRIPTIONS` = 5000)
    * `generate_vapid_keys()` / `get_vapid_keys()`: Encryption key utilities.
    * `push_subject()` (static): The VAPID subject: the Settings value, or `mailto:` + the admin email (sending and Settings → Notifications).
    * `push_service_hosts()` (filter `bitstream_push_service_hosts`) / `sanitize_push_subscription($data)`: Subscriptions must be HTTPS endpoints on a browser push service (FCM, Mozilla, Apple, WNS); only `endpoint` + `keys` are stored (`sanitize_stored_subscription()` also keeps the job's `failures` count).
    * `update_push_subscriptions(callable $mutate)` (static): read-modify-write of `bitstream_push_subscriptions` under a MySQL named lock; used by subscribe/unsubscribe and the send job's pruning.
    * `handle_save_push_subscription()`: Registers/removes subscriptions (validated, rate-limited, at most `MAX_PUSH_SUBSCRIPTIONS`, never evicting existing ones).
    * `on_post_status_transition($new_status, $old_status, $post)`: Fires a cron dispatch event on bit publication (not for password-protected bits; `send_push_notifications_cron()` re-checks status and password when it runs).
    * `send_push_notifications_cron($post_id, $offset)`: Background worker sending one batch of `PUSH_BATCH_SIZE` (500) subscriptions from `$offset`, `PUSH_PARALLEL` (50) at a time through `send_push_requests()` (private: `WpOrg\Requests\Requests::request_multiple` with what `wp_safe_remote_post` guarantees — `http_request_args` / `pre_http_request` filters, `wp_http_validate_url()`, no redirects, the site's proxy and SSL settings; one by one before WordPress 6.2), removes subscriptions answered 404/410 at once and those answered 400/403 `PUSH_MAX_FAILURES` (3) times in a row (a 2xx clears the count), then schedules the next batch (its offset reduced by the subscriptions just removed); stored subscriptions that fail validation are dropped. Each request carries `{"post_id":…}` encrypted with `BitStream_Push_Crypto` (empty body when not possible).
    * `handle_get_latest_notification()`: Public endpoint the service worker calls on `push`: returns title/body/url/image for `?post_id=` (published, not password-protected) or else the latest such bit.
* **Registered Hooks**:
  * AJAX: `wp_ajax_bitstream_save_push_subscription`, `wp_ajax_nopriv_bitstream_save_push_subscription`, `wp_ajax_bitstream_get_latest_notification`, `wp_ajax_nopriv_bitstream_get_latest_notification`
  * Action: `transition_post_status` -> `on_post_status_transition`
  * Action: `bitstream_send_push_notifications_job` -> `send_push_notifications_cron` (args: post ID, offset)

### [includes/class-rebit-mappings.php](includes/class-rebit-mappings.php)
* **Description**: Central configuration lookup registry mapping shared bookmark domains.
* **Classes & Functions**:
  * `BitStream_ReBit_Mappings`:
    * `normalize_domain($domain)`: Sanitizes and standardizes hostnames (removes protocols, subpaths, trailing query strings).
    * `get_rebit_presets()`: Supplies predefined domain structures (e.g. YouTube, Twitter, GitHub, Spotify, Discord) with designated icons and labels.
    * `host_matches($host, $domain)` (static): The host is the domain or one of its subdomains (never a lookalike such as `notx.com`).
    * `get_mapping_for_domain($domain, $url = '')`: Finds saved overrides matching current hosts (through `host_matches()`) with dynamic path-aware mapping for Instagram content (photo, reel, story).
    * `add_mapping($domain, $label, $icon)` / `update_mapping($old_domain, $new_domain, $label, $icon)` / `remove_mapping($domain)`: Granular domain mapping CRUD with automatic domain normalization and collision prevention.
    * `reset_default_mappings()`: Restores factory default preset mappings.
    * `import_default_mappings()`: Activator handler writing configuration presets.

### [includes/class-rss-feeds.php](includes/class-rss-feeds.php)
* **Description**: Generates syndications of microblogging posts.
* **Classes & Functions**:
  * `BitStream_RSS_Feeds`:
    * `handle_feed_request()`: Answers the RSS addresses (`BitStream_Addresses::ENDPOINTS`).
    * `add_rss_links()`: Appends RSS links to headers on timeline pages.
    * `generate_rss_feed($type)`: Renders custom XML content based on `BitStream_Feed_Query::build_args()` (Bits, ReBits, all, emotions); mood text from `BitStream_Bit`. Published, unprotected bits only; items use the bit's title, `pubDate` from the GMT date (RFC 822, English) and `<dc:creator>` with the display name (never an email).
* **Registered Hooks**:
  * Action: `template_redirect` -> `handle_feed_request`
  * Action: `wp_head` -> `add_rss_links`
  * Filter: `query_vars` -> `add_query_vars`

### [includes/class-content-display.php](includes/class-content-display.php)
* **Description**: Bit cards (`render_card()`), quoted and link cards, and the `the_content` filters for quotes and media cache busters. Hashtags, comments and a bit's own page are in `includes/display/` (below).
* **Classes & Functions**:
  * `BitStream_Content_Display`:
    * `refresh_media_cache_busters($content)`: Updates cache busters on embedded images.
    * Functions named `print_*` print; `render_card()`, `render_link_card()` and `render_nested_quoted_card()` return the same markup as a string. Values are escaped where they are printed.
    * `print_card($post_id, $skip_content_filter, $options)`: Primary generator of timeline card HTML (option `comments_open`: the comments section starts open, used on a bit's own page). Password-protected bits (`post_password_required()`) render only `get_the_password_form()`: no text, mood, rebit or quote. Comments come from `BitStream_Comments::card_comments($post_id)`: approved ones plus the current visitor's own comments awaiting moderation (`include_unapproved`, user ID or the unapproved-author cookie email). A locked card builds no text, link card or quote at all.
    * `prime_cards($posts)` (static): Called by every feed loop (`render_feed`, its preview mode, `handle_load_more`) before rendering a page of cards: loads the quoted bits (posts and meta) in one query and the cards' comments in one query (`BitStream_Comments::prime_cards()`), instead of one per card.
    * `card_parts()`, `print_card_meta()`, `print_card_text()` (private static): Card data, author/date line and body shared by `print_card()` and `print_nested_quoted_card()`. `print_the_content($post_id)` runs WordPress's `the_content()` for the bit (globals set and put back).
    * `print_text_html($html)`, `allowed_html()` (static): Text printed without `the_content` (a bit's own page, quoted cards): post HTML plus embedded players and responsive images; scripts, styles and forms are removed.
    * `print_nested_quoted_card($post_id, $depth)`: Prints recursively quoted posts (up to depth of 1) with specific display constraints; a protected bit shows "This bit is password protected.".
    * `print_rebit_section($post_id)`: Prints the stored embed card through `BitStream_Embed_Renderer`; otherwise the OpenGraph link card (and, for pre-4.0 rebits a provider can handle, schedules a background conversion).
    * `print_link_card($rebit_url, $og_img, $og_title, $og_desc)`: The OpenGraph link card markup, from values (also used by the live preview); its label comes from `BitStream_Embed_Renderer::print_label()`.
    * `print_quoted_box($quoted_id, $depth, $extra_class)` (static): The `.bitstream-quoted-preview[data-permalink]` wrapper for every quoted-bit box.
    * `save_rebit_og_data($post_id)`: On `save_post_bit` (saves outside the composer), saves the link through `BitStream_Link_Data::save()`, or clears it when the bit has no link. A rebit that already has its own link title (the author's edits) or a card for the same URL is left alone.
* **Registered Hooks**:
  * Filter: `the_content` -> `display_quoted_content`
  * Filter: `the_content` -> `refresh_media_cache_busters` (priority 30)
  * Action: `save_post_bit` -> `save_rebit_og_data`

### [includes/display/class-hashtags.php](includes/display/class-hashtags.php)
* **Description**: Hashtags: the rule (`HASHTAG_NAME`, `HASHTAG_PATTERN`, mirrored in `bitstream-editor.js`), links in bit text, the hidden `bitstream_hashtag` taxonomy (`TAXONOMY`) the feed filters on, and the counts.
* **Classes & Functions**:
  * `BitStream_Hashtags` (component `hashtags`)
    * `linkify_hashtags($content)`: Scans contents to hyperlink terms (text without a `#` returns at once); each link is `BitStream_Feed_Sidebar::url(['hashtag' => …])` with the feed's current filters (`$_GET` `bitstream_*`, or `filter_*` during Load more).
    * `register_taxonomy()` (`init`): `bitstream_hashtag` on `bit`: not public, no UI, REST, rewrite or query var.
    * `index_hashtags($post_id, $content)` (private static) / `term_id($tag)` (private static): A bit's tags as its terms; one term per slug (`sanitize_title()`: lower case, no accents), so `#Café`, `#cafe` and `#CAFE` are one tag named as first written. While an upgrade is still indexing it also keeps the old `_bitstream_hashtag` meta current.
    * `terms_ready()`: True once `bitstream_hashtags_indexed` ≥ `TERMS_SINCE` (3). Until then (a site upgrading from the meta index) `post_tags()`, `query_clause()` and `get_hashtag_counts()` read the old `_bitstream_hashtag` meta.
    * `post_tags($post_id)`: A bit's tag names (used by the ActivityPub integration). `query_clause($tag)`: the feed's `tax_query` clause (by slug), or the meta clause while indexing.
    * `maybe_schedule_index()` (`init`, priority 20) / `index_batch()` (`INDEX_HOOK` = `bitstream_hashtag_index`): When `bitstream_hashtags_indexed` is not `HASHTAG_INDEX_VERSION`, bits are indexed in the background, `BATCH` (200) per job, resuming after `bitstream_hashtags_index_cursor`; the last batch deletes the old meta, saves the version and clears the counts. A site without bits is marked ready at once.
    * `get_hashtag_counts()`: Hashtag counts for the sidebar and composer autocomplete (published, unprotected bits; transient `bitstream_hashtag_counts`, one hour; mood counts are `BitStream_Moods::get_emotion_counts()`).
    * `flush_hashtag_cache($post_id)`: Clears the hashtag and mood count transients.
    * `save_post_hashtags($post_id, $post)`: Indexes a bit when it is saved.
* **Registered Hooks**:
  * Action: `init` -> `register_taxonomy`, `maybe_schedule_index` (20)
  * Action: `bitstream_hashtag_index` -> `index_batch`
  * Filter: `the_content` -> `linkify_hashtags` (priority 20)
  * Action: `save_post_bit` -> `save_post_hashtags`, `flush_hashtag_cache`
  * Action: `trashed_post` / `deleted_post` -> `flush_hashtag_cache`

### [includes/display/class-comments.php](includes/display/class-comments.php)
* **Description**: Comments under a bit's card.
* **Classes & Functions**:
  * `BitStream_Comments` (component `comments`)
    * `comment_callback($comment, $args, $depth)`: Custom walker callback for modern, semantic comment layout rendering on frontend posts.
    * `comment_query_args($post_id)` (static): Approved comments plus the current visitor's own comments awaiting moderation (`include_unapproved`).
    * `prime_cards($post_ids)` / `card_comments($post_id)` (static): One `get_comments()` (`post__in`) for a page of cards, grouped by bit; `card_comments()` hands a card its prefetched comments once (then queries as before).
    * `claim_comment_form($post_id)` (static): Called by `render_card()`; the first card with open comments hosts the form at first.
    * `print_comment_form()` (`wp_footer`): the page's single comment form, hidden in `#bitstream-comment-form-home`, for the first card that takes comments. Cards only have an empty `.bit-comment-form[data-post-id]` slot (none for locked bits, which also hide comments and the comment button); the timeline moves `#respond` into the opened slot.
* **Registered Hooks**:
  * Action: `wp_footer` -> `print_comment_form`

### [includes/display/class-single-bit.php](includes/display/class-single-bit.php)
* **Description**: A bit's own page.
* **Classes & Functions**:
  * `BitStream_Single_Bit` (component `single_bit`)
    * `handle_single_bit_display()`: Hooks timeline assets onto pages rendering single posts. The card shows its comments open, so the theme's comments area is left out: `comments_template` returns `no_comments_template()` (the empty `includes/no-comments-template.php`) and the `core/comments`, `core/post-comments` and `core/post-comments-form` blocks render empty (one `#respond` per page).
    * `single_bit_content($content)` / `no_comments_template()`: The card (comments open) as the page content, and the empty comments template.
* **Registered Hooks**:
  * Action: `template_redirect` -> `handle_single_bit_display`
  * Filters (single bit pages only): `comments_template` -> `no_comments_template` (priority 99); `render_block_core/comments`, `render_block_core/post-comments`, `render_block_core/post-comments-form` -> `__return_empty_string` (priority 99)

### [includes/no-comments-template.php](includes/no-comments-template.php)
* **Description**: Empty comments template returned by `BitStream_Single_Bit::no_comments_template()` on a single bit's page, so the theme's comment form does not repeat the card's.

### [includes/class-rebit-mappings-page.php](includes/class-rebit-mappings-page.php)
* **Description**: The ReBit Mappings admin page. `BitStream_ReBit_Mappings_Page::render()` (static) prints real-time search filter, 1-click popular preset chips, in-place add/edit drawer with live badge preview and curated icon popover, and active mapping card rows (the Undo toast comes from `BitStream.undoable()`).

---

## 3. Progressive Web App (PWA) Root Files

### [manifest.json](manifest.json)
* **Description**: Web App Manifest defining standalone shell parameters.
* **Configuration Details**:
  * Addresses: the file only names the endpoints (`new-bit`, `new-rebit`); `BitStream_PWA_Manager::serve_manifest()` fills in the start page (the feed, `?pwa=1`), scope, share target, shortcuts and icons for the site.
  * Categories: `social`, `news`.
  * Dynamic Nightly Branding: When served via `BitStream_PWA_Manager::serve_manifest()` on nightly instances, dynamically adjusts app ID to `bitstream-nightly-wp-plugin`, name/short_name to `BitStream Nightly`, theme color to `#044389`, and maps icons to `bitstream-nightly.svg`, `logo_nightly_192.png`, and `logo_nightly_512.png`.
  * Shortcuts: Defines fast targets for writing a bit and a rebit.
  * Share Target: Handles POST image and video file inputs from standard system share panels with broad MIME and extension matching (`image/*`, `video/*`, `mp4`, `mov`, `webm`, `3gp`, `mkv`).

### [sw.js](sw.js)
* **Description**: Service worker tracking lifecycle caching.
* **Configuration Details**:
  * Cache Registry: `CACHE_NAME` is `bitstream-<BITSTREAM_CACHE_VERSION>` (old ones deleted on activate). `ASSETS_TO_CACHE` precaches the feed page and logos (styles and scripts are requested with `?ver=`, so they are cached at runtime instead). At runtime only same-origin plugin files and `wp-includes` static files are cached (stale-while-revalidate) through `putRuntime()`, which keeps one copy per file path and at most `MAX_RUNTIME_ENTRIES` (80) runtime entries. Feed navigations are network-first with the cached feed as offline fallback; caches are purged after logout (`BitStream_PWA_Manager::print_cache_purge_script()`).
  * Addresses: `BITSTREAM_SITE_URL` (the feed), `BITSTREAM_NEW_BIT_URL`, `BITSTREAM_PLUGIN_URL` and `BITSTREAM_INCLUDES_URL` are printed before it by `serve_service_worker()`; `isAddress()` compares path and query (`/?page_id=5` with plain permalinks).
  * Interceptor: Hijacks POST requests to the share address to parse incoming files. If local `formData` contains media, buffers streams into detached `Blob` handles via `slice()`, commits payloads safely with `transaction.oncomplete` in IndexedDB (`bitstream-pwa-share-db`), releases locks immediately with `db.close()`, and redirects directly to the composer feed. If local `formData` contains 0 files (e.g. mobile streaming limitations), cleanly falls back to forwarding the untouched POST request directly to the server (`fetch(request)`) where `BitStream_Share_Target::handle_media_share()` saves attachments and redirects via `media_ids`.
  * Navigation: the feed page is network-first (with navigation preload) but the plain feed address (no query other than `pwa`) shows the saved copy after `NAVIGATION_TIMEOUT_MS` (4 s) on a slow network; any feed address shows it when offline; with no saved copy, an offline page whose button uses the accent from the feed's `<meta name="theme-color">`, saved on each feed load in its own `bs-offline-theme` cache (kept by updates and the logout purge). Site colours are never printed into the worker script: changing them would make every browser reinstall it. Other pages in scope use the preloaded response.
  * Notifications: On `push`, reads `post_id` from the (browser-decrypted) payload, fetches `bitstream_get_latest_notification&post_id=…` and shows it tagged `bitstream-bit-<id>`; payload-free pushes show the latest bit. Click routing focuses/navigates an open feed window.

---

## 4. Frontend Assets ([assets/](assets/))

### [assets/css/bitstream/](assets/css/bitstream/) (the main stylesheet)
* **Description**: The main stylesheet, one file per component. `BitStream_Plugin::STYLE_PARTS` lists them in cascade order; `register_global_assets()` registers each as `bitstream-css-<part>`, and `bitstream-css` (no file of its own, the handle to enqueue) depends on Font Awesome, the embed styles and every part, in that order.  A new rule goes in the file of its component; a new file goes into `STYLE_PARTS` at the place in the cascade it needs. Visitors get every part except `WRITER_STYLE_PARTS` (composer, settings, ReBit mappings, settings-common, mobile-composer, moods, emoji-picker); rules visitors need live in the reading parts (`appearance.css`, `card-text.css`).
  * `base.css`: the Z-index ladder comment, natural-width icons, images and video in BitStream content, text colours, form-field defaults, the rule that keeps parts marked `hidden` in the composer, its dialogs and the mappings page off the screen (so a `display` of their own cannot show them), the feed grid.
  * `composer.css`, `mobile-composer.css` (the composer as a mobile screen and inline on desktop, `BitStream.confirm()`), `modals.css` (the modal design system), `mobile-nav.css` (bottom nav, More sheet, Search screen), `narrow-layout.css` (one-column feed on large screens when the theme leaves little room).
  * `card-actions.css` (action buttons, Load More and the infinite-scroll loading spinner, comments), `cards.css` (card layout, quoted cards, rebit links, the single bit page), `gallery-lightbox.css`, `share-image.css`, `moods.css` (the composer's mood picker), `card-text.css` (Twemoji sizing, mood line fade-in, long-text wrapping, image copy protection), `emoji-picker.css`, `cropper.css` (also feed card, quote preview and hashtag rules), `toasts.css`.
  * `appearance.css` (the visitor's Auto / Light / Dark buttons in the sidebar and More sheet), `settings.css` (tabs, Colours, buttons, fields), `rebit-mappings.css` (the ReBit Mappings hub and icon picker), `settings-common.css` (settings tables, notices, form tables, the Settings dialog size, composer form fields, the upload progress bar).
* **Styling Systems**: Contains dark mode overrides, custom variables, modal layouts, and fully consolidated card layout rules (all inline `style="..."` attributes extracted from card, quote, ReBit, single-bit, and mood templates into structured CSS classes).
* **Metaphors & Keyframes**:
  * Mobile Viewport slide-ups (`bitstreamMobileModalIn`).
  * Spring overlay center modals (`bitstreamModalIn`).
  * Backdrop fade effects (`bitstreamFadeIn`).
* **Z-Index Layer Ladder**:
  * Lightbox: `999 999`
  * Toast (messages and Undo): `100 020`
  * Media Cropper: `100 010`
  * Mobile Bottom Nav: `100 005`
  * Mobile Compose FAB: `100 004`
  * Sub-modal: `100 001`
  * Composer Screen: `100 000`
  * Sheets / Search Screens: `99 997` / `99 996`

### [assets/css/bitstream-colors.css](assets/css/bitstream-colors.css)
* **Description**: Also holds `--bitstream-rem`, the size unit of every BitStream stylesheet (1rem, never under 16px). Colour tokens, printed inline (minified) before `bitstream-css` / `bitstream-embeds` by `BitStream_Colors` — the file is the source, not enqueued directly. **Never hard-code a colour in BitStream CSS**; use:
  * Accent: `--bitstream-accent` (fills, borders, tints), `--bitstream-accent-contrast` (text on accent fills), `--bitstream-accent-2`, `--bitstream-accent-text` / `--bitstream-accent-2-text` (the accents as text and icons), and derived `-hover`, `-strong`, `-soft`, `-faint`, `-border`, `-border-strong`, `-ink`, `-ink-muted`, `-ink-subtle`. Translucent accents: `color-mix(in srgb, var(--bitstream-accent) N%, transparent)`.
  * Page: `--bitstream-page` (only where BitStream overrides the theme's page background). Surfaces: `--bitstream-surface` (cards, dialogs), `-surface-alt` (inputs, sub-panels), `-surface-muted` (hover), `-surface-strong`.
  * Borders: `--bitstream-border`, `-border-subtle`, `-border-strong`. Text: `--bitstream-heading`, `-text`, `-text-secondary`, `-text-muted`, `-text-subtle`.
  * Status/badges: `--bitstream-danger`, `-danger-strong`, `-danger-soft`, `-danger-border`, `-danger-contrast` (text on a `danger-strong` fill), `-info-soft`, `-info-fg`, `--bitstream-badge-{mood,media,quote}-{bg,fg,border}`.
  * The first `:root` block is the light set (the dark set overrides exactly these names); the second block (derived tokens) is also declared on `body.dark-mode, .dark-theme, .is-dark-theme` so derived colours recompute where the dark set is applied. There are no `body.dark-mode` / `prefers-color-scheme` rules in the stylesheets: dark mode is tokens only.
  * Always-dark components (lightbox, media overlays, tooltips, toasts, cropper stage) keep literal colours. Inline styles in PHP/JS use `var(--bitstream-token, <light literal>)`.
  * `assets/css/bitstream/base.css` sets `color: var(--bitstream-text)` on BitStream containers and a zero-specificity surface/text default for un-styled form fields.

### [assets/css/bitstream-embeds.css](assets/css/bitstream-embeds.css)
* **Description**: Styles for social embed cards (`.bs-embed-*`): post card, media grid, link card, quoted post, article card (1.91:1 cover, site row, clamped title/excerpt, byline), click-to-load players, official-widget placeholder, dark mode. Loaded as a dependency of `bitstream-css` (registered in `register_global_assets()`). Image rules use `!important` because cards can sit inside quoted bits.

### [assets/js/bitstream-embeds.js](assets/js/bitstream-embeds.js)
* **Description**: Delegated behaviour for embed cards: click-to-load players (iframe from `data-src`), loading Instagram/Threads widgets on request, broken avatars → initial / broken media, article covers and site icons hidden, and "Show more" for long post text (MutationObserver for cards added later). Dependency of `bitstream-js`.

### [assets/js/bitstream.js](assets/js/bitstream.js)
* **Description**: Main frontend bootstrap script (`bitstream-js`, the last reading script). On DOMContentLoaded, initializes the modules present (`Lightbox`, `Cropper`, `Composer`, `Timeline`, `Settings`; the composer and settings only load for writers and administrators). Detects PWA share target launches and displays confirmation notifications.

### [assets/js/bitstream-helpers.js](assets/js/bitstream-helpers.js)
* **Description**: Small shared helpers on `window.BitStream`: `isMobileLayout()` (below 1024px), `updateUrlParams(changes)` / `removeUrlParams(names)` (no reload, no history entry), `copyText(text)` (clipboard with fallback), `setBusy(button, busy, label)` (spinner while working), `placePopup(rect, w, h, opts)` (where to put a popup next to an anchor, kept on screen), `onDismiss(el, close, opts)` (close on outside press or Escape), `escapeHtml(str)`, `lockScroll(lock)` (counted page-scroll lock) and `modal(el, {closeSelector, onClose})` (one `open()`/`close()`/`isOpen()` per dialog element: `hidden` + `.is-open`, scroll lock, Escape closes the last opened and calls `preventDefault()` so the other Escape handlers — lightbox, hashtag suggestions, composer dialogs, mobile screens — skip that press: one press closes one layer; used by the confirm dialog, Share as image, About and the icon picker). No dependencies; dependency of `bitstream-notify` and `bitstream-editor`. `applyMediaDeterrents(scope)` (no download / picture-in-picture buttons on videos, no dragging images out; run by the timeline).

### [assets/js/bitstream-emoji.js](assets/js/bitstream-emoji.js)
* **Description**: Emoji in the bundled Twemoji font: `BitStream.parseEmojis(container)` wraps the emoji of a container's text in `.bitstream-emoji` elements (skips text being edited; `©`, digits and symbols only when written as emoji; turns `img.emoji` made by WordPress back into text) and `BitStream.emojiSpan(char)` makes one. Only these elements use the font (`card-text.css`), so the theme's text never does. The inner `wp-exclude-emoji` element keeps WordPress's emoji script, which runs in browsers without the newest emoji, from replacing them with images.

### [assets/js/bitstream-service-worker.js](assets/js/bitstream-service-worker.js)
* **Description**: The only place that registers the service worker, after the page has loaded. `BitStream.serviceWorker()` resolves with the registration, or null when there cannot be one. It uses the first of `bitstream_ajax.sw_scopes` that no other plugin's worker has. When the feed has moved, workers left at its former address are removed; a device subscribed to push there is subscribed on the new worker first (`retire()`), and the old one stays if that fails. `BitStream.savePushSubscription(subscription, action)` saves a subscription on the server.

### [assets/js/bitstream-notify.js](assets/js/bitstream-notify.js)
* **Description**: Messages to the user: `BitStream.notify(message, {type, duration, action, onTimeout})` (the single `.bitstream-toast`, also for errors instead of `alert()`), `BitStream.undoable(message, onCommit, onUndo, delay)` (delete with Undo: moods, mappings), `BitStream.confirm({kind, title, confirmLabel, message, onConfirm, onSaveDraft})` (delete/discard/reset confirmations), `BitStream.setStatus(el, msg, isError)` (every inline status line, including the composer's modal status box and the rebit popover status; it toggles `.is-error`/`.is-success`, an empty message clears both, and each status element's CSS picks the colour). The confirm dialog's message and *Save Draft* button are styled by `.bitstream-confirm-message` / `.bitstream-confirm-save-draft`. Depends on `bitstream-helpers`; dependency of the cropper, uploader, composer, timeline and settings scripts.

### [assets/js/bitstream-ajax.js](assets/js/bitstream-ajax.js)
* **Description**: `window.BitStream.ajax(action, fields, options)`: POSTs a FormData or plain object to `admin-ajax.php` (`options.url` overrides) with same-origin credentials and resolves with the JSON reply (`options.responseType: 'text'` for HTML replies, rejecting on an error status; `options.keepalive` for requests that must survive leaving the page). On WordPress's expired-nonce reply ("-1", HTTP 403) it calls `BitStream.refreshNonces()` (`bitstream_refresh_nonces`, updates `bitstream_ajax`, the composer's `data-submit-nonce` and matching hidden fields) and repeats the request once; `BitStream.freshenNonces(formData)` swaps stale nonce values for fresh ones (also used by the uploader and the auto-save beacon); `BitStream.isNonceFailure(status, text)`. Returning to a tab open more than 6 hours refreshes the nonces ahead of time. Loaded first.

### [assets/js/bitstream-lightbox.js](assets/js/bitstream-lightbox.js)
* **Description**: Fullscreen media lightbox script. Handles gallery navigation, gestures, keyboard shortcuts, and video players. Exposed under `window.BitStream.Lightbox` (`init`, `openFromPreviewItem(item)`). Its page-wide click handler covers bit media; composer preview items are opened by the uploader, which calls `openFromPreviewItem()` and keeps the click from the composer.

### [assets/js/bitstream-cropper.js](assets/js/bitstream-cropper.js)
* **Description**: Canvas-based image cropping script. Allows users to resize, position, and crop images. Exposed under `window.BitStream.Cropper` (`init`, `open`). Its dialog uses the modal design system's header, footer and buttons inside its own `.bitstream-cropper-modal` wrapper (z-index and mobile screen layout).

### [assets/js/bitstream-uploader.js](assets/js/bitstream-uploader.js)
* **Description**: Multi-file and chunked uploader script. Manages file compression, chunked video/image uploading (5MB parts with upload ID tracking and MIME normalization), video play-icon overlays in previews, progress queues, streaming percentage progress to status callbacks, returning attachment objects, and dynamic upload forms. Media types and the media limit come from the server (`bitstream_ajax.media_types`, `bitstream_ajax.max_media`). Exposed under `window.BitStream.Media` (`getExistingAttachments`, `updateAttachmentsList`, `uploadMultipleFiles`, `applyMediaDeterrents`, `openMediaLibrary`). `mergeAttachments(previewEl, loaded, isRebit)` adds loaded media to the composer preview. `openMediaLibrary(targetInputId, targetPreview, { onSelect })` opens the WordPress media picker and adds the picked media (up to the limit); the composer's *Media Library* button uses it. `uploadMediaRequest()` refuses files over `bitstream_ajax.max_upload_bytes` before sending. `sendAjaxFormData(formData, onProgress, { retries })` refreshes an expired nonce and repeats the request; chunks are sent again up to 4 times (1 s, 2 s, 4 s, 8 s apart) after a lost connection or a server error.

### [assets/js/bitstream-editor.js](assets/js/bitstream-editor.js)
* **Description**: Contenteditable micro-editor script. Powers live `#hashtag` coloring, `http://` URL highlighting, caret-anchored autocomplete popup, emoji in the bundled font while typing, DOM selection range preservation, plain-text paste sanitization, and clipboard image paste detection (`bitstream:paste-media`, `getClipboardMedia(clipboardData)`). The autocomplete reads `bitstream_ajax.hashtags` and is placed with `BitStream.placePopup()`. Exposed under `window.BitStream.Editor` (`init`, `insertAtCaret`, `getEditorValue`, `setEditorValue`, `getClipboardMedia`).

### [assets/js/bitstream-composer.js](assets/js/bitstream-composer.js) and [assets/js/composer/](assets/js/composer/)
* **Description**: The inline composer (also used to edit a bit), split by concern. `bitstream-composer.js` is the core: `init(composerRoot)` finds the composer's elements, holds the shared state and the functions every part needs (`showComposer()`, `syncPreviewArea()`, `updateSubmitLabel()`, `setScheduleDatetime()`, the character counter), puts them on one context object `ctx`, then runs each part with it: `window.BitStream.ComposerParts.<part>(ctx)`, in the order edit, emojiPicker, moods, link, media, lists, share, submit. A part reads shared values as `ctx.name` and publishes what other parts call by assigning `ctx.name = …` (functions that a later part fills in start as `null` in the core). Each part is its own script, `bitstream-composer-<part>` (registered in a loop in `BitStream_Plugin::register_global_assets()`), and `bitstream-composer` depends on all of them. Exposed under `window.BitStream.Composer` (`init`, `openEdit`, `openQuote`, `cancelEdit`, `openModal`, `closeModal`, `clear`).
* The submit button's label comes only from `updateSubmitLabel()` (new or edited bit, the edited bit's status, link, schedule), called by `syncPreviewArea()`. Scheduling: `setScheduleDatetime()` fills the local value and `bit_schedule_utc` (ISO UTC from the browser clock); `build_schedule_args()` prefers the UTC value, and edit data returns `schedule_datetime_utc`. The schedule popover starts from the bit's current schedule (`hScheduleDatetime`) with `min` set to now.
* **Parts** ([assets/js/composer/](assets/js/composer/)):
  * [composer-edit.js](assets/js/composer/composer-edit.js): Opening/closing the composer dialogs (`closeModal()`; Escape clicks the close button of the top dialog, or of the composer screen on mobile, unless a popover, the emoji picker or the cropper is open or a layer above took the press), Edit and Quote modes with auto-stashed draft protection, `readComposerState()`, `applyEditData(d)` (fills the composer from `bitstream_get_post_edit_data` for Edit and for opening drafts/scheduled bits), `startLoading()` / `endLoading(token)` (lock the text box and submit button while a bit loads; `ctx.loading` also blocks submitting), `setSchedule()` / `allowScheduling()` (published bits cannot be scheduled), `canSaveDraft()` (false while editing a bit that is not a draft), `discardComposer()`, `clearRebitFields()` / `appendRebitFields(fd, url)`, clearing the composer and the modal/preview buttons.
  * [composer-emoji-picker.js](assets/js/composer/composer-emoji-picker.js): The emoji picker of the mood creator and the text box (search, categories, skin tones, recents), `makeEmojiButton()`.
  * [composer-moods.js](assets/js/composer/composer-moods.js): The mood popover: preset (`bitstream_ajax.preset_moods`) and custom moods, the inline mood creator, `showMoodView()`, the mobile preview carousel, and Edit Mode (drag-and-drop reordering with `navigator.vibrate` feedback and finger tracking, delete with a 5-second Undo through `BitStream.undoable()`, in-place editing).
  * [composer-link.js](assets/js/composer/composer-link.js): The anchored popovers (link, media, schedule, mood) and the link (Rebit) preview: `fetchAndAttachRebit()` attaches the link the same way whether or not the preview request succeeds, the card's title/description/image can be edited on the preview, and whether a link can be edited as a link card comes from the server's `is_embeddable`.
  * [composer-media.js](assets/js/composer/composer-media.js): Drag-and-drop files onto the composer, pasted clipboard images, device upload and the WP Media Library through `BitStream.Media`.
  * [composer-lists.js](assets/js/composer/composer-lists.js): `bindPostListModal()` runs both the Drafts and Scheduled lists (open, delete) and shows their `time.bitstream-local-time[datetime]` (UTC, printed by `render_composer_item_preview()`) on the browser's clock.
  * [composer-share.js](assets/js/composer/composer-share.js): Opening the composer from the URL: Web Share Target payloads (IndexedDB v2 ArrayBuffer restoration of files kept by the service worker, cold-start retry polling, the server's `media_ids` handoff, shared links attached as a Rebit with the preview fetched at once, `post_max_size` overflow errors), shortcuts, `?quote_post_id=` / `?edit_post_id=`. `extractShareUrl()` / `cleanShareText()` mirror the PHP share rules (`trimUrlPunctuation()`).
  * [composer-submit.js](assets/js/composer/composer-submit.js): The submit and Save Draft buttons, the public `openEdit` / `openQuote` / `cancelEdit` / `confirmDiscard(onDiscard)` / `discard`, the leave-page auto-save (on `beforeunload` the beacon is only sent for new bits and drafts, `form.dataset.editPostStatus`; editing a published or scheduled bit asks before leaving instead), the initial previews and keeping the mobile composer above the on-screen keyboard (the page stays at the top while the composer screen is open; closing it scrolls back to where the reader was).

### [assets/js/bitstream-timeline.js](assets/js/bitstream-timeline.js) and [assets/js/timeline/](assets/js/timeline/)
* **Description**: The timeline, split by concern. `bitstream-timeline.js` is the core: page scroll pagination (`loadNextPage()`: continues after the last bit shown (`before_id`), skips bits already on the page, starts 1 500 px before the end (`PRELOAD_MARGIN`) with a spinner in `.bitstream-scroll-trigger`, stops after a short page, retries after an error), comments toggling (`attachCommentForm()` moves the shared `#respond` into the opened bit's slot and sets `comment_post_ID`; `comment-reply.js` handles replies; `releaseCommentForm()` takes the form back out before cards are replaced), `prepareCards(container)` (like state, emoji and media of newly added cards), the card buttons (share, quote, edit, delete, like state), quoted-bit links, emoji parsing, image download protection (`isProtectedImage()`) and URL clean-up. Helpers: `bsFindIcon()` / `bsSetIcon()`, `showDeleteConfirmation()` / `showDiscardConfirmation()` (through `BitStream.confirm()`), `urlAfterDelete($postId)` (after deleting a bit: the feed when on the bit's own page, the current URL without `highlight_bit` when it showed that bit, otherwise the same page), `pulseIcon()`. When it loads it puts the helpers the parts need on a context object `ctx` and runs each part, `window.BitStream.TimelineParts.<part>(ctx)` (share, media, push, nav); a part adds the functions the core calls to `ctx`. Each part is its own script, `bitstream-timeline-<part>` (registered in a loop in `BitStream_Plugin::register_global_assets()`), and `bitstream-timeline` depends on all of them. Exposed under `window.BitStream.Timeline` (`init`, the two confirmations; the nav part adds `syncBottomNav`, `closeMore`, `closeSearch`). Modules call each other only through these `window.BitStream.*` namespaces (no other `window.*` globals).
* **Parts** ([assets/js/timeline/](assets/js/timeline/)):
  * [timeline-share.js](assets/js/timeline/timeline-share.js): The anchored share popover (`openShareOptionsModal`, auto-dismissed on scroll/resize) and "Share as Image": `loadHtmlToImage()`, `captureBitCard()`, `sharePlayOverlay()` (the play button drawn over videos and embeds in a shared image) and the preview dialog.
  * [timeline-media.js](assets/js/timeline/timeline-media.js): Media Session metadata for the bit's audio or video (`initMediaSession()`).
  * [timeline-push.js](assets/js/timeline/timeline-push.js): Push notification buttons and widgets (`initPushNotifications()`), subscribing on the registration from `BitStream.serviceWorker()`.
  * [timeline-nav.js](assets/js/timeline/timeline-nav.js): The mobile bottom nav, Search screen, More sheet and About dialog (`initBottomNavAndSheets()`), with `leaveComposer()` (asks before the nav leaves a composer with content); Escape closes the More sheet or the Search screen.

### [assets/js/bitstream-settings.js](assets/js/bitstream-settings.js) and [assets/js/settings/](assets/js/settings/)
* **Description**: Settings script. `initSettingsPanel()` runs the Settings screen itself (tab switching, "Force update", which removes only BitStream's service worker and `bitstream-*` caches, and the RSS "Copy" buttons, and asks with `BitStream.confirm()` before a `button[data-bitstream-confirm]` submits its form). Powers the real-time ReBit Mappings hub with live search filtering, 1-click popular preset auto-fill chips inside the Add/Edit drawer with live badge preview, full Font Awesome free icon library browser modal with category filters and progressive rendering, AJAX persistence, and 5-second undo toast notifications. Exposed under `window.BitStream.Settings`, one object holding the elements and state; `bitstream-settings.js` keeps the Settings screen, `init()`, the event bindings, search, the Add/Edit drawer and presets, and merges in the methods of its parts (`window.BitStream.SettingsParts.*`, scripts `bitstream-settings-<part>` that `bitstream-settings` depends on):
  * [settings-icon-picker.js](assets/js/settings/settings-icon-picker.js): The icon picker: the site's Font Awesome catalogue or the bundled `icons.json` (`loadFontAwesomeIcons()`, `iconAvailabilityFilter()`), category tabs, search and progressive rendering.
  * [settings-mapping-list.js](assets/js/settings/settings-mapping-list.js): Saving a mapping, deleting with Undo (`stageDelete()` / `commitDelete()`), restoring defaults and updating the rows and count.

### [assets/js/bitstream-colors-settings.js](assets/js/bitstream-colors-settings.js)
* **Description**: Settings → Personalisation → Colours behaviour (delegated events): syncs the round native colour picker with the hex/RGB text field, selects *Custom* when either is used, validates the field (`aria-invalid`, blocks submit when unreadable), normalises to `#RRGGBB`, updates the Appearance hint. Keeps the samples and automatic values of the text and icon shades up to date. Exposes `window.BitStream.parseColor()`, `contrastText()` and `readableShade()`; they must agree with `BitStream_Colors::to_hex()` / `contrast_color()` (shared table `tests/fixtures/colors.json`). Dependency of `bitstream-js`.

### [assets/js/bitstream-layout.js](assets/js/bitstream-layout.js)
* **Description**: The feed's narrow layout on large screens: sets `.is-narrow` when the feed's own width (not the screen's) is under `data-three-column-min`, and runs the **Search, filters and more** button (`.is-sidebar-open`). Styles: `narrow-layout.css`.

### [assets/js/bitstream-appearance.js](assets/js/bitstream-appearance.js)
* **Description**: Visitor light/dark switch in the mobile More sheet (`[data-bitstream-scheme]` buttons): stores the choice in `localStorage['bitstream-color-scheme']`, toggles `html.bitstream-scheme-light|dark`, keeps `aria-pressed` and other tabs (`storage` event) in sync. Dependency of `bitstream-js`.

### [assets/js/bitstream-block.js](assets/js/bitstream-block.js)
* **Description**: Registers the `bitstream/rebit-url` block for the block editor (loaded only when editing a bit): a URL field stored in the `bitstream_rebit_url` meta, with a preview of the link shortly after typing stops.

### Vendor libraries ([assets/vendor/](assets/vendor/))
Every third-party library lives in its own `assets/vendor/<id>/` folder with its license. **Never edit these by hand** — they are generated by [tools/vendor/sync.mjs](tools/vendor/sync.mjs) from the pinned versions in [tools/vendor/vendor.json](tools/vendor/vendor.json), which also writes [includes/vendor-manifest.php](includes/vendor-manifest.php) (read via `bitstream_vendor()`).
* **[assets/vendor/fontawesome/](assets/vendor/fontawesome/)**: Font Awesome Free (`css/all.min.css`, `webfonts/*.woff2`, `LICENSE.txt`) plus the generated `icons.json` catalogue (free classic solid/regular/brands, `fas|far|fab fa-*`, and an `added` map of the release that introduced each icon since 6.0) consumed by the ReBit icon picker (`assets/js/settings/settings-icon-picker.js` → `iconAvailabilityFilter()` hides icons newer than the site's Font Awesome; `class-rebit-mappings-page.php`). Only loaded when the site has no suitable Font Awesome (see `includes/class-font-awesome.php`), as the prefixed `bitstream-font-awesome` style (dependency of `bitstream-css`). Font Awesome 7 icons are fixed-width by default; `assets/css/bitstream/base.css` sets `--fa-width: auto` on BitStream elements to keep natural-width icons. The plugin bundles no text webfonts: all UI text inherits the theme font (`font-family: inherit`).
* **[assets/vendor/html-to-image/](assets/vendor/html-to-image/)**: html-to-image UMD build, source map and `LICENSE`. Lazy-loaded by `loadHtmlToImage()` in `assets/js/timeline/timeline-share.js` (from `bitstream_ajax.vendor.html_to_image`) only when a user picks "Share as Image", exposing `window.htmlToImage`.
* **[assets/vendor/twemoji/](assets/vendor/twemoji/)**: The Twemoji font (`twemoji.woff2`, COLR version 0, which Safari also supports). `BitStream_Plugin::register_global_assets()` prints its `@font-face` rules after `bitstream-css` (`emoji_font_css()`): family `BitStream Twemoji` for `.bitstream-emoji` (see `bitstream-emoji.js`), and `BitStream Twemoji Text`, limited to emoji by `unicode-range`, which `bitstream-editor.js` puts in front of the composer's text font and fetches once the page has loaded (visitors only fetch the font when an emoji is shown). `assets_version` in `vendor.json` is the Twemoji release the font was made from: update both together.
* **[assets/vendor/emoji-data/](assets/vendor/emoji-data/)**: Trimmed `emoji.json` built from emoji-datasource (fields: `name`, `unified`, `short_name`, `short_names`, `category`, `sort_order`, `skin_variations[tone].unified`), filtered to the emoji of the Twemoji release the bundled font was made from. Loaded by the composer emoji picker from `bitstream_ajax.vendor.emoji_data`.

### [includes/class-font-awesome.php](includes/class-font-awesome.php)
* **Description**: Chooses the Font Awesome provider. When the official **Font Awesome plugin** is active with version `>= MIN_VERSION` (6.5.2 — first release with `fa-bluesky`), BitStream uses the site's copy (incl. Pro and Kits, webfont or SVG technology) and registers `bitstream-font-awesome` as an empty alias; otherwise it registers the bundled `assets/vendor/fontawesome/css/all.min.css`.
* **Classes & Functions**:
  * `BitStream_Font_Awesome`:
    * `register_requirements()`: On `font_awesome_preferences`, calls `FortAwesome\fa()->register(['name' => 'BitStream', 'version' => [['6.5.2', '>=']]])` so the Font Awesome plugin can warn admins about too-old configurations.
    * `site_info()`: Official plugin config (`version`, `pro`, `technology`, `kit`) or `null`; errors are swallowed.
    * `version_satisfies($version)`: Accepts concrete versions and kit ranges (`6.x`, `7.x`); `latest` (= 5.x) is rejected.
    * `use_site()`: Final decision, filterable via `bitstream_use_site_font_awesome` (`$use`, `$info`).
    * `register_style()`: Called from `BitStream_Plugin::register_global_assets()`.
    * `client_data()`: Localized as `bitstream_ajax.font_awesome` (`source` site|bundled, `version`, `pro`, `kit`).
    * `site_catalogue($refresh)`: Icon picker catalogue for the site's Font Awesome — queries the official plugin's GraphQL API (`fa()->query()`) for the release's icons and the styles the site's license allows (Free or Pro), plus the Kit's uploaded icons when a Kit is configured (Kit query failures are ignored). Cached in the `bitstream_fa_catalogue_<md5>` transient for 12 h, keyed by version/Pro/Kit and `CATALOGUE_SCHEMA`.
    * `build_catalogue($release, $pro, $kit)`: Pure builder → `{source, version, pro, styles: [[key, label, prefix]], icons: [[name, [styleIdx…]]], kit: [names]}`; styles ordered by `FAMILY_ORDER` / `STYLE_ORDER` (Brands, Solid, Regular, Light, Thin… then Duotone, Sharp, Sharp Duotone).
    * `style_prefix($family, $style)` / `style_label($family, $style)`: Class prefix (`fa-solid`, `fa-duotone`, `fa-sharp fa-light`) and tab label for a family/style pair.
    * `ajax_icon_catalogue()`: `wp_ajax_bitstream_fa_icon_catalogue` (nonce `bitstream_rebit_mappings_nonce`, `manage_options`); 404 `bundled` when the site's Font Awesome is not used, 502 on query failure (the picker then falls back to the bundled `icons.json`).
    * `outdated_notice_message()` / `render_outdated_notice()`: Admin warning (Plugins, Font Awesome settings and BitStream screens; `manage_options` only) when the official plugin is configured below `MIN_VERSION`, e.g. a Kit on "latest" (5.x), so BitStream has to load its own copy too.
* **Registered Hooks**:
  * Action: `font_awesome_preferences` -> `register_requirements`
  * Action: `wp_ajax_bitstream_fa_icon_catalogue` -> `ajax_icon_catalogue`
  * Action: `admin_notices` -> `render_outdated_notice`
  * Filter (provided): `bitstream_use_site_font_awesome`
* **SVG technology support**: Font Awesome's "SVG with JavaScript" replaces `<i class="fa-…">` with `<svg class="svg-inline--fa">`. Every CSS rule targeting icon `i` elements has a `svg.svg-inline--fa` twin, JS finds icons with `i, svg.svg-inline--fa` and swaps icons by replacing the element with a fresh `<i>` (`bsFindIcon()` / `bsSetIcon()` in `bitstream-timeline.js`), and loading spinners are CSS-only (no icon-font pseudo-elements).

### [includes/class-theme-compat.php](includes/class-theme-compat.php)
* **Description**: Fits the feed into the site's theme.
* **Classes & Functions**:
  * `BitStream_Theme_Compat`
    * `THREE_COLUMN_MIN_WIDTH`: Narrowest feed (px) that shows three columns.
    * `print_layout_start()` (static): Opens `.bitstream-feed-layout` with `alignwide` (the theme's wide width), measures it before it is painted (`.is-narrow`, kept up to date by `assets/js/bitstream-layout.js`) and prints the button that opens the sidebars of the narrow layout.
    * `print_button_colours_script()` (static): On Twenty Twenty-One and its child themes, marks BitStream's buttons with `has-background has-text-color`, which that theme's button colours skip.
* **Registered Hooks**:
  * Action: `wp_head` (0) -> `print_button_colours_script`
* **Filters**: `bitstream_mark_button_colors` (bool): mark the buttons on other themes, or not at all.

### [includes/class-colors.php](includes/class-colors.php)
* **Description**: Colour resolution for accent and light/dark appearance. Reads the active theme's colour palette (`wp_get_global_settings(['color','palette'])` — user Global Styles first, then the theme's `theme.json` / `editor-color-palette`; core's default palette is ignored).
  * **Accent** (Settings → Personalisation → Colours): *Automatic* (first of `accent-1`, `accent`, `primary`, `brand`), a specific palette slug, or *Custom*; the custom colour is also the fallback when the theme defines no accent.
  * **Appearance**: *Match theme* (default — dark when the theme's `base`/`background` colour is dark, otherwise light unless the theme adds `body.dark-mode`, `.dark-theme` or `.is-dark-theme`), *Match device* (`prefers-color-scheme`, plus those classes), *Light*, *Dark*. wp-admin always stays light.
  * **Dark palette** (`dark_tokens()`, fixed): pure black page (`--bitstream-page: #000`, `DARK_PAGE`), dark grey cards/dialogs (`--bitstream-surface: #1c1c1e`, `DARK_SURFACE`), a neutral grey scale for inputs, hover fills, borders and text, plus dark status/badge colours. It never contains the accent: dark mode uses it exactly as defined (theme palette or custom) for fills, with the same `--bitstream-accent-contrast`.
  * **Accent text shades** (`--bitstream-accent-text`, `--bitstream-accent-2-text`, printed for light and dark): the accent, or the closest darker (light) / lighter (dark) shade with at least 4.5:1 on cards, hover fills and accent tints (`readable_shade()`). Settings → Personalisation → Colours → *Text and icon shades* overrides each one. A theme accent that is not hex or rgb() is used as it is.
  * **Page background** (`page_override_queries()`): when the Appearance disagrees with the theme — *Dark* on a light theme, *Light* on a dark theme, or *Match device* when the visitor's preference differs (media query) — BitStream pages (`PAGE_SELECTORS`: feed, single bit, settings) get `background-color: var(--bitstream-page); color: var(--bitstream-text)` (`#f8fafc` light, `#000` dark). *Match theme* never touches the theme's background.
  * **Visitor choice** (Auto / Light / Dark switch from `print_visitor_toggle()`: mobile More sheet and a desktop right-sidebar panel `.bitstream-appearance-panel`): saved in `localStorage['bitstream-color-scheme']` and applied as `html.bitstream-scheme-light` / `html.bitstream-scheme-dark`, which override the site setting and theme dark-mode classes (declared on `html` and `body`). `print_visitor_scheme_script()` (`wp_head`, priority 0) applies it before first paint; `assets/js/bitstream-appearance.js` handles the buttons. The page background follows the visitor's choice when it disagrees with the theme. Admins can turn this off (*Let visitors choose light or dark*, option `bitstream_visitor_scheme_toggle`, default on): then no switch, no head script and no visitor CSS are output, and a choice saved earlier on a device is ignored (`bitstream-appearance.js` does nothing without the head script).
  * Output: one inline `<style>` on the src-less `bitstream-colors` handle = the minified tokens of `assets/css/bitstream-colors.css` (`token_css()`) + `:root{--bitstream-accent;--bitstream-accent-contrast}` + the dark token set (with `color-scheme:dark`) on the selectors from `dark_targets()`. No extra request, never missing from the PWA cache.
* **Options**: `bitstream_accent_source` (`''` automatic | `custom` | palette slug), `bitstream_accent_color` (hex, default `#2c6e49`), `bitstream_color_scheme` (`theme` | `device` | `light` | `dark`), `bitstream_visitor_scheme_toggle` (`1` default | `0`), `bitstream_accent_text_shades` (array of the admin's own shades, keys `light`, `dark`, `light_2`, `dark_2`; missing = automatic).
* **Classes & Functions**:
  * `BitStream_Colors`:
    * `register_style()`: Registers the `bitstream-colors` style with the inline CSS. `attach_to_styles()`: makes it a dependency of `bitstream-css` and `bitstream-embeds` wherever they load.
    * `get_theme_palette()`: `slug => [slug, name, color]`, filterable via `bitstream_theme_palette`.
    * `resolve()`: `{slug, hex, css, source, is_default}` (cached; `reset_cache()`). `get_accent_hex()`: literal hex for places that cannot use CSS variables (PWA `theme-color` meta and manifest `theme_color`).
    * `visitors_can_choose()`, `print_visitor_toggle($label_id)`, `get_scheme()`, `theme_is_dark()`, `dark_tokens()`, `dark_targets()`, `page_override_queries()`, `inline_css()`, `print_visitor_scheme_script()`.
    * Colour helpers: `mix($a, $b, $t)`, `contrast_ratio()`, `contrast_color($hex)` (`#fff` or `#111`), `relative_luminance()`, `to_hex()`.
    * `readable_shade($hex, $dark)` (same rule in `bitstream-colors-settings.js`; shared table `tests/fixtures/colors.json`), `get_text_shades()`, `render_text_shades()`.
    * `save_from_request($source, $color, $scheme, $shades)`: Sanitizes and saves the Personalisation colours form; called by `BitStream_Settings_Actions` (nonce `bitstream_accent_save`, `manage_options`), which redirects back to the tab with the "Colours updated." notice.
    * `render_settings_section()` / `render_swatch()`: Colours form — compact swatch grid (Auto, every palette colour, ring + check when selected), Custom swatch (round native picker) with a hex/RGB text field, the Appearance segmented control and the *Let visitors choose light or dark* checkbox; called from `BitStream_Settings_Page::render_settings_personalisation()`. Behaviour in `assets/js/bitstream-colors-settings.js`. `save_from_request()` accepts `#rgb`, `#rrggbb`, `rrggbb` or `rgb(r, g, b)` and keeps the previous colour when unreadable.
* **Registered Hooks**:
  * Actions: `wp_enqueue_scripts` / `admin_enqueue_scripts` / `enqueue_block_editor_assets` -> `register_style`; `wp_print_styles` / `admin_print_styles` / `wp_print_footer_scripts` -> `attach_to_styles`; `wp_head` (0) -> `print_visitor_scheme_script`
  * Filter (provided): `bitstream_theme_palette`

### [includes/vendor-manifest.php](includes/vendor-manifest.php)
* **Description**: GENERATED by `tools/vendor/sync.mjs`. Returns `[id => [package, version]]` for every bundled library. Do not edit.

> Third-party credits, licenses and the external-services disclosure live in the **Credits & Third-Party Services** section of [README.md](README.md). Update it whenever a bundled library or external service is added, upgraded or removed.

---

## 5. Build, Release & Vendor Tooling

### [tools/vendor/vendor.json](tools/vendor/vendor.json) & [tools/vendor/sync.mjs](tools/vendor/sync.mjs)
* **Description**: Single source of truth for bundled third-party libraries (npm package, exact version, files to copy, build steps). `node tools/vendor/sync.mjs` (`npm run vendor:sync`) fetches each package with `npm pack` (no install scripts), rebuilds `assets/vendor/<id>/`, runs build steps (`fontawesome-catalogue` → `icons.json`; `emoji-data` → trimmed `emoji.json` checked against the jsDelivr file list of the pinned Twemoji release), removes stale vendor folders and writes `includes/vendor-manifest.php`. `--outdated` (`npm run vendor:outdated`) reports newer npm releases without changing anything. Update workflow is documented in README → Credits & Third-Party Services.

### [tools/build-zip.sh](tools/build-zip.sh) & [.distignore](.distignore)
* **Description**: `bash tools/build-zip.sh` (`npm run build:zip`) builds `dist/bitstream-<version>.zip` (top-level `bitstream/` folder) from the plugin minus everything listed in `.distignore` (VCS/CI, editor & agent files, `.wordpress-org/`, dev docs incl. CONTRIBUTING.md, `tools/`, `tests/`, Docker dev env, package manifests). Fails if the zip exceeds the WordPress.org 10 MB upload limit. `dist/` is git-ignored. It runs `tools/build/assets.mjs` on the staged copy (needs `npm install` for esbuild), so only the zip contains the minified bundles.

### [tools/build/assets.mjs](tools/build/assets.mjs)
* **Description**: `node tools/build/assets.mjs [pluginDir]` writes minified bundles (esbuild) into `<pluginDir>/assets/build/`: `bitstream.min.css` (every `STYLE_PARTS` file, for writers), `bitstream-reader.min.css` (without `WRITER_STYLE_PARTS`), `bitstream-embeds.min.css`, and `bitstream-reader.min.js` / `bitstream-writer.min.js` / `bitstream-admin.min.js` from `READER_SCRIPTS` / `WRITER_SCRIPTS` / `ADMIN_SCRIPTS`. The lists are read from the constants in `bitstream.php`; it fails if a script or stylesheet is in no list. `assets/build/` is git-ignored; `BitStream_Plugin::use_bundles()` loads it when present and `SCRIPT_DEBUG` is off.

### [includes/class-push-crypto.php](includes/class-push-crypto.php)
* **Description**: Web Push message encryption (RFC 8291 / RFC 8188 `aes128gcm`) with PHP's OpenSSL.
* **Classes & Functions**:
  * `BitStream_Push_Crypto`:
    * `is_supported()`: Needs `openssl_pkey_derive` and AES-128-GCM.
    * `encrypt($payload, $p256dh, $auth)`: Ephemeral P-256 key, ECDH with the subscription key, RFC 8291 key schedule (`derive_keys()`), one record; returns the request body or false.
    * `public_key_pem($point)`: PEM for an uncompressed P-256 point.

### [AUDIT.md](AUDIT.md)
* **Description**: Pre-release audit (security, compatibility, packaging, code quality) with a status checklist per finding and the phased plan. Update the checkboxes as findings are fixed. Development doc, excluded from the zip.

### [readme.txt](readme.txt) and [LICENSE](LICENSE)
* **Description**: The WordPress.org readme (listing text, external services, credits) and the GPL-2.0 text; both ship in the plugin zip. Keep `readme.txt` in step with the `bitstream.php` header (version, requirements, licence) — the backend tests compare them — and with README.md, which it is based on (the backend tests also check that every service in README → External Services is in it).

### [.wordpress-org/](.wordpress-org/)
* **Description**: WordPress.org listing assets (screenshots, `icon.svg` with 128/256 px PNGs, and the 772x250 / 1544x500 banners) — the screenshots are used by README.md, and everything is uploaded to the plugin's SVN `/assets` folder, never shipped in the plugin zip. Screenshots are named `screenshot-N.png`; N is the caption's line in `readme.txt` → Screenshots.

---

## 6. Automated Testing Infrastructure ([tests/](tests/))

Setup and commands for contributors: [CONTRIBUTING.md](CONTRIBUTING.md). Local settings live in `tests/.env` (git-ignored; template [tests/.env.example](tests/.env.example)); the saved login session in `tests/.auth/` is git-ignored too.

### [tools/test/](tools/test/) — test runners behind the npm scripts
* **[tools/test/env.sh](tools/test/env.sh)**: Loads `tests/.env` (shell variables win) and provides `bitstream_php()`, which runs PHP in `BITSTREAM_WP_CONTAINER` (docker exec, passing `WP_LOAD_PATH`, `BITSTREAM_TEST_INTERNAL_URL`, `BITSTREAM_TEST_PRIVATE_HOSTS`) or with the local `php`.
* **[tools/test/syntax.sh](tools/test/syntax.sh)** (`npm run test:syntax`), **[tools/test/backend.sh](tools/test/backend.sh)** (`npm run test:backend`), **[tools/test/playwright.sh](tools/test/playwright.sh)** (`npm run test:desktop` / `test:mobile` / `test:all`; Playwright from `./node_modules` or `BITSTREAM_E2E_NODE_MODULES`, always `--trace off`).

### [playwright.config.ts](playwright.config.ts)
* **Description**: Primary configuration for end-to-end browser automation against `BITSTREAM_E2E_URL` (read from the environment or `tests/.env`; failure screenshots in `BITSTREAM_E2E_OUTPUT_DIR` or `test-results/`). Configures `desktop-chrome` (1280x800), `mobile-chrome` (390x844 with touch), `mobile-small` (375x667 with touch), and `guest` projects, single-worker execution, and fast native ext4 caching for test results and traces.

### End-to-End Browser Test Suite ([tests/e2e/](tests/e2e/))
* **[tests/e2e/global-setup.ts](tests/e2e/global-setup.ts)**: Global setup hook. Logs in as `BITSTREAM_E2E_USER` / `BITSTREAM_E2E_PASS` and caches the session in `tests/.auth/admin.json` (git-ignored) for reuse; delete the file to log in again.
* **[tests/e2e/helpers.ts](tests/e2e/helpers.ts)**: Shared helpers. `deleteBit(page, card)`: Delete → confirm in `BitStream.confirm()`, then waits for the feed to reload (cleanup of test bits in specs 05, 08, 09, 10, 14).
* **[tests/e2e/layout-probes.ts](tests/e2e/layout-probes.ts)**: Generic visual-glitch probes that look at what is on screen rather than at BitStream's markup, so they also catch BitStream and the theme getting in each other's way (used by specs 24, 25 and the UX audit). `overlayLeaks(page, allow)`: finds the layer on top (a fixed element covering ≥40% of the viewport, hit at its centre) and samples a grid inside it; anything else showing through (bottom nav over the theme's menu, admin bar over a dialog) is reported by its fixed/sticky owner. `misplacedFixedLayers(page)`: BitStream fixed layers not where their own `top`/`bottom` put them (e.g. moved by the theme's block-gap margins, leaving a strip of the page at their edge). `layoutProblems(page)`: sideways scrolling (with the elements sticking out), broken images, and BitStream parts marked `hidden` that a display rule keeps on screen. `controlsUnderFixedBars(page)`: controls still under the bottom nav/compose button at the end of the page. `smallTapTargets(page, scope)`: controls that do not answer a tap 11px above and below their centre (24px, WCAG 2.2 target size; extended tap areas count). `lowContrastText(page, include)`: axe-core `color-contrast` inside the given selectors. `watchPageHealth(page, origin)`: JS errors, console errors and failed requests to the site. `useScheme(page, scheme)`: the visitor light/dark choice before first paint.
* **[tests/e2e/00-smoke.spec.ts](tests/e2e/00-smoke.spec.ts)**: Verifies timeline connectivity, asset loading, window namespace initialization, responsive composer layout (desktop embedded vs mobile FAB), and that exactly one Font Awesome loads: the site's (official plugin — no bundled copy requested) or the bundled `assets/vendor/fontawesome/` copy (all webfonts resolve), never cdnjs; icons render as webfont glyphs or inline SVG.
* **[tests/e2e/01-micro-editor.spec.ts](tests/e2e/01-micro-editor.spec.ts)**: Tests `contenteditable` micro-editor typing, real-time `.bs-editor-hashtag` and `.bs-editor-url` formatting spans, emoji lookbehinds (`😋#yum`), hashtag autocomplete popup keyboard navigation, and XSS sanitization.
* **[tests/e2e/02-composer-popovers.spec.ts](tests/e2e/02-composer-popovers.spec.ts)**: Tests modal-free inline popovers for Link/Rebit (URL fetch and preview card), Media (upload vs library), Schedule (future datetime, badges and the UTC value sent with it), and character counters.
* **[tests/e2e/03-mood-popover-and-edit-mode.spec.ts](tests/e2e/03-mood-popover-and-edit-mode.spec.ts)**: Tests 320px floating mood reaction popover, 1-click select and deselect, inline `+` custom mood creation, dedicated ✏️ Edit Mode, delete badges with 5-second Undo toast, and auto-exit on dismissal.
* **[tests/e2e/04-mobile-sticky-bottom-bar.spec.ts](tests/e2e/04-mobile-sticky-bottom-bar.spec.ts)**: Tests mobile viewports (390px/375px), 3-button bottom navigation bar (`Home`, `Search`, `More`) + floating compose FAB, and verifies `.bitstream-composer-bottom-bar` keeps the actions toolbar and "Post Bit" button sticky-pinned at the bottom of the viewport when tall preview cards overflow.
* **[tests/e2e/05-unified-quote-and-edit.spec.ts](tests/e2e/05-unified-quote-and-edit.spec.ts)**: Tests unified Edit and Quote modes inside the main composer: "Editing Bit #ID" banner, submit button transformation, quote preview embeds, cancel editing, full round-trip bit editing with content update verification on the feed, `<` and typed tags kept as plain text through publish and edit (deleting the highlighted bit returns to the feed), full round-trip quote posting with nested `.bit-card-quoted-nested` card rendering, and center alignment of images/media in quote previews and nested cards.
* **[tests/e2e/06-drafts-and-scheduled.spec.ts](tests/e2e/06-drafts-and-scheduled.spec.ts)**: Saves a mood on its own as a draft, checks the Drafts list opens with it, opens it again (the mood is back and the button says "Publish Draft") and deletes it; and checks the Scheduled list shows the writer's own time.
* **[tests/e2e/07-rebit-mappings-hub.spec.ts](tests/e2e/07-rebit-mappings-hub.spec.ts)**: Tests Settings modal, ReBit Mappings Hub, real-time search filtering, 1-click preset chips, and in-place drawer actions.
* **[tests/e2e/08-timeline-reactions-and-cleanup.spec.ts](tests/e2e/08-timeline-reactions-and-cleanup.spec.ts)**: Likes and unlikes a bit and checks the count, opens the share popover and checks it closes on scroll, and publishes a bit and deletes it.
* **[tests/e2e/09-rebit-and-pwa-share.spec.ts](tests/e2e/09-rebit-and-pwa-share.spec.ts)**: Tests in-place ReBit OpenGraph metadata editing (modifying title and description before posting), full ReBit publishing lifecycle with timeline card verification, the Instagram embed card in the composer preview, and PWA Web Share Target URL parameter handling (verifying toast alerts, composer auto-opening, prefilled text/link content, and a link inside shared text becoming the link).
* **[tests/e2e/10-media-upload-and-lightbox.spec.ts](tests/e2e/10-media-upload-and-lightbox.spec.ts)**: Tests native file uploads via the composer file input, thumbnail preview generation, opening the image cropper modal (`.bitstream-cropper-modal`) and applying crops, publishing bits with image attachments, timeline card image rendering, and opening/navigating/closing the full-viewport Lightbox (`.bitstream-lightbox`).
* **[tests/e2e/11-sharing-link-and-image.spec.ts](tests/e2e/11-sharing-link-and-image.spec.ts)**: Tests timeline post sharing: clicking "Share Link" to copy post URLs with highlight parameters to clipboard, and clicking "Share as Image" to generate branded HTML canvas cards, opening the `#bitstream-share-image-modal` download and copy modal (asserting html-to-image is loaded from the bundled `assets/vendor/html-to-image/` copy).
* **[tests/e2e/12-vendor-assets.spec.ts](tests/e2e/12-vendor-assets.spec.ts)**: Verifies the Twemoji font and vendor data are served from `assets/vendor/`, nothing is requested from cdnjs, jsDelivr or s.w.org, the Font Awesome icon catalogue is populated, the font draws every emoji of the picker, that emoji typed in the composer use it without moving the cursor, and that only emoji are wrapped and WordPress's emoji script leaves them alone.
* **[tests/e2e/13-icon-picker.spec.ts](tests/e2e/13-icon-picker.spec.ts)**: Opens the ReBit icon picker from Settings → Mappings and verifies it lists the active Font Awesome's icons (the site's copy, labelled "(your site)", or the bundled Free catalogue), builds one tab per available style with counts, filters Brands, and fills the icon field on selection.
* **[tests/e2e/14-social-embeds.spec.ts](tests/e2e/14-social-embeds.spec.ts)**: Social embed cards: YouTube click-to-load (`youtube-nocookie.com`, no iframe until clicked), publishing a Mastodon rebit and checking the timeline card (no counts), rebitting a local bit (public bit API, discovery link, live quote-style card), the broken-avatar initial fallback, rebitting a blog post from this site (article card on preview and timeline) and a WordPress.org post (site name, author, broken cover removed).
* **[tests/e2e/15-accent-colour.spec.ts](tests/e2e/15-accent-colour.spec.ts)**: Settings → Personalisation colours: lists Automatic and Custom accent options, saving a light custom colour updates `--bitstream-accent` and switches `--bitstream-accent-contrast` to dark text, a dark custom colour reaches the composer buttons; Appearance *Dark* renders dark cards with light text and darkens the page background, *Match device* follows emulated `prefers-color-scheme` (cards and page), *Light* stays light on a dark device; the custom field accepts `rgb()` and bare hex, syncs the picker, flags unreadable input, and swatches lay out as a grid; restores the original settings.
* **[tests/e2e/16-visitor-appearance.spec.ts](tests/e2e/16-visitor-appearance.spec.ts)**: Logged out at 390px: the More sheet's Appearance switch sets Dark/Light (html class, card colours), the choice survives a reload (head script), and Auto returns to the site setting and clears the stored choice; at 1280px the right-sidebar switch does the same; with *Let visitors choose light or dark* turned off (as admin), neither switch renders and a previously saved choice is ignored.
* **[tests/e2e/17-settings-forms.spec.ts](tests/e2e/17-settings-forms.spec.ts)**: Saves the feed intro from the Settings modal, checks the admin-post redirect returns to the open Personalisation tab with a one-time notice, that a reload does not resubmit, then restores the title.
* **[tests/e2e/18-edit-leave-guard.spec.ts](tests/e2e/18-edit-leave-guard.spec.ts)**: Edits a published bit, types without saving, leaves the page (asserting the browser asked first), and checks the bit is unchanged and still published. Also checks that leaving with an unsent new bit sends it as an auto-draft (request aborted).
* **[tests/e2e/19-like-state.spec.ts](tests/e2e/19-like-state.spec.ts)**: Likes a new bit, clears `localStorage`, reloads and checks the server still renders it liked, then unlikes it.
* **[tests/e2e/20-comment-reply.spec.ts](tests/e2e/20-comment-reply.spec.ts)**: Checks there is one `#respond` on the feed, that opening a bit's comments moves it there with the bit's `comment_post_ID`, posts a comment, then clicks *Reply* and checks the form sits under the comment with the right post and parent. On a bit's own page, checks there is one `#respond`, inside the card's open comments.
* **[tests/e2e/21-open-quoting-draft.spec.ts](tests/e2e/21-open-quoting-draft.spec.ts)**: Saves a draft that quotes a bit, opens it from the Drafts list and checks the quote is still attached.
* **[tests/e2e/22-color-parity.spec.ts](tests/e2e/22-color-parity.spec.ts)**: Runs `bitstream-colors-settings.js` in Node against `tests/fixtures/colors.json` (the backend suite checks `BitStream_Colors` against the same table). Needs no site.
* **[tests/e2e/23-speed-and-smoothness.spec.ts](tests/e2e/23-speed-and-smoothness.spec.ts)**: Logged out: the feed loads no composer, cropper, uploader, editor or settings files and the share popover still works; infinite scroll loads more bits with no repeated card. Logged in: after the page's `like_nonce` is made stale, a like refreshes the nonces (`bitstream_refresh_nonces`) and still succeeds.
* **[tests/e2e/24-site-overlays.spec.ts](tests/e2e/24-site-overlays.spec.ts)**: Layers over the page at 390px (administrator and visitor) and 1280px: the theme's mobile menu (Navigation block or classic `.menu-toggle`, on the feed and a bit's page) is not covered by the bottom nav or compose button and the nav comes back when it closes; the More sheet, Search screen, composer screen, About dialog, delete confirmation, Drafts/Scheduled lists and the Settings dialog cover everything under them, edges included (`overlayLeaks()`), are not moved by the theme's spacing (`misplacedFixedLayers()`), keep the page behind still, close with Escape (only the top layer: a confirmation's Escape keeps the bit), unlock the page and keep the reading position (the composer screen brings it back); the share popover stays on screen and is not covered.
* **[tests/e2e/25-layout-integrity.spec.ts](tests/e2e/25-layout-integrity.spec.ts)**: Sweep of the feed, a bit's page, a hashtag filter and the site's home page (a theme page) at 1280, 390 and 320px, light and dark, administrator and visitor: no JS errors or failed requests to the site, no sideways scrolling, broken images or misplaced fixed layers, BitStream text readable (`lowContrastText()`), card/nav/share tap targets ≥24px on touch screens, nothing left under the bottom nav at the end of a page. Pages are found from the feed, so it runs on any test site.
* **[tests/e2e/26-theme-fit.spec.ts](tests/e2e/26-theme-fit.spec.ts)**: The feed inside other themes, with their rules added to the page: narrow columns, themes that style every button, cancel every Escape press, set the width of page content (phone bottom bar and compose button), or shrink the page's base font size.
* **[tests/e2e/27-composer-and-page-edges.spec.ts](tests/e2e/27-composer-and-page-edges.spec.ts)**: Small ways to lose text or change the page: editing a bit while another is being written (its schedule, and Cancel bringing everything back), *Save Draft* only offered for bits not published yet, comments after Home refreshed the feed, a comment thread longer than any fixed height, players outside BitStream keeping their size and pasted videos filling the bit, an Undo message replaced by another message, and a bit that says only "0".
* **[tests/e2e/28-service-worker-moves.spec.ts](tests/e2e/28-service-worker-moves.spec.ts)**: The service worker when the feed moves (with stand-ins for the browser's registrations): push subscriptions move before the old worker is removed, the old one stays if saving fails, other plugins' workers are never replaced or removed.

### Backend Integration Test Suite ([tests/backend/](tests/backend/))
* **[tests/backend/run-backend-tests.php](tests/backend/run-backend-tests.php)**: Runs inside WordPress from the command line only (404 over HTTP); loads `WP_LOAD_PATH` or the install the plugin sits in, and reaches the site at `BITSTREAM_TEST_INTERNAL_URL` (default `http://127.0.0.1`). The "no development host names" check uses the site's own host plus `BITSTREAM_TEST_PRIVATE_HOSTS`. Verifies: PHP syntax linting (`php -l`), constants, custom post type registration, hashtag regex lookbehinds, ReBit domain normalization and presets, OpenGraph fetcher SSRF protections, likes (one per voter, migration of the old `_bitstream_liked_by` list), attachment usage scanner (`is_attachment_used`), batch SQL custom mood propagation, Preview Shortcode output and admin action suppression (`[bitstream mode="preview"]`), RSS Feed generation and XML standards compliance (`/bitstream/feed/`, `.../bits/`), PWA Push Notifications AJAX endpoints (`bitstream_get_latest_notification`), bundled vendor libraries (manifest ↔ `vendor.json` versions, required files and licenses present, the emoji font's address, no emoji from another site, emoji data and icon catalogue validity, localized vendor URLs), and the Font Awesome provider (version rules, official-plugin detection, `bitstream_use_site_font_awesome` override, Free/Pro/Kit icon catalogue building, live site catalogue, outdated-version notice) and release-channel branding (constants only, never the host name; no development host names in shipped code), and social embeds (URL routing for every provider, parsers against saved API responses in `tests/backend/fixtures/embeds/`, count stripping, expiry detection, sanitizing, storage and summary meta, rendering, background refresh scheduling, the public bit API and discovery link, local/remote BitStream cards, and article cards: WordPress page + REST data, Blogger, Ghost, Substack, WordPress.com, news JSON-LD, Medium RSS, home pages and non-articles rejected, local posts rendered live, the miss cache), and the colour resolver (automatic/specific/custom accent sources, fallback when the theme has no accent, contrast text, sanitizing, no hard-coded accent or hand-written dark-mode rules left in the stylesheets; Appearance modes and their selectors, automatic dark mode for dark themes, the dark palette (black page, dark grey cards) never redefining the accent, page background overridden only when Appearance and theme disagree, hex/RGB custom colour input, the visitor Light/Dark override rules and head script, and turning visitor choice off), and security hardening (AJAX handlers run as contributor/author/subscriber test users through `bs_sec_ajax()`: share-target trust and file-type check, push endpoint validation and sending, removed debug pages, rate limit, quote + link save, publish capability, media ownership, OG/share-image/quote-preview permissions, `shared_key` scoping, single service worker URL), and the second audit (leave-edit auto-save, password gating, rebit link-card edits, Trash media, child pages, upload size/types, server-rendered likes, author counts, push for protected bits, attachment read check, mood-rename cache), and the third audit (locked comments, RSS without emails/correct titles and dates/no locked bits, shared comment form, encoded share URLs, exact hashtag filter, locked bits out of counts/filters/REST meta, UTC scheduling, fixed-window rate limit and `bitstream_client_ip`, chunk upload slots, locked push list, srcset previews, no hashtag list for visitors), and "same job, one place" (hooks registered once, feed-page links, no gallery "+N" in text, quotes kept outside the composer, one attachment builder and media type list, the server-side media limit, colour parity table, OG relative images, link-card rules, hashtag indexing, share links, scheduled events), and the fourth pass (draft and scheduled counts past 50, removed dead functions, one published/public check, edit/delete permission answer, Settings markup without inline styles or colours and with BitStream's confirm dialog, one empty-feed message, the dark danger text token), and the fifth pass (Settings notices, feed/composer/link-preview markup and JS-built dialogs without inline styles or colours, the single-bit card on the tokens, removed dead comment styling and uploader fallbacks), and the sixth pass (one rewrite refresh path, no debug logging in the block script, one link-summary writer/reader, one push subject rule), and the seventh pass (removed preset endpoint and bottom-nav lookups nothing reaches), and the eighth pass (Load more page size, the composer reply, no globals besides `window.BitStream`, scheduled rebits from `bit_schedule_*`), and the tenth pass (no unused `admin_url`, no repeated push widget ID, one comment form on a bit's page), and the eleventh pass (the Colours form saved by `BitStream_Settings_Actions`, one share reader and share rule, shared text keeping its line breaks), and the twelfth pass (share fields decoded once, the composer's status lines through `BitStream.setStatus`), and the thirteenth pass (hashtag links in bits built like the sidebar's), and the fourteenth pass (composer previews open the lightbox one way; overridden CSS declarations removed), and the fifteenth pass (one submit-label rule, one link-attach path, one share play overlay, one provider `matches()`), and the sixteenth pass (one image size picker, one media image tag, gallery items hidden by class), and the seventeenth pass (no jQuery dependency, no unused module exports), and the eighteenth pass (rules with the same declarations written once), and the nineteenth pass (no `class_exists()` checks for BitStream's own classes), and the twentieth pass (no checks for script modules that are always loaded), and the twenty-first pass (no module reads `bitstream_ajax` before it is printed), and the twenty-second pass (attachment URLs: one image check), and the "Bug hunt" section (ReBit mapping host matching and quote unslashing, feed-page cache only cleared for pages/posts, accented hashtags and re-indexing, shared-link punctuation, shortcut login on sites in a folder, Media Library picks not re-parented, pending comments shown to their author, `<` kept in bit text and the Drafts preview, link previews for unknown charsets, searching for `&`), and "ActivityPub" (bit content without the page card or title, RE: link for public quotes, the rebit link once, hashtags as `Hashtag` tags, other posts untouched, the outbox not keeping media in use; with the plugin active, its transformer's Note for a bit), and "Release review" (drafts from WP Admin scheduled and published, comments kept closed, the link's own image, the text "0", impossible months, photo colour profiles, push key length, push subject, subscriptions dropped with their keys, embed refresh counting, unexpected values in link data, one card per single-bit page, *Add New Bit* addresses, feed address cache), and "Uninstall" (runs the real `uninstall.php` after saving the site's BitStream options, user meta, share-image meta, cron list and cache folders, and puts them back after: options, transients, moods, events, cache folders and share images removed; other plugins' options and other upload folders kept; bits kept), and "Speed and smoothness" (which stylesheets and scripts visitors, subscribers, writers and administrators get, `bitstream_ajax` only where `bitstream-js` loads, every script in a list, Load More continuing after the last bit shown incl. same-second bits and new posts, `bitstream_refresh_nonces`, chunk folder protection, service worker timeout; `bs_reregister_assets()` registers the assets again for the current user). Users it creates are deleted in a shutdown handler even if a test crashes.

### UX audit ([tests/ux/](tests/ux/)) — `npm run audit:ux`
A slower, wider look than the e2e suite, for finding problems rather than guarding fixed ones; it writes a report for a person (or an AI assistant) to read.
* **[tests/ux/playwright.config.ts](tests/ux/playwright.config.ts)**: Its own Playwright configuration (same `tests/.env`, the e2e global setup and admin session; one worker, 10-minute tests).
* **[tests/ux/audit.spec.ts](tests/ux/audit.spec.ts)**: Serial tests that add to one report: every page (feed, site home, feed with Settings open, a bit's page, a hashtag filter) × desktop/tablet/phone/small phone × light/dark × administrator/visitor (screenshot, layout and errors; page speed and weight on the phone); every layer (theme menu, More, Search, composer, About, Drafts, share, delete confirmation, mood popover, emoji picker) on every size (screenshot, `overlayLeaks()`, Escape); timed journeys on desktop and phone (open composer, share popover, comments, like, lightbox, next page, search, publish a bit — deleted after); axe-core WCAG 2.2 AA and the whole page's text contrast (theme included) in light and dark; awkward content (long words and links, a long hashtag, Arabic, emoji) at every size; a slow phone (4× CPU, fast 3G). The last test fails when the report has errors.
* **[tests/ux/report.ts](tests/ux/report.ts)**: Collects findings (`error` / `warn`), measurements (against a budget: over it is an error, or a warning with `soft`) and screenshots, and writes `report.md`, `report.json` and a screenshot gallery `index.html` to `BITSTREAM_UX_REPORT_DIR` or `<BITSTREAM_E2E_OUTPUT_DIR or test-results>/ux-report/`.
* **[tests/ux/budgets.json](tests/ux/budgets.json)**: Speed and weight budgets (page LCP, layout shift, long tasks, requests/size/DOM elements per role, journey times, slow-phone times).

### Testing Commands (`package.json`)
* `npm test`: Runs the full testing suite (PHP syntax lint, backend integration tests, desktop E2E tests).
* `npm run test:quick`: Fast smoke test running the PHP syntax scan and the backend integration tests.
* `npm run test:desktop`: Runs the E2E browser tests at desktop size.
* `npm run test:mobile`: Runs the mobile viewport tests (sticky bottom bar, layers over the page, layout sweep) in the `mobile-chrome` project.
* `npm run audit:ux`: The UX audit ([tests/ux/](tests/ux/)); takes about 15–25 minutes and writes a report.
* `npm run test:backend`: Runs the PHP / WP-CLI backend integration tests in Docker.
* `npm run test:syntax`: Runs `php -l` linting across all plugin PHP files.
* `npm run vendor:sync` / `npm run vendor:outdated` / `npm run build:zip`: Vendor library sync, update check, and distributable zip build (see section 5).

