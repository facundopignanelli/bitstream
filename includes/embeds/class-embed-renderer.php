<?php
/**
 * Markup for social embed cards.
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
     * Label line + card for a rebit.
     */
    public static function render($post_id, array $card, $rebit_url)
    {
        BitStream_Embeds::maybe_schedule_refresh($post_id, $card);
        $card = self::live_article($card);

        $html = self::label($card, $rebit_url);

        if (!empty($card['local_id']) && self::$local_depth < 1 && BitStream_Bit_API::is_public_bit($card['local_id'])) {
            self::$local_depth++;
            $html .= '<div class="bitstream-quoted-preview bs-embed-local" data-permalink="' . esc_url(BitStream_Bit_API::bit_url($card['local_id'])) . '">'
                . BitStream_Content_Display::render_nested_quoted_card((int) $card['local_id'], 1)
                . '</div>';
            self::$local_depth--;
            return $html;
        }

        return $html . self::card($card);
    }

    /**
     * Posts on this site are shown as they are now (title, excerpt or image may have changed).
     */
    private static function live_article(array $card)
    {
        if (empty($card['local_post']) || !class_exists('BitStream_Embed_Provider_Article')) {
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
        if (($card['provider'] ?? '') === 'bitstream') {
            return '<div class="bit-rebit-label bit-rebit-label--bitstream">' . self::icon($card) . ' ' . esc_html(self::bitstream_label($card)) . '</div>';
        }
        $map = class_exists('BitStream_ReBit_Mappings')
            ? BitStream_ReBit_Mappings::get_mapping_for_domain((string) wp_parse_url($rebit_url, PHP_URL_HOST), $rebit_url)
            : null;
        $icon = $map['icon'] ?? ($card['icon'] ?? 'fa-solid fa-link');
        $text = $map['label'] ?? (($card['label'] ?? '') !== '' ? $card['label'] : __('shared a link', 'bitstream'));
        return '<div class="bit-rebit-label"><i class="' . esc_attr($icon) . '" aria-hidden="true"></i> ' . esc_html($text) . '</div>';
    }

    /**
     * "shared a bit" or "shared a rebit". Bits on this site are checked live (a bit can
     * gain or lose its link when edited); other sites' bits carry the label from their API.
     */
    private static function bitstream_label(array $card)
    {
        if (!empty($card['local_id'])) {
            return get_post_meta((int) $card['local_id'], 'bitstream_rebit_url', true) !== ''
                ? __('shared a rebit', 'bitstream')
                : __('shared a bit', 'bitstream');
        }
        return ($card['label'] ?? '') !== '' ? $card['label'] : __('shared a bit', 'bitstream');
    }

    /**
     * A card's network icon: Font Awesome classes, or BitStream's own logo for bits.
     */
    private static function icon(array $card, $fallback = '')
    {
        if (($card['provider'] ?? '') === 'bitstream') {
            return '<img class="bs-embed-logo" src="' . esc_url(self::logo_url(!empty($card['local_id']))) . '" alt="" aria-hidden="true">';
        }
        $classes = ($card['icon'] ?? '') !== '' ? $card['icon'] : $fallback;
        return $classes !== '' ? '<i class="' . esc_attr($classes) . '" aria-hidden="true"></i>' : '';
    }

    /**
     * BitStream's logo (the nightly variant for bits on a nightly test build of this site).
     */
    public static function logo_url($local = true)
    {
        $nightly = $local && class_exists('BitStream_PWA_Manager') && BitStream_PWA_Manager::is_nightly_instance();
        return BITSTREAM_PLUGIN_URL . 'assets/images/' . ($nightly ? 'bitstream-nightly.svg' : 'bitstream.svg');
    }

    /**
     * Card markup (no label line). Used by the timeline and the composer preview.
     */
    public static function card(array $card)
    {
        $provider = sanitize_html_class($card['provider'] ?? 'link');
        $type = $card['type'] ?? 'post';
        $classes = 'bs-embed bs-embed--' . $provider . ' bs-embed--type-' . sanitize_html_class($type);

        if ($type === 'article') {
            return '<div class="' . esc_attr($classes) . '">' . self::article($card) . '</div>';
        }
        if ($type === 'widget' && !empty($card['widget']['html'])) {
            return '<div class="' . esc_attr($classes) . '">' . self::widget($card) . '</div>';
        }
        if (!empty($card['player']['src']) && ($type === 'video' || $type === 'audio')) {
            return '<div class="' . esc_attr($classes) . '">' . self::player($card) . '</div>';
        }
        return '<div class="' . esc_attr($classes) . '">' . self::post($card, false) . '</div>';
    }

    /**
     * srcset/sizes for an image that has a smaller preview of known width (e.g. Mastodon's
     * preview_url), so the browser does not download the original (often 1 MB+) for a card.
     */
    private static function image_srcset(array $m)
    {
        $thumb_width = (int) ($m['thumb_width'] ?? 0);
        $width = (int) ($m['width'] ?? 0);
        if (empty($m['thumb']) || empty($m['url']) || $m['thumb'] === $m['url'] || $thumb_width <= 0 || $width <= $thumb_width) {
            return '';
        }
        return ' srcset="' . esc_attr(esc_url($m['thumb']) . ' ' . $thumb_width . 'w, ' . esc_url($m['url']) . ' ' . $width . 'w') . '" sizes="(max-width: 700px) 100vw, 600px"';
    }

    private static function post(array $card, $is_quote)
    {
        $out = '<div class="bs-embed-post' . ($is_quote ? ' bs-embed-quote' : '') . '">';
        $out .= self::header($card, $is_quote);

        $text = self::text_html($card);
        if ($text !== '') {
            $out .= '<div class="bs-embed-text">' . $text . '</div>';
        }
        if (!empty($card['media'])) {
            $out .= self::media($card);
        } elseif (!empty($card['link']['url'])) {
            $out .= self::link($card['link']);
        }
        if (!$is_quote && !empty($card['quote'])) {
            $out .= self::post($card['quote'], true);
        }
        if (!$is_quote) {
            $out .= self::footer($card);
        }
        return $out . '</div>';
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

        $out = '<div class="bs-embed-header">';
        $out .= '<a class="bs-embed-author" href="' . esc_url($profile) . '" target="_blank" rel="noopener noreferrer nofollow">';
        $out .= self::avatar($author['avatar'] ?? '', $name !== '' ? $name : $handle, $compact);
        $out .= '<span class="bs-embed-who"><span class="bs-embed-name">' . esc_html($name !== '' ? $name : $handle) . '</span>';
        if ($handle !== '' && $handle !== $name) {
            $out .= '<span class="bs-embed-handle">' . esc_html($handle) . '</span>';
        }
        $out .= '</span></a>';
        if (!$compact && (!empty($card['icon']) || ($card['provider'] ?? '') === 'bitstream')) {
            $out .= '<a class="bs-embed-network" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow" title="' . esc_attr(sprintf(
                /* translators: %s: network name */
                __('Open on %s', 'bitstream'),
                $card['network'] ?? ''
            )) . '">' . self::icon($card) . '<span class="screen-reader-text">' . esc_html($card['network'] ?? '') . '</span></a>';
        }
        return $out . '</div>';
    }

    /**
     * Avatar image; bitstream-embeds.js swaps a broken one for the initial.
     */
    private static function avatar($src, $name, $compact)
    {
        $initial = function_exists('mb_substr') ? mb_strtoupper(mb_substr(ltrim($name, '@'), 0, 1)) : strtoupper(substr(ltrim($name, '@'), 0, 1));
        $class = 'bs-embed-avatar' . ($compact ? ' bs-embed-avatar--small' : '');
        if ($src === '') {
            return '<span class="' . $class . ' bs-embed-avatar--initial" aria-hidden="true">' . esc_html($initial) . '</span>';
        }
        return '<img class="' . $class . '" src="' . esc_url($src) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" data-initial="' . esc_attr($initial) . '">';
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
        $out = '<div class="bs-embed-media bs-embed-media--' . $count . '">';
        foreach ($items as $m) {
            $ratio = (!empty($m['width']) && !empty($m['height'])) ? ' style="--bs-ratio:' . (int) $m['width'] . '/' . (int) $m['height'] . '"' : '';
            $alt = esc_attr($m['alt'] ?? '');
            $out .= '<div class="bs-embed-media-item bs-embed-media-item--' . esc_attr($m['type']) . '"' . $ratio . '>';
            if ($m['type'] === 'image') {
                $out .= '<a href="' . esc_url($card['url'] ?? $m['url']) . '" target="_blank" rel="noopener noreferrer nofollow">'
                    . '<img src="' . esc_url($m['url'] ?: $m['thumb']) . '"' . self::image_srcset($m) . ' alt="' . $alt . '" loading="lazy" decoding="async" referrerpolicy="no-referrer"></a>';
            } elseif (self::is_playable($m['url'])) {
                $gif = $m['type'] === 'gif';
                $out .= '<video src="' . esc_url($m['url']) . '"' . ($m['thumb'] ? ' poster="' . esc_url($m['thumb']) . '"' : '')
                    . ($gif ? ' autoplay loop muted' : ' controls preload="none"') . ' playsinline referrerpolicy="no-referrer" aria-label="' . $alt . '"></video>';
            } else {
                // Streams browsers can't play natively (HLS): poster linking to the post.
                $out .= '<a class="bs-embed-media-poster" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">'
                    . ($m['thumb'] ? '<img src="' . esc_url($m['thumb']) . '" alt="' . $alt . '" loading="lazy" decoding="async" referrerpolicy="no-referrer">' : '')
                    . '<span class="bs-embed-play-icon" aria-hidden="true"><i class="fa-solid fa-play"></i></span>'
                    . '<span class="screen-reader-text">' . esc_html__('Watch the video', 'bitstream') . '</span></a>';
            }
            $out .= '</div>';
        }
        if (count($card['media']) > 4) {
            $out .= '<a class="bs-embed-media-more" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">+' . (count($card['media']) - 4) . '</a>';
        }
        return $out . '</div>';
    }

    private static function is_playable($url)
    {
        $path = strtolower((string) wp_parse_url($url, PHP_URL_PATH));
        return $path !== '' && substr($path, -5) !== '.m3u8';
    }

    private static function link(array $link)
    {
        $host = BitStream_Embeds::host($link['url']);
        $out = '<a class="bs-embed-link" href="' . esc_url($link['url']) . '" target="_blank" rel="noopener noreferrer nofollow">';
        if (!empty($link['image'])) {
            $out .= '<img class="bs-embed-link-image" src="' . esc_url($link['image']) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        }
        $out .= '<span class="bs-embed-link-body"><span class="bs-embed-link-host">' . esc_html($host) . '</span>';
        if (!empty($link['title'])) {
            $out .= '<span class="bs-embed-link-title">' . esc_html($link['title']) . '</span>';
        }
        if (!empty($link['description'])) {
            $out .= '<span class="bs-embed-link-desc">' . esc_html($link['description']) . '</span>';
        }
        return $out . '</span></a>';
    }

    private static function footer(array $card)
    {
        $out = '<div class="bs-embed-footer">';
        if (!empty($card['created_at'])) {
            $out .= '<a class="bs-embed-time" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">'
                . '<time datetime="' . esc_attr(gmdate('c', (int) $card['created_at'])) . '">'
                . esc_html(wp_date(get_option('date_format') . ' · ' . get_option('time_format'), (int) $card['created_at']))
                . '</time></a>';
        }
        if (!empty($card['network'])) {
            $out .= '<span class="bs-embed-via">' . esc_html($card['network']) . '</span>';
        }
        return $out . '</div>';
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

        $out = '<a class="bs-embed-article" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">';
        if ($image !== '') {
            $out .= '<span class="bs-embed-article-cover"><img src="' . esc_url($image) . '" alt="' . esc_attr($alt) . '" loading="lazy" decoding="async" referrerpolicy="no-referrer"></span>';
        }
        $out .= '<span class="bs-embed-article-body">';

        $site = $card['network'] ?? '';
        $out .= '<span class="bs-embed-article-site">';
        if (!empty($card['site_icon'])) {
            $out .= '<img class="bs-embed-article-site-icon" src="' . esc_url($card['site_icon']) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        }
        $out .= self::icon($card, 'fa-solid fa-newspaper');
        $out .= '<span class="bs-embed-article-site-name">' . esc_html($site !== '' ? $site : BitStream_Embeds::host($card['url'] ?? '')) . '</span></span>';

        if (!empty($card['title'])) {
            $out .= '<span class="bs-embed-article-title">' . esc_html($card['title']) . '</span>';
        }
        if (!empty($card['text'])) {
            $out .= '<span class="bs-embed-article-excerpt">' . esc_html($card['text']) . '</span>';
        }

        $author = $card['author'] ?? [];
        $who = ($author['name'] ?? '') !== '' ? $author['name'] : ($author['handle'] ?? '');
        $meta = [];
        if (!empty($card['created_at'])) {
            $meta[] = '<time datetime="' . esc_attr(gmdate('c', (int) $card['created_at'])) . '">' . esc_html(wp_date(get_option('date_format'), (int) $card['created_at'])) . '</time>';
        }
        if (!empty($card['minutes'])) {
            $meta[] = esc_html(sprintf(
                /* translators: %d: minutes */
                _n('%d min read', '%d min read', (int) $card['minutes'], 'bitstream'),
                (int) $card['minutes']
            ));
        }
        if ($who !== '' || $meta) {
            $out .= '<span class="bs-embed-article-meta">';
            if ($who !== '') {
                if (!empty($author['avatar'])) {
                    $out .= self::avatar($author['avatar'], $who, true);
                }
                $out .= '<span class="bs-embed-article-author">' . esc_html($who) . '</span>';
            }
            foreach ($meta as $i => $item) {
                $out .= ($who !== '' || $i > 0 ? '<span class="bs-embed-article-sep" aria-hidden="true">·</span>' : '') . '<span>' . $item . '</span>';
            }
            $out .= '</span>';
        }
        return $out . '</span></a>';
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

        $out = '<div class="bs-embed-player' . ($audio ? ' bs-embed-player--audio' : '') . '" style="' . esc_attr($style) . '" data-src="' . esc_url($p['src']) . '" data-title="' . esc_attr($title !== '' ? $title : $network) . '">';
        $out .= '<button type="button" class="bs-embed-player-start" aria-label="' . esc_attr(sprintf(
            /* translators: 1: title, 2: network */
            __('Play %1$s (loads %2$s)', 'bitstream'),
            $title,
            $network
        )) . '">';
        if (!empty($p['thumb'])) {
            $out .= '<img src="' . esc_url($p['thumb']) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        } else {
            $out .= '<span class="bs-embed-player-placeholder">' . self::icon($card, 'fa-solid fa-play') . '</span>';
        }
        $out .= '<span class="bs-embed-play-icon" aria-hidden="true"><i class="fa-solid fa-play"></i></span>';
        $out .= '</button></div>';

        $author = $card['author']['name'] ?? '';
        $out .= '<div class="bs-embed-caption">';
        if ($title !== '') {
            $out .= '<a class="bs-embed-caption-title" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html($title) . '</a>';
        }
        $who = $author !== '' ? $author : ($card['author']['handle'] ?? '');
        $meta = array_unique(array_filter([$who, $network]));
        if ($meta) {
            $out .= '<span class="bs-embed-caption-meta">' . (self::icon($card) !== '' ? self::icon($card) . ' ' : '') . esc_html(implode(' · ', $meta)) . '</span>';
        }
        return $out . '</div>';
    }

    /**
     * Official widget (Instagram/Threads without data): loaded on click.
     */
    private static function widget(array $card)
    {
        $network = $card['network'] ?? '';
        $out = '<div class="bs-embed-widget" data-script="' . esc_url($card['widget']['script'] ?? '') . '">';
        $out .= '<template>' . BitStream_Embeds::kses_widget_html($card['widget']['html']) . '</template>';
        $out .= '<div class="bs-embed-widget-placeholder">';
        $out .= self::header($card, false);
        $out .= '<button type="button" class="bs-embed-widget-load">' . esc_html(sprintf(
            /* translators: %s: network name */
            __('Load post from %s', 'bitstream'),
            $network
        )) . '</button>';
        $out .= '<a class="bs-embed-widget-open" href="' . esc_url($card['url'] ?? '') . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html(sprintf(
            /* translators: %s: network name */
            __('Open on %s', 'bitstream'),
            $network
        )) . '</a>';
        return $out . '</div></div>';
    }
}
