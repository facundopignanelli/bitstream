<?php
/**
 * Mastodon and compatible fediverse servers (Pleroma/Akkoma, Pixelfed, GoToSocial…).
 *
 * Any host is accepted when the path looks like a status; the server's public
 * /api/v1/statuses/{id} endpoint confirms it. The status parser is shared with the
 * Instagram fixers, which answer in the same format.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_Mastodon extends BitStream_Embed_Provider
{
    /**
     * Status id from a fediverse post URL, or null.
     */
    public static function status_id($url)
    {
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $patterns = [
            '#^/@[A-Za-z0-9_.-]+(?:@[A-Za-z0-9.-]+)?/(\d{1,25})/?$#', // Mastodon, GoToSocial
            '#^/users/[A-Za-z0-9_.-]+/statuses/(\d{1,25})/?$#',       // Mastodon ActivityPub URI
            '#^/notice/([A-Za-z0-9]{10,40})/?$#',                     // Pleroma, Akkoma
            '#^/p/[A-Za-z0-9_.-]+/(\d{5,25})/?$#',                    // Pixelfed
        ];
        foreach ($patterns as $re) {
            if (preg_match($re, $path, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    public static function matches($url)
    {
        return self::status_id($url) !== null;
    }

    public static function fetch($url)
    {
        $id = self::status_id($url);
        $host = wp_parse_url($url, PHP_URL_HOST);
        if ($id === null || !$host) {
            return null;
        }
        $status = BitStream_Embeds::http_get_json('https://' . $host . '/api/v1/statuses/' . rawurlencode($id));
        if (!is_array($status) || empty($status['account']) || !isset($status['content'])) {
            return null;
        }
        // A boost: show the boosted post.
        if (!empty($status['reblog']) && is_array($status['reblog'])) {
            $status = $status['reblog'];
        }
        $card = self::parse_status($status, BitStream_Embeds::host($url));
        $card['via'] = 'mastodon';
        return $card;
    }

    /**
     * Mastodon-format status → card.
     *
     * @param array  $s    Status JSON.
     * @param string $host Server the status was read from (for local handles and the network name).
     */
    public static function parse_status(array $s, $host, $depth = 0)
    {
        $account = (array) ($s['account'] ?? []);
        $acct = (string) ($account['acct'] ?? ($account['username'] ?? ''));
        if ($acct !== '' && strpos($acct, '@') === false && $host !== '') {
            $acct .= '@' . $host;
        }
        $author_host = strpos($acct, '@') !== false ? substr($acct, strrpos($acct, '@') + 1) : $host;

        $text_html = (string) ($s['content'] ?? '');
        if (!empty($s['spoiler_text'])) {
            $text_html = '<p><strong>' . esc_html($s['spoiler_text']) . '</strong></p>' . $text_html;
        }

        $card = [
            'provider'   => 'mastodon',
            'network'    => $author_host,
            'type'       => 'post',
            'url'        => $s['url'] ?? ($s['uri'] ?? ''),
            'author'     => [
                'name'   => ($account['display_name'] ?? '') !== '' ? $account['display_name'] : ($account['username'] ?? ''),
                'handle' => $acct !== '' ? '@' . $acct : '',
                'avatar' => $account['avatar_static'] ?? ($account['avatar'] ?? ''),
                'url'    => $account['url'] ?? '',
            ],
            'html'       => BitStream_Embeds::status_html($text_html),
            'created_at' => BitStream_Embeds::to_timestamp($s['created_at'] ?? ''),
            'media'      => [],
            'label'      => __('shared a post', 'bitstream'),
            'icon'       => 'fa-brands fa-mastodon',
        ];
        $card['text'] = self::html_to_text($card['html']);

        foreach ((array) ($s['media_attachments'] ?? []) as $m) {
            if (!is_array($m) || empty($m['url'])) {
                continue;
            }
            $type = $m['type'] ?? 'image';
            $map = ['image' => 'image', 'video' => 'video', 'gifv' => 'gif'];
            if (!isset($map[$type])) {
                continue; // audio / unknown
            }
            $card['media'][] = [
                'type'   => $map[$type],
                'url'    => $m['url'],
                'thumb'  => $m['preview_url'] ?? '',
                // Size of preview_url, so cards can let the browser pick it over the original.
                'thumb_width' => $m['meta']['small']['width'] ?? 0,
                'width'  => $m['meta']['original']['width'] ?? 0,
                'height' => $m['meta']['original']['height'] ?? 0,
                'alt'    => $m['description'] ?? '',
            ];
        }

        if (empty($card['media']) && !empty($s['card']['url'])) {
            $card['link'] = [
                'url'         => $s['card']['url'],
                'title'       => $s['card']['title'] ?? '',
                'description' => $s['card']['description'] ?? '',
                'image'       => $s['card']['image'] ?? '',
            ];
        }

        // Mastodon 4.5+ quote posts.
        $quoted = $s['quote']['quoted_status'] ?? null;
        if ($depth === 0 && is_array($quoted) && !empty($quoted['account'])) {
            $card['quote'] = self::parse_status($quoted, $host, 1);
        }
        return $card;
    }

    /**
     * Rich text → plain text (for summaries and feeds).
     */
    public static function html_to_text($html)
    {
        $text = preg_replace(['#<br\s*/?>#i', '#</p>\s*<p>#i'], ["\n", "\n\n"], (string) $html);
        return trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8'));
    }
}
