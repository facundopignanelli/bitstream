<?php
/**
 * BitStream Rate Limit
 *
 * Small per-client counter for public endpoints that store data (push subscriptions,
 * logged-out share hand-offs), so they cannot be used to flood the database.
 *
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Rate_Limit
{
    /**
     * Count one request from the current client in $bucket.
     * Returns false once the client has made more than $limit requests within $window seconds.
     *
     * @param string $bucket Short name of the protected action.
     * @param int    $limit  Requests allowed per window.
     * @param int    $window Window length in seconds.
     * @return bool
     */
    public static function hit($bucket, $limit, $window)
    {
        $key = 'bitstream_rl_' . sanitize_key($bucket) . '_' . substr(hash_hmac('sha256', self::client_id(), wp_salt('nonce')), 0, 20);
        $count = (int) get_transient($key);
        if ($count >= (int) $limit) {
            return false;
        }
        set_transient($key, $count + 1, (int) $window);
        return true;
    }

    /**
     * Identifier of the current client: the user ID when logged in, otherwise the remote address.
     * The remote address is only ever stored hashed (see hit()).
     */
    private static function client_id()
    {
        if (is_user_logged_in()) {
            return 'user:' . get_current_user_id();
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return 'ip:' . $ip;
    }
}
