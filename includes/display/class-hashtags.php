<?php
/**
 * Hashtags: the hashtag rule, links in bit text, the hidden `bitstream_hashtag` taxonomy the feed
 * filters on, and the sidebar counts.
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

    /**
     * Version of the stored hashtag index (option `bitstream_hashtags_indexed`). 1–2 were
     * `_bitstream_hashtag` post meta (2: tags may start with an accented letter); 3 and later are
     * terms of TAXONOMY. A new version re-indexes every bit in the background.
     */
    const HASHTAG_INDEX_VERSION = '3';

    /** First index version stored as terms. */
    const TERMS_SINCE = '3';

    /** The hidden taxonomy holding each bit's hashtags (one term per tag; slug: lower case, no accents). */
    const TAXONOMY = 'bitstream_hashtag';

    /** Background job re-indexing existing bits, BATCH at a time. */
    const INDEX_HOOK = 'bitstream_hashtag_index';
    const BATCH = 200;

    /** "#name" in text, not inside a word or an HTML entity (&#039;). Group 1 is the name. */
    const HASHTAG_PATTERN = '/(?<![a-zA-Z0-9_&])#(' . self::HASHTAG_NAME . ')/u';

    public function __construct()
    {
        add_action('init', [__CLASS__, 'register_taxonomy']);
        add_action('init', [__CLASS__, 'maybe_schedule_index'], 20);
        add_action(self::INDEX_HOOK, [__CLASS__, 'index_batch']);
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

        // Skip inside admin / block editor, and text without any "#" (most bits).
        if ((is_admin() && !wp_doing_ajax()) || strpos((string) $content, '#') === false) {
            return $content;
        }

        // Hashtag links keep the feed's current filters, like the sidebar's.
        $links = new BitStream_Feed_Sidebar(BitStream_Feed_Query::current_filters(), BitStream_Shortcodes::get_feed_page_url());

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
     * Hidden taxonomy: no admin screens, URLs, REST fields or feeds of its own (the feed's
     * ?bitstream_hashtag= filter is the hashtag's page).
     */
    public static function register_taxonomy()
    {
        register_taxonomy(self::TAXONOMY, 'bit', [
            'label'              => __('Hashtags', 'bitstream'),
            'public'             => false,
            'publicly_queryable' => false,
            'show_ui'            => false,
            'show_in_menu'       => false,
            'show_in_nav_menus'  => false,
            'show_in_rest'       => false,
            'show_tagcloud'      => false,
            'show_admin_column'  => false,
            'hierarchical'       => false,
            'query_var'          => false,
            'rewrite'            => false,
        ]);
    }

    /**
     * Whether hashtags are read from the taxonomy. False only while a site upgrading from an
     * older version is still being indexed: the old `_bitstream_hashtag` meta is read meanwhile.
     */
    public static function terms_ready()
    {
        return version_compare((string) get_option('bitstream_hashtags_indexed', '0'), self::TERMS_SINCE, '>=');
    }

    /**
     * The hashtag term for a tag (created on first use), matched by slug: #Café, #cafe and #CAFE
     * are one term, named as first written.
     *
     * @return int Term ID, 0 if the tag has no usable slug.
     */
    private static function term_id($tag)
    {
        $slug = sanitize_title($tag);
        if ($slug === '') {
            return 0;
        }
        $term = get_term_by('slug', $slug, self::TAXONOMY);
        if ($term) {
            return (int) $term->term_id;
        }
        $created = wp_insert_term($tag, self::TAXONOMY, ['slug' => $slug]);
        if (is_wp_error($created)) {
            return (int) $created->get_error_data('term_exists');
        }
        return (int) $created['term_id'];
    }

    /**
     * Store the hashtags of a bit's content as its terms.
     */
    private static function index_hashtags($post_id, $content)
    {
        $term_ids = [];
        if (preg_match_all(self::HASHTAG_PATTERN, wp_strip_all_tags((string) $content), $m)) {
            foreach (array_unique($m[1]) as $tag) {
                $term_id = self::term_id($tag);
                if ($term_id > 0) {
                    $term_ids[] = $term_id;
                }
            }
        }
        wp_set_object_terms((int) $post_id, array_values(array_unique($term_ids)), self::TAXONOMY);

        // While an upgrading site is still being indexed, the feed reads the old meta: keep it current.
        if (!self::terms_ready()) {
            delete_post_meta((int) $post_id, '_bitstream_hashtag');
            foreach (array_unique($m[1] ?? []) as $tag) {
                add_post_meta((int) $post_id, '_bitstream_hashtag', $tag);
            }
        }
    }

    /**
     * A bit's hashtags, as written in the bit that introduced each tag.
     *
     * @return string[]
     */
    public static function post_tags($post_id)
    {
        if (!self::terms_ready()) {
            return array_values(array_unique(array_map('strval', (array) get_post_meta((int) $post_id, '_bitstream_hashtag'))));
        }
        $names = wp_get_object_terms((int) $post_id, self::TAXONOMY, ['fields' => 'names']);
        return is_wp_error($names) ? [] : array_values($names);
    }

    /**
     * `tax_query` (or, while indexing, `meta_query`) clause for bits with this hashtag.
     *
     * @return array ['tax_query' => clause] or ['meta_query' => clause].
     */
    public static function query_clause($tag)
    {
        if (!self::terms_ready()) {
            return ['meta_query' => ['key' => '_bitstream_hashtag', 'value' => $tag, 'compare' => '=']];
        }
        return ['tax_query' => ['taxonomy' => self::TAXONOMY, 'field' => 'slug', 'terms' => sanitize_title($tag)]];
    }

    /**
     * On `init`: when the stored index is older than HASHTAG_INDEX_VERSION, index the bits in the
     * background (never during a visitor's page view). A site without bits is ready at once.
     */
    public static function maybe_schedule_index()
    {
        if (get_option('bitstream_hashtags_indexed') === self::HASHTAG_INDEX_VERSION || wp_next_scheduled(self::INDEX_HOOK)) {
            return;
        }
        $statuses = array_values(get_post_stati());
        if (!get_posts(['post_type' => 'bit', 'post_status' => $statuses, 'posts_per_page' => 1, 'fields' => 'ids'])) {
            update_option('bitstream_hashtags_indexed', self::HASHTAG_INDEX_VERSION);
            return;
        }
        wp_schedule_single_event(time(), self::INDEX_HOOK);
    }

    /**
     * Background job: indexes the next BATCH bits (after the ID saved in
     * `bitstream_hashtags_index_cursor`), then schedules itself again until every bit is done.
     * At the end the old `_bitstream_hashtag` meta is removed and the counts are rebuilt.
     */
    public static function index_batch()
    {
        $cursor = (int) get_option('bitstream_hashtags_index_cursor', 0);
        $ids = array_filter(get_posts([
            'post_type'      => 'bit',
            'post_status'    => array_values(array_diff(get_post_stati(), ['auto-draft'])),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ]), static function ($id) use ($cursor) {
            return $id > $cursor;
        });
        $ids = array_slice($ids, 0, self::BATCH);
        _prime_post_caches($ids, false, false);
        foreach ($ids as $id) {
            self::index_hashtags((int) $id, get_post_field('post_content', $id));
            $cursor = (int) $id;
        }

        if (count($ids) === self::BATCH) {
            update_option('bitstream_hashtags_index_cursor', $cursor, false);
            wp_schedule_single_event(time(), self::INDEX_HOOK);
            return;
        }

        delete_option('bitstream_hashtags_index_cursor');
        delete_post_meta_by_key('_bitstream_hashtag');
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

        global $wpdb;
        if (self::terms_ready()) {
            $results = $wpdb->get_results($wpdb->prepare(
                "SELECT t.name AS tag, COUNT(DISTINCT p.ID) AS count
                 FROM {$wpdb->terms} t
                 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
                 JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 JOIN {$wpdb->posts} p ON p.ID = tr.object_id
                 WHERE p.post_type = 'bit'
                   AND p.post_status = 'publish'
                   AND p.post_password = ''
                 GROUP BY t.term_id, t.name
                 ORDER BY count DESC",
                self::TAXONOMY
            ));
        } else {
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
        }

        $result = [];
        foreach ((array) $results as $row) {
            $result[$row->tag] = intval($row->count);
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
