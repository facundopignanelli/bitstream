<?php
/**
 * Plugin Name: BitStream
 * Description: A lightweight microblogging platform for WordPress with PWA support, masonry layout, and social sharing.
 * Version: 4.0.0
 * Author: Facundo Pignanelli
 * Text Domain: bitstream
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('BITSTREAM_VERSION', '4.0.0');
define('BITSTREAM_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('BITSTREAM_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Bundled third-party library info (version, CDN asset base, …) from the generated
 * includes/vendor-manifest.php. Source of truth: tools/vendor/vendor.json + tools/vendor/sync.mjs.
 */
function bitstream_vendor($library, $key = 'version')
{
    static $manifest = null;
    if ($manifest === null) {
        $manifest = require BITSTREAM_PLUGIN_PATH . 'includes/vendor-manifest.php';
    }
    return isset($manifest[$library][$key]) ? $manifest[$library][$key] : '';
}

/**
 * Public URL of a bundled vendor file, versioned with the library's release for cache busting.
 */
function bitstream_vendor_url($library, $file)
{
    return add_query_arg('ver', bitstream_vendor($library), BITSTREAM_PLUGIN_URL . 'assets/vendor/' . $library . '/' . ltrim($file, '/'));
}

/**
 * Version string for a plugin asset: the plugin version plus the file's modification time, so
 * browsers fetch a file again whenever it changes.
 */
function bitstream_asset_version($relative_path)
{
    return BITSTREAM_VERSION . '.' . (int) @filemtime(BITSTREAM_PLUGIN_PATH . $relative_path);
}

/**
 * Lower case, for comparing hashtags and moods. The mbstring extension is optional in WordPress,
 * which replaces mb_substr() and mb_strlen() when it is missing but not mb_strtolower().
 */
function bitstream_lower($text)
{
    return function_exists('mb_strtolower') ? mb_strtolower((string) $text, 'UTF-8') : strtolower((string) $text);
}

/**
 * A BitStream component created at start-up (e.g. 'content_display', 'pwa_manager'), or null.
 * Use it instead of `new`: each component's constructor registers its hooks.
 */
function bitstream_component($name)
{
    $plugin = BitStream_Plugin::get_instance();
    return $plugin ? $plugin->get_component($name) : null;
}

/**
 * Main BitStream Plugin Class
 */
class BitStream_Plugin
{
    /**
     * The main stylesheet's files (assets/css/bitstream/<part>.css), in cascade order.
     * tools/build/assets.mjs bundles it (keep it a one-line list).
     */
    const STYLE_PARTS = ['base', 'composer', 'modals', 'mobile-nav', 'card-actions', 'narrow-layout', 'appearance', 'settings', 'rebit-mappings', 'settings-common', 'cropper', 'mobile-composer', 'gallery-lightbox', 'share-image', 'moods', 'card-text', 'emoji-picker', 'cards', 'toasts'];

    /** STYLE_PARTS only people who can write bits need (composer, settings, ReBit mappings). */
    const WRITER_STYLE_PARTS = ['composer', 'settings', 'rebit-mappings', 'settings-common', 'mobile-composer', 'moods', 'emoji-picker'];

