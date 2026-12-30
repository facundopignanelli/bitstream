<?php
/**
 * Where BitStream lives on the site.
 *
 * Everything follows the page the feed is on: with the feed at /notes/, bits are at
 * /notes/<bit>/, RSS at /notes/feed/ and the app shortcuts at /notes/new-bit/. Nothing else may
 * build these addresses itself. When the feed page moves, the addresses move with it and the
 * old ones keep working (bits redirect; RSS and the shortcuts, which apps and feed readers have
 * saved, answer at both).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Addresses
{
    /** The base used until the feed has a page of its own (none yet, or it is the front page). */
    const DEFAULT_BASE = 'bitstream';

    /** Base addresses, the current one first, then the ones used before. */
    const OPTION = 'bitstream_url_bases';

    /** How many former bases stay valid. */
    const MAX_FORMER = 20;

    /** Address under the base => the query it stands for. */
    const ENDPOINTS = [
        'feed'          => ['bitstream_feed' => 'all'],
        'feed/bits'     => ['bitstream_feed' => 'bits'],
        'feed/rebits'   => ['bitstream_feed' => 'rebits'],
        'feed/emotions' => ['bitstream_feed' => 'emotions'],
        'new-bit'       => ['bitstream_action' => 'new-bit'],
        'new-rebit'     => ['bitstream_action' => 'new-rebit'],
    ];

    /** @var string[]|null Bases for this request (see OPTION). */
    private static $bases = null;

    public function __construct()
    {
        // Before the post type and rewrite rules are registered (priority 10).
        add_action('init', [__CLASS__, 'follow_feed_page'], 1);
        add_action('init', [__CLASS__, 'add_rewrite_rules']);
        add_action('init', [__CLASS__, 'maybe_flush_rewrites'], 99);
        add_filter('request', [$this, 'resolve_request']);
        add_filter('url_to_postid', [__CLASS__, 'current_url']);
        // Before WordPress guesses an address for "not found" pages (redirect_canonical(), priority 10).
        add_action('template_redirect', [$this, 'redirect_old_address'], 5);
    }

    /** @return string[] The current base, then the former ones (URL-encoded, without outer slashes). */
    private static function bases()
    {
        if (self::$bases === null) {
            $saved = array_values(array_filter((array) get_option(self::OPTION, []), 'is_string'));
            self::$bases = $saved ?: [self::DEFAULT_BASE];
        }
        return self::$bases;
    }

    /**
     * The path BitStream's addresses start with, e.g. "notes" or "about/notes", as it must be
     * written in rewrite rules (not URL-encoded).
     */
    public static function base()
    {
        return rawurldecode(self::bases()[0]);
    }

    /**
     * Address of an endpoint (a key of ENDPOINTS), or of the base itself ('').
     */
    public static function url($endpoint = '')
    {
        global $wp_rewrite;
        if (!$wp_rewrite->using_permalinks()) {
            return add_query_arg(self::ENDPOINTS[$endpoint] ?? [], home_url('/'));
        }
        return home_url('/' . $wp_rewrite->root . self::bases()[0] . '/' . ($endpoint !== '' ? $endpoint . '/' : ''));
    }

    /** An address of this site without its host, always starting with "/". */
    public static function path($url)
    {
        return '/' . ltrim((string) wp_make_link_relative($url), '/');
    }

    /**
     * Use the address of the feed page as the base. Nothing changes while the feed has no address
     * of its own: no page yet, on the front page, or without pretty permalinks.
     */
    public static function follow_feed_page()
    {
        self::$bases = null;
        $bases = self::bases();

        $base = self::is_feed_page_known() ? self::relative_path(BitStream_Shortcodes::get_feed_page_url()) : '';
        /**
         * The path bits, RSS feeds and app shortcuts live under (default: the feed page's own).
         *
         * @param string $base For example "notes" or "about/notes".
         */
        $base = (string) apply_filters('bitstream_url_base', $base !== '' ? $base : $bases[0]);
        $base = implode('/', array_filter(array_map('sanitize_title', explode('/', $base)), 'strlen'));

        if ($base !== '' && $base !== $bases[0]) {
            self::$bases = array_slice(array_values(array_unique(array_merge([$base], $bases))), 0, self::MAX_FORMER + 1);
            update_option(self::OPTION, self::$bases);
        }
    }

    /** Whether a page or post holds the feed (its address is a guess otherwise). */
    private static function is_feed_page_known()
    {
        $url = BitStream_Shortcodes::get_feed_page_url(); // finds the page when it is not known yet
        return $url !== '' && (int) get_option('bitstream_feed_page_id', 0) > 0;
    }

    /**
     * The path of an address on this site below the home page, without outer slashes; '' for the
     * home page, plain permalinks and other sites.
     */
    private static function relative_path($url)
    {
        global $wp_rewrite;
        $parts = wp_parse_url((string) $url);
        $home = wp_parse_url(home_url('/'));
        if (!$parts || strtolower($parts['host'] ?? '') !== strtolower($home['host'] ?? '')) {
            return '';
        }
        $path = (string) ($parts['path'] ?? '');
        $home_path = trailingslashit($home['path'] ?? '/');
        if (strpos(trailingslashit($path), $home_path) !== 0) {
            return '';
        }
        $path = trim(substr($path, strlen($home_path)), '/');
        $index = $wp_rewrite->index; // "index.php", part of the address on servers without rewriting
        return $path === $index ? '' : (strpos($path, $index . '/') === 0 ? substr($path, strlen($index) + 1) : $path);
    }

    /**
     * Whether the page being answered is at the base, or below it without being a page or post of
     * its own (those may have nothing to do with BitStream, e.g. /about/team/ with the feed at /about/).
     */
    public static function is_own_request()
    {
        global $wp;
        $path = rawurldecode(trim((string) ($wp->request ?? ''), '/'));
        return $path === self::base() || (strpos($path, self::base() . '/') === 0 && !is_singular());
    }

    public static function add_rewrite_rules()
    {
        foreach (self::ENDPOINTS as $endpoint => $query) {
            add_rewrite_rule('^' . preg_quote(self::base() . '/' . $endpoint, '#') . '/?$', 'index.php?' . http_build_query($query), 'top');
        }
    }

    /**
     * Rebuild WordPress's saved rewrite rules after an update and when the base changes.
     */
    public static function maybe_flush_rewrites()
    {
        // During 'init' WordPress saves the rules later, once all of them are registered. After that
        // (plugin activation) it would save them now, half registered and in the wrong order:
        // bitstream_plugin_activate() saves them itself at the end.
        if (did_action('wp_loaded')) {
            return;
        }

        $state = BITSTREAM_VERSION . ' ' . self::base();
        if (get_option('bitstream_flushed_version') === $state) {
            return;
        }
        flush_rewrite_rules(false);
        update_option('bitstream_flushed_version', $state);

        // Clean up old version-specific options from the database
        foreach (array_keys(wp_load_alloptions()) as $option) {
            if ($option === 'bitstream_permalinks_flushed' || preg_match('/^bitstream_(sw_)?rewrite_flushed_/', $option)) {
                delete_option($option);
            }
        }
    }

    /**
     * Correct what WordPress read from an address:
     * - it takes every address below the base for a bit (or a bit's attachment), so pages under the
     *   feed page, or posts of a category with the same name, would be "not found";
     * - RSS and shortcut addresses of a former base still answer.
     *
     * @param array $query_vars Parsed query vars.
     * @return array
     */
    public function resolve_request($query_vars)
    {
        global $wp;
        $path = isset($wp->request) ? rawurldecode(trim((string) $wp->request, '/')) : '';
        if (strpos($path, '/') === false) {
            return $query_vars;
        }

        if (strpos($path, self::base() . '/') === 0) {
            if (!empty($query_vars['bit']) ? !self::find_bit($query_vars['bit']) : !empty($query_vars['attachment'])) {
                return self::match_without_bits($path) ?: $query_vars;
            }
            // Posts can share the base (a "/notes/%postname%/" structure): WordPress then only looks for posts.
            if (empty($query_vars['bit']) && !empty($query_vars['name'])) {
                $bit = self::find_bit($query_vars['name']);
                if ($bit && $path === self::base() . '/' . rawurldecode($bit->post_name)) {
                    return ['bit' => $bit->post_name, 'post_type' => 'bit', 'name' => $bit->post_name];
                }
            }
            return $query_vars;
        }

        foreach (array_slice(self::bases(), 1) as $base) {
            $base = rawurldecode($base);
            $endpoint = strpos($path, $base . '/') === 0 ? substr($path, strlen($base) + 1) : '';
            if (!isset(self::ENDPOINTS[$endpoint]) || get_page_by_path($path)) {
                continue;
            }
            // The feed made room for the blog: its RSS address now belongs to the blog.
            $blog = (int) get_option('page_for_posts');
            if ($blog && rawurldecode((string) get_page_uri($blog)) === $base) {
                continue;
            }
            return self::ENDPOINTS[$endpoint];
        }

        return $query_vars;
    }

    /** The bit with this slug, or null. */
    private static function find_bit($slug)
    {
        $bit = get_page_by_path(sanitize_title((string) $slug), OBJECT, 'bit');
        return $bit instanceof WP_Post ? $bit : null;
    }

    /**
     * What WordPress would answer at this path if bits did not claim it (see WP::parse_request()).
     *
     * @return array Query vars; empty when nothing matches.
     */
    private static function match_without_bits($path)
    {
        global $wp, $wp_rewrite;
        foreach ((array) $wp_rewrite->wp_rewrite_rules() as $rule => $query) {
            if (strpos($rule, self::base() . '/') === 0 || !preg_match('#^' . $rule . '#', $path, $matches)) {
                continue;
            }
            $query = addslashes((string) preg_replace('!^.+\?!', '', $query));
            parse_str(WP_MatchesMapRegex::apply($query, $matches), $found);
            if (!empty($found['pagename']) && !get_page_by_path($found['pagename'])) {
                continue;
            }
            $found = array_intersect_key($found, array_flip($wp->public_query_vars));
            foreach (get_post_types([], 'objects') as $type) {
                if ($type->query_var && !empty($found[$type->query_var])) {
                    $found['post_type'] = $type->name;
                    $found['name'] = $found[$type->query_var];
                }
            }
            return $found;
        }
        return [];
    }

    /**
     * Where a path below (or at) a former base is now, or '' when it was not BitStream's.
     */
    private static function moved_to($path)
    {
        global $wp_rewrite;
        $path = rawurldecode(trim($path, '/'));
        $front = trim(substr($wp_rewrite->front, strlen($wp_rewrite->root)), '/');
        // Up to 3.4 bits also had the permalink structure's own start (/blog/ before the base).
        $paths = $front !== '' && strpos($path, $front . '/') === 0 ? [$path, substr($path, strlen($front) + 1)] : [$path];

        foreach ($paths as $path) {
            foreach (self::bases() as $base) {
                $base = rawurldecode($base);
                if ($path === $base) {
                    return BitStream_Shortcodes::get_feed_page_url();
                }
                if (strpos($path, $base . '/') !== 0) {
                    continue;
                }
                $rest = explode('/', substr($path, strlen($base) + 1), 2);
                $bit = self::find_bit($rest[0]);
                if (!$bit || (!is_post_publicly_viewable($bit) && !current_user_can('read_post', $bit->ID))) {
                    continue;
                }
                $url = get_permalink($bit);
                // Below a bit: its comment pages, /embed/ and comments feed.
                return isset($rest[1]) && strpos($url, '?') === false ? trailingslashit($url) . $rest[1] . '/' : $url;
            }
        }
        return '';
    }

    /**
     * Send links to a former address on to the current one. Only for addresses where the site has
     * nothing else, so a new page may take the place of the old feed.
     */
    public function redirect_old_address()
    {
        global $wp;
        if (!is_404() || empty($wp->request)) {
            return;
        }
        $url = self::moved_to($wp->request);
        if ($url === '' || rawurldecode(self::relative_path($url)) === rawurldecode(trim($wp->request, '/'))) {
            return;
        }
        if (!empty($_SERVER['QUERY_STRING'])) {
            $url = esc_url_raw($url . (strpos($url, '?') === false ? '?' : '&') . wp_unslash($_SERVER['QUERY_STRING']));
        }
        // Not kept by browsers: a feed moved away and back would send them in circles.
        nocache_headers();
        wp_safe_redirect($url, 301);
        exit;
    }

    /**
     * The current address of a link to a former one (for url_to_postid(), so bits shared before
     * the feed moved are still recognised as this site's own).
     */
    public static function current_url($url)
    {
        $path = self::relative_path($url);
        if ($path === '' || strpos(rawurldecode($path) . '/', self::base() . '/') === 0) {
            return $url;
        }
        $moved = self::moved_to($path);
        return $moved !== '' ? $moved : $url;
    }
}
