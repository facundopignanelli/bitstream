<?php
/**
 * BitStream Post Type Handler
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Post_Type
{

    public function __construct()
    {
        add_action('init', [$this, 'register_post_type']);
        add_action('save_post', [$this, 'auto_generate_title']);
        add_filter('wp_insert_post_data', [$this, 'enable_comments'], 10, 2);

        // Bit searches also match ReBit metadata and moods
        add_filter('posts_search', [$this, 'search_posts'], 10, 2);

        // Pages placed under the feed's address (e.g. /bitstream/settings/) win over bit URLs
        add_filter('request', [$this, 'resolve_child_pages']);
    }

    /**
     * Determine whether a query is a Bit search query.
     */
    private function is_bit_search_query($query)
    {
        if (!$query->is_search()) {
            return false;
        }

        $post_type = $query->get('post_type');
        return $post_type === 'bit' || (is_array($post_type) && in_array('bit', $post_type, true));
    }

    /**
     * Meta fields a Bit search also looks in.
     */
    const SEARCH_META_KEYS = ['_bitstream_og_title', '_bitstream_og_desc', 'bitstream_rebit_url', '_bitstream_mood_emotion', '_bitstream_mood_emoji'];

    /**
     * Builds the WHERE clause of a Bit search. Every term must match (like core search) in the
     * title, excerpt, content or one of the ReBit/mood meta fields, each term on its own, so
     * "word1 word2" may match across fields. Terms starting with "-" are excluded.
     * Password-protected bits are only found by people who can edit them.
     */
    public function search_posts($search, $query)
    {
        if (!$this->is_bit_search_query($query)) {
            return $search;
        }

        global $wpdb;

        $search_terms = $query->get('search_terms');
        if (empty($search_terms)) {
            $raw_term = (string) $query->get('s');
            if ($raw_term !== '') {
                $search_terms = [$raw_term];
            }
        }

        if (empty($search_terms) || !is_array($search_terms)) {
            return $search;
        }

        $wildcard = $query->get('exact') ? '' : '%';
        $exclusion_prefix = apply_filters('wp_query_search_exclusion_prefix', '-');

        $clauses = [];
        foreach ($search_terms as $term) {
            $term = (string) $term;
            $exclude = $exclusion_prefix && strlen($term) > 1 && strpos($term, $exclusion_prefix) === 0;
            if ($exclude) {
                $term = substr($term, strlen($exclusion_prefix));
            }
            if ($term === '') {
                continue;
            }

            $like = $wildcard . $wpdb->esc_like($term) . $wildcard;
            // Bit text is stored HTML-escaped ("R&amp;D"), so "R&D" is looked for in that form too.
            $like_html = $wildcard . $wpdb->esc_like(htmlspecialchars($term, ENT_NOQUOTES, 'UTF-8')) . $wildcard;
            $meta_match = $wpdb->prepare(
                "EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS bitstream_sm WHERE bitstream_sm.post_id = {$wpdb->posts}.ID AND bitstream_sm.meta_key IN (" . implode(',', array_fill(0, count(self::SEARCH_META_KEYS), '%s')) . ") AND bitstream_sm.meta_value LIKE %s)",
                array_merge(self::SEARCH_META_KEYS, [$like])
            );

            // Prepared separately and joined: a prepared string must not be prepared again.
            if ($exclude) {
                $clauses[] = '(' . $wpdb->prepare(
                    "{$wpdb->posts}.post_title NOT LIKE %s AND {$wpdb->posts}.post_excerpt NOT LIKE %s AND {$wpdb->posts}.post_content NOT LIKE %s AND {$wpdb->posts}.post_content NOT LIKE %s",
                    $like, $like, $like, $like_html
                ) . ' AND NOT ' . $meta_match . ')';
            } else {
                $clauses[] = '(' . $wpdb->prepare(
                    "{$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_excerpt LIKE %s OR {$wpdb->posts}.post_content LIKE %s OR {$wpdb->posts}.post_content LIKE %s",
                    $like, $like, $like, $like_html
                ) . ' OR ' . $meta_match . ')';
            }
        }

        if (empty($clauses)) {
            return $search;
        }

        $search = ' AND (' . implode(' AND ', $clauses) . ')';
        // Password-protected bits are left out (core leaves them out for logged-out visitors only):
        // their matching would tell anyone which locked bit contains a word. Users who can edit
        // them still find them, and everyone finds their own.
        $type = get_post_type_object('bit');
        $edit_others = ($type && !empty($type->cap->edit_others_posts)) ? $type->cap->edit_others_posts : 'edit_others_posts';
        if (!is_user_logged_in()) {
            $search .= " AND ({$wpdb->posts}.post_password = '')";
        } elseif (!current_user_can($edit_others)) {
            $search .= $wpdb->prepare(" AND ({$wpdb->posts}.post_password = '' OR {$wpdb->posts}.post_author = %d)", get_current_user_id());
        }

        return $search . ' ';
    }

    /**
     * Bits live at /bitstream/<slug>/, so WordPress reads any address under /bitstream/ as a bit
     * (or a bit's attachment) and child pages of the feed page, such as /bitstream/settings/,
     * returned 404. When no bit has that slug but a page exists at that path, show the page.
     *
     * @param array $query_vars Parsed query vars.
     * @return array
     */
    public function resolve_child_pages($query_vars)
    {
        if (empty($query_vars['bit']) && empty($query_vars['attachment'])) {
            return $query_vars;
        }
        if (!empty($query_vars['bit']) && get_page_by_path(sanitize_title($query_vars['bit']), OBJECT, 'bit')) {
            return $query_vars;
        }

        global $wp;
        $path = isset($wp->request) ? trim((string) $wp->request, '/') : '';
        if ($path === '' || strpos($path, '/') === false) {
            return $query_vars;
        }

        $page = get_page_by_path($path, OBJECT, 'page');
        if (!$page) {
            return $query_vars;
        }

        return ['pagename' => $path];
    }

    /**
     * Register the Bit custom post type
     */
    public function register_post_type()
    {
        $labels = [
            'name' => _x('Bits', 'Post Type General Name', 'bitstream'),
            'singular_name' => _x('Bit', 'Post Type Singular Name', 'bitstream'),
            'menu_name' => __('BitStream', 'bitstream'),
            'name_admin_bar' => __('Bit', 'bitstream'),
            'add_new_item' => __('Add New Bit', 'bitstream'),
            'edit_item' => __('Edit Bit', 'bitstream'),
            'new_item' => __('New Bit', 'bitstream'),
            'view_item' => __('View Bit', 'bitstream'),
            'all_items' => __('All Bits', 'bitstream'),
            'search_items' => __('Search Bits', 'bitstream'),
        ];

        $args = [
            'label' => __('Bit', 'bitstream'),
            'labels' => $labels,
            'supports' => ['editor', 'author', 'custom-fields', 'comments'],
            'public' => true,
            'show_in_menu' => true,
            'menu_position' => 5,
            'menu_icon' => 'dashicons-format-status',
            'has_archive' => false,
            'rewrite' => ['slug' => 'bitstream'],
            'show_in_rest' => true,
        ];

        register_post_type('bit', $args);
    }

    /**
     * Auto-generate "Bit #YYYY-MM-DD:NNN" titles when a bit is published or scheduled
     */
    public function auto_generate_title($post_id)
    {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $post = get_post($post_id);
        // Numbers are given when a bit is published or scheduled, so drafts and previews
        // never use up (and leave gaps in) a day's sequence.
        if (!$post || $post->post_type !== 'bit' || !in_array($post->post_status, ['publish', 'future', 'private'], true)) {
            return;
        }

        if (preg_match('/^Bit #\d{4}-\d{2}-\d{2}:\d{3,}$/', $post->post_title)) {
            return;
        }

        global $wpdb;

        $date_str = mysql2date('Y-m-d', $post->post_date, false);
        $lock = 'bitstream_title_' . $date_str;
        $locked = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock));

        try {
            // Next number = highest number already used that day + 1 (deleted bits never
            // cause a repeat). More than 999 a day simply grows to four digits.
            $titles = $wpdb->get_col($wpdb->prepare(
                "SELECT post_title FROM {$wpdb->posts} WHERE post_type = 'bit' AND ID <> %d AND post_title LIKE %s",
                $post_id,
                $wpdb->esc_like('Bit #' . $date_str . ':') . '%'
            ));
            $max = 0;
            foreach ($titles as $title) {
                if (preg_match('/:(\d+)$/', (string) $title, $m)) {
                    $max = max($max, (int) $m[1]);
                }
            }

            $count_str = str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);

            remove_action('save_post', [$this, 'auto_generate_title']);
            wp_update_post([
                'ID' => $post_id,
                'post_title' => 'Bit #' . $date_str . ':' . $count_str,
                'post_name' => 'bit-' . $date_str . '-' . $count_str,
            ]);
            add_action('save_post', [$this, 'auto_generate_title']);
        } finally {
            if ($locked) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    /**
     * Enable comments by default on new Bits (one created with comments closed keeps them closed)
     */
    public function enable_comments($data, $postarr)
    {
        if ($data['post_type'] === 'bit' && empty($postarr['ID']) && empty($postarr['comment_status'])) {
            $data['comment_status'] = 'open';
        }
        return $data;
    }
}
