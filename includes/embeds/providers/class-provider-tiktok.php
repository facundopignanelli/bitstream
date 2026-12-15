<?php
/**
 * TikTok videos: TikTok's oEmbed for the title, and its official player (loaded on click).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_TikTok extends BitStream_Embed_Provider
{
    const HOSTS = ['tiktok.com', 'm.tiktok.com', 'vm.tiktok.com', 'vt.tiktok.com'];

    /**
     * [username, video id]; short links (vm./vt.) have neither until resolved.
     */
    public static function parse_url($url)
    {
        $host = BitStream_Embeds::host($url);
        if (!in_array($host, self::HOSTS, true)) {
            return null;
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/@([A-Za-z0-9_.]{1,40})/(?:video|photo)/(\d{8,25})#', $path, $m)) {
            return [$m[1], $m[2]];
        }
        if (($host === 'vm.tiktok.com' || $host === 'vt.tiktok.com' || preg_match('#^/t/#', $path)) && preg_match('#^/(?:t/)?[A-Za-z0-9]{5,20}/?$#', $path)) {
            return ['', ''];
        }
        return null;
    }

    public static function matches($url)
    {
        return self::parse_url($url) !== null;
    }

    public static function fetch($url)
    {
        $parts = self::parse_url($url);
        if (!$parts) {
            return null;
        }
        $data = BitStream_Embeds::http_get_json('https://www.tiktok.com/oembed?' . http_build_query(['url' => $url]));
        list($user, $id) = $parts;
        if ($id === '') {
            $id = (string) ($data['embed_product_id'] ?? '');
            if (!empty($data['html']) && preg_match('#cite="https://www\.tiktok\.com/@([A-Za-z0-9_.]+)/video/#', $data['html'], $m)) {
                $user = $m[1];
            }
        }
        if ($id === '' || !ctype_digit($id)) {
            return null;
        }
        if ($user === '' && !empty($data['author_unique_id'])) {
            $user = (string) $data['author_unique_id'];
        }

        return [
            'provider' => 'tiktok',
            'network'  => 'TikTok',
            'type'     => 'video',
            'url'      => $user !== '' ? 'https://www.tiktok.com/@' . $user . '/video/' . $id : $url,
            'title'    => (string) ($data['title'] ?? ''),
            'author'   => [
                'name'   => (string) ($data['author_name'] ?? $user),
                'handle' => $user !== '' ? '@' . $user : '',
                'url'    => $user !== '' ? 'https://www.tiktok.com/@' . $user : '',
            ],
            'player'   => [
                'src'    => 'https://www.tiktok.com/player/v1/' . $id . '?rel=0',
                'thumb'  => (string) ($data['thumbnail_url'] ?? ''),
                'width'  => 9,
                'height' => 16,
            ],
            'label'    => __('shared a video', 'bitstream'),
            'icon'     => 'fa-brands fa-tiktok',
            'via'      => 'tiktok',
        ];
    }
}
