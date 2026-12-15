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
     * @param string $attrs Extra attributes for the form tag (already escaped).
     * @return string
     */
    public static function form_open($attrs = '')
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($attrs ? ' ' . $attrs : '') . '>'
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
            if (!$back && class_exists('BitStream_Shortcodes')) {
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
        // Personalisation → Feed intro.
        if (isset($_POST['bitstream_save_feed_intro']) && self::verify('bitstream_feed_intro_save', 'bitstream_feed_intro_nonce')) {
            $title = sanitize_text_field(wp_unslash($_POST['bitstream_feed_intro_title'] ?? ''));
            $text = sanitize_textarea_field(wp_unslash($_POST['bitstream_feed_intro_text'] ?? ''));
            update_option('bitstream_feed_intro_title', $title !== '' ? $title : BitStream_Shortcodes::DEFAULT_INTRO_TITLE, false);
            update_option('bitstream_feed_intro_text', $text !== '' ? $text : BitStream_Shortcodes::DEFAULT_INTRO_TEXT, false);
            update_option('bitstream_hide_intro_for_logged_in', isset($_POST['bitstream_hide_intro_for_logged_in']) ? '1' : '0', false);
            return self::result('personalisation', 'success', __('Intro text updated.', 'bitstream'));
        }

        // RSS → flush rewrite rules.
        if (isset($_POST['flush_feeds']) && self::verify('bitstream_flush_feeds', 'bitstream_flush_feeds_nonce')) {
            flush_rewrite_rules();
            return self::result('rss', 'success', __('Rewrite rules flushed! RSS feeds should now work properly.', 'bitstream'));
        }

        // Notifications.
        if (self::verify('bitstream_push_settings_save', 'bitstream_push_settings_nonce')) {
            if (isset($_POST['bitstream_save_push_settings'])) {
                update_option('bitstream_enable_push_notifications', isset($_POST['bitstream_enable_push_notifications']) ? '1' : '0', false);
                update_option('bitstream_push_subject', sanitize_text_field(wp_unslash($_POST['bitstream_push_subject'] ?? '')), false);
                return self::result('push', 'success', __('Push settings updated successfully.', 'bitstream'));
            }

            if (isset($_POST['bitstream_regenerate_vapid'])) {
                $keys = class_exists('BitStream_PWA_Manager') ? BitStream_PWA_Manager::generate_vapid_keys() : false;
                if (!$keys) {
                    return self::result('push', 'error', __('Failed to generate VAPID keys. Please check if the PHP OpenSSL extension is enabled and configured correctly on your server.', 'bitstream'));
                }
                update_option('bitstream_vapid_public_key', $keys['public_key'], false);
                update_option('bitstream_vapid_private_key', $keys['private_key'], false);
                return self::result('push', 'success', __('Push settings updated successfully.', 'bitstream'));
            }

            if (isset($_POST['bitstream_send_test_push']) && class_exists('BitStream_PWA_Manager')) {
                $latest = get_posts([
                    'post_type'      => 'bit',
                    'post_status'    => 'publish',
                    'has_password'   => false, // protected bits are never announced
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                ]);
                $pwa = new BitStream_PWA_Manager();
                $pwa->send_push_notifications_cron($latest ? (int) $latest[0] : 0);
                $subscriptions = get_option('bitstream_push_subscriptions', []);
                $count = is_array($subscriptions) ? count($subscriptions) : 0;
                /* translators: %d: number of push subscriptions */
                return self::result('push', 'success', sprintf(__('Test notification dispatched to %d active subscription(s).', 'bitstream'), $count));
            }
        }

        // Advanced → share image cache.
        if (isset($_POST['bitstream_clear_share_images']) && self::verify('bitstream_clear_share_images_action', 'bitstream_clear_share_images_nonce')) {
            $deleted = BitStream_Shortcodes::perform_clear_all_share_images();
            /* translators: %d: number of deleted files */
            return self::result('advanced', 'success', sprintf(__('Share Image Cache Cleared. Deleted %d cached image files and metadata.', 'bitstream'), (int) $deleted));
        }

        // Advanced → debug logs.
        if (isset($_POST['clear_logs']) && self::verify('bitstream_clear_logs', '_wpnonce')) {
            delete_option('bitstream_debug_logs');
            return self::result('advanced', 'success', __('Logs cleared successfully.', 'bitstream'));
        }

        // Advanced → media cleanup.
        if ((isset($_POST['bitstream_media_scan']) || isset($_POST['bitstream_media_delete'])) && self::verify('bitstream_media_cleanup', 'bitstream_media_cleanup_nonce')) {
            $delete = isset($_POST['bitstream_media_delete']);
            $admin = new BitStream_Admin_Interface();
            $r = $admin->run_bitstream_media_cleanup($delete);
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
        if (isset($_POST['bitstream_confirm_reset']) && self::verify('bitstream_reset', 'bitstream_reset_nonce')) {
            $admin = new BitStream_Admin_Interface();
            $admin->perform_bitstream_reset();
            $result = self::result('advanced', 'success', __('BitStream Reset Complete. All posts, media, and settings have been removed.', 'bitstream'));
            $result['redirect'] = class_exists('BitStream_Shortcodes') ? BitStream_Shortcodes::get_feed_page_url() : home_url('/');
            return $result;
        }

        return null;
    }

    private static function verify($action, $field)
    {
        return isset($_POST[$field]) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[$field])), $action);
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

        $type = $notice['type'] ?? 'success';
        if ($type === 'error') {
            $style = 'border-left: 4px solid var(--bitstream-danger, #ef4444); background: var(--bitstream-danger-soft, #fef2f2); color: var(--bitstream-danger-strong, #c81e1e);';
        } elseif ($type === 'info') {
            $style = 'border-left: 4px solid var(--bitstream-border-strong, #72aee6); background: var(--bitstream-surface-muted, #f5f5f5);';
        } else {
            $style = 'border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4);';
        }

        echo '<div class="bitstream-settings-notice is-' . esc_attr($type) . '" role="status" style="padding: 10px; margin-bottom: 1rem; ' . $style . '"><p style="margin: 0;">' . esc_html($notice['message'] ?? '') . '</p></div>';
    }
}
