<?php
/**
 * BitStream OG Data Fetcher
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_OG_Fetcher
{

    public function __construct()
    {
    }

    /**
     * Fetch OpenGraph data for a URL
     */
    public function fetch_og_data($url)
    {
        if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        // Social networks, video and music services are handled by the embed providers
        // (includes/embeds/); this class covers ordinary web pages.
        $cache_key = 'bitstream_og_' . md5($url);
        $cached = get_transient($cache_key);
        if ($cached && is_array($cached)) {
            return $cached;
        }

        // WordPress core oEmbed registry (covers sites without Open Graph tags that speak oEmbed).
        require_once ABSPATH . WPINC . '/class-wp-oembed.php';
        $oembed = _wp_oembed_get_object();
        $provider = $oembed->get_provider($url);
        if ($provider) {
            $data = $oembed->fetch($provider, $url);
            if ($data && is_object($data)) {
                // Any site can answer, with values of any type: only text is used.
                $text = static function ($key) use ($data) {
                    return isset($data->$key) && is_scalar($data->$key) ? (string) $data->$key : '';
                };
                $title = sanitize_text_field($text('title'));
                // The description, otherwise "Author on Provider"
                $desc = wp_strip_all_tags($text('description'));
                if ($desc === '') {
                    $desc = implode(' on ', array_filter([wp_strip_all_tags($text('author_name')), wp_strip_all_tags($text('provider_name'))]));
                }

                $result = [
                    'title' => $title,
                    'description' => trim($desc),
                    'image' => esc_url_raw($text('thumbnail_url')),
                    'url' => $url
                ];

                if (!empty($result['title']) || !empty($result['image'])) {
                    set_transient($cache_key, $result, HOUR_IN_SECONDS * 24);
                    return $result;
                }
            }
        }

        // Fetch the page head (SSRF-safe request). Not BitStream_Embeds::http_get(): the
        // response's charset header is needed below.
        $args = [
            'timeout' => 10,
            'redirection' => 3,
            // Only the page head is needed: never download more than 1 MB.
            'limit_response_size' => MB_IN_BYTES,
            // Identify honestly as a link-preview bot (sites serve their Open Graph tags to these).
            'user-agent' => apply_filters('bitstream_og_user_agent', BitStream_Embeds::USER_AGENT),
            'headers' => [
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.5',
            ]
        ];

        $resp = wp_safe_remote_get($url, $args);

        // Retry once on failure
        if (is_wp_error($resp)) {
            $resp = wp_safe_remote_get($url, $args);
        }

        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            return false;
        }

        $html = wp_remote_retrieve_body($resp);

        // Truncate to head to save memory in parsing
        if (stripos($html, '</head>') !== false) {
            $html = substr($html, 0, stripos($html, '</head>') + 7);
        }

        // Charset decoding for non-UTF-8 sites
        $content_type = implode(' ', (array) wp_remote_retrieve_header($resp, 'content-type')); // an array when sent twice
        if (preg_match('/charset=([^\s;]+)/i', $content_type, $matches) || preg_match('/<meta[^>]+charset=["\']?([^"\'>\s]+)/i', $html, $matches)) {
            $charset = strtoupper(trim($matches[1], " \t\"'"));
            // Common labels mbstring does not know by that name.
            $charset = ['ISO-8859-8-I' => 'ISO-8859-8', 'KS_C_5601-1987' => 'UHC'][$charset] ?? $charset;
            if ($charset && $charset !== 'UTF-8' && function_exists('mb_convert_encoding')) {
                try {
                    $converted = @mb_convert_encoding($html, 'UTF-8', $charset);
                    if (is_string($converted)) {
                        $html = $converted;
                    }
                } catch (\ValueError $e) {
                    // A charset PHP does not know (e.g. TIS-620): read the page as it is.
                }
            }
        }

        // Same page parser as the article cards (includes/embeds/providers/class-provider-article.php).
        $meta = BitStream_Embed_Provider_Article::meta_tags($html);
        $ld = BitStream_Embed_Provider_Article::json_ld_article($html);
        $page_title = preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) ? html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES, 'UTF-8') : '';
        $first = static function (array $values) {
            foreach ($values as $value) {
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
            return '';
        };

        $og_title = $first([$meta['og:title'] ?? '', $meta['twitter:title'] ?? '', $ld['headline'] ?? '', $ld['name'] ?? '', $page_title]);
        $og_desc = $first([$meta['og:description'] ?? '', $meta['description'] ?? '', $meta['twitter:description'] ?? '', $ld['description'] ?? '']);
        $og_img = BitStream_Embed_Provider_Article::absolute($first([
            $meta['og:image'] ?? '',
            $meta['og:image:url'] ?? '',
            $meta['twitter:image'] ?? '',
            $ld ? BitStream_Embed_Provider_Article::ld_image($ld['image'] ?? null) : '',
        ]), $url);

        $result = [
            'title' => trim($og_title),
            'description' => trim($og_desc),
            'image' => esc_url_raw($og_img),
            'url' => $url
        ];

        if (!empty($result['title']) || !empty($result['image'])) {
            set_transient($cache_key, $result, HOUR_IN_SECONDS * 24);
            return $result;
        }

        return false;
    }
}