    /**
     * Scripts, in load order. Everyone gets READER_SCRIPTS (the last one, bitstream.js, is the
     * `bitstream-js` handle); people who can write bits also get WRITER_SCRIPTS, administrators
     * ADMIN_SCRIPTS. Handles: see script_handle() (e.g. bitstream-timeline, bitstream-composer-edit).
     * tools/build/assets.mjs bundles each list (keep them one-line lists).
     */
    const READER_SCRIPTS = ['assets/js/bitstream-ajax.js', 'assets/js/bitstream-helpers.js', 'assets/js/bitstream-emoji.js', 'assets/js/bitstream-notify.js', 'assets/js/bitstream-service-worker.js', 'assets/js/bitstream-embeds.js', 'assets/js/bitstream-lightbox.js', 'assets/js/timeline/timeline-share.js', 'assets/js/timeline/timeline-media.js', 'assets/js/timeline/timeline-push.js', 'assets/js/timeline/timeline-nav.js', 'assets/js/bitstream-timeline.js', 'assets/js/bitstream-layout.js', 'assets/js/bitstream-appearance.js', 'assets/js/bitstream.js'];
    const WRITER_SCRIPTS = ['assets/js/bitstream-cropper.js', 'assets/js/bitstream-uploader.js', 'assets/js/bitstream-editor.js', 'assets/js/composer/composer-edit.js', 'assets/js/composer/composer-emoji-picker.js', 'assets/js/composer/composer-moods.js', 'assets/js/composer/composer-link.js', 'assets/js/composer/composer-media.js', 'assets/js/composer/composer-lists.js', 'assets/js/composer/composer-share.js', 'assets/js/composer/composer-submit.js', 'assets/js/bitstream-composer.js'];
    const ADMIN_SCRIPTS = ['assets/js/settings/settings-icon-picker.js', 'assets/js/settings/settings-mapping-list.js', 'assets/js/bitstream-settings.js', 'assets/js/bitstream-colors-settings.js'];

    /** Minified bundles made by tools/build/assets.mjs (only in the release zip). */
    const BUILD_DIR = 'assets/build/';

    private $components = [];
    private static $instance = null;

    public static function get_instance()
    {
        return self::$instance;
    }

    public function __construct()
    {
        self::$instance = $this;
        add_action('wp_enqueue_scripts', [$this, 'register_global_assets'], 5);
        add_action('admin_enqueue_scripts', [$this, 'register_global_assets'], 5);
        // bitstream-js is a footer script; the head hooks cover a theme that prints it early.
        foreach (['wp_print_scripts', 'wp_print_footer_scripts', 'admin_print_scripts', 'admin_print_footer_scripts'] as $hook) {
            add_action($hook, [$this, 'enqueue_role_scripts'], 1);
        }
        if (did_action('plugins_loaded')) {
            $this->init();
        } else {
            add_action('plugins_loaded', [$this, 'init']);
        }
    }

    /**
     * Register BitStream's styles and scripts (enqueue `bitstream-css` and `bitstream-js`).
     *
     * Visitors get the reading parts only; writers and administrators also get theirs (see
     * is_writer() and enqueue_role_scripts()). The release zip contains minified bundles of each
     * list (assets/build/, made by tools/build/assets.mjs), used unless SCRIPT_DEBUG is on; a
     * development copy has no bundles and loads the source files.
     */
    public function register_global_assets()
    {
        // Font Awesome: the site's own (official Font Awesome plugin, incl. Pro/Kits) when available, else the bundled copy.
        // Prefixed handle avoids clashing with themes/plugins registering 'font-awesome'. See includes/class-font-awesome.php.
        BitStream_Font_Awesome::register_style();

        $writer = self::is_writer();
        $bundles = self::use_bundles();

        // The social embed card styles, and the main stylesheet (with Font Awesome and the embed styles).
        // Enqueue it by handle: `bitstream-css` loads the files of assets/css/bitstream/ in cascade order.
        if ($bundles) {
            self::register_bundle_style('bitstream-embeds', 'bitstream-embeds.min.css', []);
            self::register_bundle_style('bitstream-css', $writer ? 'bitstream.min.css' : 'bitstream-reader.min.css', ['bitstream-font-awesome', 'bitstream-embeds']);
        } else {
            wp_register_style('bitstream-embeds', BITSTREAM_PLUGIN_URL . 'assets/css/bitstream-embeds.css', [], bitstream_asset_version('assets/css/bitstream-embeds.css'));
            $style_parts = [];
            foreach (self::STYLE_PARTS as $part) {
                if (!$writer && in_array($part, self::WRITER_STYLE_PARTS, true)) {
                    continue;
                }
                $file = 'assets/css/bitstream/' . $part . '.css';
                wp_register_style('bitstream-css-' . $part, BITSTREAM_PLUGIN_URL . $file, [], bitstream_asset_version($file));
                $style_parts[] = 'bitstream-css-' . $part;
            }
            wp_register_style('bitstream-css', false, array_merge(['bitstream-font-awesome', 'bitstream-embeds'], $style_parts), BITSTREAM_VERSION);
        }
        // The emoji font. Here rather than in a CSS file, for its versioned address.
        wp_add_inline_style('bitstream-css', self::emoji_font_css());

        // Scripts: `bitstream-js` (bitstream.js, after the other reading scripts), then
        // `bitstream-writer` and `bitstream-admin` (enqueued with it by enqueue_role_scripts()).
        if ($bundles) {
            self::register_bundle_script('bitstream-js', 'bitstream-reader.min.js', []);
            self::register_bundle_script('bitstream-writer', 'bitstream-writer.min.js', ['bitstream-js']);
            self::register_bundle_script('bitstream-admin', 'bitstream-admin.min.js', ['bitstream-js', 'bitstream-writer']);
        } else {
            $last = self::register_script_chain(self::READER_SCRIPTS, []);
            $last = self::register_script_chain(self::WRITER_SCRIPTS, [$last]);
            wp_register_script('bitstream-writer', false, [$last], BITSTREAM_VERSION, true);
            $last = self::register_script_chain(self::ADMIN_SCRIPTS, ['bitstream-writer']);
            wp_register_script('bitstream-admin', false, [$last], BITSTREAM_VERSION, true);
        }
    }

