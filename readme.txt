=== BitStream ===
Contributors: facundopignanelli
Tags: microblog, timeline, social, pwa, fediverse
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 4.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Post short updates, photos and links from the page your readers see, and keep all of it on your own site.

== Description ==

BitStream adds a feed of short posts, called **bits**, to a WordPress page. You write them in a box at the top of the feed, without opening WP Admin. When a bit shares a link it is a **rebit**, and the link becomes a card. Readers can like, comment, search and subscribe, and install the feed as an app on their phone.

= Write and schedule =

* Write text with hashtags and emoji. Typing `#` suggests the hashtags you already use.
* Attach up to 10 images or videos: pick them, drop them on the composer or paste them. You can crop images before posting.
* Save drafts, or schedule a bit in your own timezone.
* Add a mood, or post a mood on its own.
* Edit and quote earlier bits in the same composer.

Authors, editors and administrators can publish. Contributors can write drafts.

= Share links as cards =

* **Posts** from X, Bluesky, Mastodon and other fediverse servers, Instagram and Threads show the author, text and media in one matching style.
* **Videos and music** from YouTube, Vimeo, TikTok, Spotify and SoundCloud show a cover. The player loads only when a visitor presses play.
* **Blog posts and articles** show the cover image, title, excerpt, author and reading time.
* **Bits**, from your site or another BitStream site, show as a quote.
* **Any other link** gets a preview with its title, description and image, which you can change before posting.

= Read and react =

* Search, or filter the feed by type, date, hashtag or mood.
* Like and comment. Visitors can like without an account.
* Open photos and videos in a full-screen viewer.
* Follow by RSS: everything, or only bits, rebits or moods.
* Share a bit as a link, or as an image ready for other networks.
* Read in light or dark. Colours come from your theme, and visitors can choose their own appearance.

= Use it as an app =

Install the feed from the browser and you can share photos, videos and links to it from other apps, and see the last saved feed when you are offline. Visitors can turn on push notifications for new bits.

= Join the fediverse =

