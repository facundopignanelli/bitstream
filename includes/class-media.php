<?php
/**
 * Media helpers shared by uploads, the composer and the share target: accepted types and
 * sizes, creating attachments, the composer payload of an attachment, which attachments a
 * user may use, and the gallery markup of a bit.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Media
{
    /** Most media items one bit can have (the browser gets it as bitstream_ajax.max_media). */
    const MAX_MEDIA = 10;

    /** Video types BitStream accepts for its own uploads even if the site does not list them. */
    const EXTRA_VIDEO_MIMES = [
        'mp4|m4v' => 'video/mp4',
        'mov'     => 'video/quicktime',
        'webm'    => 'video/webm',
        '3gp|3gpp'=> 'video/3gpp',
        'mkv'     => 'video/x-matroska',
        'avi'     => 'video/avi',
    ];

    /** Image types every browser shows; others (HEIC…) are shown through a JPEG size. */
    const WEB_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Chunked uploads one user may have in progress at once. */
    const MAX_PARALLEL_UPLOADS = 5;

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

    public static function upload_too_large_message()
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
     * Extension => MIME type for every image and video type BitStream accepts, for the browser
     * (it names pasted and shared files and fills in missing types with it).
     *
     * @return array<string,string>
     */
    public static function media_types_by_extension()
    {
        $types = [];
        foreach (self::allowed_media_mimes() + self::EXTRA_VIDEO_MIMES as $extensions => $mime) {
            foreach (explode('|', $extensions) as $ext) {
                if (!isset($types[$ext])) {
                    $types[$ext] = $mime;
                }
            }
        }
        return $types;
    }

    /**
     * Add the extension for $mime to a file name that has none (pasted or shared files are often
     * named "blob"), so WordPress can check the file's type. Names with an extension are kept.
     */
    public static function filename_with_extension($filename, $mime)
    {
        $filename = (string) $filename;
        $mime = strtolower(trim((string) $mime));
        if ($mime === '' || pathinfo($filename, PATHINFO_EXTENSION) !== '') {
            return $filename;
        }
        foreach (self::allowed_media_mimes() as $extensions => $type) {
            if ($type === $mime) {
                return $filename . '.' . strtok($extensions, '|');
            }
        }
        // Videos of a type the site does not list keep the old default.
        return strpos($mime, 'video/') === 0 ? $filename . '.mp4' : $filename;
    }

    /**
     * Create a BitStream attachment from a file already in the uploads folder (composer uploads,
     * share-sheet uploads, crops): HEIC/HEIF becomes JPEG, only images and videos are accepted,
     * and the attachment is marked as BitStream media.
     *
     * @param string $file_path Absolute file path.
     * @param string $title     Attachment title (default: the file name).
     * @return int Attachment ID.
     * @throws Exception When the file type is not allowed or the attachment cannot be created.
     */
    public static function create_attachment($file_path, $title = '')
    {
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $mime_type = (string) wp_check_filetype(basename($file_path), null)['type'];
        if ($mime_type === '' && function_exists('mime_content_type')) {
            $mime_type = (string) mime_content_type($file_path);
        }
        if (strpos($mime_type, 'image/') !== 0 && strpos($mime_type, 'video/') !== 0) {
            @unlink($file_path);
            throw new Exception('Unsupported file format. Only images and videos are allowed.');
        }

        // HEIC/HEIF becomes a full-quality JPEG so every browser can show and crop it.
        $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        if (in_array($ext, ['heic', 'heif'], true) || in_array($mime_type, ['image/heic', 'image/heif'], true)) {
            $editor = wp_get_image_editor($file_path);
            if (!is_wp_error($editor)) {
                $jpg_path = trailingslashit(pathinfo($file_path, PATHINFO_DIRNAME)) . pathinfo($file_path, PATHINFO_FILENAME) . '.jpg';
                $saved = $editor->save($jpg_path, 'image/jpeg');
                if (!is_wp_error($saved) && file_exists($jpg_path)) {
                    @unlink($file_path);
                    $file_path = $jpg_path;
                    $mime_type = 'image/jpeg';
                }
            }
        }

        $attachment_id = wp_insert_attachment([
            'post_mime_type' => $mime_type,
            'post_title'     => sanitize_text_field($title !== '' ? $title : pathinfo($file_path, PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'inherit',
        ], $file_path);
        if (is_wp_error($attachment_id) || !$attachment_id) {
            throw new Exception('Could not create attachment.');
        }

        wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $file_path));
        self::mark_as_bitstream_media($attachment_id);

        return (int) $attachment_id;
    }

    /**
     * Flags media created by BitStream (cleanup only ever considers these, after a grace period).
     */
    public static function mark_as_bitstream_media($attachment_id)
    {
        update_post_meta($attachment_id, '_bitstream_uploaded_via_composer', 1);
        update_post_meta($attachment_id, '_bitstream_upload_created_at', time());
    }

    /**
     * What the composer needs to show and crop an attachment.
     */
    public static function attachment_payload($attachment_id)
    {
        $url = (string) wp_get_attachment_url($attachment_id);
        $meta = wp_get_attachment_metadata($attachment_id);
        $mime = (string) get_post_mime_type($attachment_id);
        $is_image = strpos($mime, 'image/') === 0; // videos are shown and cropped as uploaded
        return [
            'id'           => (int) $attachment_id,
            'url'          => $url,
            'full_web_url' => $is_image ? self::get_highest_res_web_url($attachment_id, $url) : $url,
            'preview_url'  => $is_image ? self::get_best_preview_url($attachment_id, $url) : $url,
            'width'        => !empty($meta['width']) ? (int) $meta['width'] : 0,
            'height'       => !empty($meta['height']) ? (int) $meta['height'] : 0,
            'mime'         => $mime,
        ];
    }

    /**
     * Preview URL of an image: its largest generated size up to "large", else the original.
     *
     * @param int    $attachment_id
     * @param string $fallback_url The original's URL.
     * @return string
     */
    private static function get_best_preview_url($attachment_id, $fallback_url)
    {
        $preview_url = self::first_size_url($attachment_id, ['large', 'medium_large', 'medium', 'thumbnail'])
            ?: wp_get_attachment_image_url($attachment_id, 'full');
        return $preview_url ?: $fallback_url;
    }

    /**
     * URL of the first of these generated sizes the image has, or ''.
     *
     * @param int      $attachment_id
     * @param string[] $sizes Size names, preferred first.
     * @return string
     */
    private static function first_size_url($attachment_id, array $sizes)
    {
        $metadata = wp_get_attachment_metadata($attachment_id);
        foreach ($sizes as $size) {
            if (isset($metadata['sizes'][$size])) {
                $url = wp_get_attachment_image_url($attachment_id, $size);
                if ($url) {
                    return $url;
                }
            }
        }
        return '';
    }

    /**
     * Highest-resolution URL of an image that browsers can show, for cropping and full display.
     *
     * @param int    $attachment_id
     * @param string $fallback_url The original's URL.
     * @return string
     */
    private static function get_highest_res_web_url($attachment_id, $fallback_url)
    {
        // Standard web formats are natively viewable at full resolution
        $path = (string)parse_url($fallback_url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, self::WEB_IMAGE_EXTENSIONS, true)) {
            return $fallback_url;
        }

        // For HEIC or non-web formats, the largest generated JPEG sub-size
        return self::first_size_url($attachment_id, ['2048x2048', '1536x1536', 'large', 'medium_large', 'medium']) ?: $fallback_url;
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
    public static function get_valid_attachment_id($attachment_id, $context_post_id = 0)
    {
        $attachment_id = intval($attachment_id);

        if ($attachment_id <= 0) {
            return 0;
        }

        $attachment_post = get_post($attachment_id);
        if (!$attachment_post || $attachment_post->post_type !== 'attachment') {
            return 0;
        }

        if (current_user_can('read_post', $attachment_id) || self::can_claim_attachment($attachment_id, $context_post_id)) {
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
    public static function can_claim_attachment($attachment_id, $post_id = 0)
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
    public static function parse_attachment_ids($raw, $context_post_id = 0)
    {
        $ids = [];
        foreach (explode(',', (string) $raw) as $id) {
            $valid = self::get_valid_attachment_id($id, $context_post_id);
            if ($valid > 0 && !in_array($valid, $ids, true)) {
                $ids[] = $valid;
            }
        }
        return $ids;
    }

    /**
     * Build media markup for Bit post content (supports multiple media gallery)
     */
    public static function build_media_markup($attachment_ids)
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

        // Full-size image with a cache buster (refreshed by BitStream_Content_Display::refresh_media_cache_busters()).
        $image = static function ($attachment_id, $class, $attrs = '') {
            $url = add_query_arg('t', (int) get_post_modified_time('U', false, $attachment_id), (string) wp_get_attachment_image_url($attachment_id, 'full'));
            $alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
            return sprintf('<img src="%s" alt="%s" class="wp-image-%d%s"%s />', esc_url($url), esc_attr($alt), $attachment_id, $class ? ' ' . $class : '', $attrs);
        };

        if ($count === 1) {
            $attachment_id = $attachment_ids[0];
            if (wp_attachment_is('image', $attachment_id)) {
                return $image($attachment_id, '');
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
            // Past the fourth item: hidden in the grid, still in the lightbox.
            $class = 'bitstream-gallery-item' . ($index >= 4 ? ' bitstream-gallery-item-hidden' : '');
            
            $item_html = '';
            if (wp_attachment_is('image', $attachment_id)) {
                $item_html = $image($attachment_id, 'bitstream-gallery-media', sprintf(' data-index="%d"', $index));
            } elseif (wp_attachment_is('video', $attachment_id)) {
                $video_url = wp_get_attachment_url($attachment_id);
                if ($video_url) {
                    $item_html = sprintf(
                        '<div class="bitstream-gallery-video-container"><video class="bitstream-video-attachment bitstream-gallery-media" preload="metadata" playsinline controlsList="nodownload noplaybackrate" disablepictureinpicture src="%s" data-index="%d"></video><div class="bitstream-gallery-video-play-overlay"><i class="fa-solid fa-play"></i></div></div>',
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
                if ($index === 3 && $count > 4) {
                    $overlay_html = sprintf('<div class="bitstream-gallery-overlay"><span>+%d</span></div>', $count - 3);
                    $html .= sprintf('<div class="%s bitstream-gallery-item-has-overlay" data-index="%d">%s%s</div>', esc_attr($class), $index, $item_html, $overlay_html);
                } else {
                    $html .= sprintf('<div class="%s" data-index="%d">%s</div>', esc_attr($class), $index, $item_html);
                }
            }
        }
        
        $html .= '</div>';
        return $html;
    }

    /**
     * Post types that hold copies of other posts, not content of their own: a bit's media found
     * only there is not "used" (the ActivityPub plugin's outbox keeps the HTML of every
     * federated bit, which would otherwise keep its media forever). Filter:
     * `bitstream_media_usage_ignored_post_types`.
     *
     * @return string[]
     */
    public static function usage_ignored_post_types()
    {
        $types = apply_filters('bitstream_media_usage_ignored_post_types', ['ap_outbox', 'ap_inbox', 'ap_tombstone', 'ap_post', 'ap_actor']);
        return array_values(array_filter(array_map('strval', (array) $types)));
    }

    /**
     * Check if an attachment is still referenced by any post on the site.
     *
     * @param int   $attachment_id The attachment ID to check.
     * @param array $exclude_post_ids Optional array of post IDs to exclude.
     * @return bool
     */
    public static function is_attachment_used($attachment_id, $exclude_post_ids = [])
    {
        global $wpdb;

        $attachment_id = intval($attachment_id);
        if ($attachment_id <= 0) {
            return false;
        }

        $attachment = get_post($attachment_id);
        if (!$attachment || $attachment->post_type !== 'attachment') {
            return true; // Return true as a safeguard if post is not valid attachment
        }

        $exclude_post_ids = is_array($exclude_post_ids) ? $exclude_post_ids : [];
        $exclude_post_ids = array_values(array_unique(array_filter(array_map('intval', $exclude_post_ids))));
        if (empty($exclude_post_ids)) {
            $exclude_post_ids = [0];
        }

        // 1. Check parent post relation
        $parent_id = intval($attachment->post_parent);
        if ($parent_id > 0 && !in_array($parent_id, $exclude_post_ids, true)) {
            $parent = get_post($parent_id);
            // A bit in the Trash can still be restored, so its media stays until the Trash is emptied.
            if ($parent && $parent->post_status !== 'auto-draft') {
                return true;
            }
        }

        // Copies of posts (see usage_ignored_post_types()) do not count in the checks below.
        $ignored_types = self::usage_ignored_post_types();
        $not_ignored = static function ($column) use ($wpdb, $ignored_types) {
            return $ignored_types
                ? $wpdb->prepare(" AND {$column} NOT IN (" . implode(',', array_fill(0, count($ignored_types), '%s')) . ')', $ignored_types)
                : '';
        };

        // 2. Check metadata references (e.g. attached via composer postmeta like _bitstream_attachment_ids, etc.)
        $excluded_placeholders = implode(',', array_fill(0, count($exclude_post_ids), '%d'));
        $meta_query = $wpdb->prepare(
            "SELECT pm.post_id
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_value = %s
               AND pm.post_id NOT IN ({$excluded_placeholders})
               AND p.post_status <> 'auto-draft'",
            array_merge([strval($attachment_id)], $exclude_post_ids)
        ) . $not_ignored('p.post_type') . ' LIMIT 1';
        $meta_ref = $wpdb->get_var($meta_query);
        if (!empty($meta_ref)) {
            return true;
        }

        // 3. Check inline references inside post_content (combined into one query)
        $clauses = [];
        $args = [];

        $placeholders = implode(',', array_fill(0, count($exclude_post_ids), '%d'));
        $args = array_merge($args, $exclude_post_ids);

        $class_like = '%wp-image-' . $attachment_id . '%';
        $clauses[] = "post_content LIKE %s";
        $args[] = $class_like;

        $attachment_url = wp_get_attachment_url($attachment_id);
        if ($attachment_url) {
            $url_like = '%' . $wpdb->esc_like($attachment_url) . '%';
            $clauses[] = "post_content LIKE %s";
            $args[] = $url_like;
        }

        $clauses_str = implode(' OR ', $clauses);
        
        $query = "SELECT ID FROM {$wpdb->posts} 
                  WHERE ID NOT IN ({$placeholders}) 
                    AND post_status NOT IN ('auto-draft','inherit') 
                    AND ({$clauses_str}) ";

        $content_ref = $wpdb->get_var($wpdb->prepare($query, $args) . $not_ignored('post_type') . ' LIMIT 1');

        return !empty($content_ref);
    }
}
