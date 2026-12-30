<?php
/**
 * BitStream Shortcodes
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Shortcodes
{
    const DEFAULT_INTRO_TITLE = 'About BitStream';

    const DEFAULT_INTRO_TEXT = 'BitStream is a lightweight microblog where you can post Bits, share Rebits, and follow updates in one place.';

    /** @var string|null Address of the feed page, once looked up in this request. */
    private static $feed_page_url = null;

    /**
     * Resolve the frontend feed page URL
     */
    public static function get_feed_page_url($query_args = [])
    {
        if (self::$feed_page_url === null) {
            $cached_url = get_option('bitstream_feed_page_url', '');

            if (empty($cached_url) || get_option('bitstream_feed_page_id') === false) {
                // Only posts whose text mentions the shortcode are read, in one query.
                global $wpdb;
                $candidates = $wpdb->get_results(
                    "SELECT ID, post_content FROM {$wpdb->posts}
                     WHERE post_type IN ('page', 'post') AND post_status = 'publish'
                       AND post_content LIKE '%[bitstream%'
                     ORDER BY post_type = 'page' DESC, post_date DESC"
                ) ?: [];

                $holders = [];
                foreach ($candidates as $candidate) {
                    $content = (string) $candidate->post_content;
                    if (has_shortcode($content, 'bitstream') && strpos($content, 'mode="preview"') === false && strpos($content, "mode='preview'") === false) {
                        $holders[] = (int) $candidate->ID;
                    }
                }

                // The page in use stays the feed page while it holds the feed (or, with a page builder,
                // while no other page does): every BitStream address follows it, so another page or a
                // blog post with the feed must not move them.
                $current = (int) get_option('bitstream_feed_page_id', 0);
                $page_id = $holders[0] ?? 0;
                if (in_array($current, $holders, true) || (!$holders && $current && get_post_status($current) === 'publish')) {
                    $page_id = $current;
                }

                $cached_url = $page_id ? get_permalink($page_id) : '';
                if (empty($cached_url)) {
                    $cached_url = BitStream_Addresses::url();
                }
                // Saved found or not, so the search runs again only after a page or post changes
                // (clear_feed_page_url_cache()).
                update_option('bitstream_feed_page_id', $page_id);
                update_option('bitstream_feed_page_url', $cached_url);
            }
            self::$feed_page_url = $cached_url;
        }

        if (!empty($query_args)) {
            // add_query_arg() does not encode values: shared text with "&" or "#" would be cut.
            return add_query_arg(array_map('rawurlencode', array_map('strval', $query_args)), self::$feed_page_url);
        }

        return self::$feed_page_url;
    }

    /**
     * Remember the page that shows the feed when its own text has no shortcode to find (page
     * builders, synced patterns).
     */
    private static function learn_feed_page()
    {
        if (!is_singular(['page', 'post']) || !in_the_loop() || !is_main_query()) {
            return;
        }
        self::get_feed_page_url(); // looks for it first
        $page_id = (int) get_queried_object_id();
        if (get_option('bitstream_feed_page_id') || get_post_status($page_id) !== 'publish') {
            return;
        }
        update_option('bitstream_feed_page_id', $page_id);
        update_option('bitstream_feed_page_url', get_permalink($page_id));
        self::$feed_page_url = null;
    }

    public function __construct()
    {
        $this->register_shortcodes();
        add_action('wp_enqueue_scripts', [$this, 'enqueue_shortcode_assets']);
        add_filter('show_admin_bar', [__CLASS__, 'hide_mobile_admin_bar']);
        add_action('clean_post_cache', [__CLASS__, 'clear_feed_page_url_cache'], 10, 2);
        // The feed page's address also changes with these settings.
        foreach (['permalink_structure', 'home', 'show_on_front', 'page_on_front'] as $option) {
            add_action('update_option_' . $option, [__CLASS__, 'clear_feed_page_url_cache'], 10, 0);
        }
        add_action('template_redirect', [__CLASS__, 'send_frame_options_header']);
    }

    /**
     * BitStream pages hold signed-in actions (publish, delete, Settings → Reset everything), so
     * other sites must not show them in a frame (clickjacking). WordPress only sends this header
     * for wp-admin and the login page.
     */
    public static function send_frame_options_header()
    {
        if (is_user_logged_in() && !headers_sent() && self::is_bitstream_request()) {
            send_frame_options_header();
        }
    }

    /**
     * Hide the WordPress admin bar on mobile BitStream frontend screens.
     *
     * @param bool $show Whether to show the admin bar.
     * @return bool
     */
    public static function hide_mobile_admin_bar($show)
    {
        if (!$show || is_admin() || !wp_is_mobile()) {
            return $show;
        }

        if (is_singular('bit') || is_post_type_archive('bit')) {
            return false;
        }

        if (is_singular()) {
            $post = get_post();
            if ($post instanceof WP_Post) {
                $content = (string) $post->post_content;
                if (has_shortcode($content, 'bitstream') || has_shortcode($content, 'bitstream_settings')) {
                    return false;
                }
            }
        }

        return $show;
    }

    /**
     * Register the feed shortcode ([bitstream_settings] is registered by BitStream_Settings_Page).
     */
    public function register_shortcodes()
    {
        add_shortcode('bitstream', [$this, 'render_feed']);
    }

    /**
     * Whether the current front-end request is a BitStream page: a single bit, the bit archive,
     * a page whose content holds a BitStream shortcode, or the feed's own address and those below it.
     * Filter `bitstream_is_bitstream_request` to load the assets elsewhere (e.g. a shortcode in
     * a theme template or widget is also handled when it renders).
     *
     * @return bool
     */
    public static function is_bitstream_request()
    {
        $is_bitstream = false;

        if (is_singular('bit') || is_post_type_archive('bit')) {
            $is_bitstream = true;
        } elseif (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post) {
                $content = (string) $post->post_content;
                $is_bitstream = has_shortcode($content, 'bitstream') || has_shortcode($content, 'bitstream_settings');
            }
        }

        // The feed's own address counts even when a page builder or template prints the feed there.
        if (!$is_bitstream) {
            $is_bitstream = BitStream_Addresses::is_own_request();
        }

        return (bool) apply_filters('bitstream_is_bitstream_request', $is_bitstream);
    }

    /**
     * Enqueue assets required by shortcodes
     */
    public function enqueue_shortcode_assets()
    {
        if (is_admin() || !self::is_bitstream_request()) {
            return;
        }
        // In browsers without the newest emoji, WordPress's emoji script swaps emoji for images while
        // you type, which moves the cursor in the composer. BitStream draws emoji with its own font.
        // Before WordPress 6.2 the script also replaces emoji marked to be left alone.
        if (BitStream_Plugin::is_writer() || version_compare(get_bloginfo('version'), '6.2', '<')) {
            remove_action('wp_head', 'print_emoji_detection_script', 7);
        }

        wp_enqueue_style('bitstream-css');
        wp_enqueue_script('bitstream-js');
        wp_enqueue_script('comment-reply');

        if (is_user_logged_in() && current_user_can('edit_posts')) {
            // Tag media-modal uploads made on BitStream pages as BitStream uploads.
            add_filter('plupload_default_params', function ($params) {
                $params['bitstream_upload'] = '1';
                return $params;
            });
            wp_enqueue_media();
        }
    }

    /**
     * Fallback for shortcodes rendered outside a detected BitStream page (widgets, theme
     * templates): enqueue the assets late; WordPress prints them in the footer.
     */
    public function ensure_assets_enqueued()
    {
        if (is_admin() || wp_script_is('bitstream-js', 'enqueued')) {
            return;
        }
        add_filter('bitstream_is_bitstream_request', '__return_true');
        $this->enqueue_shortcode_assets();
        remove_filter('bitstream_is_bitstream_request', '__return_true');
    }

    /**
     * Render the main BitStream feed
     */
    public function render_feed($atts)
    {
        $this->ensure_assets_enqueued();
        $atts = shortcode_atts([
            'posts_per_page' => 10,
            'paged' => get_query_var('paged') ?: 1,
            'limit' => '', // Preview mode: maximum number of posts to render
            'exact_limit' => '', // Preview mode: display exactly this many posts
            'infinite_scroll' => 'false', // Enable infinite scroll instead of load more button
            'show_load_more' => 'true', // Control whether to show load more button
            'mode' => '' // 'preview' = compact grid without sidebars/filters
        ], $atts);

        // Preview mode: render a minimal grid of the latest N bits
        if ($atts['mode'] === 'preview') {
            return $this->render_feed_preview($atts);
        }

        self::learn_feed_page();

        $filters = BitStream_Feed_Query::read_filters($_GET, 'bitstream_');
        BitStream_Feed_Query::use_filters($filters);
        $selected_type = $filters['type'];
        $selected_emotion = $filters['emotion'];
        $selected_month = $filters['month'];
        $selected_search = $filters['search'];
        $selected_hashtag = $filters['hashtag'];

        $intro_title = get_option('bitstream_feed_intro_title', self::DEFAULT_INTRO_TITLE);
        $intro_text = get_option('bitstream_feed_intro_text', self::DEFAULT_INTRO_TEXT);

        // If limit is set, override posts_per_page and disable pagination
        $posts_per_page = !empty($atts['limit']) ? intval($atts['limit']) : intval($atts['posts_per_page']);
        $paged = !empty($atts['limit']) ? 1 : intval($atts['paged']);

        $highlight_id = isset($_GET['highlight_bit']) ? intval($_GET['highlight_bit']) : 0;
        $query_args = BitStream_Feed_Query::build_args($filters, $posts_per_page, $paged, $highlight_id);

        $q = new WP_Query($query_args);

        $max = $q->max_num_pages;
        $infinite_scroll = ($atts['infinite_scroll'] === 'true' || $atts['infinite_scroll'] === '1');
        $show_load_more = ($atts['show_load_more'] === 'true' || $atts['show_load_more'] === '1');
        $has_limit = !empty($atts['limit']);

        $archive_rows = self::monthly_counts();

        $base_filter_url = remove_query_arg([
            'bitstream_type',
            'bitstream_month',
            'bitstream_search',
            'bitstream_hashtag',
            'bitstream_emotion',
            'paged',
            'composer_tab',
            'show_drafts',
            'show_scheduled',
            'show_settings',
            'focus_composer',
            'quote_post_id',
            'highlight_bit',
            'highlight_scheduled',
            'open_comments',
            'share_target',
            'shared_id'
        ]);
        $sidebar = new BitStream_Feed_Sidebar($filters, $base_filter_url);

        ob_start();
        $current_page = intval($paged);
        $feed_classes = 'bitstream-feed';
        if ($infinite_scroll) {
            $feed_classes .= ' bitstream-infinite-scroll';
        }

        $has_active_filters = ($selected_type !== 'all') || !empty($selected_month) || !empty($selected_search) || !empty($selected_hashtag) || !empty($selected_emotion) || ($highlight_id > 0);
        $selected_month_label = '';
        if (!empty($selected_month)) {
            [$selected_year, $selected_month_num] = explode('-', $selected_month);
            $selected_month_label = date_i18n('F Y', mktime(0, 0, 0, intval($selected_month_num), 1, intval($selected_year)));
        }

        BitStream_Theme_Compat::print_layout_start();

        $has_push_button = BitStream_Feed_Widgets::push_public_key() !== '';

        echo '<div class="bitstream-feed-sidebar-column" id="bitstream-sidebar-start">';

        $hide_intro = (get_option('bitstream_hide_intro_for_logged_in', '0') === '1') && is_user_logged_in();
        if (!$hide_intro) {
            echo '<aside class="bitstream-feed-sidebar bitstream-feed-sidebar-intro">';
            echo '<div class="bitstream-intro-box">';
            echo '<h3 class="bitstream-feed-sidebar-title">' . esc_html($intro_title) . '</h3>';
            echo '<p class="bitstream-intro-text">' . nl2br(esc_html($intro_text)) . '</p>';
            echo '</div>';
            echo '</aside>';
        }

        echo '<div class="bitstream-feed-sidebar-left">';

        // Hashtag counts needed for sidebar and search screen
        $hashtag_counts = BitStream_Hashtags::get_hashtag_counts();
        $emotion_counts = BitStream_Moods::get_emotion_counts();


        echo '<div class="bitstream-feed-sidebar-tabs">';

        // Search Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-search" data-panel-id="search">';
        echo '<div class="bitstream-feed-sidebar">';
        $sidebar->search_form();
        echo '</div>';
        echo '</div>';

        // RSS Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-rss mobile-rss-panel hide-on-desktop" data-panel-id="rss">';
        echo '<div class="bitstream-feed-sidebar">';
        BitStream_Feed_Widgets::print_push_subscription_button();
        BitStream_Feed_Widgets::print_public_rss_links();
        echo '</div>';
        echo '</div>';

        // Filters Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-filters hide-on-desktop" data-panel-id="filters">';
        echo '<div class="bitstream-feed-sidebar">';
        $sidebar->archive_list($archive_rows);
        echo '</div>';

        echo '<div class="bitstream-feed-sidebar bitstream-feed-sidebar-types">';
        $sidebar->type_links();
        echo '</div>';
        echo '</div>'; // End filters panel

        // Hashtags Panel
        if (!empty($hashtag_counts)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-hashtags" data-panel-id="hashtags">';
            echo '<div class="bitstream-feed-sidebar bitstream-hashtag-list">';
            $sidebar->hashtag_links($hashtag_counts);
            echo '</div>';
            echo '</div>';
        }

        // Emotions Panel
        if (!empty($emotion_counts)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-emotions" data-panel-id="emotions">';
            echo '<div class="bitstream-feed-sidebar bitstream-emotion-list">';
            $sidebar->emotion_links($emotion_counts);
            echo '</div>';
            echo '</div>';
        }

        echo '</div>'; // End tabs
        echo '</div>'; // End sidebar left

        echo '</div>';

        echo '<main class="bitstream-feed-main">';

        if (is_user_logged_in() && current_user_can('edit_posts')) {
            echo '<div class="bitstream-composer-container">';
            BitStream_Composer_Form::print_composer_form();
            echo '</div>';
        }

        if ($has_active_filters) {
            echo '<div class="bitstream-active-filters" aria-label="Active filters">';
            if ($highlight_id > 0) {
                $remove_url = $sidebar->url();
                echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip bitstream-filter-chip-back" title="Go back to timeline"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Go back</a>';
            } else {
                if ($selected_type !== 'all') {
                    if ($selected_type === 'rebits') {
                        $type_label = 'Rebits';
                    } elseif ($selected_type === 'emotions') {
                        $type_label = 'Emotions';
                    } else {
                        $type_label = 'Bits';
                    }
                    $remove_url = $sidebar->url(['type' => 'all']);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">' . esc_html($type_label) . ' <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>';
                }
                if (!empty($selected_month_label)) {
                    $remove_url = $sidebar->url(['month' => '']);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">' . esc_html($selected_month_label) . ' <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>';
                }
                if (!empty($selected_search)) {
                    $remove_url = $sidebar->url(['search' => '']);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">Search: ' . esc_html($selected_search) . ' <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>';
                }
                if (!empty($selected_hashtag)) {
                    $remove_url = $sidebar->url(['hashtag' => '']);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">#' . esc_html($selected_hashtag) . ' <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>';
                }
                if (!empty($selected_emotion)) {
                    $remove_url = $sidebar->url(['emotion' => '']);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">Emotion: ' . esc_html($selected_emotion) . ' <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>';
                }
                echo '<a class="bitstream-filter-chip bitstream-filter-chip-clear" href="' . esc_url($base_filter_url) . '">Clear all</a>';
            }
            echo '</div>';
        }

        if ($q->have_posts()) {
            BitStream_Content_Display::prime_cards($q->posts);
            echo '<div class="' . esc_attr($feed_classes) . '" data-page="' . esc_attr($current_page) . '" data-max-page="' . esc_attr($max) . '" data-per-page="' . esc_attr($posts_per_page) . '" data-infinite-scroll="' . ($infinite_scroll ? 'true' : 'false') . '" data-filter-type="' . esc_attr($selected_type) . '" data-filter-month="' . esc_attr($selected_month) . '" data-filter-search="' . esc_attr($selected_search) . '" data-filter-hashtag="' . esc_attr($selected_hashtag) . '" data-filter-emotion="' . esc_attr($selected_emotion) . '" data-highlight-bit="' . esc_attr($highlight_id) . '">';
            while ($q->have_posts()) {
                $q->the_post();
                BitStream_Content_Display::print_card(get_the_ID());
            }
            echo '</div>';

            if ($max > 1 && !$has_limit && $show_load_more && !$infinite_scroll) {
                echo '<button id="bitstream-load-more" class="bitstream-load-more">Load More</button>';
            }

            if ($infinite_scroll && $max > 1 && !$has_limit) {
                echo '<div class="bitstream-scroll-trigger"></div>';
            }
        } else {
            echo '<div class="' . esc_attr($feed_classes) . '">';
            BitStream_Feed_Widgets::render_empty_feed('No Bits found for this filter.');
            echo '</div>';
        }
        echo '</main>';

        echo '<div class="bitstream-feed-sidebar-right" id="bitstream-sidebar-end">';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        $sidebar->type_links();
        echo '</div>';
        echo '</aside>';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        $sidebar->archive_list($archive_rows);
        echo '</div>';
        echo '</aside>';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        BitStream_Feed_Widgets::print_push_subscription_button();
        BitStream_Feed_Widgets::print_public_rss_links();
        if (current_user_can('manage_options')) {
            echo '<a class="bitstream-filter-link bitstream-quick-action-link bitstream-settings-link" href="#" data-composer-modal-trigger="settings">';
            echo '<i class="fa-solid fa-gear" aria-hidden="true"></i>';
            echo '<span>Settings</span>';
            echo '</a>';
        }
        echo '</div>';
        echo '</aside>';

        // Desktop: visitor light/dark switch (same control as the mobile More sheet).
        if (BitStream_Colors::visitors_can_choose()) {
            echo '<aside class="hide-on-mobile">';
            echo '<div class="bitstream-feed-sidebar bitstream-appearance-panel">';
            echo '<p class="bitstream-appearance-panel-title" id="bs-sidebar-appearance-title">Appearance</p>';
            BitStream_Colors::print_visitor_toggle('bs-sidebar-appearance-title');
            echo '</div>';
            echo '</aside>';
        }

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        BitStream_Feed_Widgets::print_about_box();
        echo '</div>';
        echo '</aside>';

        echo '</div>'; // End sidebar right
        echo '</div>'; // End feed layout

        BitStream_Feed_Mobile::render($sidebar, $base_filter_url, $has_active_filters, $highlight_id, $archive_rows, $hashtag_counts, $emotion_counts, $has_push_button);

        wp_reset_postdata();
        return ob_get_clean();
    }

    /**
     * Bits published per month (the 18 latest months with bits), for the date filter. Kept in the
     * object cache until any post changes.
     *
     * @return object[] Rows with y, m, c (year, month, count).
     */
    private static function monthly_counts()
    {
        global $wpdb;

        $key = 'monthly_counts:' . wp_cache_get_last_changed('posts');
        $rows = wp_cache_get($key, 'bitstream');
        if (!is_array($rows)) {
            $rows = $wpdb->get_results(
                "SELECT YEAR(post_date) AS y, MONTH(post_date) AS m, COUNT(ID) AS c
                 FROM {$wpdb->posts}
                 WHERE post_type = 'bit' AND post_status = 'publish'
                 GROUP BY y, m
                 ORDER BY y DESC, m DESC
                 LIMIT 18"
            ) ?: [];
            wp_cache_set($key, $rows, 'bitstream', DAY_IN_SECONDS);
        }
        return $rows;
    }

    /**
     * Render a compact preview grid of the latest N bits.
     * Used via [bitstream mode="preview" limit="6"] or [bitstream mode="preview" exact_limit="6"].
     * No sidebars, filters, search, or pagination are rendered.
     */
    private function render_feed_preview($atts)
    {
        $exact_limit = !empty($atts['exact_limit']) ? absint($atts['exact_limit']) : 0;
        $has_exact_limit = $exact_limit > 0;
        $cap_limit = (!$has_exact_limit && !empty($atts['limit'])) ? absint($atts['limit']) : 0;
        $batch_size = $has_exact_limit ? $exact_limit : ($cap_limit > 0 ? min(10, $cap_limit) : 10);

        $q = new WP_Query([
            'post_type' => 'bit',
            'post_status' => 'publish',
            'posts_per_page' => $batch_size,
            'paged' => 1,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        ob_start();
        echo '<div class="bitstream-preview-grid" data-preview-auto-fill="' . ($has_exact_limit ? 'false' : 'true') . '" data-preview-page="1" data-preview-max-page="' . esc_attr($q->max_num_pages) . '" data-preview-loaded-count="' . esc_attr($q->post_count) . '" data-preview-max-posts="' . esc_attr($cap_limit) . '">';

        if ($q->have_posts()) {
            BitStream_Content_Display::prime_cards($q->posts);
            while ($q->have_posts()) {
                $q->the_post();
                BitStream_Content_Display::print_card(get_the_ID(), false, ['comment_action' => 'link', 'is_preview' => true]);
            }
        } else {
            BitStream_Feed_Widgets::render_empty_feed('No Bits found.');
        }

        echo '</div>';
        wp_reset_postdata();
        return ob_get_clean();
    }

    /**
     * Clear the feed page URL cache.
     */
    public static function clear_feed_page_url_cache($post_id = 0, $post = null)
    {
        // Only pages and posts can hold the feed; saving a bit or uploading media does not
        // move it (finding the feed again reads every page and post on the site).
        $type = $post instanceof WP_Post ? $post->post_type : get_post_type($post_id);
        if ($post_id && !in_array($type, ['page', 'post'], true)) {
            return;
        }
        self::$feed_page_url = null;
        delete_option('bitstream_feed_page_url');
    }
}
