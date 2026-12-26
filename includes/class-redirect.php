<?php
/**
 * Redirects that may leave the site's own host: the login page (wp_login_url() can point to a
 * single sign-on service) and WP Admin (which can be on another host than the site).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Redirect
{
    /**
     * wp_safe_redirect() that also accepts the host of $trusted_url, an address WordPress itself
     * gave (never one from the request). The caller exits.
     *
     * @param string $url
     * @param string $trusted_url
     */
    public static function to($url, $trusted_url)
    {
        $host = wp_parse_url($trusted_url, PHP_URL_HOST);
        $allow = static function ($hosts) use ($host) {
            if ($host) {
                $hosts[] = $host;
            }
            return $hosts;
        };
        add_filter('allowed_redirect_hosts', $allow);
        wp_safe_redirect($url);
        remove_filter('allowed_redirect_hosts', $allow);
    }

    /** Go to the login page, then to $url. The caller exits. */
    public static function to_login($url)
    {
        self::to(wp_login_url($url), wp_login_url());
    }
}
