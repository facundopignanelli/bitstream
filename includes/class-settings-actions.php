<?php
/**
 * Front-end Settings form actions ([bitstream_settings] shortcode).
 *
 * The Settings forms post to admin-post.php (action `bitstream_settings`). The work happens
 * here, before any output, then the browser is redirected back to the tab
 * (post/redirect/get), so a reload never repeats the action. The result is kept for one
 * page view and shown by the tab through render_notice().
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Settings_Actions
{
    const ACTION = 'bitstream_settings';

    public function __construct()
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    /**
     * Opening tag and hidden fields of a Settings form.
     *
     * @param string $class CSS class of the form.
     * @return string
     */
    public static function form_open($class = '')
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($class !== '' ? ' class="' . esc_attr($class) . '"' : '') . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
    }

    /**
     * Handles a Settings form submission.
     */
    public function handle()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change BitStream settings.', 'bitstream'), '', ['response' => 403]);
        }

        $result = $this->dispatch();
        if ($result === null) {
            wp_die(esc_html__('Unknown or expired request. Please go back and try again.', 'bitstream'), '', ['response' => 400]);
        }

        $redirect = $result['redirect'] ?? '';
        if ($redirect === '') {
            $tab = $result['tab'];
            self::set_notice($tab, $result['type'], $result['message']);
            $back = wp_get_referer();
            if (!$back) {
                $back = BitStream_Shortcodes::get_feed_page_url();
            }
            // show_settings reopens the Settings modal when the form lives in the feed page.
            $redirect = add_query_arg(['settings_tab' => $tab, 'show_settings' => '1'], $back ?: home_url('/'));
        }

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * Runs the requested action and returns its outcome, or null when the request matched
     * no action (or its nonce failed).
     *
     * @return array|null { tab, type, message[, redirect] }
     */
    private function dispatch()
    {
        // Personalisation → Colours.
        if (isset($_POST['bitstream_save_accent']) && isset($_POST['bitstream_accent_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_accent_nonce'])), 'bitstream_accent_save')) {
            BitStream_Colors::save_from_request(
                sanitize_text_field(wp_unslash($_POST['bitstream_accent_source'] ?? '')),
                sanitize_text_field(wp_unslash($_POST['bitstream_accent_color'] ?? '')),
                sanitize_text_field(wp_unslash($_POST['bitstream_color_scheme'] ?? 'theme')),
                isset($_POST['bitstream_accent_shades']) && is_array($_POST['bitstream_accent_shades']) ? array_map('sanitize_text_field', wp_unslash($_POST['bitstream_accent_shades'])) : null
            );
            update_option(BitStream_Colors::OPTION_VISITOR_TOGGLE, isset($_POST['bitstream_visitor_scheme_toggle']) ? '1' : '0', true);
            return self::result('personalisation', 'success', __('Colours updated.', 'bitstream'));
        }

        // Personalisation → Feed intro.
        if (isset($_POST['bitstream_save_feed_intro']) && isset($_POST['bitstream_feed_intro_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_feed_intro_nonce'])), 'bitstream_feed_intro_save')) {
            $title = sanitize_text_field(wp_unslash($_POST['bitstream_feed_intro_title'] ?? ''));
            $text = sanitize_textarea_field(wp_unslash($_POST['bitstream_feed_intro_text'] ?? ''));
            update_option('bitstream_feed_intro_title', $title !== '' ? $title : BitStream_Shortcodes::DEFAULT_INTRO_TITLE, false);
            update_option('bitstream_feed_intro_text', $text !== '' ? $text : BitStream_Shortcodes::DEFAULT_INTRO_TEXT, false);
            update_option('bitstream_hide_intro_for_logged_in', isset($_POST['bitstream_hide_intro_for_logged_in']) ? '1' : '0', false);
            return self::result('personalisation', 'success', __('Intro text updated.', 'bitstream'));
        }

        // RSS → flush rewrite rules.
        if (isset($_POST['flush_feeds']) && isset($_POST['bitstream_flush_feeds_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_flush_feeds_nonce'])), 'bitstream_flush_feeds')) {
            flush_rewrite_rules();
            return self::result('rss', 'success', __('Rewrite rules flushed! RSS feeds should now work properly.', 'bitstream'));
        }

        // Notifications.
        if (isset($_POST['bitstream_push_settings_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_push_settings_nonce'])), 'bitstream_push_settings_save')) {
            if (isset($_POST['bitstream_save_push_settings'])) {
                update_option('bitstream_enable_push_notifications', isset($_POST['bitstream_enable_push_notifications']) ? '1' : '0', false);
                update_option('bitstream_push_subject', sanitize_text_field(wp_unslash($_POST['bitstream_push_subject'] ?? '')), false);
                return self::result('push', 'success', __('Push settings updated successfully.', 'bitstream'));
            }

            if (isset($_POST['bitstream_regenerate_vapid'])) {
                $keys = BitStream_Push_Notifications::generate_vapid_keys();
                if (!$keys) {
                    return self::result('push', 'error', __('Failed to generate VAPID keys. Please check if the PHP OpenSSL extension is enabled and configured correctly on your server.', 'bitstream'));
                }
                update_option('bitstream_vapid_public_key', $keys['public_key'], false);
                update_option('bitstream_vapid_private_key', $keys['private_key'], false);
                // Subscriptions belong to the key they were made with; the old ones cannot be used any more.
                BitStream_Push_Notifications::update_push_subscriptions(static function () {
                    return [];
                });
                return self::result('push', 'success', __('Push settings updated successfully.', 'bitstream'));
            }

            if (isset($_POST['bitstream_send_test_push'])) {
                $latest = get_posts([
                    'post_type'      => 'bit',
                    'post_status'    => 'publish',
                    'has_password'   => false, // protected bits are never announced
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                ]);
                bitstream_component('push_notifications')->send_push_notifications_cron($latest ? (int) $latest[0] : 0);
                $subscriptions = get_option('bitstream_push_subscriptions', []);
                $count = is_array($subscriptions) ? count($subscriptions) : 0;
                /* translators: %d: number of push subscriptions */
                return self::result('push', 'success', sprintf(__('Test notification dispatched to %d active subscription(s).', 'bitstream'), $count));
            }
        }

        // Advanced → share image cache.
        if (isset($_POST['bitstream_clear_share_images']) && isset($_POST['bitstream_clear_share_images_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_clear_share_images_nonce'])), 'bitstream_clear_share_images_action')) {
            $deleted = BitStream_Share_Images::clear_all_share_images();
            /* translators: %d: number of deleted files */
            return self::result('advanced', 'success', sprintf(__('Share Image Cache Cleared. Deleted %d cached image files and metadata.', 'bitstream'), (int) $deleted));
        }

        // Advanced → debug logs.
        if (isset($_POST['clear_logs']) && isset($_POST['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'bitstream_clear_logs')) {
            delete_option('bitstream_debug_logs');
            return self::result('advanced', 'success', __('Logs cleared successfully.', 'bitstream'));
        }

        // Advanced → media cleanup.
        if ((isset($_POST['bitstream_media_scan']) || isset($_POST['bitstream_media_delete'])) && isset($_POST['bitstream_media_cleanup_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_media_cleanup_nonce'])), 'bitstream_media_cleanup')) {
            $delete = isset($_POST['bitstream_media_delete']);
            $r = bitstream_component('admin_interface')->run_bitstream_media_cleanup($delete);
            $message = sprintf(
                /* translators: 1: "Cleanup complete." or "Scan complete.", 2-5: counts */
                __('%1$s Scanned: %2$d, Candidates: %3$d, Deleted: %4$d, Protected: %5$d', 'bitstream'),
                $delete ? __('Cleanup complete.', 'bitstream') : __('Scan complete.', 'bitstream'),
                (int) ($r['scanned'] ?? 0),
                (int) ($r['candidates'] ?? 0),
                (int) ($r['deleted'] ?? 0),
                (int) ($r['protected'] ?? 0)
            );
            return self::result('advanced', $delete ? 'success' : 'info', $message);
        }

        // Advanced → reset everything.
        if (isset($_POST['bitstream_confirm_reset']) && isset($_POST['bitstream_reset_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_reset_nonce'])), 'bitstream_reset')) {
            bitstream_component('admin_interface')->perform_bitstream_reset();
            $result = self::result('advanced', 'success', __('BitStream Reset Complete. All posts, media, and settings have been removed.', 'bitstream'));
            $result['redirect'] = BitStream_Shortcodes::get_feed_page_url();
            return $result;
        }

        return null;
    }

    private static function result($tab, $type, $message)
    {
        return ['tab' => $tab, 'type' => $type, 'message' => $message];
    }

    private static function notice_key()
    {
        return 'bitstream_settings_notice_' . get_current_user_id();
    }

    private static function set_notice($tab, $type, $message)
    {
        set_transient(self::notice_key(), ['tab' => $tab, 'type' => $type, 'message' => $message], 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Prints (once) the result of the last action taken on this tab.
     *
     * @param string $tab Settings tab slug.
     */
    public static function render_notice($tab)
    {
        $notice = get_transient(self::notice_key());
        if (!is_array($notice) || ($notice['tab'] ?? '') !== $tab) {
            return;
        }
        delete_transient(self::notice_key());

        $type = in_array($notice['type'] ?? '', ['error', 'info'], true) ? $notice['type'] : 'success';
        // Styled by the .bitstream-settings .notice-* rules (colour tokens).
        echo '<div class="notice notice-' . esc_attr($type) . ' bitstream-settings-notice is-' . esc_attr($type) . '" role="status"><p>' . esc_html($notice['message'] ?? '') . '</p></div>';
    }
}
