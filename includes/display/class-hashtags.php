<?php
/**
 * Hashtags: the hashtag rule, links in bit text, the _bitstream_hashtag index the feed filters
 * on, and the sidebar counts.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Hashtags
{
    /**
     * A hashtag's name (without "#"): starts with a letter, accented ones included (#éxito,
     * #ñoquis); bitstream-editor.js highlights the same pattern.
     */
    const HASHTAG_NAME = '[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{024F}][A-Za-z0-9_\x{00C0}-\x{024F}]*';

    /** Version of the hashtag rule the stored _bitstream_hashtag index was built with. */
    const HASHTAG_INDEX_VERSION = '2';

    /** "#name" in text, not inside a word or an HTML entity (&#039;). Group 1 is the name. */
    const HASHTAG_PATTERN = '/(?<![a-zA-Z0-9_&])#(' . self::HASHTAG_NAME . ')/u';

    public function __construct()
    {
        add_filter('the_content', [$this, 'linkify_hashtags'], 20);
        add_action('save_post_bit', [$this, 'save_post_hashtags'], 10, 2);
        add_action('save_post_bit', [__CLASS__, 'flush_hashtag_cache']);
        add_action('trashed_post', [__CLASS__, 'flush_hashtag_cache']);
        add_action('deleted_post', [__CLASS__, 'flush_hashtag_cache']);
    }

    /**
     * Convert #hashtag text in bit content to clickable filter links.
     */
    public function linkify_hashtags($content)
    {
        global $post;

        // Only process bit post type content
        if (!isset($post) || !is_object($post) || $post->post_type !== 'bit') {
            return $content;
        }

        // Skip inside admin / block editor
        if (is_admin() && !wp_doing_ajax()) {
            return $content;
        }

        // Hashtag links keep the feed's current filters, like the sidebar's (the first page reads
        // them from the URL, "load more" from its filter_* fields).
        $filters = wp_doing_ajax()
            ? BitStream_Feed_Query::read_filters($_POST, 'filter_')
            : BitStream_Feed_Query::read_filters($_GET, 'bitstream_');
        $links = new BitStream_Feed_Sidebar($filters, BitStream_Shortcodes::get_feed_page_url());

        // Split content by HTML tags so we only process text nodes
        $parts = preg_split('/(<[^>]*>)/i', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
        $inside_anchor = 0;

        foreach ($parts as &$part) {
            // Track anchor nesting
            if (preg_match('/<a\s/i', $part)) {
                $inside_anchor++;
                continue;
            }
            if (preg_match('/<\/a>/i', $part)) {
                $inside_anchor--;
                continue;
            }
            // Skip HTML tags and anything inside anchors
            if ($part !== '' && $part[0] === '<') {
                continue;
            }
            if ($inside_anchor > 0) {
                continue;
            }

            // Replace #hashtag patterns in text nodes
            $part = preg_replace_callback(
                self::HASHTAG_PATTERN,
                function ($matches) use ($links) {
                $tag = $matches[1];
                $url = $links->url(['hashtag' => $tag]);
                return '<a class="bitstream-hashtag-link" href="' . esc_url($url) . '">#' . esc_html($tag) . '</a>';
            },
                $part
            );
        }
        unset($part);

        return implode('', $parts);
    }

    /**
     * Parse and save hashtags for a bit post.
     */
    public function save_post_hashtags($post_id, $post = null)
    {
        if (!$post || !is_object($post)) {
            $post = get_post($post_id);
        }
        if (!$post || wp_is_post_revision($post_id) || $post->post_status === 'auto-draft') {
            return;
        }

        self::index_hashtags($post_id, $post->post_content);
    }

    /**
     * Store the hashtags of a bit's content (one _bitstream_hashtag meta row per tag).
     */
    private static function index_hashtags($post_id, $content)
    {
        delete_post_meta($post_id, '_bitstream_hashtag');
        if (preg_match_all(self::HASHTAG_PATTERN, wp_strip_all_tags((string) $content), $m)) {
            foreach (array_unique($m[1]) as $tag) {
                add_post_meta($post_id, '_bitstream_hashtag', $tag);
            }
        }
    }

    /**
     * Makes sure existing bits' hashtags are indexed (once per site).
     */
    public static function ensure_hashtags_indexed()
    {
        // Built again when the hashtag rule changes (version 2: tags may start with an accented letter).
        if (get_option('bitstream_hashtags_indexed') !== self::HASHTAG_INDEX_VERSION) {
            self::index_existing_hashtags();
        }
    }

    /**
     * One-time indexing of hashtags for existing bits.
     */
    private static function index_existing_hashtags()
    {
        global $wpdb;
        $posts = $wpdb->get_results("SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type = 'bit'");
        if (!empty($posts)) {
            foreach ($posts as $post) {
                self::index_hashtags($post->ID, $post->post_content);
            }
        }
        update_option('bitstream_hashtags_indexed', self::HASHTAG_INDEX_VERSION);
        delete_transient('bitstream_hashtag_counts');
    }

    /**
     * Extract all hashtags from published bit content with counts.
     *
     * Returns an associative array of tag => count, sorted descending.
     * Results are cached via a transient for 1 hour.
     */
    public static function get_hashtag_counts()
    {
        $cached = get_transient('bitstream_hashtag_counts');
        if (is_array($cached)) {
            return $cached;
        }

        self::ensure_hashtags_indexed();

        global $wpdb;
        $results = $wpdb->get_results(
            "SELECT pm.meta_value AS tag, COUNT(p.ID) AS count
             FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON pm.post_id = p.ID
             WHERE pm.meta_key = '_bitstream_hashtag'
               AND p.post_type = 'bit'
               AND p.post_status = 'publish'
               AND p.post_password = ''
             GROUP BY pm.meta_value
             ORDER BY count DESC"
        );

        $result = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $result[$row->tag] = intval($row->count);
            }
        }

        set_transient('bitstream_hashtag_counts', $result, HOUR_IN_SECONDS);
        return $result;
    }

    /**
     * Invalidate the hashtag and emotion counts cache when a bit is saved.
     */
    public static function flush_hashtag_cache($post_id)
    {
        if (get_post_type($post_id) === 'bit') {
            delete_transient('bitstream_hashtag_counts');
            delete_transient('bitstream_emotion_counts');
        }
    }
}
