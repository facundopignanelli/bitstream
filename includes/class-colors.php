<?php
/**
 * BitStream colours: resolves the accent colour from the active theme's colour palette
 * (theme.json / Global Styles / editor-color-palette) with a settings-defined fallback, builds the
 * dark palette (black page, dark grey cards, accent unchanged), and prints both
 * as CSS custom properties consumed by assets/css/bitstream-colors.css.
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Colors
{
    const DEFAULT_ACCENT = '#2c6e49';

    /** '' = automatic (theme palette, falling back to the custom colour), 'custom', or a palette slug. */
    const OPTION_SOURCE = 'bitstream_accent_source';
    /** Hex colour used when the source is 'custom' or the theme has no usable accent. */
    const OPTION_COLOR = 'bitstream_accent_color';
    /** Appearance: 'theme' (match the theme), 'device' (follow the visitor's OS setting), 'light' or 'dark'. */
    const OPTION_SCHEME = 'bitstream_color_scheme';
    const SCHEMES = ['theme', 'device', 'light', 'dark'];

    /** Palette slugs used to find the theme's page background and text colours. */
    const BASE_SLUGS = ['base', 'background', 'base-1', 'bg'];

    /** Dark appearance: pure black page, dark grey cards and dialogs. */
    const DARK_PAGE = '#000000';
    const DARK_SURFACE = '#1c1c1e';
    /** Hover fills in the dark appearance (surface-muted). */
    const DARK_SURFACE_MUTED = '#2c2c2e';

    /** Theme classes that switch BitStream to dark when the scheme is 'theme' or 'device'. */
    const DARK_CLASS_SELECTORS = 'body.dark-mode,.dark-theme,.is-dark-theme';

    /** '1' (default) lets visitors and app installs pick their own light/dark mode; '0' hides the switch. */
    const OPTION_VISITOR_TOGGLE = 'bitstream_visitor_scheme_toggle';
    /** Shades chosen by the admin for accent text and icons: any of TEXT_SHADES => hex. Missing = automatic. */
    const OPTION_TEXT_SHADES = 'bitstream_accent_text_shades';
    /** Accent text shades: key => [secondary accent?, dark?]. */
    const TEXT_SHADES = [
        'light' => [false, false],
        'dark' => [false, true],
        'light_2' => [true, false],
        'dark_2' => [true, true],
    ];
    /** Secondary accent when the theme has no accent-2 (same as in bitstream-colors.css). */
    const DEFAULT_ACCENT_2 = '#044389';
    /** Smallest contrast for accent text (WCAG AA). */
    const TEXT_CONTRAST = 4.5;

    /** Visitor appearance override (More menu): localStorage key and <html> class prefix. */
    const VISITOR_STORAGE_KEY = 'bitstream-color-scheme';
    const VISITOR_CLASS_PREFIX = 'bitstream-scheme-';

    const PAGE_SELECTORS = 'body:has(.bitstream-feed-layout),body.bitstream-single-bit,body:has(.bitstream-settings)';

    /** Palette slugs tried, in order, when the source is automatic. */
    const AUTO_SLUGS = ['accent-1', 'accent', 'primary', 'brand'];

    const STYLE_HANDLE = 'bitstream-colors';

    private static $resolved = null;

    public function __construct()
    {
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_style'], 6);
        add_action('admin_enqueue_scripts', [__CLASS__, 'register_style'], 6);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'register_style'], 6);
        // Wherever the main/embed stylesheets load, load the colour tokens before them.
        add_action('wp_print_styles', [__CLASS__, 'attach_to_styles'], 1);
        add_action('admin_print_styles', [__CLASS__, 'attach_to_styles'], 1);
        add_action('wp_print_footer_scripts', [__CLASS__, 'attach_to_styles'], 1);
        add_action('wp_head', [__CLASS__, 'print_visitor_scheme_script'], 0);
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

    /**
     * Hex of the main or secondary accent, or '' when the theme defines it in a form that cannot be
     * read here (var(), oklch(), …).
     */
    private static function readable_accent_source($secondary)
    {
        $palette = self::get_theme_palette();
        if ($secondary) {
            return isset($palette['accent-2']) ? self::to_hex($palette['accent-2']['color']) : self::DEFAULT_ACCENT_2;
        }
        $accent = self::resolve();
        return $accent['slug'] !== '' ? self::to_hex($palette[$accent['slug']]['color']) : $accent['hex'];
    }

    /**
     * $hex, or the closest darker (light appearance) or lighter (dark) shade of it that reads as text on
     * BitStream's cards, hover fills and accent tints. bitstream-colors-settings.js has the same rule.
     */
    public static function readable_shade($hex, $dark)
    {
        $surface = $dark ? self::DARK_SURFACE : '#ffffff';
        $backgrounds = [$surface, $dark ? self::DARK_SURFACE_MUTED : '#f1f5f9', self::mix($hex, $surface, 0.15)];
        for ($percent = 100; $percent > 0; $percent -= 2) {
            $shade = self::mix($hex, $dark ? '#ffffff' : '#000000', $percent / 100);
            $readable = true;
            foreach ($backgrounds as $background) {
                $readable = $readable && self::contrast_ratio($shade, $background) >= self::TEXT_CONTRAST;
            }
            if ($readable) {
                return $shade;
            }
        }
        return $dark ? '#ffffff' : '#000000';
    }

    /** The admin's own shades: TEXT_SHADES key => hex, only those that are set. */
    public static function get_text_shades()
    {
        $shades = array_map([__CLASS__, 'to_hex'], array_filter((array) get_option(self::OPTION_TEXT_SHADES, []), 'is_string'));
        return array_filter(array_intersect_key($shades, self::TEXT_SHADES));
    }

    /** Declarations of the accent text tokens for the light or dark appearance. */
    private static function text_shade_declarations($dark)
    {
        $chosen = self::get_text_shades();
        $css = '';
        foreach (self::TEXT_SHADES as $key => list($secondary, $for_dark)) {
            if ($for_dark !== $dark) {
                continue;
            }
            $token = '--bitstream-accent' . ($secondary ? '-2' : '');
            $value = 'var(' . $token . ')';
            if (isset($chosen[$key])) {
                $value = $chosen[$key];
            } else {
                $hex = self::readable_accent_source($secondary);
                $shade = $hex !== '' ? self::readable_shade($hex, $dark) : '';
                if ($shade !== $hex) {
                    $value = $shade;
                }
            }
            $css .= $token . '-text:' . $value . ';';
        }
        return $css;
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

    /** Whether visitors (and installed apps) may choose their own light/dark mode. */
    public static function visitors_can_choose()
    {
        return get_option(self::OPTION_VISITOR_TOGGLE, '1') !== '0';
    }

    /**
     * Print the Auto / Light / Dark switch for visitors (More sheet on mobile, right sidebar on desktop).
     * Prints nothing when the admin has turned visitor choice off. Behaviour: assets/js/bitstream-appearance.js.
     */
    public static function print_visitor_toggle($label_id)
    {
        if (!self::visitors_can_choose()) {
            return;
        }
        echo '<div class="bs-appearance-toggle" role="group" aria-labelledby="' . esc_attr($label_id) . '">';
        foreach (['auto' => ['Auto', 'fa-solid fa-circle-half-stroke'], 'light' => ['Light', 'fa-solid fa-sun'], 'dark' => ['Dark', 'fa-solid fa-moon']] as $scheme => $info) {
            echo '<button type="button" class="bs-appearance-option" data-bitstream-scheme="' . esc_attr($scheme) . '" aria-pressed="' . ($scheme === 'auto' ? 'true' : 'false') . '">'
                . '<i class="' . esc_attr($info[1]) . '" aria-hidden="true"></i><span>' . esc_html($info[0]) . '</span></button>';
        }
        echo '</div>';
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
     * Dark token values (same names as the light set in bitstream-colors.css): a pure black page, dark grey
     * cards and a neutral grey scale. The accent colours are deliberately not listed: buttons and fills use
     * the accent exactly as defined (theme palette or custom colour). Accent text and icons get their own
     * shade (text_shade_declarations()).
     *
     * @return array<string,string> token name (without "--bitstream-") => colour
     */
    public static function dark_tokens()
    {
        $surface = self::DARK_SURFACE;
        return [
            'page' => self::DARK_PAGE,
            'surface' => $surface,
            'surface-alt' => '#121214',
            'surface-muted' => self::DARK_SURFACE_MUTED,
            'surface-strong' => '#3a3a3c',
            'border' => '#38383a',
            'border-subtle' => '#2c2c2e',
            'border-strong' => '#48484a',
            'heading' => '#f5f5f7',
            'text' => '#e5e5ea',
            'text-secondary' => '#c7c7cc',
            'text-muted' => '#98989f',
            'text-subtle' => '#6e6e73',
            'danger' => '#f87171',
            'danger-strong' => '#fca5a5',
            'danger-soft' => self::mix('#ef4444', $surface, 0.15),
            'danger-border' => self::mix('#ef4444', $surface, 0.45),
            'danger-contrast' => $surface,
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
        $accent_decl = '--bitstream-accent:' . $accent['css'] . ';--bitstream-accent-contrast:' . self::contrast_color($accent['hex']) . ';' . self::text_shade_declarations(false);
        $css = ':root{' . $accent_decl . '}';

        $dark_decl = 'color-scheme:dark;';
        foreach (self::dark_tokens() as $name => $value) {
            $dark_decl .= '--bitstream-' . $name . ':' . $value . ';';
        }
        $dark_decl .= self::text_shade_declarations(true);

        foreach (self::dark_targets() as $target) {
            $rule = $target[0] . '{' . $dark_decl . '}';
            $css .= $target[1] !== '' ? '@media ' . $target[1] . '{' . $rule . '}' : $rule;
        }

        // The tokens already hold the right light or dark values in each case, so one rule covers both.
        // Skipped when a visitor has picked their own appearance (handled below).
        $page_rule = self::page_selectors('html:not(.' . self::VISITOR_CLASS_PREFIX . 'light):not(.' . self::VISITOR_CLASS_PREFIX . 'dark) ')
            . '{background-color:var(--bitstream-page);color:var(--bitstream-text);}';
        foreach (self::page_override_queries() as $query) {
            $css .= $query !== '' ? '@media ' . $query . '{' . $page_rule . '}' : $page_rule;
        }

        // Visitor's own choice from the More menu (class on <html>, set by assets/js/bitstream-appearance.js).
        // Declared on html and body so it also beats a theme's body-level dark-mode class.
        if ((!is_admin() || wp_doing_ajax()) && self::visitors_can_choose()) {
            $light = 'html.' . self::VISITOR_CLASS_PREFIX . 'light';
            $dark = 'html.' . self::VISITOR_CLASS_PREFIX . 'dark';
            $css .= $light . ',' . $light . ' body{' . self::light_token_declarations() . $accent_decl . '}';
            $css .= $dark . ',' . $dark . ' body{' . $dark_decl . '}';
            $mismatch = self::theme_is_dark() ? $light : $dark;
            $css .= self::page_selectors($mismatch . ' ') . '{background-color:var(--bitstream-page);color:var(--bitstream-text);}';
        }
        return $css;
    }

    /** PAGE_SELECTORS with $prefix (e.g. "html.x ") in front of each selector. */
    private static function page_selectors($prefix)
    {
        return implode(',', array_map(function ($sel) use ($prefix) {
            return $prefix . $sel;
        }, explode(',', self::PAGE_SELECTORS)));
    }

    /** Declarations of the light base token block (first :root rule of bitstream-colors.css). */
    private static function light_token_declarations()
    {
        if (preg_match('/:root\{([^}]*)\}/', self::token_css(), $m)) {
            return rtrim($m[1], ';') . ';';
        }
        return 'color-scheme:light;';
    }

    /** Applies the visitor's saved appearance before first paint (no flash of the wrong scheme). */
    public static function print_visitor_scheme_script()
    {
        if (!self::visitors_can_choose()) {
            return; // No head script = bitstream-appearance.js leaves the page on the site setting.
        }
        $key = wp_json_encode(self::VISITOR_STORAGE_KEY);
        $prefix = wp_json_encode(self::VISITOR_CLASS_PREFIX);
        wp_print_inline_script_tag("(function(){try{var s=localStorage.getItem({$key});if(s==='light'||s==='dark'){document.documentElement.classList.add({$prefix}+s);}}catch(e){}})();", ['id' => 'bitstream-visitor-scheme']);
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
        if (preg_match('/^[0-9a-f]{3}([0-9a-f]{3})?$/i', $color)) {
            $color = '#' . $color;
        }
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
     *
     * @param array|null $shades TEXT_SHADES key => colour; empty = automatic, unreadable = keep the
     *                           saved one. Null (the form did not send them) changes nothing.
     */
    public static function save_from_request($source, $color, $scheme = null, $shades = null)
    {
        if (is_array($shades)) {
            $saved = self::get_text_shades();
            $new = [];
            foreach (array_keys(self::TEXT_SHADES) as $key) {
                $value = isset($shades[$key]) && is_string($shades[$key]) ? trim($shades[$key]) : '';
                $hex = self::to_hex($value) ?: ($value !== '' ? ($saved[$key] ?? '') : '');
                if ($hex !== '') {
                    $new[$key] = $hex;
                }
            }
            update_option(self::OPTION_TEXT_SHADES, $new, true);
        }
        if ($scheme !== null) {
            $scheme = sanitize_key((string) $scheme);
            update_option(self::OPTION_SCHEME, in_array($scheme, self::SCHEMES, true) ? $scheme : 'theme', true);
        }
        $source = sanitize_key((string) $source);
        if ($source !== '' && $source !== 'custom' && !isset(self::get_theme_palette()[$source])) {
            $source = '';
        }
        // Accepts #rgb, #rrggbb, rrggbb or rgb(r, g, b); an unreadable value keeps the previous colour.
        $color = self::to_hex(sanitize_text_field((string) $color));
        update_option(self::OPTION_SOURCE, $source, true);
        update_option(self::OPTION_COLOR, $color ?: self::get_custom_color(), true);
        self::$resolved = null;
    }

    /**
     * Settings → Personalisation → Colours: accent swatch grid (Auto, theme palette, Custom with a hex/RGB
     * field) and the Appearance segmented control. Behaviour: assets/js/bitstream-colors-settings.js.
     */
    public static function render_settings_section()
    {
        $palette = self::get_theme_palette();
        $source = self::get_source();
        if ($source !== '' && $source !== 'custom' && !isset($palette[$source])) {
            $source = ''; // Saved slug no longer exists in the active theme: behave as automatic.
        }
        $custom = self::get_custom_color();
        $auto_slug = '';
        foreach (self::AUTO_SLUGS as $candidate) {
            if (isset($palette[$candidate])) {
                $auto_slug = $candidate;
                break;
            }
        }

        echo '<h2 class="bitstream-settings-section-title">Colours</h2>';

        BitStream_Settings_Actions::form_open('bitstream-colors-form');
        wp_nonce_field('bitstream_accent_save', 'bitstream_accent_nonce');
        echo '<input type="hidden" name="settings_tab" value="personalisation">';

        // Accent colour
        echo '<fieldset class="bitstream-colors-group">';
        echo '<legend class="bitstream-settings-subtitle">Accent colour</legend>';
        echo '<p class="bitstream-colors-help">Uses your theme&rsquo;s palette by default. The custom colour is also used when the theme has no accent colour.</p>';
        echo '<div class="bitstream-swatch-grid">';

        if ($auto_slug !== '') {
            $auto_hex = self::to_hex($palette[$auto_slug]['color']) ?: $custom;
            $auto_title = 'Automatic: ' . $palette[$auto_slug]['name'] . ' from your theme';
        } else {
            $auto_hex = $custom;
            $auto_title = 'Automatic: your theme has no accent colour, so the custom colour is used';
        }
        self::render_swatch('', 'Auto', $auto_title, $auto_hex, $source === '', true);
        foreach ($palette as $slug => $entry) {
            $hex = self::to_hex($entry['color']);
            if ($hex === '') {
                continue;
            }
            self::render_swatch($slug, $entry['name'], $entry['name'] . ' (' . strtoupper($hex) . ')', $hex, $source === $slug, false);
        }
        echo '</div>';

        $is_custom = ($source === 'custom');
        echo '<div class="bitstream-custom-color' . ($is_custom ? ' is-selected' : '') . '">';
        echo '<label class="bitstream-swatch bitstream-swatch-custom" title="Custom colour">';
        echo '<input type="radio" class="bitstream-swatch-input" name="bitstream_accent_source" value="custom"' . checked($is_custom, true, false) . '>';
        echo '<span class="bitstream-swatch-dot" style="--swatch:' . esc_attr($custom) . ';--swatch-check:' . esc_attr(self::contrast_color($custom)) . ';">';
        echo '<input type="color" class="bitstream-custom-color-picker" value="' . esc_attr($custom) . '" aria-label="Pick a custom colour" tabindex="-1">';
        echo '<i class="fa-solid fa-check bitstream-swatch-check" aria-hidden="true"></i></span>';
        echo '<span class="bitstream-swatch-name">Custom</span>';
        echo '</label>';
        echo '<div class="bitstream-custom-color-field">';
        echo '<label for="bitstream-accent-color" class="screen-reader-text">Custom colour (hex or RGB)</label>';
        echo '<input type="text" id="bitstream-accent-color" name="bitstream_accent_color" value="' . esc_attr(strtoupper($custom)) . '" placeholder="#2C6E49 or rgb(44, 110, 73)" autocomplete="off" spellcheck="false" inputmode="text" aria-describedby="bitstream-accent-color-hint">';
        echo '<small id="bitstream-accent-color-hint" class="bitstream-custom-color-hint">Hex (#2C6E49) or RGB (rgb(44, 110, 73))</small>';
        echo '</div>';
        echo '</div>';
        echo '</fieldset>';

        self::render_text_shades();

        // Appearance
        $scheme = self::get_scheme();
        $schemes = [
            'theme' => ['Theme', 'fa-solid fa-palette', self::theme_is_dark() ? 'Dark, because your theme is dark.' : 'Light, or dark when your theme switches to a dark mode.'],
            'device' => ['Device', 'fa-solid fa-circle-half-stroke', 'Follows each visitor\'s light/dark system setting.'],
            'light' => ['Light', 'fa-solid fa-sun', 'Always light.'],
            'dark' => ['Dark', 'fa-solid fa-moon', 'Always dark.'],
        ];
        echo '<fieldset class="bitstream-colors-group">';
        echo '<legend class="bitstream-settings-subtitle">Appearance</legend>';
        echo '<div class="bitstream-segmented">';
        foreach ($schemes as $value => $info) {
            echo '<label class="bitstream-segmented-option" data-hint="' . esc_attr($info[2]) . '">';
            echo '<input type="radio" name="bitstream_color_scheme" value="' . esc_attr($value) . '"' . checked($scheme, $value, false) . '>';
            echo '<span class="bitstream-segmented-face"><i class="' . esc_attr($info[1]) . '" aria-hidden="true"></i><span>' . esc_html($info[0]) . '</span></span>';
            echo '</label>';
        }
        echo '</div>';
        echo '<p class="bitstream-colors-help bitstream-scheme-hint" aria-live="polite">' . esc_html($schemes[$scheme][2]) . '</p>';
        echo '<label class="bitstream-colors-checkbox">';
        echo '<input type="checkbox" name="bitstream_visitor_scheme_toggle" value="1"' . checked(self::visitors_can_choose(), true, false) . '>';
        echo '<span><strong>Let visitors choose light or dark</strong><small>Shows an Auto / Light / Dark switch in the sidebar and the mobile More menu, for visitors and installed apps. Their choice is saved on their device and overrides the appearance above.</small></span>';
        echo '</label>';
        echo '</fieldset>';

        echo '<button type="submit" name="bitstream_save_accent" value="1" class="bitstream-settings-save-btn">Save Colours</button>';
        echo '</form>';
    }

    /** Text and icon shades (closed by default): one optional colour per accent and appearance. */
    private static function render_text_shades()
    {
        $chosen = self::get_text_shades();
        $groups = [
            'Names, hashtags and icons' => ['light' => 'Light', 'dark' => 'Dark'],
            'Quote and edit icons' => ['light_2' => 'Light', 'dark_2' => 'Dark'],
        ];
        echo '<details class="bitstream-text-shades"' . ($chosen ? ' open' : '') . '>';
        echo '<summary>Text and icon shades</summary>';
        echo '<p class="bitstream-colors-help">When the accent colour is hard to read, BitStream uses a darker shade of it for text and icons in light mode, and a lighter one in dark mode. Buttons keep the exact colour. Enter a colour to use your own shade, or leave the field empty for the automatic one.</p>';
        foreach ($groups as $title => $fields) {
            echo '<div class="bitstream-text-shades-group" role="group" aria-label="' . esc_attr($title) . '">';
            echo '<span class="bitstream-text-shades-title">' . esc_html($title) . '</span>';
            foreach ($fields as $key => $label) {
                list($secondary, $dark) = self::TEXT_SHADES[$key];
                $source = self::readable_accent_source($secondary);
                $auto = $source !== '' ? self::readable_shade($source, $dark) : '';
                $value = $chosen[$key] ?? '';
                $shown = $value ?: ($auto ?: self::get_accent_hex());
                $id = 'bitstream-text-shade-' . str_replace('_', '-', $key);
                echo '<div class="bitstream-text-shade' . ($dark ? ' is-dark' : '') . '" data-auto="' . esc_attr($auto) . '" data-secondary="' . ($secondary ? '1' : '0') . '" data-dark="' . ($dark ? '1' : '0') . '" style="--swatch:' . esc_attr($shown) . ';">';
                echo '<span class="bitstream-text-shade-sample"><span aria-hidden="true">Aa</span>';
                echo '<input type="color" class="bitstream-text-shade-picker" value="' . esc_attr($shown) . '" aria-label="' . esc_attr('Pick a colour: ' . $title . ', ' . $label) . '" tabindex="-1"></span>';
                echo '<span class="bitstream-text-shade-field"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
                echo '<input type="text" id="' . esc_attr($id) . '" name="bitstream_accent_shades[' . esc_attr($key) . ']" value="' . esc_attr(strtoupper($value)) . '" placeholder="' . esc_attr(trim('Auto ' . strtoupper($auto))) . '" autocomplete="off" spellcheck="false"></span>';
                echo '</div>';
            }
            echo '</div>';
        }
        echo '</details>';
    }

    private static function render_swatch($value, $label, $title, $hex, $checked, $is_auto)
    {
        echo '<label class="bitstream-swatch' . ($is_auto ? ' bitstream-swatch-auto' : '') . '" title="' . esc_attr($title) . '">';
        echo '<input type="radio" class="bitstream-swatch-input" name="bitstream_accent_source" value="' . esc_attr($value) . '"' . ($checked ? ' checked' : '') . ' aria-label="' . esc_attr($title) . '">';
        echo '<span class="bitstream-swatch-dot" style="--swatch:' . esc_attr($hex) . ';--swatch-check:' . esc_attr(self::contrast_color($hex)) . ';">';
        if ($is_auto) {
            echo '<span class="bitstream-swatch-auto-mark" aria-hidden="true">A</span>';
        }
        echo '<i class="fa-solid fa-check bitstream-swatch-check" aria-hidden="true"></i></span>';
        echo '<span class="bitstream-swatch-name">' . esc_html($label) . '</span>';
        echo '</label>';
    }
}
