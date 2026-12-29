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
            $posted = array_map('sanitize_text_field', wp_unslash((array) ($_POST['moods'] ?? [])));

            // PHP drops fields past its max_input_vars limit: never save a shortened list.
            if (!isset($_POST['mood_count']) || absint($_POST['mood_count']) !== count($posted)) {
                wp_send_json_error('Invalid moods data.');
            }
            $sanitized_moods = array_values(array_filter(array_map([__CLASS__, 'parse_mood'], $posted)));

            update_user_meta($user_id, '_bitstream_custom_moods', wp_slash($sanitized_moods));

            // A renamed mood is renamed in the author's earlier bits too.
            $old = self::parse_mood(sanitize_text_field(wp_unslash($_POST['old_mood'] ?? '')));
            $new = self::parse_mood(sanitize_text_field(wp_unslash($_POST['new_mood'] ?? '')));
            if ($old && $new && $new['emotion'] !== '' && $old !== $new) {
                self::rename_in_bits($user_id, $old, $new);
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
     * A mood sent by the composer as "emoji|emotion".
     *
     * @param string $value
     * @return array|null ['emoji' => …, 'emotion' => …], or null when it is not a mood.
     */
    private static function parse_mood($value)
    {
        $parts = explode('|', $value, 2);
        return count($parts) === 2 ? ['emoji' => trim($parts[0]), 'emotion' => trim($parts[1])] : null;
    }

    /**
     * Change a mood in all the bits of an author that use it.
     */
    private static function rename_in_bits($user_id, array $old, array $new)
    {
        $post_ids = get_posts([
            'post_type'      => 'bit',
            'post_status'    => array_values(get_post_stati()),
            'author'         => $user_id,
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                ['key' => '_bitstream_mood_emoji', 'value' => $old['emoji']],
                ['key' => '_bitstream_mood_emotion', 'value' => $old['emotion']],
            ],
        ]);
        foreach ($post_ids as $post_id) {
            update_post_meta($post_id, '_bitstream_mood_emoji', wp_slash($new['emoji']));
            update_post_meta($post_id, '_bitstream_mood_emotion', wp_slash($new['emotion']));
        }
        if ($post_ids) {
            // Only the meta changed, so no save hook cleared the mood counts.
            delete_transient('bitstream_emotion_counts');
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
            update_user_meta($user_id, '_bitstream_custom_moods', wp_slash($custom_moods));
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
            $emoji = trim((string) $row->emoji);
            $count = intval($row->count);
            
            $key = bitstream_lower($emotion);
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
