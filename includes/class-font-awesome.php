<?php
/**
 * Font Awesome provider selection.
 *
 * BitStream prefers the site's own Font Awesome when the official "Font Awesome" plugin
 * (https://wordpress.org/plugins/font-awesome/) is active and configured with a recent enough
 * version. That avoids loading two copies of Font Awesome, and lets sites with Font Awesome Pro
 * or a Kit use Pro styles and custom icons in BitStream (e.g. ReBit mapping icons).
 * Otherwise the bundled copy in assets/vendor/fontawesome/ is used.
 *
 * Developers can override the choice, e.g. for a theme that ships Font Awesome 6.5.2+:
 *   add_filter('bitstream_use_site_font_awesome', '__return_true');
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Font_Awesome
{
    /**
     * Oldest Font Awesome release that has every icon BitStream uses
     * (6.5.2 added fa-bluesky, used by the ReBit presets).
     */
    const MIN_VERSION = '6.5.2';

    /** Style handle BitStream stylesheets depend on. */
    const STYLE_HANDLE = 'bitstream-font-awesome';

    /** Transient prefix and lifetime for the site icon catalogue (bump SCHEMA when its shape changes). */
    const CATALOGUE_TRANSIENT = 'bitstream_fa_catalogue_';
    const CATALOGUE_TTL = 12 * HOUR_IN_SECONDS;
    const CATALOGUE_SCHEMA = 2;

    /** Display order of Font Awesome families and styles in the icon picker. */
    const FAMILY_ORDER = ['classic', 'duotone', 'sharp', 'sharp-duotone'];
    const STYLE_ORDER = ['brands', 'solid', 'regular', 'light', 'thin', 'semibold'];

    /** @var array|null|false Cached official-plugin info; false = not computed yet. */
    private static $site_info = false;

    public function __construct()
    {
        // Declare our requirements to the official plugin, so it can warn the site admin
        // when its configured Font Awesome version is too old for BitStream.
        add_action('font_awesome_preferences', [__CLASS__, 'register_requirements']);

        // Icon picker catalogue built from the site's Font Awesome (version, Pro styles, Kit icons).
        add_action('wp_ajax_bitstream_fa_icon_catalogue', [__CLASS__, 'ajax_icon_catalogue']);

        // Explain how to avoid two copies when the official plugin is configured too old for BitStream.
        add_action('admin_notices', [__CLASS__, 'render_outdated_notice']);
    }

    /**
     * Registers BitStream as a client of the official Font Awesome plugin.
     */
    public static function register_requirements()
    {
        if (!function_exists('FortAwesome\\fa')) {
            return;
        }
        try {
            \FortAwesome\fa()->register([
                'name'    => 'BitStream',
                'version' => [[self::MIN_VERSION, '>=']],
            ]);
        } catch (\Throwable $e) {
            // Never let a Font Awesome plugin error break BitStream.
        }
    }

    /**
     * Configuration of the official Font Awesome plugin, or null when it is not active/configured.
     *
     * @return array|null { version: string, pro: bool, technology: 'webfont'|'svg', kit: bool }
     */
    public static function site_info()
    {
        if (self::$site_info !== false) {
            return self::$site_info;
        }
        self::$site_info = null;
        if (!function_exists('FortAwesome\\fa')) {
            return null;
        }
        try {
            $fa = \FortAwesome\fa();
            $version = $fa->version();
            if ($version) {
                self::$site_info = [
                    'version'    => (string) $version,
                    'pro'        => (bool) $fa->pro(),
                    'technology' => (string) $fa->technology(),
                    'kit'        => (bool) $fa->kit_token(),
                ];
            }
        } catch (\Throwable $e) {
            self::$site_info = null;
        }
        return self::$site_info;
    }

    /**
     * Whether a Font Awesome version string meets MIN_VERSION.
     * Accepts concrete versions ("6.7.2") and kit ranges ("6.x", "7.x"). The deprecated
     * kit value "latest" means 5.x, which is too old.
     */
    public static function version_satisfies($version)
    {
        $version = trim((string) $version);
        if (preg_match('/^(\d+)\.x$/i', $version, $m)) {
            // "N.x" = latest N release: fine if N is above the minimum's major, or equal to it
            // (the latest release of the minimum's major is always >= the minimum).
            return (int) $m[1] >= (int) self::MIN_VERSION;
        }
        if (!preg_match('/^\d+\.\d+(?:\.\d+)?/', $version, $m)) {
            return false;
        }
        return version_compare($m[0], self::MIN_VERSION, '>=');
    }

    /**
     * Whether BitStream should rely on the site's Font Awesome instead of its bundled copy.
     */
    public static function use_site()
    {
        $info = self::site_info();
        $use = $info !== null && self::version_satisfies($info['version']);

        /**
         * Filters whether BitStream uses the site's Font Awesome instead of its bundled copy.
         *
         * @param bool       $use  True when the official Font Awesome plugin is active with version >= MIN_VERSION.
         * @param array|null $info Official plugin configuration (see site_info()), or null.
         */
        return (bool) apply_filters('bitstream_use_site_font_awesome', $use, $info);
    }

    /**
     * Registers the `bitstream-font-awesome` style: the bundled stylesheet, or — when the site
     * provides Font Awesome — an empty alias so dependent styles still resolve.
     */
    public static function register_style()
    {
        if (self::use_site()) {
            wp_register_style(self::STYLE_HANDLE, false, [], BITSTREAM_VERSION);
            return;
        }
        wp_register_style(
            self::STYLE_HANDLE,
            BITSTREAM_PLUGIN_URL . 'assets/vendor/fontawesome/css/all.min.css',
            [],
            bitstream_vendor('fontawesome')
        );
    }

    /**
     * Font Awesome details for front-end scripts (icon picker filtering, Pro hints).
     */
    public static function client_data()
    {
        if (self::use_site()) {
            $info = self::site_info();
            return [
                'source'  => 'site',
                'version' => $info ? $info['version'] : '',
                'pro'     => $info ? $info['pro'] : false,
                'kit'     => $info ? $info['kit'] : false,
            ];
        }
        return [
            'source'  => 'bundled',
            'version' => bitstream_vendor('fontawesome'),
            'pro'     => false,
            'kit'     => false,
        ];
    }

    /**
     * CSS class prefix for a Font Awesome family/style pair, e.g. classic/solid → "fa-solid",
     * classic/brands → "fa-brands", duotone/solid → "fa-duotone", sharp/light → "fa-sharp fa-light".
     */
    public static function style_prefix($family, $style)
    {
        if ($family === 'classic') {
            return 'fa-' . $style;
        }
        if ($family === 'duotone' && $style === 'solid') {
            return 'fa-duotone';
        }
        return 'fa-' . $family . ' fa-' . $style;
    }

    /** Human label for a family/style pair, e.g. "Solid", "Duotone Light", "Sharp Thin". */
    public static function style_label($family, $style)
    {
        $style_label = ucfirst($style);
        if ($family === 'classic') {
            return $style_label;
        }
        return ucwords(str_replace('-', ' ', $family)) . ' ' . $style_label;
    }

    /**
     * Icon catalogue for the site's own Font Awesome, built with the official plugin's public
     * FortAwesome\fa()->query() GraphQL API and cached:
     *   [ source, version, pro, styles: [[key, label, prefix]...], icons: [[name, [styleIndex...]]...], kit: [name...] ]
     * Covers the exact configured release, every style the site's license allows (Free or Pro) and
     * custom icons uploaded to a Kit.
     *
     * @param bool $refresh Bypass the cache.
     * @return array|WP_Error
     */
    public static function site_catalogue($refresh = false)
    {
        $info = self::site_info();
        if (!$info || !function_exists('FortAwesome\\fa')) {
            return new WP_Error('bitstream_fa_no_site', 'The official Font Awesome plugin is not active.');
        }

        try {
            $kit_token = (string) \FortAwesome\fa()->kit_token();
        } catch (\Throwable $e) {
            $kit_token = '';
        }

        $cache_key = self::CATALOGUE_TRANSIENT . md5(implode('|', [$info['version'], (int) $info['pro'], $kit_token, self::CATALOGUE_SCHEMA]));
        if (!$refresh) {
            $cached = get_transient($cache_key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        try {
            $raw = \FortAwesome\fa()->query([
                'query'     => 'query BitStreamIcons($version: String!) { release(version: $version) { version icons { id familyStylesByLicense { free { family style } pro { family style } } } } }',
                'variables' => ['version' => $info['version']],
            ]);
        } catch (\Throwable $e) {
            return new WP_Error('bitstream_fa_query_failed', $e->getMessage());
        }

        $data = json_decode((string) $raw, true);
        $release = isset($data['data']['release']) ? $data['data']['release'] : null;
        if (!$release || empty($release['icons']) || !is_array($release['icons'])) {
            return new WP_Error('bitstream_fa_bad_response', 'Font Awesome API returned no icons.');
        }

        // Custom icons uploaded to the configured Kit (requires the plugin's API token).
        $kit = [];
        if ($kit_token !== '') {
            try {
                $kit_raw = \FortAwesome\fa()->query([
                    'query'     => 'query BitStreamKitIcons($token: String!) { me { kit(token: $token) { iconUploads { name } } } }',
                    'variables' => ['token' => $kit_token],
                ]);
                $kit_data = json_decode((string) $kit_raw, true);
                foreach ((array) ($kit_data['data']['me']['kit']['iconUploads'] ?? []) as $upload) {
                    if (!empty($upload['name'])) {
                        $kit[] = (string) $upload['name'];
                    }
                }
                sort($kit);
            } catch (\Throwable $e) {
                // Kit icons are optional; the release catalogue is still useful without them.
            }
        }

        $catalogue = self::build_catalogue($release, (bool) $info['pro'], $kit);
        $catalogue['version'] = (string) ($release['version'] ?? $info['version']);
        set_transient($cache_key, $catalogue, self::CATALOGUE_TTL);
        return $catalogue;
    }

    /**
     * Builds the compact picker catalogue from a Font Awesome GraphQL `release` result.
     *
     * @param array $release ['version' => string, 'icons' => [['id', 'familyStylesByLicense' => ['free' => [...], 'pro' => [...]]]...]]
     * @param bool  $pro     Use the Pro styles (otherwise Free).
     * @param array $kit     Custom Kit icon names.
     * @return array
     */
    public static function build_catalogue(array $release, $pro, array $kit = [])
    {
        $license = $pro ? 'pro' : 'free';

        // Collect and order the family/style pairs available to this site.
        $pairs = [];
        foreach ($release['icons'] as $icon) {
            foreach ((array) ($icon['familyStylesByLicense'][$license] ?? []) as $fs) {
                if (!empty($fs['family']) && !empty($fs['style'])) {
                    $pairs[$fs['family'] . '/' . $fs['style']] = [$fs['family'], $fs['style']];
                }
            }
        }
        $rank = function ($list, $value) {
            $i = array_search($value, $list, true);
            return $i === false ? 99 : $i;
        };
        uasort($pairs, function ($a, $b) use ($rank) {
            return [$rank(self::FAMILY_ORDER, $a[0]), $a[0], $rank(self::STYLE_ORDER, $a[1]), $a[1]]
                <=> [$rank(self::FAMILY_ORDER, $b[0]), $b[0], $rank(self::STYLE_ORDER, $b[1]), $b[1]];
        });

        $styles = [];
        $index = [];
        foreach ($pairs as $key => $pair) {
            $index[$key] = count($styles);
            $styles[] = [$key, self::style_label($pair[0], $pair[1]), self::style_prefix($pair[0], $pair[1])];
        }

        $icons = [];
        foreach ($release['icons'] as $icon) {
            $mask = [];
            foreach ((array) ($icon['familyStylesByLicense'][$license] ?? []) as $fs) {
                $key = ($fs['family'] ?? '') . '/' . ($fs['style'] ?? '');
                if (isset($index[$key])) {
                    $mask[] = $index[$key];
                }
            }
            if ($mask && !empty($icon['id'])) {
                sort($mask);
                $icons[] = [(string) $icon['id'], $mask];
            }
        }
        usort($icons, function ($a, $b) {
            return strcmp($a[0], $b[0]);
        });

        return [
            'source'  => 'site',
            'version' => (string) ($release['version'] ?? ''),
            'pro'     => (bool) $pro,
            'styles'  => $styles,
            'icons'   => $icons,
            'kit'     => array_values($kit),
        ];
    }

    /**
     * AJAX: icon catalogue for the ReBit icon picker. Errors make the picker fall back to the
     * bundled free catalogue (assets/vendor/fontawesome/icons.json).
     */
    public static function ajax_icon_catalogue()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'bitstream')], 403);
        }
        if (!self::use_site()) {
            wp_send_json_error(['message' => 'bundled'], 404);
        }
        $catalogue = self::site_catalogue(!empty($_POST['refresh']));
        if (is_wp_error($catalogue)) {
            wp_send_json_error(['message' => $catalogue->get_error_message()], 502);
        }
        wp_send_json_success($catalogue);
    }

    /**
     * Message for sites whose official Font Awesome plugin is configured below MIN_VERSION
     * (BitStream then loads its bundled copy too), or null when there is nothing to report.
     */
    public static function outdated_notice_message()
    {
        $info = self::site_info();
        if (!$info || self::version_satisfies($info['version']) || self::use_site()) {
            return null;
        }
        $configured = strtolower($info['version']) === 'latest' ? 'latest (Font Awesome 5)' : $info['version'];
        return sprintf(
            /* translators: 1: configured Font Awesome version, 2: minimum version */
            __('BitStream needs Font Awesome %2$s or newer, but the Font Awesome plugin is set to load %1$s, so BitStream is loading its own copy as well. Choose version %2$s or newer (or a Kit on 6.x/7.x) in the Font Awesome settings so only one copy loads and your Pro or Kit icons work in BitStream.', 'bitstream'),
            $configured,
            self::MIN_VERSION
        );
    }

    /**
     * Admin notice (Plugins screen, Font Awesome settings, BitStream screens; administrators only).
     */
    public static function render_outdated_notice()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id = $screen ? (string) $screen->id : '';
        $relevant = $id === 'plugins' || strpos($id, 'font-awesome') !== false || strpos($id, 'bitstream') !== false
            || ($screen && isset($screen->post_type) && $screen->post_type === 'bit');
        if (!$relevant) {
            return;
        }
        $message = self::outdated_notice_message();
        if (!$message) {
            return;
        }
        printf(
            '<div class="notice notice-warning is-dismissible"><p><strong>BitStream:</strong> %s <a href="%s">%s</a></p></div>',
            esc_html($message),
            esc_url(admin_url('admin.php?page=font-awesome')),
            esc_html__('Open Font Awesome settings', 'bitstream')
        );
    }
}