With the [ActivityPub plugin](https://wordpress.org/plugins/activitypub/), people on Mastodon and other fediverse apps can follow your bits, and their replies arrive as comments. Tick **bit** in **Settings > ActivityPub > Post Types** to turn it on.

= Keep control of your content =

* Your bits are WordPress posts in your own database, and media you upload goes to your Media Library.
* Location and camera data are removed from images you upload through BitStream.
* Password-protected bits show only the password form, and stay out of feeds, filters and notifications.

= Shortcodes =

* `[bitstream]`: the feed. Add `infinite_scroll="true"` to load more bits as the reader scrolls, or `posts_per_page="20"` to change how many load at a time.
* `[bitstream mode="preview" limit="8"]`: a compact grid of recent bits, for a home page.
* `[bitstream_settings]`: BitStream's settings, on a page of their own.

The source code, with the unminified scripts and styles, the build tools and the developer documentation, is at [github.com/facundopignanelli/bitstream](https://github.com/facundopignanelli/bitstream).

== Installation ==

1. Install BitStream from **Plugins > Add New** and activate it.
2. Create a page, at any address you like, and add the `[bitstream]` shortcode.
3. Open the page while logged in and post your first bit.

Your bits, RSS feeds and app shortcuts take the address of that page. If you move the page later, they move with it and the old links keep working.

Installing the feed as an app needs HTTPS. Push notifications need HTTPS and PHP's OpenSSL extension. Image cropping and removing photo metadata need Imagick or GD.

== Frequently Asked Questions ==

= What happens to my bits if I delete the plugin? =

They are kept, with their media. Settings, caches and temporary files are removed. If you install BitStream again, your bits show as before. To remove everything, use **Settings > Advanced > Reset** in BitStream before deleting it.

= Where are the settings? =

In the feed itself: **Settings** in the sidebar, or in the **More** menu on a phone. Only administrators can change the site's settings.

= Can I use Font Awesome Pro or a Kit? =

Yes, with the official Font Awesome plugin set to Font Awesome 6.5.2 or newer. Otherwise BitStream uses the free version it comes with.

= Can I change the address of my feed? =

Yes. Change the address of the page as usual, or put it under another page. Bits, RSS feeds and app shortcuts follow it, and links to the old address are sent to the new one. The feed can also be your front page.

= The feed or its links show "page not found". What do I do? =

Open **Settings > Permalinks** and click **Save Changes**.

= Where do I report a bug? =

[Open an issue on GitHub](https://github.com/facundopignanelli/bitstream/issues). Please report security problems privately, from the repository's Security tab.

== Screenshots ==

1. The feed, with the composer at the top and filters on both sides.
2. The feed in dark mode.
3. The composer with text, a hashtag and an attached photo.
4. A blog post shared as a card.
5. Quoting an earlier bit in the composer.
6. Choosing a mood.
7. Hashtag suggestions while typing.
8. A photo open in the full-screen viewer.
9. A bit shared as an image.
10. The feed, the search screen and the More menu on a phone.
11. The preview grid, for a home page.
12. Labels and icons for shared websites.
13. The settings for the accent colour and the light or dark appearance.
14. The phone screens in dark mode.

== External services ==

BitStream contacts the services below. Requests made by your server show them your server's IP address. Requests made by a visitor's browser show them the visitor's IP address and browser details.

**Used when a writer shares a link, by your server**

* **The website you share**: the page is read for its title, description, image and article details. WordPress blogs are also read through their REST API. The site receives the shared URL. Its own terms apply.
* **Medium** (medium.com): the public RSS feed is read for a shared Medium post. It sends the author or publication name. [Terms](https://policy.medium.com/medium-terms-of-service-9db0094a1e0f), [privacy policy](https://policy.medium.com/medium-privacy-policy-f03bf92035c9).
* **FxTwitter** (api.fxtwitter.com): reads shared X posts. It sends the post ID. [Project page](https://github.com/FxEmbed/FxEmbed).
* **X** (publish.x.com): the fallback for X posts. It sends the post URL. [Terms](https://x.com/en/tos), [privacy policy](https://x.com/en/privacy).
* **Bluesky** (public.api.bsky.app): reads shared Bluesky posts. It sends the author's handle and the post ID. [Terms](https://bsky.social/about/support/tos), [privacy policy](https://bsky.social/about/support/privacy-policy).
* **Mastodon and other fediverse servers**: the server in the shared link is asked for the post. It sends the post ID. Each server sets its own terms.
* **fxinstagram** (fxinstagram.com) and **FixEmbed** (fixembed.app): read shared Instagram posts. They receive the post URL. [fxinstagram](https://fxinstagram.com), [FixEmbed](https://fixembed.app).
* **Meta** (graph.facebook.com, graph.threads.net): reads shared Threads posts, and Instagram posts when the services above fail. It sends the post URL. [Terms](https://www.facebook.com/terms.php), [privacy policy](https://www.facebook.com/privacy/policy/).
* **TikTok, YouTube, Vimeo, Spotify and SoundCloud**: read the title and thumbnail of a shared video or track. They receive the shared URL. Terms and privacy policies are listed below.
* **Other BitStream sites**: the public API of the other site is asked for a shared bit. It sends the bit ID. Each site sets its own terms.

Cards whose media links expire, such as Instagram and TikTok, are read again in the background from the same services.

**Used when a visitor views a shared post, by their browser**

* **The network or site that hosts the shared media**: images, avatars and videos in cards load from there, for example pbs.twimg.com (X), cdn.bsky.app (Bluesky), cdninstagram.com (Instagram) or i.ytimg.com (YouTube). It sends a standard browser request, without the referring page.
* **Instagram and Threads** (instagram.com, threads.com): their widget loads only when a visitor clicks *Load post*. It sends a standard browser request. [Terms](https://www.facebook.com/terms.php), [privacy policy](https://www.facebook.com/privacy/policy/).
* **Players**, which load only when a visitor presses play and send a standard browser request:
  * TikTok: [terms](https://www.tiktok.com/legal/terms-of-service), [privacy policy](https://www.tiktok.com/legal/privacy-policy).
  * YouTube (youtube-nocookie.com): [terms](https://www.youtube.com/t/terms), [privacy policy](https://policies.google.com/privacy).
  * Vimeo: [terms](https://vimeo.com/terms), [privacy policy](https://vimeo.com/privacy).
  * Spotify: [terms](https://www.spotify.com/legal/end-user-agreement/), [privacy policy](https://www.spotify.com/legal/privacy-policy/).
  * SoundCloud: [terms](https://soundcloud.com/terms-of-use), [privacy policy](https://soundcloud.com/pages/privacy).

**Used for push notifications, only for visitors who turn them on**

* **The push service of the visitor's browser** (Google, Mozilla, Apple or Microsoft): when you publish a bit, your server sends it an encrypted message with the bit's ID. The service cannot read it. The text of the notification comes from your own site. Terms: [Google](https://policies.google.com/terms), [Mozilla](https://www.mozilla.org/about/legal/terms/services/), [Apple](https://www.apple.com/legal/internet-services/), [Microsoft](https://www.microsoft.com/servicesagreement). Privacy policies: [Google](https://policies.google.com/privacy), [Mozilla](https://www.mozilla.org/privacy/), [Apple](https://www.apple.com/legal/privacy/), [Microsoft](https://privacy.microsoft.com/privacystatement).

== Credits ==

BitStream bundles these libraries, each with its own licence file:

* Font Awesome Free by Fonticons, Inc. (icons: CC BY 4.0, fonts: SIL OFL 1.1, code: MIT)
* html-to-image by bubkoo (MIT)
* Twemoji font by SableClient, made from the Twemoji drawings, copyright Twitter, Inc and other contributors, maintained by jdecked (drawings: CC BY 4.0, font code: Apache 2.0)
* emoji-data by Cal Henderson (MIT)

BitStream's code is free software under the GPL. The licence covers the code, not the use of the BitStream name and logo to brand other products.

== Changelog ==

= 4.0.0 =
* First public release. The full list of changes is in the [changelog on GitHub](https://github.com/facundopignanelli/bitstream/blob/main/CHANGELOG.md).
