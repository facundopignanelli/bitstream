# <img src="assets/images/logo_192.png" alt="BitStream Logo" height="40" align="center"> BitStream
A Modern, High-Performance Microblogging Platform for WordPress.

![License](https://img.shields.io/badge/license-GPL--2.0%2B-blue.svg)
![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-blue.svg)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-blue.svg)
![PWA](https://img.shields.io/badge/PWA-Ready-success.svg)
![Tests](https://img.shields.io/badge/tests-PHP%20%2B%20Playwright-brightgreen.svg)

> BitStream 4.0 is the first public release. It is actively maintained: if you find a bug, please [report it](https://github.com/facundopignanelli/bitstream/issues).

---

## 🎯 Overview

![Welcome to BitStream!](.wordpress-org/intro.png)

**BitStream** transforms any WordPress site into a modern, full-featured microblogging social platform. It combines Twitter/Bluesky-style timelines, rich link and social bookmarking (ReBits), rich embeds for X, Bluesky, Mastodon, Instagram, Threads, YouTube, TikTok, Spotify, blog posts and more, an inline modal-free composer with contenteditable micro-editing and caret-anchored autocomplete, interactive mood statuses with haptic drag-and-drop customization, branded canvas card export, fullscreen media galleries, and a standalone Progressive Web App (PWA) with Web Share Target and Web Push notifications.

---

## 📋 Table of Contents

- [Quick Start](#-quick-start)
- [Installation](#-installation)
- [Key Features](#-key-features)
  - [Modern Social Timeline](#-modern-social-timeline)
  - [Modal-Free Inline Composer](#-modal-free-inline-composer)
  - [Contenteditable Micro-Editor](#-contenteditable-micro-editor)
  - [Floating Mood Reaction Popover & Edit Mode](#-floating-mood-reaction-popover--edit-mode)
  - [Enhanced Social Embeds (ReBits)](#-enhanced-social-embeds-rebits)
  - [ReBit Mappings Hub & Presets](#-rebit-mappings-hub--presets)
  - [Unified Composer Edit & Quoting Workflows](#-unified-composer-edit--quoting-workflows)
  - [Fullscreen Lightbox & Smart Media Grids](#-fullscreen-lightbox--smart-media-grids)
  - [Branded Canvas Social Share Cards](#-branded-canvas-social-share-cards)
  - [Mobile Experience & Progressive Web App](#-mobile-experience--progressive-web-app)
  - [Fediverse (with the ActivityPub plugin)](#-fediverse-with-the-activitypub-plugin)
- [Shortcodes & Embed Widgets](#-shortcodes--embed-widgets)
- [Front-End Administration & Settings](#-front-end-administration--settings)
- [Technical Architecture & Testing](#-technical-architecture--testing)
- [Developer Hooks](#-developer-hooks)
- [Contributing](#-contributing)
- [Support & Security](#-support--security)
- [Credits & Third-Party Services](#-credits--third-party-services)
- [License & Changelog](#-license--changelog)

---

## ⚡ Quick Start

### 1. Display the Feed
Create a new WordPress page (e.g. `/bitstream/`) and add the primary shortcode:
```text
[bitstream]
```

### 2. Desktop vs. Mobile Layout
- **Desktop**: An inline composer lives permanently at the top of your feed, complemented by a left-hand navigation sidebar (intro, active tag filters, emotion filters) and a right-hand utility rail (RSS feeds, notifications, admin settings).
- **Mobile (< 1024px)**: The interface switches to a dedicated 3-button bottom navigation bar (`[Home] [Search] [More]`) paired with a center-aligned floating Compose button (**FAB**). Tapping Compose opens a full-viewport slide-up screen. Tapping Search opens a slide-up search and hashtag filtering screen. Tapping More reveals a slide-up drawer with drafts, scheduled items, RSS feeds, and settings.

### 3. Frontend Settings Access
Administrators can configure themes, domain mappings, push notifications, and maintenance tools directly on the frontend by clicking the gear icon in the desktop sidebar or the mobile **More** drawer.

---

## 🚀 Installation

### Requirements
- WordPress 5.8+ and PHP 7.4+ (developed and tested on WordPress 7.2 and PHP 8.2).
- Pretty permalinks (any setting except *Plain*).
- HTTPS for the installable app and push notifications; the PHP OpenSSL extension for push notifications.
- Imagick or GD for image cropping and metadata removal.

### From GitHub Release
1. Download the latest release `.zip` from the [Releases Page](https://github.com/facundopignanelli/bitstream/releases).
2. Upload the `bitstream` folder to `/wp-content/plugins/` (or install via **Plugins → Add New → Upload Plugin**).
3. Activate the plugin through the WordPress admin panel.
4. Go to **Settings → Permalinks** and click **Save Changes** to flush rewrite rules.
5. Create a page with `[bitstream]` and start posting!

### From Source (Development)
```bash
cd wp-content/plugins
git clone https://github.com/facundopignanelli/bitstream.git
```
Activate the plugin and flush rewrite rules (`wp rewrite flush` or via Settings → Permalinks). To set up a test site and run the test suites, see [CONTRIBUTING.md](CONTRIBUTING.md).

---

## ✨ Key Features

### 🎨 Modern Social Timeline

![Modern Social Timeline](.wordpress-org/timeline.png)

- **Single-Column Feed**: An elegant, readable social stream that replaces clunky masonry grids with clean post cards.
- **Interactive Timestamp Toggles**: Click or tap any relative timestamp (*"2 hours ago"*) to smoothly append the exact, selectable, and copyable date/time (*"Sep 26, 2026, 3:45 PM"*).
- **Likes for Members and Visitors**: Anyone can like a bit, one like per person. Logged-in members see their likes on every device; visitors are told apart by a random cookie (stored only as a keyed hash, never their IP address), so people sharing a connection can each like, and visitor likes are rate-limited.
- **Deep-Linked Highlight View**: Opening a URL with `?highlight_bit=ID` isolates that targeted post at the top of the feed with an active dismissal chip, making it simple to share links to specific bits.
- **Image Theft Protection**: Built-in drag-start, context-menu, and CSS selection shields prevent casual copying of timeline imagery.

---

### 📝 Modal-Free Inline Composer

![Modal-Free Inline Composer](.wordpress-org/composer.png)

- **Header Drafts & Scheduled Pills**: Direct 1-tap pill badges in the composer header display active counts (`Drafts (2)`, `Scheduled (1)`), auto-hiding smoothly when counts reach zero.
- **Anchored Popover Architecture**: Eliminates heavy nested modal dialogs. Clicking **Link**, **Media**, **Schedule**, or **Mood** opens focused, compact popover menus anchored directly to their respective toolbar triggers.
- **Drag-and-Drop & Clipboard Image Paste**: Drop image/video files directly onto the composer box, or press `Ctrl+V` / `Cmd+V` to paste an image straight from your clipboard. Pasted media is uploaded immediately with progress feedback and attached to your draft.
- **Smart Scheduling**: Set future publication dates with an intuitive datetime picker, in your own timezone. Scheduled bits are handled by WordPress cron and tracked in the scheduled posts drawer.
- **Draft Protection**: New posts and drafts are saved when you leave or refresh the page (`navigator.sendBeacon`), so unsaved thoughts are not lost. While editing a published or scheduled bit, the browser asks before leaving instead, so the live bit is never changed by accident.
- **Password-Protected and Private Bits**: WordPress visibility settings are respected everywhere — a password-protected bit shows only the password form (no text, media, mood or comments) and is left out of feeds, counts, filters and notifications.

---

### ✍️ Contenteditable Micro-Editor

![Contenteditable Micro-Editor](.wordpress-org/micro_editor.png)

- **Live Syntax Highlighting**: As you type, `#hashtags` are styled dynamically in your theme accent color, while `http://` and `https://` URLs are underlined in blue.
- **Caret-Anchored Autocomplete**: Type `#` anywhere in your text to trigger a floating suggestion popover positioned dynamically at your cursor (`Range.getBoundingClientRect()`). Navigate matching tags with `ArrowUp`, `ArrowDown`, `Enter`, or `Tab`.
- **Inline Twemoji Rendering**: Emojis typed or inserted convert instantly into crisp SVG vector assets (`jdecked/twemoji`), guaranteeing uniform appearance across Android, iOS, Windows, and macOS.
- **Security & Sanitization**: Strict HTML entity escaping prevents DOM XSS, backed by an intelligent plain-text clipboard sanitizer for cross-browser reliability.

---

### 🎭 Floating Mood Reaction Popover & Edit Mode

![Floating Mood Reaction Popover](.wordpress-org/mood_selector.png)

- **320px Reaction Popover**: Clicking the smiley button pops up a clean 320px floating reaction palette anchored above the composer toolbar. Select any mood with 1 click, or click the selected mood again to toggle it off.
- **Dedicated ✏️ Edit Mode**: Tap the pencil icon to enter interactive Edit Mode:
  - **Desktop Drag-and-Drop**: Reorder your favorite moods using native HTML5 drag-and-drop.
  - **Mobile Touch Reordering**: Touch drag with native haptic vibration feedback (`navigator.vibrate` pulses on pick-up and drop) and real-time floating finger-lift translation (`translate3d` 44px above fingertip) for clear visibility while dragging.
  - **In-Place Editing**: Click any mood to update its emoji or emotional feeling label.
  - **Instant Deletion & 5-Second Undo**: Delete moods with instant `×` badges, backed by a 5-second Undo toast and non-blocking background server synchronization.
- **Pure Mood Status Posts**: Publishing a post with a mood and no text or media automatically styles it as a distinctive, large status card in the feed.
- **Batch Database Propagation**: Modifying custom mood labels automatically propagates the update across all historical posts via a single batch SQL query.

---

### 🔗 Enhanced Social Embeds (ReBits)

![Native Social Embeds](.wordpress-org/rebit_preview.png)

- **One card for every network**: Shared posts from **X**, **Bluesky**, **Mastodon and the fediverse** (Pleroma/Akkoma, Pixelfed, GoToSocial…), **Instagram**, **Threads** and **other BitStream sites** render as the same clean card: author avatar, name and handle, rich text with working links, image/video grids, link previews and quoted posts. No like or repost counts, and no third-party scripts.
- **Click-to-load players**: **YouTube** (privacy-enhanced `youtube-nocookie.com`), **Vimeo**, **TikTok**, **Spotify** and **SoundCloud** show a thumbnail; the player loads only when the visitor presses play.
- **Blog posts and articles**: Links to blog posts become an article card with the cover image, site name and icon, title, excerpt, author, date and reading time. Posts from your own WordPress site stay up to date; other **WordPress** sites (including WordPress.com) are read through their REST API, **Medium** posts through the author's or publication's RSS feed, and **Blogger**, **Ghost**, **Substack** and news sites through the article metadata on the page. Other links keep the OpenGraph link card.
- **Rebit a bit**: Sharing a bit from your own site shows it like a quote, always up to date. BitStream sites publish a small public API (`/wp-json/bitstream/v1/bits/{id}`) and a discovery link, so a bit shared from *another* BitStream site becomes a full card too.
- **Always-fresh media**: Images are hotlinked, never copied. Instagram and TikTok media links expire after a few days, so BitStream refreshes those cards in the background before they break, and broken images fall back gracefully (avatar initials, hidden media).
- **Reliable data sources**: X posts come from the FxTwitter API, Bluesky from its public API, Mastodon from each server's public API, and Instagram posts, reels and stories from the fxinstagram / FixEmbed embed fixers, with Instagram's and Threads' official widgets as a click-to-load fallback. See [External Services](#external-services).
- **Dynamic Action Remapping**: Path-aware headers automatically reflect what you shared (e.g. *"shared a photo"*, *"shared a reel"*, *"shared a story"*, *"shared a post"*, *"shared a video"*). Your ReBit Mappings always win over the built-in labels.
- **Secure OpenGraph Scraper**: Any other link gets an OpenGraph card, with built-in SSRF protection (`wp_safe_remote_get`), 24-hour transient caching, and manual title/description/image overrides prior to publishing.

---

### 🎛️ ReBit Mappings Hub & Presets

![ReBit Mappings Hub](.wordpress-org/rebit_mappings_hub.png)

- **Unified Master-Detail Hub**: Configure domain labels and icons via a frontend card grid.
- **Real-Time Search**: Filter mapped domains instantly by hostname or label.
- **1-Click Popular Presets**: Add pre-configured mappings for YouTube, Twitter/X, GitHub, Spotify, and Discord with one click.
- **Curated Icon Popover**: Pick Font Awesome icons with an in-place popover featuring search and category filters.
- **Undoable Deletions**: Deleting domain mappings triggers a 5-second Undo toast before changes commit.

---

### 🔄 Unified Composer Edit & Quoting Workflows

![Unified Composer Edit & Quote Workflows](.wordpress-org/unified_edit_quote.png)

- **One Composer for Everything**: Separate edit modal dialogs have been retired. Clicking **Edit Bit** or **Quote Bit** loads the post directly into the primary composer.
- **Clear State Indicators**: An accent banner (*"Editing Bit #1024"* or *"Quoting Bit #1024"*) indicates the active mode, while the submission button updates dynamically to *"Update Bit"* or *"Quote Bit"*.
- **Safe Draft Stashing**: If you have an unsaved draft in progress, entering Edit or Quote mode automatically stashes your draft in memory and restores it when you cancel or complete your edit.
- **Nested Quoted Cards**: Quotes are rendered inside the quoting card with full author info, timestamp, media, and interactive navigation.

---

### 🖼️ Fullscreen Lightbox & Smart Media Grids

![Fullscreen Media Lightbox](.wordpress-org/lightbox.png)

- **Multi-Attachment Grids**: Attach up to 10 images or videos per post, automatically organized into responsive symmetrical and asymmetrical layouts.
- **Large Video Uploads**: Big files are sent in parts, up to your site's upload limit (at least 256 MB; adjustable with the `bitstream_max_upload_size` filter). Only images and videos are accepted.
- **Fullscreen Lightbox**: Click any media item to open a distraction-free gallery viewer with keyboard arrow navigation (`←` / `→`), touch swipe gestures, and counter badges (`1 / 3`).
- **Canvas Image Cropper**: Crop images prior to posting with standard aspect ratios (`1:1`, `4:5`, `16:9`).
- **EXIF & Privacy Scrubbing**: Automatically strips GPS coordinates, camera metadata, and IPTC tags on upload via `Imagick` (with `GD` fallback).

---

### 📤 Branded Canvas Social Share Cards

![Branded Social Share Card](.wordpress-org/sharedcard.png)

- **Anchored Share Popover**: Click the share icon on any bit to open a compact menu offering **Share Link** or **Share as Image**.
- **1000px Social Image Export**: Uses an HTML5 canvas renderer to generate a pixel-perfect, branded 1000px PNG card featuring author avatar, post text, media, timestamp, and site watermark. Perfect for Instagram Stories or cross-platform sharing.
- **Automatic Cache Invalidation**: Editing a bit or quoted post automatically clears cached share card files from disk.

---

### 📱 Mobile Experience & Progressive Web App

![Mobile Navigation & PWA](.wordpress-org/mobile_nav.png)

- **Mobile Navigation Bar**: A balanced 3-button bottom bar (`Home`, `Search`, `More`) paired with a center floating **Compose FAB**.
- **Screen vs. Modal UI Metaphor**:
  - *Primary tasks* (Composing, Search, Drafts, Scheduled Posts) render as full-viewport slide-up screens (`bitstreamMobileModalIn`).
  - *Sub-task pickers* (Link URL, Media type, Schedule datetime, Mood palette) render as spring-animated floating modals (`bitstreamModalIn`).
- **PWA Web Share Target**: Share photos, videos, links, or text directly from other mobile apps (Gallery, Safari, Chrome, YouTube) into BitStream via your device's native share sheet.
- **Web Push Notifications**: Server-side VAPID key generation with a 3-stage permission workflow (`default`, `granted`, `denied`).

### 🌐 Fediverse (with the ActivityPub plugin)

With the [ActivityPub plugin](https://wordpress.org/plugins/activitypub/) installed and **bit** ticked under *Settings → ActivityPub → Post Types*, people on Mastodon and other fediverse apps can follow your bits, and their replies arrive as comments. BitStream sends each bit as a short post: its text and media, a rebit's shared link, a link to the bit it quotes, and its hashtags — without the page around it or its "Bit #…" title. BitStream itself contacts no fediverse server; the ActivityPub plugin does.

---

## 🧩 Shortcodes & Embed Widgets

![Microblogging Preview Mode Widget](.wordpress-org/preview.png)

### `[bitstream]` — Primary Timeline
Embeds the full interactive microblog feed.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `posts_per_page` | integer | `10` | Number of bits loaded per batch |
| `infinite_scroll` | boolean | `false` | Automatically fetch subsequent posts on scroll |
| `show_load_more` | boolean | `true` | Display manual "Load More" pagination trigger |
| `mode` | string | `""` | Set to `"preview"` for a compact embed widget |
| `limit` | integer | `null` | Total maximum posts to load |
| `exact_limit` | integer | `null` | Strict limit override (disables infinite scroll / pagination) |

### Preview Mode: `[bitstream mode="preview" limit="8"]`
Renders a clean, responsive 3-column card grid without sidebars, composer, or administrative actions. Ideal for landing pages, user profiles, or side-widget embeds.

### Settings Shortcode: `[bitstream_settings]`
Renders the standalone administrative settings dashboard on any dedicated page.

---

## 🎛️ Front-End Administration & Settings

![Front-End Administration & Settings](.wordpress-org/settings.png)

BitStream keeps the WordPress WP-Admin uncluttered by placing configuration into a unified frontend modal:

- **Personalisation**: Accent colour (automatic from the theme's colour palette, any palette colour, or a custom colour that is also the fallback for themes without an accent), light/dark appearance (match theme, match device, light or dark — visitors can also choose their own from the sidebar or the mobile More menu, unless you turn that off), comment/like visibility, intro banner toggle, avatar controls.
- **ReBit Mappings**: Custom host labels, domain aliases, and Font Awesome icon assignments.
- **RSS Syndication**: `/bitstream/feed/` plus dedicated `/bitstream/feed/bits/`, `/bitstream/feed/rebits/` and `/bitstream/feed/emotions/` feeds (author names only, never email addresses).
- **Push Notifications**: Generate OpenSSL VAPID keys and manage device subscriptions.
- **Advanced Tools**: Live error log inspector, Force App Update (purges PWA CacheStorage), and PNG share cache purger.
- **Automated Housekeeping**: Scheduled weekly cron (`bitstream_weekly_media_cleanup_event`) automatically purges abandoned draft media.

---

## 🏗️ Technical Architecture & Testing

A full map of every file, class, hook and test is kept in **[ARCHITECTURE.md](ARCHITECTURE.md)**.

### Modular Codebase Structure
- **Core Controller**: [bitstream.php](bitstream.php) — Bootstraps constants, lifecycle hooks, and helper wrappers.
- **Custom Post Type**: [includes/class-post-type.php](includes/class-post-type.php) — Registers `bit` CPT, daily auto-titling (`Bit #YYYY-MM-DD:001`), and SQL metadata search.
- **Feed Views**: [includes/class-shortcodes.php](includes/class-shortcodes.php) and [includes/shortcodes/](includes/shortcodes/) — the `[bitstream]` feed, the composer form, the Settings page and the feed widgets.
- **Display Engine**: [includes/class-content-display.php](includes/class-content-display.php) — card markup and nested quote cards; [includes/display/](includes/display/) — hashtags, comments and the single bit page.
- **AJAX Endpoints**: [includes/ajax/](includes/ajax/) — one class per area: composer (posting, editing, drafts, deleting), media (uploads, cropping), feed (Load More, quote previews), link previews and ReBit mappings.
- **Domain Helpers**: [includes/class-media.php](includes/class-media.php), [class-bit-media.php](includes/class-bit-media.php), [class-likes.php](includes/class-likes.php), [class-moods.php](includes/class-moods.php), [class-share-images.php](includes/class-share-images.php), [class-client-data.php](includes/class-client-data.php) — media rules, a bit's attachments, likes, moods, share-image cache and the data sent to the browser.
- **OpenGraph Scraper**: [includes/class-og-fetcher.php](includes/class-og-fetcher.php) — SSRF-safe OpenGraph scraper for ordinary links.
- **Social Embeds**: [includes/embeds/](includes/embeds/) — one provider per network, a shared card renderer, background refresh of expiring media, and the public bit API.
- **PWA**: [includes/class-pwa-manager.php](includes/class-pwa-manager.php) & [sw.js](sw.js) — manifest and service worker; [includes/pwa/](includes/pwa/) — Web Share Target / shortcuts and VAPID push notifications.
- **Client Modules**:
  - [assets/js/bitstream.js](assets/js/bitstream.js) — Lightweight bootstrap router.
  - [assets/js/bitstream-composer.js](assets/js/bitstream-composer.js) — Inline composer core; its parts (edit/quote, moods, emoji picker, link preview, media, lists, sharing, saving) are in [assets/js/composer/](assets/js/composer/).
  - [assets/js/bitstream-editor.js](assets/js/bitstream-editor.js) — Contenteditable micro-editor with hashtag autocomplete.
  - [assets/js/bitstream-timeline.js](assets/js/bitstream-timeline.js) — Feed scrolling, comments and card buttons; sharing, media, push and the mobile nav are in [assets/js/timeline/](assets/js/timeline/).
  - [assets/js/bitstream-uploader.js](assets/js/bitstream-uploader.js) — Multi-part chunked media uploader.
  - [assets/js/bitstream-lightbox.js](assets/js/bitstream-lightbox.js) — Fullscreen media gallery.
  - [assets/js/bitstream-cropper.js](assets/js/bitstream-cropper.js) — Canvas-based image cropper.
  - [assets/js/bitstream-settings.js](assets/js/bitstream-settings.js) — ReBit mappings hub and frontend settings; the icon picker and mapping list are in [assets/js/settings/](assets/js/settings/).
- **Styles**: [assets/css/bitstream/](assets/css/bitstream/) — the main stylesheet, one file per component, loaded in cascade order through the `bitstream-css` handle; [bitstream-colors.css](assets/css/bitstream-colors.css) — colour tokens; [bitstream-embeds.css](assets/css/bitstream-embeds.css) — social embed cards.

### Automated Tests
- **Backend suite** ([tests/backend/run-backend-tests.php](tests/backend/run-backend-tests.php)): several hundred PHP integration checks that run inside WordPress — permissions and security of every AJAX handler, rendering, privacy of protected bits, feeds, embeds (against saved API responses), colours and bundled libraries.
- **Browser suite** ([tests/e2e/](tests/e2e/)): Playwright tests of the real interface on desktop and mobile — composing, editing, media, sharing, embeds, comments, settings and appearance.

`npm test` runs them; [CONTRIBUTING.md](CONTRIBUTING.md) explains how to set up a test site.

### Test-Build Branding (Nightly / Beta)
If you run a test copy of your site, you can brand it so it's easy to tell apart from your live one, especially once both are installed as apps on the same phone. Add **one** of these lines to that site's `wp-config.php`:

```php
define('BITSTREAM_NIGHTLY', true); // "BitStream Nightly": blue theme colour and nightly logo
define('BITSTREAM_BETA', true);    // "BS BETA": app name only, normal logo and colours
```

Nightly branding changes the installed app's name, icon and theme colour, the push notification title and icon, and the watermark on shared cards. Beta branding changes only the installed app's name. Without either constant (the default), every site is branded as plain **BitStream**: the branding never depends on your domain name.

---

## 🔌 Developer Hooks

| Filter / action | What it changes |
|---|---|
| `bitstream_max_upload_size` | Largest upload the composer accepts, in bytes. |
| `bitstream_client_ip` | Visitor IP used by rate limits — return the real client IP when the site is behind a reverse proxy or CDN. |
| `bitstream_is_bitstream_request` | Whether BitStream's styles and scripts load on the current page. |
| `bitstream_use_site_font_awesome` | Use a Font Awesome 6.5.2+ that your theme already loads. |
| `bitstream_strip_image_metadata` | Whether an upload has its location/camera metadata removed. |
| `bitstream_og_user_agent` | User agent used when fetching link previews. |
| `bitstream_push_service_hosts` | Push services that subscriptions may point to. |
| `bitstream_embed_providers` | Social embed providers (add or replace one). |
| `bitstream_article_post_types` | Post types of this site shown as article cards when rebitted. |
| `bitstream_bit_api_data` | Data returned by the public bit API (`/wp-json/bitstream/v1/bits/{id}`). |
| `bitstream_theme_palette` | Theme colours offered as accent colours. |
| `bitstream_media_usage_ignored_post_types` | Post types whose content does not keep media "in use" for the media cleanup (copies such as the ActivityPub outbox). |
| `bitstream_before_share_upload` (action) | Runs before files shared to the app are uploaded. |

---

## 🤝 Contributing

Contributions are welcome — bug reports, ideas, documentation and code.

- **Bugs**: open a [GitHub Issue](https://github.com/facundopignanelli/bitstream/issues) with steps to reproduce, your WordPress and PHP versions, and the browser/device.
- **Ideas and questions**: open an issue too — describe what you'd like to do and why.
- **Code**: read **[CONTRIBUTING.md](CONTRIBUTING.md)** first. It covers the codebase map, the project's design rules, setting up a test site and running the test suites. Pull requests should be focused on one change, include tests, pass `npm test`, and update `CHANGELOG.md` and `ARCHITECTURE.md`.

---

## 🛟 Support & Security

- Support is provided through GitHub Issues on a best-effort basis.
- **Security issues**: please don't report them in public. Use GitHub's private vulnerability reporting (the repository's **Security** tab → *Report a vulnerability*), and allow time for a fix before disclosing details.

---

## 🙏 Credits & Third-Party Services

BitStream is built on the work of several open-source projects and talks to a few outside services. This section keeps their credits and licenses in one place and discloses every external request the plugin makes. **Keep it up to date whenever a library or service is added, upgraded, or removed.**

### Bundled Libraries

These ship inside the plugin under `assets/vendor/<library>/` and are served from your own site. Exact versions are pinned in [`tools/vendor/vendor.json`](tools/vendor/vendor.json).

| Library | Version | License | Location | Source |
|---|---|---|---|---|
| **Font Awesome Free** by Fonticons, Inc. | 7.3.1 | Icons: [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) · Fonts: [SIL OFL 1.1](https://openfontlicense.org/) · Code: MIT | `assets/vendor/fontawesome/` (incl. generated icon catalogue `icons.json`) | [fontawesome.com](https://fontawesome.com/license/free) |
| **html-to-image** by bubkoo | 1.11.13 | MIT | `assets/vendor/html-to-image/` | [github.com/bubkoo/html-to-image](https://github.com/bubkoo/html-to-image) |
| **Twemoji** (script) — Copyright Twitter, Inc and other contributors; maintained by jdecked | 17.0.3 | MIT | `assets/vendor/twemoji/` | [github.com/jdecked/twemoji](https://github.com/jdecked/twemoji) |
| **emoji-data** by Cal Henderson | 16.0.0 | MIT | `assets/vendor/emoji-data/` (trimmed `emoji.json` for the emoji picker) | [github.com/iamcal/emoji-data](https://github.com/iamcal/emoji-data) |

Each bundled library keeps its original license file next to its code.

### Font Awesome: Your Site's Copy or the Bundled One

If your site runs the official **[Font Awesome plugin](https://wordpress.org/plugins/font-awesome/)** configured with Font Awesome **6.5.2 or newer**, BitStream uses it instead of loading its own copy. That means:

- Only one copy of Font Awesome is loaded on your pages.
- **Font Awesome Pro and Kits work in BitStream.** The ReBit icon picker lists the icons of your site's Font Awesome version, with a tab for every style your license includes (for example Light, Thin, Duotone or Sharp with Pro) and a *Kit* tab with your Kit's custom icons. You can also type any class (for example `fa-duotone fa-rocket` or `fa-kit fa-my-logo`) into a mapping's *Icon Class* field.
- Both of the plugin's technologies are supported: *Web Font* and *SVG with JavaScript*.
- BitStream registers its minimum version with the Font Awesome plugin, and shows administrators a notice (on the Plugins, Font Awesome and BitStream screens) if the configured version is too old — for example a Kit set to "latest", which means Font Awesome 5.

Without the plugin (or with a version older than 6.5.2), BitStream loads its bundled Font Awesome Free 7.3.1. Developers whose theme already loads Font Awesome 6.5.2+ can tell BitStream to use it:

```php
add_filter('bitstream_use_site_font_awesome', '__return_true');
```

> **Privacy note:** the official Font Awesome plugin loads Font Awesome from Font Awesome's CDN (`use.fontawesome.com` or your Kit's `kit.fontawesome.com`); that is the plugin's own setting, not BitStream's. If you would rather keep everything self-hosted, deactivate the Font Awesome plugin and BitStream will use its bundled copy, served from your own site.

### Emoji Graphics (loaded from a CDN)

To keep emoji looking identical on every device, BitStream renders them with **Twemoji graphics** — Copyright Twitter, Inc and other contributors, licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) ([github.com/jdecked/twemoji](https://github.com/jdecked/twemoji)). The ~4,000 SVG images are not bundled (they would add about 8 MB); they are loaded from jsDelivr, pinned to the same Twemoji release as the bundled script (`cdn.jsdelivr.net/gh/jdecked/twemoji@v17.0.3/`) so the picker and images never drift apart.

### Updating Bundled Libraries

1. Check for new releases: `node tools/vendor/sync.mjs --outdated`
2. Bump the `version` in `tools/vendor/vendor.json`.
3. Rebuild: `node tools/vendor/sync.mjs` — fetches the exact versions from npm, copies only the needed files (plus license) into `assets/vendor/`, regenerates the icon catalogue and emoji data, and writes `includes/vendor-manifest.php`.
4. Run the test suite, then update the version table above and `CHANGELOG.md`.

Never edit `assets/vendor/` or `includes/vendor-manifest.php` by hand.

### Screenshots
The screenshots show a demo site with a fictional user. The photos in them are public-domain (CC0) Unsplash photos from Wikimedia Commons: [Breakfast (Unsplash)](https://commons.wikimedia.org/wiki/File:Breakfast_(Unsplash).jpg), [Landing over 25th April bridge (Unsplash)](https://commons.wikimedia.org/wiki/File:Landing_over_25th_April_bridge_(Unsplash).jpg), [Lisbon, Portugal (Unsplash 8RNmPVhbmEM)](https://commons.wikimedia.org/wiki/File:Lisbon,_Portugal_(Unsplash_8RNmPVhbmEM).jpg), [Lisbon, Portugal (Unsplash Brj1YY8FoD4)](https://commons.wikimedia.org/wiki/File:Lisbon,_Portugal_(Unsplash_Brj1YY8FoD4).jpg), [Lisbon, Portugal (Unsplash FX67CZyncA8)](https://commons.wikimedia.org/wiki/File:Lisbon,_Portugal_(Unsplash_FX67CZyncA8).jpg), [Rural Mountain Hiking (Unsplash)](https://commons.wikimedia.org/wiki/File:Rural_Mountain_Hiking_(Unsplash).jpg).

### External Services

BitStream connects to the services below. Requests made **by your server** expose your server's IP address to the service; requests made **by the visitor's browser** expose the visitor's IP address and user agent.

| Service | When it is used | Data sent | Made by | Terms / Privacy |
|---|---|---|---|---|
| **Any website you share** | When you attach a link (ReBit) in the composer, BitStream fetches the page to read its title, description and preview image (OpenGraph) and to recognise blog posts and articles. For WordPress blogs it also reads the post from the site's REST API (`/wp-json/wp/v2/posts/{id}`) for the author and featured image. | The shared URL | Server | Depends on the site |
| **Medium** (`medium.com/feed/…`) | Reading a shared Medium post from the author's or publication's public RSS feed (Medium does not serve its pages to servers). | The author or publication name | Server | [Terms](https://policy.medium.com/medium-terms-of-service-9db0094a1e0f) · [Privacy](https://policy.medium.com/medium-privacy-policy-f03bf92035c9) |
| **FxTwitter** (`api.fxtwitter.com`), a community-run X embed API | Reading the text, media and author of a shared X/Twitter post. | The post ID | Server | [FxEmbed](https://github.com/FxEmbed/FxEmbed) |
| **X / Twitter oEmbed** (`publish.x.com`) | Fallback for X posts when FxTwitter is unavailable (text only). | The post URL | Server | [Terms](https://x.com/en/tos) · [Privacy](https://x.com/en/privacy) |
| **Bluesky public API** (`public.api.bsky.app`) | Reading a shared Bluesky post. | The author's handle and the post ID | Server | [Terms](https://bsky.social/about/support/tos) · [Privacy](https://bsky.social/about/support/privacy-policy) |
| **Mastodon / fediverse servers** (the server in the shared link) | Reading a shared fediverse post from that server's public API (`/api/v1/statuses/{id}`). | The post ID | Server | Set by each server |
| **fxinstagram** (`fxinstagram.com`) and **FixEmbed** (`fixembed.app`), community-run Instagram embed fixers | Reading the caption, images and author of a shared Instagram post or reel. | The post URL | Server | [fxinstagram](https://fxinstagram.com) · [FixEmbed](https://fixembed.app) |
| **Meta oEmbed** (`graph.facebook.com/…/instagram_oembed`, `graph.threads.net/…/oembed`) | Official embed markup for Threads posts, and for Instagram posts when both fixers fail. | The post URL | Server | [Terms](https://www.facebook.com/terms.php) · [Privacy](https://www.facebook.com/privacy/policy/) |
| **Instagram / Threads widgets** (`instagram.com/embed.js`, `threads.com/embed.js`) | Only when a visitor clicks *Load post* on a Threads card (or an Instagram card shown as a widget). | Standard browser request (IP, user agent, referring page) | Visitor's browser | [Privacy](https://www.facebook.com/privacy/policy/) |
| **TikTok** (`tiktok.com/oembed`, `tiktok.com/player`) | Reading a shared video's title; the player loads only when a visitor presses play. | The video URL (server); standard browser request (player) | Server / Visitor's browser | [Terms](https://www.tiktok.com/legal/terms-of-service) · [Privacy](https://www.tiktok.com/legal/privacy-policy) |
| **YouTube, Vimeo, Spotify, SoundCloud** (oEmbed via WordPress) | Reading the title and thumbnail of a shared video or track; the player loads only when a visitor presses play (YouTube uses `youtube-nocookie.com`). | The shared URL (server); standard browser request (thumbnail, player) | Server / Visitor's browser | [YouTube](https://policies.google.com/privacy) · [Vimeo](https://vimeo.com/privacy) · [Spotify](https://www.spotify.com/legal/privacy-policy/) · [SoundCloud](https://soundcloud.com/pages/privacy) |
| **Media hosts of shared posts** (e.g. `pbs.twimg.com`, `cdn.bsky.app`, `cdninstagram.com`, `i.ytimg.com`, a blog's own images) | Images, avatars and videos in social and article cards are loaded directly from the network that hosts them (never copied to your site). | Standard browser request (IP, user agent); the referrer is not sent | Visitor's browser | Set by each network |
| **Other BitStream sites** | When you share a bit from another BitStream site, its public bit API (`/wp-json/bitstream/v1/bits/{id}`) is read. Your own site offers the same read-only API for published bits. | The bit ID | Server | Set by each site |
| **jsDelivr** (`cdn.jsdelivr.net`) | Loading Twemoji emoji graphics (SVG images, pinned release) wherever emoji are displayed or picked. | Standard browser request (IP, user agent, referring page) | Visitor's browser | [Terms](https://www.jsdelivr.com/terms) · [Privacy](https://www.jsdelivr.com/terms/privacy-policy-jsdelivr-net) |
| **Browser push services** (e.g. Google FCM, Mozilla, Apple) | Only if a visitor opts in to notifications: when a new bit is published, the server sends a notification to the push endpoint chosen by the visitor's browser. | A wake-up signal carrying only the new bit's ID, end-to-end encrypted for the visitor's browser (the push service cannot read it; no post content); the browser then fetches the notification text from your own site | Server | Set by each browser vendor |

**Links only (no data is sent unless a visitor clicks):** the RSS widget offers subscribe links for Feedly, Inoreader, NewsBlur and Pocket, and the footer links to this project on GitHub.

---

## 📄 License & Changelog

- **License**: Released under the [GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html).
- **Changelog**: Comprehensive release notes and version history are maintained in [CHANGELOG.md](CHANGELOG.md).