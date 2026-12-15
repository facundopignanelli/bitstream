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
                $title = sanitize_text_field($data->title ?? '');
                // Try to glean a description, otherwise use the author name 
                $desc = wp_strip_all_tags($data->description ?? ($data->author_name ?? ''));
                if (!empty($data->provider_name) && empty($data->description)) {
                    $desc .= ' on ' . $data->provider_name;
                }

                $result = [
                    'title' => $title,
                    'description' => trim($desc),
                    'image' => esc_url_raw($data->thumbnail_url ?? ''),
                    'url' => $url
                ];

                if (!empty($result['title']) || !empty($result['image'])) {
                    set_transient($cache_key, $result, HOUR_IN_SECONDS * 24);
                    return $result;
                }
            }
        }

        // 4. Fetch HTML with SSRF protection limit
        $args = [
            'timeout' => 10,
            'redirection' => 3,
            // Only the page head is needed: never download more than 1 MB.
            'limit_response_size' => MB_IN_BYTES,
            // Identify honestly as a link-preview bot (sites serve their Open Graph tags to these).
            'user-agent' => apply_filters('bitstream_og_user_agent', 'Mozilla/5.0 (compatible; BitStream/' . (defined('BITSTREAM_VERSION') ? BITSTREAM_VERSION : '4') . '; link previews)'),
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
        $content_type = wp_remote_retrieve_header($resp, 'content-type');
        if (preg_match('/charset=([^\s;]+)/i', $content_type, $matches) || preg_match('/<meta[^>]+charset=["\']?([^"\'>\s]+)/i', $html, $matches)) {
            $charset = strtoupper(trim($matches[1]));
            if ($charset && $charset !== 'UTF-8' && function_exists('mb_convert_encoding')) {
                $html = @mb_convert_encoding($html, 'UTF-8', $charset);
            }
        }

        $og_title = $og_desc = $og_img = '';

        // 5. Parse JSON-LD structured data (often richer than OG tags on modern sites)
        if (preg_match_all('/<script type="application\/ld\+json">([^<]+)<\/script>/i', $html, $matches)) {
            foreach ($matches[1] as $json_str) {
                $data = json_decode($json_str, true);
                if (is_array($data)) {
                    // JSON-LD can be a single object or a '@graph' array of objects
                    $items = isset($data['@graph']) ? $data['@graph'] : [$data];
                    foreach ($items as $item) {
                        if (!is_array($item))
                            continue;
                        if (empty($og_title))
                            $og_title = $item['headline'] ?? ($item['title'] ?? ($item['name'] ?? ''));
                        if (empty($og_desc))
                            $og_desc = $item['description'] ?? '';
                        if (empty($og_img) && !empty($item['image'])) {
                            $og_img = is_array($item['image'])
                                ? ($item['image'][0] ?? ($item['image']['url'] ?? ''))
                                : $item['image'];
                        }
                    }
                }
            }
        }

        // 6. Generic Meta Tag parser (order agnostic: handles both `property="..." content="..."` and `content="..." property="..."`)
        if (empty($og_title)) {
            if (preg_match('/<meta[^>]+(?:property|name)=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m) ||
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']og:title["\']/i', $html, $m)) {
                $og_title = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            }
            elseif (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
                // Fallback to title tag
                $og_title = html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8');
            }
        }

        if (empty($og_desc)) {
            if (preg_match('/<meta[^>]+(?:property|name)=["\']og:description["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m) ||
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']og:description["\']/i', $html, $m)) {
                $og_desc = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            }
            elseif (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m) ||
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']description["\']/i', $html, $m)) {
                // Fallback to standard description meta
                $og_desc = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            }
        }

        if (empty($og_img)) {
            if (preg_match('/<meta[^>]+(?:property|name)=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m) ||
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']og:image["\']/i', $html, $m)) {
                $og_img = $m[1];
            }
        }

        // 7. OG Image Absolutization (handle relative image paths)
        if (!empty($og_img) && !preg_match('/^https?:\/\//i', $og_img)) {
            if (strpos($og_img, '//') === 0) {
                $og_img = 'https:' . $og_img;
            }
            else {
                $parsed = wp_parse_url($url);
                $base = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
                if (strpos($og_img, '/') === 0) {
                    $og_img = $base . $og_img;
                }
                else {
                    $og_img = rtrim($url, '/') . '/' . $og_img;
                }
            }
        }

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
