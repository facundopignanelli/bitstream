<?php
/**
 * Threads posts, through Threads' tokenless oEmbed. It only returns the official widget
 * markup, which BitStream shows behind a click-to-load button so threads.com isn't
 * contacted until the visitor asks for it.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_Threads extends BitStream_Embed_Provider
{
    const HOSTS = ['threads.com', 'threads.net'];

    /**
     * [username, code] or null.
     */
    public static function parse_url($url)
    {
        if (!in_array(BitStream_Embeds::host($url), self::HOSTS, true)) {
            return null;
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/@([A-Za-z0-9_.]{1,30})/post/([A-Za-z0-9_-]{5,40})#', $path, $m)) {
            return [$m[1], $m[2]];
        }
        if (preg_match('#^/t/([A-Za-z0-9_-]{5,40})#', $path, $m)) {
            return ['', $m[1]];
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
        list($user, $code) = $parts;
        $canonical = $user !== '' ? 'https://www.threads.com/@' . $user . '/post/' . $code : 'https://www.threads.com/t/' . $code;

        $data = BitStream_Embeds::http_get_json('https://graph.threads.net/v1.0/oembed?' . http_build_query(['url' => $canonical]));
        if (empty($data['html'])) {
            return null;
        }
        return [
            'provider' => 'threads',
            'network'  => 'Threads',
            'type'     => 'widget',
            'url'      => $canonical,
            'author'   => [
                'name'   => $user,
                'handle' => $user !== '' ? '@' . $user : '',
                'url'    => $user !== '' ? 'https://www.threads.com/@' . $user : '',
            ],
            'widget'   => [
                'html'   => preg_replace('#<script\b[^>]*>.*?</script>#is', '', $data['html']),
                'script' => 'https://www.threads.com/embed.js',
            ],
            'label'    => __('shared a thread', 'bitstream'),
            'icon'     => 'fa-brands fa-threads',
            'via'      => 'threads',
        ];
    }
}
