<?php
/**
 * Web push: VAPID keys and JWTs, browser subscriptions, and sending a notification when a
 * bit is published (in a cron job).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Push_Notifications
{
    /** Most push subscriptions stored; new devices are refused (never evicting others) beyond it. */
    const MAX_PUSH_SUBSCRIPTIONS = 5000;

    /** Subscribers contacted per background job; the next job continues with the rest. */
    const PUSH_BATCH_SIZE = 500;

    /** Push requests sent at the same time within a job. */
    const PUSH_PARALLEL = 50;

    /**
     * Rejected sends (400/403) in a row after which a subscription is removed. Push services
     * answer 404/410 for expired subscriptions (removed at once), but 400/403 for endpoints that
     * never existed or keys that no longer match, which would otherwise stay in the list forever.
     */
    const PUSH_MAX_FAILURES = 3;

    public function __construct()
    {
        add_action('wp_ajax_bitstream_save_push_subscription', [$this, 'handle_save_push_subscription']);
        add_action('wp_ajax_nopriv_bitstream_save_push_subscription', [$this, 'handle_save_push_subscription']);
        add_action('wp_ajax_bitstream_get_latest_notification', [$this, 'handle_get_latest_notification']);
        add_action('wp_ajax_nopriv_bitstream_get_latest_notification', [$this, 'handle_get_latest_notification']);
        add_action('transition_post_status', [$this, 'on_post_status_transition'], 10, 3);
        add_action('bitstream_send_push_notifications_job', [$this, 'send_push_notifications_cron'], 10, 2);
    }

    /**
     * The VAPID subject push services can contact: the Settings value, or the site admin's email.
     * Push services (Apple's above all) refuse anything but a mailto: or https: address.
     */
    public static function push_subject() {
        $subject = trim((string) get_option('bitstream_push_subject'));
        if (is_email($subject)) {
            $subject = 'mailto:' . $subject;
        }
        return preg_match('#^(mailto:|https://)#i', $subject) ? $subject : 'mailto:' . get_option('admin_email');
    }

    /**
     * Get or generate VAPID keys
     */
    public static function get_vapid_keys() {
        $public_key = get_option('bitstream_vapid_public_key');
        $private_key = get_option('bitstream_vapid_private_key');
        
        if (empty($public_key) || empty($private_key)) {
            $keys = self::generate_vapid_keys();
            if ($keys) {
                update_option('bitstream_vapid_public_key', $keys['public_key'], false);
                update_option('bitstream_vapid_private_key', $keys['private_key'], false);
                return $keys;
            }
        }
        
        return [
            'public_key' => $public_key,
            'private_key' => $private_key
        ];
    }

    /**
     * Generate VAPID key pair
     */
    public static function generate_vapid_keys() {
        if (!extension_loaded('openssl')) {
            BitStream_Error_Logger::log('BitStream Push: OpenSSL extension is not enabled. VAPID keys cannot be generated.', 'error');
            return false;
        }

        $cnf_path = tempnam(sys_get_temp_dir(), 'openssl_');
        $config = [
            "private_key_type" => OPENSSL_KEYTYPE_EC,
            "curve_name" => "prime256v1",
            "private_key_bits" => 384,
        ];
        
        if ($cnf_path) {
            $cnf_content = "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n";
            file_put_contents($cnf_path, $cnf_content);
            $config['config'] = str_replace('/', DIRECTORY_SEPARATOR, $cnf_path);
        }

        $res = openssl_pkey_new($config);
        if (!$res) {
            if ($cnf_path) {
                wp_delete_file($cnf_path);
            }
            BitStream_Error_Logger::log('BitStream Push: Failed to generate EC key pair using OpenSSL. ' . openssl_error_string(), 'error');
            return false;
        }
        
        $private_key_pem = '';
        $export_opts = [];
        if ($cnf_path) {
            $export_opts['config'] = str_replace('/', DIRECTORY_SEPARATOR, $cnf_path);
        }
        $export_res = openssl_pkey_export($res, $private_key_pem, null, $export_opts);
        
        if ($cnf_path) {
            wp_delete_file($cnf_path);
        }

        if (!$export_res) {
            BitStream_Error_Logger::log('BitStream Push: Failed to export EC private key. ' . openssl_error_string(), 'error');
            return false;
        }
        
        $details = openssl_pkey_get_details($res);
        if (!isset($details['ec'])) {
            BitStream_Error_Logger::log('BitStream Push: Failed to get EC details from key.', 'error');
            return false;
        }
        
        $public_key_bin = "\x04" . BitStream_Push_Crypto::pad32($details['ec']['x']) . BitStream_Push_Crypto::pad32($details['ec']['y']);
        $public_key_b64url = self::base64url_encode($public_key_bin);
        
        return [
            'public_key' => $public_key_b64url,
            'private_key' => $private_key_pem,
        ];
    }

    /**
     * Base64URL encode helper
     */
    public static function base64url_encode($data) {
        return rtrim(str_replace(['+', '/'], ['-', '_'], base64_encode($data)), '=');
    }

    /**
     * Base64URL decode helper
     */
    public static function base64url_decode($data) {
        return base64_decode(str_replace(['-', '_'], ['+', '/'], $data));
    }

    /**
     * Convert DER signature format to IEEE P1363 (concatenated R and S)
     */
    private static function der_to_p1363($der) {
        if (ord($der[0]) !== 0x30) return false;
        
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7f;
        }
        
        if (ord($der[$offset]) !== 0x02) return false;
        $r_len = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $r_len);
        $offset += 2 + $r_len;
        
        if (ord($der[$offset]) !== 0x02) return false;
        $s_len = ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $s_len);
        
        if (ord($r[0]) === 0 && strlen($r) > 32) {
            $r = substr($r, 1);
        }
        if (ord($s[0]) === 0 && strlen($s) > 32) {
            $s = substr($s, 1);
        }
        
        $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
        $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);
        
        return $r . $s;
    }

    /**
     * Sign JWT using EC private key (ES256)
     */
    public static function sign_jwt($private_key_pem, $claims) {
        if (!extension_loaded('openssl')) {
            return false;
        }
        $header = self::base64url_encode(json_encode(['alg' => 'ES256', 'typ' => 'JWT']));
        $payload = self::base64url_encode(json_encode($claims));
        $input = $header . '.' . $payload;
        
        $signature = '';
        $success = openssl_sign($input, $signature, $private_key_pem, OPENSSL_ALGO_SHA256);
        if (!$success) {
            return false;
        }
        
        $p1363_signature = self::der_to_p1363($signature);
        if (!$p1363_signature) {
            return false;
        }
        
        return $input . '.' . self::base64url_encode($p1363_signature);
    }

    /**
     * Hosts of the browsers' Web Push services. Subscription endpoints must be HTTPS URLs on one
     * of these (an entry starting with "." matches any subdomain), so the server never sends
     * requests to addresses chosen by a visitor. Filter: `bitstream_push_service_hosts`.
     */
    public static function push_service_hosts() {
        return (array) apply_filters('bitstream_push_service_hosts', [
            'fcm.googleapis.com',               // Chrome, Edge (Chromium), Opera, Samsung Internet
            'android.googleapis.com',           // Legacy Chrome endpoints
            'updates.push.services.mozilla.com', // Firefox
            'push.services.mozilla.com',
            '.notify.windows.com',              // Legacy Edge
            'web.push.apple.com',               // Safari
            '.push.apple.com',
        ]);
    }

    /**
     * Validate and normalise a push subscription (PushSubscription.toJSON()).
     * Returns ['endpoint' => …, 'keys' => ['p256dh' => …, 'auth' => …]] or null.
     */
    public static function sanitize_push_subscription($data) {
        if (!is_array($data) || empty($data['endpoint']) || !is_string($data['endpoint'])) {
            return null;
        }
        $endpoint = trim($data['endpoint']);
        if (strlen($endpoint) > 1024 || !wp_http_validate_url($endpoint)) {
            return null;
        }
        $parts = wp_parse_url($endpoint);
        if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || empty($parts['host'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $allowed = false;
        foreach (self::push_service_hosts() as $service_host) {
            $service_host = strtolower((string) $service_host);
            if ($service_host === '') {
                continue;
            }
            if ($service_host[0] === '.' ? substr($host, -strlen($service_host)) === $service_host : $host === $service_host) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return null;
        }

        $keys = [];
        foreach (['p256dh', 'auth'] as $key) {
            $value = isset($data['keys'][$key]) && is_string($data['keys'][$key]) ? $data['keys'][$key] : '';
            if ($value !== '' && (strlen($value) > 200 || !preg_match('/^[A-Za-z0-9_\-=]+$/', $value))) {
                return null;
            }
            $keys[$key] = $value;
        }

        return ['endpoint' => $endpoint, 'keys' => $keys];
    }

    /**
     * A stored subscription, validated like a new one, keeping its count of rejected sends.
     *
     * @param mixed $data
     * @return array|null
     */
    public static function sanitize_stored_subscription($data) {
        $subscription = self::sanitize_push_subscription($data);
        if ($subscription && !empty($data['failures'])) {
            $subscription['failures'] = max(0, min(self::PUSH_MAX_FAILURES, (int) $data['failures']));
        }
        return $subscription;
    }

    /**
     * AJAX handler to save or remove push subscription
     */
    public function handle_save_push_subscription() {
        $raw_data = file_get_contents('php://input', false, null, 0, 8 * KB_IN_BYTES);
        if (empty($raw_data)) {
            wp_send_json_error('Empty payload', 400);
        }
        
        $data = json_decode($raw_data, true);
        $subscription = self::sanitize_push_subscription($data);
        if (!$subscription) {
            wp_send_json_error('Invalid subscription data', 400);
        }

        if (!BitStream_Rate_Limit::hit('push_subscription', 20, HOUR_IN_SECONDS)) {
            wp_send_json_error('Too many requests. Please try again later.', 429);
        }
        
        $endpoint = $subscription['endpoint'];
        $action = isset($data['action']) ? sanitize_key($data['action']) : 'subscribe';
        
        $outcome = 'subscribed';
        $saved = self::update_push_subscriptions(static function ($subscriptions) use ($action, $endpoint, $subscription, &$outcome) {
            if ($action === 'unsubscribe') {
                $outcome = 'unsubscribed';
                return array_values(array_filter($subscriptions, static function ($sub) use ($endpoint) {
                    return isset($sub['endpoint']) && $sub['endpoint'] !== $endpoint;
                }));
            }
            foreach ($subscriptions as $i => $sub) {
                if (isset($sub['endpoint']) && $sub['endpoint'] === $endpoint) {
                    $subscriptions[$i] = $subscription;
                    return $subscriptions;
                }
            }
            // Never evict existing subscribers to make room for new ones.
            if (count($subscriptions) >= self::MAX_PUSH_SUBSCRIPTIONS) {
                $outcome = 'full';
                return null;
            }
            $subscriptions[] = $subscription;
            return $subscriptions;
        });

        if (!$saved) {
            wp_send_json_error('Busy, please try again.', 503);
        }
        if ($outcome === 'full') {
            wp_send_json_error('Subscription limit reached', 503);
        }
        wp_send_json_success(['message' => $outcome === 'unsubscribed' ? 'Successfully unsubscribed' : 'Successfully subscribed']);
    }

    /**
     * AJAX handler to get latest notification data for service worker
     */
    public function handle_get_latest_notification() {
        $args = [
            'post_type' => 'bit',
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => 1,
            'orderby' => 'date',
            'order' => 'DESC'
        ];

        // The push message names the bit it is about; fall back to the latest one.
        $requested_id = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;
        if ($requested_id) {
            $args['p'] = $requested_id;
        }
        
        $query = new WP_Query($args);
        if ($requested_id && !$query->have_posts()) {
            unset($args['p']);
            $query = new WP_Query($args);
        }
        
        $brand = BitStream_PWA_Manager::branding();
        $icon_file = $brand['logo_192'];
        $default_title = $brand['channel'] === 'nightly' ? $brand['name'] : get_bloginfo('name');
        
        $data = [
            'title' => $default_title,
            'body' => 'A new post has been published!',
            'url' => BitStream_Shortcodes::get_feed_page_url(),
            'icon' => BITSTREAM_PLUGIN_URL . 'assets/images/' . $icon_file,
            'badge' => BITSTREAM_PLUGIN_URL . 'assets/images/' . $icon_file
        ];
        
        if ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();
            
            // Text without the media gallery (its "+N" overlay is not part of the text).
            $content = trim(preg_replace('/\s+/u', ' ', BitStream_Bit::text(get_post_field('post_content', $post_id))));
            
            if (mb_strlen($content) > 120) {
                $content = mb_substr($content, 0, 117) . '...';
            }
            
            $is_empty_content = empty($content);

            $mood = BitStream_Bit::mood($post_id);
            $mood_emoji = $mood['emoji'];
            $mood_emotion = $mood['emotion'];

            $data['title'] = 'New ' . $brand['name'] . ' Post';

            if ($is_empty_content && !empty($mood_emotion)) {
                // Mood-only bit: match timeline format
                $data['body'] = BitStream_Bit::feeling_text(get_the_author(), $mood_emoji, $mood_emotion);
            } else {
                if ($is_empty_content) {
                    $content = 'New update posted!';
                }
                $mood_prefix = !empty($mood_emotion) ? trim($mood_emoji . ' ' . $mood_emotion) . ' — ' : '';
                $data['body'] = $mood_prefix . $content;
            }
            $data['url'] = BitStream_Bit::url($post_id);
            
            // Check if it's a ReBit
            $rebit_url = BitStream_Bit::rebit_url($post_id);
            if ($rebit_url !== '') {
                $data['title'] = 'New ReBit Post';
                
                $summary = BitStream_Link_Data::get_summary($post_id);
                $rebit_title = $summary['title'] !== '' ? $summary['title'] : $rebit_url;
                
                if (!$is_empty_content && $content !== 'New update posted!') {
                    $data['body'] = $content . ' (shared: ' . $rebit_title . ')';
                } else {
                    $data['body'] = 'Shared a link: ' . $rebit_title;
                }
                
                // Add OpenGraph image preview if available
                if ($summary['image'] !== '') {
                    $data['image'] = $summary['image'];
                }
            } else {
                // The bit's first image.
                foreach (BitStream_Bit::media_ids($post_id) as $media_id) {
                    $img_src = wp_attachment_is_image($media_id) ? wp_get_attachment_image_src($media_id, 'large') : false;
                    if ($img_src) {
                        $data['image'] = $img_src[0];
                        break;
                    }
                }
            }
        }
        
        wp_reset_postdata();
        wp_send_json($data);
    }

    /**
     * Hook to transition_post_status to schedule notification dispatch
     */
    public function on_post_status_transition($new_status, $old_status, $post) {
        if ($post->post_type !== 'bit') {
            return;
        }
        
        if ($new_status === 'publish' && $old_status !== 'publish') {
            if (get_option('bitstream_enable_push_notifications', '1') !== '1') {
                return;
            }
            // Bits brought in by an importer are not news.
            if (defined('WP_IMPORTING') && WP_IMPORTING) {
                return;
            }
            // Password-protected bits are not announced: the notification would reveal their text.
            if ($post->post_password !== '') {
                return;
            }
            
            wp_schedule_single_event(time(), 'bitstream_send_push_notifications_job', [$post->ID]);
        }
    }

    /**
     * WP Cron job to send push notifications: one batch of PUSH_BATCH_SIZE subscribers, sent
     * PUSH_PARALLEL at a time; a following job sends the next batch, so a long list never runs
     * into the PHP time limit. (Settings → test push runs the first batch at once.)
     *
     * @param int $post_id The bit (0 = a test push from Settings when there are no bits yet).
     * @param int $offset  Position in the subscription list where this batch starts.
     */
    public function send_push_notifications_cron($post_id, $offset = 0) {
        $post_id = (int) $post_id;
        $offset = max(0, (int) $offset);

        // Re-checked at send time: the bit may have been deleted, unpublished or protected since.
        if ($post_id && !BitStream_Bit::is_public($post_id)) {
            return;
        }

        $subscriptions = get_option('bitstream_push_subscriptions', []);
        if (empty($subscriptions) || !is_array($subscriptions)) {
            return;
        }

        // Drop subscriptions that are not on a known push service (e.g. stored before
        // endpoints were validated): they are never contacted.
        $valid = array_values(array_filter(array_map([__CLASS__, 'sanitize_stored_subscription'], $subscriptions)));
        if ($offset === 0 && count($valid) !== count($subscriptions)) {
            self::update_push_subscriptions(static function ($current) {
                return array_values(array_filter(array_map([__CLASS__, 'sanitize_stored_subscription'], $current)));
            });
        }
        $total = count($valid);
        $batch = array_slice($valid, $offset, self::PUSH_BATCH_SIZE);
        if (empty($batch)) {
            return;
        }

        $keys = self::get_vapid_keys();
        if (!$keys || empty($keys['public_key']) || empty($keys['private_key'])) {
            return;
        }

        $private_key = $keys['private_key'];
        $public_key = $keys['public_key'];
        $subject = self::push_subject();
        $jwt_cache = [];
        $requests = [];

        foreach ($batch as $sub) {
            $endpoint = $sub['endpoint'];
            $parsed = wp_parse_url($endpoint);
            if (empty($parsed['host']) || empty($parsed['scheme'])) {
                continue;
            }

            $origin = $parsed['scheme'] . '://' . $parsed['host'];
            if (!isset($jwt_cache[$origin])) {
                $jwt_cache[$origin] = self::sign_jwt($private_key, [
                    'aud' => $origin,
                    'exp' => time() + 12 * 3600,
                    'sub' => $subject,
                ]);
            }
            if (!$jwt_cache[$origin]) {
                continue;
            }

            // Encrypted payload with the bit's ID; empty (payload-free push) if the
            // subscription has no keys or this server cannot encrypt.
            $body = '';
            if ($post_id && !empty($sub['keys']['p256dh']) && !empty($sub['keys']['auth'])) {
                $body = (string) BitStream_Push_Crypto::encrypt(wp_json_encode(['post_id' => $post_id]), $sub['keys']['p256dh'], $sub['keys']['auth']);
            }

            $requests[$endpoint] = self::push_request_args($jwt_cache[$origin], $public_key, $body);
        }

        // Endpoint => 'gone' (404/410), 'rejected' (400/403) or 'ok' (2xx).
        $outcomes = [];
        foreach (array_chunk($requests, self::PUSH_PARALLEL, true) as $group) {
            foreach (self::send_push_requests($group) as $endpoint => $response) {
                if (is_wp_error($response)) {
                    continue;
                }
                $code = (int) wp_remote_retrieve_response_code($response);
                if ($code === 410 || $code === 404) {
                    $outcomes[$endpoint] = 'gone';
                } elseif ($code === 400 || $code === 403) {
                    $outcomes[$endpoint] = 'rejected';
                } elseif ($code >= 200 && $code < 300) {
                    $outcomes[$endpoint] = 'ok';
                }
            }
        }

        $removed = 0;
        $changes = array_filter($outcomes, static function ($outcome) {
            return $outcome !== 'ok';
        });
        foreach ($batch as $sub) {
            // A delivered push clears earlier rejections.
            if (($outcomes[$sub['endpoint']] ?? '') === 'ok' && !empty($sub['failures'])) {
                $changes[$sub['endpoint']] = 'ok';
            }
        }
        if (!empty($changes)) {
            $dropped = 0;
            $saved = self::update_push_subscriptions(static function ($current) use ($changes, &$dropped) {
                $next = [];
                foreach ($current as $sub) {
                    $outcome = isset($sub['endpoint']) ? ($changes[$sub['endpoint']] ?? '') : '';
                    if ($outcome === 'gone') {
                        $dropped++;
                        continue;
                    }
                    if ($outcome === 'rejected') {
                        $sub['failures'] = (int) ($sub['failures'] ?? 0) + 1;
                        if ($sub['failures'] >= self::PUSH_MAX_FAILURES) {
                            $dropped++;
                            continue;
                        }
                    } elseif ($outcome === 'ok') {
                        unset($sub['failures']);
                    }
                    $next[] = $sub;
                }
                return $next;
            });
            $removed = $saved ? $dropped : 0;
        }

        // The rest of the list: the removed (expired) subscriptions were all in this batch, so the
        // next batch starts that many places earlier.
        if ($offset + count($batch) < $total) {
            wp_schedule_single_event(time(), 'bitstream_send_push_notifications_job', [$post_id, $offset + count($batch) - $removed]);
        }
    }

    /**
     * Read-modify-write of the subscription list under a MySQL named lock, so two requests at the
     * same time (two visitors subscribing, or a subscription during a send) cannot overwrite each
     * other. $mutate gets the current list and returns the new one, or null to leave it unchanged.
     *
     * @param callable $mutate
     * @return bool False when the lock could not be taken.
     */
    public static function update_push_subscriptions(callable $mutate)
    {
        global $wpdb;
        if (!(int) $wpdb->get_var("SELECT GET_LOCK('bitstream_push_subscriptions', 5)")) {
            return false;
        }
        try {
            wp_cache_delete('bitstream_push_subscriptions', 'options');
            $current = get_option('bitstream_push_subscriptions', []);
            $next = $mutate(is_array($current) ? $current : []);
            if (is_array($next)) {
                update_option('bitstream_push_subscriptions', $next, false);
            }
            return true;
        } finally {
            $wpdb->query("SELECT RELEASE_LOCK('bitstream_push_subscriptions')");
        }
    }

    /**
     * wp_remote_post() arguments of one push message.
     */
    private static function push_request_args($jwt, $public_key, $body = '') {
        $headers = [
            'TTL' => '86400',
            'Urgency' => 'high',
            'Authorization' => 'vapid t=' . $jwt . ', k=' . $public_key,
        ];
        if ($body !== '') {
            $headers['Content-Encoding'] = 'aes128gcm';
            $headers['Content-Type'] = 'application/octet-stream';
        }

        return [
            'method' => 'POST',
            'headers' => $headers,
            'body' => $body,
            'timeout' => 5,
            'redirection' => 0,
            'httpversion' => '1.1',
            'blocking' => true,
            'reject_unsafe_urls' => true,
        ];
    }

    /**
     * Sends several push messages at the same time, with what wp_safe_remote_post() guarantees
     * for each: the `http_request_args` and `pre_http_request` filters, no private or reserved
     * addresses (wp_http_validate_url()), no redirects, the site's proxy and SSL settings.
     * WordPress before 6.2 (no WpOrg\Requests) sends them one after another.
     *
     * @param array<string, array> $requests URL => push_request_args().
     * @return array<string, array|WP_Error> URL => response (as wp_remote_post() returns it).
     */
    private static function send_push_requests(array $requests) {
        $responses = [];
        if (!class_exists('\WpOrg\Requests\Requests')) {
            foreach ($requests as $url => $args) {
                $responses[$url] = wp_safe_remote_post($url, $args);
            }
            return $responses;
        }

        $multi = [];
        foreach ($requests as $url => $args) {
            $args = apply_filters('http_request_args', $args, $url);
            $pre = apply_filters('pre_http_request', false, $args, $url);
            if ($pre !== false) {
                $responses[$url] = $pre;
                continue;
            }
            if (!wp_http_validate_url($url)) {
                $responses[$url] = new WP_Error('http_request_failed', __('A valid URL was not provided.', 'bitstream'));
                continue;
            }

            $options = [
                'timeout' => $args['timeout'],
                'connect_timeout' => $args['timeout'],
                'follow_redirects' => false,
                'protocol_version' => 1.1,
                'useragent' => apply_filters('http_headers_useragent', 'WordPress/' . get_bloginfo('version') . '; ' . get_bloginfo('url'), $url),
                'verify' => apply_filters('https_ssl_verify', ABSPATH . WPINC . '/certificates/ca-bundle.crt', $url),
            ];
            $proxy = new WP_HTTP_Proxy();
            if ($proxy->is_enabled() && $proxy->send_through_proxy($url)) {
                $options['proxy'] = new \WpOrg\Requests\Proxy\Http($proxy->host() . ':' . $proxy->port());
                if ($proxy->use_authentication()) {
                    $options['proxy']->use_authentication = true;
                    $options['proxy']->user = $proxy->username();
                    $options['proxy']->pass = $proxy->password();
                }
            }
            $multi[$url] = [
                'url' => $url,
                'headers' => $args['headers'],
                'data' => $args['body'],
                'type' => \WpOrg\Requests\Requests::POST,
                'options' => $options,
            ];
        }

        if ($multi) {
            try {
                $results = \WpOrg\Requests\Requests::request_multiple($multi);
            } catch (\Exception $e) {
                $results = array_fill_keys(array_keys($multi), $e);
            }
            foreach ($results as $url => $result) {
                if ($result instanceof \WpOrg\Requests\Response) {
                    $responses[$url] = [
                        'headers' => $result->headers,
                        'body' => $result->body,
                        'response' => ['code' => (int) $result->status_code, 'message' => get_status_header_desc($result->status_code)],
                        'cookies' => [],
                        'filename' => null,
                    ];
                } else {
                    $responses[$url] = new WP_Error('http_request_failed', $result instanceof \Exception ? $result->getMessage() : 'Push request failed.');
                }
            }
        }

        return $responses;
    }
}
