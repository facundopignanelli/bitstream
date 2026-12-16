<?php
/**
 * Moods: the preset list and each writer's custom moods (renaming one updates their bits).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Moods
{
    /** Moods every composer offers (the browser gets this list as bitstream_ajax.preset_moods). */
    const PRESET_MOODS = [
        ['emoji' => '😊', 'emotion' => 'Happy'],
        ['emoji' => '😢', 'emotion' => 'Sad'],
        ['emoji' => '😴', 'emotion' => 'Tired'],
        ['emoji' => '🤩', 'emotion' => 'Excited'],
        ['emoji' => '🤪', 'emotion' => 'Silly'],
        ['emoji' => '🤔', 'emotion' => 'Pensive'],
        ['emoji' => '😠', 'emotion' => 'Angry'],
        ['emoji' => '😌', 'emotion' => 'Relieved'],
        ['emoji' => '🤯', 'emotion' => 'Mind-blown'],
    ];

    public function __construct()
    {
        add_action('wp_ajax_bitstream_save_custom_moods', [$this, 'handle_save_custom_moods']);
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
    public static function maybe_save_custom_mood_to_list($user_id, $emoji, $emotion)
    {
        if (empty($emotion)) {
            return;
        }

        foreach (self::PRESET_MOODS as $preset) {
            if ($preset['emoji'] === $emoji && strcasecmp($preset['emotion'], $emotion) === 0) {
                return; // Preset moods are always offered; only custom ones are saved.
            }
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
     * Get counts of active emotions from published bits.
     *
     * Returns an array of arrays containing 'emotion', 'emoji', and 'count'.
     * Cached via transient.
     */
    public static function get_emotion_counts()
    {
        $cached = get_transient('bitstream_emotion_counts');
        if (is_array($cached)) {
            return $cached;
        }

        global $wpdb;
        $results = $wpdb->get_results(
            "SELECT pm_emotion.meta_value AS emotion, pm_emoji.meta_value AS emoji, COUNT(p.ID) AS count
             FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} pm_emotion ON p.ID = pm_emotion.post_id AND pm_emotion.meta_key = '_bitstream_mood_emotion'
             LEFT JOIN {$wpdb->postmeta} pm_emoji ON p.ID = pm_emoji.post_id AND pm_emoji.meta_key = '_bitstream_mood_emoji'
             WHERE p.post_type = 'bit' AND p.post_status = 'publish' AND p.post_password = '' AND pm_emotion.meta_value != ''
             GROUP BY pm_emotion.meta_value, pm_emoji.meta_value
             ORDER BY count DESC"
        );

        $emotions = [];
        foreach ($results as $row) {
            $emotion = trim($row->emotion);
            $emoji = trim($row->emoji);
            $count = intval($row->count);
            
            $key = mb_strtolower($emotion, 'UTF-8');
            if (isset($emotions[$key])) {
                $emotions[$key]['count'] += $count;
            } else {
                $emotions[$key] = [
                    'emotion' => $emotion,
                    'emoji'   => $emoji,
                    'count'   => $count
                ];
            }
        }

        // Sort by count descending
        uasort($emotions, function ($a, $b) {
            return $b['count'] - $a['count'];
        });

        set_transient('bitstream_emotion_counts', $emotions, HOUR_IN_SECONDS);
        return $emotions;
    }
}
