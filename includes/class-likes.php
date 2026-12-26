<?php
/**
 * Likes: one voter row per signed-in user or anonymous visitor, counted under a lock.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Likes
{
    /**
     * Cookie holding an anonymous visitor's random like ID.
     */
    const LIKE_VOTER_COOKIE = 'bitstream_voter';

    /**
     * Likes allowed per hour from one logged-out client (IP address).
     */
    const ANON_LIKES_PER_HOUR = 60;

    public function __construct()
    {
        add_action('wp_ajax_bitstream_like', [$this, 'handle_like']);
        add_action('wp_ajax_nopriv_bitstream_like', [$this, 'handle_like']);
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
        } elseif (!BitStream_Share_Target::is_trusted_share_request(false)) {
            wp_send_json_error('Invalid request.', 403);
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id || !BitStream_Bit::is_published($post_id) || post_password_required($post_id)) {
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
        $voter = isset($_COOKIE[self::LIKE_VOTER_COOKIE]) ? sanitize_key(wp_unslash($_COOKIE[self::LIKE_VOTER_COOKIE])) : '';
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
}
