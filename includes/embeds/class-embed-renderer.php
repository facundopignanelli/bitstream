<?php
/**
 * Markup for social embed cards, printed (and escaped) piece by piece.
 *
 * One layout for every network: author header, rich text, media grid, link card and a
 * quoted post. Video/audio players and official widgets are click-to-load, so no
 * third-party code runs until the visitor asks for it. Behaviour lives in
 * assets/js/bitstream-embeds.js, styles in assets/css/bitstream-embeds.css.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Renderer
{
    /** Guards against bits that rebit each other. */
    private static $local_depth = 0;

    /**
     * Print the label line and the card of a rebit.
     */
    public static function print_rebit($post_id, array $card, $rebit_url)
    {
        BitStream_Embeds::maybe_schedule_refresh($post_id, $card);
        $card = self::live_article($card);

        self::print_label($card, $rebit_url);

        if (!empty($card['local_id']) && self::$local_depth < 1 && BitStream_Bit_API::is_public_bit($card['local_id'])) {
            self::$local_depth++;
            BitStream_Content_Display::print_quoted_box((int) $card['local_id'], 1, 'bs-embed-local');
            self::$local_depth--;
            return;
        }

        self::print_card($card);
    }

    /**
     * Posts on this site are shown as they are now (title, excerpt or image may have changed).
     */
    private static function live_article(array $card)
    {
        if (empty($card['local_post'])) {
            return $card;
        }
        $fresh = BitStream_Embed_Provider_Article::local_card((int) $card['local_post']);
        return $fresh ? BitStream_Embeds::normalize($fresh) : $card;
    }

    /**
     * "shared a post" line: the site's domain mappings win over the provider's default.
     */
    public static function label(array $card, $rebit_url)
    {
        ob_start();
        self::print_label($card, $rebit_url);
        return ob_get_clean();
    }

    /** Print label(). */
    public static function print_label(array $card, $rebit_url)
    {
        if (($card['provider'] ?? '') === 'bitstream') {
            echo '<div class="bit-rebit-label bit-rebit-label--bitstream">';
            self::print_icon($card);
            echo ' ' . esc_html(self::bitstream_label($card)) . '</div>';
            return;
        }
        $map = BitStream_ReBit_Mappings::get_mapping_for_domain((string) wp_parse_url($rebit_url, PHP_URL_HOST), $rebit_url);
        $icon = $map['icon'] ?? ($card['icon'] ?? 'fa-solid fa-link');
        $text = $map['label'] ?? (($card['label'] ?? '') !== '' ? $card['label'] : __('shared a link', 'bitstream'));
        echo '<div class="bit-rebit-label"><i class="' . esc_attr($icon) . '" aria-hidden="true"></i> ' . esc_html($text) . '</div>';
    }

    /**
     * "shared a bit" or "shared a rebit". Bits on this site are checked live (a bit can
     * gain or lose its link when edited); other sites' bits carry the label from their API.
     */
    private static function bitstream_label(array $card)
    {
        if (!empty($card['local_id'])) {
            return BitStream_Bit::is_rebit((int) $card['local_id'])
                ? __('shared a rebit', 'bitstream')
                : __('shared a bit', 'bitstream');
        }
        return ($card['label'] ?? '') !== '' ? $card['label'] : __('shared a bit', 'bitstream');
    }

    /**
     * Print a card's network icon: Font Awesome classes, or BitStream's own logo for bits.
     */
    private static function print_icon(array $card, $fallback = '')
    {
        if (($card['provider'] ?? '') === 'bitstream') {
            echo '<img class="bs-embed-logo" src="' . esc_url(self::logo_url(!empty($card['local_id']))) . '" alt="" aria-hidden="true">';
            return;
        }
        $classes = ($card['icon'] ?? '') !== '' ? $card['icon'] : $fallback;
        if ($classes !== '') {
            echo '<i class="' . esc_attr($classes) . '" aria-hidden="true"></i>';
        }
    }

    /**
     * BitStream's logo (the nightly variant for bits on a nightly test build of this site).
     */
    public static function logo_url($local = true)
    {
        $file = $local ? BitStream_PWA_Manager::branding()['logo_svg'] : 'bitstream.svg';
        return BITSTREAM_PLUGIN_URL . 'assets/images/' . $file;
    }

    /**
     * Card markup (no label line). Used by the timeline and the composer preview.
     */
    public static function card(array $card)
    {
        ob_start();
        self::print_card($card);
        return ob_get_clean();
    }

    /** Print card(). */
    public static function print_card(array $card)
    {
        $type = $card['type'] ?? 'post';
        echo '<div class="' . esc_attr('bs-embed bs-embed--' . sanitize_html_class($card['provider'] ?? 'link') . ' bs-embed--type-' . sanitize_html_class($type)) . '">';
        if ($type === 'article') {
            self::article($card);
        } elseif ($type === 'widget' && !empty($card['widget']['html'])) {
            self::widget($card);
        } elseif (!empty($card['player']['src']) && ($type === 'video' || $type === 'audio')) {
            self::player($card);
        } else {
            self::post($card, false);
        }
        echo '</div>';
    }

    /**
     * Print srcset/sizes for an image that has a smaller preview of known width (e.g. Mastodon's
     * preview_url), so the browser does not download the original (often 1 MB+) for a card.
     */
    private static function print_srcset(array $m)
    {
        $thumb_width = (int) ($m['thumb_width'] ?? 0);
        $width = (int) ($m['width'] ?? 0);
        if (empty($m['thumb']) || empty($m['url']) || $m['thumb'] === $m['url'] || $thumb_width <= 0 || $width <= $thumb_width) {
            return;
        }
        echo ' srcset="' . esc_attr(esc_url($m['thumb']) . ' ' . $thumb_width . 'w, ' . esc_url($m['url']) . ' ' . $width . 'w') . '" sizes="(max-width: 700px) 100vw, 600px"';
    }

    private static function post(array $card, $is_quote)
    {
        echo '<div class="bs-embed-post' . ($is_quote ? ' bs-embed-quote' : '') . '">';
        self::header($card, $is_quote);

        $text = self::text_html($card);
        if ($text !== '') {
            echo '<div class="bs-embed-text">' . wp_kses($text, BitStream_Embeds::TEXT_OUTPUT_HTML) . '</div>';
        }
        if (!empty($card['media'])) {
            self::media($card);
        } elseif (!empty($card['link']['url'])) {
            self::link($card['link']);
        }
        if (!$is_quote && !empty($card['quote'])) {
            self::post($card['quote'], true);
        }
        if (!$is_quote) {
            self::footer($card);
        }
        echo '</div>';
    }

    private static function header(array $card, $compact)
    {
        $author = $card['author'] ?? [];
        $name = $author['name'] ?? '';
        $handle = $author['handle'] ?? '';
        if ($name === '' && $handle === '') {
            $name = $card['network'] ?? '';
        }
        $profile = !empty($author['url']) ? $author['url'] : ($card['url'] ?? '');

        echo '<div class="bs-embed-header">';
        echo '<a class="bs-embed-author" href="' . esc_url($profile) . '" target="_blank" rel="noopener noreferrer nofollow">';
        self::avatar($author['avatar'] ?? '', $name !== '' ? $name : $handle, $compact);
        echo '<span class="bs-embed-who"><span class="bs-embed-name">' . esc_html($name !== '' ? $name : $handle) . '</span>';
        if ($handle !== '' && $handle !== $name) {
            echo '<span class="bs-embed-handle">' . esc_html($handle) . '</span>';
        }
        echo '</span></a>';
        if (!$compact && (!empty($card['icon']) || ($card['provider'] ?? '') === 'bitstream')) {
            echo '<a class="bs-embed-network" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow" title="' . esc_attr(sprintf(
                /* translators: %s: network name */
                __('Open on %s', 'bitstream'),
                $card['network'] ?? ''
            )) . '">';
            self::print_icon($card);
            echo '<span class="screen-reader-text">' . esc_html($card['network'] ?? '') . '</span></a>';
        }
        echo '</div>';
    }

    /**
     * Avatar image; bitstream-embeds.js swaps a broken one for the initial.
     */
    private static function avatar($src, $name, $compact)
    {
        $initial = mb_substr(ltrim($name, '@'), 0, 1);
        $initial = function_exists('mb_strtoupper') ? mb_strtoupper($initial, 'UTF-8') : strtoupper($initial);
        $class = 'bs-embed-avatar' . ($compact ? ' bs-embed-avatar--small' : '');
        if ($src === '') {
            echo '<span class="' . esc_attr($class) . ' bs-embed-avatar--initial" aria-hidden="true">' . esc_html($initial) . '</span>';
            return;
        }
        echo '<img class="' . esc_attr($class) . '" src="' . esc_url($src) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" data-initial="' . esc_attr($initial) . '">';
    }

    private static function text_html(array $card)
    {
        if (!empty($card['html'])) {
            return BitStream_Embeds::kses_text_html($card['html']);
        }
        if (!empty($card['text'])) {
            return BitStream_Embeds::kses_text_html(make_clickable(nl2br(esc_html($card['text']), false)));
        }
        return '';
    }

    private static function media(array $card)
    {
        $items = array_slice($card['media'], 0, 4);
        $count = count($items);
        echo '<div class="bs-embed-media bs-embed-media--' . (int) $count . '">';
        foreach ($items as $m) {
            $alt = $m['alt'] ?? '';
            echo '<div class="bs-embed-media-item bs-embed-media-item--' . esc_attr($m['type']) . '"';
            if (!empty($m['width']) && !empty($m['height'])) {
                echo ' style="--bs-ratio:' . (int) $m['width'] . '/' . (int) $m['height'] . '"';
            }
            echo '>';
            if ($m['type'] === 'image') {
                echo '<a href="' . esc_url($card['url'] ?? $m['url']) . '" target="_blank" rel="noopener noreferrer nofollow">'
                    . '<img src="' . esc_url($m['url'] ?: $m['thumb']) . '"';
                self::print_srcset($m);
                echo ' alt="' . esc_attr($alt) . '" loading="lazy" decoding="async" referrerpolicy="no-referrer"></a>';
            } elseif (self::is_playable($m['url'])) {
                $gif = $m['type'] === 'gif';
                echo '<video src="' . esc_url($m['url']) . '"' . ($m['thumb'] ? ' poster="' . esc_url($m['thumb']) . '"' : '')
                    . ($gif ? ' autoplay loop muted' : ' controls preload="none"') . ' playsinline referrerpolicy="no-referrer" aria-label="' . esc_attr($alt) . '"></video>';
            } else {
                // Streams browsers can't play natively (HLS): poster linking to the post.
                echo '<a class="bs-embed-media-poster" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">'
                    . ($m['thumb'] ? '<img src="' . esc_url($m['thumb']) . '" alt="' . esc_attr($alt) . '" loading="lazy" decoding="async" referrerpolicy="no-referrer">' : '')
                    . '<span class="bs-embed-play-icon" aria-hidden="true"><i class="fa-solid fa-play"></i></span>'
                    . '<span class="screen-reader-text">' . esc_html__('Watch the video', 'bitstream') . '</span></a>';
            }
            echo '</div>';
        }
        if (count($card['media']) > 4) {
            echo '<a class="bs-embed-media-more" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">+' . (int) (count($card['media']) - 4) . '</a>';
        }
        echo '</div>';
    }

    private static function is_playable($url)
    {
        $path = strtolower((string) wp_parse_url($url, PHP_URL_PATH));
        return $path !== '' && substr($path, -5) !== '.m3u8';
    }

    private static function link(array $link)
    {
        $host = BitStream_Embeds::host($link['url']);
        echo '<a class="bs-embed-link" href="' . esc_url($link['url']) . '" target="_blank" rel="noopener noreferrer nofollow">';
        if (!empty($link['image'])) {
            echo '<img class="bs-embed-link-image" src="' . esc_url($link['image']) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        }
        echo '<span class="bs-embed-link-body"><span class="bs-embed-link-host">' . esc_html($host) . '</span>';
        if (!empty($link['title'])) {
            echo '<span class="bs-embed-link-title">' . esc_html($link['title']) . '</span>';
        }
        if (!empty($link['description'])) {
            echo '<span class="bs-embed-link-desc">' . esc_html($link['description']) . '</span>';
        }
        echo '</span></a>';
    }

    private static function footer(array $card)
    {
        echo '<div class="bs-embed-footer">';
        if (!empty($card['created_at'])) {
            echo '<a class="bs-embed-time" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">'
                . '<time datetime="' . esc_attr(gmdate('c', (int) $card['created_at'])) . '">'
                . esc_html(wp_date(get_option('date_format') . ' · ' . get_option('time_format'), (int) $card['created_at']))
                . '</time></a>';
        }
        if (!empty($card['network'])) {
            echo '<span class="bs-embed-via">' . esc_html($card['network']) . '</span>';
        }
        echo '</div>';
    }

    /**
     * Blog post / article: cover, site, title, excerpt, byline. The whole card links to the post.
     */
    private static function article(array $card)
    {
        $image = '';
        foreach ((array) ($card['media'] ?? []) as $m) {
            $image = $m['type'] === 'image' ? ($m['url'] ?? '') : ($m['thumb'] ?? '');
            if ($image !== '') {
                $alt = $m['alt'] ?? '';
                break;
            }
        }

        echo '<a class="bs-embed-article" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">';
        if ($image !== '') {
            echo '<span class="bs-embed-article-cover"><img src="' . esc_url($image) . '" alt="' . esc_attr($alt) . '" loading="lazy" decoding="async" referrerpolicy="no-referrer"></span>';
        }
        echo '<span class="bs-embed-article-body">';

        $site = $card['network'] ?? '';
        echo '<span class="bs-embed-article-site">';
        if (!empty($card['site_icon'])) {
            echo '<img class="bs-embed-article-site-icon" src="' . esc_url($card['site_icon']) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        }
        self::print_icon($card, 'fa-solid fa-newspaper');
        echo '<span class="bs-embed-article-site-name">' . esc_html($site !== '' ? $site : BitStream_Embeds::host($card['url'] ?? '')) . '</span></span>';

        if (!empty($card['title'])) {
            echo '<span class="bs-embed-article-title">' . esc_html($card['title']) . '</span>';
        }
        if (!empty($card['text'])) {
            echo '<span class="bs-embed-article-excerpt">' . esc_html($card['text']) . '</span>';
        }

        $author = $card['author'] ?? [];
        $who = ($author['name'] ?? '') !== '' ? $author['name'] : ($author['handle'] ?? '');
        $created = (int) ($card['created_at'] ?? 0);
        $minutes = (int) ($card['minutes'] ?? 0);
        if ($who !== '' || $created || $minutes) {
            echo '<span class="bs-embed-article-meta">';
            if ($who !== '') {
                if (!empty($author['avatar'])) {
                    self::avatar($author['avatar'], $who, true);
                }
                echo '<span class="bs-embed-article-author">' . esc_html($who) . '</span>';
            }
            if ($created) {
                echo ($who !== '' ? '<span class="bs-embed-article-sep" aria-hidden="true">·</span>' : '')
                    . '<span><time datetime="' . esc_attr(gmdate('c', $created)) . '">' . esc_html(wp_date(get_option('date_format'), $created)) . '</time></span>';
            }
            if ($minutes) {
                echo ($who !== '' || $created ? '<span class="bs-embed-article-sep" aria-hidden="true">·</span>' : '') . '<span>' . esc_html(sprintf(
                    /* translators: %d: minutes */
                    _n('%d min read', '%d min read', $minutes, 'bitstream'),
                    $minutes
                )) . '</span>';
            }
            echo '</span>';
        }
        echo '</span></a>';
    }

    /**
     * Click-to-load video/audio player.
     */
    private static function player(array $card)
    {
        $p = $card['player'];
        $audio = ($p['kind'] ?? '') === 'audio';
        $style = $audio
            ? '--bs-player-height:' . max(80, (int) ($p['height'] ?? 152)) . 'px'
            : '--bs-ratio:' . max(1, (int) ($p['width'] ?? 16)) . '/' . max(1, (int) ($p['height'] ?? 9));
        $title = $card['title'] ?? '';
        $network = $card['network'] ?? '';

        echo '<div class="bs-embed-player' . ($audio ? ' bs-embed-player--audio' : '') . '" style="' . esc_attr($style) . '" data-src="' . esc_url($p['src']) . '" data-title="' . esc_attr($title !== '' ? $title : $network) . '">';
        echo '<button type="button" class="bs-embed-player-start" aria-label="' . esc_attr(sprintf(
            /* translators: 1: title, 2: network */
            __('Play %1$s (loads %2$s)', 'bitstream'),
            $title,
            $network
        )) . '">';
        if (!empty($p['thumb'])) {
            echo '<img src="' . esc_url($p['thumb']) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        } else {
            echo '<span class="bs-embed-player-placeholder">';
            self::print_icon($card, 'fa-solid fa-play');
            echo '</span>';
        }
        echo '<span class="bs-embed-play-icon" aria-hidden="true"><i class="fa-solid fa-play"></i></span>';
        echo '</button></div>';

        $author = $card['author']['name'] ?? '';
        echo '<div class="bs-embed-caption">';
        if ($title !== '') {
            echo '<a class="bs-embed-caption-title" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html($title) . '</a>';
        }
        $who = $author !== '' ? $author : ($card['author']['handle'] ?? '');
        $meta = array_unique(array_filter([$who, $network]));
        if ($meta) {
            echo '<span class="bs-embed-caption-meta">';
            if (($card['icon'] ?? '') !== '' || ($card['provider'] ?? '') === 'bitstream') {
                self::print_icon($card);
                echo ' ';
            }
            echo esc_html(implode(' · ', $meta)) . '</span>';
        }
        echo '</div>';
    }

    /**
     * Official widget (Instagram/Threads without data): loaded on click.
     */
    private static function widget(array $card)
    {
        $network = $card['network'] ?? '';
        echo '<div class="bs-embed-widget" data-script="' . esc_url($card['widget']['script'] ?? '') . '">';
        echo '<template>' . wp_kses($card['widget']['html'], BitStream_Embeds::WIDGET_HTML) . '</template>';
        echo '<div class="bs-embed-widget-placeholder">';
        self::header($card, false);
        echo '<button type="button" class="bs-embed-widget-load">' . esc_html(sprintf(
            /* translators: %s: network name */
            __('Load post from %s', 'bitstream'),
            $network
        )) . '</button>';
        echo '<a class="bs-embed-widget-open" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html(sprintf(
            /* translators: %s: network name */
            __('Open on %s', 'bitstream'),
            $network
        )) . '</a>';
        echo '</div></div>';
    }
}