    /**
     * The bundled Twemoji font under two names: "BitStream Twemoji" for `.bitstream-emoji`
     * (card-text.css), and "BitStream Twemoji Text" for text that is being typed (bitstream-editor.js),
     * limited to emoji so that digits, "#", "*" and symbols such as "©" keep the theme's font.
     * The second must be `swap`: with `block`, browsers hide all of the text while the font loads.
     */
    private static function emoji_font_css()
    {
        $src = 'src:url("' . esc_url_raw(bitstream_vendor_url('twemoji', 'twemoji.woff2')) . '") format("woff2")';
        $emoji = 'U+200D,U+203C,U+2049,U+20E3,U+2139,U+2194-21AA,U+231A-23FF,U+24C2,U+25AA-25FE,U+2600-265E,U+2660-27BF,U+2934-2935,U+2B05-2B55,U+3030,U+303D,U+3297,U+3299,U+FE0F,U+1F000-1FAFF,U+E0020-E007F';
        return '@font-face{font-family:"BitStream Twemoji";' . $src . ';font-display:block}'
            . '@font-face{font-family:"BitStream Twemoji Text";' . $src . ';font-display:swap;unicode-range:' . $emoji . '}';
    }

    /**
     * Whether the current user can write bits (and so needs the composer's styles and scripts).
     * Filter `bitstream_load_writer_assets` to change it.
     */
    public static function is_writer()
    {
        return (bool) apply_filters('bitstream_load_writer_assets', is_user_logged_in() && current_user_can('edit_posts'));
    }

    /** Whether to load the minified bundles (present in the release zip, off with SCRIPT_DEBUG). */
    public static function use_bundles()
    {
        $use = !(defined('SCRIPT_DEBUG') && SCRIPT_DEBUG) && file_exists(BITSTREAM_PLUGIN_PATH . self::BUILD_DIR . 'bitstream-reader.min.js');
        return (bool) apply_filters('bitstream_use_asset_bundles', $use);
    }

    private static function register_bundle_style($handle, $file, $deps)
    {
        wp_register_style($handle, BITSTREAM_PLUGIN_URL . self::BUILD_DIR . $file, $deps, bitstream_asset_version(self::BUILD_DIR . $file));
    }

    private static function register_bundle_script($handle, $file, $deps)
    {
        wp_register_script($handle, BITSTREAM_PLUGIN_URL . self::BUILD_DIR . $file, $deps, bitstream_asset_version(self::BUILD_DIR . $file), true);
    }

