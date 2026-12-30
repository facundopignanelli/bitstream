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

    public function __construct() {
        add_action('wp_head', [$this, 'pwa_assets']);
        add_action('wp_logout', [__CLASS__, 'flag_cache_purge']);
        add_filter('wp_login_errors', [__CLASS__, 'note_logged_out_screen']);
        add_action('login_footer', [__CLASS__, 'print_cache_purge_script']);
        add_action('wp_footer', [__CLASS__, 'print_cache_purge_script']);
        add_action('template_redirect', [__CLASS__, 'mark_cache_owner']);
        add_action('init', [$this, 'add_service_worker_rewrite']);
        add_action('template_redirect', [$this, 'serve_service_worker']);
        add_action('template_redirect', [$this, 'serve_manifest']);
        add_filter('query_vars', [$this, 'add_query_vars']);
        // Shares and shortcuts: BitStream_Share_Target. Push: BitStream_Push_Notifications.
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
        // Load on BitStream pages only (bits, the bit archive, shortcode pages, the feed's own address)
        if (BitStream_Shortcodes::is_bitstream_request()) {
            $base = BITSTREAM_PLUGIN_URL;
            $manifest_url = add_query_arg('bitstream_manifest', '1', home_url('/'));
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
            // The service worker is registered by assets/js/bitstream-service-worker.js.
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
     * Name of the cookie saying this browser was shown BitStream pages while logged in (so its
     * service worker may hold a logged-in feed).
     */
    const CACHE_OWNER_COOKIE = 'bitstream_sw_owner';

    /**
     * Marks a browser that is shown a logged-in BitStream page. When a later page is logged out
     * without a logout (the session expired, or another person opens the app on a shared device),
     * the marker makes that page delete the saved feed, as a logout does.
     */
    public static function mark_cache_owner() {
        if (!is_user_logged_in() || !empty($_COOKIE[self::CACHE_OWNER_COOKIE]) || headers_sent()
            || !BitStream_Shortcodes::is_bitstream_request()) {
            return;
        }
        setcookie(self::CACHE_OWNER_COOKIE, '1', [
            'expires'  => time() + YEAR_IN_SECONDS,
            'path'     => COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => COOKIE_DOMAIN,
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::CACHE_OWNER_COOKIE] = '1';
    }

    /** @var bool Whether the login page is showing WordPress's "You are now logged out" message. */
    private static $logged_out_screen = false;

    /**
     * Remember that the login page is the "logged out" one (a filter on its messages).
     */
    public static function note_logged_out_screen($errors) {
        self::$logged_out_screen = is_wp_error($errors) && in_array('loggedout', $errors->get_error_codes(), true);
        return $errors;
    }

    /**
     * Prints the cache purge script when the logout flag is set, on the "logged out" login screen,
     * and on logged-out pages of a browser that was shown logged-in pages (mark_cache_owner()).
     */
    public static function print_cache_purge_script() {
        $orphaned_cache = !is_user_logged_in() && !empty($_COOKIE[self::CACHE_OWNER_COOKIE]);
        if (empty($_COOKIE[self::CACHE_PURGE_COOKIE]) && !self::$logged_out_screen && !$orphaned_cache) {
            return;
        }
        if (is_user_logged_in() && !self::$logged_out_screen) {
            // Logged back in before a BitStream page loaded: the cache belongs to this user again.
            return;
        }
        $cookie_path = COOKIEPATH ? COOKIEPATH : '/';
        wp_print_inline_script_tag('(function(){'
            . 'if(window.caches&&caches.keys){caches.keys().then(function(k){k.forEach(function(n){if(n.indexOf("bitstream-")===0){caches.delete(n);}});});}'
            . 'document.cookie=' . wp_json_encode(self::CACHE_PURGE_COOKIE . '=; path=' . $cookie_path . '; max-age=0; SameSite=Lax') . ';'
            . 'document.cookie=' . wp_json_encode(self::CACHE_OWNER_COOKIE . '=; path=' . $cookie_path . '; max-age=0; SameSite=Lax') . ';'
            . '})();');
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
     * Paths the service worker may control, best first: the feed page and everything below it (with
     * the feed on the front page: the whole site), then BitStream's own addresses, used when another
     * plugin's worker already has the first.
     *
     * @return string[]
     */
    public static function service_worker_scopes() {
        $scopes = [];
        foreach ([BitStream_Shortcodes::get_feed_page_url(), BitStream_Addresses::url()] as $url) {
            $scopes[] = wp_parse_url($url, PHP_URL_PATH) ?: '/';
        }
        return array_values(array_unique($scopes));
    }

    /**
     * Add rewrite rules for Service Worker file
     */
    public function add_service_worker_rewrite() {
        add_rewrite_rule('^sw\.js$', 'index.php?bitstream_sw=main', 'top');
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
        if (!$sw_type) {
            return;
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
            
            // Fetch VAPID public key
            $keys = BitStream_Push_Notifications::get_vapid_keys();
            $public_key = isset($keys['public_key']) ? $keys['public_key'] : '';
            
            // Output service worker config block
            echo "// BitStream PWA Config\n";
            echo "const BITSTREAM_AJAX_URL = '" . esc_js(admin_url('admin-ajax.php')) . "';\n";
            echo "const BITSTREAM_VAPID_PUBLIC_KEY = '" . esc_js($public_key) . "';\n";
            $feed_url = BitStream_Shortcodes::get_feed_page_url();
            echo "const BITSTREAM_SITE_URL = '" . esc_js($feed_url) . "';\n";
            echo "const BITSTREAM_NEW_BIT_URL = '" . esc_js(BitStream_Addresses::url('new-bit')) . "';\n";
            echo "const BITSTREAM_INCLUDES_URL = '" . esc_js(includes_url()) . "';\n";
            echo "const BITSTREAM_PLUGIN_URL = '" . esc_js(BITSTREAM_PLUGIN_URL) . "';\n";
            echo "const BITSTREAM_CACHE_VERSION = '" . esc_js(self::service_worker_version()) . "';\n";
            $brand = self::branding();
            echo "const BITSTREAM_BRAND_NAME = " . wp_json_encode($brand['name']) . ";\n";
            echo "const BITSTREAM_BRAND_LOGO = " . wp_json_encode($brand['logo_192']) . ";\n\n";
            
            // The worker itself is a plugin file, loaded with the constants above in place.
            echo 'importScripts(' . wp_json_encode(add_query_arg('v', self::service_worker_version(), BITSTREAM_PLUGIN_URL . 'sw.js')) . ");\n";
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

        // Every address depends on the site: manifest.json only names the endpoints.
        // The scope covers the entire site, to open any deep link (e.g. single posts) in the app.
        $manifest_data['scope'] = BitStream_Addresses::path(home_url('/'));
        $manifest_data['start_url'] = BitStream_Addresses::path(BitStream_Shortcodes::get_feed_page_url(['pwa' => '1']));

        if (isset($manifest_data['share_target'])) {
            $manifest_data['share_target']['action'] = BitStream_Addresses::path(BitStream_Addresses::url('new-bit'));
        }

        // Shortcuts
        if (isset($manifest_data['shortcuts']) && is_array($manifest_data['shortcuts'])) {
            foreach ($manifest_data['shortcuts'] as &$shortcut) {
                if (isset($shortcut['url'])) {
                    $shortcut['url'] = BitStream_Addresses::path(BitStream_Addresses::url($shortcut['url']));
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
}
