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
            // WP_Filesystem can need FTP credentials, which background and AJAX requests cannot ask for.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
            @rmdir($dir);
        }
    }

    /**
     * Save one part of a chunked upload, exactly at $dir/$name (sending a part again replaces it).
     *
     * @param array  $file One entry of $_FILES.
     * @param string $dir  Existing folder.
     * @param string $name File name.
     * @return bool
     */
    public static function save_uploaded_part(array $file, $dir, $name)
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';

        $to_dir = static function ($uploads) use ($dir) {
            $uploads['path'] = $dir;
            return $uploads;
        };
        $file['name'] = $name;

        add_filter('upload_dir', $to_dir, PHP_INT_MAX);
        // A part is not a complete file, so its type can only be checked once they are joined.
        $saved = wp_handle_upload($file, [
            'test_form' => false,
            'test_type' => false,
            'unique_filename_callback' => static function () use ($name) {
                return $name;
            },
        ]);
        remove_filter('upload_dir', $to_dir, PHP_INT_MAX);

        return empty($saved['error']) && !empty($saved['file']);
    }

    /**
     * Join files into one, in order. They are streamed: a video can be larger than PHP's memory,
     * and WP_Filesystem only reads and writes whole files.
     *
     * @param string[] $parts Paths, in order.
     * @param string   $dest  Path of the file to write.
     * @return bool
     */
    public static function join(array $parts, $dest)
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        $out = fopen($dest, 'wb');
        if (!$out) {
            return false;
        }
        $ok = true;
        foreach ($parts as $part) {
            $in = fopen($part, 'rb');
            if (!$in) {
                $ok = false;
                break;
            }
            $ok = stream_copy_to_stream($in, $out) !== false;
            fclose($in);
            if (!$ok) {
                break;
            }
        }
        return fclose($out) && $ok;
        // phpcs:enable
    }
}
