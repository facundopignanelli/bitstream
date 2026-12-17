<?php
/**
 * AJAX endpoint that gives a long-open page fresh nonces.
 *
 * WordPress nonces expire after 12–24 hours, so a feed or the installed app left open that long
 * would fail every like, upload and post with "-1". BitStream.ajax() (assets/js/bitstream-ajax.js)
 * then asks for new ones here and repeats the request once.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Session_Ajax
{
    public function __construct()
    {
        // Logged-in only: logged-out requests need no nonce (likes and Load More accept them
        // without one) and get "0" here, which tells the script the login itself has ended.
        add_action('wp_ajax_bitstream_refresh_nonces', [$this, 'handle_refresh_nonces']);
    }

    /**
     * Send the current user's nonces (same keys as `bitstream_ajax`). Like core's
     * `wp-refresh-post-nonces`, it needs no nonce itself: other sites cannot read the reply.
     */
    public function handle_refresh_nonces()
    {
        nocache_headers();
        wp_send_json_success(BitStream_Client_Data::nonces());
    }
}
