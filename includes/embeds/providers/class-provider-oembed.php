<?php
/**
 * Video and audio players: YouTube, Vimeo, Spotify and SoundCloud, through WordPress's own
 * oEmbed client. Players are shown as a thumbnail and only load when clicked.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_OEmbed extends BitStream_Embed_Provider
{
    /**
     * Which service a URL belongs to: youtube | vimeo | spotify | soundcloud | null.
     */
    public static function service($url)
    {
        $host = BitStream_Embeds::host($url);
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (self::youtube_id($url) !== null) {
            return 'youtube';
        }
        if (($host === 'vimeo.com' && preg_match('#^/(?:channels/[^/]+/|groups/[^/]+/videos/)?\d+#', $path)) || ($host === 'player.vimeo.com' && preg_match('#^/video/\d+#', $path))) {
            return 'vimeo';
        }
        if ($host === 'open.spotify.com' && preg_match('#^/(?:intl-[a-z-]+/)?(track|album|playlist|episode|show|artist)/[A-Za-z0-9]+#', $path)) {
            return 'spotify';
        }
        if (in_array($host, ['soundcloud.com', 'm.soundcloud.com', 'on.soundcloud.com'], true) && preg_match('#^/[^/]+/?[^/]*#', $path) && $path !== '/') {
            return 'soundcloud';
        }
        return null;
    }

    /**
     * YouTube video id, or null.
     */
    public static function youtube_id($url)
    {
        $host = BitStream_Embeds::host($url);
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($host === 'youtu.be' && preg_match('#^/([A-Za-z0-9_-]{11})#', $path, $m)) {
            return $m[1];
        }
        if (!in_array($host, ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com'], true)) {
            return null;
        }
        if (preg_match('#^/(?:shorts|live|embed|v)/([A-Za-z0-9_-]{11})#', $path, $m)) {
            return $m[1];
        }
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
        if ($path === '/watch' && isset($q['v']) && is_string($q['v']) && preg_match('/^[A-Za-z0-9_-]{11}$/', $q['v'])) {
            return $q['v'];
        }
        return null;
    }

    public static function matches($url)
    {
        return self::service($url) !== null;
    }

    public static function fetch($url)
    {
        $service = self::service($url);
        if ($service === null) {
            return null;
        }
        $data = self::oembed_data($url);
        $card = self::parse($service, $url, $data);
        if ($card) {
            $card['via'] = $service;
        }
        return $card;
    }

    private static function oembed_data($url)
    {
        if (!function_exists('_wp_oembed_get_object')) {
            require_once ABSPATH . WPINC . '/class-wp-oembed.php';
        }
        $data = _wp_oembed_get_object()->get_data($url, ['width' => 640]);
        return $data ? (array) $data : [];
    }

    /**
     * oEmbed response → card. YouTube works even when oEmbed is unreachable.
     */
    public static function parse($service, $url, array $data)
    {
        $src = '';
        if (!empty($data['html']) && preg_match('#<iframe[^>]+src="([^"]+)"#i', $data['html'], $m)) {
            $src = html_entity_decode($m[1]);
        }
        $card = [
            'provider' => $service,
            'type'     => 'video',
            'url'      => $url,
            'title'    => (string) ($data['title'] ?? ''),
            'author'   => [
                'name' => (string) ($data['author_name'] ?? ''),
                'url'  => (string) ($data['author_url'] ?? ''),
            ],
            'label'    => __('shared a video', 'bitstream'),
        ];
        $width = (int) ($data['width'] ?? 16);
        $height = (int) ($data['height'] ?? 9);

        switch ($service) {
            case 'youtube':
                $id = self::youtube_id($url);
                $short = strpos((string) wp_parse_url($url, PHP_URL_PATH), '/shorts/') === 0;
                $card['network'] = 'YouTube';
                $card['icon'] = 'fa-brands fa-youtube';
                $card['url'] = $short ? 'https://www.youtube.com/shorts/' . $id : 'https://www.youtube.com/watch?v=' . $id;
                $card['player'] = [
                    'src'    => 'https://www.youtube-nocookie.com/embed/' . $id . '?autoplay=1&rel=0',
                    'thumb'  => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
                    'width'  => $short ? 9 : 16,
                    'height' => $short ? 16 : 9,
                ];
                return $card;

            case 'vimeo':
                if ($src === '') {
                    return null;
                }
                $card['network'] = 'Vimeo';
                $card['icon'] = 'fa-brands fa-vimeo-v';
                $card['player'] = ['src' => add_query_arg('autoplay', 1, $src), 'thumb' => (string) ($data['thumbnail_url'] ?? ''), 'width' => $width, 'height' => $height];
                return $card;

            case 'spotify':
                if ($src === '') {
                    return null;
                }
                $card['network'] = 'Spotify';
                $card['icon'] = 'fa-brands fa-spotify';
                $card['type'] = 'audio';
                $card['label'] = __('shared music', 'bitstream');
                $card['player'] = ['src' => $src, 'thumb' => (string) ($data['thumbnail_url'] ?? ''), 'height' => preg_match('#/(track|episode)/#', $src) ? 152 : 352, 'kind' => 'audio'];
                return $card;

            case 'soundcloud':
                if ($src === '') {
                    return null;
                }
                $card['network'] = 'SoundCloud';
                $card['icon'] = 'fa-brands fa-soundcloud';
                $card['type'] = 'audio';
                $card['label'] = __('shared music', 'bitstream');
                $card['player'] = ['src' => add_query_arg('auto_play', 'true', $src), 'thumb' => (string) ($data['thumbnail_url'] ?? ''), 'height' => 166, 'kind' => 'audio'];
                return $card;
        }
        return null;
    }
}
