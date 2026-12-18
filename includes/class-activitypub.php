<?php
/**
 * Bits in the fediverse, through the ActivityPub plugin (https://wordpress.org/plugins/activitypub/).
 *
 * BitStream does not federate by itself. When the ActivityPub plugin is active and "bit" is one of
 * its post types (Settings → ActivityPub), these filters make a bit arrive as a clean post: its own
 * text (no page wrapper, no "Bit #…" title), the shared link of a rebit, a link to the quoted bit,
 * and its hashtags as fediverse hashtags. Without the plugin none of these hooks runs.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_ActivityPub
{
    /** BitStream's the_content filters that add page chrome; removed while ActivityPub reads a bit. */
    private $removed = [];

    public function __construct()
    {
        add_filter('activitypub_object_content_template', [$this, 'content_template'], 10, 2);
        add_action('activitypub_before_get_content', [$this, 'before_content']);
        add_filter('activitypub_the_content', [$this, 'after_content'], 10, 2);
        add_filter('activitypub_transform_set_tag', [$this, 'hashtags'], 10, 2);
    }

    /**
     * A bit is sent as its content only: its automatic "Bit #date:number" title means nothing to
     * readers, and its hashtags are already in the text.
     */
    public function content_template($template, $post)
    {
        return ($post instanceof WP_Post && $post->post_type === 'bit') ? '[ap_content]' : $template;
    }

    /**
     * Leave out what BitStream adds to a bit on its own page (the card with avatar, back link and
     * comments; the quote card): followers get the text, and the quote as a link (after_content()).
     */
    public function before_content($post)
    {
        $this->removed = [];
        if (!($post instanceof WP_Post) || $post->post_type !== 'bit') {
            return;
        }
        $filters = [
            [bitstream_component('single_bit'), 'single_bit_content'],
            [bitstream_component('content_display'), 'display_quoted_content'],
        ];
        foreach ($filters as $callback) {
            $priority = $callback[0] ? has_filter('the_content', $callback) : false;
            if ($priority !== false) {
                remove_filter('the_content', $callback, $priority);
                $this->removed[] = [$callback, $priority];
            }
        }
    }

    /**
     * Put BitStream's filters back, and add the links a bit shows as cards: the rebit's shared
     * link (fediverse apps draw their own preview of it) and the quoted bit ("RE:", as Mastodon
     * writes quotes).
     */
    public function after_content($content, $post)
    {
        foreach ($this->removed as $removed) {
            add_filter('the_content', $removed[0], $removed[1]);
        }
        $this->removed = [];

        if (!($post instanceof WP_Post) || $post->post_type !== 'bit') {
            return $content;
        }

        $links = [];
        $quote_id = BitStream_Bit::quote_id($post->ID);
        if ($quote_id && BitStream_Bit::is_public($quote_id)) {
            $quote_url = get_permalink($quote_id);
            $links[] = 'RE: <a href="' . esc_url($quote_url) . '">' . esc_html($quote_url) . '</a>';
        }
        $shared = BitStream_Bit::rebit_url($post->ID);
        if ($shared !== '' && strpos($content, $shared) === false && strpos($content, esc_url($shared)) === false) {
            $links[] = '<a href="' . esc_url($shared) . '">' . esc_html($shared) . '</a>';
        }
        foreach ($links as $link) {
            $content .= '<p>' . $link . '</p>';
        }

        return $content;
    }

    /**
     * The bit's hashtags (BitStream keeps them as _bitstream_hashtag, not as WordPress tags), so
     * fediverse servers list the bit under them. Each links to the hashtag's BitStream feed.
     */
    public function hashtags($tags, $post)
    {
        if (!($post instanceof WP_Post) || $post->post_type !== 'bit') {
            return $tags;
        }
        $tags = is_array($tags) ? $tags : [];
        $known = array_map('strtolower', array_column($tags, 'name'));
        foreach (array_unique((array) get_post_meta($post->ID, '_bitstream_hashtag')) as $tag) {
            $name = '#' . $tag;
            if (in_array(strtolower($name), $known, true)) {
                continue;
            }
            $tags[] = [
                'type' => 'Hashtag',
                'href' => esc_url_raw(BitStream_Shortcodes::get_feed_page_url(['bitstream_hashtag' => $tag])),
                'name' => $name,
            ];
            $known[] = strtolower($name);
        }
        return $tags;
    }
}
