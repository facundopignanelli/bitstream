<?php
/**
 * Reads a bit's stored data in one place: its text without media, media, link, quote and mood.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Bit
{
    /** The post for an ID or post object; null for 0 (get_post(0) would return the global post). */
    private static function post($post)
    {
        if ($post instanceof WP_Post) {
            return $post;
        }
        return (int) $post > 0 ? get_post((int) $post) : null;
    }

    /** A published bit (what can be quoted or shared). Password-protected bits count. */
    public static function is_published($post)
    {
        $post = self::post($post);
        return $post instanceof WP_Post && $post->post_type === 'bit' && $post->post_status === 'publish';
    }

    /** A published bit without a password: safe to show anyone (embeds, push). */
    public static function is_public($post)
    {
        $post = self::post($post);
        return self::is_published($post) && $post->post_password === '';
    }

    /**
     * Whether the bit shares a link (a rebit). A bit that quotes another and also has a link
     * still counts: callers that need "rebit without quote" check quote_id() as well.
     */
    public static function is_rebit($post_id)
    {
        return self::rebit_url($post_id) !== '';
    }

    public static function rebit_url($post_id)
    {
        return (string) get_post_meta((int) $post_id, 'bitstream_rebit_url', true);
    }

    /** Shareable URL of a bit: the feed page, highlighting it. */
    public static function url($post_id, array $extra = [])
    {
        return BitStream_Shortcodes::get_feed_page_url(array_merge(['highlight_bit' => (int) $post_id], $extra));
    }

    /** ID of the bit this one quotes, or 0. */
    public static function quote_id($post_id)
    {
        return (int) get_post_meta((int) $post_id, '_bitstream_quoted_bit', true);
    }

    /** ['emoji' => …, 'emotion' => …] (empty strings when the bit has no mood). */
    public static function mood($post_id)
    {
        return [
            'emoji'   => (string) get_post_meta((int) $post_id, '_bitstream_mood_emoji', true),
            'emotion' => (string) get_post_meta((int) $post_id, '_bitstream_mood_emotion', true),
        ];
    }

    /** "Ana is feeling 😀 Happy" (plain text). */
    public static function feeling_text($author_name, $emoji, $emotion)
    {
        return trim($author_name . ' is feeling ' . trim($emoji . ' ' . $emotion));
    }

    /**
     * Attachment IDs of the bit's media, in order: the composer's list, or the single
     * attachment older bits stored.
     *
     * @return int[]
     */
    public static function media_ids($post_id)
    {
        $list = (string) get_post_meta((int) $post_id, '_bitstream_attachment_ids', true);
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $list)))));
        if (!$ids) {
            $single = (int) get_post_meta((int) $post_id, '_bitstream_attachment_id', true);
            $ids = $single > 0 ? [$single] : [];
        }
        return $ids;
    }

    /**
     * Post content without its media: the gallery block (with its "+N" overlay), figures,
     * images, videos and audio. HTML is kept otherwise.
     */
    public static function strip_media($content)
    {
        $content = self::remove_gallery_markup((string) $content);
        $content = preg_replace('#<figure\b[^>]*>[\s\S]*?</figure>#i', '', $content);
        $content = preg_replace('#<(audio|video)\b[^>]*>[\s\S]*?</\1>#i', '', $content);
        return preg_replace('#<img\b[^>]*>#i', '', $content);
    }

    /**
     * The bit's text as plain text (line breaks kept), without media or shortcodes. Used for
     * editing, notifications and list previews.
     */
    public static function text($content)
    {
        $content = self::strip_media(strip_shortcodes((string) $content));
        $content = preg_replace('#<(p|div|br|hr)[^>]*>#i', "\n", $content);
        return trim(html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Remove the media gallery blocks (nested divs, so a lazy regex would stop at the first </div>).
     */
    private static function remove_gallery_markup($content)
    {
        while (preg_match('#<div[^>]*class="[^"]*\bbitstream-gallery\b[^"]*"[^>]*>#i', $content, $m, PREG_OFFSET_CAPTURE)) {
            $start = $m[0][1];
            $pos = $start + strlen($m[0][0]);
            $depth = 1;
            while ($depth > 0 && preg_match('#<(/?)div\b[^>]*>#i', $content, $tag, PREG_OFFSET_CAPTURE, $pos)) {
                $depth += $tag[1][0] === '/' ? -1 : 1;
                $pos = $tag[0][1] + strlen($tag[0][0]);
            }
            $content = substr($content, 0, $start) . ($depth > 0 ? '' : substr($content, $pos));
        }
        return $content;
    }
}
