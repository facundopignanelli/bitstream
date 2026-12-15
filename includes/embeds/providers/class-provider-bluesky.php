<?php
/**
 * Bluesky posts via the public AppView API (https://docs.bsky.app/), no account needed.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_Bluesky extends BitStream_Embed_Provider
{
    const API = 'https://public.api.bsky.app/xrpc/';
    const HOSTS = ['bsky.app', 'fxbsky.app', 'bskyx.app', 'bskye.app'];

    /**
     * [actor, rkey] from a post URL, or null.
     */
    public static function parse_url($url)
    {
        if (!in_array(BitStream_Embeds::host($url), self::HOSTS, true)) {
            return null;
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        return preg_match('#^/profile/([^/]+)/post/([a-z0-9]+)#i', $path, $m) ? [rawurldecode($m[1]), $m[2]] : null;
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
        list($actor, $rkey) = $parts;

        $did = $actor;
        if (strpos($actor, 'did:') !== 0) {
            $resolved = BitStream_Embeds::http_get_json(self::API . 'com.atproto.identity.resolveHandle?' . http_build_query(['handle' => $actor]));
            if (empty($resolved['did'])) {
                return null;
            }
            $did = $resolved['did'];
        }

        $data = BitStream_Embeds::http_get_json(self::API . 'app.bsky.feed.getPosts?' . http_build_query(['uris' => 'at://' . $did . '/app.bsky.feed.post/' . $rkey]));
        if (empty($data['posts'][0]) || !is_array($data['posts'][0])) {
            return null;
        }
        $card = self::parse_post($data['posts'][0]);
        $card['via'] = 'bluesky';
        return $card;
    }

    /**
     * postView (or embed#viewRecord for quotes) → card.
     */
    public static function parse_post(array $post, $depth = 0)
    {
        $author = (array) ($post['author'] ?? []);
        $record = (array) ($post['record'] ?? ($post['value'] ?? []));
        $handle = $author['handle'] ?? '';
        $rkey = basename((string) ($post['uri'] ?? ''));

        $card = [
            'provider'   => 'bluesky',
            'network'    => 'Bluesky',
            'type'       => 'post',
            'url'        => $handle !== '' && $rkey !== '' ? 'https://bsky.app/profile/' . $handle . '/post/' . $rkey : '',
            'author'     => [
                'name'   => ($author['displayName'] ?? '') !== '' ? $author['displayName'] : $handle,
                'handle' => $handle !== '' ? '@' . $handle : '',
                'avatar' => $author['avatar'] ?? '',
                'url'    => $handle !== '' ? 'https://bsky.app/profile/' . $handle : '',
            ],
            'text'       => (string) ($record['text'] ?? ''),
            'html'       => self::text_to_html((string) ($record['text'] ?? ''), (array) ($record['facets'] ?? [])),
            'created_at' => BitStream_Embeds::to_timestamp($record['createdAt'] ?? ($post['indexedAt'] ?? '')),
            'media'      => [],
            'label'      => __('shared a post', 'bitstream'),
            'icon'       => 'fa-brands fa-bluesky',
        ];

        // Posts carry their embed in "embed"; quoted records carry it in "embeds[0]".
        $embed = $post['embed'] ?? ($post['embeds'][0] ?? null);
        if (is_array($embed)) {
            self::apply_embed($card, $embed, $depth);
        }
        return $card;
    }

    private static function apply_embed(array &$card, array $embed, $depth)
    {
        $type = (string) ($embed['$type'] ?? '');

        if (strpos($type, 'app.bsky.embed.recordWithMedia') === 0) {
            if (!empty($embed['media']) && is_array($embed['media'])) {
                self::apply_embed($card, $embed['media'], $depth);
            }
            if (!empty($embed['record']) && is_array($embed['record'])) {
                self::apply_embed($card, $embed['record'] + ['$type' => 'app.bsky.embed.record#view'], $depth);
            }
            return;
        }

        if (strpos($type, 'app.bsky.embed.images') === 0) {
            foreach ((array) ($embed['images'] ?? []) as $img) {
                $card['media'][] = [
                    'type'   => 'image',
                    'url'    => $img['fullsize'] ?? '',
                    'thumb'  => $img['thumb'] ?? '',
                    'width'  => $img['aspectRatio']['width'] ?? 0,
                    'height' => $img['aspectRatio']['height'] ?? 0,
                    'alt'    => $img['alt'] ?? '',
                ];
            }
        } elseif (strpos($type, 'app.bsky.embed.video') === 0) {
            $card['media'][] = [
                'type'   => 'video',
                'url'    => $embed['playlist'] ?? '',
                'thumb'  => $embed['thumbnail'] ?? '',
                'width'  => $embed['aspectRatio']['width'] ?? 0,
                'height' => $embed['aspectRatio']['height'] ?? 0,
                'alt'    => $embed['alt'] ?? '',
            ];
        } elseif (strpos($type, 'app.bsky.embed.external') === 0 && !empty($embed['external']['uri'])) {
            $card['link'] = [
                'url'         => $embed['external']['uri'],
                'title'       => $embed['external']['title'] ?? '',
                'description' => $embed['external']['description'] ?? '',
                'image'       => $embed['external']['thumb'] ?? '',
            ];
        } elseif (strpos($type, 'app.bsky.embed.record') === 0 && $depth === 0) {
            $quoted = $embed['record'] ?? null;
            // Only quoted *posts* (not feeds, lists, or deleted/blocked records).
            if (is_array($quoted) && isset($quoted['value']['$type']) && $quoted['value']['$type'] === 'app.bsky.feed.post' && !empty($quoted['author'])) {
                $card['quote'] = self::parse_post($quoted, 1);
            }
        }
    }

    /**
     * Post text + rich-text facets (links, mentions, hashtags) → safe HTML.
     * Facet offsets are UTF-8 byte offsets.
     */
    public static function text_to_html($text, array $facets)
    {
        if ($text === '') {
            return '';
        }
        $spans = [];
        foreach ($facets as $f) {
            $start = (int) ($f['index']['byteStart'] ?? -1);
            $end = (int) ($f['index']['byteEnd'] ?? -1);
            if ($start < 0 || $end <= $start || $end > strlen($text)) {
                continue;
            }
            $href = '';
            foreach ((array) ($f['features'] ?? []) as $feature) {
                $ft = (string) ($feature['$type'] ?? '');
                if (substr($ft, -5) === '#link' && !empty($feature['uri'])) {
                    $href = $feature['uri'];
                } elseif (substr($ft, -8) === '#mention' && !empty($feature['did'])) {
                    $href = 'https://bsky.app/profile/' . $feature['did'];
                } elseif (substr($ft, -4) === '#tag' && !empty($feature['tag'])) {
                    $href = 'https://bsky.app/hashtag/' . rawurlencode($feature['tag']);
                }
            }
            if ($href !== '') {
                $spans[] = [$start, $end, $href];
            }
        }
        usort($spans, static function ($a, $b) {
            return $a[0] <=> $b[0];
        });

        $html = '';
        $pos = 0;
        foreach ($spans as $s) {
            if ($s[0] < $pos) {
                continue; // overlapping facet
            }
            $html .= esc_html(substr($text, $pos, $s[0] - $pos));
            $html .= '<a href="' . esc_url($s[2]) . '">' . esc_html(substr($text, $s[0], $s[1] - $s[0])) . '</a>';
            $pos = $s[1];
        }
        $html .= esc_html(substr($text, $pos));
        return nl2br($html, false);
    }
}
