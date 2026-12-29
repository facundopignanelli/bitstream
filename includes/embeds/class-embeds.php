<?php
/**
 * BitStream Social Embeds
 *
 * Turns a shared URL into a normalized "card" (author, text, media, quoted post…) using one
 * provider per network, stores it on the rebit, and keeps hotlinked media fresh.
 *
 * Card format (all keys optional except provider/url):
 *   provider   string  Provider id (x, bluesky, mastodon, instagram, threads, tiktok, youtube, vimeo, spotify, soundcloud, bitstream, article)
 *   network    string  Human network name ("X", "Bluesky", a Mastodon server's host, a blog's name…)
 *   type       string  post | video | audio | widget | article
 *   url        string  Canonical URL of the shared post
 *   source_url string  URL as the author entered it (set when stored on a rebit)
 *   author     array   name, handle, avatar, url
 *   text       string  Plain text (newlines kept)
 *   html       string  Pre-sanitized rich text (links only), preferred over text when present
 *   title      string  Title of a video/track
 *   created_at int     Unix timestamp
 *   media      array   [type image|video|gif, url, thumb, width, height, alt]
 *   link       array   Link card inside the post: url, title, description, image
 *   quote      array   Quoted post (a card, one level deep)
 *   player     array   Click-to-load player: src, width, height, kind video|audio
 *   widget     array   Official embed fallback: html, script
 *   label      string  Default "shared a …" label
 *   icon       string  Font Awesome classes for the network
 *   local_id   int     For bits on this site: rendered live from the post
 *   expires_at int     When hotlinked media URLs stop working (0 = never)
 *   via        string  Service the data came from
 *   site_icon  string  Articles: the site's icon
 *   minutes    int     Articles: reading time
 *   local_post int     Articles: id of a post on this site (refreshed when rendered)
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embeds
{
    /** How BitStream identifies itself when it reads a page for a preview. */
    const USER_AGENT = 'Mozilla/5.0 (compatible; BitStream/' . BITSTREAM_VERSION . '; link previews)';

    const META_CARD = '_bitstream_embed';
    const META_EXPIRES = '_bitstream_embed_expires';
    const META_RETRY = '_bitstream_embed_retry_at';
    const META_FAILURES = '_bitstream_embed_failures';
    const CARD_VERSION = 1;
    const CACHE_TTL = 6 * HOUR_IN_SECONDS;
    const REFRESH_HOOK = 'bitstream_embed_refresh';
    const SWEEP_HOOK = 'bitstream_embed_refresh_sweep';
    const MIGRATE_HOOK = 'bitstream_embed_migrate';

    /** @var string[] Provider classes, in matching order. */
    private static $providers = [
        'BitStream_Embed_Provider_BitStream',
        'BitStream_Embed_Provider_X',
        'BitStream_Embed_Provider_Bluesky',
        'BitStream_Embed_Provider_Instagram',
        'BitStream_Embed_Provider_Threads',
        'BitStream_Embed_Provider_TikTok',
        'BitStream_Embed_Provider_OEmbed',
        'BitStream_Embed_Provider_Mastodon',
        'BitStream_Embed_Provider_Article',
    ];

    public function __construct()
    {
        add_action(self::REFRESH_HOOK, [__CLASS__, 'refresh_post']);
        add_action(self::SWEEP_HOOK, [__CLASS__, 'sweep_expiring']);
        add_action(self::MIGRATE_HOOK, [__CLASS__, 'migrate_batch']);
        add_action('init', [__CLASS__, 'schedule_events']);
    }

    // ---------------------------------------------------------------------
    // Fetching
    // ---------------------------------------------------------------------

    /**
     * Provider class that handles a URL, or null.
     */
    public static function provider_for($url)
    {
        foreach (self::get_providers() as $class) {
            if (class_exists($class) && $class::matches($url)) {
                return $class;
            }
        }
        return null;
    }

    /**
     * Provider classes, filterable so add-ons can register their own networks.
     */
    public static function get_providers()
    {
        return (array) apply_filters('bitstream_embed_providers', self::$providers);
    }

    /**
     * Fetch a card for a URL (cached). Returns null when no provider can build one,
     * in which case the URL is shown as a plain link card.
     *
     * URLs no provider recognises are read once to find a BitStream bit (discovery link)
     * or a blog post / article (page metadata); pages that are neither are remembered
     * for an hour so plain links aren't fetched again on every preview.
     */
    public static function fetch_card($url, $force = false)
    {
        $url = trim((string) $url);
        // Requests go through wp_safe_remote_get(); bits on this site never leave it.
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        if ($url === '' || !in_array($scheme, ['http', 'https'], true) || !wp_parse_url($url, PHP_URL_HOST)) {
            return null;
        }

        $cache_key = 'bitstream_embed_' . md5($url);
        if (!$force) {
            $cached = get_transient($cache_key);
            if (is_array($cached) && (empty($cached['expires_at']) || $cached['expires_at'] > time())) {
                return $cached;
            }
        }

        $miss_key = 'bitstream_embed_miss_' . md5($url);
        $class = self::provider_for($url);
        if (!$class && !$force && get_transient($miss_key)) {
            return null;
        }

        $card = null;
        if ($class) {
            $card = $class::fetch($url);
        }
        if (!is_array($card)) {
            $card = self::discover($url, !$class);
        }
        if (!is_array($card) || empty($card['provider'])) {
            if (!$class) {
                set_transient($miss_key, 1, HOUR_IN_SECONDS);
            }
            return null;
        }

        $card = self::normalize($card);
        set_transient($cache_key, $card, self::CACHE_TTL);
        return $card;
    }

    /**
     * Read a page once and look for a card in it: BitStream's discovery link (bits can live
     * on any domain), then article metadata (only for URLs no provider claimed, so a social
     * network's page is never mistaken for a blog post).
     */
    private static function discover($url, $articles)
    {
        $page = self::http_get($url, ['limit_response_size' => MB_IN_BYTES, 'headers' => ['Accept' => 'text/html']]);
        if (!$page) {
            return null;
        }
        $card = BitStream_Embed_Provider_BitStream::discover($url, $page);
        if (!is_array($card) && $articles) {
            $card = BitStream_Embed_Provider_Article::from_page($url, $page);
        }
        return $card;
    }

    // ---------------------------------------------------------------------
    // Storage
    // ---------------------------------------------------------------------

    /**
     * Stored card for a rebit (null for plain links and posts not yet converted).
     */
    public static function get_post_card($post_id)
    {
        $card = get_post_meta($post_id, self::META_CARD, true);
        return is_array($card) && !empty($card['provider']) ? $card : null;
    }

    /**
     * Fetch and store the card for a rebit's URL. Returns the card, or null for plain links.
     * Also keeps the summary meta (_bitstream_og_title/_desc/_image) that feeds, push
     * notifications and the block editor read.
     *
     * @param array $card Optional pre-fetched card.
     */
    public static function attach_to_post($post_id, $url, $card = null)
    {
        if ($card === null) {
            $card = self::fetch_card($url);
        }
        if (!is_array($card)) {
            self::clear_post($post_id);
            return null;
        }

        $card['source_url'] = esc_url_raw($url);
        self::store($post_id, $card);
        BitStream_Link_Data::save_summary($post_id, self::summary($card));
        return $card;
    }

    private static function store($post_id, array $card)
    {
        update_post_meta($post_id, self::META_CARD, wp_slash($card));
        if (!empty($card['expires_at'])) {
            update_post_meta($post_id, self::META_EXPIRES, (int) $card['expires_at']);
        } else {
            delete_post_meta($post_id, self::META_EXPIRES);
        }
        delete_post_meta($post_id, self::META_RETRY);
        delete_post_meta($post_id, self::META_FAILURES);
    }

    public static function clear_post($post_id)
    {
        delete_post_meta($post_id, self::META_CARD);
        delete_post_meta($post_id, self::META_EXPIRES);
        delete_post_meta($post_id, self::META_RETRY);
        delete_post_meta($post_id, self::META_FAILURES);
    }

    /**
     * Title / description / image summary of a card (for feeds, notifications, link-card fallbacks).
     */
    public static function summary(array $card)
    {
        $author = $card['author'] ?? [];
        $name = $author['name'] ?? '';
        $handle = $author['handle'] ?? '';
        $network = $card['network'] ?? '';

        if (!empty($card['title'])) {
            $title = $card['title'];
        } elseif ($name !== '' || $handle !== '') {
            $who = $name !== '' ? $name . ($handle !== '' && $handle !== $name ? ' (' . $handle . ')' : '') : $handle;
            $title = $network !== '' ? sprintf(
                /* translators: 1: author, 2: network name */
                __('%1$s on %2$s', 'bitstream'),
                $who,
                $network
            ) : $who;
        } else {
            $title = $network;
        }

        $description = $card['text'] ?? '';
        if ($description === '' && !empty($card['html'])) {
            $description = trim(wp_strip_all_tags(str_replace(['<br>', '<br />', '</p>'], "\n", $card['html'])));
        }

        $image = '';
        foreach ((array) ($card['media'] ?? []) as $m) {
            $image = $m['type'] === 'image' ? ($m['url'] ?? '') : ($m['thumb'] ?? '');
            if ($image !== '') {
                break;
            }
        }
        if ($image === '' && !empty($card['player']['thumb'])) {
            $image = $card['player']['thumb'];
        }

        return ['title' => (string) $title, 'description' => (string) $description, 'image' => (string) $image];
    }

    // ---------------------------------------------------------------------
    // Keeping hotlinked media fresh
    // ---------------------------------------------------------------------

    /**
     * Called when a card is displayed: if its media links have expired, refresh it in the background.
     */
    public static function maybe_schedule_refresh($post_id, array $card)
    {
        if (empty($card['expires_at']) || (int) $card['expires_at'] > time()) {
            return;
        }
        $retry_at = (int) get_post_meta($post_id, self::META_RETRY, true);
        if ($retry_at > time()) {
            return;
        }
        if (!wp_next_scheduled(self::REFRESH_HOOK, [(int) $post_id])) {
            wp_schedule_single_event(time(), self::REFRESH_HOOK, [(int) $post_id]);
        }
    }

    /**
     * Re-fetch a rebit's card. On failure the old card is kept and the next attempt backs off.
     */
    public static function refresh_post($post_id)
    {
        $post_id = (int) $post_id;
        $url = BitStream_Bit::rebit_url($post_id);
        if ($url === '' || get_post_type($post_id) !== 'bit') {
            return;
        }
        $card = self::fetch_card($url, true);
        if (is_array($card)) {
            $old = self::get_post_card($post_id);
            if ($old || self::provider_for($url) || $card['provider'] === 'bitstream') {
                self::attach_to_post($post_id, $url, $card);
            }
            return;
        }
        $failures = (int) get_post_meta($post_id, self::META_FAILURES, true) + 1;
        update_post_meta($post_id, self::META_FAILURES, $failures);
        update_post_meta($post_id, self::META_RETRY, time() + min(DAY_IN_SECONDS, HOUR_IN_SECONDS * (2 ** min($failures, 5))));
    }

    /**
     * Daily: refresh cards whose media links expire within the next day. Cards that have already
     * expired are left out (they are refreshed when shown): links that no longer answer would
     * otherwise fill every batch.
     */
    public static function sweep_expiring()
    {
        $ids = get_posts([
            'post_type'      => 'bit',
            'post_status'    => ['publish', 'future', 'draft'],
            'fields'         => 'ids',
            'posts_per_page' => 25,
            'meta_query'     => [[
                'key'     => self::META_EXPIRES,
                'value'   => [time(), time() + DAY_IN_SECONDS],
                'compare' => 'BETWEEN',
                'type'    => 'NUMERIC',
            ]],
        ]);
        foreach ($ids as $i => $id) {
            if (!wp_next_scheduled(self::REFRESH_HOOK, [(int) $id])) {
                wp_schedule_single_event(time() + $i * 5, self::REFRESH_HOOK, [(int) $id]);
            }
        }
    }

    /**
     * Converts rebits saved before 4.0 (no card yet) in small batches until none are left.
     */
    public static function migrate_batch()
    {
        $ids = get_posts([
            'post_type'      => 'bit',
            'post_status'    => ['publish', 'future', 'draft'],
            'fields'         => 'ids',
            'posts_per_page' => 10,
            'meta_query'     => [
                'relation' => 'AND',
                ['key' => 'bitstream_rebit_url', 'compare' => 'EXISTS'],
                ['key' => self::META_CARD, 'compare' => 'NOT EXISTS'],
                ['key' => '_bitstream_embed_checked', 'compare' => 'NOT EXISTS'],
            ],
        ]);
        foreach ($ids as $id) {
            $url = BitStream_Bit::rebit_url($id);
            update_post_meta($id, '_bitstream_embed_checked', 1);
            if ($url !== '') {
                $card = self::fetch_card($url);
                if (is_array($card)) {
                    self::attach_to_post($id, $url, $card);
                }
            }
        }
        if (count($ids) === 10) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::MIGRATE_HOOK);
        } else {
            update_option('bitstream_embeds_migrated', BITSTREAM_VERSION, false);
        }
    }

    public static function schedule_events()
    {
        if (!wp_next_scheduled(self::SWEEP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::SWEEP_HOOK);
        }
        if (!get_option('bitstream_embeds_migrated') && !wp_next_scheduled(self::MIGRATE_HOOK)) {
            wp_schedule_single_event(time() + 30, self::MIGRATE_HOOK);
        }
    }

    public static function unschedule_events()
    {
        wp_clear_scheduled_hook(self::SWEEP_HOOK);
        wp_clear_scheduled_hook(self::MIGRATE_HOOK);
        wp_unschedule_hook(self::REFRESH_HOOK);
    }

    // ---------------------------------------------------------------------
    // Helpers shared by providers
    // ---------------------------------------------------------------------

    /**
     * Whether $url points to this site (same host as home_url()).
     */
    public static function is_this_site($url)
    {
        $host = strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST));
        return $host !== '' && $host === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    }

    /**
     * GET a URL through WordPress's SSRF-safe HTTP API. Returns the body, or null on failure.
     */
    public static function http_get($url, array $args = [])
    {
        $args = array_merge([
            'timeout'     => 8,
            'redirection' => 3,
            'limit_response_size' => 2 * MB_IN_BYTES,
            'user-agent'  => self::USER_AGENT,
        ], $args);
        $response = wp_safe_remote_get($url, $args);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = wp_remote_retrieve_body($response);
        return $body === '' ? null : $body;
    }

    /**
     * GET and decode JSON. Returns an array, or null.
     */
    public static function http_get_json($url, array $args = [])
    {
        $args['headers'] = array_merge(['Accept' => 'application/json'], $args['headers'] ?? []);
        $body = self::http_get($url, $args);
        if ($body === null) {
            return null;
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    }

    /**
     * When signed CDN links (Instagram/Facebook `oe=`, TikTok `x-expires=`) in a card stop working.
     * Returns the earliest expiry minus an hour of margin, or 0 when nothing expires.
     */
    public static function detect_expiry(array $card)
    {
        $urls = [];
        $urls[] = $card['author']['avatar'] ?? '';
        foreach ((array) ($card['media'] ?? []) as $m) {
            $urls[] = $m['url'] ?? '';
            $urls[] = $m['thumb'] ?? '';
        }
        $urls[] = $card['player']['thumb'] ?? '';
        $urls[] = $card['link']['image'] ?? '';

        $earliest = 0;
        foreach ($urls as $u) {
            if (!is_string($u) || $u === '') {
                continue;
            }
            $query = (string) wp_parse_url(html_entity_decode($u), PHP_URL_QUERY);
            parse_str($query, $q);
            $ts = 0;
            if (!empty($q['oe']) && ctype_xdigit((string) $q['oe'])) {
                $ts = hexdec($q['oe']);
            } elseif (!empty($q['x-expires']) && ctype_digit((string) $q['x-expires'])) {
                $ts = (int) $q['x-expires'];
            }
            if ($ts > 0 && ($earliest === 0 || $ts < $earliest)) {
                $earliest = $ts;
            }
        }
        // A quoted post carries its own (already margin-adjusted) expiry.
        $quote_expiry = (int) ($card['quote']['expires_at'] ?? 0);
        if ($quote_expiry > 0 && ($earliest === 0 || $quote_expiry + HOUR_IN_SECONDS < $earliest)) {
            $earliest = $quote_expiry + HOUR_IN_SECONDS;
        }
        return $earliest > 0 ? max(1, $earliest - HOUR_IN_SECONDS) : 0;
    }

    /**
     * Sanitize a card coming from a provider (or from storage) into the documented shape.
     */
    public static function normalize(array $card, $depth = 0)
    {
        $url = static function ($v) {
            return is_string($v) && $v !== '' ? esc_url_raw($v) : '';
        };
        $text = static function ($v) {
            return is_string($v) ? sanitize_textarea_field($v) : '';
        };
        $line = static function ($v) {
            return is_string($v) ? sanitize_text_field($v) : '';
        };

        $out = [
            'v'          => self::CARD_VERSION,
            'provider'   => sanitize_key($card['provider'] ?? ''),
            'network'    => $line($card['network'] ?? ''),
            'type'       => in_array($card['type'] ?? 'post', ['post', 'video', 'audio', 'widget', 'article'], true) ? ($card['type'] ?? 'post') : 'post',
            'url'        => $url($card['url'] ?? ''),
            'source_url' => $url($card['source_url'] ?? ''),
            'author'     => [
                'name'   => $line($card['author']['name'] ?? ''),
                'handle' => $line($card['author']['handle'] ?? ''),
                'avatar' => $url($card['author']['avatar'] ?? ''),
                'url'    => $url($card['author']['url'] ?? ''),
            ],
            'text'       => $text($card['text'] ?? ''),
            'html'       => isset($card['html']) ? self::kses_text_html((string) $card['html']) : '',
            'title'      => $line($card['title'] ?? ''),
            'created_at' => (int) ($card['created_at'] ?? 0),
            'media'      => [],
            'label'      => $line($card['label'] ?? ''),
            'icon'       => preg_replace('/[^a-z0-9 -]/', '', strtolower((string) ($card['icon'] ?? ''))),
            'via'        => sanitize_key($card['via'] ?? ''),
            'fetched_at' => (int) ($card['fetched_at'] ?? time()),
        ];

        foreach (array_slice((array) ($card['media'] ?? []), 0, 10) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $type = in_array($m['type'] ?? '', ['image', 'video', 'gif'], true) ? $m['type'] : 'image';
            $item = [
                'type'   => $type,
                'url'    => $url($m['url'] ?? ''),
                'thumb'  => $url($m['thumb'] ?? ''),
                'width'  => (int) ($m['width'] ?? 0),
                'height' => (int) ($m['height'] ?? 0),
                'alt'    => $line($m['alt'] ?? ''),
            ];
            if (!empty($m['thumb_width'])) {
                $item['thumb_width'] = (int) $m['thumb_width'];
            }
            if ($item['url'] !== '' || $item['thumb'] !== '') {
                $out['media'][] = $item;
            }
        }

        if (!empty($card['link']['url'])) {
            $out['link'] = [
                'url'         => $url($card['link']['url']),
                'title'       => $line($card['link']['title'] ?? ''),
                'description' => $text($card['link']['description'] ?? ''),
                'image'       => $url($card['link']['image'] ?? ''),
            ];
        }
        if ($depth === 0 && !empty($card['quote']) && is_array($card['quote'])) {
            $quote = self::normalize($card['quote'], 1);
            if ($quote['provider'] !== '') {
                $out['quote'] = $quote;
            }
        }
        if (!empty($card['player']['src'])) {
            $out['player'] = [
                'src'    => $url($card['player']['src']),
                'thumb'  => $url($card['player']['thumb'] ?? ''),
                'width'  => (int) ($card['player']['width'] ?? 0),
                'height' => (int) ($card['player']['height'] ?? 0),
                'kind'   => ($card['player']['kind'] ?? '') === 'audio' ? 'audio' : 'video',
            ];
        }
        if (!empty($card['widget']['html'])) {
            $out['widget'] = [
                'html'   => self::kses_widget_html((string) $card['widget']['html']),
                'script' => $url($card['widget']['script'] ?? ''),
            ];
        }
        if (!empty($card['local_id'])) {
            $out['local_id'] = (int) $card['local_id'];
        }
        if ($out['type'] === 'article') {
            $out['site_icon'] = $url($card['site_icon'] ?? '');
            $out['minutes'] = max(0, (int) ($card['minutes'] ?? 0));
            if (!empty($card['local_post'])) {
                $out['local_post'] = (int) $card['local_post'];
            }
        }
        $out['expires_at'] = isset($card['expires_at']) ? (int) $card['expires_at'] : self::detect_expiry($out);
        return $out;
    }

    /** Rich post text: paragraphs, line breaks and links only. */
    const TEXT_HTML = [
        'p'      => [],
        'br'     => [],
        'a'      => ['href' => true],
        'span'   => ['class' => true],
        'strong' => [],
        'em'     => [],
    ];

    /** TEXT_HTML with the link attributes kses_text_html() adds, for printing. */
    const TEXT_OUTPUT_HTML = ['a' => ['href' => true, 'target' => true, 'rel' => true]] + self::TEXT_HTML;

    /** Official embed markup (Instagram/Threads blockquotes) without scripts or handlers. */
    const WIDGET_HTML = [
        'blockquote' => ['class' => true, 'style' => true, 'data-instgrm-captioned' => true, 'data-instgrm-permalink' => true, 'data-instgrm-version' => true, 'data-text-post-permalink' => true, 'data-text-post-version' => true, 'id' => true, 'cite' => true, 'data-video-id' => true],
        'div'        => ['class' => true, 'style' => true],
        'section'    => [],
        'a'          => ['href' => true, 'style' => true, 'target' => true, 'rel' => true, 'title' => true],
        'p'          => ['style' => true, 'class' => true],
        'span'       => ['style' => true, 'class' => true],
        'svg'        => ['width' => true, 'height' => true, 'viewbox' => true, 'version' => true, 'xmlns' => true, 'xmlns:xlink' => true, 'fill' => true],
        'g'          => ['stroke' => true, 'stroke-width' => true, 'fill' => true, 'fill-rule' => true, 'transform' => true],
        'path'       => ['d' => true, 'fill' => true],
    ];

    /**
     * Clean rich post text (TEXT_HTML).
     */
    public static function kses_text_html($html)
    {
        $html = wp_kses($html, self::TEXT_HTML);
        // Every link opens in a new tab without leaking the referrer.
        return preg_replace('/<a\s+href=/i', '<a target="_blank" rel="noopener noreferrer nofollow" href=', $html);
    }

    /**
     * Clean official embed markup (WIDGET_HTML).
     */
    public static function kses_widget_html($html)
    {
        return wp_kses($html, self::WIDGET_HTML);
    }

    /**
     * Mastodon-style status HTML → safe rich text (also used for fxinstagram / FixEmbed, which speak the same format).
     */
    public static function status_html($html)
    {
        $html = preg_replace('#<span class="invisible">[^<]*</span>#i', '', (string) $html);
        $html = preg_replace('#<span class="ellipsis">([^<]*)</span>#i', '$1…', $html);
        return self::kses_text_html($html);
    }

    /**
     * Parse an ISO-8601 / RFC date into a Unix timestamp (0 if unknown).
     */
    public static function to_timestamp($value)
    {
        if (is_numeric($value)) {
            return (int) $value;
        }
        $ts = is_string($value) && $value !== '' ? strtotime($value) : false;
        return $ts ? (int) $ts : 0;
    }

    /**
     * Host of a URL, lower-case and without "www.".
     */
    public static function host($url)
    {
        return preg_replace('/^www\./', '', strtolower((string) wp_parse_url($url, PHP_URL_HOST)));
    }
}
