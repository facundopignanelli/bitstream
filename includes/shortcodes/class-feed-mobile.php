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
     * @param bool                   $has_push_button Whether visitors can subscribe to notifications.
     */
    public static function render($sidebar, $base_filter_url, $has_active_filters, $highlight_id, array $archive_rows, array $hashtag_counts, array $emotion_counts, $has_push_button)
    {
        // Themes give everything placed directly in the page a width; the wrapper keeps that off these layers.
        echo '<div class="bitstream-mobile-chrome">';
        self::bottom_nav($base_filter_url, $has_active_filters, $highlight_id);
        self::search_screen($sidebar, $archive_rows, $hashtag_counts, $emotion_counts);
        self::more_sheet($has_push_button);
        self::about_dialog();
        self::compose_button();
        echo '</div>';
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
        $sidebar->search_form();
        echo '</div>';

        // Content type filter
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Content type</p>';
        echo '<div class="bitstream-feed-sidebar">';
        $sidebar->type_links();
        echo '</div>';
        echo '</div>';

        // Date / archive filter
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Date</p>';
        echo '<div class="bitstream-feed-sidebar">';
        $sidebar->archive_list($archive_rows, true);
        echo '</div></div>';

        // Hashtags
        if (!empty($hashtag_counts)) {
            echo '<div class="bs-search-section">';
            echo '<p class="bs-search-section-title">Hashtags</p>';
            echo '<div class="bitstream-feed-sidebar bitstream-hashtag-list">';
            $sidebar->hashtag_links($hashtag_counts);
            echo '</div></div>';
        }

        // Emotions
        if (!empty($emotion_counts)) {
            echo '<div class="bs-search-section">';
            echo '<p class="bs-search-section-title">Emotions</p>';
            echo '<div class="bitstream-feed-sidebar bitstream-emotion-list">';
            $sidebar->emotion_links($emotion_counts);
            echo '</div></div>';
        }

        echo '</div></div>'; // End search screen body + screen
    }

    private static function more_sheet($has_push_button)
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

        if ($has_push_button) {
            // Shown by timeline-push.js together with the button, in browsers that support push.
            echo '<div class="bs-more-section bitstream-push-widget-container" style="display: none;">';
            echo '<p class="bs-more-section-title">Notifications</p>';
            BitStream_Feed_Widgets::print_push_subscription_button();
            echo '</div>';
        }

        echo '<div class="bs-more-section">';
        echo '<p class="bs-more-section-title">RSS Feeds</p>';
        BitStream_Feed_Widgets::print_public_rss_links();
        echo '</div>';

        // Appearance: each visitor's own light/dark choice, saved on their device (hidden when the admin turned it off).
        if (BitStream_Colors::visitors_can_choose()) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title" id="bs-more-appearance-title">Appearance</p>';
            BitStream_Colors::print_visitor_toggle('bs-more-appearance-title');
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
        BitStream_Feed_Widgets::print_about_box();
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