    /**
     * Handle of a source script: bitstream.js is `bitstream-js`; others are their file name,
     * prefixed with "bitstream-" when it is not already (composer-edit.js → bitstream-composer-edit).
     */
    public static function script_handle($file)
    {
        $name = basename($file, '.js');
        if ($name === 'bitstream') {
            return 'bitstream-js';
        }
        return strpos($name, 'bitstream-') === 0 ? $name : 'bitstream-' . $name;
    }

    /**
     * Register source scripts so each loads after the one before it. Returns the last handle.
     */
    private static function register_script_chain(array $files, array $deps)
    {
        $handle = '';
        foreach ($files as $file) {
            $handle = self::script_handle($file);
            wp_register_script($handle, BITSTREAM_PLUGIN_URL . $file, $deps, bitstream_asset_version($file), true);
            $deps = [$handle];
        }
        return $handle;
    }

    /**
     * Just before scripts print, when `bitstream-js` is on the page: give it its data
     * (`bitstream_ajax`; building it creates nonces and reads settings, which other pages don't
     * need) and add the writer and administrator scripts for the people who use them.
     */
    public function enqueue_role_scripts()
    {
        if (!wp_script_is('bitstream-js', 'enqueued')) {
            return;
        }
        if (!wp_scripts()->get_data('bitstream-js', 'data')) {
            wp_localize_script('bitstream-js', 'bitstream_ajax', BitStream_Client_Data::get_localized_data());
        }
        if (self::is_writer()) {
            wp_enqueue_script('bitstream-writer');
        }
        if (current_user_can('manage_options')) {
            wp_enqueue_script('bitstream-admin');
        }
    }

    /**
     * Initialize the plugin
     */
    public function init()
    {
        // Load includes
        $this->load_includes();

        // Initialize components
        $this->init_components();

        // Strip image metadata on upload
        add_filter('wp_generate_attachment_metadata', [$this, 'strip_image_metadata_on_upload'], 10, 2);

        // Ensure video MIME types are accepted for media uploads and PWA share target
        add_filter('upload_mimes', [$this, 'filter_upload_mimes']);
    }

    /**
     * Load required files
     */
    private function load_includes()
    {
        // Core functionality classes
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-files.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-redirect.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-rate-limit.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-bit.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-link-data.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-feed-query.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-feed-sidebar.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-addresses.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-post-type.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-client-data.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-media.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-bit-media.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-share-images.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-uninstaller.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-activitypub.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-likes.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-moods.php';
        // AJAX endpoints, one class per area.
        foreach (['composer', 'media', 'feed', 'link-preview', 'rebit-mappings', 'session'] as $endpoint) {
            require_once BITSTREAM_PLUGIN_PATH . 'includes/ajax/class-' . $endpoint . '-ajax.php';
        }
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-shortcodes.php';
        foreach (['composer-form', 'settings-page', 'feed-widgets', 'feed-mobile'] as $view) {
            require_once BITSTREAM_PLUGIN_PATH . 'includes/shortcodes/class-' . $view . '.php';
        }
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-settings-actions.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-og-fetcher.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-error-logger.php';

        // New modular classes
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-admin-interface.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-block-editor.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-pwa-manager.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/pwa/class-share-target.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/pwa/class-push-notifications.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-push-crypto.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-rss-feeds.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-content-display.php';
        foreach (['hashtags', 'comments', 'single-bit'] as $display_part) {
            require_once BITSTREAM_PLUGIN_PATH . 'includes/display/class-' . $display_part . '.php';
        }
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-rebit-mappings.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-rebit-mappings-page.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-font-awesome.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-colors.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/class-theme-compat.php';

        // Social embeds (rebit cards): facade, providers, renderer, public bit API.
        require_once BITSTREAM_PLUGIN_PATH . 'includes/embeds/class-embeds.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/embeds/class-embed-renderer.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/embeds/class-bitstream-api.php';
        require_once BITSTREAM_PLUGIN_PATH . 'includes/embeds/providers/class-embed-provider.php';
        foreach (['bitstream', 'x', 'bluesky', 'mastodon', 'instagram', 'threads', 'tiktok', 'oembed', 'article'] as $provider) {
            require_once BITSTREAM_PLUGIN_PATH . 'includes/embeds/providers/class-provider-' . $provider . '.php';
        }
    }

