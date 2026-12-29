<?php
/**
 * The [bitstream_settings] shortcode: the Settings tabs (Personalisation, ReBit Mappings, RSS,
 * Notifications, Advanced). Forms post to BitStream_Settings_Actions.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Settings_Page
{
    public function __construct()
    {
        add_shortcode('bitstream_settings', [$this, 'render_settings']);
    }

    /**
     * The [bitstream_settings] shortcode.
     */
    public function render_settings($atts)
    {
        ob_start();
        $this->print_settings();
        return ob_get_clean();
    }

    /**
     * Print the Settings tabs
     */
    public function print_settings()
    {
        bitstream_component('shortcodes')->ensure_assets_enqueued();
        if (!is_user_logged_in()) {
            echo '<p>Please log in to access settings.</p>';
            return;
        }

        if (!current_user_can('manage_options')) {
            echo '<p>You do not have permission to access settings.</p>';
            return;
        }

        $requested_tab = isset($_GET['settings_tab']) ? sanitize_key(wp_unslash($_GET['settings_tab'])) : 'personalisation';
        $valid_tabs = ['personalisation', 'mappings', 'rss', 'push', 'advanced'];
        $initial_tab = in_array($requested_tab, $valid_tabs, true) ? $requested_tab : 'personalisation';

        $is_personalisation = ($initial_tab === 'personalisation');
        $is_mappings = ($initial_tab === 'mappings');
        $is_rss = ($initial_tab === 'rss');
        $is_push = ($initial_tab === 'push');
        $is_advanced = ($initial_tab === 'advanced');

        ?>
        <section class="bitstream-settings">
            <div class="bitstream-settings-tabs" role="tablist" aria-label="BitStream Settings">
                <button type="button" class="bitstream-settings-tab <?php echo $is_personalisation ? 'is-active' : ''; ?>"
                    data-settings-tab="personalisation" role="tab"
                    aria-selected="<?php echo $is_personalisation ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-palette" aria-hidden="true"></i> Personalisation
                </button>
                <button type="button" class="bitstream-settings-tab <?php echo $is_mappings ? 'is-active' : ''; ?>"
                    data-settings-tab="mappings" role="tab" aria-selected="<?php echo $is_mappings ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-sitemap" aria-hidden="true"></i> ReBit Mappings
                </button>
                <button type="button" class="bitstream-settings-tab <?php echo $is_rss ? 'is-active' : ''; ?>"
                    data-settings-tab="rss" role="tab" aria-selected="<?php echo $is_rss ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-rss" aria-hidden="true"></i> RSS Feeds
                </button>
                <button type="button" class="bitstream-settings-tab <?php echo $is_push ? 'is-active' : ''; ?>"
                    data-settings-tab="push" role="tab" aria-selected="<?php echo $is_push ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-bell" aria-hidden="true"></i> Notifications
                </button>
                <?php if (current_user_can('manage_options')): ?>
                    <button type="button" class="bitstream-settings-tab <?php echo $is_advanced ? 'is-active' : ''; ?>"
                        data-settings-tab="advanced" role="tab" aria-selected="<?php echo $is_advanced ? 'true' : 'false'; ?>">
                        <i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i> Advanced
                    </button>
                    <?php
                endif; ?>
            </div>

            <!-- Personalisation Panel -->
            <div class="bitstream-settings-panel <?php echo $is_personalisation ? 'is-active' : ''; ?>"
                id="bitstream-settings-panel-personalisation" role="tabpanel" <?php echo $is_personalisation ? '' : 'hidden'; ?>>
                <?php $this->render_settings_personalisation(); ?>
            </div>

            <!-- ReBit Mappings Panel -->
            <div class="bitstream-settings-panel <?php echo $is_mappings ? 'is-active' : ''; ?>"
                id="bitstream-settings-panel-mappings" role="tabpanel" <?php echo $is_mappings ? '' : 'hidden'; ?>>
                <?php $this->render_settings_mappings(); ?>
            </div>

            <!-- RSS Feeds Panel -->
            <div class="bitstream-settings-panel <?php echo $is_rss ? 'is-active' : ''; ?>" id="bitstream-settings-panel-rss"
                role="tabpanel" <?php echo $is_rss ? '' : 'hidden'; ?>>
                <?php $this->render_settings_rss(); ?>
            </div>

            <!-- Notifications Panel -->
            <div class="bitstream-settings-panel <?php echo $is_push ? 'is-active' : ''; ?>" id="bitstream-settings-panel-push"
                role="tabpanel" <?php echo $is_push ? '' : 'hidden'; ?>>
                <?php $this->render_settings_push(); ?>
            </div>

            <!-- Advanced Panel -->
            <?php if (current_user_can('manage_options')): ?>
                <div class="bitstream-settings-panel <?php echo $is_advanced ? 'is-active' : ''; ?>"
                    id="bitstream-settings-panel-advanced" role="tabpanel" <?php echo $is_advanced ? '' : 'hidden'; ?>>
                    <?php $this->render_settings_advanced(); ?>
                </div>
                <?php
            endif; ?>
        </section>
        <?php
    }

    /**
     * Settings Tab 1: Personalisation (Feed Intro)
     */
    private function render_settings_personalisation()
    {
        $intro_title = get_option('bitstream_feed_intro_title', BitStream_Shortcodes::DEFAULT_INTRO_TITLE);
        $intro_text = get_option('bitstream_feed_intro_text', BitStream_Shortcodes::DEFAULT_INTRO_TEXT);
        $hide_intro = get_option('bitstream_hide_intro_for_logged_in', '0');

        echo '<h2>Feed Intro</h2>';
        echo '<p>Edit the intro text shown in the BitStream feed sidebar.</p>';

        BitStream_Settings_Actions::render_notice('personalisation');

        BitStream_Settings_Actions::form_open();
        wp_nonce_field('bitstream_feed_intro_save', 'bitstream_feed_intro_nonce');
        echo '<input type="hidden" name="settings_tab" value="personalisation">';

        echo '<div class="bitstream-settings-field">';
        echo '<label for="bitstream-feed-intro-title">Title</label>';
        echo '<input id="bitstream-feed-intro-title" name="bitstream_feed_intro_title" type="text" value="' . esc_attr($intro_title) . '">';
        echo '</div>';

        echo '<div class="bitstream-settings-field">';
        echo '<label for="bitstream-feed-intro-text">Description</label>';
        echo '<textarea id="bitstream-feed-intro-text" name="bitstream_feed_intro_text" rows="5">' . esc_textarea($intro_text) . '</textarea>';
        echo '</div>';

        echo '<div class="bitstream-settings-check">';
        echo '<input id="bitstream-hide-intro-for-logged-in" name="bitstream_hide_intro_for_logged_in" type="checkbox" value="1" ';
        checked($hide_intro, '1');
        echo '>';
        echo '<label for="bitstream-hide-intro-for-logged-in">Hide intro box for logged-in users</label>';
        echo '</div>';

        echo '<button type="submit" name="bitstream_save_feed_intro">Save Intro</button>';
        echo '</form>';

        BitStream_Colors::render_settings_section();
    }

    /**
     * Settings Tab 2: ReBit Mappings
     */
    private function render_settings_mappings()
    {
        if (!current_user_can('manage_options')) {
            echo '<p>You do not have permission to manage ReBit mappings.</p>';
            return;
        }

        bitstream_component('admin_interface')->rebit_mappings_page();
    }

    /**
     * Settings Tab 3: RSS Feeds
     */
    private function render_settings_rss()
    {
        $home_url = home_url();

        BitStream_Settings_Actions::render_notice('rss');

        $feeds = [
            'All Content' => [
                'url' => $home_url . '/bitstream/feed/',
                'description' => 'Complete BitStream feed with all Bits and ReBits'
            ],
            'Bits Only' => [
                'url' => $home_url . '/bitstream/feed/bits/',
                'description' => 'Original Bits only (excluding ReBits)'
            ],
            'ReBits Only' => [
                'url' => $home_url . '/bitstream/feed/rebits/',
                'description' => 'ReBits only (shared content from other platforms)'
            ]
        ];

        echo '<h2>RSS Feeds</h2>';
        echo '<p>BitStream provides multiple RSS feeds for different content types.</p>';

        foreach ($feeds as $name => $feed) {
            echo '<div class="bitstream-settings-section">';
            echo '<h3>' . esc_html($name) . '</h3>';
            echo '<p>' . esc_html($feed['description']) . '</p>';

            $field_id = 'bitstream-feed-url-' . sanitize_html_class(sanitize_title($name));
            echo '<div class="bitstream-settings-field">';
            echo '<label for="' . esc_attr($field_id) . '">Feed URL:</label>';
            echo '<div class="bitstream-settings-actions">';
            echo '<input id="' . esc_attr($field_id) . '" type="text" class="bitstream-settings-code" value="' . esc_attr($feed['url']) . '" readonly onclick="this.select();" />';
            echo '<button type="button" class="bitstream-copy-btn" data-copy-text="' . esc_attr($feed['url']) . '">Copy</button>';
            echo '<a href="' . esc_url($feed['url']) . '" target="_blank" rel="noopener" class="button-secondary">View Feed</a>';
            echo '</div>';
            echo '</div>';

            $feed_url_encoded = urlencode($feed['url']);
            $subscribe_links = [
                'Feedly' => 'https://feedly.com/i/subscription/feed/' . $feed_url_encoded,
                'Inoreader' => 'https://www.inoreader.com/?add_feed=' . $feed_url_encoded,
                'NewsBlur' => 'https://newsblur.com/?url=' . $feed_url_encoded,
            ];

            echo '<div class="bitstream-settings-subscribe">';
            echo '<strong>Subscribe with:</strong> ';
            echo '<span class="bitstream-settings-actions">';
            foreach ($subscribe_links as $service => $link) {
                echo '<a href="' . esc_url($link) . '" target="_blank" rel="noopener" class="button-secondary is-small">' . esc_html($service) . '</a>';
            }
            echo '</span>';
            echo '</div>';
            echo '</div>';
        }

        // Troubleshooting
        if (current_user_can('manage_options')) {
            echo '<div class="bitstream-settings-box">';
            echo '<h3>Troubleshooting</h3>';
            echo '<p>If the RSS feeds are showing 404 errors, try flushing the rewrite rules:</p>';
            BitStream_Settings_Actions::form_open();
            wp_nonce_field('bitstream_flush_feeds', 'bitstream_flush_feeds_nonce');
            echo '<input type="hidden" name="settings_tab" value="rss">';
            echo '<button type="submit" name="flush_feeds" class="button-secondary">Flush Rewrite Rules</button>';
            echo '</form>';
            echo '</div>';
        }
    }

    /**
     * Settings Tab 4: Push Notifications
     */
    private function render_settings_push()
    {
        $enable_push = get_option('bitstream_enable_push_notifications', '1') === '1';
        $push_subject = BitStream_Push_Notifications::push_subject();

        $keys = BitStream_Push_Notifications::get_vapid_keys();
        $vapid_public = isset($keys['public_key']) ? $keys['public_key'] : '';

        $subscriptions = get_option('bitstream_push_subscriptions', []);
        $subscriber_count = is_array($subscriptions) ? count($subscriptions) : 0;

        echo '<h2>Push Notifications</h2>';
        echo '<p>Configure push notifications for your installed BitStream PWA application.</p>';

        BitStream_Settings_Actions::render_notice('push');

        // Section 1: Device Subscription (Available for any logged-in settings user)
        echo '<div class="bitstream-settings-section">';
        echo '<h3>This Device</h3>';
        echo '<p>Subscribe or unsubscribe this specific device from push notifications.</p>';
        echo '<div id="bitstream-push-device-unsupported" class="bitstream-settings-box is-danger" style="display: none;">';
        echo '<p><strong>Unsupported Browser:</strong> Push notifications are not supported on this browser or connection. Service workers require a secure HTTPS context or localhost.</p>';
        echo '</div>';
        echo '<div id="bitstream-push-device-control">';
        echo '<button type="button" id="bitstream-push-subscribe-btn" class="bitstream-push-subscribe-btn button-primary" data-vapid-public="' . esc_attr($vapid_public) . '" disabled>Checking status...</button>';
        echo '</div>';
        echo '</div>';

        // Section 2: Global Configuration (Only for site admins)
        if (current_user_can('manage_options')) {
            BitStream_Settings_Actions::form_open();
            wp_nonce_field('bitstream_push_settings_save', 'bitstream_push_settings_nonce');
            echo '<input type="hidden" name="settings_tab" value="push">';

            echo '<div class="bitstream-settings-section">';
            echo '<h3>Global Settings</h3>';

            echo '<div class="bitstream-settings-check">';
            echo '<input type="checkbox" id="bitstream_enable_push_notifications" name="bitstream_enable_push_notifications" value="1" ' . ($enable_push ? 'checked' : '') . '>';
            echo '<label for="bitstream_enable_push_notifications">Enable Push Notifications globally</label>';
            echo '</div>';

            echo '<div class="bitstream-settings-field">';
            echo '<label for="bitstream_push_subject">VAPID Subject (Email or URL)</label>';
            echo '<input id="bitstream_push_subject" name="bitstream_push_subject" type="text" value="' . esc_attr($push_subject) . '" required>';
            echo '<small class="bitstream-settings-help">Required by browser push endpoints to contact the sender. Format: <code>mailto:your@email.com</code> or <code>https://yoursite.com</code></small>';
            echo '</div>';

            echo '<button type="submit" name="bitstream_save_push_settings">Save Push Settings</button>';
            echo '</div>';

            echo '<div class="bitstream-settings-section">';
            echo '<h3>VAPID Key Configuration</h3>';
            echo '<p>VAPID keys authenticate your server with push servers.</p>';

            echo '<div class="bitstream-settings-field">';
            echo '<label for="bitstream-vapid-public">VAPID Public Key</label>';
            echo '<input id="bitstream-vapid-public" type="text" class="bitstream-settings-code" value="' . esc_attr($vapid_public) . '" readonly onclick="this.select();" />';
            echo '</div>';

            echo '<div class="bitstream-settings-actions">';
            echo '<button type="submit" name="bitstream_regenerate_vapid" class="button-secondary" data-bitstream-confirm="Regenerating VAPID keys will invalidate all existing subscribers. They will need to re-subscribe." data-bitstream-confirm-label="Regenerate">Regenerate VAPID Keys</button>';
            echo '</div>';
            echo '</div>';

            echo '<div class="bitstream-settings-section">';
            echo '<h3>Subscribers &amp; Testing</h3>';
            echo '<p>Currently active subscriber devices: <strong>' . intval($subscriber_count) . '</strong></p>';

            if ($subscriber_count > 0) {
                echo '<button type="submit" name="bitstream_send_test_push" class="button-secondary">Send Test Push Notification</button>';
            } else {
                echo '<button type="button" class="button-secondary" disabled>Send Test Push Notification</button>';
            }
            echo '</div>';
            echo '</form>';
        }
    }

    /**
     * Settings Tab 5: Advanced (Debug Logs, Media Cleanup, Reset)
     */
    private function render_settings_advanced()
    {
        if (!current_user_can('manage_options')) {
            echo '<p>You do not have permission to access advanced settings.</p>';
            return;
        }

        BitStream_Settings_Actions::render_notice('advanced');

        // --- Application Cache & Updates Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Application Cache & Updates</h2>';
        echo '<p>Forces the PWA to check for updates, clears the client-side service worker cache, and hard reloads the application to ensure you are running the latest version.</p>';
        echo '<button type="button" id="bitstream-force-update-btn" class="button-primary">';
        echo '<i class="fa-solid fa-rotate" aria-hidden="true"></i> Force App Update';
        echo '</button>';
        echo '</div>';

        // --- Share Image Cache Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Share Image Cache</h2>';
        echo '<p>Deletes all cached PNG post cards generated for the "Share as Image" feature, forcing a fresh, high-resolution render using your updated profile pictures next time they are shared.</p>';

        BitStream_Settings_Actions::form_open();
        wp_nonce_field('bitstream_clear_share_images_action', 'bitstream_clear_share_images_nonce');
        echo '<input type="hidden" name="settings_tab" value="advanced">';
        echo '<button type="submit" name="bitstream_clear_share_images" class="button-secondary">Clear Cached Share Images</button>';
        echo '</form>';
        echo '</div>';

        // --- Debug Logs Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Debug Logs</h2>';

        $logs = get_option('bitstream_debug_logs', []);
        if (empty($logs)) {
            echo '<p>No logs found.</p>';
        } else {
            BitStream_Settings_Actions::form_open('bitstream-settings-form-gap');
            wp_nonce_field('bitstream_clear_logs');
            echo '<input type="hidden" name="settings_tab" value="advanced">';
            echo '<button type="submit" name="clear_logs" class="button-secondary">Clear Logs</button>';
            echo '</form>';

            echo '<div class="bitstream-settings-log">';
            echo '<table>';
            echo '<thead><tr><th>Time</th><th>Level</th><th>Message</th></tr></thead>';
            echo '<tbody>';
            foreach ($logs as $log) {
                $level_class = ($log['level'] === 'error') ? 'is-error' : '';
                echo '<tr><td class="is-time">' . esc_html($log['time']) . '</td>';
                echo '<td class="is-level ' . esc_attr($level_class) . '">' . esc_html(strtoupper($log['level'])) . '</td>';
                echo '<td>' . esc_html($log['message']) . '</td></tr>';
            }
            echo '</tbody></table>';
            echo '</div>';
        }
        echo '</div>';

        // --- Media Cleanup Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Media Cleanup</h2>';
        echo '<p>Scan BitStream-managed uploads and remove media no longer referenced anywhere on your site.</p>';
        echo '<p><strong>Safety checks:</strong> media is only deleted when not referenced by active content, and recent uploads (&lt; 30 minutes) are skipped.</p>';

        $last_weekly = get_option('bitstream_last_weekly_media_cleanup', []);

        if (!empty($last_weekly) && !empty($last_weekly['timestamp'])) {
            $run_time = wp_date(get_option('date_format') . ' ' . get_option('time_format'), intval($last_weekly['timestamp']));
            echo '<p><strong>Last weekly cleanup:</strong> ' . esc_html($run_time) . ' — Scanned: ' . intval($last_weekly['scanned'] ?? 0) . ', Deleted: ' . intval($last_weekly['deleted'] ?? 0) . ', Protected: ' . intval($last_weekly['protected'] ?? 0) . '</p>';
        }

        BitStream_Settings_Actions::form_open('bitstream-settings-actions');
        wp_nonce_field('bitstream_media_cleanup', 'bitstream_media_cleanup_nonce');
        echo '<input type="hidden" name="settings_tab" value="advanced">';
        echo '<button type="submit" name="bitstream_media_scan" class="button-secondary">Scan Only</button>';
        echo '<button type="submit" name="bitstream_media_delete" class="button-danger" data-bitstream-confirm="Delete all currently detected orphaned BitStream media? This cannot be undone." data-bitstream-confirm-label="Delete">Scan and Delete Orphans</button>';
        echo '</form>';
        echo '</div>';

        // --- Reset Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Reset BitStream</h2>';
        echo '<div class="bitstream-settings-box is-danger">';
        echo '<p class="bitstream-settings-warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> WARNING: This will permanently delete all Bits, ReBits, associated media files, and plugin settings. This cannot be undone!</p>';

        BitStream_Settings_Actions::form_open();
        wp_nonce_field('bitstream_reset', 'bitstream_reset_nonce');
        echo '<input type="hidden" name="settings_tab" value="advanced">';
        echo '<button type="submit" name="bitstream_confirm_reset" class="button-danger" data-bitstream-confirm="Permanently delete ALL BitStream data and reset everything to a fresh install? This cannot be undone." data-bitstream-confirm-label="Reset everything">Reset Everything</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';
    }
}
