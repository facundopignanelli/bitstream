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
        $now = time();
        $state = get_transient($key);
        // Fixed window: it starts with the first request and is not extended by later ones.
        if (!is_array($state) || empty($state['reset']) || (int) $state['reset'] <= $now) {
            $state = ['count' => 0, 'reset' => $now + (int) $window];
        }
        if ((int) $state['count'] >= (int) $limit) {
            return false;
        }
        $state['count'] = (int) $state['count'] + 1;
        set_transient($key, $state, max(1, (int) $state['reset'] - $now));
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
        /**
         * Filters the visitor IP used for rate limits. Behind a reverse proxy or CDN, REMOTE_ADDR is
         * the proxy's address for every visitor; return the real client IP from the header your
         * proxy sets (only trust it when requests can reach the site through that proxy alone).
         *
         * @param string $ip REMOTE_ADDR.
         */
        $ip = (string) apply_filters('bitstream_client_ip', $ip);
        return 'ip:' . self::network_of($ip);
    }

    /**
     * The address a client is counted by: an IPv4 address as it is, an IPv6 address by its /64
     * network, since every IPv6 client is given a whole /64 and could use a new address for
     * each request.
     *
     * @param string $ip
     * @return string
     */
    public static function network_of($ip)
    {
        $ip = trim((string) $ip);
        if (strpos($ip, ':') === false || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }
        $packed = inet_pton($ip);
        // IPv4-mapped (::ffff:a.b.c.d) is an IPv4 client.
        if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return inet_ntop(substr($packed, 12));
        }
        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
