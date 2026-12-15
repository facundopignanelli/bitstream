<?php
/**
 * Public, read-only data for published bits, so other BitStream sites can show a
 * rich card when someone rebits one of this site's bits.
 *
 *   GET /wp-json/bitstream/v1/bits/{id}
 *
 * Pages that show a single bit (its permalink, or the feed with ?highlight_bit=ID)
 * advertise the endpoint with:
 *   <link rel="alternate" type="application/vnd.bitstream.bit+json" href="…">
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Bit_API
{
    const NAMESPACE_V1 = 'bitstream/v1';
    const MIME = 'application/vnd.bitstream.bit+json';

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('wp_head', [$this, 'discovery_link']);
    }

    public function register_routes()
    {
        register_rest_route(self::NAMESPACE_V1, '/bits/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [$this, 'get_bit'],
            'permission_callback' => '__return_true',
            'args'                => ['id' => ['validate_callback' => static function ($v) {
                return is_numeric($v);
            }]],
        ]);
    }

    public function get_bit(WP_REST_Request $request)
    {
        $data = self::bit_data((int) $request['id']);
        if (!$data) {
            return new WP_Error('bitstream_bit_not_found', __('Bit not found.', 'bitstream'), ['status' => 404]);
        }
        $response = rest_ensure_response($data);
        $response->header('Cache-Control', 'public, max-age=300');
        return $response;
    }

    /**
     * Id of the bit the current page shows, or 0.
     */
    public static function current_bit_id()
    {
        if (is_singular('bit')) {
            return (int) get_queried_object_id();
        }
        $id = isset($_GET['highlight_bit']) ? absint(wp_unslash($_GET['highlight_bit'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return $id > 0 && self::is_public_bit($id) ? $id : 0;
    }

    public function discovery_link()
    {
        $id = self::current_bit_id();
        if ($id > 0) {
            printf(
                '<link rel="alternate" type="%s" href="%s" />' . "\n",
                esc_attr(self::MIME),
                esc_url(rest_url(self::NAMESPACE_V1 . '/bits/' . $id))
            );
        }
    }

    public static function is_public_bit($post_id)
    {
        $post = get_post($post_id);
        return $post instanceof WP_Post && $post->post_type === 'bit' && $post->post_status === 'publish' && $post->post_password === '';
    }

    /**
     * Shareable URL of a bit (the feed, highlighting it).
     */
    public static function bit_url($post_id)
    {
        $base = class_exists('BitStream_Shortcodes') ? BitStream_Shortcodes::get_feed_page_url() : home_url('/bitstream/');
        return add_query_arg('highlight_bit', (int) $post_id, $base);
    }

    /**
     * Public data for a published bit, or null.
     */
    public static function bit_data($post_id)
    {
        if (!self::is_public_bit($post_id)) {
            return null;
        }
        $post = get_post($post_id);
        $author_id = (int) $post->post_author;

        list($html, $media) = self::content_and_media($post_id, $post->post_content);

        $data = [
            'id'         => (int) $post_id,
            'url'        => self::bit_url($post_id),
            'site'       => [
                'name' => html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
                'url'  => home_url('/'),
                'icon' => (string) get_site_icon_url(64),
            ],
            'author'     => [
                'name'   => get_the_author_meta('display_name', $author_id),
                'avatar' => (string) get_avatar_url($author_id, ['size' => 96]),
            ],
            'html'       => $html,
            'created_at' => gmdate('c', (int) get_post_time('U', true, $post_id)),
            'media'      => $media,
        ];

        $emoji = get_post_meta($post_id, '_bitstream_mood_emoji', true);
        $emotion = get_post_meta($post_id, '_bitstream_mood_emotion', true);
        if ($emotion !== '') {
            $data['mood'] = ['emoji' => (string) $emoji, 'emotion' => (string) $emotion];
        }

        $rebit = (string) get_post_meta($post_id, 'bitstream_rebit_url', true);
        if ($rebit !== '') {
            $summary = class_exists('BitStream_Embeds') && ($card = BitStream_Embeds::get_post_card($post_id)) ? BitStream_Embeds::summary($card) : [
                'title'       => (string) get_post_meta($post_id, '_bitstream_og_title', true),
                'description' => (string) get_post_meta($post_id, '_bitstream_og_desc', true),
                'image'       => (string) get_post_meta($post_id, '_bitstream_og_image', true),
            ];
            $data['link'] = ['url' => $rebit] + $summary;
        }
        return apply_filters('bitstream_bit_api_data', $data, $post_id);
    }

    /**
     * Post content → [text HTML without media, media list].
     */
    private static function content_and_media($post_id, $content)
    {
        $media = [];
        $ids = array_filter(array_map('absint', explode(',', (string) get_post_meta($post_id, '_bitstream_attachment_ids', true))));
        $single = absint(get_post_meta($post_id, '_bitstream_attachment_id', true));
        if (!$ids && $single) {
            $ids = [$single];
        }
        foreach (array_slice($ids, 0, 10) as $id) {
            $mime = (string) get_post_mime_type($id);
            $url = (string) wp_get_attachment_url($id);
            if ($url === '') {
                continue;
            }
            $meta = wp_get_attachment_metadata($id);
            $media[] = [
                'type'   => strpos($mime, 'video/') === 0 ? 'video' : 'image',
                'url'    => $url,
                'thumb'  => strpos($mime, 'image/') === 0 ? (string) wp_get_attachment_image_url($id, 'large') : '',
                'width'  => (int) ($meta['width'] ?? 0),
                'height' => (int) ($meta['height'] ?? 0),
                'alt'    => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
            ];
        }

        // Media inserted in the content itself (older bits) when no attachment list exists.
        if (!$media && preg_match_all('#<img[^>]+src="([^"]+)"[^>]*>#i', $content, $imgs)) {
            foreach (array_slice($imgs[1], 0, 10) as $i => $src) {
                $alt = preg_match('#alt="([^"]*)"#i', $imgs[0][$i], $a) ? $a[1] : '';
                $media[] = ['type' => 'image', 'url' => html_entity_decode($src), 'alt' => html_entity_decode($alt)];
            }
        }

        $text = strip_shortcodes($content);
        $text = preg_replace(['#<figure\b.*?</figure>#is', '#<img[^>]*>#i', '#<video\b.*?</video>#is'], '', $text);
        $html = BitStream_Embeds::kses_text_html(wpautop(trim($text)));
        $html = preg_replace('#<p>\s*</p>#', '', $html);
        return [trim($html), $media];
    }
}
