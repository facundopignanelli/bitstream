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

    /**
     * Resolve the frontend feed page URL
     */
    public static function get_feed_page_url($query_args = [])
    {
        static $cached_url = null;

        if ($cached_url === null) {
            $cached_url = get_option('bitstream_feed_page_url', '');

            if (empty($cached_url)) {
                $candidates = get_posts([
                    'post_type' => ['page', 'post'],
                    'post_status' => 'publish',
                    'posts_per_page' => -1,
                    'fields' => 'ids',
                    'no_found_rows' => true,
                ]);

                foreach ($candidates as $candidate_id) {
                    $content = get_post_field('post_content', $candidate_id);
                    if ($content && has_shortcode($content, 'bitstream')) {
                        if (strpos($content, 'mode="preview"') !== false || strpos($content, "mode='preview'") !== false) {
                            continue;
                        }
                        $cached_url = get_permalink($candidate_id);
                        break;
                    }
                }

                if (empty($cached_url)) {
                    $cached_url = home_url('/bitstream/');
                } else {
                    update_option('bitstream_feed_page_url', $cached_url);
                }
            }
        }

        if (!empty($query_args)) {
            // add_query_arg() does not encode values: shared text with "&" or "#" would be cut.
            return add_query_arg(array_map('rawurlencode', array_map('strval', $query_args)), $cached_url);
        }

        return $cached_url;
    }

    public function __construct()
    {
        $this->register_shortcodes();
        add_action('wp_enqueue_scripts', [$this, 'enqueue_shortcode_assets']);
        add_filter('show_admin_bar', [__CLASS__, 'hide_mobile_admin_bar']);
        add_action('clean_post_cache', [__CLASS__, 'clear_feed_page_url_cache'], 10, 2);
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
     * a page whose content holds a BitStream shortcode, or a URL under the BitStream path.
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

        if (!$is_bitstream && isset($_SERVER['REQUEST_URI'])) {
            $path = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH);
            $base = (string) wp_parse_url(home_url('/bitstream/'), PHP_URL_PATH);
            $is_bitstream = $base !== '' && strpos(trailingslashit($path), $base) === 0;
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

        $filters = BitStream_Feed_Query::read_filters($_GET, 'bitstream_');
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

        global $wpdb;
        $posts_table = (string) $wpdb->posts;
        $archive_rows = $wpdb->get_results(
            "SELECT YEAR(post_date) AS y, MONTH(post_date) AS m, COUNT(ID) AS c
             FROM {$posts_table}
             WHERE post_type = 'bit' AND post_status = 'publish'
             GROUP BY YEAR(post_date), MONTH(post_date)
             ORDER BY post_date DESC
             LIMIT 18"
        ) ?: [];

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

        echo '<div class="bitstream-feed-layout">';

        $desktop_composer = BitStream_Composer_Form::render_composer_form();
        $desktop_rss_links = BitStream_Feed_Widgets::render_public_rss_links();
        $desktop_push_button = BitStream_Feed_Widgets::render_public_push_subscription_button();
        $desktop_about_box = BitStream_Feed_Widgets::render_about_box();

        echo '<div class="bitstream-feed-sidebar-column">';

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
        $hashtag_counts = BitStream_Content_Display::get_hashtag_counts();
        $emotion_counts = BitStream_Content_Display::get_emotion_counts();


        echo '<div class="bitstream-feed-sidebar-tabs">';

        // Search Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-search" data-panel-id="search">';
        echo '<div class="bitstream-feed-sidebar">';
        echo $sidebar->search_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in BitStream_Feed_Sidebar
        echo '</div>';
        echo '</div>';

        // RSS Panel
        if (!empty($desktop_rss_links) || !empty($desktop_push_button)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-rss mobile-rss-panel hide-on-desktop" data-panel-id="rss">';
            echo '<div class="bitstream-feed-sidebar">';
            if (!empty($desktop_push_button)) {
                echo $desktop_push_button;
            }
            if (!empty($desktop_rss_links)) {
                echo $desktop_rss_links;
            }
            echo '</div>';
            echo '</div>';
        }

        // Filters Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-filters hide-on-desktop" data-panel-id="filters">';
        echo '<div class="bitstream-feed-sidebar">';
        echo $sidebar->archive_list($archive_rows); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';

        echo '<div class="bitstream-feed-sidebar bitstream-feed-sidebar-types">';
        echo $sidebar->type_links(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        echo '</div>'; // End filters panel

        // Hashtags Panel
        if (!empty($hashtag_counts)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-hashtags" data-panel-id="hashtags">';
            echo '<div class="bitstream-feed-sidebar bitstream-hashtag-list">';
            echo $sidebar->hashtag_links($hashtag_counts); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
            echo '</div>';
        }

        // Emotions Panel
        if (!empty($emotion_counts)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-emotions" data-panel-id="emotions">';
            echo '<div class="bitstream-feed-sidebar bitstream-emotion-list">';
            echo $sidebar->emotion_links($emotion_counts); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
            echo '</div>';
        }

        echo '</div>'; // End tabs
        echo '</div>'; // End sidebar left

        echo '</div>';

        echo '<main class="bitstream-feed-main">';

        if (!empty($desktop_composer)) {
            echo '<div class="bitstream-composer-container">';
            echo $desktop_composer;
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
            echo '<div class="' . $feed_classes . '" data-page="' . $current_page . '" data-max-page="' . $max . '" data-per-page="' . esc_attr($posts_per_page) . '" data-infinite-scroll="' . ($infinite_scroll ? 'true' : 'false') . '" data-filter-type="' . esc_attr($selected_type) . '" data-filter-month="' . esc_attr($selected_month) . '" data-filter-search="' . esc_attr($selected_search) . '" data-filter-hashtag="' . esc_attr($selected_hashtag) . '" data-filter-emotion="' . esc_attr($selected_emotion) . '" data-highlight-bit="' . esc_attr($highlight_id) . '">';
            while ($q->have_posts()) {
                $q->the_post();
                echo BitStream_Content_Display::render_card(get_the_ID());
            }
            echo '</div>';

            if ($max > 1 && !$has_limit && $show_load_more && !$infinite_scroll) {
                echo '<button id="bitstream-load-more" class="bitstream-load-more">Load More</button>';
            }

            if ($infinite_scroll && $max > 1 && !$has_limit) {
                echo '<div class="bitstream-scroll-trigger"></div>';
            }
        } else {
            echo '<div class="' . $feed_classes . '">';
            BitStream_Feed_Widgets::render_empty_feed('No Bits found for this filter.');
            echo '</div>';
        }
        echo '</main>';

        echo '<div class="bitstream-feed-sidebar-right">';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        echo $sidebar->type_links(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        echo '</aside>';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        echo $sidebar->archive_list($archive_rows); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        echo '</aside>';

        if (!empty($desktop_rss_links) || !empty($desktop_push_button) || current_user_can('manage_options')) {
            echo '<aside class="hide-on-mobile">';
            echo '<div class="bitstream-feed-sidebar">';
            if (!empty($desktop_push_button)) {
                echo $desktop_push_button;
            }
            if (!empty($desktop_rss_links)) {
                echo $desktop_rss_links;
            }
            if (current_user_can('manage_options')) {
                echo '<a class="bitstream-filter-link bitstream-quick-action-link bitstream-settings-link" href="#" data-composer-modal-trigger="settings">';
                echo '<i class="fa-solid fa-gear" aria-hidden="true"></i>';
                echo '<span>Settings</span>';
                echo '</a>';
            }
            echo '</div>';
            echo '</aside>';
        }

        // Desktop: visitor light/dark switch (same control as the mobile More sheet).
        $bs_desktop_toggle = BitStream_Colors::visitor_toggle_html('bs-sidebar-appearance-title');
        if ($bs_desktop_toggle !== '') {
            echo '<aside class="hide-on-mobile">';
            echo '<div class="bitstream-feed-sidebar bitstream-appearance-panel">';
            echo '<p class="bitstream-appearance-panel-title" id="bs-sidebar-appearance-title">Appearance</p>';
            echo $bs_desktop_toggle; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in visitor_toggle_html()
            echo '</div>';
            echo '</aside>';
        }

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        echo $desktop_about_box;
        echo '</div>';
        echo '</aside>';

        echo '</div>'; // End sidebar right
        echo '</div>'; // End feed layout

        $filters_active = $has_active_filters ? '1' : '0';
        $nav_classes = 'bitstream-bottom-nav';

        $home_icon = ($highlight_id > 0) ? 'fa-arrow-left' : 'fa-house';
        $home_label = ($highlight_id > 0) ? 'Go back to timeline' : 'Home';
        $home_text = ($highlight_id > 0) ? 'Back' : 'Home';
        $home_title = ($highlight_id > 0) ? ' title="Go back to timeline"' : '';

        echo '<nav class="' . esc_attr($nav_classes) . '" role="navigation" aria-label="Main navigation" data-filters-active="' . esc_attr($filters_active) . '">';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-home" data-feed-url="' . esc_url($base_filter_url) . '" aria-label="' . esc_attr($home_label) . '"' . $home_title . '>';
        echo '<i class="fa-solid ' . esc_attr($home_icon) . '" aria-hidden="true"></i><span>' . esc_html($home_text) . '</span></button>';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-search" aria-label="Search &amp; Filter">';
        echo '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span>Search</span></button>';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-more" aria-label="More options">';
        echo '<i class="fa-solid fa-ellipsis" aria-hidden="true"></i><span>More</span></button>';
        echo '</nav>';

        // Search Screen (mobile only)
        echo '<div class="bitstream-mobile-screen" id="bs-search-screen" hidden>';
        echo '<div class="bitstream-mobile-screen-header">';
        echo '<h2>Search &amp; Filter</h2>';
        echo '<button class="bitstream-mobile-screen-close" id="bs-search-screen-close" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        echo '</div>';
        echo '<div class="bitstream-mobile-screen-body">';

        // Search form
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Search</p>';
        echo $sidebar->search_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in BitStream_Feed_Sidebar
        echo '</div>';

        // Content type filter
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Content type</p>';
        echo '<div class="bitstream-feed-sidebar">';
        echo $sidebar->type_links(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        echo '</div>';

        // Date / archive filter
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Date</p>';
        echo '<div class="bitstream-feed-sidebar">';
        echo $sidebar->archive_list($archive_rows, 'open'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div></div>';

        // Hashtags
        if (!empty($hashtag_counts)) {
            echo '<div class="bs-search-section">';
            echo '<p class="bs-search-section-title">Hashtags</p>';
            echo '<div class="bitstream-feed-sidebar bitstream-hashtag-list">';
            echo $sidebar->hashtag_links($hashtag_counts); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div></div>';
        }

        // Emotions
        if (!empty($emotion_counts)) {
            echo '<div class="bs-search-section">';
            echo '<p class="bs-search-section-title">Emotions</p>';
            echo '<div class="bitstream-feed-sidebar bitstream-emotion-list">';
            echo $sidebar->emotion_links($emotion_counts); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div></div>';
        }

        echo '</div></div>'; // End search screen body + screen

        // More Sheet (mobile only)
        echo '<div class="bitstream-bottom-sheet-backdrop" id="bs-more-backdrop" hidden></div>';
        echo '<div class="bitstream-bottom-sheet" id="bs-more-sheet" hidden role="dialog" aria-modal="true" aria-label="More options">';
        echo '<div class="bitstream-bottom-sheet-handle" aria-hidden="true"></div>';
        echo '<div class="bitstream-bottom-sheet-header">';
        echo '<h2>More</h2>';
        echo '<button class="bitstream-bottom-sheet-close" id="bs-more-sheet-close" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        echo '</div>';
        echo '<div class="bitstream-bottom-sheet-body">';

        if (!is_user_logged_in()) {
            echo '<a class="bs-more-row" href="' . esc_url(wp_login_url(get_permalink())) . '">';
            echo '<i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i><span>Log in</span>';
            echo '</a>';
        }

        if (!empty($desktop_push_button)) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title">Notifications</p>';
            echo $desktop_push_button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
        }

        if (!empty($desktop_rss_links)) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title">RSS Feeds</p>';
            echo $desktop_rss_links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
        }

        // Appearance: each visitor's own light/dark choice, saved on their device (hidden when the admin turned it off).
        $bs_mobile_toggle = BitStream_Colors::visitor_toggle_html('bs-more-appearance-title');
        if ($bs_mobile_toggle !== '') {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title" id="bs-more-appearance-title">Appearance</p>';
            echo $bs_mobile_toggle; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in visitor_toggle_html()
            echo '</div>';
        }

        echo '<div class="bs-more-section">';
        echo '<p class="bs-more-section-title">General</p>';


        if (current_user_can('manage_options')) {
            echo '<a class="bs-more-row" href="#" data-composer-modal-trigger="settings">';
            echo '<i class="fa-solid fa-gear" aria-hidden="true"></i><span>Settings</span>';
            echo '</a>';
        }

        echo '<a class="bs-more-row" href="#" id="bs-more-about-trigger">';
        echo '<i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>About</span>';
        echo '</a>';
        echo '</div>';

        echo '</div></div>'; // End more sheet body + sheet

        // About Modal (mobile only, standalone)
        echo '<div class="bitstream-composer-modal bitstream-composer-modal-about" id="bs-about-modal" hidden>';
        echo '<div class="bitstream-composer-modal-backdrop" id="bs-about-modal-close-backdrop"></div>';
        echo '<div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true" aria-label="About BitStream">';
        echo '<header class="bitstream-composer-modal-header">';
        echo '<h3>About BitStream</h3>';
        echo '<button type="button" class="bitstream-composer-modal-close" id="bs-about-modal-close-btn" aria-label="Close">';
        echo '<i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        echo '</header>';
        echo '<div class="bitstream-composer-modal-body bitstream-about-body">';
        echo BitStream_Feed_Widgets::render_about_box(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        echo '<footer class="bitstream-composer-modal-footer">';
        echo '<button type="button" class="bitstream-composer-modal-cancel" id="bs-about-modal-cancel-btn">Close</button>';
        echo '</footer>';
        echo '</div></div>';
        
        if (current_user_can('edit_posts')) {
            echo '<button type="button" class="bitstream-compose-fab hide-on-desktop" id="bs-compose-fab" aria-label="Compose">';
            echo '<i class="fa-solid fa-pen" aria-hidden="true"></i>';
            echo '</button>';
        }

        wp_reset_postdata();
        return ob_get_clean();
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
            while ($q->have_posts()) {
                $q->the_post();
                echo BitStream_Content_Display::render_card(get_the_ID(), false, ['comment_action' => 'link', 'is_preview' => true]);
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
        delete_option('bitstream_feed_page_url');
    }
}
