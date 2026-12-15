<?php
/**
 * BitStream colours: resolves the accent colour from the active theme's colour palette
 * (theme.json / Global Styles / editor-color-palette) with a settings-defined fallback, builds the
 * dark palette (from the theme's own base/contrast colours when the theme is dark), and prints both
 * as CSS custom properties consumed by assets/css/bitstream-colors.css.
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Colors
{
    const DEFAULT_ACCENT = '#2c6e49';
    const DEFAULT_ACCENT_ON_DARK = '#4ade80';

    /** '' = automatic (theme palette, falling back to the custom colour), 'custom', or a palette slug. */
    const OPTION_SOURCE = 'bitstream_accent_source';
    /** Hex colour used when the source is 'custom' or the theme has no usable accent. */
    const OPTION_COLOR = 'bitstream_accent_color';
    /** Appearance: 'theme' (match the theme), 'device' (follow the visitor's OS setting), 'light' or 'dark'. */
    const OPTION_SCHEME = 'bitstream_color_scheme';
    const SCHEMES = ['theme', 'device', 'light', 'dark'];

    /** Palette slugs used to find the theme's page background and text colours. */
    const BASE_SLUGS = ['base', 'background', 'base-1', 'bg'];
    const CONTRAST_SLUGS = ['contrast', 'foreground', 'text', 'contrast-1'];

    /** Default dark palette anchors (used when the theme itself is not dark). */
    const DARK_BASE = '#0f172a';
    const DARK_CONTRAST = '#f1f5f9';

    /** Theme classes that switch BitStream to dark when the scheme is 'theme' or 'device'. */
    const DARK_CLASS_SELECTORS = 'body.dark-mode,.dark-theme,.is-dark-theme';

    /** Pages that show BitStream (feed, single bit, settings): their background follows an explicit Appearance. */
    const PAGE_SELECTORS = 'body:has(.bitstream-feed-layout),body.bitstream-single-bit,body:has(.bitstream-settings)';

    /** Palette slugs tried, in order, when the source is automatic. */
    const AUTO_SLUGS = ['accent-1', 'accent', 'primary', 'brand'];

    const STYLE_HANDLE = 'bitstream-colors';

    private static $resolved = null;

    /** True once the accent settings were saved during this request (for the settings notice). */
    public static $just_saved = false;

    public function __construct()
    {
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_style'], 6);
        add_action('admin_enqueue_scripts', [__CLASS__, 'register_style'], 6);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'register_style'], 6);
        // Wherever the main/embed stylesheets load, load the colour tokens before them.
        add_action('wp_print_styles', [__CLASS__, 'attach_to_styles'], 1);
        add_action('admin_print_styles', [__CLASS__, 'attach_to_styles'], 1);
        add_action('wp_print_footer_scripts', [__CLASS__, 'attach_to_styles'], 1);
        // Save before any output so the page rendered after saving already uses the new accent.
        add_action('init', [__CLASS__, 'maybe_save_settings']);
    }

    public static function maybe_save_settings()
    {
        if (!isset($_POST['bitstream_save_accent']) || !current_user_can('manage_options')) {
            return;
        }
        if (!isset($_POST['bitstream_accent_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bitstream_accent_nonce'])), 'bitstream_accent_save')) {
            return;
        }
        self::save_from_request(
            wp_unslash($_POST['bitstream_accent_source'] ?? ''),
            wp_unslash($_POST['bitstream_accent_color'] ?? ''),
            wp_unslash($_POST['bitstream_color_scheme'] ?? 'theme')
        );
        self::$just_saved = true;
    }

    public static function register_style()
    {
        if (wp_style_is(self::STYLE_HANDLE, 'registered')) {
            return;
        }
        // The tokens are printed inline (no extra request, and always present even when the
        // stylesheets come from the PWA cache), followed by the resolved accent overrides.
        wp_register_style(self::STYLE_HANDLE, false, [], BITSTREAM_VERSION);
        wp_add_inline_style(self::STYLE_HANDLE, self::token_css() . "\n" . self::inline_css());
    }

    public static function attach_to_styles()
    {
        $styles = wp_styles();
        if (empty($styles->registered[self::STYLE_HANDLE])) {
            return;
        }
        foreach (['bitstream-css', 'bitstream-embeds'] as $handle) {
            if (empty($styles->registered[$handle])) {
                continue;
            }
            $deps = &$styles->registered[$handle]->deps;
            if (!in_array(self::STYLE_HANDLE, $deps, true)) {
                $deps[] = self::STYLE_HANDLE;
            }
            unset($deps);
        }
    }

    /**
     * Theme palette entries (user Global Styles first, then the theme's own), keyed by slug.
     * Core's default palette (vivid-red, …) is ignored: it is not the theme's identity.
     *
     * @return array<string, array{slug:string,name:string,color:string}>
     */
    public static function get_theme_palette()
    {
        $palette = [];
        $sets = [];
        if (function_exists('wp_get_global_settings')) {
            $raw = wp_get_global_settings(['color', 'palette']);
            if (is_array($raw)) {
                // theme.json-aware: ['custom' => [...], 'theme' => [...], 'default' => [...]]; older: flat list.
                if (isset($raw['custom']) || isset($raw['theme']) || isset($raw['default'])) {
                    $sets[] = $raw['custom'] ?? [];
                    $sets[] = $raw['theme'] ?? [];
                } else {
                    $sets[] = $raw;
                }
            }
        }
        if (empty(array_filter($sets))) {
            $legacy = get_theme_support('editor-color-palette');
            if (is_array($legacy) && isset($legacy[0]) && is_array($legacy[0])) {
                $sets[] = $legacy[0];
            }
        }
        foreach ($sets as $set) {
            if (!is_array($set)) {
                continue;
            }
            foreach ($set as $entry) {
                if (!is_array($entry) || empty($entry['slug']) || empty($entry['color'])) {
                    continue;
                }
                $slug = sanitize_key($entry['slug']);
                if ($slug === '' || isset($palette[$slug])) {
                    continue;
                }
                $palette[$slug] = [
                    'slug' => $slug,
                    'name' => isset($entry['name']) ? (string) $entry['name'] : $slug,
                    'color' => (string) $entry['color'],
                ];
            }
        }
        /**
         * Filter the theme palette BitStream offers as accent colours (slug => [slug, name, color]).
         */
        $palette = apply_filters('bitstream_theme_palette', $palette);
        return is_array($palette) ? $palette : [];
    }

    /** Forget the resolved accent (after options or the theme palette change). */
    public static function reset_cache()
    {
        self::$resolved = null;
    }

    public static function get_custom_color()
    {
        $color = sanitize_hex_color((string) get_option(self::OPTION_COLOR, self::DEFAULT_ACCENT));
        return $color ? $color : self::DEFAULT_ACCENT;
    }

    public static function get_source()
    {
        return (string) get_option(self::OPTION_SOURCE, '');
    }

    /**
     * @return array{slug:string,hex:string,css:string,source:string,is_default:bool}
     *   slug: palette slug in use ('' when the custom colour is used), hex: best-known hex value,
     *   css: value for --bitstream-accent, source: 'theme' | 'custom'.
     */
    public static function resolve()
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }
        $custom = self::get_custom_color();
        $source = self::get_source();
        $palette = ($source === 'custom') ? [] : self::get_theme_palette();

        $slug = '';
        if ($source !== '' && $source !== 'custom' && isset($palette[$source])) {
            $slug = $source;
        } elseif ($source !== 'custom') {
            foreach (self::AUTO_SLUGS as $candidate) {
                if (isset($palette[$candidate])) {
                    $slug = $candidate;
                    break;
                }
            }
        }

        if ($slug !== '') {
            $hex = self::to_hex($palette[$slug]['color']);
            $css = 'var(--wp--preset--color--' . $slug . ', ' . ($hex ?: $custom) . ')';
            self::$resolved = [
                'slug' => $slug,
                'hex' => $hex ?: $custom,
                'css' => $css,
                'source' => 'theme',
                'is_default' => false,
            ];
        } else {
            self::$resolved = [
                'slug' => '',
                'hex' => $custom,
                'css' => $custom,
                'source' => 'custom',
                'is_default' => (strtolower($custom) === self::DEFAULT_ACCENT),
            ];
        }
        return self::$resolved;
    }

    /** Hex value of the accent in effect (for places that need a literal colour, e.g. the PWA manifest). */
    public static function get_accent_hex()
    {
        return self::resolve()['hex'];
    }

    /** Default token definitions from assets/css/bitstream-colors.css, minified. */
    public static function token_css()
    {
        $file = BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream-colors.css';
        $css = is_readable($file) ? (string) file_get_contents($file) : '';
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        $css = preg_replace('/\s*([{};:,])\s*/', '$1', $css);
        return trim(preg_replace('/\s+/', ' ', $css));
    }

    public static function get_scheme()
    {
        $scheme = (string) get_option(self::OPTION_SCHEME, 'theme');
        return in_array($scheme, self::SCHEMES, true) ? $scheme : 'theme';
    }

    /** Hex of the first palette entry among $slugs, or ''. */
    private static function palette_hex(array $palette, array $slugs)
    {
        foreach ($slugs as $slug) {
            if (isset($palette[$slug])) {
                $hex = self::to_hex($palette[$slug]['color']);
                if ($hex) {
                    return $hex;
                }
            }
        }
        return '';
    }

    /** True when the theme's page background colour is dark. */
    public static function theme_is_dark()
    {
        $base = self::palette_hex(self::get_theme_palette(), self::BASE_SLUGS);
        return $base !== '' && self::relative_luminance($base) < 0.2;
    }

    /**
     * Dark token values (same names as the light set in bitstream-colors.css). Built from the theme's own
     * background/text colours when the theme is dark, otherwise from a neutral slate palette.
     *
     * @return array<string,string> token name (without "--bitstream-") => colour
     */
    public static function dark_tokens()
    {
        $palette = self::get_theme_palette();
        $b = self::DARK_BASE;
        $c = self::DARK_CONTRAST;
        if (self::theme_is_dark()) {
            $b = self::palette_hex($palette, self::BASE_SLUGS);
            $theme_c = self::palette_hex($palette, self::CONTRAST_SLUGS);
            if ($theme_c !== '' && self::relative_luminance($theme_c) > 0.4) {
                $c = $theme_c;
            }
        }
        $surface = self::mix($c, $b, 0.07);

        $accent = self::resolve();
        $accent_hex = $accent['is_default'] ? self::DEFAULT_ACCENT_ON_DARK : self::readable_on($accent['hex'], $surface, $c);
        $accent2_hex = self::palette_hex($palette, ['accent-2']) ?: '#044389';

        return [
            'accent' => $accent_hex,
            'accent-contrast' => self::contrast_color($accent_hex),
            'accent-2' => self::readable_on($accent2_hex, $surface, $c),
            'surface' => $surface,
            'surface-alt' => $b,
            'surface-muted' => self::mix($c, $b, 0.13),
            'surface-strong' => self::mix($c, $b, 0.2),
            'border' => self::mix($c, $b, 0.17),
            'border-subtle' => self::mix($c, $b, 0.12),
            'border-strong' => self::mix($c, $b, 0.28),
            'heading' => $c,
            'text' => self::mix($c, $b, 0.9),
            'text-secondary' => self::mix($c, $b, 0.78),
            'text-muted' => self::mix($c, $b, 0.6),
            'text-subtle' => self::mix($c, $b, 0.45),
            'danger' => '#f87171',
            'danger-strong' => '#fca5a5',
            'danger-soft' => self::mix('#ef4444', $surface, 0.15),
            'danger-border' => self::mix('#ef4444', $surface, 0.45),
            'info-soft' => self::mix('#3b82f6', $surface, 0.18),
            'info-fg' => '#bfdbfe',
            'badge-mood-bg' => '#451a03',
            'badge-mood-fg' => '#fde68a',
            'badge-mood-border' => '#78350f',
            'badge-media-bg' => '#0c4a6e',
            'badge-media-fg' => '#bae6fd',
            'badge-media-border' => '#0284c7',
            'badge-quote-bg' => '#3b0764',
            'badge-quote-fg' => '#e9d5ff',
            'badge-quote-border' => '#7e22ce',
        ];
    }

    /**
     * Selector(s) that receive the dark palette for the current Appearance setting, as
     * [selector, media-query-or-empty] pairs. Empty when BitStream stays light.
     */
    public static function dark_targets()
    {
        if (is_admin() && !wp_doing_ajax()) {
            return []; // wp-admin is light: BitStream screens there stay light.
        }
        switch (self::get_scheme()) {
            case 'light':
                return [];
            case 'dark':
                return [[':root', '']];
            case 'device':
                return [[':root', '(prefers-color-scheme: dark)'], [self::DARK_CLASS_SELECTORS, '']];
            default:
                return self::theme_is_dark() ? [[':root', '']] : [[self::DARK_CLASS_SELECTORS, '']];
        }
    }

    /**
     * When the Appearance setting disagrees with the theme (Dark on a light theme, Light on a dark theme, or
     * Match device when the visitor's preference differs from the theme), BitStream pages take BitStream's
     * page background and text colour; otherwise the theme's own background is left alone.
     * Returns [media-query-or-empty] for each case where the override applies.
     */
    public static function page_override_queries()
    {
        if (is_admin() && !wp_doing_ajax()) {
            return [];
        }
        $theme_dark = self::theme_is_dark();
        switch (self::get_scheme()) {
            case 'dark':
                return $theme_dark ? [] : [''];
            case 'light':
                return $theme_dark ? [''] : [];
            case 'device':
                return [$theme_dark ? '(prefers-color-scheme: light)' : '(prefers-color-scheme: dark)'];
            default:
                return [];
        }
    }

    public static function inline_css()
    {
        $accent = self::resolve();
        $css = ':root{--bitstream-accent:' . $accent['css'] . ';--bitstream-accent-contrast:' . self::contrast_color($accent['hex']) . ';}';

        $targets = self::dark_targets();
        if ($targets) {
            $body = 'color-scheme:dark;';
            foreach (self::dark_tokens() as $name => $value) {
                $body .= '--bitstream-' . $name . ':' . $value . ';';
            }
            foreach ($targets as $target) {
                $rule = $target[0] . '{' . $body . '}';
                $css .= $target[1] !== '' ? '@media ' . $target[1] . '{' . $rule . '}' : $rule;
            }
        }

        // The tokens already hold the right light or dark values in each case, so one rule covers both.
        $page_rule = self::PAGE_SELECTORS . '{background-color:var(--bitstream-surface-alt);color:var(--bitstream-text);}';
        foreach (self::page_override_queries() as $query) {
            $css .= $query !== '' ? '@media ' . $query . '{' . $page_rule . '}' : $page_rule;
        }
        return $css;
    }

    /** Mix $a into $b: $t = 1 gives $a, 0 gives $b. Hex in, lowercase #rrggbb out. */
    public static function mix($a, $b, $t)
    {
        $a = ltrim(self::to_hex($a) ?: '#000000', '#');
        $b = ltrim(self::to_hex($b) ?: '#000000', '#');
        $out = '#';
        for ($i = 0; $i < 6; $i += 2) {
            $out .= sprintf('%02x', (int) round(hexdec(substr($a, $i, 2)) * $t + hexdec(substr($b, $i, 2)) * (1 - $t)));
        }
        return $out;
    }

    public static function contrast_ratio($a, $b)
    {
        $la = self::relative_luminance(self::to_hex($a) ?: '#000000');
        $lb = self::relative_luminance(self::to_hex($b) ?: '#000000');
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** $hex, lightened toward $light just enough to reach 4.5:1 against $background. */
    public static function readable_on($hex, $background, $light)
    {
        $hex = self::to_hex($hex) ?: self::DEFAULT_ACCENT;
        for ($t = 0.0; $t <= 0.9; $t += 0.1) {
            $candidate = self::mix($light, $hex, $t);
            if (self::contrast_ratio($candidate, $background) >= 4.5) {
                return $candidate;
            }
        }
        return self::mix($light, $hex, 0.9);
    }

    /** '#fff' or a near-black, whichever reads better on the given background. */
    public static function contrast_color($hex)
    {
        $hex = self::to_hex($hex);
        if (!$hex) {
            return '#fff';
        }
        $lum = self::relative_luminance($hex);
        $with_white = 1.05 / ($lum + 0.05);
        $with_black = ($lum + 0.05) / (self::relative_luminance('#111111') + 0.05);
        return ($with_white >= $with_black) ? '#fff' : '#111';
    }

    public static function relative_luminance($hex)
    {
        $hex = ltrim($hex, '#');
        $channels = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
        $lin = array_map(function ($c) {
            $c = $c / 255;
            return ($c <= 0.03928) ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
        }, $channels);
        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }

    /** Normalise #rgb / #rrggbb / rgb(…) to lowercase #rrggbb; '' for anything else (var(), names, …). */
    public static function to_hex($color)
    {
        $color = trim((string) $color);
        if (preg_match('/^#([0-9a-f]{3})$/i', $color, $m)) {
            $c = $m[1];
            return strtolower('#' . $c[0] . $c[0] . $c[1] . $c[1] . $c[2] . $c[2]);
        }
        if (preg_match('/^#([0-9a-f]{6})([0-9a-f]{2})?$/i', $color, $m)) {
            return strtolower('#' . $m[1]);
        }
        if (preg_match('/^rgba?\(\s*(\d{1,3})[\s,]+(\d{1,3})[\s,]+(\d{1,3})/i', $color, $m)) {
            return sprintf('#%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }
        return '';
    }

    /**
     * Save the accent settings from the Personalisation form.
     */
    public static function save_from_request($source, $color, $scheme = null)
    {
        if ($scheme !== null) {
            $scheme = sanitize_key((string) $scheme);
            update_option(self::OPTION_SCHEME, in_array($scheme, self::SCHEMES, true) ? $scheme : 'theme', true);
        }
        $source = sanitize_key((string) $source);
        if ($source !== '' && $source !== 'custom' && !isset(self::get_theme_palette()[$source])) {
            $source = '';
        }
        $color = sanitize_hex_color((string) $color);
        update_option(self::OPTION_SOURCE, $source, true);
        update_option(self::OPTION_COLOR, $color ? strtolower($color) : self::DEFAULT_ACCENT, true);
        self::$resolved = null;
    }
    /**
     * Settings → Personalisation: accent colour picker (theme palette swatches + custom fallback colour).
     */
    public static function render_settings_section()
    {
        $palette = self::get_theme_palette();
        $source = self::get_source();
        if ($source !== '' && $source !== 'custom' && !isset($palette[$source])) {
            $source = ''; // Saved slug no longer exists in the active theme: behave as automatic.
        }
        $custom = self::get_custom_color();
        $resolved = self::resolve();
        $auto_slug = '';
        foreach (self::AUTO_SLUGS as $candidate) {
            if (isset($palette[$candidate])) {
                $auto_slug = $candidate;
                break;
            }
        }

        echo '<h2 class="bitstream-settings-section-title">Colours</h2>';
        echo '<p>BitStream uses your theme&rsquo;s colour palette by default. Pick a specific palette colour, or set a custom colour. The custom colour is also the fallback when the theme does not define an accent colour.</p>';
        echo '<h3 class="bitstream-settings-subtitle">Accent Colour</h3>';

        if (self::$just_saved) {
            echo '<div class="notice notice-success bitstream-settings-notice"><p>Colours updated.</p></div>';
        }

        echo '<form method="post" class="bitstream-accent-form">';
        wp_nonce_field('bitstream_accent_save', 'bitstream_accent_nonce');
        echo '<input type="hidden" name="settings_tab" value="personalisation">';
        echo '<fieldset class="bitstream-accent-options"><legend class="screen-reader-text">Accent colour source</legend>';

        if ($auto_slug !== '') {
            $auto_desc = 'Theme palette: ' . $palette[$auto_slug]['name'];
            $auto_swatch = 'var(--wp--preset--color--' . $auto_slug . ', ' . $palette[$auto_slug]['color'] . ')';
        } else {
            $auto_desc = 'Your theme has no accent colour, so the custom colour is used';
            $auto_swatch = $custom;
        }
        self::render_option('', 'Automatic', $auto_desc, $auto_swatch, $source === '');

        foreach ($palette as $slug => $entry) {
            self::render_option($slug, $entry['name'], 'Theme palette', 'var(--wp--preset--color--' . $slug . ', ' . $entry['color'] . ')', $source === $slug);
        }

        echo '<label class="bitstream-accent-option bitstream-accent-option-custom">';
        echo '<input type="radio" name="bitstream_accent_source" value="custom"' . checked($source, 'custom', false) . '>';
        echo '<input type="color" name="bitstream_accent_color" id="bitstream-accent-color" value="' . esc_attr($custom) . '" aria-label="Custom accent colour">';
        echo '<span class="bitstream-accent-option-text"><strong>Custom colour</strong><small>Also used as the fallback when the theme has no accent colour</small></span>';
        echo '</label>';

        echo '</fieldset>';

        $scheme = self::get_scheme();
        $theme_desc = self::theme_is_dark() ? 'Your theme is dark, so BitStream is dark' : 'Light, or dark when the theme switches to a dark mode';
        $schemes = [
            'theme' => ['Match theme', $theme_desc, 'fa-solid fa-palette'],
            'device' => ['Match device', 'Follows each visitor\'s light/dark system setting', 'fa-solid fa-circle-half-stroke'],
            'light' => ['Light', 'Always light', 'fa-solid fa-sun'],
            'dark' => ['Dark', 'Always dark', 'fa-solid fa-moon'],
        ];
        echo '<h3 class="bitstream-settings-subtitle">Appearance</h3>';
        echo '<fieldset class="bitstream-accent-options bitstream-scheme-options"><legend class="screen-reader-text">Light or dark appearance</legend>';
        foreach ($schemes as $value => $info) {
            echo '<label class="bitstream-accent-option">';
            echo '<input type="radio" name="bitstream_color_scheme" value="' . esc_attr($value) . '"' . checked($scheme, $value, false) . '>';
            echo '<span class="bitstream-scheme-icon"><i class="' . esc_attr($info[2]) . '" aria-hidden="true"></i></span>';
            echo '<span class="bitstream-accent-option-text"><strong>' . esc_html($info[0]) . '</strong><small>' . esc_html($info[1]) . '</small></span>';
            echo '</label>';
        }
        echo '</fieldset>';

        echo '<p class="bitstream-accent-current">Currently using: <span class="bitstream-accent-swatch" style="background:' . esc_attr($resolved['css']) . ';"></span> '
            . esc_html($resolved['source'] === 'theme' ? ($palette[$resolved['slug']]['name'] ?? $resolved['slug']) . ' (theme palette)' : strtoupper($resolved['hex']) . ' (custom)')
            . '</p>';
        echo '<button type="submit" name="bitstream_save_accent" value="1" class="bitstream-settings-save-btn">Save Colours</button>';
        echo '</form>';
    }

    private static function render_option($value, $label, $desc, $swatch, $checked)
    {
        echo '<label class="bitstream-accent-option">';
        echo '<input type="radio" name="bitstream_accent_source" value="' . esc_attr($value) . '"' . ($checked ? ' checked' : '') . '>';
        echo '<span class="bitstream-accent-swatch" style="background:' . esc_attr($swatch) . ';"></span>';
        echo '<span class="bitstream-accent-option-text"><strong>' . esc_html($label) . '</strong><small>' . esc_html($desc) . '</small></span>';
        echo '</label>';
    }
}
