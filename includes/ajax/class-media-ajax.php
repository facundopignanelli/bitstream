<?php
/**
 * AJAX endpoints for media: uploads (whole and chunked), attachment data for the composer,
 * and cropping (including a rebit's link image).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Media_Ajax
{
    public function __construct()
    {
        add_action('wp_ajax_bitstream_upload_media', [$this, 'handle_upload_media']);
        add_action('wp_ajax_bitstream_upload_media_chunk', [$this, 'handle_upload_media_chunk']);
        add_action('wp_ajax_bitstream_get_attachment_data', [$this, 'handle_get_attachment_data']);
        add_action('wp_ajax_bitstream_prepare_rebit_image_for_crop', [$this, 'handle_prepare_rebit_image_for_crop']);
        add_action('wp_ajax_bitstream_crop_media', [$this, 'handle_crop_media']);
    }

    /**
     * Return a friendlier message for PHP upload errors.
     *
     * @param int $error_code PHP UPLOAD_ERR_* code.
     * @return string
     */
    private function get_upload_error_message($error_code)
    {
        switch ((int) $error_code) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'This file is larger than the site upload limit.';
            case UPLOAD_ERR_PARTIAL:
                return 'Upload interrupted before the file finished sending. Try again on a steadier connection or choose a smaller image.';
            case UPLOAD_ERR_NO_FILE:
                return 'No file uploaded.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'Server upload folder is missing.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Server could not save the uploaded file.';
            case UPLOAD_ERR_EXTENSION:
                return 'Upload stopped by a server extension.';
            default:
                return 'Upload failed.';
        }
    }

    /**
     * Unfinished uploads sit in the public uploads folder: keep them from being listed (an empty
     * index.php in each folder above the random upload ids) or served at all where the server
     * reads .htaccess (Apache, LiteSpeed).
     */
    private static function protect_chunk_folders($root, $user_dir)
    {
        foreach ([$root, $user_dir] as $dir) {
            if (!file_exists($dir . '/index.php')) {
                @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
            }
        }
        if (!file_exists($root . '/.htaccess')) {
            @file_put_contents($root . '/.htaccess', "# BitStream: unfinished uploads are never served.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
    }

    /**
     * Before a new chunked upload: removes this user's unfinished uploads untouched for a day and
     * says whether another may start (at most MAX_PARALLEL_UPLOADS active in the last hour), so
     * abandoned or parallel uploads cannot fill the disk between weekly cleanups.
     *
     * @param string $user_dir uploads/bitstream-chunks/{user_id}
     * @return bool
     */
    private static function prepare_chunk_slot($user_dir)
    {
        $active = 0;
        foreach ((array) glob(trailingslashit($user_dir) . '*', GLOB_ONLYDIR) as $dir) {
            $parts = (array) glob(trailingslashit($dir) . '*.part');
            $latest = (int) @filemtime($dir);
            foreach ($parts as $part) {
                $latest = max($latest, (int) @filemtime($part));
            }
            if ($latest && (time() - $latest) > DAY_IN_SECONDS) {
                foreach ($parts as $part) {
                    @unlink($part);
                }
                @rmdir($dir);
                continue;
            }
            // Uploads that stopped (e.g. a lost connection) no longer count after an hour.
            if ((time() - $latest) <= HOUR_IN_SECONDS) {
                $active++;
            }
        }
        return $active < BitStream_Media::MAX_PARALLEL_UPLOADS;
    }

    /**
     * Handle media upload for composer drag-and-drop
     */
    public function handle_upload_media()
    {
        try {
            check_ajax_referer('bitstream_media_upload_nonce', 'nonce');

            if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            if (empty($_FILES['media'])) {
                wp_send_json_error('No file uploaded.');
            }

            if (!empty($_FILES['media']['error'])) {
                wp_send_json_error($this->get_upload_error_message($_FILES['media']['error']));
            }

            // Ensure filename has a valid extension matching its MIME type if missing
            if (!empty($_FILES['media']['name'])) {
                $_FILES['media']['name'] = BitStream_Media::filename_with_extension($_FILES['media']['name'], $_FILES['media']['type'] ?? '');
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            if (!empty($_FILES['media']['size']) && (int) $_FILES['media']['size'] > BitStream_Media::max_upload_bytes()) {
                wp_send_json_error(BitStream_Media::upload_too_large_message());
            }

            $upload_overrides = [
                'test_form' => false,
                // The composer takes photos and videos only.
                'mimes' => BitStream_Media::allowed_media_mimes(),
            ];

            $uploaded_file = wp_handle_upload($_FILES['media'], $upload_overrides);
            if (isset($uploaded_file['error'])) {
                wp_send_json_error($uploaded_file['error']);
            }

            wp_send_json_success(BitStream_Media::attachment_payload(BitStream_Media::create_attachment($uploaded_file['file'])));
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Upload failed.');
        }
    }

    /**
     * Handle chunked media uploads for mobile browsers and flaky multipart requests.
     */
    public function handle_upload_media_chunk()
    {
        try {
            check_ajax_referer('bitstream_media_upload_nonce', 'nonce');

            if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $chunk_file = !empty($_FILES['chunk']) ? $_FILES['chunk'] : (!empty($_FILES['chunk_data']) ? $_FILES['chunk_data'] : null);
            if (!$chunk_file) {
                wp_send_json_error('No upload chunk received.');
            }

            if (!empty($chunk_file['error'])) {
                wp_send_json_error($this->get_upload_error_message($chunk_file['error']));
            }

            $upload_id = sanitize_key(wp_unslash($_POST['upload_id'] ?? ''));
            $chunk_index = isset($_POST['chunk_index']) ? intval($_POST['chunk_index']) : -1;
            $total_chunks = isset($_POST['total_chunks']) ? intval($_POST['total_chunks']) : 0;
            $filename = sanitize_file_name(wp_unslash($_POST['filename'] ?? ''));

            if (empty($upload_id) || empty($filename) || $chunk_index < 0 || $total_chunks <= 0 || $total_chunks > 1000 || $chunk_index >= $total_chunks) {
                wp_send_json_error('Invalid upload chunk.');
            }

            $uploads = wp_upload_dir();
            if (!empty($uploads['error'])) {
                wp_send_json_error($uploads['error']);
            }

            $chunk_dir = trailingslashit($uploads['basedir']) . 'bitstream-chunks/' . get_current_user_id() . '/' . $upload_id;
            if ($chunk_index === 0 && !is_dir($chunk_dir) && !self::prepare_chunk_slot(dirname($chunk_dir))) {
                wp_send_json_error('Too many uploads in progress. Please wait for them to finish.');
            }
            if (!wp_mkdir_p($chunk_dir)) {
                wp_send_json_error('Could not prepare upload folder.');
            }
            if ($chunk_index === 0) {
                self::protect_chunk_folders(trailingslashit($uploads['basedir']) . 'bitstream-chunks', dirname($chunk_dir));
            }

            $chunk_path = trailingslashit($chunk_dir) . sprintf('%06d.part', $chunk_index);
            if (!move_uploaded_file($chunk_file['tmp_name'], $chunk_path)) {
                wp_send_json_error('Could not save upload chunk.');
            }

            // Chunks get around PHP's per-request limit, so the total size is checked here.
            $received = 0;
            foreach ((array) glob(trailingslashit($chunk_dir) . '*.part') as $part) {
                $received += (int) @filesize($part);
            }
            if ($received > BitStream_Media::max_upload_bytes()) {
                foreach ((array) glob(trailingslashit($chunk_dir) . '*.part') as $part) {
                    @unlink($part);
                }
                @rmdir($chunk_dir);
                wp_send_json_error(BitStream_Media::upload_too_large_message());
            }

            for ($index = 0; $index < $total_chunks; $index++) {
                if (!file_exists(trailingslashit($chunk_dir) . sprintf('%06d.part', $index))) {
                    wp_send_json_success([
                        'partial' => true,
                        'chunk_index' => $chunk_index,
                    ]);
                }
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            $mime = sanitize_mime_type(wp_unslash($_POST['mime'] ?? $_POST['mime_type'] ?? ''));

            // Ensure filename has an extension before creating temp file and sideloading
            $filename = BitStream_Media::filename_with_extension($filename, $mime);

            $assembled_path = wp_tempnam($filename);
            if (!$assembled_path) {
                wp_send_json_error('Could not prepare uploaded file.');
            }

            $out = fopen($assembled_path, 'wb');
            if (!$out) {
                @unlink($assembled_path);
                wp_send_json_error('Could not assemble uploaded file.');
            }

            for ($index = 0; $index < $total_chunks; $index++) {
                $part_path = trailingslashit($chunk_dir) . sprintf('%06d.part', $index);
                $in = fopen($part_path, 'rb');
                if (!$in) {
                    fclose($out);
                    @unlink($assembled_path);
                    wp_send_json_error('Could not read upload chunk.');
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
            fclose($out);

            for ($index = 0; $index < $total_chunks; $index++) {
                @unlink(trailingslashit($chunk_dir) . sprintf('%06d.part', $index));
            }
            @rmdir($chunk_dir);

            $file_array = [
                'name' => $filename,
                'type' => $mime,
                'tmp_name' => $assembled_path,
                'error' => 0,
                'size' => filesize($assembled_path),
            ];

            $uploaded_file = wp_handle_sideload($file_array, [
                'test_form' => false,
                'mimes' => BitStream_Media::allowed_media_mimes(),
            ]);

            if (isset($uploaded_file['error'])) {
                @unlink($assembled_path);
                wp_send_json_error($uploaded_file['error']);
            }

            wp_send_json_success(BitStream_Media::attachment_payload(BitStream_Media::create_attachment($uploaded_file['file'])));
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Upload failed.');
        }
    }

    /**
     * Fetch metadata for a given attachment ID.
     */
    public function handle_get_attachment_data()
    {
        try {
            check_ajax_referer('bitstream_media_upload_nonce', 'nonce');

            if (!current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $attachment_id = isset($_POST['attachment_id']) ? intval($_POST['attachment_id']) : 0;
            if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment') {
                wp_send_json_error('Invalid attachment ID.');
            }
            if (!current_user_can('read_post', $attachment_id)) {
                wp_send_json_error('Insufficient permissions.');
            }

            wp_send_json_success(BitStream_Media::attachment_payload($attachment_id));
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not get attachment data.');
        }
    }

    /**
     * Import a remote ReBit image URL as an attachment so it can be cropped.
     */
    public function handle_prepare_rebit_image_for_crop()
    {
        try {
            check_ajax_referer('bitstream_media_upload_nonce', 'nonce');

            if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $image_url = esc_url_raw(wp_unslash($_POST['image_url'] ?? ''));
            if (empty($image_url) || !filter_var($image_url, FILTER_VALIDATE_URL)) {
                wp_send_json_error('A valid image URL is required.');
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            $tmp_file = download_url($image_url, 20);
            if (is_wp_error($tmp_file)) {
                wp_send_json_error('Could not download image for cropping.');
            }

            $parsed_path = wp_parse_url($image_url, PHP_URL_PATH);
            $filename = $parsed_path ? wp_basename($parsed_path) : '';
            if (empty($filename) || strpos($filename, '.') === false) {
                $filename = 'bitstream-rebit-image.jpg';
            }

            $file_array = [
                'name' => sanitize_file_name($filename),
                'tmp_name' => $tmp_file,
            ];

            $attachment_id = media_handle_sideload($file_array, 0, 'BitStream ReBit image');
            if (is_wp_error($attachment_id) || !$attachment_id) {
                @unlink($tmp_file);
                wp_send_json_error('Could not prepare image for cropping.');
            }

            if (!wp_attachment_is_image($attachment_id)) {
                wp_delete_attachment($attachment_id, true);
                wp_send_json_error('The fetched URL is not a valid image.');
            }

            BitStream_Media::mark_as_bitstream_media($attachment_id);

            wp_send_json_success(BitStream_Media::attachment_payload($attachment_id));
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not prepare image for cropping.');
        }
    }

    /**
     * Handle cropping an existing attachment image and replacing the file
     */
    public function handle_crop_media()
    {
        try {
            check_ajax_referer('bitstream_media_crop_nonce', 'nonce');

            if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $attachment_id = BitStream_Media::get_valid_attachment_id($_POST['attachment_id'] ?? 0);
            if ($attachment_id <= 0 || !wp_attachment_is_image($attachment_id)) {
                wp_send_json_error('Invalid image attachment.');
            }

            $crop_x = isset($_POST['crop_x']) ? intval($_POST['crop_x']) : 0;
            $crop_y = isset($_POST['crop_y']) ? intval($_POST['crop_y']) : 0;
            $crop_w = isset($_POST['crop_w']) ? intval($_POST['crop_w']) : 0;
            $crop_h = isset($_POST['crop_h']) ? intval($_POST['crop_h']) : 0;

            if ($crop_w <= 1 || $crop_h <= 1) {
                wp_send_json_error('Crop area is too small.');
            }

            require_once ABSPATH . 'wp-admin/includes/image.php';

            $file_path = get_attached_file($attachment_id);
            if (!$file_path || !file_exists($file_path)) {
                wp_send_json_error('Image file not found.');
            }

            $editor = wp_get_image_editor($file_path);
            if (is_wp_error($editor)) {
                wp_send_json_error('Unable to load image editor.');
            }

            // Adjust crop coordinates if the client cropper displayed a scaled/preview sub-size
            $display_w = isset($_POST['display_w']) ? intval($_POST['display_w']) : 0;
            $display_h = isset($_POST['display_h']) ? intval($_POST['display_h']) : 0;
            if ($display_w > 0 && $display_h > 0) {
                $orig_size = $editor->get_size();
                if (!empty($orig_size['width']) && !empty($orig_size['height'])) {
                    $scale_x = $orig_size['width'] / $display_w;
                    $scale_y = $orig_size['height'] / $display_h;
                    $crop_x = (int)round($crop_x * $scale_x);
                    $crop_y = (int)round($crop_y * $scale_y);
                    $crop_w = (int)round($crop_w * $scale_x);
                    $crop_h = (int)round($crop_h * $scale_y);
                }
            }

            $editor->crop($crop_x, $crop_y, $crop_w, $crop_h);
            
            // Generate a new filename for the crop to avoid affecting other posts
            // Prefix with 'crop-' to avoid Windows path corruption when filenames start with digits
            $info = pathinfo($file_path);
            $ext = strtolower($info['extension'] ?? 'jpg');
            if (in_array($ext, ['heic', 'heif'], true)) {
                $ext = 'jpg';
            }
            $new_filename = 'crop-' . $info['filename'] . '-' . time() . '.' . $ext;
            $new_file_path = trailingslashit($info['dirname']) . $new_filename;

            $saved = $editor->save($new_file_path);
            if (is_wp_error($saved)) {
                wp_send_json_error('Could not save cropped image.');
            }

            // A new attachment for the cropped image (saved next to the original).
            try {
                $new_attachment_id = BitStream_Media::create_attachment($saved['path'] ?? $new_file_path);
            } catch (Exception $e) {
                wp_send_json_error('Could not create cropped attachment.');
            }

            // Copy alt text from original
            $alt_text = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
            if ($alt_text) {
                update_post_meta($new_attachment_id, '_wp_attachment_image_alt', $alt_text);
            }

            // Check if we should delete the original to save space
            // Only delete if it was a temporary upload via composer and NOT used elsewhere
            $was_temp = get_post_meta($attachment_id, '_bitstream_uploaded_via_composer', true);
            if ($was_temp && current_user_can('delete_post', $attachment_id) && !BitStream_Media::is_attachment_used($attachment_id)) {
                wp_delete_attachment($attachment_id, true);
            }

            wp_send_json_success(array_merge(BitStream_Media::attachment_payload($new_attachment_id), [
                'cache_buster' => time(),
            ]));
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Crop failed.');
        }
    }
}