    /**
     * Initialize all plugin components
     */
    private function init_components()
    {
        // Audio support removed: plugin will not add audio MIME types or bypass audio file checks.

        // Initialize core components
        $this->components['font_awesome'] = new BitStream_Font_Awesome();
        $this->components['colors'] = new BitStream_Colors();
        $this->components['theme_compat'] = new BitStream_Theme_Compat();
        $this->components['addresses'] = new BitStream_Addresses();
        $this->components['post_type'] = new BitStream_Post_Type();
        $this->components['bit_media'] = new BitStream_Bit_Media();
        $this->components['share_images'] = new BitStream_Share_Images();
        $this->components['likes'] = new BitStream_Likes();
        $this->components['moods'] = new BitStream_Moods();
        $this->components['composer_ajax'] = new BitStream_Composer_Ajax();
        $this->components['media_ajax'] = new BitStream_Media_Ajax();
        $this->components['feed_ajax'] = new BitStream_Feed_Ajax();
        $this->components['link_preview_ajax'] = new BitStream_Link_Preview_Ajax();
        $this->components['rebit_mappings_ajax'] = new BitStream_Rebit_Mappings_Ajax();
        $this->components['session_ajax'] = new BitStream_Session_Ajax();
        $this->components['shortcodes'] = new BitStream_Shortcodes();
        $this->components['composer_form'] = new BitStream_Composer_Form();
        $this->components['settings_page'] = new BitStream_Settings_Page();
        $this->components['settings_actions'] = new BitStream_Settings_Actions();
        $this->components['og_fetcher'] = new BitStream_OG_Fetcher();
        $this->components['error_logger'] = new BitStream_Error_Logger();

        // Initialize new modular components
        $this->components['admin_interface'] = new BitStream_Admin_Interface();
        $this->components['block_editor'] = new BitStream_Block_Editor();
        $this->components['pwa_manager'] = new BitStream_PWA_Manager();
        $this->components['share_target'] = new BitStream_Share_Target();
        $this->components['push_notifications'] = new BitStream_Push_Notifications();
        $this->components['rss_feeds'] = new BitStream_RSS_Feeds();
        $this->components['content_display'] = new BitStream_Content_Display();
        $this->components['hashtags'] = new BitStream_Hashtags();
        $this->components['comments'] = new BitStream_Comments();
        $this->components['single_bit'] = new BitStream_Single_Bit();
        $this->components['embeds'] = new BitStream_Embeds();
        $this->components['bit_api'] = new BitStream_Bit_API();
        $this->components['activitypub'] = new BitStream_ActivityPub();

    // ReBit mappings is a utility class, no need to instantiate
    }

    /**
     * Get a component instance
     */
    public function get_component($component_name)
    {
        return isset($this->components[$component_name]) ? $this->components[$component_name] : null;
    }

