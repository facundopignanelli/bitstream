<?php
/**
 * Removing BitStream's data: on uninstall (uninstall.php) and, in part, for Settings → Advanced → Reset.
 *
 * Deleting the plugin removes its settings, caches, temporary files, per-user data and scheduled
 * events, but keeps the bits themselves and their media: they are the site's content, and
 * installing BitStream again shows them as before. Settings → Advanced → Reset removes those too.
 *
 * This file must not need the rest of the plugin: uninstall.php loads it with WordPress only
 * (plus the classes named in uninstall.php).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Uninstaller
{
    /** Everything BitStream (any version) stores about a user. */
    const USER_META = ['_bitstream_custom_moods', '_bitstream_draft_count', '_bitstream_scheduled_count'];

    /** Folders in uploads/ that hold only data BitStream can rebuild (share images, unfinished uploads). */
    const CACHE_FOLDERS = ['bitstream-shares', 'bitstream-chunks'];

    /**
     * Delete the plugin's data on every site of the network (or this site), keeping bits and their media.
     */
    public static function uninstall()
    {
        if (is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
                switch_to_blog((int) $site_id);
                self::remove_site_data();
                restore_current_blog();
            }
        } else {
            self::remove_site_data();
        }

        self::remove_user_data();
    }

    /**
     * BitStream's per-user data: custom moods, draft and scheduled counts. User meta is shared by
     * every site of a network.
     */
    public static function remove_user_data()
    {
        foreach (self::USER_META as $key) {
            delete_metadata('user', 0, $key, '', true);
        }
    }

    /**
     * The current site's settings, caches and temporary files (not its bits or media).
     */
    public static function remove_site_data()
    {
        global $wpdb;

        self::unschedule_events();

        // Settings, push subscriptions and keys, ReBit mappings, colours, logs and every cached value.
        $option_names = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'bitstream\\_%' OR option_name LIKE '\\_transient\\_bitstream\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bitstream\\_%'"
        );
        foreach ($option_names as $option) {
            delete_option($option);
        }

        // Cached share images (the files and the meta pointing at them), unfinished uploads.
        BitStream_Share_Images::clear_all_share_images();
        $uploads = wp_upload_dir(null, false);
        if (empty($uploads['error'])) {
            foreach (self::CACHE_FOLDERS as $folder) {
                self::delete_folder(trailingslashit($uploads['basedir']) . $folder);
            }
        }

        // The bit post type and BitStream's addresses go: WordPress rebuilds its rules without them.
        delete_option('rewrite_rules');
    }

    /**
     * Remove every scheduled event BitStream creates (deactivation, Reset and uninstall).
     */
    public static function unschedule_events()
    {
        wp_clear_scheduled_hook('bitstream_weekly_media_cleanup_event');
        wp_unschedule_hook('bitstream_send_push_notifications_job');
        wp_unschedule_hook('bitstream_hashtag_index'); // BitStream_Hashtags::INDEX_HOOK (not loaded here)
        BitStream_Embeds::unschedule_events();
    }

    /**
     * Delete a folder and everything in it. Only folders directly inside uploads/ are touched.
     *
     * @param string $dir Absolute path.
     */
    private static function delete_folder($dir)
    {
        $uploads = wp_upload_dir(null, false);
        $base    = wp_normalize_path(untrailingslashit($uploads['basedir']));
        $dir     = wp_normalize_path(untrailingslashit($dir));
        if (dirname($dir) !== $base || !is_dir($dir) || is_link($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                BitStream_Files::remove_empty_folder($item->getPathname());
            } else {
                wp_delete_file($item->getPathname());
            }
        }
        BitStream_Files::remove_empty_folder($dir);
    }
}
