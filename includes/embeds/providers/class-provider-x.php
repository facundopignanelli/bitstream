<?php
/**
 * X / Twitter posts via the FxTwitter API (https://docs.fxembed.com/api/twitter/).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_X extends BitStream_Embed_Provider
{
    const HOSTS = ['x.com', 'twitter.com', 'mobile.twitter.com', 'mobile.x.com', 'fxtwitter.com', 'fixupx.com', 'vxtwitter.com', 'fixvx.com'];

    /**
     * Status id from a post URL, or ''.
     */
    public static function status_id($url)
    {
        if (!in_array(BitStream_Embeds::host($url), self::HOSTS, true)) {
            return '';
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        return preg_match('#^/(?:[A-Za-z0-9_]{1,30}|i/web|i)/status(?:es)?/(\d{1,25})#', $path, $m) ? $m[1] : '';
    }

    public static function matches($url)
    {
        return self::status_id($url) !== '';
    }

    public static function fetch($url)
    {
        $id = self::status_id($url);
        if ($id === '') {
            return null;
        }

        $data = BitStream_Embeds::http_get_json('https://api.fxtwitter.com/2/status/' . $id);
        if (!is_array($data) || empty($data['status'])) {
            // Legacy v1 route (still served for backward compatibility).
            $data = BitStream_Embeds::http_get_json('https://api.fxtwitter.com/status/' . $id);
            $data = is_array($data) && !empty($data['tweet']) ? ['status' => $data['tweet']] : null;
        }
        if (is_array($data) && !empty($data['status'])) {
            $card = self::parse_status($data['status']);
            $card['via'] = 'fxtwitter';
            return $card;
        }

        return self::fetch_oembed($url);
    }

    /**
     * FxTwitter status object → card.
     */
    public static function parse_status(array $s, $depth = 0)
    {
        $author = (array) ($s['author'] ?? []);
        $handle = $author['screen_name'] ?? '';
        $card = [
            'provider'   => 'x',
            'network'    => 'X',
            'type'       => 'post',
            'url'        => $s['url'] ?? ($handle !== '' ? 'https://x.com/' . $handle . '/status/' . ($s['id'] ?? '') : ''),
            'author'     => [
                'name'   => $author['name'] ?? $handle,
                'handle' => $handle !== '' ? '@' . $handle : '',
                'avatar' => self::full_size_avatar($author['avatar_url'] ?? ''),
                'url'    => $handle !== '' ? 'https://x.com/' . $handle : '',
            ],
            'text'       => (string) ($s['text'] ?? ''),
            'created_at' => (int) ($s['created_timestamp'] ?? BitStream_Embeds::to_timestamp($s['created_at'] ?? '')),
            'media'      => self::parse_media($s['media'] ?? []),
            'label'      => __('shared a post', 'bitstream'),
            'icon'       => 'fa-brands fa-x-twitter',
        ];

        // Link card attached to the post (no media).
        $link = $s['embed_card'] ?? ($s['card'] ?? null);
        if (empty($card['media']) && is_array($link) && !empty($link['url'])) {
            $image = $link['image'] ?? '';
            $card['link'] = [
                'url'         => $link['url'],
                'title'       => $link['title'] ?? '',
                'description' => $link['description'] ?? '',
                'image'       => is_array($image) ? ($image['url'] ?? '') : (string) $image,
            ];
        }

        if ($depth === 0 && !empty($s['quote']) && is_array($s['quote'])) {
            $card['quote'] = self::parse_status($s['quote'], 1);
        }
        return $card;
    }

    private static function parse_media($media)
    {
        $out = [];
        $items = (array) ($media['all'] ?? array_merge((array) ($media['photos'] ?? []), (array) ($media['videos'] ?? [])));
        foreach ($items as $m) {
            $type = $m['type'] ?? 'photo';
            if ($type === 'photo') {
                $out[] = ['type' => 'image', 'url' => $m['url'] ?? '', 'width' => $m['width'] ?? 0, 'height' => $m['height'] ?? 0, 'alt' => $m['altText'] ?? ''];
            } else {
                $out[] = [
                    'type'   => $type === 'gif' ? 'gif' : 'video',
                    'url'    => $m['url'] ?? '',
                    'thumb'  => $m['thumbnail_url'] ?? '',
                    'width'  => $m['width'] ?? 0,
                    'height' => $m['height'] ?? 0,
                ];
            }
        }
        return $out;
    }

    /**
     * Swap the 48px "_normal" avatar for the 200px one.
     */
    private static function full_size_avatar($url)
    {
        return is_string($url) ? preg_replace('/_normal(\.\w+)$/', '_200x200$1', $url) : '';
    }

    /**
     * Last resort when FxTwitter is unavailable: X's own oEmbed (author and text only).
     */
    private static function fetch_oembed($url)
    {
        $data = BitStream_Embeds::http_get_json('https://publish.x.com/oembed?' . http_build_query(['url' => $url, 'omit_script' => 1, 'dnt' => 'true']));
        if (!is_array($data) || empty($data['html'])) {
            return null;
        }
        $text = '';
        if (preg_match('#<p[^>]*>(.*?)</p>#s', $data['html'], $m)) {
            $text = html_entity_decode(wp_strip_all_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $m[1])), ENT_QUOTES, 'UTF-8');
        }
        $author_url = $data['author_url'] ?? '';
        $handle = $author_url !== '' ? '@' . basename(untrailingslashit($author_url)) : '';
        return [
            'provider' => 'x',
            'network'  => 'X',
            'type'     => 'post',
            'url'      => $url,
            'author'   => ['name' => $data['author_name'] ?? '', 'handle' => $handle, 'url' => $author_url],
            'text'     => $text,
            'label'    => __('shared a post', 'bitstream'),
            'icon'     => 'fa-brands fa-x-twitter',
            'via'      => 'x-oembed',
        ];
    }
}
