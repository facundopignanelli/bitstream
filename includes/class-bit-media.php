<?php
/**
 * Which attachments belong to a bit: attaching the bit's media when it is saved and removing
 * BitStream uploads when the bit is permanently deleted.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Bit_Media
{
    public function __construct()
    {
        add_action('before_delete_post', [$this, 'handle_before_delete_post']);
    }

    /**
     * Attach the bit's media (in order) for ownership tracking and cleanup; an empty list removes it.
     */
    public static function assign_attachments_to_bit($post_id, $attachment_ids)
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
            $attachment_id = BitStream_Media::get_valid_attachment_id($id, $post_id);
            if ($attachment_id > 0) {
                $valid_ids[] = $attachment_id;
                // Other users' media is shown but never taken over.
                if (!BitStream_Media::can_claim_attachment($attachment_id, $post_id)) {
                    continue;
                }
                // Only files uploaded through BitStream for a bit (composer, share sheet, crops)
                // belong to it. Media picked from the Media Library is shown but left where it is,
                // so deleting the bit never deletes it from the library.
                $parent_id = (int) get_post_field('post_parent', $attachment_id);
                if ($parent_id !== (int) $post_id && !get_post_meta($attachment_id, '_bitstream_uploaded_via_composer', true)) {
                    continue;
                }
                if ($parent_id !== (int) $post_id) {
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
     * Collect possible attachment IDs referenced by a Bit (supports old and new formats).
     */
    public static function collect_bit_attachment_ids($post_id)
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
    public static function cleanup_bit_attachments($post_id)
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'bit') {
            return;
        }

        $attachment_ids = self::collect_bit_attachment_ids($post_id);
        if (empty($attachment_ids)) {
            return;
        }

        $excluded_reference_posts = array_values(array_unique(array_filter(array_map('intval', array_merge([$post_id], $attachment_ids)))));

        // Only media that belongs to this bit is deleted with it, never media it borrowed.
        $own = array_values(array_filter($attachment_ids, static function ($attachment_id) use ($post_id) {
            return $attachment_id > 0 && get_post_type($attachment_id) === 'attachment'
                && (int) get_post_field('post_parent', $attachment_id) === (int) $post_id;
        }));
        $used = array_flip(BitStream_Media::used_attachment_ids($own, $excluded_reference_posts));

        foreach ($own as $attachment_id) {
            if (!isset($used[$attachment_id])) {
                wp_delete_attachment($attachment_id, true);
            }
        }
    }

    /**
     * Remove the bit's BitStream uploads when it is permanently deleted (also from WP Admin).
     */
    public function handle_before_delete_post($post_id)
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'bit') {
            return;
        }

        self::cleanup_bit_attachments($post_id);
    }
}
