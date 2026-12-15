<?php
/**
 * Bits from BitStream sites.
 *
 * - Bits on this site are linked by id and rendered live (like a quote).
 * - Bits on other BitStream sites are found through the discovery link that BitStream
 *   prints on bit pages, then read from that site's public /bitstream/v1/bits/{id}.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_BitStream extends BitStream_Embed_Provider
{
    /**
     * Id of a bit on this site the URL points to, or 0.
     */
    public static function local_id($url)
    {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host || strtolower($host) !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) {
            return 0;
        }
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
        $id = !empty($q['highlight_bit']) ? absint($q['highlight_bit']) : (int) url_to_postid($url);
        return $id > 0 && BitStream_Bit_API::is_public_bit($id) ? $id : 0;
    }

    /**
     * Local bits and any URL that highlights a bit (other BitStream sites).
     */
    public static function matches($url)
    {
        if (self::local_id($url) > 0) {
            return true;
        }
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
        return !empty($q['highlight_bit']) && ctype_digit((string) $q['highlight_bit']);
    }

    public static function fetch($url)
    {
        $id = self::local_id($url);
        if ($id > 0) {
            return self::local_card($id);
        }
        return self::discover($url);
    }

    /**
     * Card for a bit on this site: only the id is kept; it renders live.
     */
    public static function local_card($post_id)
    {
        $data = BitStream_Bit_API::bit_data($post_id);
        if (!$data) {
            return null;
        }
        $card = self::parse($data);
        $card['local_id'] = (int) $post_id;
        return $card;
    }

    /**
     * Look for a BitStream discovery link on any page and load the bit it points to.
     *
     * @param string|null $page The page's HTML when already fetched.
     */
    public static function discover($url, $page = null)
    {
        if ($page === null) {
            $page = BitStream_Embeds::http_get($url, ['limit_response_size' => 512 * KB_IN_BYTES, 'headers' => ['Accept' => 'text/html']]);
        }
        if (!$page) {
            return null;
        }
        $head = substr($page, 0, (int) (stripos($page, '</head>') ?: strlen($page)));
        if (!preg_match_all('#<link\b[^>]*>#i', $head, $links)) {
            return null;
        }
        foreach ($links[0] as $tag) {
            if (stripos($tag, BitStream_Bit_API::MIME) === false || !preg_match('#href=["\']([^"\']+)["\']#i', $tag, $h)) {
                continue;
            }
            $api = html_entity_decode($h[1]);
            // The data must come from the same site as the page.
            if (strtolower((string) wp_parse_url($api, PHP_URL_HOST)) !== strtolower((string) wp_parse_url($url, PHP_URL_HOST))) {
                return null;
            }
            $data = BitStream_Embeds::http_get_json($api);
            return is_array($data) ? self::parse($data) : null;
        }
        return null;
    }

    /**
     * Bit API data → card.
     */
    public static function parse(array $data)
    {
        if (empty($data['id']) || !isset($data['html'])) {
            return null;
        }
        $site = (array) ($data['site'] ?? []);
        $author = (array) ($data['author'] ?? []);
        $card = [
            'provider'   => 'bitstream',
            'network'    => (string) ($site['name'] ?? ''),
            'type'       => 'post',
            'url'        => (string) ($data['url'] ?? ''),
            'author'     => [
                'name'   => (string) ($author['name'] ?? ''),
                'handle' => !empty($site['url']) ? BitStream_Embeds::host($site['url']) : '',
                'avatar' => (string) ($author['avatar'] ?? ''),
                'url'    => (string) ($site['url'] ?? ''),
            ],
            'html'       => (string) $data['html'],
            'created_at' => BitStream_Embeds::to_timestamp($data['created_at'] ?? ''),
            'media'      => (array) ($data['media'] ?? []),
            'label'      => !empty($data['link']['url']) ? __('shared a rebit', 'bitstream') : __('shared a bit', 'bitstream'),
            'icon'       => 'bitstream-logo', // rendered as BitStream's logo image
            'via'        => 'bitstream',
        ];
        $card['text'] = BitStream_Embed_Provider_Mastodon::html_to_text($card['html']);
        if (!empty($data['mood']['emotion'])) {
            $mood = trim(($data['mood']['emoji'] ?? '') . ' ' . $data['mood']['emotion']);
            /* translators: 1: "shared a bit" or "shared a rebit", 2: emoji and feeling */
            $card['label'] = sprintf(__('%1$s · feeling %2$s', 'bitstream'), $card['label'], $mood);
        }
        if (!empty($data['link']['url'])) {
            $card['link'] = $data['link'];
        }
        return $card;
    }
}
