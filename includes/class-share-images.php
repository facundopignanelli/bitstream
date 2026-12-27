<?php
/**
 * Cached share images ("share as image" cards): saving the browser's PNG and clearing the
 * cache when a bit, or a bit it quotes, changes or is deleted.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Share_Images
{
    /** Largest share card image accepted from the browser (decoded bytes). */
    const MAX_SHARE_IMAGE_BYTES = 8 * MB_IN_BYTES;

    public function __construct()
    {
        add_action('wp_ajax_bitstream_save_share_image', [$this, 'handle_save_share_image']);
        add_action('post_updated', [$this, 'handle_post_updated'], 10, 3);
        add_action('save_post_bit', [$this, 'handle_save_post_bit'], 20, 3);
        add_action('before_delete_post', [$this, 'handle_before_delete_post']);
    }

    /**
     * AJAX: Accept a rendered PNG from the client, save to uploads, store URL in post meta.
     */
    public function handle_save_share_image()
    {
        try {
            check_ajax_referer('bitstream_save_share_image_nonce', 'nonce');

            if (!is_user_logged_in()) {
                wp_send_json_error('Not logged in.');
            }

            $post_id = intval($_POST['post_id'] ?? 0);
            if ($post_id <= 0) {
                wp_send_json_error('Invalid post ID.');
            }

            if (!BitStream_Bit::is_published($post_id)) {
                wp_send_json_error('Post not found.');
            }

            // The cached share image is shown to everyone: only people who can edit the bit store it.
            if (!current_user_can('edit_post', $post_id)) {
                wp_send_json_error('Insufficient permissions.', 403);
            }

            $data_url = isset($_POST['image_data']) ? sanitize_text_field(wp_unslash($_POST['image_data'])) : '';
            if ($data_url === '' || strpos($data_url, 'data:image/png;base64,') !== 0) {
                wp_send_json_error('Invalid image data.');
            }

            $base64 = substr($data_url, strlen('data:image/png;base64,'));
            if (strlen($base64) > (int) ceil(self::MAX_SHARE_IMAGE_BYTES / 3) * 4) {
                wp_send_json_error('Image is too large.');
            }
            $png = base64_decode($base64, true);
            if ($png === false || strlen($png) < 100 || strncmp($png, "\x89PNG\r\n\x1a\n", 8) !== 0) {
                wp_send_json_error('Could not decode image.');
            }
            $info = @getimagesizefromstring($png);
            if (!$info || (int) $info[2] !== IMAGETYPE_PNG) {
                wp_send_json_error('Invalid image data.');
            }

            $upload_dir = wp_upload_dir();
            $save_dir   = trailingslashit($upload_dir['basedir']) . 'bitstream-shares';
            if (!file_exists($save_dir)) {
                wp_mkdir_p($save_dir);
            }

            self::clear_share_image_cache($post_id);

            $filename = 'bit-' . $post_id . '-' . time() . '.png';
            $filepath = trailingslashit($save_dir) . $filename;
            $fileurl  = trailingslashit($upload_dir['baseurl']) . 'bitstream-shares/' . $filename;

            if (file_put_contents($filepath, $png) === false) {
                wp_send_json_error('Could not write image to disk.');
            }

            update_post_meta($post_id, '_bitstream_share_image_url', esc_url_raw($fileurl));
            update_post_meta($post_id, '_bitstream_share_image_path', wp_slash($filepath));

            wp_send_json_success(['url' => $fileurl]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not save share image.');
        }
    }

    /**
     * Remove a bit's cached share image when it is permanently deleted.
     */
    public function handle_before_delete_post($post_id)
    {
        if (get_post_type($post_id) === 'bit') {
            self::clear_share_image_cache($post_id);
        }
    }

    /**
     * Invalidate share image cache when a bit is updated.
     */
    public function handle_post_updated($post_id, $post_after, $post_before)
    {
        if (!is_object($post_after) || $post_after->post_type !== 'bit') {
            return;
        }
        self::clear_share_image_cache($post_id);
        self::clear_share_image_cache_for_quoters($post_id);
    }

    /**
     * Invalidate share image cache when a bit is saved/updated via WP Admin or hooks.
     */
    public function handle_save_post_bit($post_id, $post = null, $update = false)
    {
        if (wp_is_post_revision($post_id) || (is_object($post) && $post->post_status === 'auto-draft')) {
            return;
        }
        if ($update) {
            self::clear_share_image_cache($post_id);
            self::clear_share_image_cache_for_quoters($post_id);
        }
    }

    /**
     * Whether $path is a cached share image (uploads/bitstream-shares/bit-ID-TIME.png): the only
     * files clear_share_image_cache() may delete, whatever the post meta says.
     */
    public static function is_share_image_file($path)
    {
        $real = realpath((string) $path);
        $dir = realpath(trailingslashit(wp_upload_dir()['basedir']) . 'bitstream-shares');
        return $real !== false && $dir !== false && is_file($real)
            && strpos($real, trailingslashit($dir)) === 0
            && preg_match('/^bit-\d+-\d+\.png$/', basename($real)) === 1;
    }

    /**
     * Delete a cached share image file and its post meta.
     */
    public static function clear_share_image_cache($post_id)
    {
        $post_id = intval($post_id);
        if ($post_id <= 0) {
            return;
        }

        $path = get_post_meta($post_id, '_bitstream_share_image_path', true);
        if (!$path) {
            $url = get_post_meta($post_id, '_bitstream_share_image_url', true);
            if ($url) {
                $upload_dir = wp_upload_dir();
                if (strpos($url, $upload_dir['baseurl']) !== false) {
                    $path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $url);
                }
            }
        }

        if ($path && self::is_share_image_file($path)) {
            wp_delete_file($path);
        }
        delete_post_meta($post_id, '_bitstream_share_image_url');
        delete_post_meta($post_id, '_bitstream_share_image_path');
    }

    /**
     * Invalidate share image caches for all bits that quote the given post.
     */
    public static function clear_share_image_cache_for_quoters($quoted_post_id)
    {
        $ids = get_posts([
            'post_type'      => 'bit',
            'post_status'    => array_values(get_post_stati()),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [['key' => '_bitstream_quoted_bit', 'value' => (int) $quoted_post_id]],
        ]);
        foreach ($ids as $id) {
            self::clear_share_image_cache(intval($id));
        }
    }

    /**
     * Clear all cached share images from uploads folder and delete post meta.
     *
     * @return int Number of files deleted
     */
    public static function clear_all_share_images()
    {
        $upload_dir = wp_upload_dir();
        $save_dir = trailingslashit($upload_dir['basedir']) . 'bitstream-shares';
        $count = 0;

        if (file_exists($save_dir) && is_dir($save_dir)) {
            $files = glob(trailingslashit($save_dir) . '*.png');
            if ($files) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        wp_delete_file($file);
                        $count++;
                    }
                }
            }
        }

        delete_post_meta_by_key('_bitstream_share_image_url');
        delete_post_meta_by_key('_bitstream_share_image_path');

        return $count;
    }
}
