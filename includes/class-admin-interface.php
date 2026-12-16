<?php
/**
 * BitStream Admin Interface Handler
 * 
 * Handles admin menus, settings pages, and admin-only functionality
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Admin_Interface
{

    public function __construct()
    {
        add_action('admin_menu', [$this, 'add_admin_menus']);
        add_action('admin_menu', [$this, 'remove_default_add_new'], 99);
        add_action('admin_notices', [$this, 'permalink_admin_notice']);
        add_action('wp_ajax_bitstream_flush_permalinks', [$this, 'flush_permalinks_ajax']);
        add_filter('post_row_actions', [$this, 'add_quote_action'], 10, 2);
        add_action('admin_init', [$this, 'redirect_new_bit_creation']);
        add_filter('cron_schedules', [$this, 'register_cron_schedules']);
        add_action('init', [$this, 'ensure_weekly_media_cleanup_scheduled']);
        add_action('bitstream_weekly_media_cleanup_event', [$this, 'run_weekly_media_cleanup']);
    }

    /**
     * Register BitStream cron schedules.
     */
    public function register_cron_schedules($schedules)
    {
        if (!isset($schedules['bitstream_weekly'])) {
            $schedules['bitstream_weekly'] = [
                'interval' => WEEK_IN_SECONDS,
                'display' => __('Once Weekly (BitStream)', 'bitstream'),
            ];
        }

        return $schedules;
    }

    /**
     * Ensure weekly cleanup event is scheduled.
     */
    public function ensure_weekly_media_cleanup_scheduled()
    {
        if (!wp_next_scheduled('bitstream_weekly_media_cleanup_event')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'bitstream_weekly', 'bitstream_weekly_media_cleanup_event');
        }
    }

    /**
     * Force new bit creation to use admin composer
     */
    public function redirect_new_bit_creation()
    {
        global $pagenow;

        if (!is_admin() || $pagenow !== 'post-new.php') {
            return;
        }

        if (!isset($_GET['post_type']) || $_GET['post_type'] !== 'bit') {
            return;
        }

        if (!current_user_can('edit_posts')) {
            return;
        }

        $composer_tab = (isset($_GET['rebit']) || isset($_GET['composer_tab']) && $_GET['composer_tab'] === 'rebit') ? 'rebit' : 'bit';
        $query_args = [
            'post_type' => 'bit',
            'page' => 'bitstream-new-bit',
            'composer_tab' => $composer_tab
        ];

        $forward_keys = ['shared_url', 'shared_title', 'shared_text', 'media_ids', 'quote_post_id', 'shared_key'];
        foreach ($forward_keys as $key) {
            if (isset($_GET[$key]) && $_GET[$key] !== '') {
                $value = wp_unslash($_GET[$key]);
                if ($key === 'shared_url') {
                    $query_args[$key] = esc_url_raw($value);
                }
                elseif ($key === 'quote_post_id') {
                    $query_args[$key] = intval($value);
                }
                else {
                    $query_args[$key] = sanitize_text_field($value);
                }
            }
        }

        wp_redirect(add_query_arg($query_args, admin_url('edit.php')));
        exit;
    }

    /**
     * Add admin menu items
     */
    public function add_admin_menus()
    {
        // 1. New Bit (Unified Poster)
        $composer_hook = add_submenu_page(
            'edit.php?post_type=bit',
            'New Bit',
            'New Bit',
            'edit_posts',
            'bitstream-new-bit',
        [$this, 'new_bit_admin_page'],
            1
        );
        add_action('admin_print_styles-' . $composer_hook, [$this, 'enqueue_admin_composer_assets']);
    }

    /**
     * Remove the default "Add New" submenu (runs at priority 99 so it fires after WP registers it)
     */
    public function remove_default_add_new()
    {
        remove_submenu_page('edit.php?post_type=bit', 'post-new.php?post_type=bit');
    }

    /**
     * Display the New Bit composer inside the admin area
     */
    public function new_bit_admin_page()
    {
        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('New Bit', 'bitstream') . '</h1>';
        echo '<div style="max-width: 600px; margin-top: 20px;">';
        if (class_exists('BitStream_Shortcodes')) {
            echo BitStream_Shortcodes::render_composer_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        echo '</div>';
        echo '</div>';
    }


    /**
     * Enqueue CSS/JS for the admin composer page
     */
    public function enqueue_admin_composer_assets()
    {
        wp_enqueue_media();
        wp_enqueue_style('bitstream-css');
        wp_enqueue_script('bitstream-js');
    }



    /**
     * BitStream's media: uploads made through BitStream, attachments of bits, and cover art from
     * BitStream 3.0–3.1 (uploads/bitstream-artwork/). Used by the cleanup and by Reset.
     *
     * @param string|string[] $bit_statuses Statuses of the bits whose attachments count.
     * @return int[]
     */
    private function bitstream_media_ids($bit_statuses = 'any')
    {
        global $wpdb;

        $ids = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [['key' => '_bitstream_uploaded_via_composer', 'compare' => 'EXISTS']],
            'no_found_rows'  => true,
        ]);

        $bit_ids = get_posts([
            'post_type'      => 'bit',
            'post_status'    => $bit_statuses,
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        if (!empty($bit_ids)) {
            $ids = array_merge($ids, get_posts([
                'post_type'       => 'attachment',
                'post_status'     => 'any',
                'posts_per_page'  => -1,
                'fields'          => 'ids',
                'post_parent__in' => array_map('intval', $bit_ids),
                'no_found_rows'   => true,
            ]));
        }

        $ids = array_merge($ids, $wpdb->get_col(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE '%/bitstream-artwork/%'"
        ));

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * Scan and optionally delete orphaned BitStream-managed media.
     */
    public function run_bitstream_media_cleanup($perform_delete = false)
    {
        $results = [
            'scanned' => 0,
            'candidates' => 0,
            'deleted' => 0,
            'protected' => 0,
            'errors' => 0,
            'deleted_items' => [],
        ];

        $attachment_ids = $this->bitstream_media_ids();

        $now = time();
        $grace_seconds = 30 * MINUTE_IN_SECONDS;

        foreach ($attachment_ids as $attachment_id) {
            $attachment_id = intval($attachment_id);
            if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment') {
                continue;
            }

            $results['scanned']++;

            $created_at = intval(get_post_meta($attachment_id, '_bitstream_upload_created_at', true));
            if ($created_at > 0 && ($now - $created_at) < $grace_seconds) {
                $results['protected']++;
                continue;
            }

            if (BitStream_Content_Display::is_attachment_used($attachment_id)) {
                $results['protected']++;
                continue;
            }

            $results['candidates']++;

            if ($perform_delete) {
                $deleted = wp_delete_attachment($attachment_id, true);
                if ($deleted) {
                    $results['deleted']++;
                    if (count($results['deleted_items']) < 20) {
                        $results['deleted_items'][] = $attachment_id;
                    }
                }
                else {
                    $results['errors']++;
                }
            }
        }

        // Clean up temporary upload chunks older than 24 hours
        $uploads_dir = wp_upload_dir();
        if (empty($uploads_dir['error'])) {
            $chunks_dir = trailingslashit($uploads_dir['basedir']) . 'bitstream-chunks';
            if (file_exists($chunks_dir) && is_dir($chunks_dir)) {
                $user_dirs = glob(trailingslashit($chunks_dir) . '*', GLOB_ONLYDIR);
                if ($user_dirs) {
                    foreach ($user_dirs as $user_dir) {
                        $upload_dirs = glob(trailingslashit($user_dir) . '*', GLOB_ONLYDIR);
                        if ($upload_dirs) {
                            foreach ($upload_dirs as $upload_dir_path) {
                                $files = glob(trailingslashit($upload_dir_path) . '*.part');
                                $all_deleted = true;
                                if ($files) {
                                    foreach ($files as $file) {
                                        if (file_exists($file)) {
                                            $mtime = filemtime($file);
                                            if ($mtime && ($now - $mtime) > DAY_IN_SECONDS) {
                                                if ($perform_delete) {
                                                    @unlink($file);
                                                }
                                            } else {
                                                $all_deleted = false;
                                            }
                                        }
                                    }
                                }
                                // If performing delete and all chunks in this folder were deleted/old, remove folder
                                if ($perform_delete && $all_deleted) {
                                    $remaining = glob(trailingslashit($upload_dir_path) . '*');
                                    if (empty($remaining)) {
                                        @rmdir($upload_dir_path);
                                    }
                                }
                            }
                        }
                        // Remove user directory if empty
                        if ($perform_delete) {
                            $remaining_uploads = glob(trailingslashit($user_dir) . '*');
                            if (empty($remaining_uploads)) {
                                @rmdir($user_dir);
                            }
                        }
                    }
                }
            }
        }

        wp_reset_postdata();

        return $results;
    }

    /**
     * Weekly automated cleanup job.
     */
    public function run_weekly_media_cleanup()
    {
        $results = $this->run_bitstream_media_cleanup(true);
        update_option('bitstream_last_weekly_media_cleanup', [
            'timestamp' => time(),
            'scanned' => intval($results['scanned'] ?? 0),
            'candidates' => intval($results['candidates'] ?? 0),
            'deleted' => intval($results['deleted'] ?? 0),
            'protected' => intval($results['protected'] ?? 0),
            'errors' => intval($results['errors'] ?? 0),
        ], false);
    }


    /**
     * Perform the complete BitStream reset.
     */
    public function perform_bitstream_reset()
    {
        global $wpdb;

        // 1. Delete every bit, whatever its status (including the Trash), then the media that
        //    belonged to bits or was uploaded through BitStream — unless another post still uses it.
        $bit_ids = get_posts([
            'post_type'      => 'bit',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'post_status'    => array_keys(get_post_stati()),
        ]);

        $media_ids = $this->bitstream_media_ids(array_keys(get_post_stati()));

        foreach ($bit_ids as $post_id) {
            wp_delete_post((int) $post_id, true);
        }

        // 2. Delete that media unless something other than a bit uses it.
        foreach ($media_ids as $attachment_id) {
            if (get_post($attachment_id) && !BitStream_Content_Display::is_attachment_used($attachment_id)) {
                wp_delete_attachment($attachment_id, true);
            }
        }

        // 3. Share images, BitStream's post meta, per-user data (moods, counts) and every setting.
        BitStream_Ajax_Handlers::clear_all_share_images();
        foreach (['_bitstream_uploaded_via_composer', '_bitstream_upload_created_at', '_bitstream_attachment_id', '_bitstream_attachment_ids'] as $meta_key) {
            $wpdb->delete($wpdb->postmeta, ['meta_key' => $meta_key], ['%s']);
        }
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '\\_bitstream\\_%'");

        // 4. Delete BitStream options and cached data.
        $option_names = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'bitstream\\_%' OR option_name LIKE '\\_transient\\_bitstream\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bitstream\\_%'"
        );
        foreach ($option_names as $option) {
            delete_option($option);
        }

        // 5. Delete BitStream artwork directory
        $upload_dir = wp_upload_dir();
        $artwork_dir = $upload_dir['basedir'] . '/bitstream-artwork';

        if (is_dir($artwork_dir)) {
            $files = glob($artwork_dir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($artwork_dir);
        }

        // 6. Clear scheduled events (the weekly cleanup is scheduled again on the next page load).
        bitstream_unschedule_events();

        // 7. Re-import default ReBit mappings (virgin install state)
        BitStream_ReBit_Mappings::import_default_mappings();

        // 8. Flush rewrite rules
        flush_rewrite_rules();
    }


    /**
     * Admin notice for permalink issues
     */
    public function permalink_admin_notice()
    {
        if (!current_user_can('manage_options'))
            return;

        // Check if we need to flush permalinks due to debug request
        if (isset($_GET['bitstream_debug']) && $_GET['bitstream_debug'] === 'flush_rewrite') {
            flush_rewrite_rules();
            update_option('bitstream_permalinks_flushed', BITSTREAM_VERSION);
            echo '<div class="notice notice-success is-dismissible">';
            echo '<p><strong>BitStream:</strong> Rewrite rules have been flushed. Permalinks should now work properly.</p>';
            echo '</div>';
            return;
        }

        if (get_option('bitstream_permalinks_flushed') !== BITSTREAM_VERSION) {
            echo '<div class="notice notice-warning is-dismissible">';
            echo '<p><strong>BitStream:</strong> Permalink issues detected after plugin update. ';
            echo '<button type="button" class="button button-primary" onclick="bitstreamFlushPermalinks()">Fix Permalinks</button> ';
            echo 'or go to <a href="' . admin_url('options-permalink.php') . '">Settings > Permalinks</a> and click "Save Changes".</p>';
            echo '</div>';

            // Add JavaScript for AJAX call
            echo '<script>
            function bitstreamFlushPermalinks() {
                const button = event.target;
                button.disabled = true;
                button.textContent = "Fixing...";
                
                const formData = new FormData();
                formData.append("action", "bitstream_flush_permalinks");
                formData.append("nonce", "' . wp_create_nonce('flush_permalinks') . '");
                
                fetch("' . admin_url('admin-ajax.php') . '", {
                    method: "POST",
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        button.textContent = "Fixed!";
                        setTimeout(() => location.reload(), 1000);
                    } else {
                        button.textContent = "Error - Try Settings > Permalinks";
                        button.disabled = false;
                        console.error("BitStream permalink flush error:", data.data);
                    }
                })
                .catch(error => {
                    button.textContent = "Error - Try Settings > Permalinks";
                    button.disabled = false;
                    console.error("BitStream permalink flush error:", error);
                });
            }
            </script>';
        }
    }

    /**
     * AJAX handler to flush permalinks
     */
    public function flush_permalinks_ajax()
    {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['nonce'] ?? '', 'flush_permalinks')) {
            wp_send_json_error('Unauthorized');
        }

        flush_rewrite_rules();
        update_option('bitstream_permalinks_flushed', BITSTREAM_VERSION);
        wp_send_json_success('Permalinks flushed successfully');
    }

    /**
     * Enhanced ReBit mappings admin page with improved UX
     */
    public function rebit_mappings_page()
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have sufficient permissions to access this page.'));
        }

        wp_enqueue_style('bitstream-css');
        wp_enqueue_script('bitstream-js');

        // Changes are saved through the AJAX handlers (bitstream_save_rebit_mapping and others).
        $mappings = BitStream_ReBit_Mappings::get_all_mappings();

        // Include the ReBit Mappings interface
        include_once BITSTREAM_PLUGIN_PATH . 'includes/admin-rebit-mappings-interface.php';
    }

    /**
     * Add quote action to post rows
     */
    public function add_quote_action($actions, $post)
    {
        if ($post->post_type === 'bit') {
            // Link to the feed page with ?quote_post_id=N so the Composer modal JS handler
            // detects the param on page load and opens the quote flow automatically.
            $feed_url = BitStream_Shortcodes::get_feed_page_url(['quote_post_id' => $post->ID]);
            $actions['quote'] = '<a href="' . esc_url($feed_url) . '">Quote</a>';
        }
        return $actions;
    }
}
