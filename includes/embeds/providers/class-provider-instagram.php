<?php
/**
 * Instagram posts and reels.
 *
 * Instagram has no public API, so posts are read through embed-fixing services that
 * expose a Mastodon-compatible status API:
 *   1. fxinstagram.com   (full caption, display name, every carousel item)
 *   2. fixembed.app      (truncated caption)
 * If both fail, Instagram's own tokenless oEmbed provides the official widget (loaded on click).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_Instagram extends BitStream_Embed_Provider
{
    const HOSTS = ['instagram.com', 'instagr.am', 'm.instagram.com', 'fxinstagram.com', 'ddinstagram.com', 'kkinstagram.com', 'eeinstagram.com', 'vxinstagram.com', 'oginstagram.com'];
    /** Embed fixers only answer link-preview bots. */
    const BOT_UA = 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)';

    /**
     * [kind, shortcode] for a post/reel/tv URL, [stories, story id, username] for a story, or null.
     */
    public static function parse_url($url)
    {
        if (!in_array(BitStream_Embeds::host($url), self::HOSTS, true)) {
            return null;
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/(?:[A-Za-z0-9_.]{1,30}/)?(p|reels?|tv)/([A-Za-z0-9_-]{5,40})#', $path, $m)) {
            return [$m[1] === 'reels' ? 'reel' : $m[1], $m[2]];
        }
        if (preg_match('#^/stories/([A-Za-z0-9_.]{1,30})/(\d{5,30})#', $path, $m) && $m[1] !== 'highlights') {
            return ['stories', $m[2], $m[1]];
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
        list($kind, $code) = $parts;
        if ($kind === 'stories') {
            return self::fetch_story($parts[2], $code);
        }
        $canonical = 'https://www.instagram.com/' . $kind . '/' . $code . '/';

        $card = self::from_fxinstagram($kind, $code);
        if (!$card) {
            $card = self::from_fixembed($canonical);
        }
        if (!$card) {
            $card = self::from_oembed($canonical);
        }
        if ($card) {
            $card['url'] = $canonical;
            if ($kind === 'reel') {
                $card['label'] = __('shared a reel', 'bitstream');
            }
        }
        return $card;
    }

    /**
     * Stories disappear after 24 hours and the fixers can't always read them, so a story
     * card falls back to the account (name and avatar from its fxinstagram profile) with a
     * link to the story.
     */
    private static function fetch_story($user, $id)
    {
        $canonical = 'https://www.instagram.com/stories/' . $user . '/' . $id . '/';
        $card = self::from_fxinstagram('stories/' . $user, $id);
        if (!$card) {
            $card = self::story_card($user, $canonical, BitStream_Embeds::http_get('https://fxinstagram.com/' . rawurlencode($user) . '/', ['user-agent' => self::BOT_UA]));
        }
        $card['url'] = $canonical;
        $card['label'] = __('shared a story', 'bitstream');
        return $card;
    }

    /**
     * Account-only story card, from an fxinstagram profile page (may be null).
     */
    public static function story_card($user, $story_url, $profile_html)
    {
        $name = $user;
        $avatar = '';
        if (is_string($profile_html)) {
            if (preg_match('#<meta[^>]+property="og:title"[^>]+content="([^"]+)"#i', $profile_html, $m)) {
                $title = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
                $name = trim(preg_replace('/\s*\(@[^)]*\)\s*$/', '', $title)) ?: $user;
            }
            if (preg_match('#<meta[^>]+property="og:image"[^>]+content="([^"]+)"#i', $profile_html, $m)) {
                $avatar = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            }
        }
        return [
            'provider' => 'instagram',
            'network'  => 'Instagram',
            'type'     => 'post',
            'url'      => $story_url,
            'author'   => [
                'name'   => $name,
                'handle' => '@' . $user,
                'avatar' => $avatar,
                'url'    => 'https://www.instagram.com/' . rawurlencode($user) . '/',
            ],
            'link'     => [
                'url'         => $story_url,
                'title'       => __('View story on Instagram', 'bitstream'),
                'description' => __('Stories disappear 24 hours after they are posted.', 'bitstream'),
            ],
            'icon'     => 'fa-brands fa-instagram',
            'via'      => 'fxinstagram',
        ];
    }

    private static function from_fxinstagram($kind, $code)
    {
        $page = BitStream_Embeds::http_get('https://fxinstagram.com/' . $kind . '/' . $code . '/', ['user-agent' => self::BOT_UA]);
        if (!$page || !preg_match('#<link[^>]+type="application/activity\+json"[^>]+href="https://fxinstagram\.com/users/[^/"]+/statuses/(\d+)"#i', $page, $m)) {
            return null;
        }
        $status = BitStream_Embeds::http_get_json('https://fxinstagram.com/api/v1/statuses/' . $m[1], ['user-agent' => self::BOT_UA]);
        return self::from_status($status, 'fxinstagram');
    }

    private static function from_fixembed($canonical)
    {
        $page = BitStream_Embeds::http_get('https://fixembed.app/embed?url=' . rawurlencode($canonical), ['user-agent' => self::BOT_UA]);
        if ($page && preg_match('#<link[^>]+type="application/activity\+json"[^>]+href="https://fixembed\.app/users/[^/"]+/statuses/(\d+)"#i', $page, $m)) {
            $id = $m[1];
        } else {
            // FixEmbed's status id is the post URL, ASCII-encoded.
            $id = self::fixembed_id($canonical . '?fixembed_activity=26');
        }
        $status = BitStream_Embeds::http_get_json('https://fixembed.app/api/v1/statuses/' . $id, ['user-agent' => self::BOT_UA]);
        return self::from_status($status, 'fixembed');
    }

    public static function fixembed_id($url)
    {
        $id = '';
        foreach (str_split('c' . $url) as $ch) {
            $id .= sprintf('%03d', ord($ch));
        }
        return ltrim($id, '0');
    }

    /**
     * Mastodon-format status from a fixer → Instagram card.
     */
    public static function from_status($status, $via)
    {
        if (!is_array($status) || empty($status['account']) || !isset($status['content'])) {
            return null;
        }
        $status['content'] = self::strip_counts((string) $status['content']);
        $card = BitStream_Embed_Provider_Mastodon::parse_status($status, '');
        $username = (string) ($status['account']['username'] ?? '');
        $card['provider'] = 'instagram';
        $card['network'] = 'Instagram';
        $card['icon'] = 'fa-brands fa-instagram';
        $card['author']['handle'] = $username !== '' ? '@' . $username : '';
        $card['author']['url'] = $username !== '' ? 'https://www.instagram.com/' . rawurlencode($username) . '/' : '';
        $card['via'] = $via;
        // Truncated captions end in "..."; show a proper ellipsis.
        $card['html'] = preg_replace('/\.\.\.(\s*(?:<\/p>)?\s*)$/u', '…$1', $card['html']);
        $card['text'] = preg_replace('/\.\.\.$/u', '…', $card['text']);
        if (empty($card['text']) && empty($card['media'])) {
            return null;
        }
        return $card;
    }

    /**
     * Fixers append like/comment counts (e.g. "<b>❤️ 215.5K 💬 755</b>"); cards don't show counts.
     */
    public static function strip_counts($html)
    {
        return preg_replace('#(?:\s*<br\s*/?>)*\s*<(b|strong)>[^<]*(?:❤|💬|♥)[^<]*</\1>\s*(</p>)?\s*$#u', '$2', $html);
    }

    /**
     * Last resort: Instagram's official embed (only markup, no data since Meta removed it from oEmbed).
     */
    private static function from_oembed($canonical)
    {
        $data = BitStream_Embeds::http_get_json('https://graph.facebook.com/v25.0/instagram_oembed?' . http_build_query(['url' => $canonical, 'omitscript' => 'true']));
        if (empty($data['html'])) {
            return null;
        }
        return [
            'provider' => 'instagram',
            'network'  => 'Instagram',
            'type'     => 'widget',
            'widget'   => [
                'html'   => preg_replace('#<script\b[^>]*>.*?</script>#is', '', $data['html']),
                'script' => 'https://www.instagram.com/embed.js',
            ],
            'author'   => ['name' => $data['author_name'] ?? ''],
            'label'    => __('shared a post', 'bitstream'),
            'icon'     => 'fa-brands fa-instagram',
            'via'      => 'instagram',
        ];
    }
}
