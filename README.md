# <img src="assets/images/logo_192.png" alt="" height="40" align="center"> BitStream

**A microblog for your own WordPress site.** Post short updates, photos and links from the page your readers see, and keep all of it on your site.

![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)
![WordPress 5.8+](https://img.shields.io/badge/WordPress-5.8%2B-blue.svg)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-blue.svg)

![The BitStream feed with the composer at the top, and filters on both sides](.wordpress-org/screenshot-1.png)

BitStream adds a feed of short posts, called **bits**, to a WordPress page. You write them in a box at the top of the feed, without opening WP Admin. When a bit shares a link it is a **rebit**, and the link becomes a card. Readers can like, comment, search and subscribe, and install the feed as an app on their phone.

**Contents:** [Getting started](#getting-started) · [What you can do](#what-you-can-do) · [Shortcodes](#shortcodes) · [Settings](#settings) · [Questions](#questions) · [For developers](#for-developers) · [Credits & Third-Party Services](#credits--third-party-services) · [Contributing and support](#contributing-and-support) · [License](#license)

## Getting started

You need WordPress 5.8 or newer and PHP 7.4 or newer. BitStream is developed and tested on WordPress 7.2 and PHP 8.2.

1. Download the latest zip from the [Releases page](https://github.com/facundopignanelli/bitstream/releases), upload it in **Plugins → Add New → Upload Plugin**, and activate it.
2. Create a page, at any address you like, and add this shortcode:

   ```text
   [bitstream]
   ```

3. Open the page while logged in and post your first bit.

Your bits, RSS feeds and app shortcuts take the address of that page: with the feed at `/notes/`, a bit is at `/notes/bit-…/` and the RSS feed at `/notes/feed/`. If you move the page later, they move with it and the old links keep working.

Some features need a little more from your server:

| Feature | Needs |
|---|---|
| Installing the feed as an app | HTTPS |
| Push notifications | HTTPS and PHP's OpenSSL extension |
| Image cropping and removing photo metadata | Imagick or GD |

## What you can do

### Write and schedule

![The composer with text, a hashtag and an attached photo](.wordpress-org/screenshot-3.png)

- Write text with hashtags and emoji. Typing `#` suggests the hashtags you already use.
- Attach up to 10 images or videos: pick them, drop them on the composer or paste them. You can crop images before posting.
- Save drafts, or schedule a bit in your own timezone.
- Add a mood, or post a mood on its own. You can add, edit and reorder the moods.
- Edit and quote earlier bits in the same composer.
- Your text is saved as a draft if you leave the page before posting.

Authors, editors and administrators can publish. Contributors can write drafts.

### Share links as cards

![A rebit showing a blog post as a card with its cover image, title and author](.wordpress-org/screenshot-4.png)

Paste a link and BitStream builds a card for it:

- **Posts** from X, Bluesky, Mastodon and other fediverse servers, Instagram and Threads show the author, text and media in one matching style.
- **Videos and music** from YouTube, Vimeo, TikTok, Spotify and SoundCloud show a cover. The player loads only when a visitor presses play.
- **Blog posts and articles** show the cover image, title, excerpt, author and reading time.
- **Bits**, from your site or another BitStream site, show as a quote.
- **Any other link** gets a preview with its title, description and image, which you can change before posting.

You choose the label and icon for each website, such as "shared a video", in the settings.

### Read and react

![A photo from a bit open in the full-screen viewer](.wordpress-org/screenshot-8.png)

- Search, or filter the feed by type, date, hashtag or mood.
- Like and comment. Visitors can like without an account.
- Open photos and videos in a full-screen viewer, and swipe or use the arrow keys to move between them.
- Follow by RSS: everything, or only bits, rebits or moods.
- Share a bit as a link, or as an image ready for other networks.
- Read in light or dark. Colours come from your theme, and visitors can choose their own appearance.

![The feed in dark mode](.wordpress-org/screenshot-2.png)

### Use it as an app

![The feed, the search screen and the More menu on a phone](.wordpress-org/screenshot-10.png)

On a phone, BitStream has its own navigation bar and a button to write. Install it from the browser and you can also share photos, videos and links to it from other apps, and see the last saved feed when you are offline. Visitors can turn on push notifications for new bits.

### Join the fediverse

With the [ActivityPub plugin](https://wordpress.org/plugins/activitypub/), people on Mastodon and other fediverse apps can follow your bits, and their replies arrive as comments. Tick **bit** in **Settings → ActivityPub → Post Types** to turn it on.

### Keep control of your content

- Your bits are WordPress posts in your own database, and media you upload goes to your Media Library.
- Location and camera data are removed from images you upload through BitStream.
- Password-protected bits show only the password form, and stay out of feeds, filters and notifications.
- BitStream's code, styles and icons are served from your site. The outside services it does use are listed in [External Services](#external-services).

## Shortcodes

| Shortcode | What it shows |
|---|---|
| `[bitstream]` | The feed |
| `[bitstream mode="preview" limit="8"]` | A compact grid of recent bits, for a home page |
| `[bitstream_settings]` | BitStream's settings, on a page of their own |

`[bitstream]` accepts these options:

| Option | Default | What it does |
|---|---|---|
| `posts_per_page` | `10` | How many bits load at a time |
| `infinite_scroll` | `false` | Loads more bits as the reader scrolls |
| `show_load_more` | `true` | Shows the *Load More* button |
| `mode` | none | `preview` shows the compact grid |
| `limit` | none | The most bits to show in total |
| `exact_limit` | none | Preview only: shows exactly this many bits |

![The preview grid with recent bits in three columns](.wordpress-org/screenshot-11.png)

## Settings

Administrators open the settings from the feed: **Settings** in the sidebar, or in the **More** menu on a phone.

- **Personalisation:** the intro text, the accent colour, its shades for text and icons, and the light or dark appearance.
- **ReBit Mappings:** the label and icon for each website you share.
- **RSS Feeds:** the feed addresses.
- **Notifications:** push notifications for this device, and the site's push keys and subscribers.
- **Advanced:** app and image caches, logs, media cleanup and reset.

## Questions

**What happens to my bits if I delete the plugin?**
They are kept, with their media. Settings, caches and temporary files are removed. If you install BitStream again, your bits show as before. To remove everything, use **Settings → Advanced → Reset** in BitStream before deleting it.

**Can I use Font Awesome Pro or a Kit?**
Yes, with the official [Font Awesome plugin](https://wordpress.org/plugins/font-awesome/) set to Font Awesome 6.5.2 or newer. BitStream then uses that copy, and your own icons appear in the icon picker. Otherwise it uses the free version it comes with. The official plugin loads its icons from Font Awesome's servers. Without it, they come from your site.

**Can I change the address of my feed?**
Yes. Change the address of the page as usual, or put it under another page. Bits, RSS feeds and app shortcuts follow it, and links to the old address are sent to the new one. The feed can also be your front page: the rest then keeps the address it had, or `/bitstream/` if the feed never had one.

To use another page, take the shortcode out of the old one. With the feed on several pages, BitStream keeps using the first.

**The feed or its links show "page not found". What do I do?**
Open **Settings → Permalinks** and click **Save Changes**.

## For developers

- **[ARCHITECTURE.md](ARCHITECTURE.md)** lists every file, class, hook and test.
- **[CONTRIBUTING.md](CONTRIBUTING.md)** explains how to set up a test site, run the tests and build the release zip.
- **[CHANGELOG.md](CHANGELOG.md)** has the release notes.

To work from source, clone the repository into your plugins folder and activate BitStream:

```bash
cd wp-content/plugins
git clone https://github.com/facundopignanelli/bitstream.git
```

### Hooks

| Filter / action | What it changes |
|---|---|
| `bitstream_max_upload_size` | Largest upload the composer accepts, in bytes. |
| `bitstream_client_ip` | Visitor IP used by rate limits. Return the real client IP when the site is behind a reverse proxy or CDN. |
| `bitstream_is_bitstream_request` | Whether BitStream's styles and scripts load on the current page. |
| `bitstream_url_base` | The path that bits, RSS feeds and app shortcuts are under, such as `notes` or `about/notes` (the feed page's own by default). |
| `bitstream_use_site_font_awesome` | Use a Font Awesome 6.5.2+ that your theme already loads. |
| `bitstream_strip_image_metadata` | Whether an upload has its location/camera metadata removed. |
| `bitstream_og_user_agent` | User agent used when fetching link previews. |
| `bitstream_push_service_hosts` | Push services that subscriptions may point to. |
| `bitstream_embed_providers` | Social embed providers (add or replace one). |
| `bitstream_article_post_types` | Post types of this site shown as article cards when rebitted. |
| `bitstream_bit_api_data` | Data returned by the public bit API (`/wp-json/bitstream/v1/bits/{id}`). |
| `bitstream_theme_palette` | Theme colours offered as accent colours. |
| `bitstream_mark_button_colors` | Mark BitStream's buttons as having their own colours, for themes that colour every button (on by default for Twenty Twenty-One). |
| `bitstream_media_usage_ignored_post_types` | Post types whose content does not keep media "in use" for the media cleanup (copies such as the ActivityPub outbox). |
| `bitstream_before_share_upload` (action) | Runs before files shared to the app are uploaded. |

If your theme already loads Font Awesome 6.5.2 or newer, tell BitStream to use it:

```php
add_filter('bitstream_use_site_font_awesome', '__return_true');
```

### Branding a test site

To tell a test copy of your site from the live one, add **one** of these lines to its `wp-config.php`:

```php
define('BITSTREAM_NIGHTLY', true); // "BitStream Nightly": its own app name, icon and blue colour
define('BITSTREAM_BETA', true);    // "BS BETA": only the app name changes
```

## Credits & Third-Party Services

### Bundled Libraries

These ship with the plugin, each with its own licence file, and are served from your site.

| Library | Version | License | Location | Source |
|---|---|---|---|---|
| **Font Awesome Free** by Fonticons, Inc. | 7.3.1 | Icons: [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) · Fonts: [SIL OFL 1.1](https://openfontlicense.org/) · Code: MIT | `assets/vendor/fontawesome/` (incl. generated icon catalogue `icons.json`) | [fontawesome.com](https://fontawesome.com/license/free) |
| **html-to-image** by bubkoo | 1.11.13 | MIT | `assets/vendor/html-to-image/` | [github.com/bubkoo/html-to-image](https://github.com/bubkoo/html-to-image) |
| **Twemoji font** by SableClient, made from the Twemoji drawings | 1.1.2 (Twemoji 17) | Drawings: [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) · Font code: Apache 2.0 | `assets/vendor/twemoji/` | [git.sable.moe/SableClient/twemoji](https://git.sable.moe/SableClient/twemoji) |
| **emoji-data** by Cal Henderson | 16.0.0 | MIT | `assets/vendor/emoji-data/` (trimmed `emoji.json` for the emoji picker) | [github.com/iamcal/emoji-data](https://github.com/iamcal/emoji-data) |

Emoji are drawn with **Twemoji graphics**, copyright Twitter, Inc and other contributors, maintained at [jdecked/twemoji](https://github.com/jdecked/twemoji) and licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). They come as one font of about 630 KB, so emoji look the same on every device. A browser downloads it once, the first time a page shows an emoji.

Versions are pinned in [`tools/vendor/vendor.json`](tools/vendor/vendor.json). To update one, change its version there and run `node tools/vendor/sync.mjs`, then update the table above. Never edit `assets/vendor/` by hand.

### External Services

BitStream connects to the services below. A request made **by your server** shows the service your server's IP address. A request made **by the visitor's browser** shows it the visitor's IP address and browser details.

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
| **Browser push services** (e.g. Google FCM, Mozilla, Apple) | Only if a visitor opts in to notifications: when a new bit is published, the server sends a notification to the push endpoint chosen by the visitor's browser. | A wake-up signal carrying only the new bit's ID, end-to-end encrypted for the visitor's browser (the push service cannot read it; no post content); the browser then fetches the notification text from your own site | Server | Set by each browser vendor |

The RSS settings link to Feedly, Inoreader and NewsBlur, and the feed links to this project on GitHub. Nothing is sent to them unless someone clicks.

### Screenshots

The screenshots and banners show a demo site with a fictional user. The photos in them are public-domain (CC0) Unsplash photos from Wikimedia Commons: [Breakfast (Unsplash)](https://commons.wikimedia.org/wiki/File:Breakfast_(Unsplash).jpg), [Landing over 25th April bridge (Unsplash)](https://commons.wikimedia.org/wiki/File:Landing_over_25th_April_bridge_(Unsplash).jpg), [Lisbon, Portugal (Unsplash 8RNmPVhbmEM)](https://commons.wikimedia.org/wiki/File:Lisbon,_Portugal_(Unsplash_8RNmPVhbmEM).jpg), [Lisbon, Portugal (Unsplash Brj1YY8FoD4)](https://commons.wikimedia.org/wiki/File:Lisbon,_Portugal_(Unsplash_Brj1YY8FoD4).jpg), [Lisbon, Portugal (Unsplash FX67CZyncA8)](https://commons.wikimedia.org/wiki/File:Lisbon,_Portugal_(Unsplash_FX67CZyncA8).jpg), [Rural Mountain Hiking (Unsplash)](https://commons.wikimedia.org/wiki/File:Rural_Mountain_Hiking_(Unsplash).jpg).

## Contributing and support

Bug reports, ideas, documentation and code are all welcome.

- **Found a bug or have an idea?** [Open an issue](https://github.com/facundopignanelli/bitstream/issues). For a bug, include the steps to reproduce it, your WordPress and PHP versions, and your browser.
- **Want to send code?** Read [CONTRIBUTING.md](CONTRIBUTING.md) first.
- **Found a security problem?** Please don't open a public issue. Use **Security → Report a vulnerability** in this repository.

## License

BitStream is free software under the [GNU General Public License v2.0 or later](LICENSE).

### Name and Logo

The GPL covers BitStream's code: you may use, change and redistribute it, including commercially, as long as what you distribute stays under the GPL. It does not give permission to use the **BitStream name and logo** as the brand of another product. If you distribute a modified or paid version:

- Give it its own name and logo.
- Don't suggest that it is the official BitStream, or that the BitStream project made or endorses it.

Saying truthfully that your version is "based on BitStream" is fine, and the copyright notices must stay. Nothing here limits the rights the GPL gives you to the code.