    /**
     * Strip metadata from uploaded images and their generated sub-sizes.
     *
     * @param array $metadata Attachment metadata.
     * @param int   $attachment_id Attachment ID.
     * @return array
     */
    public function strip_image_metadata_on_upload($metadata, $attachment_id)
    {
        $mime_type = get_post_mime_type($attachment_id);
        if (empty($mime_type) || strpos($mime_type, 'image/') !== 0 || $mime_type === 'image/gif') {
            return $metadata;
        }

        /**
         * Whether to strip metadata (EXIF, GPS…) from this image. By default only images
         * uploaded through BitStream are processed; return true to strip every upload.
         *
         * @param bool $strip         Whether the upload came from BitStream.
         * @param int  $attachment_id Attachment ID.
         */
        if (!apply_filters('bitstream_strip_image_metadata', self::is_bitstream_upload($attachment_id), $attachment_id)) {
            return $metadata;
        }

        $file = get_attached_file($attachment_id);
        if ($file && file_exists($file)) {
            $this->strip_metadata_from_file($file);
        }

        // The untouched original kept by WordPress when it scales or rotates a large image.
        if ($file && !empty($metadata['original_image'])) {
            $original_file = path_join(dirname($file), wp_basename($metadata['original_image']));
            if (file_exists($original_file)) {
                $this->strip_metadata_from_file($original_file);
            }
        }

        // Process all sub-sizes
        if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            $dirname = dirname($file);
            foreach ($metadata['sizes'] as $size => $size_info) {
                if (!empty($size_info['file'])) {
                    $subsize_file = path_join($dirname, $size_info['file']);
                    if (file_exists($subsize_file)) {
                        $this->strip_metadata_from_file($subsize_file);
                    }
                }
            }
        }

