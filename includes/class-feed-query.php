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

    /** WP_Query argument set by build_args() for a Load More page: ['date' => post_date, 'id' => ID]. */
    const BEFORE_VAR = 'bitstream_before';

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
            'month' => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : '',
            'search' => trim(sanitize_text_field($get('search'))),
            'hashtag' => preg_match('/^' . BitStream_Hashtags::HASHTAG_NAME . '$/u', $hashtag) ? $hashtag : '',
        ];
    }

    /** @var array|null Filters of the feed being printed (see use_filters()). */
    private static $current = null;

    /**
     * Set the filters of the feed that is about to be printed: hashtag links in its cards keep them.
     */
    public static function use_filters(array $filters)
    {
        self::$current = $filters;
    }

    /** Filters of the feed being printed; none outside a feed. */
    public static function current_filters()
    {
        return self::$current ?? self::read_filters([], '');
    }

    /**
     * WP_Query arguments for one page of the timeline.
     *
     * @param array $filters      From read_filters().
     * @param int   $per_page
     * @param int   $paged
     * @param int   $highlight_id Show only this bit (a shared link to one bit).
     * @param int   $before_id    Load More: the last bit shown. The page starts right after it
     *                            (instead of at $paged), so bits posted or deleted meanwhile
     *                            neither repeat nor skip a bit.
     */
    public static function build_args(array $filters, $per_page, $paged, $highlight_id = 0, $before_id = 0)
    {
        $args = [
            'post_type' => 'bit',
            'post_status' => 'publish',
            'posts_per_page' => (int) $per_page,
            'paged' => max(1, (int) $paged),
            // ID breaks ties between bits posted in the same second, so every page agrees on the order.
            'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
        ];

        $before = $before_id > 0 ? get_post((int) $before_id) : null;
        if ($before && $before->post_type === 'bit') {
            $args['paged'] = 1;
            $args[self::BEFORE_VAR] = ['date' => $before->post_date, 'id' => (int) $before->ID];
        }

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
            $hashtag_clause = BitStream_Hashtags::query_clause($filters['hashtag']);
            if (isset($hashtag_clause['tax_query'])) {
                $args['tax_query'] = [$hashtag_clause['tax_query']];
            } else {
                $meta_query[] = $hashtag_clause['meta_query'];
            }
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

    /**
     * `posts_where` filter: limit a query with BEFORE_VAR to bits older than that bit (same order
     * as build_args(): date, then ID).
     */
    public static function filter_where_before($where, $query)
    {
        $before = $query->get(self::BEFORE_VAR);
        if (!is_array($before) || empty($before['date']) || empty($before['id'])) {
            return $where;
        }
        global $wpdb;
        return $where . $wpdb->prepare(
            " AND ({$wpdb->posts}.post_date < %s OR ({$wpdb->posts}.post_date = %s AND {$wpdb->posts}.ID < %d))",
            $before['date'],
            $before['date'],
            (int) $before['id']
        );
    }
}
