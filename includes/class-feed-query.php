<?php
/**
 * BitStream Feed Query
 *
 * Reads the timeline filters (type, mood, month, search, hashtag) and builds the WP_Query
 * arguments for them, so the first page (shortcode) and "load more" (AJAX) always agree.
 *
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Feed_Query
{
    const TYPES = ['all', 'bits', 'rebits', 'emotions'];

    /**
     * Read and sanitise the filters from a request array.
     *
     * @param array  $source Usually $_GET (keys bitstream_type…) or $_POST (keys filter_type…).
     * @param string $prefix Key prefix: 'bitstream_' or 'filter_'.
     * @return array{type:string,emotion:string,month:string,search:string,hashtag:string}
     */
    public static function read_filters(array $source, $prefix)
    {
        $get = static function ($key) use ($source, $prefix) {
            $value = $source[$prefix . $key] ?? '';
            return is_string($value) ? wp_unslash($value) : '';
        };

        $type = sanitize_key($get('type'));
        $month = sanitize_text_field($get('month'));
        $hashtag = sanitize_text_field($get('hashtag'));

        return [
            'type' => in_array($type, self::TYPES, true) ? $type : 'all',
            'emotion' => trim(sanitize_text_field($get('emotion'))),
            'month' => preg_match('/^\d{4}-\d{2}$/', $month) ? $month : '',
            'search' => trim(sanitize_text_field($get('search'))),
            'hashtag' => preg_match('/^' . BitStream_Content_Display::HASHTAG_NAME . '$/u', $hashtag) ? $hashtag : '',
        ];
    }

    /**
     * WP_Query arguments for one page of the timeline.
     *
     * @param array $filters      From read_filters().
     * @param int   $per_page
     * @param int   $paged
     * @param int   $highlight_id Show only this bit (a shared link to one bit).
     */
    public static function build_args(array $filters, $per_page, $paged, $highlight_id = 0)
    {
        $args = [
            'post_type' => 'bit',
            'post_status' => 'publish',
            'posts_per_page' => (int) $per_page,
            'paged' => max(1, (int) $paged),
            'orderby' => 'date',
            'order' => 'DESC',
        ];

        if ($highlight_id > 0) {
            $args['p'] = (int) $highlight_id;
        }

        $meta_query = [];

        if ($filters['type'] === 'bits') {
            $meta_query[] = [
                'relation' => 'OR',
                ['key' => 'bitstream_rebit_url', 'compare' => 'NOT EXISTS'],
                ['key' => 'bitstream_rebit_url', 'value' => '', 'compare' => '='],
            ];
        } elseif ($filters['type'] === 'rebits') {
            $meta_query[] = ['key' => 'bitstream_rebit_url', 'value' => '', 'compare' => '!='];
        } elseif ($filters['type'] === 'emotions') {
            $meta_query[] = ['key' => '_bitstream_mood_emotion', 'value' => '', 'compare' => '!='];
        }

        if ($filters['emotion'] !== '') {
            $meta_query[] = ['key' => '_bitstream_mood_emotion', 'value' => $filters['emotion'], 'compare' => '='];
        }

        if ($filters['hashtag'] !== '') {
            // Matches the indexed hashtags (exact tag), like the sidebar counts; a content LIKE
            // also matched longer tags (#cat → #category) and URL fragments.
            BitStream_Content_Display::ensure_hashtags_indexed();
            $meta_query[] = ['key' => '_bitstream_hashtag', 'value' => $filters['hashtag'], 'compare' => '='];
        }

        if (!empty($meta_query)) {
            if (count($meta_query) > 1) {
                $meta_query['relation'] = 'AND';
            }
            $args['meta_query'] = $meta_query;
        }

        if ($filters['month'] !== '') {
            [$year, $month] = explode('-', $filters['month']);
            $args['date_query'] = [['year' => (int) $year, 'monthnum' => (int) $month]];
        }

        if ($filters['search'] !== '') {
            $args['s'] = $filters['search'];
        }

        // Filtering by a hashtag or mood must not reveal which locked bit has it.
        if ($filters['hashtag'] !== '' || $filters['emotion'] !== '' || $filters['type'] === 'emotions') {
            $args['has_password'] = false;
        }

        return $args;
    }
}
