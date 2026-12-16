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
     * Names, logos and colour for this install's release channel (see release_channel()).
     * - name: product name in cards, notifications and the share watermark;
     * - app_name: installed app name (beta builds show "BS BETA");
     * - logo_192 / logo_512 / logo_svg: file names in assets/images/;
     * - theme_color: browser/app colour (nightly is always blue, otherwise the accent).
     */
    public static function branding() {
        $channel = self::release_channel();
        $nightly = $channel === 'nightly';
        $name = $nightly ? 'BitStream Nightly' : 'BitStream';
        return [
            'channel'     => $channel,
            'name'        => $name,
            'app_name'    => $channel === 'beta' ? 'BS BETA' : $name,
            'logo_192'    => $nightly ? 'logo_nightly_192.png' : 'logo_192.png',
            'logo_512'    => $nightly ? 'logo_nightly_512.png' : 'logo_512.png',
            'logo_svg'    => $nightly ? 'bitstream-nightly.svg' : 'bitstream.svg',
            'theme_color' => $nightly ? '#044389' : BitStream_Colors::get_accent_hex(),
        ];
    }

    /**
     * Add PWA assets for BitStream pages
     */
    public function pwa_assets() {
        global $post;
        
        // Load on BitStream pages only (bits, the bit archive, shortcode pages, /bitstream/ URLs)
        if (BitStream_Shortcodes::is_bitstream_request()) {
            $base = BITSTREAM_PLUGIN_URL;
            $manifest_url = add_query_arg('bitstream_manifest', '1', home_url('/'));
            $sw_url = self::service_worker_url();
            $scope_path = self::service_worker_scope();
            
            $brand = self::branding();
            $app_title = $brand['app_name'];
            $theme_color = $brand['theme_color'];
            $apple_touch_icon = $base . 'assets/images/' . $brand['logo_192'];
            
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
        $sw_v = BITSTREAM_VERSION;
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
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bitstream_sw_rewrite_flushed_%' OR option_name LIKE 'bitstream_rewrite_flushed_%' OR option_name = 'bitstream_permalinks_flushed'"
            );

            BitStream_Error_Logger::debug('BitStream: PWA rewrite rules flushed dynamically for v' . BITSTREAM_VERSION);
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

        BitStream_Error_Logger::debug('BitStream: serve_service_worker called');
        
        if (!$sw_type) {
            BitStream_Error_Logger::debug('BitStream: no service worker type found');
            return;
        }

        BitStream_Error_Logger::debug('BitStream: serving service worker response');
        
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
            BitStream_Error_Logger::debug('BitStream: service worker file found');
            
            // Fetch VAPID public key
            $keys = self::get_vapid_keys();
            $public_key = isset($keys['public_key']) ? $keys['public_key'] : '';
            
            // Output service worker config block
            echo "// BitStream PWA Config\n";
            echo "const BITSTREAM_AJAX_URL = '" . esc_js(admin_url('admin-ajax.php')) . "';\n";
            echo "const BITSTREAM_VAPID_PUBLIC_KEY = '" . esc_js($public_key) . "';\n";
            $feed_url = BitStream_Shortcodes::get_feed_page_url();
            echo "const BITSTREAM_SITE_URL = '" . esc_js($feed_url) . "';\n";
            echo "const BITSTREAM_PLUGIN_URL = '" . esc_js(BITSTREAM_PLUGIN_URL) . "';\n";
            echo "const BITSTREAM_CACHE_VERSION = '" . esc_js(self::service_worker_version()) . "';\n";
            $brand = self::branding();
            echo "const BITSTREAM_BRAND_NAME = " . wp_json_encode($brand['name']) . ";\n";
            echo "const BITSTREAM_BRAND_LOGO = " . wp_json_encode($brand['logo_192']) . ";\n\n";
            
            readfile($file_path);
            exit;
        } else {
            BitStream_Error_Logger::log('service worker file not found', 'warning');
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
        $composer_url = BitStream_Shortcodes::get_feed_page_url(['pwa' => '1']);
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

        $brand = self::branding();
        $brand_files = [
            'bitstream.svg' => $brand['logo_svg'],
            'logo_192.png'  => $brand['logo_192'],
            'logo_512.png'  => $brand['logo_512'],
        ];

        // Main icons
        if (isset($manifest_data['icons']) && is_array($manifest_data['icons'])) {
            foreach ($manifest_data['icons'] as &$icon) {
                if (isset($icon['src'])) {
                    $basename = basename($icon['src']);
                    $basename = $brand_files[$basename] ?? $basename;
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
        $manifest_data['theme_color'] = $brand['theme_color'];
        if ($brand['channel'] === 'nightly') {
            $manifest_data['id'] = 'bitstream-nightly-wp-plugin';
        }
        if ($brand['channel'] !== '') {
            $manifest_data['name'] = $brand['app_name'];
            $manifest_data['short_name'] = $brand['app_name'];
        }

        echo wp_json_encode($manifest_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Composer link for shared content: the link found in url/text/title opens the Rebit tab,
     * with the rest of the text, the title and any uploaded media. Used by the share target
     * and the "New ReBit" shortcut.
     */
    private function share_composer_url($shared_url, $shared_title, $shared_text, array $media_ids = [], $default_tab = 'bit') {
        ['url' => $final_url, 'text' => $clean_text] = self::share_fields($shared_url, $shared_title, $shared_text);
        $args = ['composer_tab' => $final_url !== '' ? 'rebit' : $default_tab];
        if ($media_ids) {
            $args['media_ids'] = implode(',', array_map('intval', $media_ids));
        }
        if ($clean_text !== '') {
            $args['shared_text'] = $clean_text;
        }
        if ($final_url !== '') {
            $args['shared_url'] = $final_url;
            if ((string) $shared_title !== '') {
                $args['shared_title'] = $shared_title;
            }
        }
        return BitStream_Shortcodes::get_feed_page_url($args);
    }

    /**
     * The text, title and URL fields of a share (the share target's POST, the GET of the
     * "New ReBit" shortcut, or the composer link), sanitized and capped in length. Values are
     * used as PHP decoded them: decoding again would change a link's own %-escapes.
     *
     * @param array  $source $_POST or $_GET.
     * @param string $prefix Read "{$prefix}text" etc. first (the composer link uses "shared_").
     * @return array{text: string, title: string, url: string}
     */
    public static function read_share_request(array $source, $prefix = '') {
        $field = static function ($key) use ($source, $prefix) {
            foreach (array_unique([$prefix . $key, $key]) as $name) {
                if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                    return wp_unslash($source[$name]);
                }
            }
            return '';
        };
        return [
            'text'  => mb_substr(sanitize_textarea_field($field('text')), 0, 5000),
            'title' => mb_substr(sanitize_text_field($field('title')), 0, 500),
            'url'   => mb_substr(esc_url_raw($field('url')), 0, 2000),
        ];
    }

    /**
     * A share as the composer takes it: its link (extract_share_url()), its title, and its text
     * without that link (clean_share_text()).
     *
     * @return array{url: string, title: string, text: string}
     */
    public static function share_fields($shared_url, $shared_title, $shared_text) {
        $url = (string) self::extract_share_url($shared_url, $shared_text, $shared_title);
        return [
            'url'   => $url,
            'title' => (string) $shared_title,
            'text'  => (string) self::clean_share_text($shared_text, $url),
        ];
    }

    /**
     * The link in a share: its URL field, or the first URL in its text or title. The composer
     * (BitStream_Shortcodes::render_composer_form) uses the same rule; for files shared through the
     * service worker the browser applies it (extractShareUrl() in bitstream-composer.js).
     */
    public static function extract_share_url($shared_url, $shared_text, $shared_title) {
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
            $candidate = sanitize_url(self::trim_url_punctuation($matches[0]));
            if (!empty($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * A link found in running text without the punctuation that ends the sentence around it
     * ("see https://example.com/a." → https://example.com/a). Closing brackets the link opened
     * itself are kept (https://en.wikipedia.org/wiki/Foo_(bar)). bitstream-composer.js
     * (trimUrlPunctuation) applies the same rule.
     */
    public static function trim_url_punctuation($url) {
        $url = (string) $url;
        while ($url !== '') {
            $last = substr($url, -1);
            if (strpos('.,;:!?\'"*', $last) !== false) {
                $url = substr($url, 0, -1);
            } elseif ($last === ')' && substr_count($url, '(') < substr_count($url, ')')) {
                $url = substr($url, 0, -1);
            } elseif ($last === ']' && substr_count($url, '[') < substr_count($url, ']')) {
                $url = substr($url, 0, -1);
            } else {
                break;
            }
        }
        return $url;
    }

    /** A share's text without its link (line breaks kept). */
    public static function clean_share_text($shared_text, $final_url) {
        $normalized_text = sanitize_textarea_field((string) $shared_text);

        if (empty($normalized_text)) {
            return '';
        }

        if (!empty($final_url)) {
            // The link and the sentence punctuation right after it (see trim_url_punctuation()),
            // without leaving "(see )" or "()" behind.
            $normalized_text = preg_replace('/' . preg_quote($final_url, '/') . '[.,;:!?]*/u', "\x00", $normalized_text, 1);
            $normalized_text = preg_replace(['/[(\[] *\x00 *[)\]]/u', '/ *\x00(?=[)\]])/u', '/\x00/u'], ['', '', ' '], $normalized_text);
        }

        // Tidy the spaces left by the link; keep line breaks (at most one empty line).
        $normalized_text = preg_replace('/[^\S\n]+/u', ' ', str_replace("\r", '', $normalized_text));
        $normalized_text = preg_replace(['/ *\n */', '/\n{3,}/'], ["\n", "\n\n"], $normalized_text);
        return sanitize_textarea_field(trim($normalized_text));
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
        return BitStream_Embeds::is_this_site($source);
    }

    private function handle_media_share() {
        BitStream_Error_Logger::debug('BitStream: handle_media_share called');

        if (!self::is_trusted_share_request()) {
            wp_die(esc_html__('This share request did not come from your device\'s share menu.', 'bitstream'), '', ['response' => 403]);
        }

        // Check if user is logged in
        if (!is_user_logged_in()) {
            BitStream_Error_Logger::debug('BitStream: user not logged in, storing transient handoff for share payload');

            // Each logged-out share stores a transient: limit how many one client can create.
            if (!BitStream_Rate_Limit::hit('share', 20, HOUR_IN_SECONDS)) {
                wp_die(esc_html__('Too many shares. Please try again later.', 'bitstream'), '', ['response' => 429]);
            }

            $shared = self::read_share_request($_POST);
            $pending_share = self::share_fields($shared['url'], $shared['title'], $shared['text']) + ['timestamp' => time()];
            $final_url = $pending_share['url'];

            $transient_key = 'bitstream_shared_' . wp_generate_password(16, false);
            set_transient($transient_key, $pending_share, 15 * MINUTE_IN_SECONDS);

            $login_url = wp_login_url(BitStream_Shortcodes::get_feed_page_url([
                'composer_tab' => $final_url !== '' ? 'rebit' : 'bit',
                'shared_key' => $transient_key,
            ]));

            BitStream_Error_Logger::debug('BitStream: redirecting to login with transient token');
            wp_redirect($login_url);
            exit;
        }

        BitStream_Error_Logger::debug('BitStream: user is logged in, processing media share');
        
        // Check permissions
        if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
            BitStream_Error_Logger::debug('BitStream: user lacks permissions for media share');
            wp_die('You do not have permission to upload media or create posts.');
        }

        BitStream_Error_Logger::debug('BitStream: user permission check passed for media share');
        
        // Check if server dropped POST payload due to post_max_size limit
        $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        if ($content_length > 0 && empty($_POST) && empty($_FILES)) {
            BitStream_Error_Logger::log('POST content length was ' . $content_length . ' bytes but $_POST and $_FILES are empty. Request exceeded post_max_size.', 'warning');
            wp_redirect(BitStream_Shortcodes::get_feed_page_url([
                'composer_tab' => 'bit',
                'share_error' => 'post_max_size',
            ]));
            exit;
        }

        // Handle file uploads
        $attachment_ids = [];
        $upload_has_size_error = false;
        ['text' => $shared_text, 'title' => $shared_title, 'url' => $shared_url] = self::read_share_request($_POST);

        BitStream_Error_Logger::debug('BitStream: share payload parsed');
        
        // Process uploaded files
        $incoming_files = !empty($_FILES['media']) ? $_FILES['media'] : (!empty($_FILES['files']) ? $_FILES['files'] : (!empty($_FILES['file']) ? $_FILES['file'] : (!empty($_FILES) ? reset($_FILES) : null)));
        if (!empty($incoming_files)) {
            BitStream_Error_Logger::debug('BitStream: processing uploaded media files');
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
                BitStream_Error_Logger::debug('BitStream: multiple files detected for media share');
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
                        BitStream_Error_Logger::log('one shared file had upload error: ' . $files['error'][$i], 'warning');
                    }
                }
            } else {
                // Single file
                BitStream_Error_Logger::debug('BitStream: single file detected for media share');
                if ($files['error'] === UPLOAD_ERR_OK) {
                    $attachment_id = $this->handle_single_file_upload($files, $shared_title);
                    if ($attachment_id) {
                        $attachment_ids[] = $attachment_id;
                    }
                } else {
                    if ($files['error'] === UPLOAD_ERR_INI_SIZE || $files['error'] === UPLOAD_ERR_FORM_SIZE) {
                        $upload_has_size_error = true;
                    }
                    BitStream_Error_Logger::log('shared file upload error encountered: ' . $files['error'], 'warning');
                }
            }
        } else {
            BitStream_Error_Logger::debug('BitStream: no media files included in share payload');
        }

        BitStream_Error_Logger::debug('BitStream: media upload processing complete');
        
        // Nothing usable arrived: open an empty composer (with the size warning if files were too big).
        if (empty($attachment_ids) && trim($shared_text . $shared_url . $shared_title) === '') {
            $params = ['composer_tab' => 'bit'];
            if ($upload_has_size_error) {
                $params['share_error'] = 'post_max_size';
            }
            wp_redirect(BitStream_Shortcodes::get_feed_page_url($params));
            exit;
        }

        wp_redirect($this->share_composer_url($shared_url, $shared_title, $shared_text, $attachment_ids));
        exit;
    }
    
    /**
     * Handle a single file upload and return attachment ID
     */
    private function handle_single_file_upload($file, $title = '') {
        BitStream_Error_Logger::debug('BitStream: processing shared file upload');
        
        // Ensure file has a valid extension matching its MIME type if missing
        $orig_filename = isset($file['name']) ? (string) $file['name'] : '';
        $mime = isset($file['type']) ? (string) $file['type'] : '';
        if ($mime !== '' && pathinfo($orig_filename, PATHINFO_EXTENSION) === '') {
            if ($orig_filename === '' || $orig_filename === 'blob') {
                $orig_filename = (strpos($mime, 'video/') === 0 ? 'shared-video-' : 'shared-image-') . time();
            }
            $file['name'] = BitStream_Ajax_Handlers::filename_with_extension($orig_filename, $mime);
        }

        /** Marks the rest of this request as a BitStream upload (metadata stripping, video types). */
        if (!did_action('bitstream_before_share_upload')) {
            do_action('bitstream_before_share_upload');
        }

        // wp_handle_upload() checks the file's real type; only images and videos are accepted.
        $upload_overrides = [
            'test_form' => false,
            'mimes'     => BitStream_Ajax_Handlers::allowed_media_mimes(),
        ];
        $uploaded_file = wp_handle_upload($file, $upload_overrides);

        if (isset($uploaded_file['error'])) {
            BitStream_Error_Logger::log('upload error during shared file processing: ' . $uploaded_file['error'], 'warning');
            return false;
        }

        // Same rules as composer uploads: images and videos only, HEIC becomes JPEG.
        try {
            return BitStream_Ajax_Handlers::create_attachment($uploaded_file['file'], (string) $title);
        } catch (Exception $e) {
            BitStream_Error_Logger::log('Shared file not added: ' . $e->getMessage(), 'warning');
            return false;
        }
    }

    /**
     * Handle PWA shortcut requests
     */
    public function handle_shortcut_requests() {
        $action = get_query_var('bitstream_action');
        
        // Check for POST share request (media files)
        if ($action === 'new-bit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            BitStream_Error_Logger::debug('BitStream: detected POST share request to new-bit');
            $this->handle_media_share();
            return;
        }
        
        if ($action) {
            // Check if user is logged in
            if (!is_user_logged_in()) {
                // Back to this shortcut after logging in. REQUEST_URI already holds the site's
                // folder (example.com/blog/…), so it is not passed through home_url().
                wp_redirect(wp_login_url(set_url_scheme('http://' . wp_unslash($_SERVER['HTTP_HOST'] ?? '') . wp_unslash($_SERVER['REQUEST_URI'] ?? '/'))));
                exit;
            }
            
            // Check if user can edit posts
            if (!current_user_can('edit_posts')) {
                wp_redirect(BitStream_Shortcodes::get_feed_page_url(['error' => 'permission_denied']));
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
                    wp_redirect(BitStream_Shortcodes::get_feed_page_url($query_args));
                    break;
                case 'new-rebit':
                    // Shared from the share sheet (GET), or the "New ReBit" shortcut.
                    $shared = self::read_share_request($_GET);
                    wp_redirect($this->share_composer_url($shared['url'], $shared['title'], $shared['text'], [], 'rebit'));
                    break;
                default:
                    // Default to BitStream feed
                    wp_redirect(BitStream_Shortcodes::get_feed_page_url());
                    break;
            }
            exit;
        }
    }
    
    /**
     * The VAPID subject push services can contact: the Settings value, or the site admin's email.
     */
    public static function push_subject() {
        $subject = get_option('bitstream_push_subject');
        return empty($subject) ? 'mailto:' . get_option('admin_email') : $subject;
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
                @unlink($cnf_path);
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
            @unlink($cnf_path);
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
        
        $brand = self::branding();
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
        // Re-checked at send time: the bit may have been deleted, unpublished or protected since.
        // (0 = a test push from Settings when there are no bits yet.)
        if ($post_id && !BitStream_Bit::is_public($post_id)) {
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
        
        $subject = self::push_subject();
        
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
