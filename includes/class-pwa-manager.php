<?php
/**
 * BitStream PWA Manager
 * 
 * Handles PWA assets, service worker, and manifest functionality
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH')) exit;

class BitStream_PWA_Manager {

    /** Most push subscriptions stored; new devices are refused (never evicting others) beyond it. */
    const MAX_PUSH_SUBSCRIPTIONS = 5000;
    
    public function __construct() {
        add_action('wp_head', [$this, 'pwa_assets']);
        add_action('wp_logout', [__CLASS__, 'flag_cache_purge']);
        add_action('login_footer', [__CLASS__, 'print_cache_purge_script']);
        add_action('wp_footer', [__CLASS__, 'print_cache_purge_script']);
        add_action('init', [$this, 'add_service_worker_rewrite']);
        add_action('init', [$this, 'add_shortcut_rewrite']);
        add_action('template_redirect', [$this, 'serve_service_worker']);
        add_action('template_redirect', [$this, 'serve_manifest']);
        add_action('template_redirect', [$this, 'handle_shortcut_requests']);
        add_filter('query_vars', [$this, 'add_query_vars']);
        add_action('template_redirect', [$this, 'handle_debug_requests']);
        
        // Push notifications AJAX hooks
        add_action('wp_ajax_bitstream_save_push_subscription', [$this, 'handle_save_push_subscription']);
        add_action('wp_ajax_nopriv_bitstream_save_push_subscription', [$this, 'handle_save_push_subscription']);
        add_action('wp_ajax_bitstream_get_latest_notification', [$this, 'handle_get_latest_notification']);
        add_action('wp_ajax_nopriv_bitstream_get_latest_notification', [$this, 'handle_get_latest_notification']);

        // Post status transition hook to trigger push
        add_action('transition_post_status', [$this, 'on_post_status_transition'], 10, 3);

        // WP Cron background job for push dispatch
        add_action('bitstream_send_push_notifications_job', [$this, 'send_push_notifications_cron']);
    }

    /**
     * Resolve composer page URL
     */
    private function get_composer_url($query_args = []) {
        if (class_exists('BitStream_Shortcodes')) {
            return BitStream_Shortcodes::get_feed_page_url($query_args);
        }

        $fallback = home_url('/bitstream/');
        if (!empty($query_args)) {
            return add_query_arg(array_map('rawurlencode', array_map('strval', $query_args)), $fallback);
        }

        return $fallback;
    }
    
    /**
     * Check if current instance is the Nightly build
     */
    public static function is_nightly_instance() {
        return self::release_channel() === 'nightly';
    }

    /**
     * Release channel of this install, for test-build branding: 'nightly', 'beta' or '' (stable).
     * Opt-in only, via wp-config.php constants (BITSTREAM_NIGHTLY / BITSTREAM_BETA) — never guessed
     * from the host name, so public sites are always branded as plain BitStream.
     */
    public static function release_channel() {
        if (defined('BITSTREAM_NIGHTLY') && BITSTREAM_NIGHTLY) {
            return 'nightly';
        }
        if (defined('BITSTREAM_BETA') && BITSTREAM_BETA) {
            return 'beta';
        }
        return '';
    }

    /**
     * Add PWA assets for BitStream pages
     */
    public function pwa_assets() {
        global $post;
        
        // Load on BitStream pages only (bits, the bit archive, shortcode pages, /bitstream/ URLs)
        if (class_exists('BitStream_Shortcodes') && BitStream_Shortcodes::is_bitstream_request()) {
            $base = BITSTREAM_PLUGIN_URL;
            $manifest_url = add_query_arg('bitstream_manifest', '1', home_url('/'));
            $sw_url = self::service_worker_url();
            $scope_path = self::service_worker_scope();
            
            $is_nightly = self::is_nightly_instance();
            $is_beta = self::release_channel() === 'beta';

            if ($is_nightly) {
                $app_title = 'BitStream Nightly';
                $theme_color = '#044389';
                $apple_touch_icon = $base . 'assets/images/logo_nightly_192.png';
            } elseif ($is_beta) {
                $app_title = 'BS BETA';
                $theme_color = class_exists('BitStream_Colors') ? BitStream_Colors::get_accent_hex() : '#2c6e49';
                $apple_touch_icon = $base . 'assets/images/logo_192.png';
            } else {
                $app_title = 'BitStream';
                $theme_color = class_exists('BitStream_Colors') ? BitStream_Colors::get_accent_hex() : '#2c6e49';
                $apple_touch_icon = $base . 'assets/images/logo_192.png';
            }
            
            echo '<link rel="manifest" href="'.esc_url($manifest_url).'">';
            echo '<link rel="apple-touch-icon" href="'.esc_url($apple_touch_icon).'">';
            echo '<meta name="theme-color" content="' . esc_attr($theme_color) . '">';
            echo '<meta name="mobile-web-app-capable" content="yes">';
            echo '<meta name="apple-mobile-web-app-capable" content="yes">';
            echo '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">';
            echo '<meta name="apple-mobile-web-app-title" content="'.esc_attr($app_title).'">';
            
            echo '<script>
            if("serviceWorker" in navigator) {
                window.addEventListener("load", function() {
                    const isLocalhost = ["localhost", "127.0.0.1", "::1"].includes(window.location.hostname);
                    if (!window.isSecureContext && !isLocalhost) {
                        console.warn("BitStream SW skipped: service workers require HTTPS (or localhost).");
                        return;
                    }

                    const swUrl = '.wp_json_encode(esc_url_raw($sw_url)).';
                    let resolvedSwUrl;
                    try {
                        resolvedSwUrl = new URL(swUrl, window.location.href);
                    } catch (error) {
                        console.warn("BitStream SW skipped: invalid service worker URL.", error);
                        return;
                    }

                    if (resolvedSwUrl.origin !== window.location.origin) {
                        console.warn("BitStream SW skipped: service worker URL origin mismatch.", {
                            currentOrigin: window.location.origin,
                            serviceWorkerOrigin: resolvedSwUrl.origin
                        });
                        return;
                    }

                    // Remove BitStream\'s own legacy registrations (older versions registered a
                    // site-wide /sw.js). Service workers of the theme or other plugins are left alone.
                    navigator.serviceWorker.getRegistrations().then(function(registrations) {
                        var ownScope = new URL("'.esc_js($scope_path).'", location.origin).href;
                        registrations.forEach(function(registration) {
                            var worker = registration.active || registration.waiting || registration.installing;
                            var script = worker ? worker.scriptURL : "";
                            if (registration.scope !== ownScope && script.indexOf("bitstream_sw=") !== -1) {
                                registration.unregister();
                            }
                        });
                    });
                    
                    // Then register the new service worker with correct scope
                    navigator.serviceWorker.register(resolvedSwUrl.pathname + resolvedSwUrl.search, {
                        scope: "'.esc_js($scope_path).'",
                        updateViaCache: "none"
                    }).then(function(registration) {
                        console.log("BitStream PWA registered with scope:", registration.scope);
                        try { registration.update(); } catch (_) {}
                        
                        // Check for installation prompt
                        window.addEventListener("beforeinstallprompt", function(event) {
                            console.log("BitStream PWA installation available");
                            // Store the event for later use
                            window.deferredPrompt = event;
                        });
                        
                    }).catch(function(error) {
                        console.warn("BitStream SW registration failed:", error);
                    });
                });
            }
            </script>';
        }
    }

    /**
     * Name of the cookie that asks the next page to delete BitStream's offline caches.
     */
    const CACHE_PURGE_COOKIE = 'bitstream_sw_purge';

    /**
     * On logout, flag the browser so the cached (logged-in) feed is deleted from the
     * service worker cache on the next page load.
     */
    public static function flag_cache_purge() {
        if (headers_sent()) {
            return;
        }
        setcookie(self::CACHE_PURGE_COOKIE, '1', [
            'expires'  => time() + WEEK_IN_SECONDS,
            'path'     => COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => COOKIE_DOMAIN,
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::CACHE_PURGE_COOKIE] = '1';
    }

    /**
     * Prints the cache purge script when the logout flag is set (or on the "logged out" login screen).
     */
    public static function print_cache_purge_script() {
        $logged_out_screen = did_action('login_footer') && isset($_GET['loggedout']);
        if (empty($_COOKIE[self::CACHE_PURGE_COOKIE]) && !$logged_out_screen) {
            return;
        }
        if (is_user_logged_in() && !$logged_out_screen) {
            // Logged back in before a BitStream page loaded: the cache belongs to this user again.
            return;
        }
        $cookie_path = COOKIEPATH ? COOKIEPATH : '/';
        echo '<script>(function(){'
            . 'if(window.caches&&caches.keys){caches.keys().then(function(k){k.forEach(function(n){if(n.indexOf("bitstream-")===0){caches.delete(n);}});});}'
            . 'document.cookie=' . wp_json_encode(self::CACHE_PURGE_COOKIE . '=; path=' . $cookie_path . '; max-age=0; SameSite=Lax') . ';'
            . '})();</script>';
    }

    /**
     * Version string of the served service worker (plugin version + sw.js mtime).
     */
    public static function service_worker_version() {
        $sw_v = defined('BITSTREAM_VERSION') ? BITSTREAM_VERSION : '1.0.0';
        if (file_exists(BITSTREAM_PLUGIN_PATH . 'sw.js')) {
            $sw_v .= '.' . filemtime(BITSTREAM_PLUGIN_PATH . 'sw.js');
        }
        return $sw_v;
    }

    /**
     * The one service worker script URL. Every registration (head script, push button) must
     * use exactly this URL: registering a different URL for the same scope installs a new
     * worker that replaces the active one, aborting the page's in-flight navigations.
     * A query-var endpoint avoids redirect chains on /sw.js when rewrites are unavailable.
     */
    public static function service_worker_url() {
        $sw_v = self::service_worker_version();
        return add_query_arg([
            'bitstream_sw' => 'main',
            'v' => $sw_v,
        ], home_url('/'));
    }

    /**
     * Scope (path) the service worker controls.
     */
    public static function service_worker_scope() {
        $scope_path = wp_make_link_relative(home_url('/bitstream/'));
        return empty($scope_path) ? '/bitstream/' : '/' . ltrim($scope_path, '/');
    }

    /**
     * Helper to dynamically flush rewrite rules once per version update
     */
    private function maybe_flush_rewrites() {
        static $flushed_on_request = false;
        if ($flushed_on_request) {
            return;
        }
        $flushed_on_request = true;

        $flushed_version = get_option('bitstream_flushed_version');
        if ($flushed_version !== BITSTREAM_VERSION) {
            flush_rewrite_rules(false);
            update_option('bitstream_flushed_version', BITSTREAM_VERSION);
            
            // Clean up old version-specific options from the database
            global $wpdb;
            $wpdb->query(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bitstream_sw_rewrite_flushed_%' OR option_name LIKE 'bitstream_rewrite_flushed_%'"
            );

            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: PWA rewrite rules flushed dynamically for v' . BITSTREAM_VERSION);
            }
        }
    }

    /**
     * Add rewrite rules for Service Worker file
     */
    public function add_service_worker_rewrite() {
        add_rewrite_rule('^sw\.js$', 'index.php?bitstream_sw=main', 'top');
        $this->maybe_flush_rewrites();
    }

    /**
     * Add rewrite rules for PWA shortcut handling
     */
    public function add_shortcut_rewrite() {
        add_rewrite_rule('^bitstream/new-bit/?$', 'index.php?bitstream_action=new-bit', 'top');
        add_rewrite_rule('^bitstream/new-rebit/?$', 'index.php?bitstream_action=new-rebit', 'top');
        $this->maybe_flush_rewrites();
    }

    /**
     * Add custom query vars for Service Worker routing
     */
    public function add_query_vars($vars) {
        $vars[] = 'bitstream_sw';
        $vars[] = 'bitstream_action';
        $vars[] = 'bitstream_manifest';
        return $vars;
    }

    /**
     * Serve Service Worker files with proper headers
     */
    public function serve_service_worker() {
        $sw_type = get_query_var('bitstream_sw');

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: serve_service_worker called');
        }
        
        if (!$sw_type) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: no service worker type found');
            }
            return;
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: serving service worker response');
        }
        
        // Set proper headers for Service Worker with no caching and CORS
        status_header(200);
        header('Content-Type: application/javascript; charset=utf-8');
        header('Service-Worker-Allowed: /');
        header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET');
        header('Access-Control-Allow-Headers: Content-Type');
        
        // Serve the main Service Worker file
        $file_path = '';
        if ($sw_type === 'main') {
            $file_path = BITSTREAM_PLUGIN_PATH . 'sw.js';
        }
        
        if ($file_path && file_exists($file_path)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: service worker file found');
            }
            
            // Fetch VAPID public key
            $keys = self::get_vapid_keys();
            $public_key = isset($keys['public_key']) ? $keys['public_key'] : '';
            
            // Output service worker config block
            echo "// BitStream PWA Config\n";
            echo "const BITSTREAM_AJAX_URL = '" . esc_js(admin_url('admin-ajax.php')) . "';\n";
            echo "const BITSTREAM_VAPID_PUBLIC_KEY = '" . esc_js($public_key) . "';\n";
            $feed_url = $this->get_composer_url();
            echo "const BITSTREAM_SITE_URL = '" . esc_js($feed_url) . "';\n";
            echo "const BITSTREAM_PLUGIN_URL = '" . esc_js(BITSTREAM_PLUGIN_URL) . "';\n";
            echo "const BITSTREAM_CACHE_VERSION = '" . esc_js(self::service_worker_version()) . "';\n";
            echo "const BITSTREAM_IS_NIGHTLY = " . (self::is_nightly_instance() ? 'true' : 'false') . ";\n\n";
            
            readfile($file_path);
            exit;
        } else {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: service worker file not found');
            }
            status_header(404);
            echo '// Service Worker file not found';
            exit;
        }
    }

    /**
     * Serve Dynamic Manifest file
     */
    public function serve_manifest() {
        if (!get_query_var('bitstream_manifest')) {
            return;
        }

        status_header(200);
        header('Content-Type: application/manifest+json; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
        header('Access-Control-Allow-Origin: *');

        $manifest_path = BITSTREAM_PLUGIN_PATH . 'manifest.json';
        $manifest_data = [];
        if (file_exists($manifest_path)) {
            $manifest_content = file_get_contents($manifest_path);
            $manifest_data = json_decode($manifest_content, true);
        }

        // Dynamically compute paths based on home_url() and BITSTREAM_PLUGIN_URL
        $home_url = home_url('/');
        $site_path = wp_make_link_relative($home_url);
        if (empty($site_path)) {
            $site_path = '/';
        } else {
            $site_path = '/' . ltrim($site_path, '/');
        }
        
        // Scope should cover the entire WordPress site to capture any deep link (e.g. single posts)
        $manifest_data['scope'] = $site_path;
        
        // Start URL should be the composer/feed URL relative to the domain
        $composer_url = $this->get_composer_url(['pwa' => '1']);
        $start_url = wp_make_link_relative($composer_url);
        if (empty($start_url)) {
            $start_url = '/bitstream/?pwa=1';
        } else {
            $start_url = '/' . ltrim($start_url, '/');
        }
        $manifest_data['start_url'] = $start_url;

        // Share target action should be the new-bit URL
        if (isset($manifest_data['share_target'])) {
            $new_bit_url = wp_make_link_relative(home_url('/bitstream/new-bit/'));
            if (empty($new_bit_url)) {
                $new_bit_url = '/bitstream/new-bit/';
            } else {
                $new_bit_url = '/' . ltrim($new_bit_url, '/');
            }
            $manifest_data['share_target']['action'] = $new_bit_url;
        }

        // Shortcuts
        if (isset($manifest_data['shortcuts']) && is_array($manifest_data['shortcuts'])) {
            foreach ($manifest_data['shortcuts'] as &$shortcut) {
                if (isset($shortcut['url'])) {
                    if (strpos($shortcut['url'], 'new-bit') !== false) {
                        $new_bit_url = wp_make_link_relative(home_url('/bitstream/new-bit/'));
                        $shortcut['url'] = empty($new_bit_url) ? '/bitstream/new-bit/' : '/' . ltrim($new_bit_url, '/');
                    } elseif (strpos($shortcut['url'], 'new-rebit') !== false) {
                        $new_rebit_url = wp_make_link_relative(home_url('/bitstream/new-rebit/'));
                        $shortcut['url'] = empty($new_rebit_url) ? '/bitstream/new-rebit/' : '/' . ltrim($new_rebit_url, '/');
                    }
                }
                if (isset($shortcut['icons']) && is_array($shortcut['icons'])) {
                    foreach ($shortcut['icons'] as &$icon) {
                        if (isset($icon['src'])) {
                            $basename = basename($icon['src']);
                            $icon_url = wp_make_link_relative(BITSTREAM_PLUGIN_URL . 'assets/images/' . $basename);
                            $icon['src'] = empty($icon_url) ? '/wp-content/plugins/bitstream/assets/images/' . $basename : '/' . ltrim($icon_url, '/');
                        }
                    }
                }
            }
        }

        $is_nightly = self::is_nightly_instance();

        // Main icons
        if (isset($manifest_data['icons']) && is_array($manifest_data['icons'])) {
            foreach ($manifest_data['icons'] as &$icon) {
                if (isset($icon['src'])) {
                    $basename = basename($icon['src']);
                    if ($is_nightly) {
                        if ($basename === 'bitstream.svg') {
                            $basename = 'bitstream-nightly.svg';
                        } elseif ($basename === 'logo_192.png') {
                            $basename = 'logo_nightly_192.png';
                        } elseif ($basename === 'logo_512.png') {
                            $basename = 'logo_nightly_512.png';
                        }
                    }
                    $icon_url = wp_make_link_relative(BITSTREAM_PLUGIN_URL . 'assets/images/' . $basename);
                    $icon['src'] = empty($icon_url) ? '/wp-content/plugins/bitstream/assets/images/' . $basename : '/' . ltrim($icon_url, '/');
                }
            }
        }

        // Link Handling & Launch Control
        $manifest_data['handle_links'] = 'preferred';
        $manifest_data['launch_handler'] = [
            'client_mode' => 'navigate-existing'
        ];

        // Instance-aware branding (opt-in via BITSTREAM_NIGHTLY / BITSTREAM_BETA in wp-config.php)
        $is_beta = self::release_channel() === 'beta';

        if ($is_nightly) {
            $manifest_data['id'] = 'bitstream-nightly-wp-plugin';
            $manifest_data['name'] = 'BitStream Nightly';
            $manifest_data['short_name'] = 'BitStream Nightly';
            $manifest_data['theme_color'] = '#044389';
        } elseif (class_exists('BitStream_Colors')) {
            // Follow the accent resolved from the theme palette / BitStream settings.
            $manifest_data['theme_color'] = BitStream_Colors::get_accent_hex();
        }

        if (!$is_nightly && $is_beta) {
            if (isset($manifest_data['name'])) {
                $manifest_data['name'] = 'BS BETA';
            }
            if (isset($manifest_data['short_name'])) {
                $manifest_data['short_name'] = 'BS BETA';
            }
        }

        echo wp_json_encode($manifest_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Handle media sharing from PWA (photos/videos)
     */
    private function extract_share_url($shared_url, $shared_text, $shared_title) {
        $normalized_url = sanitize_url((string) $shared_url);
        $normalized_text = sanitize_text_field((string) $shared_text);
        $normalized_title = sanitize_text_field((string) $shared_title);

        if (!empty($normalized_url) && filter_var($normalized_url, FILTER_VALIDATE_URL)) {
            return $normalized_url;
        }

        if (!empty($normalized_text) && filter_var($normalized_text, FILTER_VALIDATE_URL)) {
            return $normalized_text;
        }

        $all_content = trim($normalized_url . ' ' . $normalized_text . ' ' . $normalized_title);
        if (preg_match('/https?:\/\/[^\s]+/', $all_content, $matches) && !empty($matches[0])) {
            $candidate = sanitize_url($matches[0]);
            if (!empty($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return '';
    }

    private function clean_share_text($shared_text, $final_url) {
        $normalized_text = sanitize_textarea_field((string) $shared_text);

        if (empty($normalized_text)) {
            return '';
        }

        if (!empty($final_url)) {
            $normalized_text = trim(str_replace($final_url, '', $normalized_text));
        }

        return sanitize_textarea_field(preg_replace('/\s+/', ' ', $normalized_text));
    }

    /**
     * Whether a share-target POST was started by the browser/OS share sheet or by this site,
     * not by a form on another site (the share target cannot carry a nonce).
     *
     * Modern browsers send Sec-Fetch-Site: "none" for share-sheet launches and "same-origin"
     * for the service worker's forwarded request. Older browsers without Fetch Metadata are
     * checked by Origin/Referer host.
     */
    public static function is_trusted_share_request() {
        $fetch_site = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_SITE']))) : '';
        if ($fetch_site !== '') {
            return in_array($fetch_site, ['none', 'same-origin'], true);
        }

        $source = '';
        if (!empty($_SERVER['HTTP_ORIGIN'])) {
            $source = sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN']));
        } elseif (!empty($_SERVER['HTTP_REFERER'])) {
            $source = esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER']));
        }
        if ($source === '' || $source === 'null') {
            return true;
        }
        $source_host = strtolower((string) wp_parse_url($source, PHP_URL_HOST));
        $site_host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        return $source_host !== '' && $source_host === $site_host;
    }

    private function handle_media_share() {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: handle_media_share called');
        }

        if (!self::is_trusted_share_request()) {
            wp_die(esc_html__('This share request did not come from your device\'s share menu.', 'bitstream'), '', ['response' => 403]);
        }

        // Check if user is logged in
        if (!is_user_logged_in()) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: user not logged in, storing transient handoff for share payload');
            }

            // Each logged-out share stores a transient: limit how many one client can create.
            if (!BitStream_Rate_Limit::hit('share', 20, HOUR_IN_SECONDS)) {
                wp_die(esc_html__('Too many shares. Please try again later.', 'bitstream'), '', ['response' => 429]);
            }

            $pending_share = [
                'text' => isset($_POST['text']) ? mb_substr(sanitize_textarea_field(wp_unslash($_POST['text'])), 0, 5000) : '',
                'title' => isset($_POST['title']) ? mb_substr(sanitize_text_field(wp_unslash($_POST['title'])), 0, 500) : '',
                'url' => isset($_POST['url']) ? mb_substr(esc_url_raw(wp_unslash($_POST['url'])), 0, 2000) : '',
                'timestamp' => time(),
            ];

            $transient_key = 'bitstream_shared_' . wp_generate_password(16, false);
            set_transient($transient_key, $pending_share, 15 * MINUTE_IN_SECONDS);

            $is_rebit_share = !empty($pending_share['url']) || preg_match('/https?:\/\/[^\s]+/', $pending_share['text'] . ' ' . $pending_share['title']);
            $login_url = wp_login_url($this->get_composer_url([
                'composer_tab' => $is_rebit_share ? 'rebit' : 'bit',
                'shared_key' => $transient_key,
            ]));

            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: redirecting to login with transient token');
            }
            wp_redirect($login_url);
            exit;
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: user is logged in, processing media share');
        }
        
        // Check permissions
        if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: user lacks permissions for media share');
            }
            wp_die('You do not have permission to upload media or create posts.');
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: user permission check passed for media share');
        }
        
        // Check if server dropped POST payload due to post_max_size limit
        $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        if ($content_length > 0 && empty($_POST) && empty($_FILES)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: POST content length was ' . $content_length . ' bytes but $_POST and $_FILES are empty. Request exceeded post_max_size.');
            }
            wp_redirect($this->get_composer_url([
                'composer_tab' => 'bit',
                'share_error' => 'post_max_size',
            ]));
            exit;
        }

        // Handle file uploads
        $attachment_ids = [];
        $upload_has_size_error = false;
        $shared_text = isset($_POST['text']) ? sanitize_textarea_field($_POST['text']) : '';
        $shared_title = isset($_POST['title']) ? sanitize_text_field($_POST['title']) : '';
        $shared_url = isset($_POST['url']) ? esc_url_raw($_POST['url']) : '';
        $final_url = $this->extract_share_url($shared_url, $shared_text, $shared_title);
        $clean_text = $this->clean_share_text($shared_text, $final_url);

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: share payload parsed');
        }
        
        // Process uploaded files
        $incoming_files = !empty($_FILES['media']) ? $_FILES['media'] : (!empty($_FILES['files']) ? $_FILES['files'] : (!empty($_FILES['file']) ? $_FILES['file'] : (!empty($_FILES) ? reset($_FILES) : null)));
        if (!empty($incoming_files)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: processing uploaded media files');
            }
            require_once(ABSPATH . 'wp-admin/includes/file.php');
            require_once(ABSPATH . 'wp-admin/includes/media.php');
            require_once(ABSPATH . 'wp-admin/includes/image.php');
            
            // Increase timeout for large files
            @set_time_limit(300);
            
            // Handle multiple files (media is an array)
            $files = $incoming_files;
            
            // Check if it's a single file or multiple files
            if (is_array($files['name'])) {
                // Multiple files
                $file_count = count($files['name']);
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('BitStream: multiple files detected for media share');
                }
                for ($i = 0; $i < $file_count; $i++) {
                    if ($files['error'][$i] === UPLOAD_ERR_OK) {
                        // Create a single file array for this file
                        $file = [
                            'name' => $files['name'][$i],
                            'type' => $files['type'][$i],
                            'tmp_name' => $files['tmp_name'][$i],
                            'error' => $files['error'][$i],
                            'size' => $files['size'][$i]
                        ];
                        
                        $attachment_id = $this->handle_single_file_upload($file, $shared_title);
                        if ($attachment_id) {
                            $attachment_ids[] = $attachment_id;
                        }
                    } else {
                        if ($files['error'][$i] === UPLOAD_ERR_INI_SIZE || $files['error'][$i] === UPLOAD_ERR_FORM_SIZE) {
                            $upload_has_size_error = true;
                        }
                        if (defined('WP_DEBUG') && WP_DEBUG) {
                            error_log('BitStream: one shared file had upload error: ' . $files['error'][$i]);
                        }
                    }
                }
            } else {
                // Single file
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('BitStream: single file detected for media share');
                }
                if ($files['error'] === UPLOAD_ERR_OK) {
                    $attachment_id = $this->handle_single_file_upload($files, $shared_title);
                    if ($attachment_id) {
                        $attachment_ids[] = $attachment_id;
                    }
                } else {
                    if ($files['error'] === UPLOAD_ERR_INI_SIZE || $files['error'] === UPLOAD_ERR_FORM_SIZE) {
                        $upload_has_size_error = true;
                    }
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('BitStream: shared file upload error encountered: ' . $files['error']);
                    }
                }
            }
        } else {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: no media files included in share payload');
            }
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: media upload processing complete');
        }
        
        // If no files were uploaded successfully but we have shared text/url, just redirect
        if (empty($attachment_ids) && empty($clean_text) && empty($final_url)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: empty share payload, redirecting to new bit page');
            }
            $params = ['composer_tab' => 'bit'];
            if ($upload_has_size_error) {
                $params['share_error'] = 'post_max_size';
            }
            wp_redirect($this->get_composer_url($params));
            exit;
        }
        
        // Build redirect URL to frontend composer page
        $redirect_url = $this->get_composer_url(['composer_tab' => empty($final_url) ? 'bit' : 'rebit']);
        
        if (!empty($attachment_ids)) {
            $redirect_url = add_query_arg('media_ids', implode(',', $attachment_ids), $redirect_url);
        }
        
        if (!empty($clean_text)) {
            $redirect_url = add_query_arg('shared_text', rawurlencode($clean_text), $redirect_url);
        }
        
        if (!empty($final_url)) {
            $redirect_url = add_query_arg('shared_url', rawurlencode($final_url), $redirect_url);
            $redirect_url = add_query_arg('composer_tab', 'rebit', $redirect_url);
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: redirecting to composer after media share');
        }
        wp_redirect($redirect_url);
        exit;
    }
    
    /**
     * Handle a single file upload and return attachment ID
     */
    private function handle_single_file_upload($file, $title = '') {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: processing shared file upload');
        }
        
        // Ensure file has a valid extension matching its MIME type if missing
        $orig_filename = isset($file['name']) ? $file['name'] : '';
        $ext = strtolower(pathinfo($orig_filename, PATHINFO_EXTENSION));
        if (empty($ext) && !empty($file['type'])) {
            $mime = strtolower($file['type']);
            if ($mime === 'video/mp4' || strpos($mime, 'video/') === 0) {
                $file['name'] = (empty($orig_filename) || $orig_filename === 'blob' ? 'shared-video-' . time() : $orig_filename) . '.mp4';
            } elseif ($mime === 'image/jpeg') {
                $file['name'] = (empty($orig_filename) || $orig_filename === 'blob' ? 'shared-image-' . time() : $orig_filename) . '.jpg';
            } elseif ($mime === 'image/png') {
                $file['name'] = (empty($orig_filename) || $orig_filename === 'blob' ? 'shared-image-' . time() : $orig_filename) . '.png';
            } elseif ($mime === 'image/webp') {
                $file['name'] = (empty($orig_filename) || $orig_filename === 'blob' ? 'shared-image-' . time() : $orig_filename) . '.webp';
            }
        }

        // wp_handle_upload() checks the file's real type against the site's allowed upload types.
        $upload_overrides = [
            'test_form' => false,
        ];

        /** Marks the rest of this request as a BitStream upload (metadata stripping, video types). */
        if (!did_action('bitstream_before_share_upload')) {
            do_action('bitstream_before_share_upload');
        }
        $uploaded_file = wp_handle_upload($file, $upload_overrides);

        if (isset($uploaded_file['error'])) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: upload error during shared file processing: ' . $uploaded_file['error']);
            }
            return false;
        }

        // Shared files become bit media: only images and videos are kept.
        $mime_type = isset($uploaded_file['type']) ? (string) $uploaded_file['type'] : '';
        if (strpos($mime_type, 'image/') !== 0 && strpos($mime_type, 'video/') !== 0) {
            wp_delete_file($uploaded_file['file']);
            return false;
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: shared file uploaded successfully');
        }

        $attachment_title = !empty($title) ? $title : preg_replace('/\.[^.]+$/', '', basename($uploaded_file['file']));
        
        $attachment = [
            'post_mime_type' => $mime_type,
            'post_title' => sanitize_text_field($attachment_title),
            'post_content' => '',
            'post_status' => 'inherit'
        ];
        
        // Insert the attachment into the media library
        $attachment_id = wp_insert_attachment($attachment, $uploaded_file['file']);
        
        if (is_wp_error($attachment_id)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: failed creating attachment for shared file');
            }
            return false;
        }
        
        // Generate attachment metadata
        $attachment_data = wp_generate_attachment_metadata($attachment_id, $uploaded_file['file']);
        wp_update_attachment_metadata($attachment_id, $attachment_data);

        update_post_meta($attachment_id, '_bitstream_uploaded_via_composer', 1);
        update_post_meta($attachment_id, '_bitstream_upload_created_at', time());
        
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('BitStream: attachment created for shared file');
        }
        return $attachment_id;
    }

    /**
     * Handle PWA shortcut requests
     */
    public function handle_shortcut_requests() {
        $action = get_query_var('bitstream_action');
        
        // Check for POST share request (media files)
        if ($action === 'new-bit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('BitStream: detected POST share request to new-bit');
            }
            $this->handle_media_share();
            return;
        }
        
        if ($action) {
            // Check if user is logged in
            if (!is_user_logged_in()) {
                // Redirect to login with return URL
                $return_url = urlencode($_SERVER['REQUEST_URI']);
                wp_redirect(wp_login_url(home_url($_SERVER['REQUEST_URI'])));
                exit;
            }
            
            // Check if user can edit posts
            if (!current_user_can('edit_posts')) {
                wp_redirect(home_url('/bitstream/?error=permission_denied'));
                exit;
            }
            
            // Redirect to appropriate admin page
            switch ($action) {
                case 'new-bit':
                    $query_args = ['composer_tab' => 'bit'];
                    if (isset($_GET['share_target'])) {
                        $query_args['share_target'] = sanitize_text_field(wp_unslash($_GET['share_target']));
                    }
                    if (isset($_GET['shared_id'])) {
                        $query_args['shared_id'] = sanitize_text_field(wp_unslash($_GET['shared_id']));
                    }
                    wp_redirect($this->get_composer_url($query_args));
                    break;
                case 'new-rebit':
                    // Handle shared content from Android share sheet
                    
                    // Capture shared content parameters
                    $shared_url = isset($_GET['url']) ? sanitize_url($_GET['url']) : '';
                    $shared_title = isset($_GET['title']) ? sanitize_text_field($_GET['title']) : '';
                    $shared_text = isset($_GET['text']) ? sanitize_text_field($_GET['text']) : '';

                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('BitStream Share Debug: share query parameters detected');
                    }
                    
                    $final_url = $this->extract_share_url($shared_url, $shared_text, $shared_title);
                    $clean_text = $this->clean_share_text($shared_text, $final_url);

                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('BitStream Share Debug: share URL extraction complete');
                    }
                    
                    // Check if user is logged in
                    if (!is_user_logged_in()) {
                        // Store the shared content in session/transient for after login
                        if ($final_url || $shared_title || $shared_text) {
                            $shared_data = array(
                                'url' => $final_url, // Use the extracted URL
                                'title' => $shared_title,
                                'text' => $clean_text,
                                'timestamp' => time()
                            );
                            // Use a transient that expires in 10 minutes
                            $transient_key = 'bitstream_shared_' . wp_generate_password(12, false);
                            set_transient($transient_key, $shared_data, 10 * MINUTE_IN_SECONDS);
                            
                            // Redirect to login with the shared data key
                            $login_url = wp_login_url($this->get_composer_url(['composer_tab' => 'rebit', 'shared_key' => $transient_key]));
                            if (defined('WP_DEBUG') && WP_DEBUG) {
                                error_log('BitStream Share Debug: user not logged in, redirecting with transient key');
                            }
                        } else {
                            // No shared data, just redirect to login
                            $login_url = wp_login_url($this->get_composer_url(['composer_tab' => 'rebit']));
                            if (defined('WP_DEBUG') && WP_DEBUG) {
                                error_log('BitStream Share Debug: user not logged in, redirecting to login');
                            }
                        }
                        wp_redirect($login_url);
                        exit;
                    }
                    
                    $redirect_url = $this->get_composer_url(['composer_tab' => 'rebit']);
                    
                    // Add shared content to redirect URL if available
                    if ($final_url) {
                        $redirect_url = add_query_arg('shared_url', rawurlencode($final_url), $redirect_url);
                        if (defined('WP_DEBUG') && WP_DEBUG) {
                            error_log('BitStream Share Debug: added shared_url to redirect');
                        }
                    }
                    if ($shared_title) {
                        $redirect_url = add_query_arg('shared_title', rawurlencode($shared_title), $redirect_url);
                        if (defined('WP_DEBUG') && WP_DEBUG) {
                            error_log('BitStream Share Debug: added shared_title to redirect');
                        }
                    }
                    // Note: We use final_url instead of shared_text since shared_text might be the URL
                    if (!empty($clean_text)) {
                        $redirect_url = add_query_arg('shared_text', rawurlencode($clean_text), $redirect_url);
                        if (defined('WP_DEBUG') && WP_DEBUG) {
                            error_log('BitStream Share Debug: added shared_text to redirect');
                        }
                    }

                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('BitStream Share Debug: redirect URL assembled');
                    }
                    wp_redirect($redirect_url);
                    break;
                default:
                    // Default to BitStream feed
                    wp_redirect(home_url('/bitstream/'));
                    break;
            }
            exit;
        }
    }
    
    /**
     * Handle debug requests
     */
    public function handle_debug_requests() {
        if (isset($_GET['bitstream_debug'])) {
            $debug_type = $_GET['bitstream_debug'];
            
            if ($debug_type === 'flush_rewrite') {
                if (current_user_can('manage_options')) {
                    delete_option('bitstream_sw_rewrite_flushed_v2');
                    flush_rewrite_rules(false);
                    update_option('bitstream_sw_rewrite_flushed_v2', true);
                    wp_die('BitStream rewrite rules flushed! Service Worker rewrite rules have been refreshed.');
                } else {
                    wp_die('Access denied');
                }
            }
        }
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
            if (class_exists('BitStream_Error_Logger')) {
                BitStream_Error_Logger::log('BitStream Push: OpenSSL extension is not enabled. VAPID keys cannot be generated.', 'error');
            }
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
                @unlink($cnf_path);
            }
            if (class_exists('BitStream_Error_Logger')) {
                BitStream_Error_Logger::log('BitStream Push: Failed to generate EC key pair using OpenSSL. ' . openssl_error_string(), 'error');
            }
            return false;
        }
        
        $private_key_pem = '';
        $export_opts = [];
        if ($cnf_path) {
            $export_opts['config'] = str_replace('/', DIRECTORY_SEPARATOR, $cnf_path);
        }
        $export_res = openssl_pkey_export($res, $private_key_pem, null, $export_opts);
        
        if ($cnf_path) {
            @unlink($cnf_path);
        }

        if (!$export_res) {
            if (class_exists('BitStream_Error_Logger')) {
                BitStream_Error_Logger::log('BitStream Push: Failed to export EC private key. ' . openssl_error_string(), 'error');
            }
            return false;
        }
        
        $details = openssl_pkey_get_details($res);
        if (!isset($details['ec'])) {
            if (class_exists('BitStream_Error_Logger')) {
                BitStream_Error_Logger::log('BitStream Push: Failed to get EC details from key.', 'error');
            }
            return false;
        }
        
        $x = $details['ec']['x'];
        $y = $details['ec']['y'];
        
        $public_key_bin = "\x04" . $x . $y;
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
            wp_send_json_error('Too many requests', 429);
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
        
        $is_nightly = self::is_nightly_instance();
        $icon_file = $is_nightly ? 'logo_nightly_192.png' : 'logo_192.png';
        $default_title = $is_nightly ? 'BitStream Nightly' : get_bloginfo('name');
        
        $data = [
            'title' => $default_title,
            'body' => 'A new post has been published!',
            'url' => home_url('/bitstream/'),
            'icon' => BITSTREAM_PLUGIN_URL . 'assets/images/' . $icon_file,
            'badge' => BITSTREAM_PLUGIN_URL . 'assets/images/' . $icon_file
        ];
        
        if ($query->have_posts()) {
            $query->the_post();
            $post_id = get_the_ID();
            
            $content = get_the_content();
            $content = strip_shortcodes($content);
            $content = strip_tags($content);
            $content = preg_replace('/\s+/', ' ', $content);
            $content = trim($content);
            
            if (mb_strlen($content) > 120) {
                $content = mb_substr($content, 0, 117) . '...';
            }
            
            $is_empty_content = empty($content);

            $mood_emoji   = get_post_meta($post_id, '_bitstream_mood_emoji', true);
            $mood_emotion = get_post_meta($post_id, '_bitstream_mood_emotion', true);

            $data['title'] = $is_nightly ? 'New BitStream Nightly Post' : 'New BitStream Post';

            if ($is_empty_content && !empty($mood_emotion)) {
                // Mood-only bit: match timeline format
                $post_author  = get_the_author();
                $data['body'] = $post_author . ' is feeling ' . trim($mood_emoji . ' ' . $mood_emotion);
            } else {
                if ($is_empty_content) {
                    $content = 'New update posted!';
                }
                $mood_prefix = !empty($mood_emotion) ? trim($mood_emoji . ' ' . $mood_emotion) . ' — ' : '';
                $data['body'] = $mood_prefix . $content;
            }
            $base_url = class_exists('BitStream_Shortcodes') ? BitStream_Shortcodes::get_feed_page_url() : home_url('/bitstream/');
            $data['url'] = add_query_arg('highlight_bit', $post_id, $base_url);
            
            // Check if it's a ReBit
            $rebit_url = get_post_meta($post_id, 'bitstream_rebit_url', true);
            if (!empty($rebit_url)) {
                $data['title'] = 'New ReBit Post';
                
                $rebit_title = get_post_meta($post_id, '_bitstream_og_title', true);
                if (empty($rebit_title)) {
                    $rebit_title = $rebit_url;
                }
                
                if (!$is_empty_content && $content !== 'New update posted!') {
                    $data['body'] = $content . ' (shared: ' . $rebit_title . ')';
                } else {
                    $data['body'] = 'Shared a link: ' . $rebit_title;
                }
                
                // Add OpenGraph image preview if available
                $rebit_image = get_post_meta($post_id, '_bitstream_og_image', true);
                if (!empty($rebit_image)) {
                    $data['image'] = $rebit_image;
                }
            } else {
                // Normal Bit image attachments preview
                $thumb_id = get_post_thumbnail_id($post_id);
                if ($thumb_id) {
                    $img_src = wp_get_attachment_image_src($thumb_id, 'large');
                    if ($img_src) {
                        $data['image'] = $img_src[0];
                    }
                } else {
                    $attachments = get_attached_media('image', $post_id);
                    if (!empty($attachments)) {
                        $first = reset($attachments);
                        $img_src = wp_get_attachment_image_src($first->ID, 'large');
                        if ($img_src) {
                            $data['image'] = $img_src[0];
                        }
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
            // Password-protected bits are not announced: the notification would reveal their text.
            if ($post->post_password !== '') {
                return;
            }
            
            wp_schedule_single_event(time(), 'bitstream_send_push_notifications_job', [$post->ID]);
        }
    }

    /**
     * WP Cron job to send push notifications
     */
    public function send_push_notifications_cron($post_id) {
        // Re-checked at send time: the bit may have been unpublished or protected since.
        $bit = $post_id ? get_post($post_id) : null;
        if ($bit && ($bit->post_status !== 'publish' || $bit->post_password !== '')) {
            return;
        }

        $subscriptions = get_option('bitstream_push_subscriptions', []);
        if (empty($subscriptions) || !is_array($subscriptions)) {
            return;
        }

        // Drop subscriptions that are not on a known push service (e.g. stored before
        // endpoints were validated): they are never contacted.
        $valid = array_values(array_filter(array_map([__CLASS__, 'sanitize_push_subscription'], $subscriptions)));
        if (count($valid) !== count($subscriptions)) {
            self::update_push_subscriptions(static function ($current) {
                return array_values(array_filter(array_map([__CLASS__, 'sanitize_push_subscription'], $current)));
            });
        }
        $subscriptions = $valid;
        if (empty($subscriptions)) {
            return;
        }
        
        $keys = self::get_vapid_keys();
        if (!$keys || empty($keys['public_key']) || empty($keys['private_key'])) {
            return;
        }
        
        $private_key = $keys['private_key'];
        $public_key = $keys['public_key'];
        
        $subject = get_option('bitstream_push_subject');
        if (empty($subject)) {
            $subject = 'mailto:' . get_option('admin_email');
        }
        
        $failed_endpoints = [];
        $jwt_cache = [];
        
        foreach ($subscriptions as $sub) {
            if (empty($sub['endpoint'])) {
                continue;
            }
            
            $endpoint = $sub['endpoint'];
            $parsed = wp_parse_url($endpoint);
            if (empty($parsed['host']) || empty($parsed['scheme'])) {
                continue;
            }
            
            $origin = $parsed['scheme'] . '://' . $parsed['host'];
            
            if (!isset($jwt_cache[$origin])) {
                $claims = [
                    'aud' => $origin,
                    'exp' => time() + 12 * 3600,
                    'sub' => $subject
                ];
                $jwt_cache[$origin] = self::sign_jwt($private_key, $claims);
            }
            
            $jwt = $jwt_cache[$origin];
            if (!$jwt) {
                continue;
            }
            
            // Encrypted payload with the bit's ID; empty (payload-free push) if the
            // subscription has no keys or this server cannot encrypt.
            $body = '';
            if ($post_id && !empty($sub['keys']['p256dh']) && !empty($sub['keys']['auth'])) {
                $body = (string) BitStream_Push_Crypto::encrypt(wp_json_encode(['post_id' => (int) $post_id]), $sub['keys']['p256dh'], $sub['keys']['auth']);
            }

            $response = self::send_push_request($endpoint, $jwt, $public_key, $body);
            
            if (is_wp_error($response)) {
                continue;
            }
            
            $code = wp_remote_retrieve_response_code($response);
            if ($code === 410 || $code === 404) {
                $failed_endpoints[] = $endpoint;
            }
        }
        
        if (!empty($failed_endpoints)) {
            self::update_push_subscriptions(static function ($current) use ($failed_endpoints) {
                return array_values(array_filter($current, static function ($sub) use ($failed_endpoints) {
                    return isset($sub['endpoint']) && !in_array($sub['endpoint'], $failed_endpoints, true);
                }));
            });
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
     * Send HTTP POST to push service
     */
    private static function send_push_request($endpoint, $jwt, $public_key, $body = '') {
        $headers = [
            'TTL' => '86400',
            'Urgency' => 'high',
            'Authorization' => 'vapid t=' . $jwt . ', k=' . $public_key,
        ];
        if ($body !== '') {
            $headers['Content-Encoding'] = 'aes128gcm';
            $headers['Content-Type'] = 'application/octet-stream';
        }
        
        $args = [
            'headers' => $headers,
            'body' => $body,
            'timeout' => 5,
            'redirection' => 0,
            'httpversion' => '1.1',
            'blocking' => true,
        ];
        
        // wp_safe_remote_post() refuses private/reserved addresses.
        return wp_safe_remote_post($endpoint, $args);
    }
}
