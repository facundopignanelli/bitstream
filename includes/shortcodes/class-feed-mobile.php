<?php
/**
 * The feed's mobile chrome: the bottom nav bar, the Search screen, the More sheet, the About
 * dialog and the compose button. Printed by BitStream_Shortcodes::render_feed() after the
 * desktop layout; assets/js/timeline/timeline-nav.js runs them.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Feed_Mobile
{
    /**
     * Print all of it.
     *
     * @param BitStream_Feed_Sidebar $sidebar         Filter links and the search form for the current filters.
     * @param string                 $base_filter_url The feed without filters (Home).
     * @param bool                   $has_active_filters
     * @param int                    $highlight_id    The bit shown alone (Home becomes Back), or 0.
     * @param array                  $archive_rows    Months with bits, for the Date filter.
     * @param array                  $hashtag_counts
     * @param array                  $emotion_counts
     * @param string                 $push_button     Push subscription button HTML ('' when off).
     * @param string                 $rss_links       Public RSS links HTML ('' when none).
     */
    public static function render($sidebar, $base_filter_url, $has_active_filters, $highlight_id, array $archive_rows, array $hashtag_counts, array $emotion_counts, $push_button, $rss_links)
    {
        self::bottom_nav($base_filter_url, $has_active_filters, $highlight_id);
        self::search_screen($sidebar, $archive_rows, $hashtag_counts, $emotion_counts);
        self::more_sheet($push_button, $rss_links);
        self::about_dialog();
        self::compose_button();
    }

    private static function bottom_nav($base_filter_url, $has_active_filters, $highlight_id)
    {
        $filters_active = $has_active_filters ? '1' : '0';
        $nav_classes = 'bitstream-bottom-nav';

        $home_icon = ($highlight_id > 0) ? 'fa-arrow-left' : 'fa-house';
        $home_label = ($highlight_id > 0) ? 'Go back to timeline' : 'Home';
        $home_text = ($highlight_id > 0) ? 'Back' : 'Home';
        $home_title = ($highlight_id > 0) ? 'Go back to timeline' : '';

        echo '<nav class="' . esc_attr($nav_classes) . '" role="navigation" aria-label="Main navigation" data-filters-active="' . esc_attr($filters_active) . '">';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-home" data-feed-url="' . esc_url($base_filter_url) . '" aria-label="' . esc_attr($home_label) . '"' . ($home_title !== '' ? ' title="' . esc_attr($home_title) . '"' : '') . '>';
        echo '<i class="fa-solid ' . esc_attr($home_icon) . '" aria-hidden="true"></i><span>' . esc_html($home_text) . '</span></button>';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-search" aria-label="Search &amp; Filter">';
        echo '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span>Search</span></button>';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-more" aria-label="More options">';
        echo '<i class="fa-solid fa-ellipsis" aria-hidden="true"></i><span>More</span></button>';
        echo '</nav>';
    }

    private static function search_screen($sidebar, array $archive_rows, array $hashtag_counts, array $emotion_counts)
    {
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
    }

    private static function more_sheet($push_button, $rss_links)
    {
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

        if (!empty($push_button)) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title">Notifications</p>';
            echo $push_button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
        }

        if (!empty($rss_links)) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title">RSS Feeds</p>';
            echo $rss_links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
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
    }

    private static function about_dialog()
    {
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
    }

    private static function compose_button()
    {
        if (current_user_can('edit_posts')) {
            echo '<button type="button" class="bitstream-compose-fab hide-on-desktop" id="bs-compose-fab" aria-label="Compose">';
            echo '<i class="fa-solid fa-pen" aria-hidden="true"></i>';
            echo '</button>';
        }
    }
}
