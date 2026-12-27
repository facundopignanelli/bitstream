<?php
/**
 * AJAX endpoints for the composer: saving a bit or rebit (new, edited, draft, scheduled),
 * loading a bit into the composer for editing, and deleting a bit.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Composer_Ajax
{
    public function __construct()
    {
        add_action('wp_ajax_bitstream_submit_composer', [$this, 'handle_submit_composer']);
        add_action('wp_ajax_bitstream_get_post_edit_data', [$this, 'handle_get_post_edit_data']);
        add_action('wp_ajax_bitstream_delete_post', [$this, 'handle_delete_post']);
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
                $editing_post = $this->bit_user_can_or_stop($edit_post_id, 'edit_post');

                // A bit in the Trash is restored from WP Admin, not by saving over it.
                if ($editing_post->post_status === 'trash') {
                    wp_send_json_error('This bit is in the Trash.');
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

            $mood_emoji = sanitize_text_field(wp_unslash($_POST['bit_mood_emoji'] ?? ''));
            $mood_emotion = sanitize_text_field(wp_unslash($_POST['bit_mood_emotion'] ?? ''));

            // Plain text, kept exactly as typed ("x<y", "I <3 it"): escaped, minus invisible control
            // characters. Not wp_kses(): older WordPress versions turn a typed "&#39;" into "'" there.
            $text = wp_kses_no_null(htmlspecialchars((string) wp_unslash($_POST['bit_content'] ?? ''), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ['slash_zero' => 'keep']);

            if ($composer_type === 'bit') {
                $content = $text;
                
                $attachment_ids = $this->read_attachment_ids($_POST, $edit_post_id);
                
                $rebit_url = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));

                $quote_post_id = intval($_POST['quote_post_id'] ?? 0);
                $schedule = $this->build_schedule_args($_POST);

                $schedule = $this->resolve_save_status($schedule, $save_as_draft || $is_auto_draft, $editing_post);

                // Allow saving empty drafts for auto-save
                if (!$save_as_draft && !$is_auto_draft) {
                    if (trim(wp_strip_all_tags($content)) === '' && empty($attachment_ids) && empty($mood_emotion) && empty($rebit_url) && $quote_post_id <= 0) {
                        wp_send_json_error('Bit content, media, or mood is required.');
                    }
                }

                $this->ensure_can_publish($schedule['post_status']);

                $post_content = $this->assemble_post_content($content, $attachment_ids);

                $post_id = $this->save_bit_post($schedule, $post_content, $is_update ? $edit_post_id : 0, $author_id, 'Bit');

                $this->save_quoted_bit($post_id, $quote_post_id, true);

                // A link attached to the bit (shown as a link or embed card under it).
                if (!empty($rebit_url) && filter_var($rebit_url, FILTER_VALIDATE_URL)) {
                    BitStream_Link_Data::save($post_id, $rebit_url, self::read_link_fields($_POST, $post_id));
                } else {
                    BitStream_Link_Data::clear($post_id);
                }

                $this->persist_common_metadata($post_id, $author_id, $attachment_ids, $mood_emoji, $mood_emotion, $is_update);
                $this->build_composer_response($post_id, $is_update, $save_as_draft, $schedule, 'Bit');
            }

            $is_bit_to_rebit_conversion = $is_update && !BitStream_Bit::is_rebit($edit_post_id);

            $url = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));
            if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                wp_send_json_error('A valid URL is required for Rebit.');
            }

                        $attachment_ids = $this->read_attachment_ids($_POST, $edit_post_id);

            $schedule = $this->build_schedule_args($_POST);

            $schedule = $this->resolve_save_status($schedule, $save_as_draft || $is_auto_draft, $editing_post);

            $this->ensure_can_publish($schedule['post_status']);

            $post_content = $this->assemble_post_content($text, $attachment_ids);

            $post_id = $this->save_bit_post($schedule, $post_content, $is_update ? $edit_post_id : 0, $author_id, 'Rebit');

            BitStream_Link_Data::save($post_id, $url, self::read_link_fields($_POST, $post_id));

            $this->save_quoted_bit($post_id, intval($_POST['quote_post_id'] ?? 0), $is_bit_to_rebit_conversion);

            $this->persist_common_metadata($post_id, $author_id, $attachment_ids, $mood_emoji, $mood_emotion, $is_update);
            $this->build_composer_response($post_id, $is_update, $save_as_draft, $schedule, 'Rebit');
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'An error occurred while creating the post.');
        }
    }

    /**
     * Build post status and date args from the composer's schedule fields (bit_schedule_*, the
     * same for bits and rebits).
     *
     * @param array $input $_POST, after the nonce check.
     */
    private function build_schedule_args(array $input)
    {
        $schedule_enabled = sanitize_key(wp_unslash($input['bit_schedule_enabled'] ?? '')) === '1';

        if (!$schedule_enabled) {
            return [
                'post_status' => 'publish',
                'post_date' => current_time('mysql'),
                'post_date_gmt' => current_time('mysql', true),
                'is_scheduled' => false,
            ];
        }

        $datetime_raw = sanitize_text_field(wp_unslash($input['bit_schedule_datetime'] ?? ''));
        if (empty($datetime_raw)) {
            throw new Exception('Please choose a date and time to schedule this post.');
        }

        $timezone = wp_timezone();
        // The composer also sends the exact moment in UTC (from the writer's own clock); the
        // local value is read in the site's timezone only when that is missing.
        $utc_raw = sanitize_text_field(wp_unslash($input['bit_schedule_utc'] ?? ''));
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
     * The link card fields edited in the composer, for BitStream_Link_Data::save().
     *
     * @param array $input $_POST, after the nonce check.
     */
    public static function read_link_fields(array $input, $post_id)
    {
        return [
            'title' => sanitize_text_field(wp_unslash($input['rebit_og_title'] ?? '')),
            'description' => sanitize_textarea_field(wp_unslash($input['rebit_og_desc'] ?? '')),
            'image' => esc_url_raw(wp_unslash($input['rebit_og_image'] ?? '')),
            'image_removed' => sanitize_key(wp_unslash($input['rebit_og_image_removed'] ?? '')) === '1',
            'attachment_id' => BitStream_Media::get_valid_attachment_id(isset($input['rebit_attachment_id']) ? (int) $input['rebit_attachment_id'] : 0, $post_id),
        ];
    }

    /**
     * Attachment IDs sent by the composer (a list, or a single ID from older clients).
     *
     * @param array $input $_POST, after the nonce check.
     */
    private function read_attachment_ids(array $input, $edit_post_id)
    {
        $attachment_ids = BitStream_Media::parse_attachment_ids(sanitize_text_field(wp_unslash($input['bit_attachment_ids'] ?? '')), $edit_post_id);
        if (empty($attachment_ids)) {
            $single_id = BitStream_Media::get_valid_attachment_id(isset($input['bit_attachment_id']) ? (int) $input['bit_attachment_id'] : 0, $edit_post_id);
            if ($single_id > 0) {
                $attachment_ids[] = $single_id;
            }
        }
        return array_slice($attachment_ids, 0, BitStream_Media::MAX_MEDIA);
    }

    /**
     * Final status and date of a saved bit: drafts stay drafts (keeping their date when edited),
     * editing a published bit keeps it published at its original date unless it is rescheduled,
     * and a private bit (made private in WP Admin) stays private: the composer never makes it public.
     */
    private function resolve_save_status(array $schedule, $as_draft, $editing_post)
    {
        if ($as_draft) {
            $schedule['post_status'] = 'draft';
            $schedule['is_scheduled'] = false;
            if ($editing_post) {
                $schedule['post_date'] = $editing_post->post_date;
                $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
            }
        } elseif ($editing_post && $editing_post->post_status === 'private') {
            $schedule['post_status'] = 'private';
            $schedule['is_scheduled'] = false;
            $schedule['post_date'] = $editing_post->post_date;
            $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
        } elseif ($editing_post && $editing_post->post_status === 'publish' && !$schedule['is_scheduled']) {
            $schedule['post_status'] = 'publish';
            $schedule['post_date'] = $editing_post->post_date;
            $schedule['post_date_gmt'] = $editing_post->post_date_gmt;
        }
        return $schedule;
    }

    /**
     * Insert a new bit, or update $edit_post_id. Sends a JSON error (and stops) on failure.
     */
    private function save_bit_post(array $schedule, $post_content, $edit_post_id, $author_id, $label)
    {
        $post_args = [
            'post_type' => 'bit',
            'post_status' => $schedule['post_status'],
            'post_content' => wp_slash($post_content), // WordPress removes one level of "\" when saving
            'comment_status' => 'open',
            'post_date' => $schedule['post_date'],
            'post_date_gmt' => $schedule['post_date_gmt'],
        ];

        if ($edit_post_id > 0) {
            $post_args['ID'] = $edit_post_id;
            $post_id = wp_update_post($post_args, true);
        } else {
            $post_args['post_author'] = $author_id;
            $post_id = wp_insert_post($post_args, true);
        }

        if (is_wp_error($post_id)) {
            wp_send_json_error($edit_post_id > 0 ? "Failed to update {$label}." : "Failed to create {$label}.");
        }
        return (int) $post_id;
    }

    /**
     * Store the bit being quoted (only a published bit can be quoted); with no quote, remove
     * the old one when $clear_if_none.
     */
    private function save_quoted_bit($post_id, $quote_post_id, $clear_if_none)
    {
        if ($quote_post_id > 0) {
            if (BitStream_Bit::is_published($quote_post_id)) {
                update_post_meta($post_id, '_bitstream_quoted_bit', $quote_post_id);
            }
        } elseif ($clear_if_none) {
            delete_post_meta($post_id, '_bitstream_quoted_bit');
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
        $media_markup = BitStream_Media::build_media_markup($attachment_ids);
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
        BitStream_Bit_Media::assign_attachments_to_bit($post_id, $attachment_ids);

        if (!empty($mood_emotion)) {
            update_post_meta($post_id, '_bitstream_mood_emoji', wp_slash($mood_emoji));
            update_post_meta($post_id, '_bitstream_mood_emotion', wp_slash($mood_emotion));
        } else {
            delete_post_meta($post_id, '_bitstream_mood_emoji');
            delete_post_meta($post_id, '_bitstream_mood_emotion');
        }

        BitStream_Moods::maybe_save_custom_mood_to_list($author_id, $mood_emoji, $mood_emotion);

        if ($is_update) {
            BitStream_Share_Images::clear_share_image_cache($post_id);
            BitStream_Share_Images::clear_share_image_cache_for_quoters($post_id);
        }

        // $author_id is the user saving; when an editor edits someone else's bit,
        // the counts that change are the bit author's.
        $post_author = (int) get_post_field('post_author', $post_id);
        BitStream_Composer_Form::flush_user_post_counts($post_author ?: $author_id);
        if ($post_author && $post_author !== (int) $author_id) {
            BitStream_Composer_Form::flush_user_post_counts($author_id);
        }
    }

    /**
     * Send the composer's success reply: the message to show, the bit's ID and whether it was
     * scheduled (the script then opens the feed or the Scheduled list).
     *
     * @param int    $post_id
     * @param bool   $is_update
     * @param bool   $save_as_draft
     * @param array  $schedule
     * @param string $item_label
     */
    private function build_composer_response($post_id, $is_update, $save_as_draft, array $schedule, $item_label = 'Bit')
    {
        $message = $save_as_draft
            ? ($is_update ? 'Draft updated successfully.' : 'Saved as draft.')
            : ($is_update
                ? ($schedule['is_scheduled'] ? "{$item_label} updated and scheduled successfully." : "{$item_label} updated successfully.")
                : ($schedule['is_scheduled'] ? "{$item_label} scheduled successfully." : "{$item_label} published successfully."));

        wp_send_json_success([
            'message'      => $message,
            'post_id'      => $post_id,
            'is_scheduled' => $schedule['is_scheduled'],
        ]);
    }

    /**
     * Return the fields of a bit for editing in the composer (edit from the timeline, or open a
     * draft or scheduled bit from its list).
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

            wp_send_json_success($this->build_edit_data($this->bit_user_can_or_stop($post_id, 'edit_post')));
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not load post data.');
        }
    }

    /**
     * The bit, if the current user may do $cap ('edit_post', 'delete_post') to it; otherwise
     * answers the AJAX request with an error and stops.
     *
     * @return WP_Post
     */
    private function bit_user_can_or_stop($post_id, $cap)
    {
        $post = get_post((int) $post_id);
        if (!$post || $post->post_type !== 'bit') {
            wp_send_json_error('Post not found.');
        }
        if (!current_user_can($cap, $post->ID)) {
            wp_send_json_error('Insufficient permissions.', 403);
        }
        return $post;
    }

    /**
     * Collect everything the composer needs to edit a bit.
     */
    private function build_edit_data(WP_Post $post)
    {
        $post_id = (int) $post->ID;

        $quote_post_id = BitStream_Bit::quote_id($post_id);
        $rebit_url = BitStream_Bit::rebit_url($post_id);
        $is_rebit = $rebit_url !== '';
        $mood = BitStream_Bit::mood($post_id);

        // Attachments (older bits may only have a featured image).
        $attachment_ids = BitStream_Bit::media_ids($post_id);
        if (!$attachment_ids && get_post_thumbnail_id($post_id)) {
            $attachment_ids = [(int) get_post_thumbnail_id($post_id)];
        }
        $attachment_id = $attachment_ids ? $attachment_ids[0] : 0;
        $attachment_ids_str = implode(',', $attachment_ids);

        $attachments = [];
        foreach ($attachment_ids as $id) {
            if (wp_get_attachment_url($id) && get_post_mime_type($id)) {
                $attachments[] = BitStream_Media::attachment_payload($id);
            }
        }

        $is_scheduled = $post->post_status === 'future';

        $data = [
            'post_id' => $post_id,
            // A bit that quotes another is edited as a bit even if it also has a link.
            'post_type' => ($is_rebit && $quote_post_id <= 0) ? 'rebit' : 'bit',
            'is_rebit' => $is_rebit,
            'post_status' => $post->post_status,
            'content' => BitStream_Bit::text($post->post_content),
            'attachment_id' => $attachment_id > 0 ? $attachment_id : 0,
            'attachment_url' => $attachment_id > 0 ? (string) wp_get_attachment_url($attachment_id) : '',
            'attachment_mime' => $attachment_id > 0 ? (string) get_post_mime_type($attachment_id) : '',
            'attachment_ids' => $attachment_ids_str,
            'attachments' => $attachments,
            'schedule_enabled' => $is_scheduled ? '1' : '0',
            'schedule_datetime' => $is_scheduled ? mysql2date('Y-m-d\TH:i', $post->post_date, false) : '',
            'schedule_datetime_utc' => $is_scheduled ? mysql2date('Y-m-d\TH:i:s\Z', $post->post_date_gmt, false) : '',
            'mood_emoji' => $mood['emoji'],
            'mood_emotion' => $mood['emotion'],
            'rebit_url' => '',
            'og_title' => '',
            'og_desc' => '',
            'og_image' => '',
            'rebit_attachment_id' => 0,
            'quote_post_id' => 0,
        ];

        if ($is_rebit) {
            $rebit_attachment_id = intval(get_post_meta($post_id, '_bitstream_rebit_attachment_id', true));
            if ($rebit_attachment_id <= 0) {
                $rebit_attachment_id = $attachment_id;
            }
            $data['rebit_url'] = esc_url_raw($rebit_url);
            $summary = BitStream_Link_Data::get_summary($post_id);
            $data['og_title'] = $summary['title'];
            $data['og_desc'] = $summary['description'];
            $data['og_image'] = $summary['image'];
            $data['rebit_attachment_id'] = $rebit_attachment_id > 0 ? $rebit_attachment_id : 0;
        }

        if ($quote_post_id > 0) {
            $data['quote_post_id'] = $quote_post_id;
            $data['quote_preview_html'] = BitStream_Content_Display::render_nested_quoted_card($quote_post_id);
        }

        return $data;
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
            $this->bit_user_can_or_stop($post_id, 'delete_post');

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
}