        return $metadata;
    }

    /**
     * Whether the current upload request comes from BitStream (its AJAX actions, the PWA share
     * target, or the media modal on a BitStream page), or the attachment belongs to a bit.
     *
     * @param int $attachment_id Attachment ID (0 when not created yet).
     * @return bool
     */
    public static function is_bitstream_upload($attachment_id = 0)
    {
        foreach ((array) ($GLOBALS['wp_current_filter'] ?? []) as $hook) {
            if (strpos((string) $hook, 'wp_ajax_bitstream_') === 0) {
                return true;
            }
        }

        // Set on media-modal uploads from a BitStream page; the nonce is the one WordPress sends with them.
        if (!empty($_REQUEST['bitstream_upload']) && wp_verify_nonce(sanitize_key(wp_unslash($_REQUEST['_wpnonce'] ?? '')), 'media-form')) {
            return true;
        }

        if (did_action('bitstream_before_share_upload')) {
            return true;
        }

        if ($attachment_id) {
            $parent_id = wp_get_post_parent_id($attachment_id);
            if ($parent_id && get_post_type($parent_id) === 'bit') {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip metadata from a single image file.
     *
     * @param string $file_path Absolute path to the file.
     * @return bool True if successful, false otherwise.
     */
    public function strip_metadata_from_file($file_path)
    {
        if (empty($file_path) || !file_exists($file_path)) {
            return false;
        }

        // Try Imagick first if available
        if (class_exists('Imagick')) {
            try {
                $imagick = new Imagick($file_path);
                if ($imagick->getNumberImages() > 1) {
                    // Animated image: strip every frame and write them all back.
                    $imagick = $imagick->coalesceImages();
                    foreach ($imagick as $frame) {
                        $frame->stripImage();
                    }
                    $imagick = $imagick->deconstructImages();
                    $result = $imagick->writeImages($file_path, true);
                } else {
                    if (method_exists($imagick, 'autoOrient')) {
                        // Keep the photo upright once its Orientation tag is gone.
                        $imagick->autoOrient();
                    }
                    // The colour profile is not personal data, and without it wide-gamut photos
                    // (every recent phone) are shown with dull, wrong colours.
                    $profiles = $imagick->getImageProfiles('icc', true);
                    $imagick->stripImage();
                    if (!empty($profiles['icc'])) {
                        $imagick->profileImage('icc', $profiles['icc']);
                    }
                    $result = $imagick->writeImage($file_path);
                }
                $imagick->clear();
                $imagick->destroy();
                if ($result) {
                    return true;
                }
            } catch (Exception $e) {
                // If Imagick fails, we fall back to GD
                BitStream_Error_Logger::log('Imagick metadata stripping failed: ' . $e->getMessage());
            }
        }

        // GD Fallback
        if (function_exists('gd_info')) {
            $image = null;
            $mime_info = wp_check_filetype($file_path);
            $mime_type = $mime_info['type'];

            if ($mime_type === 'image/jpeg' || $mime_type === 'image/jpg') {
                if (function_exists('imagecreatefromjpeg') && function_exists('imagejpeg')) {
                    $image = @imagecreatefromjpeg($file_path);
                    if ($image) {
                        // GD does not support EXIF, so writing it back strips it
                        @imagejpeg($image, $file_path, 90);
                    }
                }
            } elseif ($mime_type === 'image/png') {
                if (function_exists('imagecreatefrompng') && function_exists('imagepng')) {
                    $image = @imagecreatefrompng($file_path);
                    if ($image) {
                        imagealphablending($image, false);
                        imagesavealpha($image, true);
                        @imagepng($image, $file_path);
                    }
                }
            } elseif ($mime_type === 'image/webp') {
                if (function_exists('imagecreatefromwebp') && function_exists('imagewebp')) {
                    $image = @imagecreatefromwebp($file_path);
                    if ($image) {
                        imagealphablending($image, false);
                        imagesavealpha($image, true);
                        @imagewebp($image, $file_path);
                    }
                }
            }

            if ($image) {
                @imagedestroy($image);
                return true;
            }
        }

        return false;
    }

    /**
     * Filter upload MIME types to ensure video formats are accepted.
     *
     * @param array $mimes Current allowed MIME types.
     * @return array
     */
    public function filter_upload_mimes($mimes)
    {
        // Only widen the allowed types for BitStream's own uploads, not site-wide.
        if (!self::is_bitstream_upload()) {
            return $mimes;
        }

        foreach (BitStream_Media::EXTRA_VIDEO_MIMES as $extensions => $mime) {
            foreach (explode('|', $extensions) as $ext) {
                if (!isset($mimes[$ext])) {
                    $mimes[$ext] = $mime;
                }
            }
        }
        return $mimes;
    }
}

/**
 * Custom walker callback for modern, semantic comment layout rendering on frontend posts.
 */
if (!function_exists('bitstream_comment_callback')) {
    function bitstream_comment_callback($comment, $args, $depth)
    {
        BitStream_Comments::comment_callback($comment, $args, $depth);
    }
}

/**
 * Render a bit card
 * 
 * @param int $post_id The post ID to render
 * @param bool $skip_content_filter Whether to skip the content filter to avoid infinite loops
 * @param array $options
 * @return string The rendered HTML
 */
if (!function_exists('bitstream_render_card')) {
    function bitstream_render_card($post_id, $skip_content_filter = false, $options = [])
    {
        return BitStream_Content_Display::render_card($post_id, $skip_content_filter, $options);
    }
}

// Initialize the plugin
new BitStream_Plugin();

// Plugin activation/deactivation hooks
register_activation_hook(__FILE__, 'bitstream_plugin_activate');
register_deactivation_hook(__FILE__, 'bitstream_plugin_deactivate');

/**
 * Plugin activation callback
 */
function bitstream_plugin_activate()
{
    // Register the post type and rewrite rules now ('init' has already run) so the flush keeps them.
    // The plugin object already exists: a second one would register every hook twice.
    foreach ([['addresses', 'follow_feed_page'], ['post_type', 'register_post_type'], ['pwa_manager', 'add_service_worker_rewrite'], ['addresses', 'add_rewrite_rules'], ['admin_interface', 'ensure_weekly_media_cleanup_scheduled']] as $step) {
        $component = bitstream_component($step[0]);
        if ($component) {
            $component->{$step[1]}();
        }
    }

    // Import default ReBit mappings if none exist (via centralized class)
    BitStream_ReBit_Mappings::import_default_mappings();

    // Flush rewrite rules to ensure permalinks work (including PWA shortcuts)
    flush_rewrite_rules();
}

/**
 * Plugin deactivation callback  
 */
function bitstream_plugin_deactivate()
{
    BitStream_Uninstaller::unschedule_events();

    // Flush rewrite rules on deactivation
    delete_option('rewrite_rules'); // rebuilt on the next page load, without BitStream's rules
}
