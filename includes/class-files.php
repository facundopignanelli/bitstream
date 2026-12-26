<?php
/**
 * File work WordPress has no direct function for: upload chunks and empty folders.
 * Everything else uses WordPress's own functions (wp_delete_file(), wp_handle_upload()…).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Files
{
    /** Delete a folder if it is empty; anything else is left alone. */
    public static function remove_empty_folder($dir)
    {
        if (is_dir($dir) && !is_link($dir)) {
            // The direct method, not WP_Filesystem(): that can need FTP credentials, which background
            // and AJAX requests cannot ask for. BitStream made these folders itself, with PHP.
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            (new WP_Filesystem_Direct(null))->rmdir($dir);
        }
    }

    /**
     * `upload_dir` filter that puts an upload in $dir instead of this month's uploads folder.
     * Add and remove it around one wp_handle_upload() call.
     */
    public static function folder_filter($dir)
    {
        return static function ($uploads) use ($dir) {
            $uploads['path'] = $dir;
            return $uploads;
        };
    }

    /**
     * wp_handle_upload() overrides for one part of a chunked upload, saved as exactly $name
     * (sending a part again replaces it). A part is not a complete file, so its type can only be
     * checked once they are joined.
     */
    public static function part_overrides($name)
    {
        return [
            'test_form' => false,
            'test_type' => false,
            'unique_filename_callback' => static function () use ($name) {
                return $name;
            },
        ];
    }

    /**
     * Join files into one, in order. One part is in memory at a time, never the whole file: a
     * video can be larger than PHP's memory.
     *
     * @param string[] $parts Paths, in order.
     * @param string   $dest  Path of the file to write.
     * @return bool
     */
    public static function join(array $parts, $dest)
    {
        if (file_put_contents($dest, '') === false) {
            return false;
        }
        foreach ($parts as $part) {
            $data = is_file($part) ? file_get_contents($part) : false;
            if ($data === false || file_put_contents($dest, $data, FILE_APPEND) !== strlen($data)) {
                return false;
            }
        }
        return true;
    }
}
