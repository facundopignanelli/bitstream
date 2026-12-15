<?php
/**
 * BitStream AJAX Handlers
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Ajax_Handlers
{
    /** Chunked uploads one user may have in progress at once. */
    const MAX_PARALLEL_UPLOADS = 5;

    /** Largest share card image accepted from the browser (decoded bytes). */
    const MAX_SHARE_IMAGE_BYTES = 8 * MB_IN_BYTES;

    /**
     * Keep live composer previews visually accurate while removing interactive markup
     * that can break nested form structures (comments/actions).
     */
    private function sanitize_live_preview_markup($markup)
    {
        $markup = (string)$markup;
        if ($markup === '') {
            return '';
        }

        if (!class_exists('DOMDocument')) {
            $markup = preg_replace('#<footer class="bit-card-footer"[\s\S]*?</footer>#', '', $markup);
            $markup = preg_replace('#<div[^>]*class="[^"]*bit-comments[^"]*"[^>]*>[\s\S]*</div>#', '', $markup);
            $markup = preg_replace('#<form\b[\s\S]*?</form>#i', '', $markup);
            return $markup;
        }

        $previous_state = libxml_use_internal_errors(true);

        $document = new DOMDocument();
        $wrapped_markup = '<div id="bitstream-live-preview-root">' . $markup . '</div>';
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped_markup, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $xpath = new DOMXPath($document);

        $selectors = [
            '//*[@id="bitstream-live-preview-root"]//*[contains(concat(" ", normalize-space(@class), " "), " bit-card-footer ")]'
            . ' | //*[@id="bitstream-live-preview-root"]//*[contains(concat(" ", normalize-space(@class), " "), " bit-comments ")]'
            . ' | //*[@id="bitstream-live-preview-root"]//form'
            . ' | //*[@id="bitstream-live-preview-root"]//hr',
        ];

        foreach ($selectors as $query) {
            $nodes = $xpath->query($query);
            if (!$nodes) {
                continue;
            }

            for ($index = $nodes->length - 1; $index >= 0; $index--) {
                $node = $nodes->item($index);
                if ($node && $node->parentNode) {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        $root = $document->getElementById('bitstream-live-preview-root');
        $clean_markup = '';
        if ($root) {
            foreach ($root->childNodes as $child_node) {
                $clean_markup .= $document->saveHTML($child_node);
            }
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous_state);

        return $clean_markup !== '' ? $clean_markup : $markup;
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
     * Get common AJAX data for localization
     */
    public static function get_localized_data()
    {
        return [
            'ajax_url'           => admin_url('admin-ajax.php'),
            'admin_url'          => admin_url(),
            'like_nonce'         => wp_create_nonce('bitstream_like_nonce'),
            'load_more_nonce'    => wp_create_nonce('bitstream_load_more_nonce'),
            'og_fetch_nonce'     => wp_create_nonce('bitstream_og_fetch_nonce'),
            'media_upload_nonce' => wp_create_nonce('bitstream_media_upload_nonce'),
            'media_crop_nonce'   => wp_create_nonce('bitstream_media_crop_nonce'),
            'delete_post_nonce'  => wp_create_nonce('bitstream_delete_post_nonce'),
            'composer_submit_nonce'=> wp_create_nonce('bitstream_composer_submit_nonce'),
            'feed_url'           => home_url('/bitstream/'),
            'composer_url'         => class_exists('BitStream_Shortcodes') ? BitStream_Shortcodes::get_feed_page_url() : home_url('/bitstream/'),
            'plugin_url'         => BITSTREAM_PLUGIN_URL,
            'sw_url'             => class_exists('BitStream_PWA_Manager') ? BitStream_PWA_Manager::service_worker_url() : '',
            'sw_scope'           => class_exists('BitStream_PWA_Manager') ? BitStream_PWA_Manager::service_worker_scope() : '/bitstream/',
            'max_upload_bytes'   => self::max_upload_bytes(),
            'is_logged_in'       => is_user_logged_in(),
            'vendor'             => [
                'twemoji_base'  => bitstream_vendor('twemoji', 'assets_base'),
                'emoji_data'    => bitstream_vendor_url('emoji-data', 'emoji.json'),
                'fa_icons'      => bitstream_vendor_url('fontawesome', 'icons.json'),
                'html_to_image' => bitstream_vendor_url('html-to-image', 'html-to-image.js'),
            ],
            'font_awesome'       => class_exists('BitStream_Font_Awesome') ? BitStream_Font_Awesome::client_data() : ['source' => 'bundled'],
            'save_share_image_nonce' => wp_create_nonce('bitstream_save_share_image_nonce'),
            'rebit_mappings_nonce' => wp_create_nonce('bitstream_rebit_mappings_nonce'),
            'custom_moods'       => is_user_logged_in() ? (get_user_meta(get_current_user_id(), '_bitstream_custom_moods', true) ?: []) : [],
            // Only the composer's autocomplete uses it: visitors get none, writers the 500 most used.
            'hashtags'           => (class_exists('BitStream_Content_Display') && current_user_can('edit_posts')) ? array_slice(BitStream_Content_Display::get_hashtag_counts(), 0, 500, true) : [],
            'embeds_i18n'        => ['more' => __('Show more', 'bitstream'), 'less' => __('Show less', 'bitstream')],
        ];
    }

    public function __construct()
    {
        add_action('wp_ajax_bitstream_like', [$this, 'handle_like']);
        add_action('wp_ajax_nopriv_bitstream_like', [$this, 'handle_like']);
        add_action('wp_ajax_bitstream_load_more', [$this, 'handle_load_more']);
        add_action('wp_ajax_nopriv_bitstream_load_more', [$this, 'handle_load_more']);
        add_action('wp_ajax_bitstream_fetch_og_data', [$this, 'handle_fetch_og_data']);
        add_action('wp_ajax_bitstream_render_rebit_preview', [$this, 'handle_render_rebit_preview']);
        add_action('wp_ajax_bitstream_get_quoted_bit', [$this, 'handle_get_quoted_bit']);
        add_action('wp_ajax_bitstream_submit_composer', [$this, 'handle_submit_composer']);
        add_action('wp_ajax_bitstream_upload_media', [$this, 'handle_upload_media']);
        add_action('wp_ajax_bitstream_upload_media_chunk', [$this, 'handle_upload_media_chunk']);
        add_action('wp_ajax_bitstream_prepare_rebit_image_for_crop', [$this, 'handle_prepare_rebit_image_for_crop']);
        add_action('wp_ajax_bitstream_crop_media', [$this, 'handle_crop_media']);
        add_action('wp_ajax_bitstream_delete_post', [$this, 'handle_delete_post']);
        add_action('wp_ajax_bitstream_get_draft_data', [$this, 'handle_get_draft_data']);
        add_action('wp_ajax_bitstream_get_post_data', [$this, 'handle_get_post_data']);
        add_action('wp_ajax_bitstream_get_post_edit_data', [$this, 'handle_get_post_edit_data']);
        add_action('wp_ajax_bitstream_get_quote_preview', [$this, 'handle_get_quote_preview']);
        add_action('wp_ajax_bitstream_get_attachment_data', [$this, 'handle_get_attachment_data']);
        add_action('before_delete_post', [$this, 'handle_before_delete_post']);
        add_action('wp_ajax_bitstream_save_share_image', [$this, 'handle_save_share_image']);
        add_action('wp_ajax_bitstream_save_custom_moods', [$this, 'handle_save_custom_moods']);
        add_action('wp_ajax_bitstream_save_rebit_mapping', [$this, 'handle_save_rebit_mapping']);
        add_action('wp_ajax_bitstream_delete_rebit_mapping', [$this, 'handle_delete_rebit_mapping']);
        add_action('wp_ajax_bitstream_add_rebit_preset', [$this, 'handle_add_rebit_preset']);
        add_action('wp_ajax_bitstream_reset_rebit_mappings', [$this, 'handle_reset_rebit_mappings']);
        add_action('post_updated', [$this, 'handle_post_updated'], 10, 3);
        add_action('save_post_bit', [$this, 'handle_save_post_bit'], 20, 3);
    }

    /**
     * Attach media to a Bit post for ownership tracking and cleanup.
     */
    /**
     * Attach multiple media files to a Bit post for ownership tracking and cleanup.
     */
    private function assign_attachments_to_bit($post_id, $attachment_ids)
    {
        if (empty($attachment_ids)) {
            delete_post_meta($post_id, '_bitstream_attachment_id');
            delete_post_meta($post_id, '_bitstream_attachment_ids');
            return;
        }

        if (!is_array($attachment_ids)) {
            $attachment_ids = [intval($attachment_ids)];
        }

        $valid_ids = [];
        foreach ($attachment_ids as $id) {
            $attachment_id = $this->get_valid_attachment_id($id, $post_id);
            if ($attachment_id > 0) {
                $valid_ids[] = $attachment_id;
                // Other users' media is shown but never taken over.
                if (!$this->can_claim_attachment($attachment_id, $post_id)) {
                    continue;
                }
                if ((int) get_post_field('post_parent', $attachment_id) !== (int) $post_id) {
                    wp_update_post([
                        'ID' => $attachment_id,
                        'post_parent' => $post_id,
                    ]);
                }
                delete_post_meta($attachment_id, '_bitstream_uploaded_via_composer');
                delete_post_meta($attachment_id, '_bitstream_upload_created_at');
            }
        }

        if (!empty($valid_ids)) {
            update_post_meta($post_id, '_bitstream_attachment_id', $valid_ids[0]);
            update_post_meta($post_id, '_bitstream_attachment_ids', implode(',', $valid_ids));
        } else {
            delete_post_meta($post_id, '_bitstream_attachment_id');
            delete_post_meta($post_id, '_bitstream_attachment_ids');
        }
    }

    /**
     * Legacy single-attachment helper for compatibility.
     */
    private function assign_attachment_to_bit($post_id, $attachment_id)
    {
        $this->assign_attachments_to_bit($post_id, [$attachment_id]);
    }

    /**
     * Collect possible attachment IDs referenced by a Bit (supports old and new formats).
     */
    private function collect_bit_attachment_ids($post_id)
    {
        $ids = [];

        $tracked_id = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
        if ($tracked_id > 0) {
            $ids[] = $tracked_id;
        }

        $tracked_ids_str = get_post_meta($post_id, '_bitstream_attachment_ids', true);
        if (!empty($tracked_ids_str)) {
            $tracked_ids = array_filter(array_map('intval', explode(',', $tracked_ids_str)));
            $ids = array_merge($ids, $tracked_ids);
        }

        $thumb_id = intval(get_post_thumbnail_id($post_id));
        if ($thumb_id > 0) {
            $ids[] = $thumb_id;
        }

        $children = get_children([
            'post_parent' => $post_id,
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'fields' => 'ids',
            'numberposts' => -1,
        ]);
        if (!empty($children)) {
            $ids = array_merge($ids, array_map('intval', $children));
        }

        $content = (string)get_post_field('post_content', $post_id);
        if (!empty($content)) {
            if (preg_match_all('/wp-image-([0-9]+)/', $content, $m)) {
                foreach ($m[1] as $id) {
                    $ids[] = intval($id);
                }
            }
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * Delete orphaned attachments associated with a Bit post.
     */
    private function cleanup_bit_attachments($post_id)
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'bit') {
            return;
        }

        $attachment_ids = $this->collect_bit_attachment_ids($post_id);
        if (empty($attachment_ids)) {
            return;
        }

        $excluded_reference_posts = array_values(array_unique(array_filter(array_map('intval', array_merge([$post_id], $attachment_ids)))));

        foreach ($attachment_ids as $attachment_id) {
            if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment') {
                continue;
            }

            // Only media that belongs to this bit is deleted with it, never media it borrowed.
            if ((int) get_post_field('post_parent', $attachment_id) !== (int) $post_id) {
                continue;
            }

            if (BitStream_Content_Display::is_attachment_used($attachment_id, array_merge([$post_id], $excluded_reference_posts))) {
                continue;
            }

            wp_delete_attachment($attachment_id, true);
        }
    }

    /**
     * Create a WordPress attachment from a file already moved into uploads.
     *
     * @param string $file_path Absolute uploaded file path.
     * @param string $file_url Public uploaded file URL.
     * @return array Attachment response data.
     * @throws Exception When validation or attachment creation fails.
     */
    private function create_media_attachment_from_upload($file_path, $file_url)
    {
        $file_type = wp_check_filetype(basename($file_path), null);
        $mime_type = $file_type['type'];

        if (empty($mime_type) && function_exists('mime_content_type')) {
            $detected = mime_content_type($file_path);
            if (!empty($detected)) {
                $mime_type = $detected;
                $file_type['type'] = $detected;
            }
        }

        if (empty($mime_type) || (strpos($mime_type, 'image/') !== 0 && strpos($mime_type, 'video/') !== 0)) {
            @unlink($file_path);
            throw new Exception('Unsupported file format. Only images and videos are allowed.');
        }

        // Auto-convert HEIC/HEIF to full-quality JPEG so all browsers can display and crop at full resolution
        $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        if (in_array($ext, ['heic', 'heif'], true) || in_array($mime_type, ['image/heic', 'image/heif'], true)) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $editor = wp_get_image_editor($file_path);
            if (!is_wp_error($editor)) {
                $dir = pathinfo($file_path, PATHINFO_DIRNAME);
                $filename = pathinfo($file_path, PATHINFO_FILENAME);
                $jpg_path = trailingslashit($dir) . $filename . '.jpg';
                $saved = $editor->save($jpg_path, 'image/jpeg');
                if (!is_wp_error($saved) && file_exists($jpg_path)) {
                    @unlink($file_path);
                    $file_path = $jpg_path;
                    $file_url = preg_replace('/\.(heic|heif)$/i', '.jpg', $file_url);
                    $mime_type = 'image/jpeg';
                    $file_type = ['ext' => 'jpg', 'type' => 'image/jpeg'];
                }
            }
        }

        $attachment = [
            'post_mime_type' => $mime_type,
            'post_title' => sanitize_text_field(pathinfo($file_path, PATHINFO_FILENAME)),
            'post_content' => '',
            'post_status' => 'inherit',
        ];

        $attachment_id = wp_insert_attachment($attachment, $file_path);
        if (is_wp_error($attachment_id)) {
            throw new Exception('Could not create attachment.');
        }

        $attachment_data = wp_generate_attachment_metadata($attachment_id, $file_path);
        wp_update_attachment_metadata($attachment_id, $attachment_data);

        update_post_meta($attachment_id, '_bitstream_uploaded_via_composer', 1);
        update_post_meta($attachment_id, '_bitstream_upload_created_at', time());

        $preview_url = $this->get_best_preview_url($attachment_id, $file_url);
        $full_web_url = $this->get_highest_res_web_url($attachment_id, $file_url);

        return [
            'id' => $attachment_id,
            'url' => $file_url,
            'full_web_url' => $full_web_url,
            'preview_url' => $preview_url,
            'width' => !empty($attachment_data['width']) ? (int)$attachment_data['width'] : 0,
            'height' => !empty($attachment_data['height']) ? (int)$attachment_data['height'] : 0,
            'mime' => $file_type['type'],
            'edit_url' => get_edit_post_link($attachment_id, ''),
        ];
    }

    /**
     * Cleanup media when deleting bits from wp-admin flows.
     */
    public function handle_before_delete_post($post_id)
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'bit') {
            return;
        }

        $this->cleanup_bit_attachments($post_id);
        $this->clear_share_image_cache($post_id);
    }

    /**
     * Invalidate share image cache when a bit is updated.
     */
    public function handle_post_updated($post_id, $post_after, $post_before)
    {
        if (!is_object($post_after) || $post_after->post_type !== 'bit') {
            return;
        }
        $this->clear_share_image_cache($post_id);
        $this->clear_share_image_cache_for_quoters($post_id);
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
            $this->clear_share_image_cache($post_id);
            $this->clear_share_image_cache_for_quoters($post_id);
        }
    }

    /**
     * Delete a cached share image file and its post meta.
     */
    public function clear_share_image_cache($post_id)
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

        if ($path && file_exists($path)) {
            @unlink($path);
        }
        delete_post_meta($post_id, '_bitstream_share_image_url');
        delete_post_meta($post_id, '_bitstream_share_image_path');
    }

    /**
     * Invalidate share image caches for all bits that quote the given post.
     */
    public function clear_share_image_cache_for_quoters($quoted_post_id)
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_bitstream_quoted_bit' AND meta_value = %d",
            $quoted_post_id
        ));
        foreach ($ids as $id) {
            $this->clear_share_image_cache(intval($id));
        }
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

            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'bit' || $post->post_status !== 'publish') {
                wp_send_json_error('Post not found.');
            }

            // The cached share image is shown to everyone: only people who can edit the bit store it.
            if (!current_user_can('edit_post', $post_id)) {
                wp_send_json_error('Insufficient permissions.', 403);
            }

            $data_url = isset($_POST['image_data']) ? (string) wp_unslash($_POST['image_data']) : '';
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
            $info = function_exists('getimagesizefromstring') ? @getimagesizefromstring($png) : false;
            if (!$info || (int) $info[2] !== IMAGETYPE_PNG) {
                wp_send_json_error('Invalid image data.');
            }

            $upload_dir = wp_upload_dir();
            $save_dir   = trailingslashit($upload_dir['basedir']) . 'bitstream-shares';
            if (!file_exists($save_dir)) {
                wp_mkdir_p($save_dir);
            }

            $this->clear_share_image_cache($post_id);

            $filename = 'bit-' . $post_id . '-' . time() . '.png';
            $filepath = trailingslashit($save_dir) . $filename;
            $fileurl  = trailingslashit($upload_dir['baseurl']) . 'bitstream-shares/' . $filename;

            if (file_put_contents($filepath, $png) === false) {
                wp_send_json_error('Could not write image to disk.');
            }

            update_post_meta($post_id, '_bitstream_share_image_url', esc_url_raw($fileurl));
            update_post_meta($post_id, '_bitstream_share_image_path', $filepath);

            wp_send_json_success(['url' => $fileurl]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not save share image.');
        }
    }

    /**
     * Normalize an attachment ID and check the current user may show it in a bit.
     *
     * Like the WordPress media library, users may reference any attachment they can read;
     * taking ownership of one (re-parenting, deleting) needs can_claim_attachment().
     *
     * @param mixed $attachment_id
     * @param int   $context_post_id Bit being edited, if any.
     * @return int The attachment ID, or 0.
     */
    private function get_valid_attachment_id($attachment_id, $context_post_id = 0)
    {
        $attachment_id = intval($attachment_id);

        if ($attachment_id <= 0) {
            return 0;
        }

        $attachment_post = get_post($attachment_id);
        if (!$attachment_post || $attachment_post->post_type !== 'attachment') {
            return 0;
        }

        if (current_user_can('read_post', $attachment_id) || $this->can_claim_attachment($attachment_id, $context_post_id)) {
            return $attachment_id;
        }

        return 0;
    }

    /**
     * Whether the current user may take ownership of an attachment for a bit (attach it,
     * crop-and-replace it, let deleting the bit delete it): their own uploads (or any, for
     * editors), or attachments already attached to that bit when they can edit the bit.
     *
     * @param int $attachment_id
     * @param int $post_id Bit the attachment would belong to, if any.
     * @return bool
     */
    private function can_claim_attachment($attachment_id, $post_id = 0)
    {
        $attachment_id = intval($attachment_id);
        if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment') {
            return false;
        }
        if (current_user_can('edit_post', $attachment_id)) {
            return true;
        }
        $post_id = intval($post_id);
        return $post_id > 0
            && (int) get_post_field('post_parent', $attachment_id) === $post_id
            && current_user_can('edit_post', $post_id);
    }

    /**
     * Parse a comma-separated attachment ID list, keeping only attachments the user may use.
     *
     * @param string $raw
     * @param int    $context_post_id Bit being edited, if any.
     * @return int[]
     */
    private function parse_attachment_ids($raw, $context_post_id = 0)
    {
        $ids = [];
        foreach (explode(',', (string) $raw) as $id) {
            $valid = $this->get_valid_attachment_id($id, $context_post_id);
            if ($valid > 0 && !in_array($valid, $ids, true)) {
                $ids[] = $valid;
            }
        }
        return $ids;
    }

    /**
     * Extract a YouTube video ID from a URL.
     */
    private function get_youtube_video_id_from_url($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }

        $parts = wp_parse_url($url);
        if (empty($parts['host'])) {
            return '';
        }

        $host = strtolower((string)$parts['host']);
        $path = isset($parts['path']) ? trim((string)$parts['path'], '/') : '';
        $query = [];
        if (!empty($parts['query'])) {
            parse_str((string)$parts['query'], $query);
        }

        $video_id = '';

        if (strpos($host, 'youtu.be') !== false) {
            $video_id = $path;
        }
        elseif (strpos($host, 'youtube.com') !== false || strpos($host, 'youtube-nocookie.com') !== false) {
            if (!empty($query['v'])) {
                $video_id = (string)$query['v'];
            }
            elseif (preg_match('#^(?:embed|shorts|live)/([A-Za-z0-9_-]{11})#', $path, $m)) {
                $video_id = $m[1];
            }
        }

        $video_id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$video_id);
        if (strlen($video_id) > 11) {
            $video_id = substr($video_id, 0, 11);
        }

        return (strlen($video_id) === 11) ? $video_id : '';
    }

    /**
     * Store the embed card for a rebit (social post, video, music, bit or article).
     * Returns the card, or null for plain links (which keep the OG link card).
     */
    private function attach_embed_card($post_id, $url)
    {
        if (!class_exists('BitStream_Embeds')) {
            return null;
        }
        return BitStream_Embeds::attach_to_post($post_id, $url);
    }

    /**
     * Resolve embeddable preview metadata for a ReBit URL.
     */
    private function get_rebit_embed_preview_data($url)
    {
        $class = class_exists('BitStream_Embeds') ? BitStream_Embeds::provider_for($url) : null;
        if (!$class && class_exists('BitStream_Embeds')) {
            // Bits on other BitStream sites and blog posts are found by reading the page.
            $card = BitStream_Embeds::fetch_card($url);
            if ($card) {
                return [
                    'is_embeddable' => true,
                    'embed_type' => $card['provider'],
                    'embed_url' => $url,
                ];
            }
        }
        if (!$class) {
            return [
                'is_embeddable' => false,
                'embed_type' => '',
                'embed_url' => '',
            ];
        }
        $type = strtolower(str_replace('BitStream_Embed_Provider_', '', $class));
        if ($class === 'BitStream_Embed_Provider_OEmbed') {
            $type = (string) BitStream_Embed_Provider_OEmbed::service($url);
        }
        return [
            'is_embeddable' => true,
            'embed_type' => $type,
            'embed_url' => $url,
        ];
    }

    /**
     * Build media markup for Bit post content
     */
    /**
     * Build media markup for Bit post content (supports multiple media gallery)
     */
    private function build_media_markup($attachment_ids)
    {
        if (empty($attachment_ids)) {
            return '';
        }

        if (!is_array($attachment_ids)) {
            $attachment_ids = [intval($attachment_ids)];
        }
        $attachment_ids = array_values(array_filter(array_unique(array_map('intval', $attachment_ids))));

        if (empty($attachment_ids)) {
            return '';
        }

        $count = count($attachment_ids);

        if ($count === 1) {
            $attachment_id = $attachment_ids[0];
            if (wp_attachment_is('image', $attachment_id)) {
                $url = wp_get_attachment_image_url($attachment_id, 'full');
                $alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
                $buster = get_post_modified_time('U', false, $attachment_id);
                return sprintf(
                    '<img src="%s?t=%s" alt="%s" class="wp-image-%d" />',
                    esc_url($url),
                    $buster,
                    esc_attr($alt),
                    $attachment_id
                );
            }

            if (wp_attachment_is('video', $attachment_id)) {
                $video_url = wp_get_attachment_url($attachment_id);
                if ($video_url) {
                    return sprintf(
                        '<video class="bitstream-video-attachment" controls preload="metadata" playsinline controlsList="nodownload noplaybackrate" disablepictureinpicture src="%s"></video>',
                        esc_url($video_url)
                    );
                }
            }

            $file_url = wp_get_attachment_url($attachment_id);
            if ($file_url) {
                return '<p><a href="' . esc_url($file_url) . '" target="_blank" rel="noopener">Attached media</a></p>';
            }

            return '';
        }

        // Multiple attachments: render a gallery grid
        $html = sprintf('<div class="bitstream-gallery bitstream-gallery-%d" data-attachment-ids="%s">', min(4, $count), esc_attr(implode(',', $attachment_ids)));
        
        foreach ($attachment_ids as $index => $attachment_id) {
            $is_hidden = $index >= 4;
            $class = 'bitstream-gallery-item';
            if ($is_hidden) {
                $class .= ' bitstream-gallery-item-hidden';
            }
            
            $item_html = '';
            if (wp_attachment_is('image', $attachment_id)) {
                $url = wp_get_attachment_image_url($attachment_id, 'full');
                $alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
                $buster = get_post_modified_time('U', false, $attachment_id);
                $item_html = sprintf(
                    '<img src="%s?t=%s" alt="%s" class="wp-image-%d bitstream-gallery-media" data-index="%d" data-mime="image/jpeg" />',
                    esc_url($url),
                    $buster,
                    esc_attr($alt),
                    $attachment_id,
                    $index
                );
            } elseif (wp_attachment_is('video', $attachment_id)) {
                $video_url = wp_get_attachment_url($attachment_id);
                if ($video_url) {
                    $item_html = sprintf(
                        '<div class="bitstream-gallery-video-container"><video class="bitstream-video-attachment bitstream-gallery-media" preload="metadata" playsinline controlsList="nodownload noplaybackrate" disablepictureinpicture src="%s" data-index="%d" data-mime="video/mp4"></video><div class="bitstream-gallery-video-play-overlay"><i class="fa-solid fa-play"></i></div></div>',
                        esc_url($video_url),
                        $index
                    );
                }
            } else {
                $file_url = wp_get_attachment_url($attachment_id);
                if ($file_url) {
                    $item_html = sprintf('<div class="bitstream-gallery-file-fallback"><a href="%s" target="_blank" rel="noopener">Attached media %d</a></div>', esc_url($file_url), $index + 1);
                }
            }

            if (!empty($item_html)) {
                $style = $is_hidden ? 'display: none;' : '';
                
                if ($index === 3 && $count > 4) {
                    $overlay_html = sprintf('<div class="bitstream-gallery-overlay"><span>+%d</span></div>', $count - 3);
                    $html .= sprintf('<div class="%s bitstream-gallery-item-has-overlay" style="%s" data-index="%d">%s%s</div>', esc_attr($class), $style, $index, $item_html, $overlay_html);
                } else {
                    $html .= sprintf('<div class="%s" style="%s" data-index="%d">%s</div>', esc_attr($class), $style, $index, $item_html);
                }
            }
        }
        
        $html .= '</div>';
        return $html;
    }



    /**
     * Build post status and date args from schedule form inputs
     */
    private function build_schedule_args($schedule_enabled_key, $schedule_datetime_key)
    {
        $schedule_enabled = (!empty($_POST[$schedule_enabled_key]) && $_POST[$schedule_enabled_key] === '1')
                         || (!empty($_POST['bit_schedule_enabled']) && $_POST['bit_schedule_enabled'] === '1')
                         || (!empty($_POST['rebit_schedule_enabled']) && $_POST['rebit_schedule_enabled'] === '1');

        if (!$schedule_enabled) {
            return [
                'post_status' => 'publish',
                'post_date' => current_time('mysql'),
                'post_date_gmt' => current_time('mysql', true),
                'is_scheduled' => false,
            ];
        }

        $datetime_raw = sanitize_text_field(wp_unslash($_POST[$schedule_datetime_key] ?? $_POST['bit_schedule_datetime'] ?? $_POST['rebit_schedule_datetime'] ?? ''));
        if (empty($datetime_raw)) {
            throw new Exception('Please choose a date and time to schedule this post.');
        }

        $timezone = wp_timezone();
        // The composer also sends the exact moment in UTC (from the writer's own clock); the
        // local value is read in the site's timezone only when that is missing.
        $utc_raw = sanitize_text_field(wp_unslash($_POST['bit_schedule_utc'] ?? $_POST['rebit_schedule_utc'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?Z$/', $utc_raw)) {
            $dt = new DateTime($utc_raw);
            $dt->setTimezone($timezone);
        } else {
            $dt = DateTime::createFromFormat('Y-m-d\\TH:i', $datetime_raw, $timezone);
        }
        if (!$dt) {
            throw new Exception('Invalid schedule date/time format.');
        }

        if ($dt->getTimestamp() <= time()) {
            throw new Exception('Scheduled time must be in the future.');
        }

        $dt_gmt = clone $dt;
        $dt_gmt->setTimezone(new DateTimeZone('UTC'));

        return [
            'post_status' => 'future',
            'post_date' => $dt->format('Y-m-d H:i:s'),
            'post_date_gmt' => $dt_gmt->format('Y-m-d H:i:s'),
            'is_scheduled' => true,
        ];
    }

    /**
     * Stop the request when the user may not publish (or schedule) bits, e.g. Contributors.
     *
     * @param string $post_status Status the composer is about to save.
     */
    private function ensure_can_publish($post_status)
    {
        if (!in_array($post_status, ['publish', 'future'], true)) {
            return;
        }
        $type = get_post_type_object('bit');
        $cap = ($type && !empty($type->cap->publish_posts)) ? $type->cap->publish_posts : 'publish_posts';
        if (!current_user_can($cap)) {
            wp_send_json_error(__('You do not have permission to publish. Save it as a draft instead.', 'bitstream'));
        }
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
                $ext = strtolower(pathinfo($_FILES['media']['name'], PATHINFO_EXTENSION));
                if (empty($ext) && !empty($_FILES['media']['type'])) {
                    $mime = strtolower($_FILES['media']['type']);
                    if ($mime === 'video/mp4' || strpos($mime, 'video/') === 0) {
                        $_FILES['media']['name'] .= '.mp4';
                    } elseif ($mime === 'image/jpeg') {
                        $_FILES['media']['name'] .= '.jpg';
                    } elseif ($mime === 'image/png') {
                        $_FILES['media']['name'] .= '.png';
                    } elseif ($mime === 'image/webp') {
                        $_FILES['media']['name'] .= '.webp';
                    }
                }
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            if (!empty($_FILES['media']['size']) && (int) $_FILES['media']['size'] > self::max_upload_bytes()) {
                wp_send_json_error(self::upload_too_large_message());
            }

            $upload_overrides = [
                'test_form' => false,
                // The composer takes photos and videos only.
                'mimes' => self::allowed_media_mimes(),
            ];

            $uploaded_file = wp_handle_upload($_FILES['media'], $upload_overrides);
            if (isset($uploaded_file['error'])) {
                wp_send_json_error($uploaded_file['error']);
            }

            wp_send_json_success($this->create_media_attachment_from_upload($uploaded_file['file'], $uploaded_file['url']));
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

            $chunk_path = trailingslashit($chunk_dir) . sprintf('%06d.part', $chunk_index);
            if (!move_uploaded_file($chunk_file['tmp_name'], $chunk_path)) {
                wp_send_json_error('Could not save upload chunk.');
            }

            // Chunks get around PHP's per-request limit, so the total size is checked here.
            $received = 0;
            foreach ((array) glob(trailingslashit($chunk_dir) . '*.part') as $part) {
                $received += (int) @filesize($part);
            }
            if ($received > self::max_upload_bytes()) {
                foreach ((array) glob(trailingslashit($chunk_dir) . '*.part') as $part) {
                    @unlink($part);
                }
                @rmdir($chunk_dir);
                wp_send_json_error(self::upload_too_large_message());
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
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (empty($ext) && !empty($mime)) {
                if ($mime === 'video/mp4' || strpos($mime, 'video/') === 0) {
                    $filename .= '.mp4';
                } elseif ($mime === 'image/jpeg') {
                    $filename .= '.jpg';
                } elseif ($mime === 'image/png') {
                    $filename .= '.png';
                } elseif ($mime === 'image/webp') {
                    $filename .= '.webp';
                }
            }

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
                'mimes' => self::allowed_media_mimes(),
            ]);

            if (isset($uploaded_file['error'])) {
                @unlink($assembled_path);
                wp_send_json_error($uploaded_file['error']);
            }

            wp_send_json_success($this->create_media_attachment_from_upload($uploaded_file['file'], $uploaded_file['url']));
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

            $file_url = wp_get_attachment_url($attachment_id);
            $mime_type = get_post_mime_type($attachment_id);
            $preview_url = $this->get_best_preview_url($attachment_id, $file_url);
            $full_web_url = $this->get_highest_res_web_url($attachment_id, $file_url);
            $metadata = wp_get_attachment_metadata($attachment_id);

            wp_send_json_success([
                'id' => $attachment_id,
                'url' => $file_url,
                'full_web_url' => $full_web_url,
                'preview_url' => $preview_url,
                'width' => !empty($metadata['width']) ? (int)$metadata['width'] : 0,
                'height' => !empty($metadata['height']) ? (int)$metadata['height'] : 0,
                'mime' => $mime_type,
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not get attachment data.');
        }
    }

    /**
     * Get the best preview image URL for an attachment, falling back to full/original URL.
     *
     * @param int $attachment_id
     * @param string $fallback_url
     * @return string
     */
    private function get_best_preview_url($attachment_id, $fallback_url = '')
    {
        if (empty($fallback_url)) {
            $fallback_url = wp_get_attachment_url($attachment_id);
        }

        $mime_type = get_post_mime_type($attachment_id);
        if (strpos((string)$mime_type, 'image/') !== 0) {
            return $fallback_url;
        }

        $metadata = wp_get_attachment_metadata($attachment_id);
        $best_size = '';
        if (!empty($metadata['sizes'])) {
            $sizes_to_check = ['large', 'medium_large', 'medium', 'thumbnail'];
            foreach ($sizes_to_check as $size) {
                if (isset($metadata['sizes'][$size])) {
                    $best_size = $size;
                    break;
                }
            }
        }

        if ($best_size) {
            $preview_url = wp_get_attachment_image_url($attachment_id, $best_size);
        } else {
            $preview_url = wp_get_attachment_image_url($attachment_id, 'medium');
        }

        if (!$preview_url) {
            $preview_url = wp_get_attachment_image_url($attachment_id, 'full');
        }

        return $preview_url ?: $fallback_url;
    }

    /**
     * Get the highest resolution web-compatible image URL for cropping and full display.
     *
     * @param int $attachment_id
     * @param string $fallback_url
     * @return string
     */
    private function get_highest_res_web_url($attachment_id, $fallback_url = '')
    {
        if (empty($fallback_url)) {
            $fallback_url = wp_get_attachment_url($attachment_id);
        }

        $mime_type = get_post_mime_type($attachment_id);
        if (strpos((string)$mime_type, 'image/') !== 0) {
            return $fallback_url;
        }

        // Standard web formats are natively viewable at full resolution
        $path = (string)parse_url($fallback_url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return $fallback_url;
        }

        // For HEIC or non-web formats, find the largest generated JPEG sub-size
        $metadata = wp_get_attachment_metadata($attachment_id);
        if (!empty($metadata['sizes'])) {
            $high_res_sizes = ['scaled', '2048x2048', '1536x1536', 'large', 'medium_large', 'medium'];
            foreach ($high_res_sizes as $size) {
                if (isset($metadata['sizes'][$size])) {
                    $url = wp_get_attachment_image_url($attachment_id, $size);
                    if ($url) {
                        return $url;
                    }
                }
            }
        }

        return $fallback_url;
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

            update_post_meta($attachment_id, '_bitstream_uploaded_via_composer', 1);
            update_post_meta($attachment_id, '_bitstream_upload_created_at', time());

            wp_send_json_success([
                'id' => $attachment_id,
                'url' => wp_get_attachment_url($attachment_id),
                'mime' => get_post_mime_type($attachment_id),
            ]);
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

            $attachment_id = $this->get_valid_attachment_id($_POST['attachment_id'] ?? 0);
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

            // Create a new attachment for the cropped image
            $wp_upload_dir = wp_upload_dir();
            $attachment_args = [
                'guid' => $wp_upload_dir['url'] . '/' . $new_filename,
                'post_mime_type' => $saved['mime-type'],
                'post_title' => preg_replace('/\.[^.]+$/', '', $new_filename),
                'post_content' => '',
                'post_status' => 'inherit'
            ];

            $new_attachment_id = wp_insert_attachment($attachment_args, $new_file_path);
            if (is_wp_error($new_attachment_id)) {
                @unlink($new_file_path);
                wp_send_json_error('Could not create cropped attachment.');
            }

            $new_metadata = wp_generate_attachment_metadata($new_attachment_id, $new_file_path);
            wp_update_attachment_metadata($new_attachment_id, $new_metadata);

            // Copy alt text from original
            $alt_text = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
            if ($alt_text) {
                update_post_meta($new_attachment_id, '_wp_attachment_image_alt', $alt_text);
            }

            // Mark the new attachment as uploaded via composer so it can be managed
            update_post_meta($new_attachment_id, '_bitstream_uploaded_via_composer', '1');

            // Check if we should delete the original to save space
            // Only delete if it was a temporary upload via composer and NOT used elsewhere
            $was_temp = get_post_meta($attachment_id, '_bitstream_uploaded_via_composer', true);
            if ($was_temp && current_user_can('delete_post', $attachment_id) && !BitStream_Content_Display::is_attachment_used($attachment_id)) {
                wp_delete_attachment($attachment_id, true);
            }

            $new_url = $wp_upload_dir['url'] . '/' . $new_filename;
            $new_metadata = wp_get_attachment_metadata($new_attachment_id);
            wp_send_json_success([
                'id' => $new_attachment_id,
                'url' => $new_url,
                'full_web_url' => $new_url,
                'preview_url' => $this->get_best_preview_url($new_attachment_id, $new_url),
                'width' => !empty($new_metadata['width']) ? (int)$new_metadata['width'] : $crop_w,
                'height' => !empty($new_metadata['height']) ? (int)$new_metadata['height'] : $crop_h,
                'mime' => $saved['mime-type'],
                'cache_buster' => time(),
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Crop failed.');
        }
    }

    /**
     * Handle tabbed frontend composer submissions
     */
    public function handle_submit_composer()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!is_user_logged_in() || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $composer_type = sanitize_key($_POST['composer_type'] ?? '');
            if (!in_array($composer_type, ['bit', 'rebit'], true)) {
                wp_send_json_error('Invalid composer type.');
            }

            $save_as_draft = !empty($_POST['save_as_draft']) && $_POST['save_as_draft'] === '1';
            $is_auto_draft = !empty($_POST['is_auto_draft']) && $_POST['is_auto_draft'] === '1';
            $author_id = get_current_user_id();
            $edit_post_id = intval($_POST['edit_post_id'] ?? 0);
            $is_update = false;
            $editing_post = null;

            if ($edit_post_id > 0) {
                $editing_post = get_post($edit_post_id);
                if (!$editing_post || $editing_post->post_type !== 'bit') {
                    wp_send_json_error('Post not found for editing.');
                }

                if (!current_user_can('edit_post', $edit_post_id)) {
                    wp_send_json_error('Insufficient permissions to edit this post.');
                }

                // The page's auto-save on leave only ever updates drafts: it must never turn a
                // published or scheduled bit back into a draft or save half-finished edits to it.
                if ($is_auto_draft && $editing_post->post_status !== 'draft') {
                    wp_send_json_error('Auto-save only applies to drafts.');
                }

                $is_update = true;
            }

            $rebit_url_param = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));
            $quote_post_id_param = intval($_POST['quote_post_id'] ?? 0);

            // Any post quoting another post is always a 'bit'
            if ($quote_post_id_param > 0) {
                $composer_type = 'bit';
            } elseif ($composer_type === 'bit' && !empty($rebit_url_param) && filter_var($rebit_url_param, FILTER_VALIDATE_URL)) {
                $composer_type = 'rebit';
            }

            if ($composer_type === 'bit') {
                $raw_content = wp_unslash($_POST['bit_content'] ?? '');
                $content = wp_kses_post($raw_content);
                
                $attachment_ids_raw = sanitize_text_field(wp_unslash($_POST['bit_attachment_ids'] ?? ''));
                $attachment_ids = $this->parse_attachment_ids($attachment_ids_raw, $edit_post_id);
                if (empty($attachment_ids)) {
                    $single_id = $this->get_valid_attachment_id($_POST['bit_attachment_id'] ?? 0, $edit_post_id);
                    if ($single_id > 0) {
                        $attachment_ids[] = $single_id;
                    }
                }
                
                $mood_emoji = wp_strip_all_tags(sanitize_text_field(wp_unslash($_POST['bit_mood_emoji'] ?? '')));
                $mood_emotion = sanitize_text_field(wp_unslash($_POST['bit_mood_emotion'] ?? ''));
                $rebit_url = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));

                $quote_post_id = intval($_POST['quote_post_id'] ?? 0);
                $schedule = $this->build_schedule_args('bit_schedule_enabled', 'bit_schedule_datetime');

                if ($save_as_draft || $is_auto_draft) {
                    $schedule['post_status'] = 'draft';
                    $schedule['is_scheduled'] = false;
                    if ($is_update && $editing_post) {
                        $schedule['post_date'] = $editing_post->post_date;
                        $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
                    }
                }
                elseif (
                $is_update
                && $editing_post
                && $editing_post->post_status === 'publish'
                && !$schedule['is_scheduled']
                ) {
                    $schedule['post_status'] = 'publish';
                    $schedule['post_date'] = $editing_post->post_date;
                    $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
                }

                // Allow saving empty drafts for auto-save
                if (!$save_as_draft && !$is_auto_draft) {
                    if (trim(wp_strip_all_tags($content)) === '' && empty($attachment_ids) && empty($mood_emotion) && empty($rebit_url) && $quote_post_id <= 0) {
                        wp_send_json_error('Bit content, media, or mood is required.');
                    }
                }

                $this->ensure_can_publish($schedule['post_status']);

                $post_content = $this->assemble_post_content($content, $attachment_ids);

                $post_args = [
                    'post_type' => 'bit',
                    'post_status' => $schedule['post_status'],
                    'post_content' => $post_content,
                    'comment_status' => 'open',
                    'post_date' => $schedule['post_date'],
                    'post_date_gmt' => $schedule['post_date_gmt'],
                ];

                if ($is_update) {
                    $post_args['ID'] = $edit_post_id;
                }
                else {
                    $post_args['post_author'] = $author_id;
                }

                $post_id = $is_update ? wp_update_post($post_args, true) : wp_insert_post($post_args, true);

                if (is_wp_error($post_id)) {
                    wp_send_json_error($is_update ? 'Failed to update Bit.' : 'Failed to create Bit.');
                }

                if ($quote_post_id > 0) {
                    $quoted_post = get_post($quote_post_id);
                    if ($quoted_post && $quoted_post->post_type === 'bit' && $quoted_post->post_status === 'publish') {
                        update_post_meta($post_id, '_bitstream_quoted_bit', $quote_post_id);
                    }
                }
                else {
                    delete_post_meta($post_id, '_bitstream_quoted_bit');
                }

                // Save Rebit / Link Preview metadata if attached
                if (!empty($rebit_url) && filter_var($rebit_url, FILTER_VALIDATE_URL)) {
                    update_post_meta($post_id, 'bitstream_rebit_url', $rebit_url);

                    // Social posts, videos, music and bits become an embed card; other links keep the link card.
                    $embed_card = $this->attach_embed_card($post_id, $rebit_url);
                    if ($embed_card) {
                        delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
                    } else {
                        $og_title = sanitize_text_field(wp_unslash($_POST['rebit_og_title'] ?? ''));
                        $og_desc = sanitize_textarea_field(wp_unslash($_POST['rebit_og_desc'] ?? ''));
                        $og_image = esc_url_raw(wp_unslash($_POST['rebit_og_image'] ?? ''));
                        $og_image_removed = !empty($_POST['rebit_og_image_removed']) && strval($_POST['rebit_og_image_removed']) === '1';

                        // If OG metadata wasn't pre-filled by the client, fetch it now
                        if (empty($og_title) && empty($og_desc) && empty($og_image) && !$og_image_removed) {
                            if (class_exists('BitStream_OG_Fetcher')) {
                                $fetcher = new BitStream_OG_Fetcher();
                                $fetched = $fetcher->fetch_og_data($rebit_url);
                                if (is_array($fetched)) {
                                    $og_title = $fetched['title'] ?? '';
                                    $og_desc = $fetched['description'] ?? '';
                                    $og_image = $fetched['image'] ?? '';
                                }
                            }
                        }

                        update_post_meta($post_id, '_bitstream_og_title', $og_title);
                        update_post_meta($post_id, '_bitstream_og_desc', $og_desc);

                        // Rebit image attachment handling
                        $rebit_attachment_id = $this->get_valid_attachment_id($_POST['rebit_attachment_id'] ?? 0, $post_id);
                        if ($og_image_removed) {
                            delete_post_meta($post_id, '_bitstream_og_image');
                            delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
                        } elseif ($rebit_attachment_id > 0) {
                            update_post_meta($post_id, '_bitstream_rebit_attachment_id', $rebit_attachment_id);
                            update_post_meta($post_id, '_bitstream_og_image', wp_get_attachment_url($rebit_attachment_id));
                        } elseif (!empty($og_image)) {
                            // Remote image, hotlinked like every other rebit image.
                            update_post_meta($post_id, '_bitstream_og_image', $og_image);
                            delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
                        } else {
                            delete_post_meta($post_id, '_bitstream_og_image');
                            delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
                        }
                    }
                } else {
                    delete_post_meta($post_id, 'bitstream_rebit_url');
                    delete_post_meta($post_id, '_bitstream_og_title');
                    delete_post_meta($post_id, '_bitstream_og_desc');
                    delete_post_meta($post_id, '_bitstream_og_image');
                    delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
                }

                $this->persist_common_metadata($post_id, $author_id, $attachment_ids, $mood_emoji, $mood_emotion, $is_update);
                $this->build_composer_response($post_id, $author_id, $is_update, $save_as_draft, $is_auto_draft, $schedule, 'Bit');
            }

            $is_bit_to_rebit_conversion = $is_update && empty(get_post_meta($edit_post_id, 'bitstream_rebit_url', true));

            $mood_emoji = sanitize_text_field(wp_unslash($_POST['bit_mood_emoji'] ?? ''));
            $mood_emotion = sanitize_text_field(wp_unslash($_POST['bit_mood_emotion'] ?? ''));

            $url = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));
            if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                wp_send_json_error('A valid URL is required for Rebit.');
            }

            $commentary = wp_kses_post(wp_unslash($_POST['rebit_commentary'] ?? $_POST['bit_content'] ?? ''));
            $manual_title = sanitize_text_field(wp_unslash($_POST['rebit_og_title'] ?? ''));
            $manual_desc = sanitize_textarea_field(wp_unslash($_POST['rebit_og_desc'] ?? ''));
            $manual_image = esc_url_raw(wp_unslash($_POST['rebit_og_image'] ?? ''));
            $manual_image_removed = !empty($_POST['rebit_og_image_removed']) && strval($_POST['rebit_og_image_removed']) === '1';
            $rebit_attachment_id = $this->get_valid_attachment_id($_POST['rebit_attachment_id'] ?? 0, $edit_post_id);
            
            $attachment_ids_raw = sanitize_text_field(wp_unslash($_POST['bit_attachment_ids'] ?? ''));
            $attachment_ids = $this->parse_attachment_ids($attachment_ids_raw, $edit_post_id);
            if (empty($attachment_ids)) {
                $single_id = $this->get_valid_attachment_id($_POST['bit_attachment_id'] ?? 0, $edit_post_id);
                if ($single_id > 0) {
                    $attachment_ids[] = $single_id;
                }
            }
            
            $schedule = $this->build_schedule_args('rebit_schedule_enabled', 'rebit_schedule_datetime');

            if ($save_as_draft || $is_auto_draft) {
                $schedule['post_status'] = 'draft';
                $schedule['is_scheduled'] = false;
                if ($is_update && $editing_post) {
                    $schedule['post_date'] = $editing_post->post_date;
                    $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
                }
            }
            elseif (
            $is_update
            && $editing_post
            && $editing_post->post_status === 'publish'
            && !$schedule['is_scheduled']
            ) {
                $schedule['post_status'] = 'publish';
                $schedule['post_date'] = $editing_post->post_date;
                $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
            }

            // Social posts, videos, music, bits and articles become an embed card (no manual overrides).
            $embed_card = class_exists('BitStream_Embeds') ? BitStream_Embeds::fetch_card($url) : null;

            $og_data = [];
            if ($embed_card) {
                $og_data = BitStream_Embeds::summary($embed_card);
                $manual_title = $manual_desc = $manual_image = '';
                $manual_image_removed = false;
                $rebit_attachment_id = 0;
            } elseif (class_exists('BitStream_OG_Fetcher')) {
                $fetcher = new BitStream_OG_Fetcher();
                $fetched = $fetcher->fetch_og_data($url);
                if (is_array($fetched)) {
                    $og_data = $fetched;
                }
            }

            $og_title = !empty($manual_title) ? $manual_title : (!empty($og_data['title']) ? $og_data['title'] : $url);
            
            if ($is_update && isset($_POST['rebit_og_desc']) && !$embed_card) {
                $og_desc = $manual_desc;
            } else {
                $og_desc = !empty($manual_desc) ? $manual_desc : ($og_data['description'] ?? '');
            }
            
            if ($manual_image_removed) {
                $og_image = '';
            } elseif ($rebit_attachment_id > 0) {
                $att_url = wp_get_attachment_url($rebit_attachment_id);
                $og_image = $att_url ? $att_url : (!empty($manual_image) ? $manual_image : ($og_data['image'] ?? ''));
            } elseif (!empty($manual_image)) {
                $og_image = $manual_image;
            } elseif ($is_update && isset($_POST['rebit_og_image']) && !$embed_card) {
                $og_image = '';
            } else {
                $og_image = $og_data['image'] ?? '';
            }

            $this->ensure_can_publish($schedule['post_status']);

            $post_content = $this->assemble_post_content($commentary, $attachment_ids);

            $post_args = [
                'post_type' => 'bit',
                'post_status' => $schedule['post_status'],
                'post_content' => $post_content,
                'comment_status' => 'open',
                'post_date' => $schedule['post_date'],
                'post_date_gmt' => $schedule['post_date_gmt'],
            ];

            if ($is_update) {
                $post_args['ID'] = $edit_post_id;
            }
            else {
                $post_args['post_author'] = $author_id;
            }

            $post_id = $is_update ? wp_update_post($post_args, true) : wp_insert_post($post_args, true);

            if (is_wp_error($post_id)) {
                wp_send_json_error($is_update ? 'Failed to update Rebit.' : 'Failed to create Rebit.');
            }

            update_post_meta($post_id, 'bitstream_rebit_url', esc_url_raw($url));
            update_post_meta($post_id, '_bitstream_og_title', sanitize_text_field($og_title));
            update_post_meta($post_id, '_bitstream_og_desc', sanitize_textarea_field($og_desc));
            if (!empty($og_image)) {
                update_post_meta($post_id, '_bitstream_og_image', esc_url_raw($og_image));
            } else {
                delete_post_meta($post_id, '_bitstream_og_image');
            }
            if (!empty($og_data['avatar'])) {
                update_post_meta($post_id, '_bitstream_og_avatar', esc_url_raw($og_data['avatar']));
            }
            if (!empty($og_data['images'])) {
                update_post_meta($post_id, '_bitstream_og_images', $og_data['images']);
            }
            if (!empty($og_data['image_width'])) {
                update_post_meta($post_id, '_bitstream_og_img_width', intval($og_data['image_width']));
            }
            if (!empty($og_data['image_height'])) {
                update_post_meta($post_id, '_bitstream_og_img_height', intval($og_data['image_height']));
            }
            update_post_meta($post_id, '_bitstream_og_fetched', time());

            delete_post_meta($post_id, '_bitstream_rebit_embed_html');
            if ($embed_card) {
                BitStream_Embeds::attach_to_post($post_id, $url, $embed_card);
                delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
            } elseif (class_exists('BitStream_Embeds')) {
                BitStream_Embeds::clear_post($post_id);
            }

            if ($embed_card) {
                // Image comes from the card.
            } elseif ($manual_image_removed || empty($og_image)) {
                delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
                delete_post_meta($post_id, '_bitstream_og_image');
            } elseif ($rebit_attachment_id > 0) {
                update_post_meta($post_id, '_bitstream_rebit_attachment_id', $rebit_attachment_id);
            } else {
                delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
            }

            $quote_post_id = intval($_POST['quote_post_id'] ?? 0);
            if ($quote_post_id > 0) {
                $quoted_post = get_post($quote_post_id);
                if ($quoted_post && $quoted_post->post_type === 'bit' && $quoted_post->post_status === 'publish') {
                    update_post_meta($post_id, '_bitstream_quoted_bit', $quote_post_id);
                }
            } elseif ($is_bit_to_rebit_conversion) {
                delete_post_meta($post_id, '_bitstream_quoted_bit');
            }

            $this->persist_common_metadata($post_id, $author_id, $attachment_ids, $mood_emoji, $mood_emotion, $is_update);
            $this->build_composer_response($post_id, $author_id, $is_update, $save_as_draft, $is_auto_draft, $schedule, 'Rebit', [
                'og' => [
                    'title' => $og_title,
                    'description' => $og_desc,
                    'image' => $og_image,
                ]
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'An error occurred while creating the post.');
        }
    }

    /**
     * Build post content with media markup appended.
     *
     * @param string $content
     * @param array  $attachment_ids
     * @return string
     */
    private function assemble_post_content($content, array $attachment_ids = [])
    {
        $media_markup = $this->build_media_markup($attachment_ids);
        $post_content = $content;
        if (!empty($media_markup)) {
            $post_content .= (empty($post_content) ? '' : "\n\n") . $media_markup;
        }
        return $post_content;
    }

    /**
     * Persist attachment links, mood metadata, and flush post count caches.
     *
     * @param int    $post_id
     * @param int    $author_id
     * @param array  $attachment_ids
     * @param string $mood_emoji
     * @param string $mood_emotion
     * @param bool   $is_update
     */
    private function persist_common_metadata($post_id, $author_id, array $attachment_ids, $mood_emoji, $mood_emotion, $is_update = false)
    {
        if (!empty($attachment_ids)) {
            $this->assign_attachments_to_bit($post_id, $attachment_ids);
        } else {
            delete_post_meta($post_id, '_bitstream_attachment_id');
            delete_post_meta($post_id, '_bitstream_attachment_ids');
        }

        if (!empty($mood_emotion)) {
            update_post_meta($post_id, '_bitstream_mood_emoji', $mood_emoji);
            update_post_meta($post_id, '_bitstream_mood_emotion', $mood_emotion);
        } else {
            delete_post_meta($post_id, '_bitstream_mood_emoji');
            delete_post_meta($post_id, '_bitstream_mood_emotion');
        }

        $this->maybe_save_custom_mood_to_list($author_id, $mood_emoji, $mood_emotion);

        if ($is_update) {
            $this->clear_share_image_cache($post_id);
            $this->clear_share_image_cache_for_quoters($post_id);
        }

        if (class_exists('BitStream_Shortcodes')) {
            // $author_id is the user saving; when an editor edits someone else's bit,
            // the counts that change are the bit author's.
            $post_author = (int) get_post_field('post_author', $post_id);
            BitStream_Shortcodes::flush_user_post_counts($post_author ?: $author_id);
            if ($post_author && $post_author !== (int) $author_id) {
                BitStream_Shortcodes::flush_user_post_counts($author_id);
            }
        }
    }

    /**
     * Build and send standard composer submission JSON success response.
     *
     * @param int    $post_id
     * @param int    $author_id
     * @param bool   $is_update
     * @param bool   $save_as_draft
     * @param bool   $is_auto_draft
     * @param array  $schedule
     * @param string $item_label
     * @param array  $extra
     */
    private function build_composer_response($post_id, $author_id, $is_update, $save_as_draft, $is_auto_draft, array $schedule, $item_label = 'Bit', array $extra = [])
    {
        $message = $save_as_draft
            ? ($is_update ? 'Draft updated successfully.' : 'Saved as draft.')
            : ($is_update
                ? ($schedule['is_scheduled'] ? "{$item_label} updated and scheduled successfully." : "{$item_label} updated successfully.")
                : ($schedule['is_scheduled'] ? "{$item_label} scheduled successfully." : "{$item_label} published successfully."));

        /** @var \wpdb $wpdb */
        global $wpdb;
        $draft_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'bit' AND post_status = 'draft' AND post_author = %d",
            $author_id
        ));

        $response = array_merge([
            'message'       => $message,
            'post_id'       => $post_id,
            'permalink'     => get_permalink($post_id),
            'view_url'      => ($save_as_draft || $schedule['is_scheduled']) ? get_preview_post_link($post_id) : get_permalink($post_id),
            'edit_url'      => get_edit_post_link($post_id, ''),
            'rendered_html' => $is_update ? BitStream_Content_Display::render_card($post_id) : $this->sanitize_live_preview_markup(BitStream_Content_Display::render_card($post_id)),
            'is_scheduled'  => $schedule['is_scheduled'],
            'is_draft'      => $save_as_draft || $is_auto_draft,
            'was_updated'   => $is_update,
            'draft_count'   => $draft_count,
            'custom_moods'  => get_user_meta($author_id, '_bitstream_custom_moods', true) ?: [],
        ], $extra);

        wp_send_json_success($response);
    }

    /**
     * Cookie holding an anonymous visitor's random like ID.
     */
    const LIKE_VOTER_COOKIE = 'bitstream_voter';

    /**
     * Likes allowed per hour from one logged-out client (IP address).
     */
    const ANON_LIKES_PER_HOUR = 60;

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
        return $active < self::MAX_PARALLEL_UPLOADS;
    }

    /**
     * Largest file the composer accepts (bytes). Chunked uploads exist so phones can send videos
     * bigger than PHP's per-request limit, so the default is the larger of the site's upload limit
     * and 256 MB. Filter: `bitstream_max_upload_size`.
     *
     * @return int
     */
    public static function max_upload_bytes()
    {
        return (int) apply_filters('bitstream_max_upload_size', max((int) wp_max_upload_size(), 256 * MB_IN_BYTES));
    }

    private static function upload_too_large_message()
    {
        /* translators: %s: maximum upload size, e.g. "256 MB" */
        return sprintf(__('This file is larger than the maximum upload size (%s).', 'bitstream'), size_format(self::max_upload_bytes()));
    }

    /**
     * The site's allowed upload types, limited to images and videos (what the composer can show).
     *
     * @return array
     */
    public static function allowed_media_mimes()
    {
        return array_filter(get_allowed_mime_types(), static function ($mime) {
            return strpos($mime, 'image/') === 0 || strpos($mime, 'video/') === 0;
        });
    }

    /**
     * Handle like/unlike AJAX requests.
     *
     * Each voter is one `_bitstream_like_voter` meta row and `_bitstream_likes` is recounted
     * from those rows under a per-bit lock, so concurrent likes cannot lose updates.
     * Logged-in users need the like nonce. Logged-out visitors need no nonce (cached pages
     * would serve expired ones) but must come from this site and are rate-limited per IP;
     * they are told apart by a random cookie, so visitors behind one IP can each like, and
     * only a keyed hash of it is stored.
     */
    public function handle_like()
    {
        if (is_user_logged_in()) {
            check_ajax_referer('bitstream_like_nonce', 'nonce');
        } elseif (!BitStream_PWA_Manager::is_trusted_share_request()) {
            wp_send_json_error('Invalid request.', 403);
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id || get_post_type($post_id) !== 'bit' || get_post_status($post_id) !== 'publish' || post_password_required($post_id)) {
            wp_send_json_error('Post not found or not published.');
        }

        if (is_user_logged_in()) {
            $identifier = 'user_' . get_current_user_id();
        } else {
            if (!BitStream_Rate_Limit::hit('like', self::ANON_LIKES_PER_HOUR, HOUR_IN_SECONDS)) {
                wp_send_json_error('Too many requests. Please try again later.', 429);
            }
            $identifier = 'anon_' . substr(hash_hmac('sha256', self::get_like_voter_id(), wp_salt('nonce')), 0, 40);
        }

        $type = (isset($_POST['type']) && $_POST['type'] === 'unlike') ? 'unlike' : 'like';
        $result = self::apply_like($post_id, $identifier, $type === 'like');
        if ($result === null) {
            wp_send_json_error('Busy, please try again.', 503);
        }

        wp_send_json_success(['likes' => $result, 'liked' => ($type === 'like')]);
    }

    /**
     * Adds or removes one voter's like and returns the new count (null if the lock timed out).
     *
     * @param int    $post_id    Bit ID.
     * @param string $identifier Voter identifier (user_{id} or anon_{hash}).
     * @param bool   $like       True to like, false to unlike.
     * @return int|null
     */
    public static function apply_like($post_id, $identifier, $like)
    {
        global $wpdb;

        $lock = 'bitstream_like_' . (int) $post_id;
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock))) {
            return null;
        }

        try {
            self::migrate_legacy_likes($post_id);

            $exists = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_bitstream_like_voter' AND meta_value = %s",
                $post_id,
                $identifier
            ));

            if ($like && !$exists) {
                add_post_meta($post_id, '_bitstream_like_voter', $identifier);
            } elseif (!$like && $exists) {
                delete_post_meta($post_id, '_bitstream_like_voter', $identifier);
            }

            $count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_bitstream_like_voter'",
                $post_id
            ));
            update_post_meta($post_id, '_bitstream_likes', $count);

            return $count;
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * Moves likes stored by older versions (one serialized `_bitstream_liked_by` array) into
     * one `_bitstream_like_voter` row per voter.
     *
     * @param int $post_id Bit ID.
     */
    private static function migrate_legacy_likes($post_id)
    {
        $legacy = get_post_meta($post_id, '_bitstream_liked_by', true);
        if ($legacy === '' || $legacy === false) {
            return;
        }
        if (is_array($legacy)) {
            $existing = get_post_meta($post_id, '_bitstream_like_voter', false);
            foreach (array_unique(array_filter(array_map('strval', $legacy))) as $voter) {
                if (!in_array($voter, $existing, true)) {
                    add_post_meta($post_id, '_bitstream_like_voter', $voter);
                }
            }
        }
        delete_post_meta($post_id, '_bitstream_liked_by');
    }

    /**
     * The anonymous visitor's random like ID, created (and sent as a cookie) on first use.
     *
     * @return string
     */
    private static function get_like_voter_id()
    {
        $voter = isset($_COOKIE[self::LIKE_VOTER_COOKIE]) ? (string) wp_unslash($_COOKIE[self::LIKE_VOTER_COOKIE]) : '';
        if (preg_match('/^[a-f0-9]{32}$/', $voter)) {
            return $voter;
        }

        $voter = bin2hex(random_bytes(16));
        if (!headers_sent()) {
            setcookie(self::LIKE_VOTER_COOKIE, $voter, [
                'expires'  => time() + YEAR_IN_SECONDS,
                'path'     => COOKIEPATH ? COOKIEPATH : '/',
                'domain'   => COOKIE_DOMAIN,
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        $_COOKIE[self::LIKE_VOTER_COOKIE] = $voter;

        return $voter;
    }

    /**
     * Handle delete Bit post requests
     */
    public function handle_delete_post()
    {
        try {
            if (!is_user_logged_in()) {
                wp_send_json_error('You must be logged in to delete posts.');
            }

            check_ajax_referer('bitstream_delete_post_nonce', 'nonce');

            if (empty($_POST['post_id']) || !is_numeric($_POST['post_id'])) {
                wp_send_json_error('Invalid post ID.');
            }

            $post_id = intval($_POST['post_id']);
            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'bit') {
                wp_send_json_error('Post not found.');
            }

            if (!current_user_can('delete_post', $post_id)) {
                wp_send_json_error('Insufficient permissions.');
            }

            // Moved to the Trash (restorable from WP Admin); media is cleaned up when the
            // Trash is emptied. Sites with EMPTY_TRASH_DAYS = 0 delete immediately.
            $deleted = wp_trash_post($post_id);
            if (!$deleted) {
                wp_send_json_error('Could not delete post.');
            }

            wp_send_json_success(['post_id' => $post_id]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not delete post.');
        }
    }

    /**
     * Handle load more posts AJAX requests with security checks
     */
    public function handle_load_more()
    {
        // Read-only on published bits: logged-out visitors need no nonce, so cached feed
        // pages keep working after their nonce would have expired.
        if (is_user_logged_in()) {
            check_ajax_referer('bitstream_load_more_nonce', 'nonce');
        }

        $page = isset($_POST['page']) ? intval($_POST['page']) : 1;
        $is_preview_mode = isset($_POST['preview_mode']) && $_POST['preview_mode'] === '1';

        $requested_type = isset($_POST['filter_type']) ? sanitize_key(wp_unslash($_POST['filter_type'])) : 'all';
        $selected_type = in_array($requested_type, ['all', 'bits', 'rebits', 'emotions'], true) ? $requested_type : 'all';

        $requested_emotion = isset($_POST['filter_emotion']) ? sanitize_text_field(wp_unslash($_POST['filter_emotion'])) : '';
        $selected_emotion = trim($requested_emotion);

        $requested_month = isset($_POST['filter_month']) ? sanitize_text_field(wp_unslash($_POST['filter_month'])) : '';
        $selected_month = preg_match('/^\d{4}-\d{2}$/', $requested_month) ? $requested_month : '';

        $requested_search = isset($_POST['filter_search']) ? sanitize_text_field(wp_unslash($_POST['filter_search'])) : '';
        $selected_search = trim($requested_search);

        $query_args = [
            'post_type' => 'bit',
            'post_status' => 'publish',
            'posts_per_page' => 10,
            'paged' => $page,
            'orderby' => 'date',
            'order' => 'DESC'
        ];

        $highlight_id = isset($_POST['highlight_bit']) ? intval($_POST['highlight_bit']) : 0;
        if ($highlight_id > 0) {
            $query_args['p'] = $highlight_id;
        }

        $meta_query = [];

        if ($selected_type === 'bits') {
            $meta_query[] = [
                'relation' => 'OR',
                [
                    'key' => 'bitstream_rebit_url',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key' => 'bitstream_rebit_url',
                    'value' => '',
                    'compare' => '=',
                ],
            ];
        } elseif ($selected_type === 'rebits') {
            $meta_query[] = [
                'key' => 'bitstream_rebit_url',
                'value' => '',
                'compare' => '!=',
            ];
        } elseif ($selected_type === 'emotions') {
            $meta_query[] = [
                'key' => '_bitstream_mood_emotion',
                'value' => '',
                'compare' => '!=',
            ];
        }

        if (!empty($selected_emotion)) {
            $meta_query[] = [
                'key' => '_bitstream_mood_emotion',
                'value' => $selected_emotion,
                'compare' => '=',
            ];
        }

        if (!empty($meta_query)) {
            if (count($meta_query) > 1) {
                $meta_query['relation'] = 'AND';
            }
            $query_args['meta_query'] = $meta_query;
        }

        if (!empty($selected_month)) {
            [$year, $month] = explode('-', $selected_month);
            $query_args['date_query'] = [[
                    'year' => intval($year),
                    'monthnum' => intval($month),
                ]];
        }

        if (!empty($selected_search)) {
            $query_args['s'] = $selected_search;
        }

        $requested_hashtag = isset($_POST['filter_hashtag']) ? sanitize_text_field(wp_unslash($_POST['filter_hashtag'])) : '';
        $selected_hashtag = preg_match('/^[A-Za-z][A-Za-z0-9_\x{00C0}-\x{024F}]*$/u', $requested_hashtag) ? $requested_hashtag : '';

        if (!empty($selected_hashtag)) {
            // Matches the indexed hashtags (exact tag), like the sidebar counts; a content LIKE
            // also matched longer tags (#cat → #category) and URL fragments.
            BitStream_Content_Display::ensure_hashtags_indexed();
            $hashtag_clause = ['key' => '_bitstream_hashtag', 'value' => $selected_hashtag, 'compare' => '='];
            $query_args['meta_query'] = empty($query_args['meta_query'])
                ? [$hashtag_clause]
                : ['relation' => 'AND', $query_args['meta_query'], $hashtag_clause];
        }

        // Filtering by a hashtag or mood must not reveal which locked bit has it.
        if (!empty($selected_hashtag) || !empty($selected_emotion) || $selected_type === 'emotions') {
            $query_args['has_password'] = false;
        }

        $q = new WP_Query($query_args);

        if ($q->have_posts()) {
            while ($q->have_posts()) {
                $q->the_post();
                echo BitStream_Content_Display::render_card(get_the_ID(), false, [
                    'comment_action' => $is_preview_mode ? 'link' : 'toggle',
                    'is_preview'      => $is_preview_mode,
                ]);
            }
        }

        wp_reset_postdata();
        wp_die();
    }

    /**
     * Handle OG data fetch for ReBit block preview
     */
    public function handle_fetch_og_data()
    {
        try {
            check_ajax_referer('bitstream_og_fetch_nonce', 'nonce');

            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream OG Fetch: request received');
            }

            // Check permissions
            if (!current_user_can('edit_posts')) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('BitStream OG Fetch: insufficient permissions');
                }
                wp_send_json_error('Insufficient permissions.');
            }

            $url = sanitize_url($_POST['url'] ?? '');
            $post_id = intval($_POST['post_id'] ?? 0);
            // Only read or write link data of bits this user can edit.
            if ($post_id > 0 && (get_post_type($post_id) !== 'bit' || !current_user_can('edit_post', $post_id))) {
                $post_id = 0;
            }

            if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('BitStream OG Fetch: invalid URL supplied');
                }
                wp_send_json_error('Invalid URL.');
            }

            $embed_data = $this->get_rebit_embed_preview_data($url);

            // Check if we already have this data cached
            if ($post_id > 0) {
                $cached_url = get_post_meta($post_id, 'bitstream_rebit_url', true);
                $cached_title = get_post_meta($post_id, '_bitstream_og_title', true);
                $cached_desc = get_post_meta($post_id, '_bitstream_og_desc', true);
                $cached_image = get_post_meta($post_id, '_bitstream_og_image', true);

                if ($cached_url === $url && !empty($cached_title)) {
                    wp_send_json_success([
                        'title' => $cached_title,
                        'description' => $cached_desc,
                        'image' => $cached_image,
                        'url' => $url,
                        'cached' => true,
                        'is_embeddable' => $embed_data['is_embeddable'],
                        'embed_type' => $embed_data['embed_type'],
                        'embed_url' => $embed_data['embed_url'],
                    ]);
                    return;
                }
            }

            // Social posts, videos, music and bits: summary of the embed card.
            $card = $embed_data['is_embeddable'] ? BitStream_Embeds::fetch_card($url) : null;
            if ($card) {
                if ($post_id > 0) {
                    update_post_meta($post_id, 'bitstream_rebit_url', esc_url_raw($url));
                    BitStream_Embeds::attach_to_post($post_id, $url, $card);
                }
                $summary = BitStream_Embeds::summary($card);
                wp_send_json_success([
                    'title' => $summary['title'],
                    'description' => $summary['description'],
                    'image' => $summary['image'],
                    'avatar' => $card['author']['avatar'] ?? '',
                    'url' => $url,
                    'stored' => $post_id > 0,
                    'is_embeddable' => true,
                    'embed_type' => $card['provider'],
                    'embed_url' => $url,
                ]);
                return;
            }

            // Plain links: Open Graph data.
            $og_title = $og_desc = $og_img = $og_avatar = '';
            $og_images = [];
            $fetched = [];
            if (class_exists('BitStream_OG_Fetcher')) {
                $fetcher = new BitStream_OG_Fetcher();
                $fetched = $fetcher->fetch_og_data($url);
                if (is_array($fetched)) {
                    $og_title = $fetched['title'] ?? '';
                    $og_desc = $fetched['description'] ?? '';
                    $og_img = $fetched['image'] ?? '';
                    $og_avatar = $fetched['avatar'] ?? '';
                    $og_images = $fetched['images'] ?? [];
                }
            }

            // Store the data immediately if we have a post ID
            if ($post_id > 0) {
                update_post_meta($post_id, '_bitstream_og_title', sanitize_text_field($og_title));
                update_post_meta($post_id, '_bitstream_og_desc', sanitize_text_field($og_desc));
                update_post_meta($post_id, '_bitstream_og_image', esc_url_raw($og_img));
                if (!empty($og_avatar)) {
                    update_post_meta($post_id, '_bitstream_og_avatar', esc_url_raw($og_avatar));
                }
                if (!empty($og_images)) {
                    update_post_meta($post_id, '_bitstream_og_images', $og_images);
                }
                if (!empty($fetched['image_width'])) {
                    update_post_meta($post_id, '_bitstream_og_img_width', intval($fetched['image_width']));
                }
                if (!empty($fetched['image_height'])) {
                    update_post_meta($post_id, '_bitstream_og_img_height', intval($fetched['image_height']));
                }
                update_post_meta($post_id, '_bitstream_og_fetched', time());
            }

            wp_send_json_success([
                'title' => $og_title,
                'description' => $og_desc,
                'image' => $og_img,
                'avatar' => $og_avatar,
                'images' => $og_images,
                'image_width' => $fetched['image_width'] ?? 0,
                'image_height' => $fetched['image_height'] ?? 0,
                'url' => $url,
                'stored' => $post_id > 0,
                'is_embeddable' => $embed_data['is_embeddable'],
                'embed_type' => $embed_data['embed_type'],
                'embed_url' => $embed_data['embed_url'],
            ]);

        }
        catch (Exception $e) {
            wp_send_json_error('An error occurred while fetching preview data.');
        }
    }

    /**
     * Render a live ReBit preview using the same frontend card renderer.
     */
    public function handle_render_rebit_preview()
    {
        try {
            check_ajax_referer('bitstream_og_fetch_nonce', 'nonce');

            if (!is_user_logged_in() || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $url = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));
            if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                wp_send_json_error('A valid URL is required for preview.');
            }

            $manual_title = sanitize_text_field(wp_unslash($_POST['rebit_og_title'] ?? ''));
            $manual_desc = sanitize_textarea_field(wp_unslash($_POST['rebit_og_desc'] ?? ''));
            $manual_image = esc_url_raw(wp_unslash($_POST['rebit_og_image'] ?? ''));
            $manual_image_removed = !empty($_POST['rebit_og_image_removed']) && strval($_POST['rebit_og_image_removed']) === '1';
            $attachment_id = $this->get_valid_attachment_id($_POST['rebit_attachment_id'] ?? 0);

            // Social posts, videos, music and bits: render the embed card directly.
            $embed_data = $this->get_rebit_embed_preview_data($url);
            $card = $embed_data['is_embeddable'] ? BitStream_Embeds::fetch_card($url) : null;
            if ($card) {
                $summary = BitStream_Embeds::summary($card);
                $local_id = (int) ($card['local_id'] ?? 0);
                $rendered_html = BitStream_Embed_Renderer::label($card, $url) . ($local_id > 0
                    ? '<div class="bitstream-quoted-preview bs-embed-local">' . BitStream_Content_Display::render_nested_quoted_card($local_id, 1) . '</div>'
                    : BitStream_Embed_Renderer::card($card));
                wp_send_json_success([
                    'rendered_html' => $rendered_html,
                    'is_embeddable' => true,
                    'embed_type' => $card['provider'],
                    'embed_url' => $url,
                    'og' => $summary,
                ]);
            }

            $og_data = [];
            if (class_exists('BitStream_OG_Fetcher')) {
                $fetcher = new BitStream_OG_Fetcher();
                $fetched = $fetcher->fetch_og_data($url);
                if (is_array($fetched)) {
                    $og_data = $fetched;
                }
            }

            $og_title = !empty($manual_title) ? $manual_title : ($og_data['title'] ?? '');
            if (isset($_POST['rebit_og_desc']) && ($manual_desc !== '' || !empty($manual_title) || $manual_image_removed || !empty($manual_image))) {
                $og_desc = $manual_desc;
            } else {
                $og_desc = !empty($manual_desc) ? $manual_desc : ($og_data['description'] ?? '');
            }
            $og_image = $manual_image_removed ? '' : (!empty($manual_image) ? $manual_image : ($og_data['image'] ?? ''));

            if ($attachment_id > 0 && empty($manual_image)) {
                $attachment_image = wp_get_attachment_image_url($attachment_id, 'large');
                if ($attachment_image) {
                    $og_image = $attachment_image;
                }
            }

            // Rendered from the values directly: no temporary post is written to the database.
            $rendered_html = $this->sanitize_live_preview_markup(BitStream_Content_Display::render_link_card(
                esc_url_raw($url),
                esc_url_raw($og_image),
                sanitize_text_field($og_title),
                sanitize_text_field($og_desc)
            ));

            wp_send_json_success([
                'rendered_html' => $rendered_html,
                'is_embeddable' => !empty($embed_data['is_embeddable']),
                'embed_type' => $embed_data['embed_type'] ?? '',
                'embed_url' => $embed_data['embed_url'] ?? '',
                'og' => [
                    'title' => $og_title,
                    'description' => $og_desc,
                    'image' => $og_image,
                ],
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not render preview.');
        }
    }

    /**
     * Handle getting quoted bit content for block editor display
     */
    public function handle_get_quoted_bit()
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: handle_get_quoted_bit called');
        }

        try {
            check_ajax_referer('bitstream_og_fetch_nonce', 'nonce');

            // Check permissions
            if (!current_user_can('edit_posts')) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('BitStream: quoted bit permission check failed');
                }
                wp_send_json_error('Insufficient permissions.');
            }

            $quoted_bit_id = intval($_POST['quoted_bit_id'] ?? 0);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: quoted bit request received');
            }

            if ($quoted_bit_id <= 0) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('BitStream: invalid quoted bit id');
                }
                wp_send_json_error('Invalid quoted bit ID.');
            }

            $quoted_post = get_post($quoted_bit_id);

            if (!$quoted_post || $quoted_post->post_type !== 'bit') {
                wp_send_json_error('Quoted bit not found.');
            }

            // Published bits, or bits this user may read (their own drafts, private bits for editors).
            $is_public = $quoted_post->post_status === 'publish' && $quoted_post->post_password === '';
            // read_post ignores passwords, so password-protected bits need edit rights.
            $needed_cap = $quoted_post->post_status === 'publish' ? 'edit_post' : 'read_post';
            if (!$is_public && !current_user_can($needed_cap, $quoted_bit_id)) {
                wp_send_json_error('Quoted bit not found.');
            }

            // Get the content and apply filters
            $content = apply_filters('the_content', $quoted_post->post_content);
            if (strpos($content, '<p>') === false && strpos($content, '<p ') === false) {
                $content = wpautop($content);
            }

            // Get author info
            $author = get_userdata($quoted_post->post_author);
            $author_name = $author ? $author->display_name : 'Unknown';

            // Get timestamp
            $timestamp = human_time_diff(get_post_time('U', true, $quoted_post), time()) . ' ago';

            wp_send_json_success([
                'content' => $content,
                'author' => $author_name,
                'timestamp' => $timestamp,
                'post_id' => $quoted_bit_id
            ]);

        }
        catch (Exception $e) {
            wp_send_json_error('An error occurred while fetching quoted bit.');
        }
    }

    /**
     * Return draft post data for loading into the composer.
     */
    public function handle_get_draft_data()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $post_id = intval($_POST['post_id'] ?? 0);
            if ($post_id <= 0) {
                wp_send_json_error('Invalid post ID.');
            }

            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'bit' || $post->post_status !== 'draft') {
                wp_send_json_error('Draft not found.');
            }

            if ((int) $post->post_author !== get_current_user_id()) {
                wp_send_json_error('You do not own this draft.');
            }

            $rebit_url = get_post_meta($post_id, 'bitstream_rebit_url', true);
            $is_rebit = !empty($rebit_url);

            $attachment_ids_str = get_post_meta($post_id, '_bitstream_attachment_ids', true);
            $attachment_id = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
            if ($attachment_id <= 0) {
                $attachment_id = intval(get_post_thumbnail_id($post_id));
            }
            if (empty($attachment_ids_str) && $attachment_id > 0) {
                $attachment_ids_str = strval($attachment_id);
            }
            $attachment_ids = !empty($attachment_ids_str) ? array_filter(array_map('intval', explode(',', $attachment_ids_str))) : [];

            $attachments_data = [];
            foreach ($attachment_ids as $id) {
                $url = wp_get_attachment_url($id);
                $mime = get_post_mime_type($id);
                if ($url && $mime) {
                    $meta = wp_get_attachment_metadata($id);
                    $attachments_data[] = [
                        'id' => $id,
                        'url' => $url,
                        'full_web_url' => $this->get_highest_res_web_url($id, $url),
                        'preview_url' => $this->get_best_preview_url($id, $url),
                        'width' => !empty($meta['width']) ? (int)$meta['width'] : 0,
                        'height' => !empty($meta['height']) ? (int)$meta['height'] : 0,
                        'mime' => $mime
                    ];
                }
            }

            $rebit_attachment_id = 0;
            if ($is_rebit) {
                $rebit_attachment_id = intval(get_post_meta($post_id, '_bitstream_rebit_attachment_id', true));
                if ($rebit_attachment_id <= 0) {
                    $rebit_attachment_id = $attachment_id;
                }
            }

            // Strip media markup from the post body for textarea editing
            $content = (string)$post->post_content;
            $content = strip_shortcodes($content);
            $content = preg_replace('#<div[^>]*class="[^"]*bitstream-gallery[^"]*"[^>]*>[\s\S]*?</div>#i', '', $content);
            $content = preg_replace('#<figure[^>]*>[\s\S]*?</figure>#i', '', $content);
            $content = preg_replace('#<(audio|video)[^>]*>[\s\S]*?</\1>#i', '', $content);
            $content = preg_replace('#<img[^>]*>#i', '', $content);
            $content = preg_replace('#<(p|div|br|hr)[^>]*>#i', "\n", $content);
            $content = trim(html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES, 'UTF-8'));

            $data = [
                'post_id'       => $post_id,
                'post_type'     => $is_rebit ? 'rebit' : 'bit',
                'content'       => $content,
                'is_rebit'      => $is_rebit,
                'rebit_url'     => $is_rebit ? $rebit_url : '',
                'og_title'      => $is_rebit ? get_post_meta($post_id, '_bitstream_og_title', true) : '',
                'og_desc'       => $is_rebit ? get_post_meta($post_id, '_bitstream_og_desc', true) : '',
                'og_image'      => $is_rebit ? get_post_meta($post_id, '_bitstream_og_image', true) : '',
                'rebit_attachment_id' => $rebit_attachment_id > 0 ? $rebit_attachment_id : 0,
                'attachment_url'    => $attachment_id > 0 ? wp_get_attachment_url($attachment_id) : '',
                'attachment_mime'   => $attachment_id > 0 ? get_post_mime_type($attachment_id) : '',
                'attachment_id' => $attachment_id > 0 ? $attachment_id : '',
                'attachment_ids' => $attachment_ids_str,
                'attachments'   => $attachments_data,
                'mood_emoji'    => get_post_meta($post_id, '_bitstream_mood_emoji', true) ?: '',
                'mood_emotion'  => get_post_meta($post_id, '_bitstream_mood_emotion', true) ?: '',
            ];

            wp_send_json_success($data);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not load draft.');
        }
    }

    /**
     * Return post data for editing in the timeline modal.
     */
    public function handle_get_post_data()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $post_id = intval($_POST['post_id'] ?? 0);
            if ($post_id <= 0) {
                wp_send_json_error('Invalid post ID.');
            }

            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'bit') {
                wp_send_json_error('Post not found.');
            }

            if (!current_user_can('edit_post', $post_id)) {
                wp_send_json_error('You do not have permission to edit this post.');
            }

            $rebit_url = get_post_meta($post_id, 'bitstream_rebit_url', true);
            $is_rebit = !empty($rebit_url);

            // Resolve attachments
            $attachment_ids_str = get_post_meta($post_id, '_bitstream_attachment_ids', true);
            $attachment_id = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
            if ($attachment_id <= 0) {
                $attachment_id = intval(get_post_thumbnail_id($post_id));
            }
            if (empty($attachment_ids_str) && $attachment_id > 0) {
                $attachment_ids_str = strval($attachment_id);
            }
            $attachment_ids = !empty($attachment_ids_str) ? array_filter(array_map('intval', explode(',', $attachment_ids_str))) : [];

            $attachments_data = [];
            $media_preview_html = '';
            foreach ($attachment_ids as $id) {
                $url = wp_get_attachment_url($id);
                $mime = get_post_mime_type($id);
                if ($url && $mime) {
                    $attachments_data[] = [
                        'id' => $id,
                        'url' => $url,
                        'preview_url' => wp_get_attachment_image_url($id, 'medium') ?: $url,
                        'mime' => $mime
                    ];
                    
                    if (wp_attachment_is('image', $id)) {
                        $thumb = wp_get_attachment_image_url($id, 'thumbnail');
                        $media_preview_html .= sprintf('<img src="%s" style="max-height:80px;border-radius:4px;margin-right:5px;" />', esc_url($thumb));
                    } elseif (wp_attachment_is('video', $id)) {
                        $media_preview_html .= '<div style="font-size:0.9rem;color:var(--bitstream-text-muted, #666);display:inline-block;margin-right:10px;"><i class="fa-solid fa-video"></i> Video</div>';
                    } else {
                        $media_preview_html .= '<div style="font-size:0.9rem;color:var(--bitstream-text-muted, #666);display:inline-block;margin-right:10px;"><i class="fa-solid fa-file"></i> Media</div>';
                    }
                }
            }

            $schedule_enabled = '0';
            $schedule_datetime = '';
            $schedule_datetime_utc = '';
            if ($post->post_status === 'future') {
                $schedule_enabled = '1';
                $schedule_datetime = mysql2date('Y-m-d\TH:i', $post->post_date, false);
                $schedule_datetime_utc = mysql2date('Y-m-d\TH:i:s\Z', $post->post_date_gmt, false);
            }

            // Strip media markup from the post body for textarea editing
            $content = (string)$post->post_content;
            $content = strip_shortcodes($content);
            $content = preg_replace('#<div[^>]*class="[^"]*bitstream-gallery[^"]*"[^>]*>[\s\S]*?</div>#i', '', $content);
            $content = preg_replace('#<figure[^>]*>[\s\S]*?</figure>#i', '', $content);
            $content = preg_replace('#<(audio|video)[^>]*>[\s\S]*?</\1>#i', '', $content);
            $content = preg_replace('#<img[^>]*>#i', '', $content);
            $content = preg_replace('#<(p|div|br|hr)[^>]*>#i', "\n", $content);
            $content = trim(html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES, 'UTF-8'));

            $rebit_attachment_id = 0;
            if ($is_rebit) {
                $rebit_attachment_id = intval(get_post_meta($post_id, '_bitstream_rebit_attachment_id', true));
                if ($rebit_attachment_id <= 0) {
                    $rebit_attachment_id = $attachment_id;
                }
            }

            $data = [
                'post_id'           => $post_id,
                'post_type'         => $is_rebit ? 'rebit' : 'bit',
                'content'           => $content,
                'is_rebit'          => $is_rebit,
                'rebit_url'         => $is_rebit ? $rebit_url : '',
                'og_title'          => $is_rebit ? get_post_meta($post_id, '_bitstream_og_title', true) : '',
                'og_desc'           => $is_rebit ? get_post_meta($post_id, '_bitstream_og_desc', true) : '',
                'og_image'          => $is_rebit ? get_post_meta($post_id, '_bitstream_og_image', true) : '',
                'rebit_attachment_id' => $rebit_attachment_id > 0 ? $rebit_attachment_id : 0,
                'attachment_id'     => $attachment_id > 0 ? $attachment_id : '',
                'attachment_ids'    => $attachment_ids_str,
                'attachments'       => $attachments_data,
                'media_preview_html'=> $media_preview_html,
                'post_status'       => $post->post_status,
                'schedule_enabled'  => $schedule_enabled,
                'schedule_datetime' => $schedule_datetime,
                'schedule_datetime_utc' => $schedule_datetime_utc,
                'mood_emoji'        => get_post_meta($post_id, '_bitstream_mood_emoji', true) ?: '',
                'mood_emotion'      => get_post_meta($post_id, '_bitstream_mood_emotion', true) ?: '',
            ];

            wp_send_json_success($data);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not load post data.');
        }
    }

    /**
     * Return JSON field data for the dedicated timeline edit modal.
     */
    public function handle_get_post_edit_data()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $post_id = intval($_POST['post_id'] ?? 0);
            if ($post_id <= 0) {
                wp_send_json_error('Invalid post ID.');
            }

            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'bit') {
                wp_send_json_error('Post not found.');
            }

            if (!current_user_can('edit_post', $post_id)) {
                wp_send_json_error('You do not have permission to edit this post.');
            }

            $quote_post_id = intval(get_post_meta($post_id, '_bitstream_quoted_bit', true));
            $is_quote  = ($quote_post_id > 0);

            $rebit_url = get_post_meta($post_id, 'bitstream_rebit_url', true);
            $is_rebit  = !empty($rebit_url);

            // A post is treated as a Rebit only if it has a Rebit URL and is NOT quoting another bit.
            $effective_post_type = ($is_rebit && !$is_quote) ? 'rebit' : 'bit';

            // Resolve attachments
            $attachment_ids_str = get_post_meta($post_id, '_bitstream_attachment_ids', true);
            $attachment_id  = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
            if ($attachment_id <= 0) {
                $attachment_id = intval(get_post_thumbnail_id($post_id));
            }
            if (empty($attachment_ids_str) && $attachment_id > 0) {
                $attachment_ids_str = strval($attachment_id);
            }
            $attachment_ids = !empty($attachment_ids_str) ? array_filter(array_map('intval', explode(',', $attachment_ids_str))) : [];

            $attachments_data = [];
            foreach ($attachment_ids as $id) {
                $url = wp_get_attachment_url($id);
                $mime = get_post_mime_type($id);
                if ($url && $mime) {
                    $meta = wp_get_attachment_metadata($id);
                    $attachments_data[] = [
                        'id' => $id,
                        'url' => $url,
                        'full_web_url' => $this->get_highest_res_web_url($id, $url),
                        'preview_url' => $this->get_best_preview_url($id, $url),
                        'width' => !empty($meta['width']) ? (int)$meta['width'] : 0,
                        'height' => !empty($meta['height']) ? (int)$meta['height'] : 0,
                        'mime' => $mime
                    ];
                }
            }

            $attachment_url  = $attachment_id > 0 ? wp_get_attachment_url($attachment_id) : '';
            $attachment_mime = $attachment_id > 0 ? get_post_mime_type($attachment_id) : '';

            $schedule_enabled = '0';
            $schedule_datetime = '';
            $schedule_datetime_utc = '';
            if ($post->post_status === 'future') {
                $schedule_enabled = '1';
                $schedule_datetime = mysql2date('Y-m-d\TH:i', $post->post_date, false);
                $schedule_datetime_utc = mysql2date('Y-m-d\TH:i:s\Z', $post->post_date_gmt, false);
            }

            // Strip raw media embeds so only the text is returned for editing
            $editable_content = preg_replace(
                '#<div[^>]*class="[^"]*bitstream-gallery[^"]*"[^>]*>[\s\S]*?</div>#i',
                '',
                $post->post_content
            );
            $editable_content = preg_replace(
                '#<(audio|video)[^>]*>[\s\S]*?</\1>#i',
                '',
                $editable_content
            );
            $editable_content = preg_replace('#<(p|div|br|hr)[^>]*>#i', "\n", $editable_content);
            $editable_content = trim(html_entity_decode(wp_strip_all_tags($editable_content), ENT_QUOTES, 'UTF-8'));

            $data = [
                'post_id'         => $post_id,
                'post_type'       => $effective_post_type,
                'post_status'     => $post->post_status,
                'content'         => $editable_content,
                'attachment_id'   => $attachment_id,
                'attachment_url'  => $attachment_url ?: '',
                'attachment_mime' => $attachment_mime ?: '',
                'attachment_ids'  => $attachment_ids_str,
                'attachments'     => $attachments_data,
                'schedule_enabled' => $schedule_enabled,
                'schedule_datetime'=> $schedule_datetime,
                'schedule_datetime_utc' => $schedule_datetime_utc,
                'mood_emoji'      => get_post_meta($post_id, '_bitstream_mood_emoji', true) ?: '',
                'mood_emotion'    => get_post_meta($post_id, '_bitstream_mood_emotion', true) ?: '',
            ];

            if ($is_rebit) {
                $data['rebit_url'] = esc_url($rebit_url);
                $data['og_title']  = get_post_meta($post_id, '_bitstream_og_title', true);
                $data['og_desc']   = get_post_meta($post_id, '_bitstream_og_desc', true);
                $data['og_image']  = get_post_meta($post_id, '_bitstream_og_image', true);
                
                $rebit_attachment_id = intval(get_post_meta($post_id, '_bitstream_rebit_attachment_id', true));
                if ($rebit_attachment_id <= 0) {
                    $rebit_attachment_id = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
                }
                $data['rebit_attachment_id'] = $rebit_attachment_id > 0 ? $rebit_attachment_id : 0;
            }

            if ($is_quote) {
                $data['quote_post_id'] = $quote_post_id;
                if (class_exists('BitStream_Content_Display')) {
                    $data['quote_preview_html'] = BitStream_Content_Display::render_nested_quoted_card($quote_post_id);
                }
            } else {
                $data['quote_post_id'] = 0;
            }

            wp_send_json_success($data);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not load post data.');
        }
    }

    /**
     * Return quote preview markup for the timeline modal.
     */
    public function handle_get_quote_preview()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $post_id = intval($_POST['post_id'] ?? $_POST['quote_post_id'] ?? 0);
            if ($post_id <= 0) {
                wp_send_json_error('Invalid post ID.');
            }

            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'bit' || $post->post_status !== 'publish') {
                wp_send_json_error('Post not found.');
            }

            $quote_preview_html = class_exists('BitStream_Content_Display')
                ? BitStream_Content_Display::render_nested_quoted_card($post_id)
                : '';

            if ($quote_preview_html === '') {
                wp_send_json_error('Could not build quote preview.');
            }

            wp_send_json_success([
                'post_id' => $post_id,
                'post_title' => get_the_title($post_id),
                'quote_preview_html' => $quote_preview_html,
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not load quote preview.');
        }
    }

    /**
     * Handle saving custom moods list
     */
    public function handle_save_custom_moods()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!is_user_logged_in() || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $user_id = get_current_user_id();
            $moods_json = wp_unslash($_POST['moods'] ?? '');
            $moods = json_decode($moods_json, true);

            if (!is_array($moods)) {
                wp_send_json_error('Invalid moods data.');
            }

            // Sanitize each mood
            $sanitized_moods = [];
            foreach ($moods as $mood) {
                if (isset($mood['emoji']) && isset($mood['emotion'])) {
                    $sanitized_moods[] = [
                        'emoji' => sanitize_text_field($mood['emoji']),
                        'emotion' => sanitize_text_field($mood['emotion'])
                    ];
                }
            }

            update_user_meta($user_id, '_bitstream_custom_moods', $sanitized_moods);

            // Handle propagating edits to previous posts
            $edits_json = wp_unslash($_POST['edits'] ?? '');
            $edits = json_decode($edits_json, true);
            if (is_array($edits)) {
                foreach ($edits as $old_key => $new_mood) {
                    $parts = explode('|', $old_key, 2);
                    if (count($parts) !== 2) {
                        continue;
                    }
                    $old_emoji = sanitize_text_field($parts[0]);
                    $old_emotion = sanitize_text_field($parts[1]);

                    $new_emoji = sanitize_text_field($new_mood['emoji'] ?? '');
                    $new_emotion = sanitize_text_field($new_mood['emotion'] ?? '');

                    if (empty($new_emotion) || ($old_emoji === $new_emoji && $old_emotion === $new_emotion)) {
                        continue;
                    }

                    /** @var \wpdb $wpdb */
                    global $wpdb;
                    $matched_post_ids = $wpdb->get_col($wpdb->prepare(
                        "SELECT DISTINCT p.ID
                         FROM {$wpdb->posts} p
                         INNER JOIN {$wpdb->postmeta} pm1 ON p.ID = pm1.post_id
                         INNER JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id
                         WHERE p.post_type = 'bit'
                           AND p.post_author = %d
                           AND pm1.meta_key = '_bitstream_mood_emoji'
                           AND pm1.meta_value = %s
                           AND pm2.meta_key = '_bitstream_mood_emotion'
                           AND pm2.meta_value = %s",
                        $user_id,
                        $old_emoji,
                        $old_emotion
                    ));

                    if (!empty($matched_post_ids)) {
                        $placeholders = implode(',', array_fill(0, count($matched_post_ids), '%d'));
                        
                        // Update emoji in one query
                        $wpdb->query($wpdb->prepare(
                            "UPDATE {$wpdb->postmeta}
                             SET meta_value = %s
                             WHERE meta_key = '_bitstream_mood_emoji'
                               AND post_id IN ({$placeholders})",
                            array_merge([$new_emoji], $matched_post_ids)
                        ));

                        // Update emotion in one query
                        $wpdb->query($wpdb->prepare(
                            "UPDATE {$wpdb->postmeta}
                             SET meta_value = %s
                             WHERE meta_key = '_bitstream_mood_emotion'
                               AND post_id IN ({$placeholders})",
                            array_merge([$new_emotion], $matched_post_ids)
                        ));

                        foreach ($matched_post_ids as $pid) {
                            clean_post_cache($pid);
                        }
                        // The meta was changed directly, so no save hook cleared the mood counts.
                        delete_transient('bitstream_emotion_counts');
                    }
                }
            }

            wp_send_json_success([
                'message' => 'Custom moods saved successfully.',
                'custom_moods' => $sanitized_moods
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error('An error occurred while saving custom moods.');
        }
    }

    /**
     * Save custom mood to user's library if not predefined
     */
    private function maybe_save_custom_mood_to_list($user_id, $emoji, $emotion)
    {
        if (empty($emotion)) {
            return;
        }

        $predefined = [
            'happy' => '😊',
            'sad' => '😢',
            'tired' => '😴',
            'excited' => '🤩',
            'silly' => '🤪',
            'pensive' => '🤔',
            'angry' => '😠',
            'relieved' => '😌',
            'mind-blown' => '🤯'
        ];

        // Check case-insensitive match
        $lower_emotion = strtolower($emotion);
        if (isset($predefined[$lower_emotion]) && $predefined[$lower_emotion] === $emoji) {
            return; // Predefined mood, don't save
        }

        // Retrieve saved custom moods list
        $custom_moods = get_user_meta($user_id, '_bitstream_custom_moods', true);
        if (!is_array($custom_moods)) {
            $custom_moods = [];
        }

        // Check if already in the list
        $exists = false;
        foreach ($custom_moods as $mood) {
            if (isset($mood['emoji']) && isset($mood['emotion']) && $mood['emoji'] === $emoji && strcasecmp($mood['emotion'], $emotion) === 0) {
                $exists = true;
                break;
            }
        }

        if (!$exists) {
            $custom_moods[] = [
                'emoji' => $emoji,
                'emotion' => $emotion
            ];
            update_user_meta($user_id, '_bitstream_custom_moods', $custom_moods);
        }
    }

    /**
     * AJAX handler to save (add or update) a ReBit mapping
     */
    public function handle_save_rebit_mapping()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $mode = sanitize_key($_POST['mode'] ?? 'add');
        $domain = sanitize_text_field($_POST['domain'] ?? '');
        $label = sanitize_text_field($_POST['label'] ?? '');
        $icon = sanitize_text_field($_POST['icon'] ?? '');
        $original_domain = sanitize_text_field($_POST['original_domain'] ?? '');

        if (empty($domain) || empty($label) || empty($icon)) {
            wp_send_json_error(['message' => __('Domain, label, and icon are all required.', 'bitstream')], 400);
        }

        if ($mode === 'edit') {
            if (empty($original_domain)) {
                $original_domain = $domain;
            }
            $success = BitStream_ReBit_Mappings::update_mapping($original_domain, $domain, $label, $icon);
            if (!$success) {
                wp_send_json_error(['message' => __('Failed to update mapping. Check for duplicate domain or invalid data.', 'bitstream')], 400);
            }
            $message = __('Mapping updated successfully.', 'bitstream');
        } else {
            $success = BitStream_ReBit_Mappings::add_mapping($domain, $label, $icon);
            if (!$success) {
                wp_send_json_error(['message' => __('A mapping for this domain already exists.', 'bitstream')], 400);
            }
            $message = __('Mapping added successfully.', 'bitstream');
        }

        wp_send_json_success([
            'message'  => $message,
            'mapping'  => [
                'domain' => BitStream_ReBit_Mappings::normalize_domain($domain),
                'label'  => $label,
                'icon'   => $icon,
            ],
            'mappings' => BitStream_ReBit_Mappings::get_all_mappings(),
        ]);
    }

    /**
     * AJAX handler to delete a ReBit mapping
     */
    public function handle_delete_rebit_mapping()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $domain = sanitize_text_field($_POST['domain'] ?? '');
        if (empty($domain)) {
            wp_send_json_error(['message' => __('Domain is required.', 'bitstream')], 400);
        }

        $normalized = BitStream_ReBit_Mappings::normalize_domain($domain);
        $all = BitStream_ReBit_Mappings::get_all_mappings();
        $deleted_item = null;
        foreach ($all as $item) {
            if (BitStream_ReBit_Mappings::normalize_domain($item['domain']) === $normalized) {
                $deleted_item = $item;
                break;
            }
        }

        $success = BitStream_ReBit_Mappings::remove_mapping($domain);
        if (!$success) {
            wp_send_json_error(['message' => __('Mapping not found or could not be removed.', 'bitstream')], 404);
        }

        wp_send_json_success([
            'message' => __('Mapping removed.', 'bitstream'),
            'deleted' => $deleted_item,
            'mappings' => BitStream_ReBit_Mappings::get_all_mappings(),
        ]);
    }

    /**
     * AJAX handler to add a preset mapping
     */
    public function handle_add_rebit_preset()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $preset_key = sanitize_text_field($_POST['preset_key'] ?? '');
        $presets = BitStream_ReBit_Mappings::get_rebit_presets();

        if (empty($preset_key) || !isset($presets[$preset_key])) {
            wp_send_json_error(['message' => __('Preset not found.', 'bitstream')], 400);
        }

        $preset = $presets[$preset_key];
        $success = BitStream_ReBit_Mappings::add_mapping($preset['domain'], $preset['label'], $preset['icon']);

        if (!$success) {
            wp_send_json_error(['message' => __('A mapping for this domain already exists.', 'bitstream')], 400);
        }

        wp_send_json_success([
            'message'  => sprintf(__('Added %s preset successfully.', 'bitstream'), $preset['label']),
            'mapping'  => $preset,
            'mappings' => BitStream_ReBit_Mappings::get_all_mappings(),
        ]);
    }

    /**
     * AJAX handler to reset mappings to factory defaults
     */
    public function handle_reset_rebit_mappings()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $defaults = BitStream_ReBit_Mappings::reset_default_mappings();

        wp_send_json_success([
            'message'  => __('ReBit mappings have been reset to factory defaults.', 'bitstream'),
            'mappings' => $defaults,
        ]);
    }
}
