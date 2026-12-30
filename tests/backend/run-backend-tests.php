<?php
/**
 * BitStream Backend & Integration Test Runner
 *
 * Runs from the command line inside a WordPress install (npm run test:backend; see CONTRIBUTING.md).
 */

// Command line only: over HTTP this would let anyone run the suite (it creates users and bits).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Load WordPress: WP_LOAD_PATH, or the install this plugin folder sits in (wp-content/plugins/bitstream).
require_once getenv('WP_LOAD_PATH') ?: dirname(__DIR__, 5) . '/wp-load.php';

// How PHP reaches the site itself (inside the container that serves it, plain loopback works).
$bs_internal_url = rtrim(getenv('BITSTREAM_TEST_INTERNAL_URL') ?: 'http://127.0.0.1', '/');

echo "=======================================================\n";
echo " BitStream Backend Integration Test Suite (v4.0.0)\n";
echo "=======================================================\n\n";

$passed = 0;
$failed = 0;

// Users created by the tests (and their bits) are removed even when a test crashes mid-run.
$bs_test_created_users = [];
add_action('user_register', static function ($user_id) use (&$bs_test_created_users) {
    $bs_test_created_users[] = (int) $user_id;
});
register_shutdown_function(static function () use (&$bs_test_created_users) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($bs_test_created_users as $user_id) {
        if (get_userdata($user_id)) {
            wp_delete_user($user_id); // no reassign: their posts go too
        }
    }
});

// Finish indexing hashtags first, as the background job would on a live site.
for ($bs_runs = 0; !BitStream_Hashtags::terms_ready() && $bs_runs < 500; $bs_runs++) {
    wp_clear_scheduled_hook(BitStream_Hashtags::INDEX_HOOK);
    BitStream_Hashtags::index_batch();
}

/** What a function prints. */
function bs_out(callable $print, ...$args)
{
    ob_start();
    $print(...$args);
    return ob_get_clean();
}

function assert_test($description, $condition, $failure_details = '') {
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$description}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$description}\n";
        if ($failure_details) {
            echo "         Details: {$failure_details}\n";
        }
        $failed++;
    }
}

/** BitStream's own source files, folders included ('php', 'js' or both). */
function bs_source_files($type = '')
{
    $files = $type === 'js' ? [] : [BITSTREAM_PLUGIN_PATH . 'bitstream.php'];
    if ($type === '') {
        $files[] = BITSTREAM_PLUGIN_PATH . 'sw.js';
    }
    foreach (['php' => 'includes', 'js' => 'assets/js'] as $ext => $folder) {
        if ($type !== '' && $type !== $ext) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BITSTREAM_PLUGIN_PATH . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === $ext) {
                $files[] = $file->getPathname();
            }
        }
    }
    return $files;
}

/**
 * Register BitStream's styles and scripts again, for the current user (registration depends on
 * who is logged in: writers get the composer's files).
 */
function bs_reregister_assets() {
    foreach (array_keys(wp_styles()->registered) as $handle) {
        if (strpos($handle, 'bitstream-css') === 0 || $handle === 'bitstream-embeds') {
            wp_deregister_style($handle);
        }
    }
    foreach (array_keys(wp_scripts()->registered) as $handle) {
        if (strpos($handle, 'bitstream-') === 0 && $handle !== 'bitstream-block') {
            wp_dequeue_script($handle);
            wp_deregister_script($handle);
        }
    }
    BitStream_Plugin::get_instance()->register_global_assets();
}

function bs_src($rel) {
    $dirs = [
        'includes/class-shortcodes.php' => 'includes/shortcodes/*.php',
        'includes/class-pwa-manager.php' => 'includes/pwa/*.php',
        'includes/class-content-display.php' => 'includes/display/*.php',
        'assets/js/bitstream-composer.js' => 'assets/js/composer/*.js',
        'assets/js/bitstream-timeline.js' => 'assets/js/timeline/*.js',
        'assets/js/bitstream-settings.js' => 'assets/js/settings/*.js',
        'assets/css/bitstream.css' => 'assets/css/bitstream/*.css', // only its parts are left
    ];
    $src = is_file(BITSTREAM_PLUGIN_PATH . $rel) ? (string) file_get_contents(BITSTREAM_PLUGIN_PATH . $rel) : '';
    foreach (isset($dirs[$rel]) ? glob(BITSTREAM_PLUGIN_PATH . $dirs[$rel]) : [] as $file) {
        $src .= "\n" . file_get_contents($file);
    }
    return $src;
}

// -----------------------------------------------------------------------------
// 1. Core Plugin Loading & Constants
// -----------------------------------------------------------------------------
echo "1. Plugin Loading & Constants:\n";
assert_test("Plugin class BitStream_Plugin exists", class_exists('BitStream_Plugin'));
assert_test("Plugin constant BITSTREAM_VERSION is defined", defined('BITSTREAM_VERSION'));
assert_test("Plugin constant BITSTREAM_VERSION is 4.0.0", constant('BITSTREAM_VERSION') === '4.0.0', 'Found: ' . constant('BITSTREAM_VERSION'));
assert_test("Custom Post Type 'bit' is registered", post_type_exists('bit'));
foreach (['BitStream_Client_Data', 'BitStream_Media', 'BitStream_Bit_Media', 'BitStream_Share_Images', 'BitStream_Likes', 'BitStream_Moods', 'BitStream_Composer_Ajax', 'BitStream_Media_Ajax', 'BitStream_Feed_Ajax', 'BitStream_Link_Preview_Ajax', 'BitStream_Rebit_Mappings_Ajax', 'BitStream_Feed_Mobile'] as $bs_cls) {
    assert_test("Class $bs_cls exists", class_exists($bs_cls));
}
assert_test("Class BitStream_Content_Display exists", class_exists('BitStream_Content_Display'));
assert_test("Class BitStream_OG_Fetcher exists", class_exists('BitStream_OG_Fetcher'));
assert_test("Class BitStream_ReBit_Mappings exists", class_exists('BitStream_ReBit_Mappings'));

echo "\n";

// -----------------------------------------------------------------------------
// 2. Hashtag Processing & Regex (Emoji, Punctuation, Lookbehinds)
// -----------------------------------------------------------------------------
echo "2. Hashtag Processing & Lookbehinds:\n";
$hashtags = bitstream_component('hashtags');
$single_bit = bitstream_component('single_bit');

// Set up mock post object so linkify_hashtags activates
$GLOBALS['post'] = (object)[
    'ID'        => 999999,
    'post_type' => 'bit',
];

// Standard hashtag
$text1 = "Hello #world this is great";
$linkified1 = $hashtags->linkify_hashtags($text1);
assert_test("Linkifies standard hashtag #world", strpos($linkified1, 'class="bitstream-hashtag-link"') !== false && strpos($linkified1, 'bitstream_hashtag=world') !== false, "Result: " . $linkified1);

// Hashtag preceded by emoji without space (Fixed in 3.4.0)
$text2 = "Delicious food! 😋#yum";
$linkified2 = $hashtags->linkify_hashtags($text2);
assert_test("Linkifies hashtag preceded by emoji 😋#yum", strpos($linkified2, 'bitstream_hashtag=yum') !== false, "Result: " . $linkified2);

// Hashtag preceded by quote
$text3 = 'A quote "#wisdom" here';
$linkified3 = $hashtags->linkify_hashtags($text3);
assert_test('Linkifies hashtag preceded by quote "#wisdom"', strpos($linkified3, 'bitstream_hashtag=wisdom') !== false, "Result: " . $linkified3);

// Hashtag inside code/entity should not double linkify
$text4 = 'Already linked <a href="#">#test</a>';
$linkified4 = $hashtags->linkify_hashtags($text4);
assert_test("Does not corrupt existing <a> tags", substr_count($linkified4, '<a') === 1, "Result: " . $linkified4);

echo "\n";

// -----------------------------------------------------------------------------
// 3. ReBit Domain Normalization & Mapping CRUD
// -----------------------------------------------------------------------------
echo "3. ReBit Domain Normalization & Mapping:\n";
$mappings = new BitStream_ReBit_Mappings();

// Normalization tests
assert_test("Normalizes https://www.youtube.com/watch?v=123 to youtube.com", $mappings->normalize_domain("https://www.youtube.com/watch?v=123") === 'youtube.com', "Result: " . $mappings->normalize_domain("https://www.youtube.com/watch?v=123"));
assert_test("Normalizes http://instagram.com/p/xyz/ to instagram.com", $mappings->normalize_domain("http://instagram.com/p/xyz/") === 'instagram.com', "Result: " . $mappings->normalize_domain("http://instagram.com/p/xyz/"));
assert_test("Normalizes trailing slash domain.com/ to domain.com", $mappings->normalize_domain("domain.com/") === 'domain.com', "Result: " . $mappings->normalize_domain("domain.com/"));

// Default presets exist
$presets = $mappings->get_rebit_presets();
$preset_domains = array_column($presets, 'domain');
assert_test("Presets contains YouTube", in_array('youtube.com', $preset_domains, true));
assert_test("Presets contains Twitter/X", in_array('twitter.com', $preset_domains, true) || in_array('x.com', $preset_domains, true));
assert_test("Presets contains Instagram", in_array('instagram.com', $preset_domains, true));

// Dynamic path-aware Instagram mapping
$ig_post_map = $mappings->get_mapping_for_domain('instagram.com', 'https://www.instagram.com/p/test123/');
assert_test("Resolves Instagram Post mapping with 'shared a photo' label", $ig_post_map['label'] === 'shared a photo', "Result: " . json_encode($ig_post_map));

$ig_reel_map = $mappings->get_mapping_for_domain('instagram.com', 'https://www.instagram.com/reel/test123/');
assert_test("Resolves Instagram Reel mapping with 'shared a reel' label", $ig_reel_map['label'] === 'shared a reel', "Result: " . json_encode($ig_reel_map));

$ig_story_map = $mappings->get_mapping_for_domain('instagram.com', 'https://www.instagram.com/stories/user/test123/');
assert_test("Resolves Instagram Story mapping with 'shared a story' label", $ig_story_map['label'] === 'shared a story', "Result: " . json_encode($ig_story_map));

echo "\n";

// -----------------------------------------------------------------------------
// 4. OpenGraph Fetcher SSRF Protection & Routing
// -----------------------------------------------------------------------------
echo "4. OpenGraph Fetcher SSRF Protection & Routing:\n";
$og_fetcher = new BitStream_OG_Fetcher();

// Test that SSRF targets are rejected
$ssrf_test_ips = [
    'http://127.0.0.1:8088/secret',
    'http://localhost/admin',
    'http://192.168.1.1/router',
    'http://10.0.0.1/private'
];

foreach ($ssrf_test_ips as $bad_url) {
    if (wp_parse_url($bad_url, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST)) {
        continue; // a test site at http://localhost may read its own pages
    }
    $res = $og_fetcher->fetch_og_data($bad_url);
    assert_test("Rejects SSRF attempt to {$bad_url}", empty($res['title']) || !empty($res['error']), "Result: " . json_encode($res));
}

echo "\n";

// -----------------------------------------------------------------------------
// 5. Likes: one per voter (the AJAX handler is tested in "Audit likes" below)
// -----------------------------------------------------------------------------
echo "5. Likes:\n";
$like_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'Automated test content #testing']);
$like_counts = [
    BitStream_Likes::apply_like($like_bit, 'user_1', true),
    BitStream_Likes::apply_like($like_bit, 'user_1', true),
    BitStream_Likes::apply_like($like_bit, 'anon_test', true),
    BitStream_Likes::apply_like($like_bit, 'user_1', false),
    BitStream_Likes::apply_like($like_bit, 'user_1', false),
];
assert_test("Likes: each voter counts once, and can take the like back once", $like_counts === [1, 1, 2, 1, 1] && (int) get_post_meta($like_bit, '_bitstream_likes', true) === 1 && get_post_meta($like_bit, '_bitstream_like_voter', false) === ['anon_test'], wp_json_encode($like_counts));
wp_delete_post($like_bit, true);

echo "\n";

// -----------------------------------------------------------------------------
// 6. Attachment Usage Scan Optimization (is_attachment_used)
// -----------------------------------------------------------------------------
echo "6. Attachment Usage Scan Verification:\n";
// Create dummy attachment
$attachment_id = wp_insert_attachment([
    'post_title'     => 'Test Attachment',
    'post_mime_type' => 'image/png',
    'guid'           => content_url('uploads/test.png'),
]);

if ($attachment_id > 0) {
    // Verify is_attachment_used returns false when not linked to any post
    $is_used = BitStream_Media::is_attachment_used($attachment_id);
    assert_test("Unlinked attachment is_attachment_used returns false", $is_used === false);

    // Attach to a post
    $post_with_attach = wp_insert_post([
        'post_type'    => 'bit',
        'post_title'   => 'Bit with Attachment',
        'post_content' => 'Bit content with wp-image-' . $attachment_id,
        'post_status'  => 'publish',
        'post_author'  => 1,
    ]);

    $is_used_now = BitStream_Media::is_attachment_used($attachment_id);
    assert_test("Linked attachment is_attachment_used returns true", $is_used_now === true);

    // Exclude the parent post (e.g. during deletion check)
    $is_used_excluded = BitStream_Media::is_attachment_used($attachment_id, [$post_with_attach]);
    assert_test("Attachment excluded parent returns false", $is_used_excluded === false);

    // Many attachments at once (weekly cleanup, Reset): same rules, read in a few queries.
    $usage_ids = [];
    for ($i = 0; $i < 25; $i++) {
        $usage_ids[] = wp_insert_attachment(['post_title' => 'Usage ' . $i, 'post_mime_type' => 'image/png', 'guid' => content_url('uploads/usage-' . $i . '.png')], 'bitstream-usage-' . $i . '-' . wp_generate_password(6, false) . '.png');
    }
    $usage_ids[] = 999999999; // not an attachment: counts as used, never deleted
    $usage_content = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1, 'post_content' => '<img class="wp-image-' . $usage_ids[0] . '" src="x"> ' . wp_get_attachment_url($usage_ids[1]) . '?t=5']);
    $usage_meta = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1, 'post_content' => 'meta only']);
    update_post_meta($usage_meta, '_thumbnail_id', $usage_ids[2]);
    $usage_child = wp_insert_post(['post_type' => 'bit', 'post_status' => 'trash', 'post_author' => 1, 'post_content' => 'parent in the Trash']);
    wp_update_post(['ID' => $usage_ids[3], 'post_parent' => $usage_child]);
    // "wp-image-<id>0" is another attachment, not this one.
    $usage_prefix = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1, 'post_content' => '<img class="wp-image-' . $usage_ids[4] . '0">']);
    $usage_outbox = post_type_exists('ap_outbox') ? wp_insert_post(['post_type' => 'ap_outbox', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'wp-image-' . $usage_ids[5]]) : 0;

    $usage_queries = $wpdb->num_queries;
    $usage_found = BitStream_Media::used_attachment_ids($usage_ids);
    $usage_queries = $wpdb->num_queries - $usage_queries;
    sort($usage_found);
    $usage_expected = [$usage_ids[0], $usage_ids[1], $usage_ids[2], $usage_ids[3], 999999999];
    sort($usage_expected);
    assert_test("Usage check in bulk: content class, file URL, meta value and Trash parent count; others and copies (ActivityPub outbox) do not", $usage_found === $usage_expected, wp_json_encode(array_values(array_diff($usage_found, $usage_expected))) . ' / ' . wp_json_encode(array_values(array_diff($usage_expected, $usage_found))));
    assert_test("Usage check in bulk: a 'wp-image-' class only counts for the exact ID", !in_array($usage_ids[4], $usage_found, true) && BitStream_Media::is_attachment_used($usage_ids[4]) === false);
    assert_test("Usage check in bulk: the same answers one by one", BitStream_Media::is_attachment_used($usage_ids[1]) && BitStream_Media::is_attachment_used($usage_ids[2]) && !BitStream_Media::is_attachment_used($usage_ids[10]) && BitStream_Media::is_attachment_used($usage_ids[0], [$usage_content]) === false);
    assert_test("Usage check in bulk: a handful of queries for 26 attachments", $usage_queries <= 12, "{$usage_queries} queries");

    foreach (array_filter([$usage_content, $usage_meta, $usage_child, $usage_prefix, $usage_outbox]) as $usage_post) {
        wp_delete_post($usage_post, true);
    }
    foreach (array_slice($usage_ids, 0, 25) as $usage_id) {
        wp_delete_attachment($usage_id, true);
    }

    // Clean up
    wp_delete_post($post_with_attach, true);
    wp_delete_attachment($attachment_id, true);
}

echo "\n";

// -----------------------------------------------------------------------------
// 8. Preview Shortcode Verification
// -----------------------------------------------------------------------------
echo "8. Preview Shortcode [bitstream mode=\"preview\"]:\n";
$preview_html = do_shortcode('[bitstream mode="preview" limit="3"]');
assert_test("Preview shortcode outputs bitstream-preview-grid container", strpos($preview_html, 'class="bitstream-preview-grid"') !== false);
assert_test("Preview shortcode enables auto-fill for cap limit", strpos($preview_html, 'data-preview-auto-fill="true"') !== false);
assert_test("Preview shortcode sets max-posts attribute to 3", strpos($preview_html, 'data-preview-max-posts="3"') !== false);
assert_test("Preview mode suppresses admin edit buttons", strpos($preview_html, 'bit-edit') === false);
assert_test("Preview mode suppresses admin delete buttons", strpos($preview_html, 'bit-delete-post') === false);

$exact_html = do_shortcode('[bitstream mode="preview" exact_limit="2"]');
assert_test("Exact limit disables auto-fill", strpos($exact_html, 'data-preview-auto-fill="false"') !== false);

echo "\n";

// -----------------------------------------------------------------------------
// 9. RSS Feeds Generation
// -----------------------------------------------------------------------------
echo "9. RSS Feeds Generation:\n";
assert_test("BitStream_RSS_Feeds class exists", class_exists('BitStream_RSS_Feeds'));

$internal_headers = ['headers' => ['Host' => preg_replace('#^https?://([^/]+).*$#', '$1', home_url())], 'sslverify' => false];

$feed_res = wp_remote_get($bs_internal_url . '/bitstream/feed/', $internal_headers);
$feed_code = wp_remote_retrieve_response_code($feed_res);
$feed_output = wp_remote_retrieve_body($feed_res);

assert_test("All RSS feed returns HTTP 200", $feed_code === 200);
assert_test("RSS feed outputs XML declaration", strpos($feed_output, '<?xml version="1.0"') !== false);
assert_test("RSS feed outputs rss 2.0 namespace", strpos($feed_output, '<rss version="2.0"') !== false);
assert_test("RSS feed contains BitStream channel title", strpos($feed_output, '<title>BitStream') !== false);
assert_test("RSS feed contains atom link", strpos($feed_output, 'atom:link') !== false);
assert_test("RSS feed declares the site's language", strpos($feed_output, '<language>' . get_bloginfo('language') . '</language>') !== false);

// Query bits-only feed
$bits_res = wp_remote_get($bs_internal_url . '/bitstream/feed/bits/', $internal_headers);
$bits_code = wp_remote_retrieve_response_code($bits_res);
$bits_feed = wp_remote_retrieve_body($bits_res);

assert_test("Bits-only RSS feed returns HTTP 200", $bits_code === 200);
assert_test("Bits-only RSS feed generates valid XML", strpos($bits_feed, '<channel>') !== false);

echo "\n";

// -----------------------------------------------------------------------------
// 10. Push Notifications AJAX Endpoint
// -----------------------------------------------------------------------------
echo "10. Push Notifications Endpoint:\n";
$notif_res = wp_remote_get($bs_internal_url . '/wp-admin/admin-ajax.php?action=bitstream_get_latest_notification', $internal_headers);
$notif_code = wp_remote_retrieve_response_code($notif_res);
$notif_body = wp_remote_retrieve_body($notif_res);
$notif_json = json_decode($notif_body, true);

assert_test("get_latest_notification returns HTTP 200", $notif_code === 200);
assert_test("get_latest_notification returns valid JSON", is_array($notif_json));
assert_test("get_latest_notification contains title and body", !empty($notif_json['title']) && !empty($notif_json['body']));
assert_test("get_latest_notification contains URL link", !empty($notif_json['url']) && strpos($notif_json['url'], 'bitstream') !== false);
assert_test("get_latest_notification contains icon and badge", !empty($notif_json['icon']) && !empty($notif_json['badge']));

echo "\n";

// -----------------------------------------------------------------------------
// 11. Bundled Vendor Libraries (tools/vendor/vendor.json -> assets/vendor/)
// -----------------------------------------------------------------------------
echo "11. Bundled Vendor Libraries:\n";
$vendor_json = json_decode(file_get_contents(BITSTREAM_PLUGIN_PATH . 'tools/vendor/vendor.json'), true);
$vendor_libs = isset($vendor_json['libraries']) ? $vendor_json['libraries'] : [];
assert_test("vendor.json lists the bundled libraries", count($vendor_libs) >= 4, 'Found: ' . count($vendor_libs));
foreach ($vendor_libs as $id => $lib) {
    assert_test("vendor-manifest.php matches vendor.json for {$id} ({$lib['version']})", bitstream_vendor($id) === $lib['version'], 'Manifest: ' . bitstream_vendor($id) . ' — run node tools/vendor/sync.mjs');
    $dir = BITSTREAM_PLUGIN_PATH . 'assets/vendor/' . $id . '/';
    $has_license = (bool) glob($dir . 'LICENSE*');
    assert_test("assets/vendor/{$id}/ ships its license file", $has_license);
    foreach ($lib['files'] as $src => $dst) {
        $target = substr($dst, -1) === '/' ? glob($dir . $dst . basename($src)) : (file_exists($dir . $dst) ? [$dir . $dst] : []);
        assert_test("assets/vendor/{$id}/ contains {$src}", !empty($target));
    }
}
do_action('wp_enqueue_scripts');
$tw_face = implode('', (array) wp_styles()->get_data('bitstream-css', 'after'));
assert_test("The Twemoji font is served by the plugin, with its version in the address", strpos($tw_face, bitstream_vendor_url('twemoji', 'twemoji.woff2')) !== false, $tw_face);
$tw_hits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BITSTREAM_PLUGIN_PATH . 'includes', FilesystemIterator::SKIP_DOTS)) as $tw_f) {
    if (strpos((string) file_get_contents($tw_f->getPathname()), 's.w.org') !== false) { $tw_hits[] = $tw_f->getFilename(); }
}
assert_test("Emoji are not loaded from another site", $tw_hits === [], implode(', ', $tw_hits));
$emoji = json_decode(file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/vendor/emoji-data/emoji.json'), true);
assert_test("Trimmed emoji data is present and valid JSON", is_array($emoji) && count($emoji) > 1500, 'Count: ' . (is_array($emoji) ? count($emoji) : 'invalid'));
$fa_icons = json_decode(file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/vendor/fontawesome/icons.json'), true);
assert_test("Font Awesome icon catalogue lists solid, regular and brands icons", is_array($fa_icons) && !empty($fa_icons['solid']) && !empty($fa_icons['regular']) && !empty($fa_icons['brands']));
$localized = BitStream_Client_Data::get_localized_data();
assert_test("Localized data exposes vendor URLs", isset($localized['vendor']['emoji_data'], $localized['vendor']['fa_icons'], $localized['vendor']['html_to_image']));
echo "\n";

// -----------------------------------------------------------------------------
// 12. Font Awesome Provider (site's official plugin vs bundled copy)
// -----------------------------------------------------------------------------
echo "12. Font Awesome Provider:\n";
assert_test("BitStream_Font_Awesome class is loaded", class_exists('BitStream_Font_Awesome'));
$fa_cases = [
    '6.7.2' => true, '7.3.1' => true, '6.5.2' => true, '6.5.1' => false, '5.15.4' => false,
    '6.x' => true, '7.x' => true, '5.x' => false, 'latest' => false, '' => false,
];
foreach ($fa_cases as $v => $expected) {
    assert_test("version_satisfies('{$v}') is " . ($expected ? 'true' : 'false'), BitStream_Font_Awesome::version_satisfies($v) === $expected);
}
$fa_info = BitStream_Font_Awesome::site_info();
$fa_expected_site = $fa_info !== null && BitStream_Font_Awesome::version_satisfies($fa_info['version']);
assert_test("use_site() follows the official plugin's configuration", BitStream_Font_Awesome::use_site() === $fa_expected_site, 'site_info: ' . wp_json_encode($fa_info));
add_filter('bitstream_use_site_font_awesome', '__return_false', 99);
assert_test("bitstream_use_site_font_awesome filter can force the bundled copy", BitStream_Font_Awesome::use_site() === false);
$fa_client = BitStream_Font_Awesome::client_data();
assert_test("client_data() reports the bundled version when forced", $fa_client['source'] === 'bundled' && $fa_client['version'] === bitstream_vendor('fontawesome'));
remove_filter('bitstream_use_site_font_awesome', '__return_false', 99);
// Every icon used in BitStream's code must exist in MIN_VERSION (so the site's Font Awesome can render it)
$fa_added = isset($fa_icons['added']) ? $fa_icons['added'] : [];
$fa_too_new = [];
$fa_scan = bs_source_files();
foreach ($fa_scan as $fa_file) {
    if (preg_match_all('/\\b(?:fa-solid|fa-regular|fa-brands|fas|far|fab)\\s+(fa-[a-z0-9-]+)/', file_get_contents($fa_file), $fa_m)) {
        foreach (array_unique($fa_m[1]) as $fa_name) {
            if (isset($fa_added[$fa_name]) && version_compare($fa_added[$fa_name], BitStream_Font_Awesome::MIN_VERSION, '>')) {
                $fa_too_new[] = $fa_name . ' (' . $fa_added[$fa_name] . ', ' . basename($fa_file) . ')';
            }
        }
    }
}
assert_test("All icons used in code exist in Font Awesome " . BitStream_Font_Awesome::MIN_VERSION, empty($fa_too_new), 'Too new: ' . implode(', ', array_unique($fa_too_new)) . ' — raise MIN_VERSION or pick another icon');
// Icon picker catalogue built from the official plugin's release data (free, Pro and Kit)
$fa_release = ['version' => '6.7.2', 'icons' => [
    ['id' => 'house', 'familyStylesByLicense' => [
        'free' => [['family' => 'classic', 'style' => 'solid']],
        'pro'  => [['family' => 'classic', 'style' => 'solid'], ['family' => 'classic', 'style' => 'light'], ['family' => 'sharp', 'style' => 'solid'], ['family' => 'duotone', 'style' => 'solid']],
    ]],
    ['id' => 'github', 'familyStylesByLicense' => [
        'free' => [['family' => 'classic', 'style' => 'brands']],
        'pro'  => [['family' => 'classic', 'style' => 'brands']],
    ]],
    ['id' => 'pro-only', 'familyStylesByLicense' => ['free' => [], 'pro' => [['family' => 'classic', 'style' => 'thin']]]],
]];
$fa_free_cat = BitStream_Font_Awesome::build_catalogue($fa_release, false);
assert_test("Free catalogue lists only free icons", array_column($fa_free_cat['icons'], 0) === ['github', 'house'], wp_json_encode($fa_free_cat['icons']));
assert_test("Free catalogue puts Brands before Solid", array_column($fa_free_cat['styles'], 2) === ['fa-brands', 'fa-solid'], wp_json_encode($fa_free_cat['styles']));
$fa_pro_cat = BitStream_Font_Awesome::build_catalogue($fa_release, true, ['my-logo']);
assert_test("Pro catalogue includes Pro-only icons and styles", in_array('pro-only', array_column($fa_pro_cat['icons'], 0), true) && in_array('fa-sharp fa-solid', array_column($fa_pro_cat['styles'], 2), true) && in_array('fa-duotone', array_column($fa_pro_cat['styles'], 2), true), wp_json_encode($fa_pro_cat['styles']));
assert_test("Pro catalogue orders classic before sharp and duotone", array_column($fa_pro_cat['styles'], 0) === ['classic/brands', 'classic/solid', 'classic/light', 'classic/thin', 'duotone/solid', 'sharp/solid'], wp_json_encode(array_column($fa_pro_cat['styles'], 0)));
assert_test("Catalogue carries Kit icon names", $fa_pro_cat['kit'] === ['my-logo'] && $fa_pro_cat['pro'] === true && $fa_pro_cat['version'] === '6.7.2');
assert_test("style_prefix() builds family/style classes", BitStream_Font_Awesome::style_prefix('classic', 'light') === 'fa-light' && BitStream_Font_Awesome::style_prefix('sharp-duotone', 'thin') === 'fa-sharp-duotone fa-thin');
assert_test("style_label() names family and style", BitStream_Font_Awesome::style_label('sharp-duotone', 'solid') === 'Sharp Duotone Solid' && BitStream_Font_Awesome::style_label('classic', 'regular') === 'Regular');
if ($fa_info) {
    $fa_site_cat = BitStream_Font_Awesome::site_catalogue();
    assert_test("site_catalogue() returns the site's icons", is_array($fa_site_cat) && count($fa_site_cat['icons']) > 1000 && $fa_site_cat['version'] === $fa_info['version'], is_wp_error($fa_site_cat) ? $fa_site_cat->get_error_message() : '');
}
assert_test("Outdated Font Awesome notice only shows when the site's version is too old", (BitStream_Font_Awesome::outdated_notice_message() === null) === ($fa_info === null || BitStream_Font_Awesome::version_satisfies($fa_info['version'])));
echo "  (official Font Awesome plugin " . ($fa_info ? "active: {$fa_info['version']}, {$fa_info['technology']}" . ($fa_info['pro'] ? ', Pro' : '') . ($fa_info['kit'] ? ', Kit' : '') : 'not active') . " → using " . (BitStream_Font_Awesome::use_site() ? 'site' : 'bundled') . " Font Awesome)\n";
echo "\n";

// -----------------------------------------------------------------------------
// 13. Release Channel Branding (opt-in constants only, never the host name)
// -----------------------------------------------------------------------------
echo "13. Release Channel Branding:\n";
$rc_expected = (defined('BITSTREAM_NIGHTLY') && BITSTREAM_NIGHTLY) ? 'nightly' : ((defined('BITSTREAM_BETA') && BITSTREAM_BETA) ? 'beta' : '');
$rc_saved_host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : null;
$rc_saved_name = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : null;
foreach (['alphabeta.blog', 'nightly-news.example', 'example.com'] as $rc_host) {
    $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = $rc_host;
    assert_test("release_channel() ignores host '{$rc_host}'", BitStream_PWA_Manager::release_channel() === $rc_expected);
}
if ($rc_saved_host === null) { unset($_SERVER['HTTP_HOST']); } else { $_SERVER['HTTP_HOST'] = $rc_saved_host; }
if ($rc_saved_name === null) { unset($_SERVER['SERVER_NAME']); } else { $_SERVER['SERVER_NAME'] = $rc_saved_name; }
$rc_brand = BitStream_PWA_Manager::branding();
assert_test("branding() follows release_channel()", $rc_brand['channel'] === $rc_expected && $rc_brand['name'] === ($rc_expected === 'nightly' ? 'BitStream Nightly' : 'BitStream') && $rc_brand['app_name'] === ($rc_expected === 'beta' ? 'BS BETA' : $rc_brand['name']) && $rc_brand['logo_192'] === ($rc_expected === 'nightly' ? 'logo_nightly_192.png' : 'logo_192.png') && BitStream_Embed_Renderer::logo_url() === BITSTREAM_PLUGIN_URL . 'assets/images/' . $rc_brand['logo_svg'], wp_json_encode($rc_brand));
// No personal or development hosts in shipped code: the test site's own host, plus any listed in
// BITSTREAM_TEST_PRIVATE_HOSTS (comma-separated).
$rc_private_hosts = array_filter(array_map('trim', array_merge(
    [(string) wp_parse_url(home_url(), PHP_URL_HOST)],
    explode(',', (string) getenv('BITSTREAM_TEST_PRIVATE_HOSTS'))
)));
$rc_private_hosts = array_diff($rc_private_hosts, ['localhost', '127.0.0.1']);
$rc_leaks = [];
foreach (bs_source_files() as $rc_file) {
    $rc_code = file_get_contents($rc_file);
    foreach ($rc_private_hosts as $rc_private_host) {
        if (stripos($rc_code, $rc_private_host) !== false) {
            $rc_leaks[] = basename($rc_file) . ' (' . $rc_private_host . ')';
        }
    }
}
assert_test("Shipped code contains no development host names", empty($rc_leaks), 'Found in: ' . implode(', ', $rc_leaks));
echo "\n";

// -----------------------------------------------------------------------------
// 14. Social Embeds (providers, cards, storage, rendering, bit API)
// -----------------------------------------------------------------------------
echo "14. Social Embeds:\n";
$fx = function ($name) {
    return json_decode(file_get_contents(__DIR__ . '/fixtures/embeds/' . $name . '.json'), true);
};

// URL matching: each URL goes to the right provider
$em_routes = [
    'https://x.com/jack/status/20' => 'BitStream_Embed_Provider_X',
    'https://twitter.com/i/web/status/1585341984679469056' => 'BitStream_Embed_Provider_X',
    'https://fxtwitter.com/elonmusk/status/1585341984679469056?s=20' => 'BitStream_Embed_Provider_X',
    'https://bsky.app/profile/bsky.app/post/3l6oveex3ii2l' => 'BitStream_Embed_Provider_Bluesky',
    'https://bsky.app/profile/did:plc:z72i7hdynmk6r22z27h6tvur/post/3l6oveex3ii2l' => 'BitStream_Embed_Provider_Bluesky',
    'https://mastodon.social/@Mastodon/117746010667745733' => 'BitStream_Embed_Provider_Mastodon',
    'https://fosstodon.org/@someone@mastodon.social/113000000000000000' => 'BitStream_Embed_Provider_Mastodon',
    'https://example.social/users/alice/statuses/113000000000000000' => 'BitStream_Embed_Provider_Mastodon',
    'https://pleroma.example/notice/AbCdEfGhIjKlMnOp12' => 'BitStream_Embed_Provider_Mastodon',
    'https://www.instagram.com/p/DUtJS9QEt0z/' => 'BitStream_Embed_Provider_Instagram',
    'https://www.instagram.com/reel/DdHm9Ivi7rv/?igsh=abc' => 'BitStream_Embed_Provider_Instagram',
    'https://www.instagram.com/nasa/p/DUtJS9QEt0z/' => 'BitStream_Embed_Provider_Instagram',
    'https://www.instagram.com/stories/nasa/3781234567890123456/' => 'BitStream_Embed_Provider_Instagram',
    'https://www.instagram.com/stories/highlights/17900000000000000/' => null,
    'https://www.threads.com/@zuck/post/C89oeSORn81' => 'BitStream_Embed_Provider_Threads',
    'https://www.threads.net/@zuck/post/C89oeSORn81' => 'BitStream_Embed_Provider_Threads',
    'https://www.tiktok.com/@scout2015/video/6718335390845095173' => 'BitStream_Embed_Provider_TikTok',
    'https://vm.tiktok.com/ZMabcdef/' => 'BitStream_Embed_Provider_TikTok',
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ' => 'BitStream_Embed_Provider_OEmbed',
    'https://youtu.be/dQw4w9WgXcQ' => 'BitStream_Embed_Provider_OEmbed',
    'https://www.youtube.com/shorts/dQw4w9WgXcQ' => 'BitStream_Embed_Provider_OEmbed',
    'https://vimeo.com/76979871' => 'BitStream_Embed_Provider_OEmbed',
    'https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC' => 'BitStream_Embed_Provider_OEmbed',
    'https://soundcloud.com/forss/flickermood' => 'BitStream_Embed_Provider_OEmbed',
    'https://another-bitstream.example/bitstream/?highlight_bit=42' => 'BitStream_Embed_Provider_BitStream',
    'https://wordpress.org/news/' => null,
    'https://x.com/jack' => null,
    'https://www.instagram.com/nasa/' => null,
    'https://www.youtube.com/@NASA' => null,
    'https://example.com/@user/12345' => 'BitStream_Embed_Provider_Mastodon',
];
foreach ($em_routes as $em_url => $em_class) {
    $em_got = BitStream_Embeds::provider_for($em_url);
    assert_test("Routes {$em_url} → " . ($em_class ?: 'link card'), $em_got === $em_class, 'Got: ' . var_export($em_got, true));
}
assert_test("YouTube id from youtu.be / shorts / watch", BitStream_Embed_Provider_OEmbed::youtube_id('https://youtu.be/dQw4w9WgXcQ?t=3') === 'dQw4w9WgXcQ' && BitStream_Embed_Provider_OEmbed::youtube_id('https://m.youtube.com/watch?v=dQw4w9WgXcQ&list=x') === 'dQw4w9WgXcQ');

// X (FxTwitter v2)
$em_x = BitStream_Embeds::normalize(BitStream_Embed_Provider_X::parse_status($fx('x-text')['status']));
assert_test("X: author name, handle and network", $em_x['author']['handle'] === '@jack' && $em_x['network'] === 'X' && $em_x['author']['name'] !== '');
assert_test("X: text and timestamp", $em_x['text'] === 'just setting up my twttr' && $em_x['created_at'] > 1140000000 && $em_x['created_at'] < 1150000000);
assert_test("X: bigger avatar requested", strpos($em_x['author']['avatar'], '_normal') === false);
$em_xm = BitStream_Embeds::normalize(BitStream_Embed_Provider_X::parse_status($fx('x-media')['status']));
assert_test("X: video media with poster", count($em_xm['media']) === 1 && $em_xm['media'][0]['type'] === 'video' && $em_xm['media'][0]['thumb'] !== '');
assert_test("X: no expiry for X media", $em_xm['expires_at'] === 0);

// Bluesky
$em_b = BitStream_Embeds::normalize(BitStream_Embed_Provider_Bluesky::parse_post($fx('bsky-images-view')));
assert_test("Bluesky: images with alt text and size", count($em_b['media']) >= 1 && $em_b['media'][0]['type'] === 'image' && $em_b['media'][0]['width'] > 0);
assert_test("Bluesky: handle and canonical URL", strpos($em_b['author']['handle'], '@') === 0 && strpos($em_b['url'], 'https://bsky.app/profile/') === 0);
$em_bv = BitStream_Embeds::normalize(BitStream_Embed_Provider_Bluesky::parse_post($fx('bsky-video-view')));
assert_test("Bluesky: video (HLS) with thumbnail", $em_bv['media'][0]['type'] === 'video' && $em_bv['media'][0]['thumb'] !== '');
$em_be = BitStream_Embeds::normalize(BitStream_Embed_Provider_Bluesky::parse_post($fx('bsky-external-view')));
assert_test("Bluesky: external link card", !empty($em_be['link']['url']));
$em_bq = BitStream_Embeds::normalize(BitStream_Embed_Provider_Bluesky::parse_post($fx('bsky-record-view')));
assert_test("Bluesky: quoted post", !empty($em_bq['quote']['author']['handle']) && empty($em_bq['quote']['quote']));
$em_facets = BitStream_Embed_Provider_Bluesky::text_to_html("héllo @alice.bsky.social see #tag", [
    ['index' => ['byteStart' => 7, 'byteEnd' => 25], 'features' => [['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:abc']]],
    ['index' => ['byteStart' => 30, 'byteEnd' => 34], 'features' => [['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'tag']]],
]);
assert_test("Bluesky: facets use byte offsets (multibyte safe)", strpos($em_facets, '>@alice.bsky.social</a>') !== false && strpos($em_facets, '>#tag</a>') !== false, $em_facets);

// Mastodon
$em_m = BitStream_Embeds::normalize(BitStream_Embed_Provider_Mastodon::parse_status($fx('masto-media'), 'mastodon.social'));
assert_test("Mastodon: full handle and server as network", $em_m['author']['handle'] === '@Mastodon@mastodon.social' && $em_m['network'] === 'mastodon.social');
assert_test("Mastodon: invisible URL parts stripped, links open safely", strpos($em_m['html'], 'invisible') === false && strpos($em_m['html'], 'rel="noopener noreferrer nofollow"') !== false);
assert_test("Mastodon: image with description", $em_m['media'][0]['type'] === 'image' && $em_m['media'][0]['alt'] !== '');

// Instagram via fixers
$em_ig = BitStream_Embeds::normalize(BitStream_Embed_Provider_Instagram::from_status($fx('ig-fxinstagram'), 'fxinstagram'));
assert_test("Instagram (fxinstagram): name, handle, carousel", $em_ig['author']['name'] === 'NASA' && $em_ig['author']['handle'] === '@nasa' && count($em_ig['media']) === 3);
assert_test("Instagram: like/comment counts removed", strpos($em_ig['html'], '215.5K') === false && strpos($em_ig['text'], '❤') === false, mb_substr($em_ig['text'], -80));
parse_str((string) wp_parse_url($fx('ig-fxinstagram')['media_attachments'][0]['url'], PHP_URL_QUERY), $em_q);
$em_min_oe = PHP_INT_MAX;
foreach ($fx('ig-fxinstagram')['media_attachments'] as $em_a) { parse_str((string) wp_parse_url($em_a['url'], PHP_URL_QUERY), $em_q); $em_min_oe = min($em_min_oe, hexdec($em_q['oe'])); }
parse_str((string) wp_parse_url($fx('ig-fxinstagram')['account']['avatar'], PHP_URL_QUERY), $em_q);
$em_min_oe = min($em_min_oe, hexdec($em_q['oe']));
assert_test("Instagram: expiry read from signed CDN links (minus 1h)", $em_ig['expires_at'] === $em_min_oe - HOUR_IN_SECONDS, $em_ig['expires_at'] . ' vs ' . ($em_min_oe - HOUR_IN_SECONDS));
$em_fe = BitStream_Embeds::normalize(BitStream_Embed_Provider_Instagram::from_status($fx('ig-fixembed'), 'fixembed'));
assert_test("Instagram (FixEmbed): counts removed, truncation shown as ellipsis", strpos($em_fe['html'], '755') === false && strpos($em_fe['text'], '…') !== false && strpos($em_fe['text'], '...') === false, $em_fe['text']);
assert_test("FixEmbed status id encodes the URL", BitStream_Embed_Provider_Instagram::fixembed_id('https://www.instagram.com/p/DUtJS9QEt0z/?fixembed_activity=26') === $fx('ig-fixembed')['id']);
assert_test("Instagram: story URL parsed as [stories, id, user]", BitStream_Embed_Provider_Instagram::parse_url('https://www.instagram.com/stories/nasa/3781234567890123456/?igsh=x') === ['stories', '3781234567890123456', 'nasa']);
assert_test("Instagram: reel URLs normalised to /reel/", BitStream_Embed_Provider_Instagram::parse_url('https://www.instagram.com/reels/DdHm9Ivi7rv/')[0] === 'reel');
$em_story = BitStream_Embeds::normalize(BitStream_Embed_Provider_Instagram::story_card('nasa', 'https://www.instagram.com/stories/nasa/1/', '<meta property="og:title" content="NASA (@nasa)"><meta property="og:image" content="https://fxinstagram.com/__profile-avatar/nasa/v2.gif">'));
assert_test("Instagram: story card shows the account and links to the story", $em_story['author']['name'] === 'NASA' && $em_story['author']['handle'] === '@nasa' && strpos($em_story['author']['avatar'], 'fxinstagram.com') !== false && $em_story['link']['url'] === 'https://www.instagram.com/stories/nasa/1/');
$em_story2 = BitStream_Embed_Provider_Instagram::story_card('nasa', 'https://www.instagram.com/stories/nasa/1/', null);
assert_test("Instagram: story card works without profile data", $em_story2['author']['name'] === 'nasa' && $em_story2['author']['avatar'] === '');
assert_test("TikTok x-expires is detected", BitStream_Embeds::detect_expiry(['media' => [['url' => 'https://p16.tiktokcdn.com/a.jpg?x-expires=1900000000&x-signature=z']]]) === 1900000000 - HOUR_IN_SECONDS);

// Players
$em_yt = BitStream_Embeds::normalize(BitStream_Embed_Provider_OEmbed::parse('youtube', 'https://youtu.be/dQw4w9WgXcQ', ['title' => 'Video', 'author_name' => 'Rick']));
assert_test("YouTube: privacy-enhanced player and thumbnail without network access", strpos($em_yt['player']['src'], 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ') === 0 && strpos($em_yt['player']['thumb'], 'i.ytimg.com') !== false);
$em_sp = BitStream_Embeds::normalize(BitStream_Embed_Provider_OEmbed::parse('spotify', 'https://open.spotify.com/track/x', ['title' => 'Song', 'html' => '<iframe src="https://open.spotify.com/embed/track/x"></iframe>']));
assert_test("Spotify: audio player sized for a track", $em_sp['type'] === 'audio' && $em_sp['player']['kind'] === 'audio' && $em_sp['player']['height'] === 152);

// Sanitizing
$em_bad = BitStream_Embeds::normalize([
    'provider' => 'x', 'url' => 'javascript:alert(1)',
    'html' => '<p onclick="x()">Hi <script>alert(1)</script><a href="javascript:alert(1)">bad</a> <a href="https://ok.example">ok</a><img src=x onerror=alert(1)></p>',
    'author' => ['name' => '<b>Bob</b>', 'avatar' => 'data:image/png;base64,AAAA'],
    'media' => array_fill(0, 15, ['type' => 'image', 'url' => 'https://img.example/a.jpg']),
    'icon' => 'fa-brands fa-x-twitter"><script>',
]);
assert_test("Sanitizing: scripts, handlers and unsafe URLs removed", strpos($em_bad['html'], '<script') === false && strpos($em_bad['html'], 'onclick') === false && strpos($em_bad['html'], 'javascript:') === false && strpos($em_bad['html'], '<img') === false, $em_bad['html']);
assert_test("Sanitizing: card URL, avatar and author name cleaned", $em_bad['url'] === '' && $em_bad['author']['avatar'] === '' && $em_bad['author']['name'] === 'Bob');
assert_test("Sanitizing: media capped at 10 and icon classes safe", count($em_bad['media']) === 10 && strpos($em_bad['icon'], '<') === false && strpos($em_bad['icon'], '"') === false);

// Storage, rendering and refresh
$em_post = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'Embed storage test']);
update_post_meta($em_post, 'bitstream_rebit_url', 'https://mastodon.social/@Mastodon/117746010667745733');
BitStream_Embeds::attach_to_post($em_post, 'https://mastodon.social/@Mastodon/117746010667745733', $em_m);
assert_test("Storage: card saved with summary meta for feeds", BitStream_Embeds::get_post_card($em_post)['provider'] === 'mastodon' && get_post_meta($em_post, '_bitstream_og_title', true) === 'Mastodon (@Mastodon@mastodon.social) on mastodon.social');
$em_html = bs_out(['BitStream_Content_Display', 'print_rebit_section'], $em_post);
assert_test("Rendering: unified card with label, author and media", strpos($em_html, 'bit-rebit-label') !== false && strpos($em_html, 'bs-embed--mastodon') !== false && strpos($em_html, 'bs-embed-media-item') !== false);
assert_test("Rendering: no like/repost counts", stripos($em_html, 'favourites') === false && strpos($em_html, '243') === false);
BitStream_Embeds::attach_to_post($em_post, 'https://www.instagram.com/p/DUtJS9QEt0z/', array_merge($em_ig, ['expires_at' => time() - 60]));
wp_clear_scheduled_hook(BitStream_Embeds::REFRESH_HOOK, [$em_post]);
bs_out(['BitStream_Content_Display', 'print_rebit_section'], $em_post);
assert_test("Expired media schedules a background refresh", (bool) wp_next_scheduled(BitStream_Embeds::REFRESH_HOOK, [$em_post]));
wp_clear_scheduled_hook(BitStream_Embeds::REFRESH_HOOK, [$em_post]);
$em_yt_html = BitStream_Embed_Renderer::card($em_yt);
assert_test("Players load on click (no iframe in markup)", strpos($em_yt_html, '<iframe') === false && strpos($em_yt_html, 'data-src="https://www.youtube-nocookie.com/embed/') !== false && strpos($em_yt_html, 'bs-embed-player-start') !== false);

// BitStream ↔ BitStream
$em_api = rest_do_request(new WP_REST_Request('GET', '/bitstream/v1/bits/' . $em_post));
$em_api_data = $em_api->get_data();
assert_test("Bit API: published bit returns public data", $em_api->get_status() === 200 && $em_api_data['id'] === $em_post && !empty($em_api_data['author']['name']) && isset($em_api_data['site']['name']));
assert_test("Bit API: never exposes email or private meta", strpos(wp_json_encode($em_api_data), '@') === false || strpos(wp_json_encode($em_api_data), get_userdata(1)->user_email) === false);
$em_draft = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_author' => 1, 'post_content' => 'Secret draft']);
assert_test("Bit API: drafts are not exposed", rest_do_request(new WP_REST_Request('GET', '/bitstream/v1/bits/' . $em_draft))->get_status() === 404);
$_GET['highlight_bit'] = $em_post;
ob_start(); (new BitStream_Bit_API())->discovery_link(); $em_link = ob_get_clean();
unset($_GET['highlight_bit']);
assert_test("Discovery link printed for highlighted bits", strpos($em_link, 'application/vnd.bitstream.bit+json') !== false && strpos($em_link, '/bitstream/v1/bits/' . $em_post) !== false);
$em_local_url = BitStream_Bit_API::bit_url($em_post);
assert_test("Local bit URL is recognised", BitStream_Embed_Provider_BitStream::local_id($em_local_url) === $em_post);
$em_local = BitStream_Embeds::fetch_card($em_local_url, true);
assert_test("Local bit rebit card renders live by id", is_array($em_local) && ($em_local['local_id'] ?? 0) === $em_post);
$em_remote = BitStream_Embeds::normalize(BitStream_Embed_Provider_BitStream::parse($em_api_data));
assert_test("Remote bit data parses into a card", $em_remote['provider'] === 'bitstream' && $em_remote['author']['name'] !== '' && strpos($em_remote['html'], 'Embed storage test') !== false);
$em_plain = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'Plain bit']);
$em_plain_label = BitStream_Embed_Renderer::label(BitStream_Embeds::fetch_card(BitStream_Bit_API::bit_url($em_plain), true), BitStream_Bit_API::bit_url($em_plain));
assert_test("Label: sharing a plain bit says 'shared a bit' with BitStream's logo", strpos($em_plain_label, 'shared a bit') !== false && strpos($em_plain_label, 'shared a rebit') === false && preg_match('#<img class="bs-embed-logo" src="[^"]+/assets/images/bitstream(-nightly)?\.svg"#', $em_plain_label) && strpos($em_plain_label, '<i ') === false, $em_plain_label);
$em_rebit_label = BitStream_Embed_Renderer::label($em_local, $em_local_url);
assert_test("Label: sharing a rebit says 'shared a rebit'", strpos($em_rebit_label, 'shared a rebit') !== false, $em_rebit_label);
assert_test("Remote bit labels: bit vs rebit", BitStream_Embed_Provider_BitStream::parse(BitStream_Bit_API::bit_data($em_plain))['label'] === 'shared a bit' && $em_remote['label'] === 'shared a rebit');
wp_delete_post($em_plain, true);
assert_test("Draft bit URL is not treated as local", BitStream_Embed_Provider_BitStream::local_id(BitStream_Bit_API::bit_url($em_draft)) === 0);

// Blog posts and articles
$fxp = function ($name) {
    return file_get_contents(__DIR__ . '/fixtures/embeds/' . $name);
};
$ar = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::from_page('https://wordpress.org/news/2024/11/wordpress-6-7-rollins/', $fxp('article-wporg.html'), false));
assert_test("Article: WordPress page parses (title, site, date, cover, icon)", $ar['type'] === 'article' && $ar['title'] === 'WordPress 6.7 “Rollins”' && $ar['network'] === 'WordPress News' && $ar['created_at'] > 0 && !empty($ar['media'][0]['url']) && $ar['site_icon'] !== '', wp_json_encode($ar));
assert_test("Article: WordPress sites are labelled as blog posts with the WordPress icon", $ar['label'] === 'shared a blog post' && $ar['icon'] === 'fa-brands fa-wordpress' && $ar['via'] === 'wordpress');
assert_test("Article: WordPress REST link found on the page", BitStream_Embed_Provider_Article::wp_rest_link($fxp('article-wporg.html'), 'https://wordpress.org/news/2024/11/wordpress-6-7-rollins/') === 'https://wordpress.org/news/wp-json/wp/v2/posts/18066');
assert_test("Article: REST link on another host is ignored", BitStream_Embed_Provider_Article::wp_rest_link('<link rel="alternate" type="application/json" href="https://evil.example/wp-json/wp/v2/posts/1">', 'https://blog.example/post/') === '');
$ar_rest = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::apply_wp_post($ar, $fx('article-wporg-rest')));
assert_test("Article: REST post adds author, avatar, featured image and reading time", $ar_rest['author']['name'] === 'Matt Mullenweg' && strpos($ar_rest['author']['avatar'], 'gravatar.com') !== false && $ar_rest['media'][0]['width'] > 0 && $ar_rest['minutes'] === 4 && strpos($ar_rest['text'], 'Rollins') !== false, wp_json_encode($ar_rest));
$ar_bl = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::from_page('https://blogger.googleblog.com/2020/05/a-better-blogger-experience-on-web.html', $fxp('article-blogger.html')));
assert_test("Article: Blogger post (generator + itemprop date)", $ar_bl['icon'] === 'fa-brands fa-blogger-b' && $ar_bl['label'] === 'shared a blog post' && gmdate('Y', $ar_bl['created_at']) === '2020' && $ar_bl['network'] === 'Official Blogger Blog', wp_json_encode($ar_bl));
$ar_gh = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::from_page('https://www.platformer.news/australia-teen-social-media-ban-report/', $fxp('article-ghost.html')));
assert_test("Article: Ghost post (JSON-LD author, Ghost detected)", $ar_gh['via'] === 'ghost' && $ar_gh['author']['name'] === 'Casey Newton' && $ar_gh['label'] === 'shared a blog post' && $ar_gh['icon'] === 'fa-solid fa-newspaper', wp_json_encode($ar_gh));
$ar_ss = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::from_page('https://www.noahpinion.blog/p/whats-the-purpose-of-banning-chinese', $fxp('article-substack.html')));
assert_test("Article: Substack on a custom domain (site name from JSON-LD publisher)", $ar_ss['via'] === 'substack' && $ar_ss['network'] === 'Noahpinion' && $ar_ss['author']['name'] === 'Noah Smith' && $ar_ss['label'] === 'shared a blog post', wp_json_encode($ar_ss));
$ar_wc = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::from_page('https://wordpress.com/blog/2024/11/12/wordpress-6-7/', $fxp('article-wpcom.html')));
assert_test("Article: WordPress.com post", $ar_wc['via'] === 'wordpress' && $ar_wc['title'] !== '' && $ar_wc['author']['name'] !== '', wp_json_encode($ar_wc));
assert_test("Article: home pages are not articles", BitStream_Embed_Provider_Article::from_page('https://www.platformer.news/', $fxp('article-home.html')) === null);
assert_test("Article: pages without article metadata stay link cards", BitStream_Embed_Provider_Article::from_page('https://example.com/about/', '<html><head><meta property="og:type" content="website"><meta property="og:title" content="About"></head></html>') === null);
$ar_news = BitStream_Embed_Provider_Article::from_page('https://news.example/2026/story', '<html><head><meta property="og:title" content="Story"></head><script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"NewsArticle","@id":"#a","headline":"Story","author":{"@id":"#p"},"datePublished":"2026-01-02T03:04:05Z","image":{"@type":"ImageObject","url":"/img.jpg"}},{"@type":"Person","@id":"#p","name":"Reporter"}]}</script></html>');
assert_test("Article: news sites say 'shared an article'; JSON-LD @id references and relative images resolve", $ar_news['label'] === 'shared an article' && $ar_news['author']['name'] === 'Reporter' && $ar_news['media'][0]['url'] === 'https://news.example/img.jpg' && $ar_news['network'] === 'news.example', wp_json_encode($ar_news));
assert_test("Article: Medium URLs are routed (post id from the slug)", BitStream_Embeds::provider_for('https://ev.medium.com/making-social-social-again-0126fa5c6ce8') === 'BitStream_Embed_Provider_Article' && BitStream_Embed_Provider_Article::medium_post_id('https://medium.com/@ev/making-social-social-again-0126fa5c6ce8?source=x') === '0126fa5c6ce8' && BitStream_Embeds::provider_for('https://medium.com/@ev') === null);
assert_test("Article: Medium feeds for users, subdomains and publications", BitStream_Embed_Provider_Article::medium_feeds('https://medium.com/@ev/a-0126fa5c6ce8') === ['https://medium.com/feed/@ev'] && BitStream_Embed_Provider_Article::medium_feeds('https://medium.com/some-pub/a-0126fa5c6ce8') === ['https://medium.com/feed/some-pub'] && BitStream_Embed_Provider_Article::medium_feeds('https://ev.medium.com/a-0126fa5c6ce8')[0] === 'https://ev.medium.com/feed');
$ar_md = BitStream_Embeds::normalize(BitStream_Embed_Provider_Article::parse_medium_feed($fxp('medium-feed.xml'), '0126fa5c6ce8'));
assert_test("Article: Medium post read from the RSS feed", $ar_md['title'] === 'Making “Social” Social Again' && $ar_md['author']['name'] === 'Ev Williams' && $ar_md['network'] === 'Medium' && $ar_md['icon'] === 'fa-brands fa-medium' && !empty($ar_md['media'][0]['url']) && $ar_md['minutes'] > 0 && $ar_md['url'] === 'https://ev.medium.com/making-social-social-again-0126fa5c6ce8' && strpos($ar_md['text'], 'Announcing') === false, wp_json_encode($ar_md));
assert_test("Article: Medium post missing from the feed", BitStream_Embed_Provider_Article::parse_medium_feed($fxp('medium-feed.xml'), 'ffffffffffff') === null && BitStream_Embed_Provider_Article::medium_fallback('https://medium.com/@ev/an-old-story-ffffffffffff')['title'] === 'An old story');
$ar_html = BitStream_Embed_Renderer::card($ar_rest);
assert_test("Article: renders cover, site, title, excerpt and byline in one link", strpos($ar_html, 'bs-embed--type-article') !== false && substr_count($ar_html, '<a ') === 1 && strpos($ar_html, 'bs-embed-article-cover') !== false && strpos($ar_html, 'bs-embed-article-site-icon') !== false && strpos($ar_html, 'Matt Mullenweg') !== false && strpos($ar_html, '4 min read') !== false, $ar_html);
$ar_evil = BitStream_Embeds::normalize(['provider' => 'article', 'type' => 'article', 'url' => 'https://x.example/p', 'title' => '<script>alert(1)</script>Hi', 'site_icon' => 'javascript:alert(1)', 'minutes' => -3]);
assert_test("Article: fields are sanitized", strpos(BitStream_Embed_Renderer::card($ar_evil), '<script') === false && $ar_evil['site_icon'] === '' && $ar_evil['minutes'] === 0);
$ar_post = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_author' => 1, 'post_title' => 'Local blog post test', 'post_content' => '<p>First paragraph.</p><ul><li>One</li><li>Two</li></ul>']);
$ar_local = BitStream_Embeds::fetch_card(get_permalink($ar_post), true);
assert_test("Article: posts on this site are built from WordPress", is_array($ar_local) && $ar_local['provider'] === 'article' && ($ar_local['local_post'] ?? 0) === $ar_post && $ar_local['title'] === 'Local blog post test' && $ar_local['text'] === 'First paragraph. One Two', wp_json_encode($ar_local));
wp_update_post(['ID' => $ar_post, 'post_title' => 'Renamed blog post']);
$ar_rebit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'Article rebit']);
update_post_meta($ar_rebit, 'bitstream_rebit_url', get_permalink($ar_post));
BitStream_Embeds::attach_to_post($ar_rebit, get_permalink($ar_post), $ar_local);
$ar_section = bs_out(['BitStream_Content_Display', 'print_rebit_section'], $ar_rebit);
assert_test("Article: local posts render live (edited title shows)", strpos($ar_section, 'Renamed blog post') !== false && strpos($ar_section, 'shared a blog post') !== false, $ar_section);
wp_update_post(['ID' => $ar_post, 'post_status' => 'draft']);
assert_test("Article: unpublished posts on this site are not embedded", BitStream_Embed_Provider_Article::local_post_id(get_permalink($ar_post)) === 0);
wp_delete_post($ar_rebit, true);
wp_delete_post($ar_post, true);
$ar_page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_author' => 1, 'post_title' => 'A page']);
assert_test("Article: pages on this site are not blog posts", BitStream_Embed_Provider_Article::local_post_id(get_permalink($ar_page)) === 0);
wp_delete_post($ar_page, true);
set_transient('bitstream_embed_miss_' . md5('https://plain.example/thing'), 1, 60);
assert_test("Article: pages known not to be articles aren't fetched again", BitStream_Embeds::fetch_card('https://plain.example/thing') === null);
delete_transient('bitstream_embed_miss_' . md5('https://plain.example/thing'));

// Old X/Instagram code removed
assert_test("X widgets.js no longer registered", !wp_script_is('bitstream-twitter-widgets', 'registered'));
assert_test("OG fetcher no longer uses unavatar / vxtwitter", strpos(file_get_contents(BITSTREAM_PLUGIN_PATH . 'includes/class-og-fetcher.php'), 'unavatar') === false && strpos(file_get_contents(BITSTREAM_PLUGIN_PATH . 'includes/class-og-fetcher.php'), 'vxtwitter') === false);

wp_delete_post($em_post, true);
wp_delete_post($em_draft, true);
echo "\n";

// -----------------------------------------------------------------------------
// Accent colour: theme palette + settings fallback (includes/class-colors.php)
// -----------------------------------------------------------------------------
echo "Accent colour tests\n";
$co_prev_source = get_option(BitStream_Colors::OPTION_SOURCE, null);
$co_prev_color = get_option(BitStream_Colors::OPTION_COLOR, null);
$co_palette = null;
$co_filter = function ($palette) use (&$co_palette) {
    if ($co_palette === null) {
        return $palette;
    }
    $out = [];
    foreach ($co_palette as $entry) {
        $out[$entry['slug']] = $entry;
    }
    return $out;
};
add_filter('bitstream_theme_palette', $co_filter);
$co_set_palette = function ($palette) use (&$co_palette) {
    $co_palette = $palette;
    BitStream_Colors::reset_cache();
};

$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#ffffff'], ['slug' => 'accent-1', 'name' => 'Accent 1', 'color' => '#FFEE58'], ['slug' => 'accent-3', 'name' => 'Accent 3', 'color' => '#503AA8']]);
update_option(BitStream_Colors::OPTION_SOURCE, '');
update_option(BitStream_Colors::OPTION_COLOR, '#123456');
BitStream_Colors::reset_cache();
$co = BitStream_Colors::resolve();
assert_test("Colors: automatic source uses the theme's accent-1", $co['slug'] === 'accent-1' && $co['hex'] === '#ffee58' && $co['css'] === 'var(--wp--preset--color--accent-1, #ffee58)', wp_json_encode($co));
assert_test("Colors: light accent gets dark text, dark accent gets white", BitStream_Colors::contrast_color('#ffee58') === '#111' && BitStream_Colors::contrast_color('#2c6e49') === '#fff' && strpos(BitStream_Colors::inline_css(), '--bitstream-accent-contrast:#111') !== false);
assert_test("Colors: palette listing includes the theme entries", isset(BitStream_Colors::get_theme_palette()['accent-3']));

update_option(BitStream_Colors::OPTION_SOURCE, 'accent-3');
BitStream_Colors::reset_cache();
assert_test("Colors: a specific palette slug can be chosen", BitStream_Colors::resolve()['slug'] === 'accent-3' && BitStream_Colors::get_accent_hex() === '#503aa8');

update_option(BitStream_Colors::OPTION_SOURCE, 'custom');
BitStream_Colors::reset_cache();
assert_test("Colors: custom source ignores the theme palette", BitStream_Colors::resolve()['css'] === '#123456' && strpos(BitStream_Colors::inline_css(), '--bitstream-accent:#123456') !== false);

update_option(BitStream_Colors::OPTION_SOURCE, 'accent-3');
$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#ffffff']]);
$co = BitStream_Colors::resolve();
assert_test("Colors: settings colour is the fallback when the theme has no accent", $co['source'] === 'custom' && $co['hex'] === '#123456', wp_json_encode($co));

BitStream_Colors::save_from_request('not-a-slug', 'nope');
assert_test("Colors: saving drops an unknown slug and keeps the previous colour when the new one is unreadable", get_option(BitStream_Colors::OPTION_SOURCE) === '' && get_option(BitStream_Colors::OPTION_COLOR) === '#123456');
BitStream_Colors::save_from_request('custom', 'rgb(142, 36, 170)');
assert_test("Colors: custom colour accepts rgb()", get_option(BitStream_Colors::OPTION_COLOR) === '#8e24aa');
BitStream_Colors::save_from_request('custom', '1E88E5');
assert_test("Colors: custom colour accepts hex without #", get_option(BitStream_Colors::OPTION_COLOR) === '#1e88e5');
BitStream_Colors::save_from_request('', '#2c6e49');
update_option(BitStream_Colors::OPTION_SOURCE, 'custom');
BitStream_Colors::reset_cache();
assert_test("Colors: dark mode never redefines the accent colours", !array_key_exists('accent', BitStream_Colors::dark_tokens()) && !array_key_exists('accent-2', BitStream_Colors::dark_tokens()) && !array_key_exists('accent-contrast', BitStream_Colors::dark_tokens()));

// Appearance (light/dark)
$co_prev_scheme = get_option(BitStream_Colors::OPTION_SCHEME, null);
$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#ffffff'], ['slug' => 'contrast', 'name' => 'Contrast', 'color' => '#111111']]);
update_option(BitStream_Colors::OPTION_SCHEME, 'light');
$co_css = BitStream_Colors::inline_css();
assert_test("Colors: Light appearance prints no site-wide dark palette", strpos($co_css, ':root{color-scheme:dark') === false && strpos($co_css, 'prefers-color-scheme') === false && strpos($co_css, BitStream_Colors::DARK_CLASS_SELECTORS . '{') === false, $co_css);
assert_test("Colors: visitors' own Light/Dark choice is always available", strpos($co_css, 'html.bitstream-scheme-dark,html.bitstream-scheme-dark body{color-scheme:dark;') !== false && strpos($co_css, 'html.bitstream-scheme-light,html.bitstream-scheme-light body{color-scheme:light;') !== false, $co_css);
assert_test("Colors: a visitor's Dark choice on a light theme also darkens the page", strpos($co_css, 'html.bitstream-scheme-dark body:has(.bitstream-feed-layout)') !== false);
update_option(BitStream_Colors::OPTION_SCHEME, 'theme');
$co_css = BitStream_Colors::inline_css();
assert_test("Colors: Match theme on a light theme only reacts to the theme's dark-mode classes", !BitStream_Colors::theme_is_dark() && strpos($co_css, BitStream_Colors::DARK_CLASS_SELECTORS . '{color-scheme:dark') !== false && strpos($co_css, ':root{color-scheme:dark') === false, $co_css);
update_option(BitStream_Colors::OPTION_SCHEME, 'device');
assert_test("Colors: Match device follows prefers-color-scheme", strpos(BitStream_Colors::inline_css(), '@media (prefers-color-scheme: dark){:root{color-scheme:dark') !== false);
update_option(BitStream_Colors::OPTION_SCHEME, 'dark');
assert_test("Colors: Dark appearance applies the dark palette to the whole page", strpos(BitStream_Colors::inline_css(), ':root{color-scheme:dark;--bitstream-page:#000000;') !== false);
assert_test("Colors: Dark on a light theme also darkens the BitStream page background (unless the visitor chose their own)", strpos(BitStream_Colors::inline_css(), 'html:not(.bitstream-scheme-light):not(.bitstream-scheme-dark) body:has(.bitstream-feed-layout)') !== false);
assert_test("Colors: overridden page background uses the page token (pure black in dark)", strpos(BitStream_Colors::inline_css(), '{background-color:var(--bitstream-page);') !== false);
update_option(BitStream_Colors::OPTION_SCHEME, 'device');
assert_test("Colors: Match device on a light theme overrides the page background only for dark devices", BitStream_Colors::page_override_queries() === ['(prefers-color-scheme: dark)']);
update_option(BitStream_Colors::OPTION_SCHEME, 'theme');
assert_test("Colors: Match theme never overrides the theme's page background", BitStream_Colors::page_override_queries() === [] && strpos(BitStream_Colors::inline_css(), BitStream_Colors::PAGE_SELECTORS) === false);
update_option(BitStream_Colors::OPTION_SCHEME, 'bogus');
assert_test("Colors: unknown appearance falls back to Match theme", BitStream_Colors::get_scheme() === 'theme');

update_option(BitStream_Colors::OPTION_SCHEME, 'theme');
update_option(BitStream_Colors::OPTION_SOURCE, '');
$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#101010'], ['slug' => 'contrast', 'name' => 'Contrast', 'color' => '#f0f0f0'], ['slug' => 'accent-1', 'name' => 'Accent 1', 'color' => '#044389']]);
$co_dark = BitStream_Colors::dark_tokens();
update_option(BitStream_Colors::OPTION_SCHEME, 'light');
assert_test("Colors: Light on a dark theme lightens the BitStream page background", BitStream_Colors::page_override_queries() === [''] && strpos(BitStream_Colors::inline_css(), ':root{color-scheme:dark') === false && strpos(BitStream_Colors::inline_css(), 'html.bitstream-scheme-light body:has(.bitstream-feed-layout)') !== false);
update_option(BitStream_Colors::OPTION_SCHEME, 'dark');
assert_test("Colors: Dark on a dark theme keeps the theme's own background", BitStream_Colors::page_override_queries() === []);
update_option(BitStream_Colors::OPTION_SCHEME, 'device');
assert_test("Colors: Match device on a dark theme overrides the page background only for light devices", BitStream_Colors::page_override_queries() === ['(prefers-color-scheme: light)']);
update_option(BitStream_Colors::OPTION_SCHEME, 'theme');
assert_test("Colors: a dark theme switches BitStream to dark automatically", BitStream_Colors::theme_is_dark() && strpos(BitStream_Colors::inline_css(), ':root{color-scheme:dark') !== false);
assert_test("Colors: dark palette is a pure black page with dark grey cards", $co_dark['page'] === '#000000' && $co_dark['surface'] === '#1c1c1e' && BitStream_Colors::contrast_ratio($co_dark['text'], $co_dark['surface']) >= 7, wp_json_encode($co_dark));
$co_css = BitStream_Colors::inline_css();
preg_match_all('/\{color-scheme:dark;[^}]*\}/', $co_css, $co_dark_blocks);
assert_test("Colors: the accent stays exactly as defined in dark mode", strpos($co_css, ':root{--bitstream-accent:var(--wp--preset--color--accent-1, #044389);') !== false && count($co_dark_blocks[0]) >= 2 && !preg_match('/--bitstream-accent(-2|-contrast)?:/', implode('', $co_dark_blocks[0])), $co_css);
assert_test("Colors: a dark accent gets a lighter shade for text and icons in dark mode only", strpos($co_css, '--bitstream-accent-text:var(--bitstream-accent);') !== false && preg_match('/\{color-scheme:dark;[^}]*--bitstream-accent-text:#7296bd;/', $co_css) === 1, $co_css);
$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#101010'], ['slug' => 'accent-1', 'name' => 'Accent 1', 'color' => '#ffee58']]);
assert_test("Colors: text on a light accent is dark in dark mode too", strpos(BitStream_Colors::inline_css(), ':root{--bitstream-accent:var(--wp--preset--color--accent-1, #ffee58);--bitstream-accent-contrast:#111;') !== false);
// Accent as text and icons: readable shades, and the admin's own.
$co_prev_shades = get_option(BitStream_Colors::OPTION_TEXT_SHADES, null);
delete_option(BitStream_Colors::OPTION_TEXT_SHADES);
$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#ffffff'], ['slug' => 'accent-1', 'name' => 'Accent 1', 'color' => '#FFEE58'], ['slug' => 'accent-2', 'name' => 'Accent 2', 'color' => '#F6CFF4']]);
$co_css = BitStream_Colors::inline_css();
assert_test("Colors: light accents get darker shades for text and icons in light mode; fills keep the accent", strpos($co_css, '#ffee58);--bitstream-accent-contrast:#111;--bitstream-accent-text:#756d28;--bitstream-accent-2-text:#7b687a;}') !== false && preg_match('/\{color-scheme:dark;[^}]*--bitstream-accent-text:var\(--bitstream-accent\);--bitstream-accent-2-text:var\(--bitstream-accent-2\);/', $co_css) === 1, $co_css);
$co_set_palette([['slug' => 'accent-1', 'name' => 'Accent 1', 'color' => 'oklch(90% 0.2 100)']]);
assert_test("Colors: an accent that cannot be read here is used as it is", strpos(BitStream_Colors::inline_css(), '--bitstream-accent-text:var(--bitstream-accent);') !== false);
BitStream_Colors::save_from_request('custom', '#ffee58', null, ['light' => 'rgb(1, 2, 3)', 'dark' => ' ', 'dark_2' => 'ABC', 'other' => '#ffffff']);
assert_test("Colors: own text shades are saved; empty ones stay automatic, unknown ones are dropped", get_option(BitStream_Colors::OPTION_TEXT_SHADES) === ['light' => '#010203', 'dark_2' => '#aabbcc'] && strpos(BitStream_Colors::inline_css(), '--bitstream-accent-text:#010203;') !== false && strpos(BitStream_Colors::inline_css(), '--bitstream-accent-2-text:#aabbcc;') !== false, wp_json_encode(get_option(BitStream_Colors::OPTION_TEXT_SHADES)));
BitStream_Colors::save_from_request('custom', '#ffee58', null, ['light' => 'nope', 'dark_2' => '']);
assert_test("Colors: an unreadable shade keeps the saved one, an emptied one goes back to automatic", get_option(BitStream_Colors::OPTION_TEXT_SHADES) === ['light' => '#010203']);
BitStream_Colors::save_from_request('custom', '#ffee58');
assert_test("Colors: a form without the shades leaves them alone", get_option(BitStream_Colors::OPTION_TEXT_SHADES) === ['light' => '#010203']);
$co_raw_accent = [];
foreach (array_merge(glob(BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream/*.css'), [BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream-embeds.css']) as $co_file) {
    if (preg_match('/(^|[;{\s])color:\s*var\(--bitstream-accent(-2)?\)/m', (string) file_get_contents($co_file))) {
        $co_raw_accent[] = basename($co_file);
    }
}
assert_test("Colors: stylesheets use the readable accent for text and icons", !$co_raw_accent, implode(', ', $co_raw_accent));
$co_prev_shades === null ? delete_option(BitStream_Colors::OPTION_TEXT_SHADES) : update_option(BitStream_Colors::OPTION_TEXT_SHADES, $co_prev_shades, true);
update_option(BitStream_Colors::OPTION_SOURCE, '');
$co_set_palette([['slug' => 'base', 'name' => 'Base', 'color' => '#101010'], ['slug' => 'accent-1', 'name' => 'Accent 1', 'color' => '#ffee58']]);
ob_start();
BitStream_Colors::print_visitor_scheme_script();
$co_head = ob_get_clean();
assert_test("Colors: head script applies a saved visitor choice before paint", strpos($co_head, 'localStorage.getItem("bitstream-color-scheme")') !== false && strpos($co_head, '"bitstream-scheme-"+s') !== false, $co_head);
$co_prev_toggle = get_option(BitStream_Colors::OPTION_VISITOR_TOGGLE, null);
delete_option(BitStream_Colors::OPTION_VISITOR_TOGGLE);
assert_test("Colors: visitors may choose their own appearance by default", BitStream_Colors::visitors_can_choose() && strpos(bs_out(['BitStream_Colors', 'print_visitor_toggle'], 'x'), 'data-bitstream-scheme="dark"') !== false);
update_option(BitStream_Colors::OPTION_VISITOR_TOGGLE, '0');
ob_start();
BitStream_Colors::print_visitor_scheme_script();
$co_head_off = ob_get_clean();
assert_test("Colors: turning visitor choice off hides the switch, the head script and the visitor styles", bs_out(['BitStream_Colors', 'print_visitor_toggle'], 'x') === '' && $co_head_off === '' && strpos(BitStream_Colors::inline_css(), 'bitstream-scheme-dark,') === false);
$co_prev_toggle === null ? delete_option(BitStream_Colors::OPTION_VISITOR_TOGGLE) : update_option(BitStream_Colors::OPTION_VISITOR_TOGGLE, $co_prev_toggle);
BitStream_Colors::save_from_request('', '#2c6e49', 'device');
assert_test("Colors: saving stores the appearance", get_option(BitStream_Colors::OPTION_SCHEME) === 'device');
$co_prev_scheme === null ? delete_option(BitStream_Colors::OPTION_SCHEME) : update_option(BitStream_Colors::OPTION_SCHEME, $co_prev_scheme);
assert_test("Colors: to_hex normalises short hex and rgb()", BitStream_Colors::to_hex('#ABC') === '#aabbcc' && BitStream_Colors::to_hex('rgb(44, 110, 73)') === '#2c6e49' && BitStream_Colors::to_hex('var(--x)') === '');

$co_css = bs_src('assets/css/bitstream.css') . file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream-embeds.css');
assert_test("Colors: stylesheets no longer hard-code the accent green", !preg_match('/#2c6e49|rgba\(\s*44\s*,\s*110\s*,\s*73/i', $co_css));
assert_test("Colors: no hand-written dark-mode overrides left (tokens handle dark mode)", !preg_match('/body\.dark-mode|\.dark-theme|prefers-color-scheme/', $co_css));
assert_test("Colors: token stylesheet is registered", wp_style_is(BitStream_Colors::STYLE_HANDLE, 'registered') || (BitStream_Colors::register_style() || wp_style_is(BitStream_Colors::STYLE_HANDLE, 'registered')));

remove_filter('bitstream_theme_palette', $co_filter);
$co_set_palette(null);
$co_prev_source === null ? delete_option(BitStream_Colors::OPTION_SOURCE) : update_option(BitStream_Colors::OPTION_SOURCE, $co_prev_source);
$co_prev_color === null ? delete_option(BitStream_Colors::OPTION_COLOR) : update_option(BitStream_Colors::OPTION_COLOR, $co_prev_color);
BitStream_Colors::reset_cache();
echo "\n";

// -----------------------------------------------------------------------------
// Security hardening (audit phase 1)
// -----------------------------------------------------------------------------
echo "Security hardening:\n";
require_once ABSPATH . 'wp-admin/includes/user.php';

class BitStream_Test_Ajax_Done extends Error {}

/**
 * Run an AJAX handler as $user_id with $post as the request, returning its JSON response.
 * wp_send_json*() ends the request through wp_die(), which throws here instead of exiting.
 */
function bs_sec_ajax(callable $handler, array $post, $user_id) {
    wp_set_current_user($user_id);
    $_POST = $post;
    $_REQUEST = $post;
    $die = static function () {
        return static function () {
            throw new BitStream_Test_Ajax_Done();
        };
    };
    add_filter('wp_doing_ajax', '__return_true');
    add_filter('wp_die_ajax_handler', $die);
    ob_start();
    try {
        $handler();
    } catch (BitStream_Test_Ajax_Done $e) {
        // Response sent.
    }
    $out = ob_get_clean();
    remove_filter('wp_die_ajax_handler', $die);
    remove_filter('wp_doing_ajax', '__return_true');
    $_POST = [];
    $_REQUEST = [];
    $json = json_decode($out, true);
    return is_array($json) ? $json : ['raw' => $out];
}

// Every logged-in BitStream request refuses a missing or wrong nonce, even from an administrator.
// Exceptions need no nonce by design: they return new nonces, take a visitor's push subscription
// (public, rate-limited), or return a published bit.
$nc_public = ['bitstream_refresh_nonces', 'bitstream_save_push_subscription', 'bitstream_get_latest_notification'];
$nc_admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 0);
$nc_checked = [];
$nc_open = [];
foreach (array_keys($GLOBALS['wp_filter']) as $nc_hook) {
    if (strpos($nc_hook, 'wp_ajax_bitstream_') !== 0 || in_array(substr($nc_hook, 8), $nc_public, true)) {
        continue;
    }
    foreach ([[], ['nonce' => 'wrong']] as $nc_post) {
        $nc_message = null;
        $nc_die = static function () use (&$nc_message) {
            return static function ($message) use (&$nc_message) {
                $nc_message = $message;
                throw new BitStream_Test_Ajax_Done();
            };
        };
        // Priority 20: runs after bs_sec_ajax()'s own handler, so it keeps the refusal's message.
        add_filter('wp_die_ajax_handler', $nc_die, 20);
        $nc_result = bs_sec_ajax(static function () use ($nc_hook) {
            do_action($nc_hook);
        }, $nc_post, $nc_admin);
        remove_filter('wp_die_ajax_handler', $nc_die, 20);
        $GLOBALS['wp_current_filter'] = []; // the refusal left do_action() half-way
        // check_ajax_referer() answers -1; JSON or any other output means the handler went on.
        if ((string) $nc_message !== '-1' || ($nc_result['raw'] ?? null) !== '') {
            $nc_open[] = $nc_hook;
        }
    }
    $nc_checked[] = $nc_hook;
}
assert_test("Security: every logged-in request refuses a missing or wrong nonce (" . count($nc_checked) . " checked)", $nc_admin > 0 && count($nc_checked) >= 15 && !$nc_open, implode(', ', array_unique($nc_open)));

// The Settings forms do nothing with a wrong nonce ("Reset everything" is left out: it would erase this site).
$nc_dispatch = new ReflectionMethod('BitStream_Settings_Actions', 'dispatch');
$nc_dispatch->setAccessible(true);
$nc_settings = (new ReflectionClass('BitStream_Settings_Actions'))->newInstanceWithoutConstructor();
$nc_forms = [
    'bitstream_save_accent' => 'bitstream_accent_nonce',
    'bitstream_save_feed_intro' => 'bitstream_feed_intro_nonce',
    'flush_feeds' => 'bitstream_flush_feeds_nonce',
    'bitstream_save_push_settings' => 'bitstream_push_settings_nonce',
    'bitstream_regenerate_vapid' => 'bitstream_push_settings_nonce',
    'bitstream_send_test_push' => 'bitstream_push_settings_nonce',
    'bitstream_clear_share_images' => 'bitstream_clear_share_images_nonce',
    'clear_logs' => '_wpnonce',
    'bitstream_media_scan' => 'bitstream_media_cleanup_nonce',
];
$nc_open = [];
foreach ($nc_forms as $nc_button => $nc_field) {
    foreach ([[$nc_button => '1'], [$nc_button => '1', $nc_field => 'wrong']] as $nc_post) {
        $_POST = $nc_post;
        if ($nc_dispatch->invoke($nc_settings) !== null) {
            $nc_open[] = $nc_button;
        }
    }
}
$_POST = [];
wp_set_current_user(0);
assert_test("Security: the Settings forms refuse a missing or wrong nonce", !$nc_open, implode(', ', array_unique($nc_open)));

// Never reach the network from these tests.
$sec_http_log = [];
$sec_http_block = static function ($pre, $args, $url) use (&$sec_http_log) {
    $sec_http_log[] = $url;
    return ['headers' => [], 'body' => '<html><head><title>Example page</title><meta property="og:title" content="Fetched title"></head></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
};
add_filter('pre_http_request', $sec_http_block, 10, 3);

$sec_suffix = wp_generate_password(6, false, false);
$sec_users = [];
foreach (['contributor', 'author', 'author2' => 'author', 'subscriber'] as $sec_key => $sec_role) {
    $sec_name = is_int($sec_key) ? $sec_role : $sec_key;
    $sec_users[$sec_name] = wp_insert_user([
        'user_login' => 'bs_sec_' . $sec_name . '_' . $sec_suffix,
        'user_pass'  => wp_generate_password(20),
        'user_email' => 'bs_sec_' . $sec_name . '_' . $sec_suffix . '@example.com',
        'role'       => $sec_role,
    ]);
}
assert_test("Security: test users created", !in_array(true, array_map('is_wp_error', $sec_users), true));
$sec_posts = [];

// C1 — share-target uploads keep WordPress's file-type check and refuse cross-site POSTs.
$pwa_src = bs_src('includes/class-pwa-manager.php');
assert_test("Security C1: share-target upload no longer disables the file-type check", strpos($pwa_src, "'test_type' => false") === false);
$sec_server = $_SERVER;
unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
$sec_cross = BitStream_Share_Target::is_trusted_share_request();
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'none';
$sec_sheet = BitStream_Share_Target::is_trusted_share_request();
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$sec_sw = BitStream_Share_Target::is_trusted_share_request();
unset($_SERVER['HTTP_SEC_FETCH_SITE']);
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
$sec_legacy_cross = BitStream_Share_Target::is_trusted_share_request();
$_SERVER['HTTP_ORIGIN'] = home_url();
$sec_legacy_same = BitStream_Share_Target::is_trusted_share_request();
$_SERVER = $sec_server;
assert_test("Security C1: cross-site share POSTs are refused, share-sheet and same-origin ones accepted", !$sec_cross && $sec_sheet && $sec_sw && !$sec_legacy_cross && $sec_legacy_same);

// C2 — push subscriptions only on known push services.
$sec_keys = ['p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM', 'auth' => 'tBHItJI5svbpez7KI4CCXg'];
$sec_ok = BitStream_Push_Notifications::sanitize_push_subscription(['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => $sec_keys, 'extra' => str_repeat('x', 5000)]);
assert_test("Security C2: a browser push endpoint is accepted and only endpoint + keys are kept", is_array($sec_ok) && array_keys($sec_ok) === ['endpoint', 'keys'] && $sec_ok['keys']['auth'] === $sec_keys['auth']);
assert_test("Security C2: Apple and Windows push endpoints are accepted", BitStream_Push_Notifications::sanitize_push_subscription(['endpoint' => 'https://web.push.apple.com/abc']) !== null && BitStream_Push_Notifications::sanitize_push_subscription(['endpoint' => 'https://wns2-par02p.notify.windows.com/w/?token=x']) !== null);
$sec_bad_endpoints = ['http://fcm.googleapis.com/fcm/send/abc', 'https://169.254.169.254/latest/meta-data', 'https://localhost/wp-admin/', 'https://fcm.googleapis.com.evil.example/x', 'https://evilfcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x', 'https://user:pw@fcm.googleapis.com/x', 'gopher://fcm.googleapis.com/x'];
$sec_bad_accepted = array_filter($sec_bad_endpoints, static function ($e) {
    return BitStream_Push_Notifications::sanitize_push_subscription(['endpoint' => $e]) !== null;
});
assert_test("Security C2: internal, plain-HTTP, look-alike and non-standard-port endpoints are refused", empty($sec_bad_accepted), implode(', ', $sec_bad_accepted));
assert_test("Security C2: malformed subscription keys are refused", BitStream_Push_Notifications::sanitize_push_subscription(['endpoint' => 'https://fcm.googleapis.com/x', 'keys' => ['auth' => '<script>']]) === null);

$sec_prev_subs = get_option('bitstream_push_subscriptions', null);
update_option('bitstream_push_subscriptions', [
    ['endpoint' => 'http://127.0.0.1:8080/internal'],
    ['endpoint' => 'https://fcm.googleapis.com/fcm/send/test-device', 'keys' => $sec_keys],
], false);
$sec_http_log = [];
bitstream_component('push_notifications')->send_push_notifications_cron(0);
$sec_after_subs = get_option('bitstream_push_subscriptions', []);
assert_test("Security C2: sending never contacts a stored non-push endpoint", !in_array('http://127.0.0.1:8080/internal', $sec_http_log, true), implode(', ', $sec_http_log));
assert_test("Security C2: stored invalid subscriptions are dropped, valid ones kept", count($sec_after_subs) === 1 && $sec_after_subs[0]['endpoint'] === 'https://fcm.googleapis.com/fcm/send/test-device');

// Long lists go out in batches (one background job each), expired subscriptions (410) are removed.
$push_subs = [];
for ($i = 0; $i < 1200; $i++) {
    $push_subs[] = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/batch-' . $i, 'keys' => $sec_keys];
}
update_option('bitstream_push_subscriptions', $push_subs, false);
$push_sent = [];
$push_stub = static function ($pre, $args, $url) use (&$push_sent) {
    if (strpos($url, '/fcm/send/batch-') === false) {
        return $pre;
    }
    $push_sent[] = $url;
    $n = (int) substr($url, strrpos($url, '-') + 1);
    return ['headers' => [], 'body' => '', 'response' => ['code' => $n % 10 === 0 ? 410 : 201, 'message' => ''], 'cookies' => [], 'filename' => null];
};
remove_filter('pre_http_request', $sec_http_block, 10); // answers 200 to everything
add_filter('pre_http_request', $push_stub, 1, 3);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [0, 450]);
$push_component = bitstream_component('push_notifications');
$push_component->send_push_notifications_cron(0);
$push_first = count($push_sent);
$push_next = wp_next_scheduled('bitstream_send_push_notifications_job', [0, 450]);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [0, 450]);
$push_component->send_push_notifications_cron(0, 450);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [0, 900]);
$push_component->send_push_notifications_cron(0, 900);
remove_filter('pre_http_request', $push_stub, 1);
$push_left = get_option('bitstream_push_subscriptions', []);
assert_test("Push: a long list is sent in batches, the next one in its own background job", $push_first === BitStream_Push_Notifications::PUSH_BATCH_SIZE && $push_next !== false, "first batch {$push_first}");
assert_test("Push: every subscriber gets exactly one message across the batches", count($push_sent) === 1200 && count(array_unique($push_sent)) === 1200, count($push_sent) . ' sent, ' . count(array_unique($push_sent)) . ' distinct');
assert_test("Push: expired subscriptions are removed, the others kept", count($push_left) === 1080 && !in_array('https://fcm.googleapis.com/fcm/send/batch-10', wp_list_pluck($push_left, 'endpoint'), true));
$push_send = new ReflectionMethod('BitStream_Push_Notifications', 'send_push_requests');
$push_send->setAccessible(true);
$push_private = $push_send->invoke(null, ['https://127.0.0.1/push' => ['method' => 'POST', 'headers' => [], 'body' => '', 'timeout' => 2]]);
assert_test("Push: messages are never sent to private or reserved addresses", is_wp_error($push_private['https://127.0.0.1/push'] ?? null));
add_filter('pre_http_request', $sec_http_block, 10, 3);
$sec_prev_subs === null ? delete_option('bitstream_push_subscriptions') : update_option('bitstream_push_subscriptions', $sec_prev_subs, false);

// C3 — debug pages removed.
assert_test("Security C3: share debug page, its log file and the public test page are gone", !method_exists('BitStream_PWA_Manager', 'show_debug_page') && strpos($pwa_src, 'debug-share.log') === false && strpos($pwa_src, 'test_share') === false);

// One service worker script URL everywhere (two URLs for one scope swap workers mid-navigation).
$sec_loc = BitStream_Client_Data::get_localized_data();
$sec_tl_js = bs_src('assets/js/bitstream-timeline.js');
assert_test("Service worker: scripts get its versioned address and its scopes", strpos($sec_loc['sw_url'], 'bitstream_sw=main') !== false && strpos($sec_loc['sw_url'], 'v=') !== false && $sec_loc['sw_scopes'] === BitStream_PWA_Manager::service_worker_scopes() && $sec_loc['sw_scopes']);
assert_test("Service worker: the push button never registers one itself", strpos($sec_tl_js, 'serviceWorker.register') === false && strpos($sec_tl_js, 'BitStream.serviceWorker()') !== false);

// Rate limit helper.
wp_set_current_user(0);
$sec_bucket = 'test_' . $sec_suffix;
$sec_rl = [BitStream_Rate_Limit::hit($sec_bucket, 2, 60), BitStream_Rate_Limit::hit($sec_bucket, 2, 60), BitStream_Rate_Limit::hit($sec_bucket, 2, 60)];
assert_test("Security: rate limit allows the limit, then refuses", $sec_rl === [true, true, false]);

// Published bit to quote, and a draft owned by author2.
$sec_posts['quoted'] = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $sec_users['author2'], 'post_content' => 'Quoted bit']);
$sec_posts['draft2'] = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_author' => $sec_users['author2'], 'post_content' => 'Private draft of author2']);

// C4 — a quote that also carries a plain link with an image no longer crashes.
wp_set_current_user($sec_users['author']);
$sec_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], [
    'nonce' => wp_create_nonce('bitstream_composer_submit_nonce'),
    'composer_type' => 'bit',
    'bit_content' => 'Quote with a link',
    'quote_post_id' => $sec_posts['quoted'],
    'rebit_url' => 'https://example.com/some-article',
    'rebit_og_title' => 'Some article',
    'rebit_og_image' => 'https://example.com/image.jpg',
], $sec_users['author']);
$sec_posts['c4'] = (int) ($sec_res['data']['post_id'] ?? 0);
assert_test("Security C4: quote + link with image saves without a fatal error", !empty($sec_res['success']) && $sec_posts['c4'] > 0, wp_json_encode($sec_res));
assert_test("Security C4: the link image is kept as the rebit image", $sec_posts['c4'] > 0 && get_post_meta($sec_posts['c4'], '_bitstream_og_image', true) === 'https://example.com/image.jpg');

// Contributors cannot publish, but can save drafts.
wp_set_current_user($sec_users['contributor']);
$sec_nonce_c = wp_create_nonce('bitstream_composer_submit_nonce');
$sec_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $sec_nonce_c, 'composer_type' => 'bit', 'bit_content' => 'Contributor tries to publish'], $sec_users['contributor']);
$sec_contrib_published = get_posts(['post_type' => 'bit', 'post_status' => 'publish', 'author' => $sec_users['contributor'], 'fields' => 'ids']);
assert_test("Security: contributors cannot publish bits", empty($sec_res['success']) && empty($sec_contrib_published), wp_json_encode($sec_res));
wp_set_current_user($sec_users['contributor']);
$sec_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $sec_nonce_c, 'composer_type' => 'bit', 'bit_content' => 'Contributor draft', 'save_as_draft' => '1'], $sec_users['contributor']);
$sec_posts['contrib_draft'] = (int) ($sec_res['data']['post_id'] ?? 0);
assert_test("Security: contributors can still save drafts", !empty($sec_res['success']) && get_post_status($sec_posts['contrib_draft']) === 'draft', wp_json_encode($sec_res));

// Other users' media can be shown but is never taken over (re-parented or deleted with the bit).
$sec_att = wp_insert_attachment(['post_title' => 'author2 media', 'post_mime_type' => 'image/png', 'post_author' => $sec_users['author2'], 'post_status' => 'inherit', 'guid' => content_url('uploads/bs-sec-author2.png')]);
update_post_meta($sec_att, '_bitstream_uploaded_via_composer', 1);
wp_set_current_user($sec_users['author']);
$sec_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit', 'bit_content' => 'Borrowing media', 'bit_attachment_ids' => (string) $sec_att], $sec_users['author']);
$sec_borrow_post = (int) ($sec_res['data']['post_id'] ?? 0);
clean_post_cache($sec_att);
assert_test("Security: another user's attachment is not re-parented to my bit", $sec_borrow_post > 0 && (int) get_post_field('post_parent', $sec_att) === 0 && get_post_meta($sec_att, '_bitstream_uploaded_via_composer', true) !== '', wp_json_encode($sec_res));
wp_delete_post($sec_borrow_post, true);
assert_test("Security: deleting my bit does not delete another user's attachment", get_post($sec_att) instanceof WP_Post);
$sec_own_att = wp_insert_attachment(['post_title' => 'author media', 'post_mime_type' => 'image/png', 'post_author' => $sec_users['author'], 'post_status' => 'inherit', 'guid' => content_url('uploads/bs-sec-author.png')]);
update_post_meta($sec_own_att, '_bitstream_uploaded_via_composer', 1);
wp_set_current_user($sec_users['author']);
$sec_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit', 'bit_content' => 'My media', 'bit_attachment_ids' => (string) $sec_own_att], $sec_users['author']);
$sec_own_post = (int) ($sec_res['data']['post_id'] ?? 0);
clean_post_cache($sec_own_att);
assert_test("Security: my own attachment is still attached to my bit", $sec_own_post > 0 && (int) get_post_field('post_parent', $sec_own_att) === $sec_own_post);
wp_delete_post($sec_own_post, true);
assert_test("Security: deleting my bit still deletes its unused media", get_post($sec_own_att) === null);

// OG data is never written to bits the user cannot edit.
update_post_meta($sec_posts['quoted'], '_bitstream_og_title', 'Original title');
wp_set_current_user($sec_users['author']);
$sec_res = bs_sec_ajax([bitstream_component('link_preview_ajax'), 'handle_fetch_og_data'], ['nonce' => wp_create_nonce('bitstream_og_fetch_nonce'), 'url' => 'https://example.com/og-test-' . $sec_suffix, 'post_id' => $sec_posts['quoted']], $sec_users['author']);
assert_test("Security: fetching link data cannot overwrite another user's bit", get_post_meta($sec_posts['quoted'], '_bitstream_og_title', true) === 'Original title' && empty($sec_res['data']['stored']), wp_json_encode($sec_res));

// Share images: only editors of the bit, only real PNGs.
$sec_img = imagecreatetruecolor(64, 64);
for ($i = 0; $i < 64; $i++) {
    imagesetpixel($sec_img, $i, ($i * 7) % 64, imagecolorallocate($sec_img, $i * 3, 255 - $i, ($i * 11) % 255));
}
ob_start();
imagepng($sec_img);
$sec_png = ob_get_clean();
imagedestroy($sec_img);
wp_set_current_user($sec_users['subscriber']);
$sec_res = bs_sec_ajax([bitstream_component('share_images'), 'handle_save_share_image'], ['nonce' => wp_create_nonce('bitstream_save_share_image_nonce'), 'post_id' => $sec_posts['quoted'], 'image_data' => 'data:image/png;base64,' . base64_encode($sec_png)], $sec_users['subscriber']);
assert_test("Security: subscribers cannot replace a bit's share image", empty($sec_res['success']) && get_post_meta($sec_posts['quoted'], '_bitstream_share_image_url', true) === '', wp_json_encode($sec_res));
wp_set_current_user($sec_users['author2']);
$sec_nonce_s = wp_create_nonce('bitstream_save_share_image_nonce');
$sec_res = bs_sec_ajax([bitstream_component('share_images'), 'handle_save_share_image'], ['nonce' => $sec_nonce_s, 'post_id' => $sec_posts['quoted'], 'image_data' => 'data:image/png;base64,' . base64_encode(str_repeat('<?php echo 1; ?>', 20))], $sec_users['author2']);
assert_test("Security: share image data that is not a PNG is refused", empty($sec_res['success']), wp_json_encode($sec_res));
wp_set_current_user($sec_users['author2']);
$sec_res = bs_sec_ajax([bitstream_component('share_images'), 'handle_save_share_image'], ['nonce' => $sec_nonce_s, 'post_id' => $sec_posts['quoted'], 'image_data' => 'data:image/png;base64,' . base64_encode($sec_png)], $sec_users['author2']);
assert_test("Security: the bit's author can store a real PNG share image", !empty($sec_res['success']), wp_json_encode($sec_res));
BitStream_Share_Images::clear_share_image_cache($sec_posts['quoted']);

// Quoted bit preview does not leak other users' drafts.
wp_set_current_user($sec_users['author']);
$sec_nonce_o = wp_create_nonce('bitstream_composer_submit_nonce');
$sec_res = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_get_quote_preview'], ['nonce' => $sec_nonce_o, 'post_id' => $sec_posts['draft2']], $sec_users['author']);
assert_test("Security: another user's draft cannot be read through the quote preview", empty($sec_res['success']) && strpos(wp_json_encode($sec_res), 'Private draft') === false, wp_json_encode($sec_res));
wp_set_current_user($sec_users['author']);
$sec_res = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_get_quote_preview'], ['nonce' => $sec_nonce_o, 'post_id' => $sec_posts['quoted']], $sec_users['author']);
assert_test("Security: published bits still load in the quote preview", !empty($sec_res['success']));

// shared_key only ever touches BitStream share hand-offs.
set_transient('bs_sec_unrelated_' . $sec_suffix, ['url' => 'https://example.com/secret'], 300);
$sec_get = $_GET;
$_GET = ['post_type' => 'bit', 'shared_key' => 'bs_sec_unrelated_' . $sec_suffix];
wp_set_current_user(1);
ob_start();
BitStream_Composer_Form::print_composer_form();
ob_end_clean();
$_GET = $sec_get;
assert_test("Security: shared_key cannot read or delete other transients", get_transient('bs_sec_unrelated_' . $sec_suffix) !== false);
delete_transient('bs_sec_unrelated_' . $sec_suffix);

// Clean up.
foreach ($sec_posts as $sec_pid) {
    if ($sec_pid > 0) {
        wp_delete_post($sec_pid, true);
    }
}
foreach (get_posts(['post_type' => 'bit', 'post_status' => 'any', 'author__in' => array_values($sec_users), 'fields' => 'ids', 'posts_per_page' => -1]) as $sec_pid) {
    wp_delete_post($sec_pid, true);
}
if (get_post($sec_att)) {
    wp_delete_attachment($sec_att, true);
}
foreach ($sec_users as $sec_uid) {
    wp_delete_user($sec_uid);
}
remove_filter('pre_http_request', $sec_http_block, 10);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Audit section 3 (medium items)
// -----------------------------------------------------------------------------
echo "Audit section 3:\n";
add_filter('pre_http_request', $sec_http_block, 10, 3);
$m_suffix = wp_generate_password(6, false, false);
$m_author = wp_insert_user(['user_login' => 'bs_m_author_' . $m_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'bs_m_author_' . $m_suffix . '@example.com', 'role' => 'author']);
$m_admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 1);
$m_posts = [];
$m_bit = static function ($args = []) use (&$m_posts, $m_author) {
    $id = wp_insert_post(array_merge(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $m_author, 'post_content' => 'Audit bit'], $args));
    $m_posts[] = $id;
    return $id;
};
$m_server = $_SERVER;

// a/b — service worker: no third-party unregistering, scoped caching, purge on logout.
$sw_src = file_get_contents(BITSTREAM_PLUGIN_PATH . 'sw.js');
assert_test("Audit SW: leftover /pup-coupons/ exception and invalid 480 status are gone", strpos($sw_src, 'pup-coupons') === false && strpos($sw_src, '480') === false);
assert_test("Audit SW: cache name follows the served version and runtime cache is bounded", strpos($sw_src, 'BITSTREAM_CACHE_VERSION') !== false && strpos($sw_src, 'MAX_RUNTIME_ENTRIES') !== false && strpos($sw_src, "'bitstream-v4.0.0'") === false);
assert_test("Audit SW: other sites' fonts, CDNs and other plugins' files are not cached", strpos($sw_src, 'fontawesome.com') === false && strpos($sw_src, "url.origin !== self.location.origin") !== false);
$m_sw_js = bs_src('assets/js/bitstream-service-worker.js');
assert_test("Audit SW: only BitStream's own old workers are unregistered", strpos($m_sw_js, 'isOurs(other) && other.scope !== registration.scope') !== false && strpos($m_sw_js, 'bitstream_sw=') !== false);
$_COOKIE[BitStream_PWA_Manager::CACHE_PURGE_COOKIE] = '1';
wp_set_current_user(0);
ob_start();
BitStream_PWA_Manager::print_cache_purge_script();
$m_purge = ob_get_clean();
unset($_COOKIE[BitStream_PWA_Manager::CACHE_PURGE_COOKIE]);
ob_start();
BitStream_PWA_Manager::print_cache_purge_script();
$m_no_purge = ob_get_clean();
assert_test("Audit SW: after logout the next page deletes BitStream's offline caches", strpos($m_purge, 'caches.delete') !== false && $m_no_purge === '');

// c — front-end assets only on BitStream pages, no global $.
$m_plain = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Plain ' . $m_suffix, 'post_content' => 'Nothing here']);
$m_feed = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Feed ' . $m_suffix, 'post_content' => '[bitstream]']);
$m_posts[] = $m_plain;
$m_posts[] = $m_feed;
$m_saved_query = $GLOBALS['wp_query'];
$_SERVER['REQUEST_URI'] = '/plain-page/';
$GLOBALS['wp_query'] = new WP_Query(['page_id' => $m_plain]);
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
$m_is_plain = BitStream_Shortcodes::is_bitstream_request();
wp_dequeue_script('bitstream-js');
bitstream_component('shortcodes')->enqueue_shortcode_assets();
$m_plain_enqueued = wp_script_is('bitstream-js', 'enqueued');
$GLOBALS['wp_query'] = new WP_Query(['page_id' => $m_feed]);
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
$m_is_feed = BitStream_Shortcodes::is_bitstream_request();
$GLOBALS['wp_query'] = new WP_Query(['p' => $m_bit(), 'post_type' => 'bit']);
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
$m_is_bit = BitStream_Shortcodes::is_bitstream_request();
$GLOBALS['wp_query'] = $m_saved_query;
$GLOBALS['wp_the_query'] = $m_saved_query;
$_SERVER = $m_server;
assert_test("Audit assets: BitStream scripts are not loaded on unrelated pages", !$m_is_plain && !$m_plain_enqueued, 'detected=' . var_export($m_is_plain, true) . ' enqueued=' . var_export($m_plain_enqueued, true));
assert_test("Audit assets: shortcode pages and single bits are detected as BitStream pages", $m_is_feed && $m_is_bit);
assert_test("Audit assets: window.$ is no longer overwritten", strpos(file_get_contents(BITSTREAM_PLUGIN_PATH . 'includes/class-block-editor.php'), 'window.$ = window.jQuery') === false);

// d — metadata stripping and extra video types only for BitStream uploads.
$m_plugin = BitStream_Plugin::get_instance();
$_REQUEST = [];
$m_mimes_site = $m_plugin->filter_upload_mimes(['jpg|jpeg|jpe' => 'image/jpeg']);
$GLOBALS['wp_current_filter'][] = 'wp_ajax_bitstream_upload_media'; // as while that action runs
$m_mimes_bs = $m_plugin->filter_upload_mimes(['jpg|jpeg|jpe' => 'image/jpeg']);
array_pop($GLOBALS['wp_current_filter']);
wp_set_current_user($admin_id ?? 1);
$_REQUEST = ['bitstream_upload' => '1'];
$m_flag_only = BitStream_Plugin::is_bitstream_upload();
$_REQUEST['_wpnonce'] = wp_create_nonce('media-form');
$m_flag_nonce = BitStream_Plugin::is_bitstream_upload();
$_REQUEST = [];
assert_test("Audit uploads: the media window's BitStream flag only counts with WordPress's upload nonce", !$m_flag_only && $m_flag_nonce);
assert_test("Audit uploads: mkv/avi are only allowed for BitStream uploads", !isset($m_mimes_site['mkv']) && isset($m_mimes_bs['mkv']) && isset($m_mimes_bs['avi']));
$m_upload = wp_upload_dir();
$m_img = new Imagick();
$m_img->newImage(40, 30, new ImagickPixel('red'));
$m_img->setImageFormat('jpeg');
$m_img->commentImage('secret-location-' . $m_suffix);
$m_full = trailingslashit($m_upload['path']) . 'bs-audit-' . $m_suffix . '-scaled.jpg';
$m_orig = trailingslashit($m_upload['path']) . 'bs-audit-' . $m_suffix . '.jpg';
$m_img->writeImage($m_full);
$m_img->writeImage($m_orig);
$m_att = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => 'audit', 'post_status' => 'inherit'], $m_full);
$m_plugin->strip_image_metadata_on_upload(['original_image' => basename($m_orig)], $m_att);
$m_untouched = strpos(file_get_contents($m_full), 'secret-location-') !== false;
add_filter('bitstream_strip_image_metadata', '__return_true');
$m_plugin->strip_image_metadata_on_upload(['original_image' => basename($m_orig)], $m_att);
remove_filter('bitstream_strip_image_metadata', '__return_true');
assert_test("Audit uploads: other plugins' and core uploads are not re-encoded", $m_untouched);
assert_test("Audit uploads: metadata is stripped from the image and from WordPress's kept original", strpos(file_get_contents($m_full), 'secret-location-') === false && strpos(file_get_contents($m_orig), 'secret-location-') === false);
wp_delete_attachment($m_att, true);
@unlink($m_orig);
$m_gif = new Imagick();
foreach (['red', 'blue', 'green'] as $m_color) {
    $m_frame = new Imagick();
    $m_frame->newImage(10, 10, new ImagickPixel($m_color));
    $m_frame->setImageFormat('gif');
    $m_gif->addImage($m_frame);
}
$m_gif_path = trailingslashit($m_upload['path']) . 'bs-audit-' . $m_suffix . '.webp';
$m_gif->setFormat('webp');
$m_gif->writeImages($m_gif_path, true);
$m_plugin->strip_metadata_from_file($m_gif_path);
$m_frames = (new Imagick($m_gif_path))->getNumberImages();
@unlink($m_gif_path);
assert_test("Audit uploads: animated images keep all their frames", $m_frames === 3, 'frames=' . $m_frames);

// e/f — likes: atomic per-voter rows, salted anonymous IDs, no public nonce needed.
$m_like_bit = $m_bit();
update_post_meta($m_like_bit, '_bitstream_liked_by', ['user_999999', 'ip_' . md5('203.0.113.9')]);
update_post_meta($m_like_bit, '_bitstream_likes', 2);
wp_set_current_user($m_author);
$m_nonce = wp_create_nonce('bitstream_like_nonce');
$m_r1 = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $m_like_bit, 'nonce' => $m_nonce], $m_author);
$m_r2 = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $m_like_bit, 'nonce' => $m_nonce], $m_author);
assert_test("Audit likes: older likes are migrated and liking twice counts once", ($m_r1['data']['likes'] ?? null) === 3 && ($m_r2['data']['likes'] ?? null) === 3 && get_post_meta($m_like_bit, '_bitstream_liked_by', true) === '', wp_json_encode([$m_r1, $m_r2]));
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand(1, 250);
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$_COOKIE['bitstream_voter'] = str_repeat('a', 32);
$m_r3 = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $m_like_bit], 0);
$_COOKIE['bitstream_voter'] = str_repeat('b', 32);
$m_r4 = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $m_like_bit], 0);
$m_r5 = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $m_like_bit, 'type' => 'unlike'], 0);
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
$m_r6 = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $m_like_bit], 0);
unset($_COOKIE['bitstream_voter']);
$m_voters = get_post_meta($m_like_bit, '_bitstream_like_voter', false);
$m_ip_hashed = false;
foreach ($m_voters as $m_voter) {
    if (strpos($m_voter, md5($_SERVER['REMOTE_ADDR'])) !== false) {
        $m_ip_hashed = true;
    }
}
$_SERVER = $m_server;
assert_test("Audit likes: visitors without a nonce can like; two visitors on one IP both count; unlike works", !empty($m_r3['success']) && ($m_r4['data']['likes'] ?? null) === 5 && ($m_r5['data']['likes'] ?? null) === 4, wp_json_encode([$m_r3, $m_r4, $m_r5]));
assert_test("Audit likes: cross-site anonymous likes are refused", empty($m_r6['success']));
assert_test("Audit likes: anonymous voters are not stored as a plain IP hash", !$m_ip_hashed && (int) get_post_meta($m_like_bit, '_bitstream_likes', true) === 4);
$m_lm = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 1], 0);
assert_test("Audit nonces: load more works for visitors without a nonce (cached pages)", strpos($m_lm['raw'] ?? '', 'bit-card') !== false, substr(wp_json_encode($m_lm), 0, 200));

// g — live preview writes nothing.
wp_set_current_user($m_author);
$m_og_nonce = wp_create_nonce('bitstream_og_fetch_nonce');
$m_before = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
$m_prev = bs_sec_ajax([bitstream_component('link_preview_ajax'), 'handle_render_rebit_preview'], ['nonce' => $m_og_nonce, 'rebit_url' => 'https://example.com/audit-' . $m_suffix, 'rebit_og_title' => 'Manual title'], $m_author);
$m_after = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
assert_test("Audit preview: the live preview renders without creating posts", !empty($m_prev['success']) && strpos($m_prev['data']['rendered_html'] ?? '', 'bit-rebit') !== false && $m_before === $m_after, substr(wp_json_encode($m_prev), 0, 300));

// h — delete goes to the Trash.
$m_del = $m_bit();
wp_set_current_user($m_author);
$m_del_nonce = wp_create_nonce('bitstream_delete_post_nonce');
$m_del_r = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_delete_post'], ['post_id' => $m_del, 'nonce' => $m_del_nonce], $m_author);
assert_test("Audit delete: deleting from the feed moves the bit to the Trash", !empty($m_del_r['success']) && get_post_status($m_del) === 'trash');

// i — settings are saved by admin-post.php, never while rendering the shortcode.
$m_intro = get_option('bitstream_feed_intro_title', '__unset__');
wp_set_current_user($m_admin);
$_POST = ['bitstream_save_feed_intro' => '1', 'bitstream_feed_intro_title' => 'Audit intro ' . $m_suffix, 'bitstream_feed_intro_nonce' => wp_create_nonce('bitstream_feed_intro_save')];
$_REQUEST = $_POST;
bitstream_component('settings_page')->render_settings([]);
$m_after_render = get_option('bitstream_feed_intro_title', '__unset__');
$m_dispatch = new ReflectionMethod('BitStream_Settings_Actions', 'dispatch');
$m_dispatch->setAccessible(true);
$m_result = $m_dispatch->invoke(new BitStream_Settings_Actions());
$m_after_action = get_option('bitstream_feed_intro_title');
$_POST['bitstream_feed_intro_nonce'] = 'bad';
$m_bad = $m_dispatch->invoke(new BitStream_Settings_Actions());
$_POST = [];
$_REQUEST = [];
if ($m_intro === '__unset__') {
    delete_option('bitstream_feed_intro_title');
} else {
    update_option('bitstream_feed_intro_title', $m_intro, false);
}
assert_test("Audit settings: rendering the Settings shortcode never saves a submitted form", $m_after_render === $m_intro);
assert_test("Audit settings: the admin-post handler saves it and reports to the right tab", $m_after_action === 'Audit intro ' . $m_suffix && ($m_result['tab'] ?? '') === 'personalisation');
assert_test("Audit settings: a bad nonce does nothing", $m_bad === null);
assert_test("Audit settings: the handler is registered on admin_post", has_action('admin_post_bitstream_settings') !== false);

// j — logger.
assert_test("Audit logger: no call passes the level first", !preg_match("/Error_Logger::log\('(error|warning|info)',/", bs_src('includes/class-pwa-manager.php')));
assert_test("Audit logger: unused debug page and unreachable AJAX action are gone", !method_exists('BitStream_Error_Logger', 'debug_page') && !has_action('wp_ajax_bitstream_clear_logs'));

// k — OG fetcher.
$m_og_args = null;
$m_og_spy = static function ($pre, $args, $url) use (&$m_og_args) {
    if (strpos($url, 'og-audit') !== false) {
        $m_og_args = $args;
    }
    return $pre;
};
add_filter('pre_http_request', $m_og_spy, 5, 3);
(new BitStream_OG_Fetcher())->fetch_og_data('https://example.com/og-audit-' . $m_suffix);
remove_filter('pre_http_request', $m_og_spy, 5);
assert_test("Audit OG: page downloads are capped and the fetcher does not pose as Chrome", is_array($m_og_args) && (int) ($m_og_args['limit_response_size'] ?? 0) > 0 && strpos($m_og_args['user-agent'] ?? '', 'Chrome/') === false && strpos($m_og_args['user-agent'] ?? '', 'BitStream') !== false);

// l — push messages carry the bit ID (RFC 8291 encryption).
$m_ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
$m_ua_d = openssl_pkey_get_details($m_ua);
$m_ua_pub = "\x04" . str_pad($m_ua_d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($m_ua_d['ec']['y'], 32, "\0", STR_PAD_LEFT);
$m_auth = random_bytes(16);
$m_body = BitStream_Push_Crypto::encrypt('{"post_id":42}', BitStream_Push_Notifications::base64url_encode($m_ua_pub), BitStream_Push_Notifications::base64url_encode($m_auth));
$m_plain_text = false;
if (is_string($m_body) && strlen($m_body) > 86) {
    $m_salt = substr($m_body, 0, 16);
    $m_idlen = ord($m_body[20]);
    $m_as_pub = substr($m_body, 21, $m_idlen);
    $m_cipher = substr($m_body, 21 + $m_idlen);
    $m_secret = openssl_pkey_derive(openssl_pkey_get_public(BitStream_Push_Crypto::public_key_pem($m_as_pub)), $m_ua, 32);
    list($m_cek, $m_nonce12) = BitStream_Push_Crypto::derive_keys($m_secret, $m_auth, $m_ua_pub, $m_as_pub, $m_salt);
    $m_plain_text = openssl_decrypt(substr($m_cipher, 0, -16), 'aes-128-gcm', $m_cek, OPENSSL_RAW_DATA, $m_nonce12, substr($m_cipher, -16));
}
assert_test("Audit push: payloads are encrypted so the subscriber's browser can decrypt them", $m_plain_text === "{\"post_id\":42}\x02", var_export($m_plain_text, true));
$m_push_a = $m_bit(['post_content' => 'First quick bit']);
$m_push_b = $m_bit(['post_content' => 'Second quick bit']);
$m_push_pw = $m_bit(['post_content' => 'Protected secret text', 'post_password' => 'pw']);
$m_pwa = bitstream_component('push_notifications');
$_GET = ['post_id' => $m_push_a];
$m_n1 = bs_sec_ajax([$m_pwa, 'handle_get_latest_notification'], [], 0);
$_GET = ['post_id' => $m_push_pw];
$m_n2 = bs_sec_ajax([$m_pwa, 'handle_get_latest_notification'], [], 0);
$_GET = [];
assert_test("Audit push: a notification shows the bit it was sent for, not just the latest", strpos($m_n1['body'] ?? '', 'First quick bit') !== false && strpos($m_n1['url'] ?? '', 'highlight_bit=' . $m_push_a) !== false, wp_json_encode($m_n1));
assert_test("Audit push: password-protected bits never appear in notifications", strpos(wp_json_encode($m_n2), 'Protected secret') === false);

// n — search.
$m_word_a = 'zqa' . strtolower($m_suffix);
$m_word_b = 'zqb' . strtolower($m_suffix);
$m_s1 = $m_bit(['post_content' => 'Content with ' . $m_word_a]);
update_post_meta($m_s1, '_bitstream_og_title', 'Linked page about ' . $m_word_b);
$m_s2 = $m_bit(['post_content' => 'Hidden', 'post_password' => 'pw']);
update_post_meta($m_s2, '_bitstream_og_title', 'Protected ' . $m_word_a . ' ' . $m_word_b);
wp_set_current_user(0);
$m_found = (new WP_Query(['post_type' => 'bit', 's' => $m_word_a . ' ' . $m_word_b, 'fields' => 'ids', 'posts_per_page' => 10]))->posts;
$m_excl = (new WP_Query(['post_type' => 'bit', 's' => $m_word_a . ' -' . $m_word_b, 'fields' => 'ids', 'posts_per_page' => 10]))->posts;
assert_test("Audit search: words may match in different fields (content + link title)", in_array($m_s1, $m_found, true));
assert_test("Audit search: password-protected bits stay out of visitors' results", !in_array($m_s2, $m_found, true));
assert_test("Audit search: excluded words work with meta fields", !in_array($m_s1, $m_excl, true));

// o — auto titles.
$m_date = '2001-02-03 10:00:00';
$m_t_draft = $m_bit(['post_status' => 'draft', 'post_date' => $m_date]);
$m_t1 = $m_bit(['post_date' => $m_date]);
$m_t2 = $m_bit(['post_date' => $m_date]);
assert_test("Audit titles: drafts do not take a number", strpos(get_the_title($m_t_draft), 'Bit #') !== 0, get_the_title($m_t_draft));
assert_test("Audit titles: published bits are numbered without gaps", get_the_title($m_t1) === 'Bit #2001-02-03:001' && get_the_title($m_t2) === 'Bit #2001-02-03:002', get_the_title($m_t1) . ' / ' . get_the_title($m_t2));
wp_update_post(['ID' => $m_t2, 'post_title' => 'Bit #2001-02-03:999']);
$m_t3 = $m_bit(['post_date' => $m_date]);
wp_publish_post($m_t_draft);
assert_test("Audit titles: more than 999 bits in a day keep counting", get_the_title($m_t3) === 'Bit #2001-02-03:1000' && get_the_title($m_t_draft) === 'Bit #2001-02-03:1001', get_the_title($m_t3) . ' / ' . get_the_title($m_t_draft));

// Clean up.
foreach ($m_posts as $m_pid) {
    if ($m_pid > 0) {
        wp_delete_post($m_pid, true);
    }
}
wp_delete_user($m_author);
remove_filter('pre_http_request', $sec_http_block, 10);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Second audit — phase A (data loss & leaks)
// -----------------------------------------------------------------------------
echo "Second audit, phase A:\n";
add_filter('pre_http_request', $sec_http_block, 10, 3);
$a2_suffix = wp_generate_password(6, false, false);
$a2_author = wp_insert_user(['user_login' => 'bs_a2_' . $a2_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'bs_a2_' . $a2_suffix . '@example.com', 'role' => 'author']);
$a2_posts = [];
$a2_bit = static function ($args = []) use (&$a2_posts, $a2_author) {
    $id = wp_insert_post(array_merge(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $a2_author, 'post_content' => 'Phase A bit'], $args));
    $a2_posts[] = $id;
    return $id;
};

// A1 — leaving the page never auto-saves over a published bit.
$a2_pub = $a2_bit(['post_content' => 'Published text']);
$a2_draft = $a2_bit(['post_content' => 'Draft text', 'post_status' => 'draft']);
wp_set_current_user($a2_author);
$a2_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
$a2_r1 = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $a2_nonce, 'composer_type' => 'bit', 'edit_post_id' => $a2_pub, 'bit_content' => 'Published text unsaved', 'save_as_draft' => '1', 'is_auto_draft' => '1'], $a2_author);
$a2_r2 = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $a2_nonce, 'composer_type' => 'bit', 'edit_post_id' => $a2_draft, 'bit_content' => 'Draft text more', 'save_as_draft' => '1', 'is_auto_draft' => '1'], $a2_author);
clean_post_cache($a2_pub);
clean_post_cache($a2_draft);
assert_test("Audit2 A1: auto-save on leave cannot unpublish or change a published bit", empty($a2_r1['success']) && get_post_status($a2_pub) === 'publish' && get_post_field('post_content', $a2_pub) === 'Published text', wp_json_encode($a2_r1));
assert_test("Audit2 A1: auto-save on leave still updates drafts", !empty($a2_r2['success']) && get_post_status($a2_draft) === 'draft' && strpos(get_post_field('post_content', $a2_draft), 'Draft text more') !== false, wp_json_encode($a2_r2));

// A2 — password-protected bits show only the password form.
$a2_pw = $a2_bit(['post_content' => 'PWSECRET' . $a2_suffix . ' #pwtag', 'post_password' => 'secret']);
update_post_meta($a2_pw, '_bitstream_mood_emoji', '🙂');
update_post_meta($a2_pw, '_bitstream_mood_emotion', 'MOODSECRET');
$a2_quoter = $a2_bit(['post_content' => 'I quote it']);
update_post_meta($a2_quoter, '_bitstream_quoted_bit', $a2_pw);
wp_set_current_user(0);
$a2_card = BitStream_Content_Display::render_card($a2_pw);
$a2_qcard = BitStream_Content_Display::render_card($a2_quoter);
$a2_lm = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 1, 'highlight_bit' => $a2_pw], 0);
assert_test("Audit2 A2: a protected bit's card shows the password form, not its text or mood", strpos($a2_card, 'PWSECRET') === false && strpos($a2_card, 'MOODSECRET') === false && strpos($a2_card, 'post_password') !== false);
assert_test("Audit2 A2: quoting a protected bit does not reveal it", strpos($a2_qcard, 'PWSECRET') === false && strpos($a2_qcard, 'password protected') !== false);
assert_test("Audit2 A2: load more / highlight does not reveal it", strpos($a2_lm['raw'] ?? wp_json_encode($a2_lm), 'PWSECRET') === false);
wp_set_current_user($a2_author);
wp_set_current_user(0);

// A3 — publishing a scheduled rebit keeps the author's link-card edits.
$a2_og_stub = static function ($pre, $args, $url) {
    return ['headers' => [], 'body' => '<html><head><meta property="og:title" content="Remote T"><meta property="og:description" content="REMOTE DESC"><meta property="og:image" content="https://example.com/remote.jpg"></head></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
};
remove_filter('pre_http_request', $sec_http_block, 10);
add_filter('pre_http_request', $a2_og_stub, 1, 3);
$a2_rebit = $a2_bit(['post_status' => 'future', 'post_date' => gmdate('Y-m-d H:i:s', time() + 3600)]);
update_post_meta($a2_rebit, 'bitstream_rebit_url', 'https://example.com/a2-' . $a2_suffix);
update_post_meta($a2_rebit, '_bitstream_og_title', 'My title');
update_post_meta($a2_rebit, '_bitstream_og_desc', 'MY EDITED DESC');
wp_publish_post($a2_rebit);
$a2_admin_rebit = $a2_bit();
update_post_meta($a2_admin_rebit, 'bitstream_rebit_url', 'https://example.com/a2b-' . $a2_suffix);
wp_update_post(['ID' => $a2_admin_rebit, 'post_content' => 'resave']);
remove_filter('pre_http_request', $a2_og_stub, 1);
add_filter('pre_http_request', $sec_http_block, 10, 3);
assert_test("Audit2 A3: a scheduled rebit keeps its edited description and removed image when it publishes", get_post_meta($a2_rebit, '_bitstream_og_desc', true) === 'MY EDITED DESC' && get_post_meta($a2_rebit, '_bitstream_og_image', true) === '');
assert_test("Audit2 A3: a rebit without link data still gets it filled in on save", get_post_meta($a2_admin_rebit, '_bitstream_og_title', true) !== '' && get_post_meta($a2_admin_rebit, '_bitstream_og_desc', true) === 'REMOTE DESC', wp_json_encode(get_post_meta($a2_admin_rebit)));

// A4 — media of a trashed bit is kept until the Trash is emptied.
$a2_trash_bit = $a2_bit();
$a2_att = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'a2', 'post_status' => 'inherit', 'post_parent' => $a2_trash_bit], 'a2-' . $a2_suffix . '.png');
wp_trash_post($a2_trash_bit);
assert_test("Audit2 A4: media of a bit in the Trash counts as used", BitStream_Media::is_attachment_used($a2_att));
wp_delete_post($a2_trash_bit, true);
assert_test("Audit2 A4: emptying the Trash still removes the bit's media", get_post($a2_att) === null);

foreach ($a2_posts as $a2_pid) {
    if (get_post($a2_pid)) {
        wp_delete_post($a2_pid, true);
    }
}
wp_delete_user($a2_author);
remove_filter('pre_http_request', $sec_http_block, 10);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Second audit, phases B and C
// -----------------------------------------------------------------------------
echo "Second audit, phases B and C:\n";
add_filter('pre_http_request', $sec_http_block, 10, 3);
$b2_suffix = wp_generate_password(6, false, false);
$b2_author = wp_insert_user(['user_login' => 'bs_b2a_' . $b2_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'bs_b2a_' . $b2_suffix . '@example.com', 'role' => 'author']);
$b2_other = wp_insert_user(['user_login' => 'bs_b2o_' . $b2_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'bs_b2o_' . $b2_suffix . '@example.com', 'role' => 'contributor']);
$b2_editor = wp_insert_user(['user_login' => 'bs_b2e_' . $b2_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'bs_b2e_' . $b2_suffix . '@example.com', 'role' => 'editor']);
$b2_posts = [];
$b2_bit = static function ($args = []) use (&$b2_posts, $b2_author) {
    $id = wp_insert_post(array_merge(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $b2_author, 'post_content' => 'Phase B bit ' . wp_generate_password(6, false, false)], $args));
    $b2_posts[] = $id;
    return $id;
};

// B1 — pages under the feed's address are served instead of a 404.
$b2_base = BitStream_Addresses::base();
$b2_parent = get_page_by_path($b2_base, OBJECT, 'page');
$b2_made_parent = false;
if (!$b2_parent) {
    $b2_parent = get_post(wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'BitStream', 'post_name' => $b2_base]));
    $b2_made_parent = true;
}
$b2_child = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Child', 'post_name' => 'bschild-' . strtolower($b2_suffix), 'post_parent' => $b2_parent->ID]);
$b2_child_slug = get_post_field('post_name', $b2_child);
$b2_slug_bit = $b2_bit(['post_name' => 'bsbit-' . strtolower($b2_suffix)]);
$b2_resolver = bitstream_component('addresses');
global $wp;
$b2_old_request = $wp->request ?? '';
$wp->request = $b2_base . '/' . $b2_child_slug;
$b2_q1 = $b2_resolver->resolve_request(['bit' => $b2_child_slug, 'post_type' => 'bit', 'name' => $b2_child_slug]);
$wp->request = $b2_base . '/' . get_post_field('post_name', $b2_slug_bit);
$b2_q2 = $b2_resolver->resolve_request(['bit' => get_post_field('post_name', $b2_slug_bit), 'post_type' => 'bit', 'name' => get_post_field('post_name', $b2_slug_bit)]);
$wp->request = $b2_old_request;
assert_test("Audit2 B1: a page under the feed page resolves to the page", ($b2_q1['pagename'] ?? '') === $b2_base . '/' . $b2_child_slug, wp_json_encode($b2_q1));
assert_test("Audit2 B1: a bit permalink still resolves to the bit", ($b2_q2['bit'] ?? '') !== '' && empty($b2_q2['pagename']), wp_json_encode($b2_q2));
wp_delete_post($b2_child, true);
if ($b2_made_parent) {
    wp_delete_post($b2_parent->ID, true);
}

// B2 — uploads are media only and size-capped.
$b2_mimes = BitStream_Media::allowed_media_mimes();
$b2_mime_values = array_values($b2_mimes);
assert_test("Audit2 B2: uploads accept images and video only", in_array('image/jpeg', $b2_mime_values, true) && in_array('video/mp4', $b2_mime_values, true) && !in_array('application/pdf', $b2_mime_values, true) && !in_array('application/zip', $b2_mime_values, true));
$b2_cap = static function () { return 1234; };
add_filter('bitstream_max_upload_size', $b2_cap);
$b2_max = BitStream_Media::max_upload_bytes();
remove_filter('bitstream_max_upload_size', $b2_cap);
assert_test("Audit2 B2: the upload size limit can be changed with bitstream_max_upload_size", $b2_max === 1234 && BitStream_Media::max_upload_bytes() >= 256 * MB_IN_BYTES);
require_once ABSPATH . 'wp-admin/includes/file.php';
$b2_tmp = wp_tempnam('bs-b2');
file_put_contents($b2_tmp, str_repeat('x', 2048));
$_FILES = ['media' => ['name' => 'big.jpg', 'type' => 'image/jpeg', 'tmp_name' => $b2_tmp, 'error' => 0, 'size' => 2048]];
add_filter('bitstream_max_upload_size', $b2_cap);
wp_set_current_user($b2_author);
$b2_up = bs_sec_ajax([bitstream_component('media_ajax'), 'handle_upload_media'], ['nonce' => wp_create_nonce('bitstream_media_upload_nonce')], $b2_author);
remove_filter('bitstream_max_upload_size', $b2_cap);
$_FILES = [];
@unlink($b2_tmp);
assert_test("Audit2 B2: a file over the limit is refused", empty($b2_up['success']) && strpos((string) ($b2_up['data'] ?? ''), 'maximum upload size') !== false, wp_json_encode($b2_up));
wp_set_current_user($b2_author);
$b2_local = BitStream_Client_Data::get_localized_data();
$b2_part = BitStream_Media::upload_part_bytes();
$b2_php = min(array_filter(array_map('wp_convert_hr_to_bytes', [ini_get('upload_max_filesize'), ini_get('post_max_size')])) ?: [PHP_INT_MAX]);
assert_test("Uploads: a part is never larger than PHP takes in one request", $b2_part >= 256 * KB_IN_BYTES && $b2_part <= min(5 * MB_IN_BYTES, $b2_php) && $b2_local['upload_part_bytes'] === $b2_part, "$b2_part of $b2_php");
assert_test("Audit2 B2: the limit and sign-in state are passed to the browser", ($b2_local['max_upload_bytes'] ?? 0) > 0 && ($b2_local['is_logged_in'] ?? null) === true);

// B3 — a signed-in user's like is shown on any device.
$b2_liked = $b2_bit();
BitStream_Likes::apply_like($b2_liked, 'user_' . $b2_other, true);
wp_set_current_user($b2_other);
$b2_card_liker = BitStream_Content_Display::render_card($b2_liked);
wp_set_current_user($b2_author);
$b2_card_other = BitStream_Content_Display::render_card($b2_liked);
wp_set_current_user(0);
assert_test("Audit2 B3: the like button is rendered liked for the user who liked it", strpos($b2_card_liker, 'bit-like bit-action liked') !== false);
assert_test("Audit2 B3: other users do not see it liked", strpos($b2_card_other, 'bit-like bit-action liked') === false && strpos($b2_card_other, 'bit-like bit-action') !== false);

// B4 — editing someone else's bit refreshes the author's counts.
$b2_edit_target = $b2_bit(['post_content' => 'Editor will change this']);
update_user_meta($b2_author, '_bitstream_draft_count', 99);
remove_action('transition_post_status', ['BitStream_Composer_Form', 'flush_user_post_counts_on_transition'], 10); // test the composer's own flush
wp_set_current_user($b2_editor);
$b2_er = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit', 'edit_post_id' => $b2_edit_target, 'bit_content' => 'Editor changed this'], $b2_editor);
add_action('transition_post_status', ['BitStream_Composer_Form', 'flush_user_post_counts_on_transition'], 10, 3);
assert_test("Audit2 B4: the bit author's cached counts are cleared when an editor saves their bit", !empty($b2_er['success']) && get_user_meta($b2_author, '_bitstream_draft_count', true) === '', wp_json_encode([$b2_er, get_user_meta($b2_author, '_bitstream_draft_count', true), get_post_field('post_content', $b2_edit_target)]));

// B5 — protected bits are not announced by push.
$b2_push_opt = get_option('bitstream_enable_push_notifications', '1');
update_option('bitstream_enable_push_notifications', '1');
$b2_pw_bit = $b2_bit(['post_status' => 'draft', 'post_password' => 'secret']);
$b2_open_bit = $b2_bit(['post_status' => 'draft']);
wp_publish_post($b2_pw_bit);
wp_publish_post($b2_open_bit);
$b2_pw_sched = wp_next_scheduled('bitstream_send_push_notifications_job', [$b2_pw_bit]);
$b2_open_sched = wp_next_scheduled('bitstream_send_push_notifications_job', [$b2_open_bit]);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [$b2_pw_bit]);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [$b2_open_bit]);
update_option('bitstream_enable_push_notifications', $b2_push_opt);
assert_test("Audit2 B5: publishing a password-protected bit sends no push", $b2_pw_sched === false);
assert_test("Audit2 B5: publishing a normal bit still sends a push", $b2_open_sched !== false);

// C1 — attachment details need read access to the attachment.
$b2_hidden_parent = $b2_bit(['post_status' => 'draft']);
$b2_hidden_att = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'c1', 'post_status' => 'inherit', 'post_parent' => $b2_hidden_parent, 'post_author' => $b2_author], 'c1-' . $b2_suffix . '.png');
wp_set_current_user($b2_other);
$b2_c1 = bs_sec_ajax([bitstream_component('media_ajax'), 'handle_get_attachment_data'], ['nonce' => wp_create_nonce('bitstream_media_upload_nonce'), 'attachment_id' => $b2_hidden_att], $b2_other);
wp_set_current_user($b2_author);
$b2_c1_own = bs_sec_ajax([bitstream_component('media_ajax'), 'handle_get_attachment_data'], ['nonce' => wp_create_nonce('bitstream_media_upload_nonce'), 'attachment_id' => $b2_hidden_att], $b2_author);
assert_test("Audit2 C1: another user's private attachment details are refused", empty($b2_c1['success']), wp_json_encode($b2_c1));
assert_test("Audit2 C1: the owner still gets their attachment details", !empty($b2_c1_own['success']), wp_json_encode($b2_c1_own));
wp_delete_attachment($b2_hidden_att, true);

// C2 — renaming a mood refreshes the mood counts.
$b2_mood_bit = $b2_bit();
update_post_meta($b2_mood_bit, '_bitstream_mood_emoji', '🙂');
update_post_meta($b2_mood_bit, '_bitstream_mood_emotion', 'b2mood' . $b2_suffix);
$b2_mood_other = $b2_bit(['post_author' => $b2_editor]);
update_post_meta($b2_mood_other, '_bitstream_mood_emoji', '🙂');
update_post_meta($b2_mood_other, '_bitstream_mood_emotion', 'b2mood' . $b2_suffix);
set_transient('bitstream_emotion_counts', ['stale' => 1], HOUR_IN_SECONDS);
wp_set_current_user($b2_author);
$b2_c2 = bs_sec_ajax([bitstream_component('moods'), 'handle_save_custom_moods'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'mood_count' => '0', 'old_mood' => '🙂|b2mood' . $b2_suffix, 'new_mood' => '😀|b2renamed'], $b2_author);
clean_post_cache($b2_mood_bit);
clean_post_cache($b2_mood_other);
assert_test("Moods: renaming one changes the author's own bits only, emoji included", get_post_meta($b2_mood_bit, '_bitstream_mood_emoji', true) === '😀' && get_post_meta($b2_mood_other, '_bitstream_mood_emotion', true) === 'b2mood' . $b2_suffix);
assert_test("Audit2 C2: renaming a mood clears the cached mood counts", !empty($b2_c2['success']) && get_transient('bitstream_emotion_counts') === false && get_post_meta($b2_mood_bit, '_bitstream_mood_emotion', true) === 'b2renamed', wp_json_encode([$b2_c2, get_transient('bitstream_emotion_counts'), get_post_meta($b2_mood_bit, '_bitstream_mood_emotion', true)]));

// The mood list is sent as plain fields with their count, so a list PHP cut short is never saved.
$b2_list = ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'mood_count' => '2', 'moods' => ['😀|"quoted" \\_/ & 50%', '🙂|it\'s | fine']];
$b2_saved = bs_sec_ajax([bitstream_component('moods'), 'handle_save_custom_moods'], wp_slash($b2_list), $b2_author);
$b2_kept = [['emoji' => '😀', 'emotion' => '"quoted" \\_/ & 50%'], ['emoji' => '🙂', 'emotion' => "it's | fine"]];
assert_test("Moods: the list is saved as typed", !empty($b2_saved['success']) && get_user_meta($b2_author, '_bitstream_custom_moods', true) === $b2_kept, wp_json_encode(get_user_meta($b2_author, '_bitstream_custom_moods', true)));
$b2_cut = bs_sec_ajax([bitstream_component('moods'), 'handle_save_custom_moods'], wp_slash(['mood_count' => '3'] + $b2_list), $b2_author);
assert_test("Moods: an incomplete list is refused and the saved one kept", empty($b2_cut['success']) && get_user_meta($b2_author, '_bitstream_custom_moods', true) === $b2_kept, wp_json_encode($b2_cut));

foreach ($b2_posts as $b2_pid) {
    if (get_post($b2_pid)) {
        wp_delete_post($b2_pid, true);
    }
}
wp_delete_user($b2_author);
wp_delete_user($b2_other);
wp_delete_user($b2_editor);
remove_filter('pre_http_request', $sec_http_block, 10);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Third audit
// -----------------------------------------------------------------------------
echo "Third audit:\n";
$c3_suffix = strtolower(wp_generate_password(6, false, false));
$c3_author = wp_insert_user(['user_login' => 'bs_c3a_' . $c3_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'c3author' . $c3_suffix . '@example.com', 'role' => 'author', 'display_name' => 'C3 Author']);
$c3_posts = [];
$c3_bit = static function ($args = []) use (&$c3_posts, $c3_author) {
    $id = wp_insert_post(array_merge(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $c3_author, 'post_content' => 'Third audit bit'], $args));
    $c3_posts[] = $id;
    return $id;
};

// C3-1 — comments of locked bits; one shared comment form.
$c3_locked = $c3_bit(['post_content' => 'locked', 'post_password' => 'pw', 'comment_status' => 'open']);
wp_insert_comment(['comment_post_ID' => $c3_locked, 'comment_content' => 'C3SECRET' . $c3_suffix, 'comment_approved' => 1, 'comment_author' => 'x']);
$c3_open = $c3_bit(['post_content' => 'open for comments', 'comment_status' => 'open']);
wp_set_current_user(0);
$c3_form_post = new ReflectionProperty('BitStream_Comments', 'comment_form_post_id');
$c3_form_post->setAccessible(true);
$c3_form_post->setValue(null, 0); // as on a new page: cards printed by earlier tests are deleted
$c3_locked_card = BitStream_Content_Display::render_card($c3_locked);
$c3_open_card = BitStream_Content_Display::render_card($c3_open);
ob_start();
BitStream_Comments::print_comment_form();
$c3_form = ob_get_clean();
assert_test("Audit3 H1: a locked bit's comments and comment form are hidden", strpos($c3_locked_card, 'C3SECRET') === false && strpos($c3_locked_card, 'bit-comment-form') === false && strpos($c3_locked_card, 'bit-comment-toggle') === false);
assert_test("Audit3 M1: cards hold an empty comment-form slot, not a form with fixed IDs", strpos($c3_open_card, 'class="bit-comment-form" data-post-id="' . $c3_open . '"') !== false && strpos($c3_open_card, 'id="respond"') === false);
assert_test("Audit3 M1: the page prints one comment form, with a labelled comment field", substr_count($c3_form, 'id="respond"') === 1 && preg_match('/name=[\'"]comment_post_ID[\'"]/', $c3_form) && strpos($c3_form, 'aria-label="Comment"') !== false);

// C3-2 — RSS: no emails, real titles, UTC dates, no locked bits.
$c3_feed_bit = $c3_bit(['post_content' => 'Feed bit ' . $c3_suffix]);
$c3_feed_locked = $c3_bit(['post_content' => 'Feed locked ' . $c3_suffix, 'post_password' => 'pw']);
$c3_feed = wp_remote_retrieve_body(wp_remote_get($bs_internal_url . '/bitstream/feed/', $internal_headers));
$c3_item_start = strpos($c3_feed, get_the_title($c3_feed_bit));
assert_test("Audit3 H2: the RSS feed contains no author email addresses", $c3_feed !== '' && strpos($c3_feed, 'c3author' . $c3_suffix . '@example.com') === false && strpos($c3_feed, '<author>') === false && strpos($c3_feed, '<dc:creator>C3 Author</dc:creator>') !== false);
assert_test("Audit3 M5: RSS items use the bit's title and its UTC time", $c3_item_start !== false && strpos($c3_feed, '<pubDate>' . get_post_time('D, d M Y H:i:s +0000', true, $c3_feed_bit, false) . '</pubDate>') !== false);
assert_test("Audit3 M4: locked bits are left out of the RSS feed", strpos($c3_feed, get_the_title($c3_feed_locked)) === false && strpos($c3_feed, 'pwbox-' . $c3_feed_locked) === false);

// C3-3 — shared text survives the composer URL.
$c3_shared = 'Tom & Jerry #1 +50% off';
$c3_url = BitStream_Shortcodes::get_feed_page_url(['shared_text' => $c3_shared, 'shared_url' => 'https://a.example/?x=1&y=2']);
parse_str((string) wp_parse_url($c3_url, PHP_URL_QUERY), $c3_q);
assert_test("Audit3 M2: shared text and links keep '&', '#', '+' and '%'", ($c3_q['shared_text'] ?? '') === $c3_shared && ($c3_q['shared_url'] ?? '') === 'https://a.example/?x=1&y=2', $c3_url);

// C3-4 — hashtag filter is exact; locked bits stay out of filters and counts.
$c3_tag = 'cthree' . $c3_suffix;
$c3_t1 = $c3_bit(['post_content' => 'about #' . $c3_tag]);
$c3_t2 = $c3_bit(['post_content' => 'about #' . $c3_tag . 'longer']);
$c3_t3 = $c3_bit(['post_content' => 'see https://example.com/page#' . $c3_tag]);
$c3_t4 = $c3_bit(['post_content' => 'secret #' . $c3_tag, 'post_password' => 'pw']);
update_post_meta($c3_t4, '_bitstream_mood_emotion', 'c3mood' . $c3_suffix);
update_post_meta($c3_t4, '_bitstream_mood_emoji', '🙂');
$c3_lm = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 1, 'filter_hashtag' => $c3_tag], 0);
$c3_lm_html = $c3_lm['raw'] ?? '';
assert_test("Audit3 M3: the hashtag filter shows only bits with that exact tag", strpos($c3_lm_html, 'id="bit-' . $c3_t1 . '"') !== false && strpos($c3_lm_html, 'id="bit-' . $c3_t2 . '"') === false && strpos($c3_lm_html, 'id="bit-' . $c3_t3 . '"') === false);
assert_test("Audit3 M4: filtering by a hashtag does not reveal a locked bit", strpos($c3_lm_html, 'id="bit-' . $c3_t4 . '"') === false);
$c3_lm2 = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 1, 'filter_emotion' => 'c3mood' . $c3_suffix], 0);
assert_test("Audit3 M4: filtering by a mood does not reveal a locked bit", strpos($c3_lm2['raw'] ?? '', 'id="bit-' . $c3_t4 . '"') === false);
delete_transient('bitstream_hashtag_counts');
delete_transient('bitstream_emotion_counts');
$c3_tags = BitStream_Hashtags::get_hashtag_counts();
$c3_moods = BitStream_Moods::get_emotion_counts();
assert_test("Audit3 M4: locked bits are not counted in the sidebar hashtags and moods", ($c3_tags[$c3_tag] ?? 0) === 1 && !isset($c3_moods['c3mood' . $c3_suffix]), wp_json_encode($c3_tags[$c3_tag] ?? null));

// C3-5 — REST hides a locked rebit's link.
$c3_rebit = $c3_bit(['post_content' => 'locked rebit', 'post_password' => 'pw']);
update_post_meta($c3_rebit, 'bitstream_rebit_url', 'https://example.com/c3-' . $c3_suffix);
wp_set_current_user(0);
$c3_rest = rest_do_request(new WP_REST_Request('GET', '/wp/v2/bit/' . $c3_rebit))->get_data();
assert_test("Audit3 M4: the REST API does not show a locked rebit's link", ($c3_rest['meta']['bitstream_rebit_url'] ?? 'missing') === '', wp_json_encode($c3_rest['meta'] ?? null));

// C3-6 — scheduling uses the writer's exact moment (UTC).
$c3_when = gmdate('Y-m-d\TH:i', time() + 3 * DAY_IN_SECONDS);
wp_set_current_user($c3_author);
$c3_sched = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit', 'bit_content' => 'Scheduled C3', 'bit_schedule_enabled' => '1', 'bit_schedule_datetime' => '2001-01-01T00:00', 'bit_schedule_utc' => $c3_when . ':00.000Z'], $c3_author);
$c3_sched_id = (int) ($c3_sched['data']['post_id'] ?? 0);
if ($c3_sched_id) {
    $c3_posts[] = $c3_sched_id;
}
assert_test("Audit3 M6: a scheduled bit publishes at the moment the writer picked (sent in UTC)", $c3_sched_id && get_post_status($c3_sched_id) === 'future' && get_post_field('post_date_gmt', $c3_sched_id) === str_replace('T', ' ', $c3_when) . ':00', wp_json_encode($c3_sched));

// C3-7 — rate limit: fixed window, client IP filter.
wp_set_current_user(0);
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand(1, 250);
$c3_rl = [BitStream_Rate_Limit::hit('c3test', 2, 60), BitStream_Rate_Limit::hit('c3test', 2, 60), BitStream_Rate_Limit::hit('c3test', 2, 60)];
$c3_ip_filter = static function () { return '203.0.113.' . wp_rand(1, 250); };
add_filter('bitstream_client_ip', $c3_ip_filter);
$c3_rl_other = BitStream_Rate_Limit::hit('c3test', 2, 60);
remove_filter('bitstream_client_ip', $c3_ip_filter);
assert_test("Audit3 M7: the rate limit allows the limit then refuses", $c3_rl === [true, true, false]);
assert_test("Audit3 M7: the client IP can be set with bitstream_client_ip (proxies/CDNs)", $c3_rl_other === true);

// C3-8 — unfinished chunk uploads are capped and pruned.
$c3_chunks = trailingslashit(wp_upload_dir()['basedir']) . 'bitstream-chunks/c3test-' . $c3_suffix;
for ($i = 0; $i < BitStream_Media::MAX_PARALLEL_UPLOADS; $i++) {
    wp_mkdir_p($c3_chunks . '/up' . $i);
    file_put_contents($c3_chunks . '/up' . $i . '/000000.part', 'x');
}
$c3_slot = new ReflectionMethod('BitStream_Media_Ajax', 'prepare_chunk_slot');
$c3_slot->setAccessible(true);
$c3_full = $c3_slot->invoke(null, $c3_chunks);
touch($c3_chunks . '/up0/000000.part', time() - 2 * DAY_IN_SECONDS);
touch($c3_chunks . '/up0', time() - 2 * DAY_IN_SECONDS);
$c3_free = $c3_slot->invoke(null, $c3_chunks);
assert_test("Audit3 L1: a writer cannot start more parallel chunked uploads than the cap", $c3_full === false);
assert_test("Audit3 L1: uploads untouched for a day are removed and free a slot", $c3_free === true && !is_dir($c3_chunks . '/up0'));
foreach ((array) glob($c3_chunks . '/*/*.part') as $c3_part) {
    @unlink($c3_part);
}
foreach ((array) glob($c3_chunks . '/*', GLOB_ONLYDIR) as $c3_dir) {
    @rmdir($c3_dir);
}
@rmdir($c3_chunks);

// C3-9 — push subscription list updates.
$c3_subs_backup = get_option('bitstream_push_subscriptions', []);
$c3_fake = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/c3-' . $c3_suffix, 'keys' => ['p256dh' => 'x', 'auth' => 'y']];
$c3_ok = BitStream_Push_Notifications::update_push_subscriptions(static function ($list) use ($c3_fake) {
    $list[] = $c3_fake;
    return $list;
});
$c3_after = get_option('bitstream_push_subscriptions', []);
update_option('bitstream_push_subscriptions', $c3_subs_backup, false);
assert_test("Audit3 L4: push subscriptions are updated under a lock", $c3_ok === true && in_array($c3_fake, (array) $c3_after, true));

// C3-10 — Mastodon previews, hashtag list for visitors.
$c3_card_html = BitStream_Embed_Renderer::card(['provider' => 'mastodon', 'type' => 'post', 'url' => 'https://mastodon.social/@a/1', 'media' => [['type' => 'image', 'url' => 'https://files.example/original.jpg', 'thumb' => 'https://files.example/small.jpg', 'thumb_width' => 640, 'width' => 2000, 'height' => 1500, 'alt' => '']]]);
assert_test("Audit3 L5: images with a smaller preview get a srcset", strpos($c3_card_html, 'srcset="https://files.example/small.jpg 640w, https://files.example/original.jpg 2000w"') !== false, $c3_card_html);
wp_set_current_user(0);
$c3_local = BitStream_Client_Data::get_localized_data();
assert_test("Audit3 L6: visitors are not sent the hashtag list", $c3_local['hashtags'] === []);

foreach ($c3_posts as $c3_pid) {
    if ($c3_pid && get_post($c3_pid)) {
        wp_delete_post($c3_pid, true);
    }
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($c3_author);
delete_transient('bitstream_hashtag_counts');
delete_transient('bitstream_emotion_counts');
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Duplicate code cleanup (AUDIT.md 5b)
// -----------------------------------------------------------------------------
echo "Duplicate code cleanup:\n";
$d5_suffix = strtolower(wp_generate_password(6, false, false));
$d5_author = wp_insert_user(['user_login' => 'bs_d5_' . $d5_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'd5' . $d5_suffix . '@example.com', 'role' => 'author', 'display_name' => 'D5 Author']);
$d5_posts = [];
$d5_bit = static function ($args = []) use (&$d5_posts, $d5_author) {
    $id = wp_insert_post(array_merge(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $d5_author, 'post_content' => 'Cleanup bit'], $args));
    $d5_posts[] = $id;
    return $id;
};

// One edit-data endpoint for every way of opening a bit in the composer.
assert_test("Cleanup: the unused and duplicate edit-data endpoints are gone", !has_action('wp_ajax_bitstream_get_post_data') && !has_action('wp_ajax_bitstream_get_draft_data') && has_action('wp_ajax_bitstream_get_post_edit_data'));

$d5_quoted = $d5_bit(['post_content' => 'Quoted original ' . $d5_suffix]);
$d5_draft = $d5_bit(['post_status' => 'draft', 'post_content' => 'Draft that quotes']);
update_post_meta($d5_draft, '_bitstream_quoted_bit', $d5_quoted);
wp_set_current_user($d5_author);
$d5_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
$d5_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_get_post_edit_data'], ['nonce' => $d5_nonce, 'post_id' => $d5_draft], $d5_author);
$d5_data = $d5_res['data'] ?? [];
assert_test("Cleanup: opening a draft that quotes a bit returns its quote (saving no longer drops it)", !empty($d5_res['success']) && (int) ($d5_data['quote_post_id'] ?? 0) === $d5_quoted && strpos((string) ($d5_data['quote_preview_html'] ?? ''), 'Quoted original ' . $d5_suffix) !== false, wp_json_encode($d5_res));

$d5_rebit = $d5_bit(['post_status' => 'draft', 'post_content' => '']);
update_post_meta($d5_rebit, 'bitstream_rebit_url', 'https://example.com/page?a=1&b=2');
update_post_meta($d5_rebit, '_bitstream_rebit_attachment_id', 987654);
update_post_meta($d5_rebit, '_bitstream_attachment_id', 123456);
$d5_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_get_post_edit_data'], ['nonce' => $d5_nonce, 'post_id' => $d5_rebit], $d5_author);
$d5_data = $d5_res['data'] ?? [];
assert_test("Cleanup: a rebit opens with its own image and an unescaped link", ($d5_data['post_type'] ?? '') === 'rebit' && (int) ($d5_data['rebit_attachment_id'] ?? 0) === 987654 && ($d5_data['rebit_url'] ?? '') === 'https://example.com/page?a=1&b=2', wp_json_encode($d5_data));

$d5_gallery = 'Hello there<div class="bitstream-gallery bitstream-gallery-4" data-attachment-ids="1,2,3,4,5"><div class="bitstream-gallery-item"><img src="a.jpg"></div><div class="bitstream-gallery-item bitstream-gallery-item-has-overlay"><img src="b.jpg"><div class="bitstream-gallery-overlay"><span>+2</span></div></div></div>';
assert_test("Cleanup: the text to edit leaves out whole media galleries (no '+2' overlay text)", BitStream_Bit::text($d5_gallery) === 'Hello there', BitStream_Bit::text($d5_gallery));

// Feed filters are read and queried in one place.
$d5_filters = BitStream_Feed_Query::read_filters(['bitstream_type' => 'evil', 'bitstream_month' => '2024-1', 'bitstream_hashtag' => '#bad tag', 'bitstream_search' => '  hi  ', 'bitstream_emotion' => 'happy'], 'bitstream_');
assert_test("Cleanup: feed filters are sanitised the same way for the page and load more", $d5_filters === ['type' => 'all', 'emotion' => 'happy', 'month' => '', 'search' => 'hi', 'hashtag' => ''], wp_json_encode($d5_filters));
$d5_args = BitStream_Feed_Query::build_args(['type' => 'rebits', 'emotion' => '', 'month' => '2024-03', 'search' => '', 'hashtag' => 'tag'], 10, 2);
assert_test("Cleanup: the feed query combines type, hashtag and month and hides locked bits for hashtags", count($d5_args['meta_query']) === 1 && ($d5_args['tax_query'][0]['taxonomy'] ?? '') === BitStream_Hashtags::TAXONOMY && $d5_args['tax_query'][0]['terms'] === 'tag' && $d5_args['date_query'][0]['monthnum'] === 3 && $d5_args['has_password'] === false && $d5_args['paged'] === 2, wp_json_encode($d5_args));

$d5_sidebar = new BitStream_Feed_Sidebar(['type' => 'bits', 'month' => '', 'search' => 'Tom & Jerry #1', 'hashtag' => '', 'emotion' => ''], 'https://example.com/bitstream/');
parse_str((string) wp_parse_url($d5_sidebar->url(), PHP_URL_QUERY), $d5_q);
assert_test("Cleanup: filter links keep a search with '&' and '#'", ($d5_q['bitstream_search'] ?? '') === 'Tom & Jerry #1' && ($d5_q['bitstream_type'] ?? '') === 'bits', $d5_sidebar->url());
assert_test("Cleanup: the archive, type, hashtag and mood blocks render from one place", substr_count(bs_out([$d5_sidebar, 'type_links']), 'bitstream-filter-link') === 4 && strpos(bs_out([$d5_sidebar, 'archive_list'], [(object) ['y' => 2024, 'm' => 3, 'c' => 5]], true), '<details class="bitstream-archive-year" open>') !== false);

// File names without an extension.
assert_test("Cleanup: pasted or shared files get the extension of their type", BitStream_Media::filename_with_extension('blob', 'image/png') === 'blob.png' && BitStream_Media::filename_with_extension('photo.jpg', 'image/png') === 'photo.jpg' && BitStream_Media::filename_with_extension('clip', 'video/x-unknown') === 'clip.mp4' && BitStream_Media::filename_with_extension('anim', 'image/gif') === 'anim.gif');

// Cards share one header and body.
$d5_mood = $d5_bit(['post_content' => '']);
update_post_meta($d5_mood, '_bitstream_mood_emoji', '🙂');
update_post_meta($d5_mood, '_bitstream_mood_emotion', 'calm');
$d5_quoter = $d5_bit(['post_content' => 'Quoting a mood']);
update_post_meta($d5_quoter, '_bitstream_quoted_bit', $d5_mood);
wp_set_current_user(0);
$d5_card = BitStream_Content_Display::render_card($d5_quoter);
$d5_nested = BitStream_Content_Display::render_nested_quoted_card($d5_mood);
assert_test("Cleanup: full and quoted cards render the same author line and mood", strpos($d5_card, '<span class="bit-author-line">D5 Author</span>') !== false && strpos($d5_nested, 'bit-card-pure-mood') !== false && strpos($d5_nested, '<strong>calm</strong>') !== false && strpos($d5_card, 'id="bit-quoted-' . $d5_mood . '"') !== false);

// Saving: bit and rebit share the status rules.
wp_set_current_user($d5_author);
$d5_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
$d5_pub = $d5_bit(['post_content' => 'Published earlier', 'post_date' => '2020-01-02 03:04:05', 'post_date_gmt' => '2020-01-02 03:04:05']);
$d5_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $d5_nonce, 'composer_type' => 'bit', 'edit_post_id' => $d5_pub, 'bit_content' => 'Published earlier, edited'], $d5_author);
assert_test("Cleanup: editing a published bit keeps it published at its original date", !empty($d5_res['success']) && get_post_status($d5_pub) === 'publish' && get_post_field('post_date', $d5_pub) === '2020-01-02 03:04:05', wp_json_encode($d5_res));
$d5_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $d5_nonce, 'composer_type' => 'bit', 'edit_post_id' => $d5_draft, 'bit_content' => 'Draft that quotes, edited', 'quote_post_id' => $d5_quoted, 'save_as_draft' => '1'], $d5_author);
assert_test("Cleanup: saving a quoting draft keeps it a draft and keeps the quote", !empty($d5_res['success']) && get_post_status($d5_draft) === 'draft' && (int) get_post_meta($d5_draft, '_bitstream_quoted_bit', true) === $d5_quoted, wp_json_encode($d5_res));

foreach ($d5_posts as $d5_pid) {
    if ($d5_pid && get_post($d5_pid)) {
        wp_delete_post($d5_pid, true);
    }
}
wp_delete_user($d5_author);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Same job, different code (AUDIT.md 5c)
// -----------------------------------------------------------------------------
echo "Same job, one place:\n";
$e5_suffix = strtolower(wp_generate_password(6, false, false));
$e5_author = wp_insert_user(['user_login' => 'bs_e5_' . $e5_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'e5' . $e5_suffix . '@example.com', 'role' => 'author', 'display_name' => 'E5 Author']);
$e5_posts = [];
$e5_bit = static function ($args = []) use (&$e5_posts, $e5_author) {
    $id = wp_insert_post(array_merge(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $e5_author, 'post_content' => 'Same job bit'], $args));
    $e5_posts[] = $id;
    return $id;
};
$e5_gallery = 'Gallery text ' . $e5_suffix . '<div class="bitstream-gallery bitstream-gallery-4" data-attachment-ids="1,2,3,4,5"><div class="bitstream-gallery-item"><img src="a.jpg"></div><div class="bitstream-gallery-item bitstream-gallery-item-has-overlay"><img src="b.jpg"><div class="bitstream-gallery-overlay"><span>+2</span></div></div></div>';

// Quoted cards no longer build a second copy of the plugin's classes (which re-registered every hook).
$e5_quoted = $e5_bit(['post_content' => 'Quoted ' . $e5_suffix]);
$e5_filters_before = count($GLOBALS['wp_filter']['the_content']->callbacks ?? [], COUNT_RECURSIVE);
for ($e5_i = 0; $e5_i < 3; $e5_i++) {
    BitStream_Content_Display::render_nested_quoted_card($e5_quoted);
}
$e5_filters_after = count($GLOBALS['wp_filter']['the_content']->callbacks ?? [], COUNT_RECURSIVE);
assert_test("5c: rendering quoted cards does not register hooks again", $e5_filters_before === $e5_filters_after, "$e5_filters_before -> $e5_filters_after");
assert_test("5c: bitstream_component() returns the plugin's own instance", bitstream_component('content_display') instanceof BitStream_Content_Display && bitstream_component('content_display') === bitstream_component('content_display') && bitstream_component('nope') === null);

// Links to a bit follow the feed page, wherever it is.
$e5_feed = BitStream_Shortcodes::get_feed_page_url();
assert_test("5c: links to a bit use the feed page", BitStream_Bit::url($e5_quoted) === add_query_arg('highlight_bit', $e5_quoted, $e5_feed) && strpos(bs_out(['BitStream_Content_Display', 'print_quoted_box'], $e5_quoted, 1, 'extra'), 'data-permalink="' . esc_url(BitStream_Bit::url($e5_quoted)) . '"') !== false);

// The gallery's "+N" overlay is not text anywhere.
$e5_gal = $e5_bit(['post_content' => $e5_gallery]);
$_GET = ['post_id' => (string) $e5_gal];
$e5_note = bs_sec_ajax([bitstream_component('push_notifications'), 'handle_get_latest_notification'], [], 0);
$_GET = [];
assert_test("5c: push notifications leave out the gallery's '+N'", ($e5_note['body'] ?? '') === 'Gallery text ' . $e5_suffix && ($e5_note['url'] ?? '') === BitStream_Bit::url($e5_gal), wp_json_encode($e5_note));
$e5_preview = new ReflectionMethod('BitStream_Composer_Form', 'render_composer_item_preview');
$e5_preview->setAccessible(true);
ob_start();
$e5_preview->invoke(null, $e5_gal, 'draft');
$e5_preview_html = ob_get_clean();
assert_test("5c: the Drafts list preview leaves out the gallery's '+N'", strpos($e5_preview_html, 'Gallery text ' . $e5_suffix) !== false && strpos($e5_preview_html, '+2') === false, $e5_preview_html);
assert_test("5c: the bit API text leaves out the gallery", trim(wp_strip_all_tags(BitStream_Bit::strip_media($e5_gallery))) === 'Gallery text ' . $e5_suffix);

// Saving a bit outside the composer (Classic Editor, REST, wp_update_post) keeps its quote.
$e5_quoter = $e5_bit(['post_content' => 'Quoting']);
update_post_meta($e5_quoter, '_bitstream_quoted_bit', $e5_quoted);
wp_set_current_user($e5_author);
$_POST = ['post_ID' => $e5_quoter, 'content' => 'Quoting, edited'];
wp_update_post(['ID' => $e5_quoter, 'post_content' => 'Quoting, edited']);
$_POST = [];
assert_test("5c: saving a bit outside the composer keeps its quote", (int) get_post_meta($e5_quoter, '_bitstream_quoted_bit', true) === $e5_quoted);

// One way to create an upload's attachment (composer, share sheet, crop).
$e5_dir = wp_upload_dir();
$e5_png = trailingslashit($e5_dir['path']) . 'bs-e5-' . $e5_suffix . '.png';
file_put_contents($e5_png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$e5_att = BitStream_Media::create_attachment($e5_png, 'E5 image');
$e5_payload = BitStream_Media::attachment_payload($e5_att);
assert_test("5c: uploads become BitStream attachments with one payload", $e5_att > 0 && get_post_meta($e5_att, '_bitstream_uploaded_via_composer', true) === '1' && $e5_payload['id'] === $e5_att && $e5_payload['mime'] === 'image/png' && (int) $e5_payload['width'] === 1 && $e5_payload['url'] === wp_get_attachment_url($e5_att), wp_json_encode($e5_payload));
$e5_txt = trailingslashit($e5_dir['path']) . 'bs-e5-' . $e5_suffix . '.txt';
file_put_contents($e5_txt, 'not media');
$e5_rejected = false;
try {
    BitStream_Media::create_attachment($e5_txt);
} catch (Exception $e) {
    $e5_rejected = true;
}
assert_test("5c: files that are not images or videos are refused and removed", $e5_rejected && !file_exists($e5_txt));
assert_test("5c: share-sheet uploads only accept images and videos", !in_array('text/plain', BitStream_Media::allowed_media_mimes(), true) && in_array('image/jpeg', BitStream_Media::allowed_media_mimes(), true));
wp_delete_attachment($e5_att, true);

// Colours: the settings preview's JS copy must agree with the server (same table as
// tests/e2e/22-color-parity.spec.ts).
$e5_colors = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/colors.json'), true);
$e5_color_bad = [];
foreach ($e5_colors['parse'] as [$e5_in, $e5_out]) {
    if (BitStream_Colors::to_hex($e5_in) !== $e5_out) {
        $e5_color_bad[] = $e5_in . ' -> ' . BitStream_Colors::to_hex($e5_in);
    }
}
foreach ($e5_colors['contrast'] as [$e5_in, $e5_out]) {
    if (BitStream_Colors::contrast_color($e5_in) !== $e5_out) {
        $e5_color_bad[] = 'contrast ' . $e5_in;
    }
}
foreach ($e5_colors['readable'] as [$e5_in, $e5_light, $e5_dark]) {
    if ([BitStream_Colors::readable_shade($e5_in, false), BitStream_Colors::readable_shade($e5_in, true)] !== [$e5_light, $e5_dark]) {
        $e5_color_bad[] = 'readable ' . $e5_in;
    }
}
assert_test("5c: colour parsing, contrast and readable shades match the shared table", !$e5_color_bad, implode(', ', $e5_color_bad));

// Web pages: relative image paths are joined to the page's folder.
$e5_page = 'https://example.com/blog-' . $e5_suffix . '/post';
$e5_http = static function ($pre, $args, $url) use ($e5_page) {
    if ($url !== $e5_page) {
        return $pre;
    }
    return ['headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => '<html><head><title>Fallback</title><meta property="og:title" content="OG Title"><meta property="og:image" content="img.png"></head><body></body></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
};
add_filter('pre_http_request', $e5_http, 10, 3);
$e5_og = BitStream_Link_Data::fetch_og($e5_page);
assert_test("5c: link previews read the page's tags and join relative images correctly", ($e5_og['title'] ?? '') === 'OG Title' && ($e5_og['image'] ?? '') === 'https://example.com/blog-' . $e5_suffix . '/img.png', wp_json_encode($e5_og));

// Link cards: the author's fields win; the page fills in only what they left out.
$e5_res = BitStream_Link_Data::resolve($e5_page, ['title' => 'Mine', 'description' => '']);
assert_test("5c: a link card keeps the author's own title and emptied description", $e5_res['title'] === 'Mine' && $e5_res['description'] === '' && $e5_res['image'] === '');
$e5_res = BitStream_Link_Data::resolve($e5_page, ['description' => 'Desc']);
assert_test("5c: a link card without a title takes the page's", $e5_res['title'] === 'OG Title' && $e5_res['description'] === 'Desc');
$e5_res = BitStream_Link_Data::resolve($e5_page, ['image' => 'https://example.com/x.jpg', 'image_removed' => '1', 'title' => 'T']);
assert_test("5c: a removed link image stays removed", $e5_res['image'] === '');
$e5_link_bit = $e5_bit();
BitStream_Link_Data::save($e5_link_bit, $e5_page, [], false);
$e5_saved = get_post_meta($e5_link_bit, '_bitstream_og_title', true) === 'OG Title' && get_post_meta($e5_link_bit, 'bitstream_rebit_url', true) === $e5_page;
BitStream_Link_Data::clear($e5_link_bit);
assert_test("5c: saving and removing a link writes and clears its card data", $e5_saved && get_post_meta($e5_link_bit, 'bitstream_rebit_url', true) === '' && get_post_meta($e5_link_bit, '_bitstream_og_title', true) === '');
remove_filter('pre_http_request', $e5_http, 10);
delete_transient('bitstream_og_' . md5($e5_page));

// Media types and limit come from one list on the server.
$e5_types = BitStream_Media::media_types_by_extension();
$e5_local = BitStream_Client_Data::get_localized_data();
assert_test("5c: the browser gets one list of media types and the media limit", ($e5_types['jpg'] ?? '') === 'image/jpeg' && ($e5_types['avi'] ?? '') === 'video/avi' && !isset($e5_types['txt']) && $e5_local['media_types'] === $e5_types && $e5_local['max_media'] === BitStream_Media::MAX_MEDIA);
assert_test("5c: the browser gets the preset moods from the server", $e5_local['preset_moods'] === BitStream_Moods::PRESET_MOODS && count(BitStream_Moods::PRESET_MOODS) > 0);
$e5_many = [];
for ($e5_i = 0; $e5_i < BitStream_Media::MAX_MEDIA + 2; $e5_i++) {
    $e5_many[] = wp_insert_attachment(['post_title' => 'm' . $e5_i, 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit', 'post_author' => $e5_author]);
}
wp_set_current_user($e5_author);
$e5_read = new ReflectionMethod('BitStream_Composer_Ajax', 'read_attachment_ids');
$e5_read->setAccessible(true);
$e5_read_ids = $e5_read->invoke(bitstream_component('composer_ajax'), ['bit_attachment_ids' => implode(',', $e5_many)], 0);
foreach ($e5_many as $e5_m) {
    wp_delete_attachment($e5_m, true);
}
assert_test("5c: the server keeps at most the media limit", count($e5_read_ids) === BitStream_Media::MAX_MEDIA, (string) count($e5_read_ids));

// Hashtags: one pattern, one indexer.
$e5_tag_bit = $e5_bit(['post_content' => 'Hello #Same' . $e5_suffix . ' and #same' . $e5_suffix . ' and #other' . $e5_suffix]);
$e5_tags = BitStream_Hashtags::post_tags($e5_tag_bit);
assert_test("5c: saving a bit indexes its hashtags once each (#Same and #same are one tag)", in_array('other' . $e5_suffix, array_map('strtolower', $e5_tags), true) && count($e5_tags) === 2, wp_json_encode($e5_tags));

// Shares: one builder for the composer link.
$e5_pwa = bitstream_component('share_target');
if ($e5_pwa) {
    $e5_share = new ReflectionMethod('BitStream_Share_Target', 'share_composer_url');
    $e5_share->setAccessible(true);
    $e5_share_url = $e5_share->invoke($e5_pwa, '', 'A title', 'Look https://example.org/a', [5, 6]);
    parse_str((string) parse_url($e5_share_url, PHP_URL_QUERY), $e5_q);
    assert_test("5c: a shared link opens the composer's link tab with the text and media", ($e5_q['composer_tab'] ?? '') === 'rebit' && ($e5_q['shared_url'] ?? '') === 'https://example.org/a' && ($e5_q['media_ids'] ?? '') === '5,6' && strpos($e5_q['shared_text'] ?? '', 'https://example.org/a') === false, $e5_share_url);
} else {
    assert_test("5c: the PWA manager is loaded", false);
}

// Scheduled events: one list, cleared together.
wp_schedule_single_event(time() + 3600, 'bitstream_send_push_notifications_job', [12345, 500]);
wp_schedule_single_event(time() + 3600, BitStream_Hashtags::INDEX_HOOK);
BitStream_Uninstaller::unschedule_events();
$e5_unscheduled = !wp_next_scheduled('bitstream_send_push_notifications_job', [12345, 500]) && !wp_next_scheduled('bitstream_weekly_media_cleanup_event') && !wp_next_scheduled(BitStream_Hashtags::INDEX_HOOK);
bitstream_component('admin_interface') && bitstream_component('admin_interface')->ensure_weekly_media_cleanup_scheduled();
assert_test("5c: deactivation clears every BitStream event, including push jobs", $e5_unscheduled);

foreach ($e5_posts as $e5_pid) {
    if ($e5_pid && get_post($e5_pid)) {
        wp_delete_post($e5_pid, true);
    }
}
wp_delete_user($e5_author);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// More duplicate and dead code (AUDIT.md 5d)
// -----------------------------------------------------------------------------
echo "More duplicate and dead code:\n";
$d5_suffix = strtolower(wp_generate_password(6, false, false));
$d5_author = wp_insert_user(['user_login' => 'bs_d5_' . $d5_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'd5' . $d5_suffix . '@example.com', 'role' => 'author', 'display_name' => 'D5 Author']);
$d5_posts = [];
for ($d5_i = 0; $d5_i < 52; $d5_i++) {
    $d5_posts[] = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_author' => $d5_author, 'post_content' => 'Draft ' . $d5_i]);
}
$d5_posts[] = wp_insert_post(['post_type' => 'bit', 'post_status' => 'future', 'post_author' => $d5_author, 'post_content' => 'Later', 'post_date' => gmdate('Y-m-d H:i:s', time() + 86400 * 3)]);
BitStream_Composer_Form::flush_user_post_counts($d5_author);
assert_test("5d: the draft count is not capped at 50", BitStream_Composer_Form::user_bit_count($d5_author, 'draft') === 52, (string) BitStream_Composer_Form::user_bit_count($d5_author, 'draft'));
assert_test("5d: the scheduled count is counted the same way", BitStream_Composer_Form::user_bit_count($d5_author, 'future') === 1);
assert_test("5d: the count is cached until a bit changes", (int) get_user_meta($d5_author, '_bitstream_draft_count', true) === 52);
wp_trash_post($d5_posts[0]);
assert_test("5d: changing a bit refreshes the count", BitStream_Composer_Form::user_bit_count($d5_author, 'draft') === 51);
assert_test("5d: an unknown status counts nothing", BitStream_Composer_Form::user_bit_count($d5_author, 'publish') === 0 && BitStream_Composer_Form::user_bit_count(0, 'draft') === 0);
assert_test("5d: the unused quick-action builders are gone", !method_exists('BitStream_Shortcodes', 'get_quick_actions') && !method_exists('BitStream_Shortcodes', 'render_quick_action_links'));
assert_test("5d: the unused wrappers and bulk mapping save are gone", !function_exists('bitstream_render_rebit_section') && !function_exists('bitstream_render_nested_quoted_card') && !method_exists('BitStream_ReBit_Mappings', 'save_mappings') && function_exists('bitstream_render_card'));

// One "published" / "public" check.
$d5_pub = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $d5_author, 'post_content' => 'Public']);
$d5_locked = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $d5_author, 'post_content' => 'Locked', 'post_password' => 'pw']);
$d5_page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Not a bit ' . $d5_suffix]);
array_push($d5_posts, $d5_pub, $d5_locked, $d5_page);
assert_test("5d: is_published() accepts published bits only", BitStream_Bit::is_published($d5_pub) && BitStream_Bit::is_published($d5_locked) && !BitStream_Bit::is_published($d5_posts[1]) && !BitStream_Bit::is_published($d5_page) && !BitStream_Bit::is_published(0));
assert_test("5d: is_public() also leaves out password-protected bits", BitStream_Bit::is_public($d5_pub) && !BitStream_Bit::is_public($d5_locked) && BitStream_Bit_API::is_public_bit($d5_pub) === true && BitStream_Bit_API::is_public_bit($d5_locked) === false);

// The edit/delete handlers stop with the same answer when the bit is not theirs.
$d5_other = wp_insert_user(['user_login' => 'bs_d5o_' . $d5_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'd5o' . $d5_suffix . '@example.com', 'role' => 'author']);
$d5_ajax = bitstream_component('composer_ajax');
wp_set_current_user($d5_other);
$d5_edit_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
$d5_del_nonce = wp_create_nonce('bitstream_delete_post_nonce');
$d5_load = bs_sec_ajax([$d5_ajax, 'handle_get_post_edit_data'], ['post_id' => (string) $d5_pub, 'nonce' => $d5_edit_nonce], $d5_other);
$d5_del = bs_sec_ajax([$d5_ajax, 'handle_delete_post'], ['post_id' => (string) $d5_pub, 'nonce' => $d5_del_nonce], $d5_other);
wp_set_current_user(0);
assert_test("5d: another author cannot load or delete the bit", ($d5_load['data'] ?? '') === 'Insufficient permissions.' && ($d5_del['data'] ?? '') === 'Insufficient permissions.' && get_post_status($d5_pub) === 'publish', wp_json_encode([$d5_load, $d5_del]));

// Settings: classes on the colour tokens, BitStream's own confirm dialog.
$d5_admin = wp_insert_user(['user_login' => 'bs_d5a_' . $d5_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 'd5a' . $d5_suffix . '@example.com', 'role' => 'administrator']);
wp_set_current_user($d5_admin);
$d5_settings = bitstream_component('settings_page')->render_settings([]);
wp_set_current_user(0);
// The panels this audit restyled (the Colours section's swatches carry their colour as data).
$d5_panels = '';
foreach (['render_settings_rss', 'render_settings_push', 'render_settings_advanced'] as $d5_m) {
    $d5_rm = new ReflectionMethod('BitStream_Settings_Page', $d5_m);
    $d5_rm->setAccessible(true);
    wp_set_current_user($d5_admin);
    ob_start();
    $d5_rm->invoke(bitstream_component('settings_page'));
    $d5_panels .= ob_get_clean();
}
wp_set_current_user(0);
$d5_intro = substr($d5_settings, strpos($d5_settings, 'id="bitstream-settings-panel-personalisation"'));
$d5_intro = substr($d5_intro, 0, (int) strpos($d5_intro, 'bitstream-colors'));
$d5_panels .= $d5_intro;
preg_match_all('/style="[^"]*"/', $d5_panels, $d5_styles);
assert_test("5d: Settings markup has no hard-coded colours", !preg_match('/#(?:[0-9a-f]{3}){1,2}\b/i', preg_replace('/value="[^"]*"|href="[^"]*"/', '', $d5_panels)));
assert_test("5d: Settings buttons and fields use classes, not inline styles", $d5_styles[0] === ['style="display: none;"'], implode(' | ', $d5_styles[0]));
assert_test("5d: destructive Settings buttons use BitStream's confirm dialog", strpos($d5_settings, 'return confirm(') === false && substr_count($d5_settings, 'data-bitstream-confirm="') === 3 && substr_count($d5_settings, 'button-danger') >= 2);

// One empty-feed message.
ob_start();
BitStream_Feed_Widgets::render_empty_feed('Nothing <here>');
$d5_empty_html = ob_get_clean();
assert_test("5d: the empty feed message is one escaped block", $d5_empty_html === '<div class="bitstream-feed-empty"><p>Nothing &lt;here&gt;</p></div>');
$_GET['bitstream_hashtag'] = 'nosuchtag' . wp_rand(10000, 99999);
$d5_empty_feed = do_shortcode('[bitstream]');
unset($_GET['bitstream_hashtag']);
assert_test("5d: a hashtag filter with no bits renders the empty feed message", strpos($d5_empty_feed, 'bitstream-feed-empty') !== false);
assert_test("5d: the feed prints the mobile nav, Search screen, More sheet and About dialog once", substr_count($d5_empty_feed, 'id="bs-nav-home"') === 1 && substr_count($d5_empty_feed, 'id="bs-search-screen"') === 1 && substr_count($d5_empty_feed, 'id="bs-more-sheet"') === 1 && substr_count($d5_empty_feed, 'id="bs-about-modal"') === 1);
$d5_user = get_current_user_id();
wp_set_current_user(1);
$d5_admin_feed = do_shortcode('[bitstream]');
wp_set_current_user($d5_user);
assert_test("5d: editors get the compose button, admins the Settings row of the More sheet", strpos($d5_admin_feed, 'id="bs-compose-fab"') !== false && preg_match('/class="bs-more-row" href="#" data-composer-modal-trigger="settings"/', $d5_admin_feed) === 1);
assert_test("5d: the dark palette has a text colour for danger buttons", isset(BitStream_Colors::dark_tokens()['danger-contrast']) && strpos((string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream-colors.css'), '--bitstream-danger-contrast') !== false);

// Dead code and hard-coded colours (AUDIT.md 5e)
echo "Testing more dead code and hard-coded colours (AUDIT.md 5e)...\n";
set_transient('bitstream_settings_notice_0', ['tab' => 'advanced', 'type' => 'error', 'message' => 'Bad <thing>'], 60);
ob_start();
BitStream_Settings_Actions::render_notice('advanced');
$e5_notice = ob_get_clean();
assert_test("5e: a Settings notice uses the notice classes, not inline colours", $e5_notice === '<div class="notice notice-error bitstream-settings-notice is-error" role="status"><p>Bad &lt;thing&gt;</p></div>', $e5_notice);
$e5_src = bs_src('includes/class-shortcodes.php');
preg_match_all('/style="[^"]*"/', $e5_src, $e5_styles);
assert_test("5e: the feed and composer markup has no inline styles except hidden-until-JS ones", count(array_diff(array_unique($e5_styles[0]), ['style="display: none;"', 'style="display:none;"'])) === 0, implode(' | ', array_unique($e5_styles[0])));
$e5_cd = bs_src('includes/class-content-display.php');
assert_test("5e: link previews and unavailable quotes are styled by classes", strpos($e5_cd, 'bit-card-quoted-unavailable" style=') === false && strpos($e5_cd, 'bit-rebit-preview-desc') !== false && !preg_match('/#(?:[0-9a-f]{3}){1,2}\b\)/i', $e5_cd));
$e5_css = (string) bs_src('assets/css/bitstream.css');
preg_match('/\.bitstream-single-wrapper \.bit-card \{[^}]*\}/', $e5_css, $e5_single);
assert_test("5e: the single-bit card uses the surface and border tokens", !empty($e5_single) && strpos($e5_single[0], 'var(--bitstream-surface)') !== false && !preg_match('/#[0-9a-f]{3,6}\b|\bwhite\b/i', $e5_single[0]), $e5_single[0] ?? '');
assert_test("5e: no CSS rule uses the old literal red", strpos($e5_css, 'rgba(200, 30, 30') === false && strpos($e5_css, 'rgba(200,30,30') === false);
$e5_tl = (string) bs_src('assets/js/bitstream-timeline.js');
assert_test("5e: the dead comment-styling pass is gone", strpos($e5_tl, 'applyCommentStyles') === false && strpos($e5_tl, '#64748b') === false);
$e5_up = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/js/bitstream-uploader.js');
assert_test("5e: the uploader no longer looks for removed markup", strpos($e5_up, 'bitstream-media-remove') === false && strpos($e5_up, 'bitstream-media-progress-container') === false);
$e5_js = '';
foreach (['bitstream-notify.js', 'bitstream-composer.js', 'bitstream-settings.js', 'bitstream-timeline.js'] as $e5_f) {
    $e5_js .= bs_src('assets/js/' . $e5_f);
}
assert_test("5e: status messages and dialogs are coloured by CSS classes, not inline styles", !preg_match('/style\.color\s*=|style="(?:[^"]*[;\s])?(?:color|margin-right)\s*:[^"]*"/', $e5_js) && strpos($e5_js, 'bitstream-confirm-save-draft') !== false);
echo "\n";
// Rewrite rules are refreshed in one place (AUDIT.md 5f)
echo "Testing one rewrite refresh path (AUDIT.md 5f)...\n";
assert_test("5f: no permalink warning or debug flush handlers are left", !method_exists('BitStream_Admin_Interface', 'permalink_admin_notice') && !method_exists('BitStream_Admin_Interface', 'flush_permalinks_ajax') && !method_exists('BitStream_PWA_Manager', 'handle_debug_requests') && !method_exists('BitStream_RSS_Feeds', 'flush_feeds') && !has_action('wp_ajax_bitstream_flush_permalinks'));
assert_test("5f: rewrite rules are refreshed automatically for this version", get_option('bitstream_flushed_version') === BITSTREAM_VERSION . ' ' . BitStream_Addresses::base() && strpos((string) bs_src('includes/class-addresses.php'), "'bitstream_permalinks_flushed'") !== false);
$f5_block = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/js/bitstream-block.js');
$f5_post = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_title' => 'f5', 'post_content' => 'f5']);
$f5_saved = BitStream_Link_Data::save_summary($f5_post, ['title' => " A <b>title</b> ", 'description' => "Line one\nline two", 'image' => 'javascript:alert(1)']);
assert_test("5f: one writer stores a link summary, sanitized", $f5_saved === ['title' => 'A title', 'description' => "Line one\nline two", 'image' => ''] && BitStream_Link_Data::get_summary($f5_post) === $f5_saved && get_post_meta($f5_post, '_bitstream_og_image', true) === '', wp_json_encode($f5_saved));
BitStream_Link_Data::save_summary($f5_post, ['title' => 'T \\o/', 'description' => 'D C:\\dir', 'image' => 'https://example.com/i.png']);
assert_test("5f: the summary reader returns what was stored", BitStream_Link_Data::get_summary($f5_post) === ['title' => 'T \\o/', 'description' => 'D C:\\dir', 'image' => 'https://example.com/i.png']);
wp_delete_post($f5_post, true);
$f5_subject = get_option('bitstream_push_subject', null);
delete_option('bitstream_push_subject');
$f5_default = BitStream_Push_Notifications::push_subject();
update_option('bitstream_push_subject', 'https://example.com/contact', false);
$f5_custom = BitStream_Push_Notifications::push_subject();
if ($f5_subject === null) { delete_option('bitstream_push_subject'); } else { update_option('bitstream_push_subject', $f5_subject, false); }
assert_test("5f: one push subject rule (Settings value, else the admin email)", $f5_default === 'mailto:' . get_option('admin_email') && $f5_custom === 'https://example.com/contact');
assert_test("5f: the block editor script has no debug logging and uses wp.blockEditor", strpos($f5_block, 'console.log') === false && strpos($f5_block, 'wp.editor') === false);
echo "\n";
// Code nothing reaches (AUDIT.md 5g)
echo "Testing code nothing reaches (AUDIT.md 5g)...\n";
$g5_settings = (string) bs_src('assets/js/bitstream-settings.js');
$g5_timeline = (string) bs_src('assets/js/bitstream-timeline.js');
assert_test("5g: the one-click preset endpoint and its unused script are gone", !method_exists('BitStream_Rebit_Mappings_Ajax', 'handle_add_rebit_preset') && !has_action('wp_ajax_bitstream_add_rebit_preset') && strpos($g5_settings, 'addPreset') === false && strpos($g5_settings, 'presetsShelf') === false);
assert_test("5g: the bottom nav script only looks for buttons the page prints", strpos($g5_timeline, 'bs-nav-drafts') === false && strpos($g5_timeline, 'bs-nav-compose') === false);
echo "\n";
// Feed paging and the composer reply (AUDIT.md 5h)
echo "Testing feed paging and the composer reply (AUDIT.md 5h)...\n";
$h5_ids = static function ($html) { preg_match_all('/<article[^>]+id="bit-(\d+)"/', (string) $html, $m); return array_map('intval', $m[1]); };
$h5_own = [];
for ($h5_i = 0; $h5_i < 4; $h5_i++) {
    $h5_own[] = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'Paging ' . $h5_i]);
}
$h5_expect = get_posts(BitStream_Feed_Query::build_args(BitStream_Feed_Query::read_filters([], 'filter_'), 2, 2, 0) + ['fields' => 'ids']);
$h5_page2 = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 2, 'per_page' => 2], 0);
foreach ($h5_own as $h5_id) { wp_delete_post($h5_id, true); }
assert_test("5h: Load more uses the feed's page size", $h5_ids($h5_page2['raw'] ?? '') === array_map('intval', $h5_expect) && count($h5_expect) === 2, wp_json_encode([$h5_ids($h5_page2['raw'] ?? ''), $h5_expect]));
$h5_big = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 1, 'per_page' => 100000], 0);
assert_test("5h: the page size is capped", count($h5_ids($h5_big['raw'] ?? '')) <= 100);
$h5_admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ids'])[0] ?? 0;
$h5_save = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => (function () use ($h5_admin) { wp_set_current_user($h5_admin); return wp_create_nonce('bitstream_composer_submit_nonce'); })(), 'composer_type' => 'bit', 'bit_content' => 'h5 reply shape', 'save_as_draft' => '1'], $h5_admin);
$h5_pid = (int) ($h5_save['data']['post_id'] ?? 0);
assert_test("5h: the composer reply holds only what the script reads", !empty($h5_save['success']) && array_keys($h5_save['data']) === ['message', 'post_id', 'is_scheduled'] && $h5_save['data']['message'] === 'Saved as draft.', wp_json_encode($h5_save));
if ($h5_pid) { wp_delete_post($h5_pid, true); }
$i5_block = static function () { return ['headers' => [], 'body' => '<html><head><title>i5</title></head></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null]; };
add_filter('pre_http_request', $i5_block, 5);
$i5_when = gmdate('Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS);
$i5_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => (function () use ($h5_admin) { wp_set_current_user($h5_admin); return wp_create_nonce('bitstream_composer_submit_nonce'); })(), 'composer_type' => 'rebit', 'rebit_url' => 'https://example.com/i5-' . wp_generate_password(4, false), 'bit_content' => 'i5 note', 'bit_schedule_enabled' => '1', 'bit_schedule_datetime' => '2030-01-01T10:00', 'bit_schedule_utc' => $i5_when], $h5_admin);
remove_filter('pre_http_request', $i5_block, 5);
$i5_pid = (int) ($i5_res['data']['post_id'] ?? 0);
assert_test("5i: a rebit is scheduled from the composer's schedule fields", !empty($i5_res['data']['is_scheduled']) && get_post_status($i5_pid) === 'future' && strpos((string) get_post_field('post_content', $i5_pid), 'i5 note') !== false, wp_json_encode($i5_res));
if ($i5_pid) { wp_delete_post($i5_pid, true); }
$h5_main = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/js/bitstream.js');
$h5_comp = bs_src('assets/js/bitstream-composer.js');
$h5_emb = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/js/bitstream-embeds.js');
assert_test("5h: scripts add no globals besides window.BitStream", !preg_match('/^function\s/m', $h5_main) && strpos($h5_emb, 'window.BitStreamEmbeds') === false && strpos($h5_comp, 'ctx.renderRebitLivePreview = function') !== false && strpos($h5_comp, 'window.renderRebitLivePreview') === false && preg_match('/^\s*window\.BitStream\.ComposerParts\.\w+ = function \(ctx\)/m', $h5_comp) === 1);
wp_set_current_user(0);
echo "\n";
// One of each on a page (AUDIT.md 5j)
echo "Testing one of each on a page (AUDIT.md 5j)...\n";
assert_test("5j: the localized data holds no unused admin_url", !array_key_exists('admin_url', BitStream_Client_Data::get_localized_data()));
$j5_push = bs_src('includes/class-shortcodes.php');
assert_test("5j: the push widget (printed several times a page) carries no id", strpos($j5_push, 'id="bitstream-push-widget-container"') === false);
$j5_pid = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_content' => 'j5 single page', 'comment_status' => 'open']);
$j5_closed = BitStream_Content_Display::render_card($j5_pid, true);
$j5_open = BitStream_Content_Display::render_card($j5_pid, true, ['comments_open' => true]);
assert_test("5j: a card's comments start closed, and open on request", preg_match('/class="bit-comments(?! open)[^"]*"/', $j5_closed) === 1 && preg_match('/class="bit-comments[^"]*\bopen\b/', $j5_open) === 1);
global $post;
$j5_prev_post = $post;
query_posts(['p' => $j5_pid, 'post_type' => 'bit']);
$post = get_post($j5_pid);
$single_bit->handle_single_bit_display();
$j5_tpl = apply_filters('comments_template', '/theme/comments.php');
$j5_block = apply_filters('render_block_core/comments', '<div id="respond"></div>', []);
assert_test("5j: a bit's page leaves out the theme's comment form", $j5_tpl === BITSTREAM_PLUGIN_PATH . 'includes/no-comments-template.php' && is_readable($j5_tpl) && $j5_block === '');
assert_test("5j: the card on a bit's page opens its comments", preg_match('/class="bit-comments[^"]*\bopen\b/', $single_bit->single_bit_content('')) === 1);
remove_filter('comments_template', ['BitStream_Single_Bit', 'no_comments_template'], 99);
foreach (['core/comments', 'core/post-comments', 'core/post-comments-form'] as $j5_b) { remove_filter('render_block_' . $j5_b, '__return_empty_string', 99); }
remove_filter('the_content', [$single_bit, 'single_bit_content']);
wp_reset_query();
$post = $j5_prev_post;
wp_delete_post($j5_pid, true);
echo "\n";
// Same job, one way (AUDIT.md 5k)
echo "Testing same job, one way (AUDIT.md 5k)...\n";
$k5_keep = [];
foreach (['bitstream_accent_source', 'bitstream_accent_color', 'bitstream_color_scheme', 'bitstream_visitor_scheme_toggle'] as $k5_o) { $k5_keep[$k5_o] = get_option($k5_o, null); }
$k5_admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ids'])[0] ?? 0;
wp_set_current_user($k5_admin);
$k5_post = $_POST;
$_POST = ['bitstream_save_accent' => '1', 'bitstream_accent_nonce' => wp_create_nonce('bitstream_accent_save'), 'bitstream_accent_source' => 'custom', 'bitstream_accent_color' => 'rgb(30, 136, 229)', 'bitstream_color_scheme' => 'dark'];
$k5_dispatch = new ReflectionMethod('BitStream_Settings_Actions', 'dispatch');
$k5_dispatch->setAccessible(true);
$k5_res = $k5_dispatch->invoke(new BitStream_Settings_Actions());
$k5_saved = [get_option('bitstream_accent_source'), get_option('bitstream_accent_color'), get_option('bitstream_color_scheme'), get_option('bitstream_visitor_scheme_toggle')];
$_POST['bitstream_accent_nonce'] = 'bad';
$k5_bad = $k5_dispatch->invoke(new BitStream_Settings_Actions());
$_POST = $k5_post;
foreach ($k5_keep as $k5_o => $k5_v) { if ($k5_v === null) { delete_option($k5_o); } else { update_option($k5_o, $k5_v, true); } }
BitStream_Colors::reset_cache();
wp_set_current_user(0);
assert_test("5k: the Colours form is saved by the Settings actions (redirect and notice like the other forms)", ($k5_res['tab'] ?? '') === 'personalisation' && ($k5_res['message'] ?? '') === 'Colours updated.' && $k5_saved === ['custom', '#1e88e5', 'dark', '0'] && $k5_bad === null, wp_json_encode([$k5_res, $k5_saved, $k5_bad]));
ob_start(); BitStream_Colors::render_settings_section(); $k5_form = ob_get_clean();
assert_test("5k: the Colours form posts to admin-post.php; no save on init", strpos($k5_form, 'admin-post.php') !== false && strpos($k5_form, 'name="action" value="bitstream_settings"') !== false && !method_exists('BitStream_Colors', 'maybe_save_settings') && !has_action('init', ['BitStream_Colors', 'maybe_save_settings']));
$k5_clean = BitStream_Share_Target::clean_share_text("First line\r\nsecond   line\n\n\n\nafter gap https://example.com/x  ", 'https://example.com/x');
assert_test("5k: shared text keeps its line breaks (spaces tidied, at most one empty line)", $k5_clean === "First line\nsecond line\n\nafter gap", wp_json_encode($k5_clean));
assert_test("5k: one share rule for the share target, the shortcut and the composer", BitStream_Share_Target::share_fields('', 'Title', "Look https://example.com/k5\nnice") === ['url' => 'https://example.com/k5', 'title' => 'Title', 'text' => "Look\nnice"]);
$k5_read = new ReflectionMethod('BitStream_Share_Target', 'read_share_request');
$k5_read->setAccessible(true);
$k5_req = $k5_read->invoke(null, ['text' => str_repeat('a', 6000), 'title' => ['not a string'], 'url' => 'https://example.com/r']);
assert_test("5k: one reader for share requests (POST and GET), capped in length", mb_strlen($k5_req['text']) === 5000 && $k5_req['title'] === '' && $k5_req['url'] === 'https://example.com/r');
$k5_pwa = (string) bs_src('includes/class-pwa-manager.php');
assert_test("5k: the share fields are read in one place", substr_count($k5_pwa, "\$_POST['text']") === 0 && substr_count($k5_pwa, "\$_GET['text']") === 0);
echo "\n";
// One helper per job (AUDIT.md 5l)
echo "Testing one helper per job (AUDIT.md 5l)...\n";
$l5_req = BitStream_Share_Target::read_share_request(['shared_url' => 'https://example.com/?q=a%26b', 'url' => 'https://example.com/other', 'title' => 'Plain title', 'shared_text' => ''], 'shared_');
assert_test("5l: the composer reads shared_* first, then the plain names, without decoding again", $l5_req === ['text' => '', 'title' => 'Plain title', 'url' => 'https://example.com/?q=a%26b'], wp_json_encode($l5_req));
$l5_sc = bs_src('includes/class-shortcodes.php');
assert_test("5l: no second urldecode of share fields", strpos($l5_sc, 'urldecode(') === false);
$l5_comp = bs_src('assets/js/bitstream-composer.js');
assert_test("5l: the composer's modal status uses BitStream.setStatus", strpos($l5_comp, "modalStatusEl.classList.toggle") === false && strpos($l5_comp, "rebitPopoverStatus.classList.remove") === false);
echo "\n";
// Filters and links (AUDIT.md 5m)
echo "Testing filters and links (AUDIT.md 5m)...\n";
$m5_prev = $GLOBALS['post'] ?? null;
$GLOBALS['post'] = (object) ['ID' => 999998, 'post_type' => 'bit'];
BitStream_Feed_Query::use_filters(BitStream_Feed_Query::read_filters(['bitstream_type' => 'bits', 'bitstream_search' => 'a&b', 'bitstream_emotion' => 'happy'], 'bitstream_'));
$m5_first = $hashtags->linkify_hashtags('Hello #m5tag');
BitStream_Feed_Query::use_filters(BitStream_Feed_Query::read_filters(['filter_type' => 'rebits', 'filter_month' => '2026-01'], 'filter_'));
$m5_more = $hashtags->linkify_hashtags('Hello #m5tag');
BitStream_Feed_Query::use_filters([]);
$GLOBALS['post'] = $m5_prev;
$m5_href = static function ($html) { return preg_match('/href="([^"]+)"/', $html, $m) ? html_entity_decode($m[1]) : ''; };
$m5_q = static function ($url) { parse_str((string) parse_url($url, PHP_URL_QUERY), $q); return $q; };
assert_test("5m: hashtag links in a bit keep the feed's filters (search with \"&\", mood) like the sidebar", $m5_q($m5_href($m5_first)) === ['bitstream_type' => 'bits', 'bitstream_search' => 'a&b', 'bitstream_hashtag' => 'm5tag', 'bitstream_emotion' => 'happy'], $m5_href($m5_first));
assert_test("5m: hashtag links in bits added by Load more keep the feed's filters", $m5_q($m5_href($m5_more)) === ['bitstream_type' => 'rebits', 'bitstream_month' => '2026-01', 'bitstream_hashtag' => 'm5tag'], $m5_href($m5_more));
echo "\n";
// Code that never runs (AUDIT.md 5n)
echo "Testing code that never runs (AUDIT.md 5n)...\n";
$n5_lb = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/js/bitstream-lightbox.js');
$n5_css = (string) bs_src('assets/css/bitstream.css');
assert_test("5n: composer previews open the lightbox through the uploader only", strpos($n5_lb, "e.target.closest('.bitstream-media-preview-item')") === false);
assert_test("5n: .bit-timestamp and the scheduled-list info are styled once", preg_match_all('/^\.bit-timestamp\s*\{/m', $n5_css) === 1 && preg_match_all('/^\.bitstream-composer-scheduled-info\s*\{/m', $n5_css) === 1);
echo "\n";
// Smaller copies (AUDIT.md 5p)
echo "Testing smaller copies (AUDIT.md 5p)...\n";
$p5_ids = [];
for ($p5_i = 0; $p5_i < 5; $p5_i++) {
    $p5_ids[] = wp_insert_attachment(['post_title' => 'p5-' . $p5_i, 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], 'p5-' . $p5_i . '-' . wp_generate_password(4, false) . '.png');
}
$p5_build = new ReflectionMethod('BitStream_Media', 'build_media_markup');
$p5_build->setAccessible(true);
$p5_one = $p5_build->invoke(null, [$p5_ids[0]]);
$p5_all = $p5_build->invoke(null, $p5_ids);
foreach ($p5_ids as $p5_id) { wp_delete_attachment($p5_id, true); }
assert_test("5p: one image tag for single images and galleries (cache buster, wp-image class)", preg_match('/^<img src="[^"]+\.png\?t=\d+" alt="" class="wp-image-' . $p5_ids[0] . '" \/>$/', $p5_one) === 1 && preg_match('/<img src="[^"]+\?t=\d+" alt="" class="wp-image-' . $p5_ids[1] . ' bitstream-gallery-media" data-index="1" \/>/', $p5_all) === 1, $p5_one);
assert_test("5p: gallery items past the fourth are hidden by class, without inline styles", substr_count($p5_all, 'bitstream-gallery-item-hidden') === 1 && strpos($p5_all, 'style=') === false && strpos($p5_all, 'data-mime') === false && strpos($n5_css, '.bitstream-gallery-item-hidden {') !== false);
$p5_ref = new ReflectionClass('BitStream_Media');
assert_test("5p: one size picker for preview and full-size image URLs", $p5_ref->hasMethod('first_size_url'));
echo "\n";
// What modules offer each other (AUDIT.md 5q)
echo "Testing what modules offer each other (AUDIT.md 5q)...\n";
$q5_main = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'bitstream.php');
assert_test("5q: BitStream's scripts do not need jQuery", strpos($q5_main, "'jquery'") === false && strpos((string) bs_src('assets/js/bitstream-timeline.js'), 'jQuery') === false);
// The main stylesheet is its parts, in cascade order. The service worker does not precache them: pages request them with ?ver=.
$q5_parts = array_map(static function ($file) { return basename($file, '.css'); }, glob(BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream/*.css'));
// As a writer, who gets every part (visitors get fewer: see "Speed and smoothness" below).
wp_set_current_user(1);
bs_reregister_assets();
$q5_deps = wp_styles()->registered['bitstream-css']->deps ?? [];
$q5_expected = array_map(static function ($part) { return 'bitstream-css-' . $part; }, BitStream_Plugin::STYLE_PARTS);
$q5_sw = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'sw.js');
assert_test("5q: every stylesheet part is registered, in order, under bitstream-css", wp_styles()->registered['bitstream-css']->src === false && array_values(array_intersect($q5_deps, $q5_expected)) === $q5_expected && count(array_diff($q5_parts, BitStream_Plugin::STYLE_PARTS)) === 0 && count(array_diff(BitStream_Plugin::STYLE_PARTS, $q5_parts)) === 0, implode(',', $q5_deps));
assert_test("5q: the service worker precaches no styles or scripts (their ?ver= addresses would never match)", preg_match('/const ASSETS_TO_CACHE = \[(.*?)\];/s', $q5_sw, $q5_m) === 1 && !preg_match('/\.(css|js)\'/', $q5_m[1]));
$q5_src = '';
foreach (['editor', 'uploader', 'lightbox', 'cropper', 'appearance'] as $q5_f) { $q5_src .= (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'assets/js/bitstream-' . $q5_f . '.js'); }
assert_test("5q: no exports nothing calls (Editor text helpers, Media internals, Lightbox open/close, Cropper.close, setColorScheme)", !preg_match('/^\s*(getTextContent|setTextContent|getExistingAttachmentIds|getPreviewElement|renderMultiplePreviews|openWithVideo|close):/m', $q5_src) && strpos($q5_src, 'BitStream.setColorScheme') === false);
echo "\n";
// Rules with the same declarations (AUDIT.md 5r)
echo "Testing rules with the same declarations (AUDIT.md 5r)...\n";
assert_test("5r: composer preview thumbnails use the uploader's image rule", strpos($n5_css, '.bitstream-composer-preview-media-thumb .bitstream-media-preview-item img') === false);
assert_test("5r: merged rules are written once", substr_count($n5_css, '.bitstream-mobile-screen-close,') === 1 && substr_count($n5_css, '.bitstream-composer-scheduled-actions,') === 1 && substr_count($n5_css, '.bitstream-settings-actions,') === 1 && substr_count($n5_css, '.bitstream-schedule-custom-row label,') === 1);
echo "\n";
// Checks for classes that are always loaded (AUDIT.md 5s)
echo "Testing checks for classes that are always loaded (AUDIT.md 5s)...\n";
$s5_hits = [];
$s5_files = bs_source_files('php');
foreach ($s5_files as $s5_f) {
    if (preg_match("/class_exists\\(\\s*'BitStream_/", (string) file_get_contents($s5_f))) { $s5_hits[] = basename($s5_f); }
}
assert_test("5s: no class_exists() checks for BitStream's own classes", $s5_hits === [], implode(', ', $s5_hits));
echo "\n";
// Checks for modules that are always loaded (AUDIT.md 5t)
echo "Testing checks for modules that are always loaded (AUDIT.md 5t)...\n";
$t5_src = '';
foreach (bs_source_files('js') as $t5_f) { $t5_src .= (string) file_get_contents($t5_f); }
assert_test("5t: scripts call BitStream's modules without checking they exist", strpos($t5_src, 'window.BitStream &&') === false && !preg_match("/typeof window\\.BitStream\\.(UI|Media|Editor|Lightbox)/", $t5_src) && !preg_match('/Timeline\\?\\.(parseEmojis|showDiscardConfirmation)/', $t5_src) && !preg_match("/typeof (openModal|setStatus|togglePopover|closeAllPopovers|fetchAndAttachRebit|exitMoodEditMode|closeAllBsEmojiPickers|parseEmojis) === 'function'/", $t5_src) && strpos($t5_src, 'window.BitStream.Cropper ?') === false && strpos($t5_src, 'window.BitStream.Cropper &&') === false);
echo "\n";
// Data read before it is printed (AUDIT.md 5u)
echo "Testing data read before it is printed (AUDIT.md 5u)...\n";
$u5_hits = [];
foreach (bs_source_files('js') as $u5_f) {
    if (preg_match('/^(    )?(var|const|let) [^=(\n]+=[^>\n]*bitstream_ajax/m', (string) file_get_contents($u5_f))) { $u5_hits[] = basename($u5_f); }
}
assert_test("5u: modules read bitstream_ajax when they need it, not when they load (it is printed after them)", $u5_hits === [], implode(', ', $u5_hits));
echo "\n";
// One image check for both attachment URLs (AUDIT.md 5v)
echo "Testing one image check for both attachment URLs (AUDIT.md 5v)...\n";
$v5_video = wp_insert_attachment(['post_title' => 'v5-video', 'post_mime_type' => 'video/mp4', 'post_status' => 'inherit'], 'v5-' . wp_generate_password(4, false) . '.mp4');
$v5_image = wp_insert_attachment(['post_title' => 'v5-image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], 'v5-' . wp_generate_password(4, false) . '.png');
$v5_vp = BitStream_Media::attachment_payload($v5_video);
$v5_ip = BitStream_Media::attachment_payload($v5_image);
wp_delete_attachment($v5_video, true);
wp_delete_attachment($v5_image, true);
assert_test("5v: videos keep their URL for preview and full display", $v5_vp['url'] !== '' && $v5_vp['preview_url'] === $v5_vp['url'] && $v5_vp['full_web_url'] === $v5_vp['url'] && $v5_vp['mime'] === 'video/mp4');
assert_test("5v: an image without generated sizes uses its original for both", $v5_ip['url'] !== '' && $v5_ip['preview_url'] === $v5_ip['url'] && $v5_ip['full_web_url'] === $v5_ip['url']);
echo "\n";
// Bugs found while polishing 4.0 (release bug hunt)
echo "Testing release bug hunt fixes...\n";
$bh_admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 0);
$bh_prev_mappings = get_option(BitStream_ReBit_Mappings::OPTION_KEY, null);
BitStream_ReBit_Mappings::reset_default_mappings();
$bh_map = static function ($host) { $m = BitStream_ReBit_Mappings::get_mapping_for_domain($host, 'https://' . $host . '/a'); return $m ? $m['domain'] : null; };
assert_test("Bug hunt: links to netflix.com, dropbox.com or box.com are not labelled as X posts", $bh_map('netflix.com') === null && $bh_map('dropbox.com') === null && $bh_map('box.com') === null);
assert_test("Bug hunt: a mapping still covers its subdomains and www", $bh_map('x.com') === 'x.com' && $bh_map('mobile.x.com') === 'x.com' && $bh_map('www.github.com') === 'github.com' && $bh_map('m.youtube.com') === 'youtube.com' && $bh_map('youtube-nocookie.com') === 'youtube.com');
$bh_save = static function ($fields) use ($bh_admin) {
    wp_set_current_user($bh_admin);
    return bs_sec_ajax([bitstream_component('rebit_mappings_ajax'), 'handle_save_rebit_mapping'], wp_slash($fields + ['nonce' => wp_create_nonce('bitstream_rebit_mappings_nonce')]), $bh_admin);
};
$bh_r1 = $bh_save(['mode' => 'add', 'domain' => 'bh-test.example', 'label' => "shared Tom's \"pick\"", 'icon' => 'fa-solid fa-link']);
$bh_saved = BitStream_ReBit_Mappings::get_mapping_for_domain('bh-test.example');
assert_test("Bug hunt: a mapping label with quotes is saved without backslashes", !empty($bh_r1['success']) && $bh_saved && $bh_saved['label'] === "shared Tom's \"pick\"", json_encode([$bh_r1, $bh_saved]));
$bh_r2 = $bh_save(['mode' => 'edit', 'original_domain' => 'bh-test.example', 'domain' => 'bh-test.example', 'label' => "shared Tom's \"pick\"", 'icon' => 'fa-solid fa-link']);
assert_test("Bug hunt: saving a mapping without changes succeeds", !empty($bh_r2['success']), json_encode($bh_r2));
BitStream_Shortcodes::get_feed_page_url();
update_option('bitstream_feed_page_url', 'https://example.com/bh-feed/');
$bh_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_content' => 'bug hunt']);
assert_test("Bug hunt: saving a bit keeps the cached feed address (no scan of every page)", get_option('bitstream_feed_page_url') === 'https://example.com/bh-feed/');
wp_delete_post($bh_bit, true);
$bh_page = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'bh page']);
assert_test("Bug hunt: saving a page clears the cached feed address", get_option('bitstream_feed_page_url', '') === '');
wp_delete_post($bh_page, true);
$bh_display = bitstream_component('hashtags');
$bh_tag_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_content' => 'Domingo de #ñoquis y #Éxito, no #×tag']);
$GLOBALS['post'] = get_post($bh_tag_bit);
$bh_linked = $bh_display->linkify_hashtags('Domingo de #ñoquis y #Éxito, no #×tag');
$GLOBALS['post'] = null;
$bh_tags = BitStream_Hashtags::post_tags($bh_tag_bit);
sort($bh_tags);
assert_test("Bug hunt: hashtags may start with an accented letter (linked and indexed)", substr_count($bh_linked, 'bitstream-hashtag-link') === 2 && $bh_tags === ['Éxito', 'ñoquis'], json_encode([$bh_linked, $bh_tags]));
assert_test("Bug hunt: the feed filters by a hashtag that starts with an accented letter", BitStream_Feed_Query::read_filters(['bitstream_hashtag' => 'ñoquis'], 'bitstream_')['hashtag'] === 'ñoquis');
wp_delete_post($bh_tag_bit, true);
$bh_share = static function ($text) { return BitStream_Share_Target::share_fields('', '', $text); };
$bh_s1 = $bh_share('Great read: https://example.com/article.');
$bh_s2 = $bh_share('(see https://example.com/x)');
$bh_s3 = $bh_share('Wiki https://en.wikipedia.org/wiki/Foo_(bar) is good');
assert_test("Bug hunt: a link shared inside a sentence leaves out the punctuation after it", $bh_s1['url'] === 'https://example.com/article' && $bh_s1['text'] === 'Great read:' && $bh_s2['url'] === 'https://example.com/x' && $bh_s2['text'] === '(see)', json_encode([$bh_s1, $bh_s2]));
assert_test("Bug hunt: brackets that are part of a shared link are kept", $bh_s3['url'] === 'https://en.wikipedia.org/wiki/Foo_(bar)' && $bh_s3['text'] === 'Wiki is good', json_encode($bh_s3));
// A logged-out shortcut visit on a site installed in a folder returns to the same address after login.
$bh_server = $_SERVER;
$bh_home = static function ($url) { return preg_replace('#^(https?://[^/]+)#', '$1/blog', $url, 1); };
add_filter('home_url', $bh_home);
$_SERVER['HTTP_HOST'] = wp_parse_url(home_url(), PHP_URL_HOST);
$_SERVER['REQUEST_URI'] = '/blog/bitstream/new-bit/';
$_SERVER['REQUEST_METHOD'] = 'GET';
wp_set_current_user(0);
set_query_var('bitstream_action', 'new-bit');
$bh_redirect = '';
$bh_catch = static function ($location) use (&$bh_redirect) { $bh_redirect = $location; throw new BitStream_Test_Ajax_Done(); };
add_filter('wp_redirect', $bh_catch, 1);
try { bitstream_component('share_target')->handle_shortcut_requests(); } catch (BitStream_Test_Ajax_Done $e) {}
remove_filter('wp_redirect', $bh_catch, 1);
remove_filter('home_url', $bh_home);
set_query_var('bitstream_action', '');
$_SERVER = $bh_server;
$bh_back = rawurldecode((string) wp_parse_url($bh_redirect, PHP_URL_QUERY));
assert_test("Bug hunt: logging in from a shortcut on a site in a folder returns to it (no doubled folder)", strpos($bh_back, '/blog/bitstream/new-bit/') !== false && strpos($bh_back, '/blog/blog/') === false, $bh_redirect);
// Media picked from the Media Library is shown in the bit but not taken from the library.
$bh_lib = wp_insert_attachment(['post_title' => 'library media', 'post_mime_type' => 'image/png', 'post_author' => $bh_admin, 'post_status' => 'inherit', 'guid' => content_url('uploads/bh-library.png')]);
wp_set_current_user($bh_admin);
$bh_r = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit', 'bit_content' => 'Library pick', 'bit_attachment_ids' => (string) $bh_lib], $bh_admin);
$bh_lib_bit = (int) ($bh_r['data']['post_id'] ?? 0);
clean_post_cache($bh_lib);
assert_test("Bug hunt: media picked from the Media Library is shown in the bit but not attached to it", $bh_lib_bit > 0 && in_array($bh_lib, BitStream_Bit::media_ids($bh_lib_bit), true) && (int) get_post_field('post_parent', $bh_lib) === 0, wp_json_encode($bh_r));
wp_delete_post($bh_lib_bit, true);
assert_test("Bug hunt: deleting the bit keeps the Media Library item", get_post($bh_lib) instanceof WP_Post);
wp_delete_attachment($bh_lib, true);
// A comment held for moderation is shown to the person who wrote it, with a note.
$bh_cbit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_content' => 'comment target', 'post_author' => $bh_admin]);
$bh_commenter = wp_insert_user(['user_login' => 'bs_bh_sub_' . wp_generate_password(6, false, false), 'user_pass' => wp_generate_password(20), 'user_email' => 'bs_bh_sub_' . wp_generate_password(6, false, false) . '@example.com', 'role' => 'subscriber']);
$bh_cid = wp_insert_comment(['comment_post_ID' => $bh_cbit, 'comment_content' => 'pending words', 'comment_approved' => 0, 'user_id' => $bh_commenter, 'comment_author' => 'Sub']);
wp_set_current_user($bh_commenter);
$bh_own = BitStream_Content_Display::render_card($bh_cbit);
wp_set_current_user(0);
$bh_other = BitStream_Content_Display::render_card($bh_cbit);
assert_test("Bug hunt: a comment awaiting moderation is shown to its author with a note", strpos($bh_own, 'pending words') !== false && strpos($bh_own, 'awaiting moderation') !== false);
assert_test("Bug hunt: other visitors do not see a comment awaiting moderation", strpos($bh_other, 'pending words') === false);
wp_delete_comment($bh_cid, true);
wp_delete_post($bh_cbit, true);
// Bit text is plain text: a "<" is kept and typed tags stay text.
wp_set_current_user($bh_admin);
$bh_lt_text = 'x<y, a <b>bold</b> tag, I <3 u & &amp; "q" &#39; &#x3c; &eacute; 100%25 a%20b it\'s \\n \\0 ¯\\_(ツ)_/¯ C:\\\\x 👨‍👩‍👧' . "\nline two";
$bh_r = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], wp_slash(['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit', 'bit_content' => $bh_lt_text . "\x07"]), $bh_admin);
$bh_lt_bit = (int) ($bh_r['data']['post_id'] ?? 0);
$bh_lt_card = $bh_lt_bit ? BitStream_Content_Display::render_card($bh_lt_bit) : '';
assert_test("Bug hunt: text after a \"<\" in a bit is kept and round-trips to the edit box", $bh_lt_bit > 0 && BitStream_Bit::text(get_post_field('post_content', $bh_lt_bit)) === $bh_lt_text, wp_json_encode([$bh_lt_text, $bh_lt_bit ? get_post_field('post_content', $bh_lt_bit) : $bh_r], JSON_UNESCAPED_UNICODE));
assert_test("Bit text: backslashes are kept in the card", strpos($bh_lt_card, '¯\\_(ツ)_/¯') !== false, $bh_lt_card);
assert_test("Bug hunt: tags typed in a bit are shown as text, not HTML", strpos($bh_lt_card, '&lt;b&gt;bold&lt;/b&gt;') !== false && strpos($bh_lt_card, '<b>bold') === false);
wp_delete_post($bh_lt_bit, true);
// A link preview for a page in a charset PHP does not know still works.
$bh_http = function ($pre, $args, $url) {
    if (strpos($url, 'bh-charset.example') === false) { return $pre; }
    return ['headers' => ['content-type' => 'text/html; charset=TIS-620'], 'body' => '<html><head><title>Thai page</title><meta property="og:title" content="Thai news"></head></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
};
add_filter('pre_http_request', $bh_http, 10, 3);
$bh_og = null; $bh_og_err = '';
try { $bh_og = (new BitStream_OG_Fetcher())->fetch_og_data('https://bh-charset.example/page'); } catch (Throwable $e) { $bh_og_err = $e->getMessage(); }
remove_filter('pre_http_request', $bh_http, 10);
delete_transient('bitstream_og_' . md5('https://bh-charset.example/page'));
assert_test("Bug hunt: a link preview for a page in an unknown charset does not fail", is_array($bh_og) && ($bh_og['title'] ?? '') === 'Thai news', $bh_og_err);
// Searching for "R&D" finds a bit saying "R&D" (stored as "R&amp;D").
$bh_amp = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_content' => 'Our R&amp;D budget bhamp', 'post_author' => $bh_admin]);
$bh_amp_q = new WP_Query(BitStream_Feed_Query::build_args(['type' => 'all', 'emotion' => '', 'month' => '', 'search' => 'R&D', 'hashtag' => ''], 20, 1));
$bh_amp_x = new WP_Query(BitStream_Feed_Query::build_args(['type' => 'all', 'emotion' => '', 'month' => '', 'search' => 'bhamp -R&D', 'hashtag' => ''], 20, 1));
assert_test("Bug hunt: searching for a word with \"&\" finds the bit", in_array($bh_amp, wp_list_pluck($bh_amp_q->posts, 'ID'), true));
assert_test("Bug hunt: excluding a word with \"&\" leaves the bit out", !in_array($bh_amp, wp_list_pluck($bh_amp_x->posts, 'ID'), true));
wp_delete_post($bh_amp, true);
// The Drafts list preview keeps a "<" in the text too.
$bh_dlt = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_content' => 'x&lt;y and I &lt;3 it', 'post_author' => $bh_admin]);
$bh_prev_m = new ReflectionMethod('BitStream_Composer_Form', 'render_composer_item_preview');
$bh_prev_m->setAccessible(true);
ob_start(); $bh_prev_m->invoke(null, $bh_dlt, 'draft'); $bh_prev_html = ob_get_clean();
assert_test("Bug hunt: the Drafts list preview keeps text after a \"<\"", strpos($bh_prev_html, 'x&lt;y and I &lt;3 it') !== false, $bh_prev_html);
wp_delete_post($bh_dlt, true);
wp_set_current_user(0);
$bh_prev_mappings === null ? delete_option(BitStream_ReBit_Mappings::OPTION_KEY) : update_option(BitStream_ReBit_Mappings::OPTION_KEY, $bh_prev_mappings);
echo "\n";
foreach ($d5_posts as $d5_pid) {
    if ($d5_pid && get_post($d5_pid)) {
        wp_delete_post($d5_pid, true);
    }
}
wp_delete_user($d5_author);
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Speed and smoothness (2026-12-17)
// -----------------------------------------------------------------------------
echo "Testing speed and smoothness changes...\n";
$sp_suffix = wp_generate_password(6, false, false);
$sp_author = wp_insert_user(['user_login' => 'sp_author_' . $sp_suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'sp_author_' . $sp_suffix . '@example.com', 'role' => 'author']);
$sp_subscriber = wp_insert_user(['user_login' => 'sp_sub_' . $sp_suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'sp_sub_' . $sp_suffix . '@example.com', 'role' => 'subscriber']);

// Who gets which files.
$sp_script_deps = static function ($handle) {
    $seen = [];
    $walk = static function ($h) use (&$walk, &$seen) {
        $item = wp_scripts()->registered[$h] ?? null;
        foreach ($item ? $item->deps : [] as $dep) {
            if (!isset($seen[$dep])) {
                $seen[$dep] = true;
                $walk($dep);
            }
        }
    };
    $walk($handle);
    return array_keys($seen);
};
$sp_writer_parts = array_map(static function ($p) { return 'bitstream-css-' . $p; }, BitStream_Plugin::WRITER_STYLE_PARTS);
$sp_reader_parts = array_map(static function ($p) { return 'bitstream-css-' . $p; }, array_values(array_diff(BitStream_Plugin::STYLE_PARTS, BitStream_Plugin::WRITER_STYLE_PARTS)));

foreach ([0 => 'visitor', $sp_subscriber => 'subscriber'] as $sp_uid => $sp_who) {
    wp_set_current_user($sp_uid);
    bs_reregister_assets();
    $sp_css = wp_styles()->registered['bitstream-css']->deps ?? [];
    $sp_js = $sp_script_deps('bitstream-js');
    assert_test("Speed: a $sp_who gets the reading stylesheets only, in cascade order", array_values(array_intersect($sp_css, $sp_reader_parts)) === $sp_reader_parts && !array_intersect($sp_css, $sp_writer_parts), implode(',', $sp_css));
    assert_test("Speed: a $sp_who gets no composer or settings scripts", in_array('bitstream-timeline', $sp_js, true) && !in_array('bitstream-composer', $sp_js, true) && !in_array('bitstream-cropper', $sp_js, true) && !in_array('bitstream-settings', $sp_js, true), implode(',', $sp_js));
}
wp_set_current_user($sp_author);
bs_reregister_assets();
$sp_css = wp_styles()->registered['bitstream-css']->deps ?? [];
$sp_all = array_map(static function ($p) { return 'bitstream-css-' . $p; }, BitStream_Plugin::STYLE_PARTS);
assert_test("Speed: a writer gets every stylesheet, in cascade order", array_values(array_intersect($sp_css, $sp_all)) === $sp_all, implode(',', $sp_css));
assert_test("Speed: the writer and admin scripts load after bitstream-js", in_array('bitstream-js', $sp_script_deps('bitstream-writer'), true) && in_array('bitstream-composer', $sp_script_deps('bitstream-writer'), true) && in_array('bitstream-settings', $sp_script_deps('bitstream-admin'), true));

// The script data and the role scripts are added only where bitstream-js is used.
$sp_plugin = BitStream_Plugin::get_instance();
$sp_plugin->enqueue_role_scripts();
assert_test("Speed: pages without BitStream get no bitstream_ajax data (no nonces built)", !wp_scripts()->get_data('bitstream-js', 'data') && !wp_script_is('bitstream-writer', 'enqueued'));
$sp_roles = [];
foreach ([0 => 'visitor', $sp_author => 'author', 1 => 'admin'] as $sp_uid => $sp_who) {
    wp_set_current_user($sp_uid);
    bs_reregister_assets();
    wp_enqueue_script('bitstream-js');
    $sp_plugin->enqueue_role_scripts();
    $sp_roles[$sp_who] = [
        'data' => strpos((string) wp_scripts()->get_data('bitstream-js', 'data'), 'var bitstream_ajax') !== false,
        'writer' => wp_script_is('bitstream-writer', 'enqueued'),
        'admin' => wp_script_is('bitstream-admin', 'enqueued'),
    ];
}
assert_test("Speed: bitstream-js gets its data; writer scripts only for writers, settings only for admins", $sp_roles === [
    'visitor' => ['data' => true, 'writer' => false, 'admin' => false],
    'author' => ['data' => true, 'writer' => true, 'admin' => false],
    'admin' => ['data' => true, 'writer' => true, 'admin' => true],
], wp_json_encode($sp_roles));
bs_reregister_assets();

// Every script is in one of the lists (the release bundles are built from them).
$sp_listed = array_merge(BitStream_Plugin::READER_SCRIPTS, BitStream_Plugin::WRITER_SCRIPTS, BitStream_Plugin::ADMIN_SCRIPTS);
$sp_files = array_map(static function ($f) { return substr($f, strlen(BITSTREAM_PLUGIN_PATH)); }, array_merge(glob(BITSTREAM_PLUGIN_PATH . 'assets/js/*.js'), glob(BITSTREAM_PLUGIN_PATH . 'assets/js/*/*.js')));
$sp_missing = array_values(array_diff($sp_files, $sp_listed, ['assets/js/bitstream-block.js']));
assert_test("Speed: every script is in READER_, WRITER_ or ADMIN_SCRIPTS, once", !$sp_missing && count($sp_listed) === count(array_unique($sp_listed)) && !array_diff($sp_listed, $sp_files), implode(',', $sp_missing));
assert_test("Speed: no minified bundles in a development copy (only the release zip has them)", !BitStream_Plugin::use_bundles());

// Load More continues after the last bit shown.
wp_set_current_user($sp_author);
$sp_bits = [];
foreach (['2001-01-01 10:00:00', '2001-01-01 10:00:00', '2001-01-01 10:00:00', '2000-12-31 10:00:00', '2000-12-30 10:00:00'] as $sp_i => $sp_date) {
    $sp_bits[] = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $sp_author, 'post_content' => 'Cursor bit ' . $sp_i . ' ' . $sp_suffix, 'post_date' => $sp_date]);
}
$sp_ids = static function ($html) {
    preg_match_all('/<article id="bit-(\d+)"/', (string) $html, $m);
    return array_map('intval', $m[1]);
};
// Newest first; bits from the same second by ID (newest first).
$sp_order = [$sp_bits[2], $sp_bits[1], $sp_bits[0], $sp_bits[3], $sp_bits[4]];
$sp_p1 = $sp_ids(bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 2, 'per_page' => 2, 'before_id' => $sp_order[0]], 0)['raw'] ?? '');
$sp_p2 = $sp_ids(bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 3, 'per_page' => 2, 'before_id' => end($sp_p1)], 0)['raw'] ?? '');
assert_test("Smooth: Load More continues right after the last bit shown, also between bits of the same second", $sp_p1 === [$sp_order[1], $sp_order[2]] && $sp_p2 === [$sp_order[3], $sp_order[4]], wp_json_encode([$sp_p1, $sp_p2, $sp_order]));
// A bit posted meanwhile does not shift the next page (with page numbers it repeated a bit).
$sp_new = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $sp_author, 'post_content' => 'Cursor bit new ' . $sp_suffix, 'post_date' => '2001-01-01 10:00:00']);
$sp_p1b = $sp_ids(bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 2, 'per_page' => 2, 'before_id' => $sp_order[0]], 0)['raw'] ?? '');
assert_test("Smooth: a bit posted while reading does not repeat one on the next page", $sp_p1b === $sp_p1, wp_json_encode($sp_p1b));
$sp_pw = $sp_ids(bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 2, 'per_page' => 2, 'before_id' => $sp_order[0], 'filter_search' => 'Cursor bit'], 0)['raw'] ?? '');
assert_test("Smooth: the cursor works with filters (search)", $sp_pw === [$sp_order[1], $sp_order[2]], wp_json_encode($sp_pw));
$sp_args = BitStream_Feed_Query::build_args(BitStream_Feed_Query::read_filters([], 'filter_'), 10, 1, 0, 999999999);
assert_test("Smooth: an unknown before_id falls back to page numbers", !isset($sp_args[BitStream_Feed_Query::BEFORE_VAR]));
foreach (array_merge($sp_bits, [$sp_new]) as $sp_id) {
    wp_delete_post($sp_id, true);
}

// Fresh nonces for long-open pages.
$sp_refresh = bs_sec_ajax([bitstream_component('session_ajax'), 'handle_refresh_nonces'], [], $sp_author);
$sp_keys = array_keys($sp_refresh['data'] ?? []);
assert_test("Glitch: bitstream_refresh_nonces sends the user's nonces, under the bitstream_ajax keys", !empty($sp_refresh['success']) && $sp_keys === array_keys(BitStream_Client_Data::NONCE_ACTIONS) && wp_verify_nonce($sp_refresh['data']['like_nonce'], 'bitstream_like_nonce') && !array_diff($sp_keys, array_keys(BitStream_Client_Data::get_localized_data())), wp_json_encode($sp_refresh));
assert_test("Glitch: bitstream_refresh_nonces is for logged-in users only", has_action('wp_ajax_bitstream_refresh_nonces') && !has_action('wp_ajax_nopriv_bitstream_refresh_nonces'));
$sp_ajax_js = (string) bs_src('assets/js/bitstream-ajax.js');
assert_test("Glitch: BitStream.ajax refreshes expired nonces and repeats the request once", strpos($sp_ajax_js, "'bitstream_refresh_nonces'") !== false && strpos($sp_ajax_js, 'isNonceFailure(response.status, text)') !== false && strpos((string) bs_src('assets/js/bitstream-uploader.js'), 'error.nonceExpired') !== false);

// Unfinished uploads cannot be listed or downloaded.
$sp_root = trailingslashit(get_temp_dir()) . 'bs-chunks-' . $sp_suffix;
wp_mkdir_p($sp_root . '/7');
$sp_protect = new ReflectionMethod('BitStream_Media_Ajax', 'protect_chunk_folders');
$sp_protect->setAccessible(true);
$sp_protect->invoke(null, $sp_root, $sp_root . '/7');
assert_test("Security: the upload chunk folders get an index.php and a deny-all .htaccess", file_exists($sp_root . '/index.php') && file_exists($sp_root . '/7/index.php') && strpos((string) @file_get_contents($sp_root . '/.htaccess'), 'Require all denied') !== false);
foreach ([$sp_root . '/7/index.php', $sp_root . '/index.php', $sp_root . '/.htaccess'] as $sp_f) { @unlink($sp_f); }
@rmdir($sp_root . '/7');
@rmdir($sp_root);
assert_test("Glitch: chunk uploads are retried after a lost connection", strpos((string) bs_src('assets/js/bitstream-uploader.js'), '{ retries: 4 }') !== false);

// The installed app does not wait forever for a slow network.
$sp_sw = (string) bs_src('sw.js');
assert_test("Smooth: the service worker uses navigation preload and falls back to the saved feed after a timeout", strpos($sp_sw, 'navigationPreload.enable()') !== false && strpos($sp_sw, 'NAVIGATION_TIMEOUT_MS') !== false && strpos($sp_sw, 'event.preloadResponse') !== false);
// Site colours must not be printed into the worker script: changing them would reinstall it in every browser.
$sp_pwa_src = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'includes/class-pwa-manager.php');
assert_test("Smooth: the offline page takes the accent from the feed's theme-color, not from the worker script", strpos($sp_sw, "THEME_CACHE = 'bs-offline-theme'") !== false && strpos($sp_sw, 'rememberTheme(') !== false && strpos($sp_sw, 'BITSTREAM_ACCENT') === false && strpos($sp_pwa_src, 'ACCENT') === false);

wp_delete_user($sp_author);
wp_delete_user($sp_subscriber);
wp_set_current_user(0);
bs_reregister_assets();
echo "\n";

// -----------------------------------------------------------------------------
// ActivityPub plugin: bits reach the fediverse as their text, links and hashtags.
// The filters are called directly; with the plugin active, its own transformer is checked too.
// -----------------------------------------------------------------------------
echo "ActivityPub\n";
$ap = bitstream_component('activitypub');
$ap_suffix = wp_generate_password(6, false);
$ap_author = wp_insert_user(['user_login' => 'bs_ap_' . $ap_suffix, 'user_pass' => wp_generate_password(), 'role' => 'author']);
$ap_quoted = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $ap_author, 'post_content' => 'Quoted ' . $ap_suffix]);
$ap_locked = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $ap_author, 'post_password' => 'pw', 'post_content' => 'Locked ' . $ap_suffix]);
$ap_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $ap_author, 'post_content' => 'Fediverse ' . $ap_suffix . ' #apcheck #Second']);
update_post_meta($ap_bit, '_bitstream_quoted_bit', $ap_quoted);
update_post_meta($ap_bit, 'bitstream_rebit_url', 'https://example.org/shared?a=1&b=2');
$ap_bit_post = get_post($ap_bit);

assert_test("ActivityPub: the integration is loaded", $ap instanceof BitStream_ActivityPub);
assert_test("ActivityPub: a bit is sent without its automatic title", $ap->content_template('[ap_title]X', $ap_bit_post) === '[ap_content]' && $ap->content_template('[ap_title]X', (object) []) === '[ap_title]X');

$ap_single = [bitstream_component('single_bit'), 'single_bit_content'];
add_filter('the_content', $ap_single);
$ap->before_content($ap_bit_post);
$ap_off = has_filter('the_content', $ap_single) === false && has_filter('the_content', [bitstream_component('content_display'), 'display_quoted_content']) === false;
$ap_out = $ap->after_content('<p>Fediverse</p>', $ap_bit_post);
$ap_back = has_filter('the_content', $ap_single) !== false && has_filter('the_content', [bitstream_component('content_display'), 'display_quoted_content']) !== false;
remove_filter('the_content', $ap_single);
assert_test("ActivityPub: the bit page card and quote card are left out while a bit is sent, and put back after", $ap_off && $ap_back);
assert_test("ActivityPub: a quote is sent as an RE: link to the quoted bit", strpos($ap_out, 'RE: <a href="' . esc_url(get_permalink($ap_quoted)) . '"') !== false, $ap_out);
assert_test("ActivityPub: a rebit's shared link is sent, once", substr_count($ap_out, 'href="' . esc_url('https://example.org/shared?a=1&b=2') . '"') === 1 && substr_count($ap->after_content($ap_out, $ap_bit_post), 'example.org/shared') === 2, $ap_out);
update_post_meta($ap_bit, '_bitstream_quoted_bit', $ap_locked);
assert_test("ActivityPub: a password-protected quoted bit is not linked", strpos($ap->after_content('<p>x</p>', $ap_bit_post), 'RE:') === false);
$ap_page = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => $ap_author, 'post_content' => 'A post']);
assert_test("ActivityPub: other posts are untouched", $ap->after_content('<p>x</p>', get_post($ap_page)) === '<p>x</p>' && $ap->content_template('[ap_title]X', get_post($ap_page)) === '[ap_title]X' && $ap->hashtags(['t'], get_post($ap_page)) === ['t']);
wp_delete_post($ap_page, true);

// The ActivityPub outbox copies each federated bit's HTML: that copy must not keep its media.
$ap_media = wp_insert_attachment(['post_title' => 'AP media ' . $ap_suffix, 'post_mime_type' => 'image/png', 'guid' => content_url('uploads/ap-' . $ap_suffix . '.png')]);
$ap_copy = wp_insert_post(['post_type' => 'ap_outbox', 'post_status' => 'publish', 'post_content' => '<img class="wp-image-' . $ap_media . '">']);
$ap_media_free = BitStream_Media::is_attachment_used($ap_media) === false;
$ap_note = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $ap_author, 'post_content' => '<img class="wp-image-' . $ap_media . '">']);
$ap_media_used = BitStream_Media::is_attachment_used($ap_media) === true;
assert_test("ActivityPub: media only found in the ActivityPub outbox is not counted as used, in a bit it is", $ap_media_free && $ap_media_used && in_array('ap_outbox', BitStream_Media::usage_ignored_post_types(), true));
foreach ([$ap_copy, $ap_note, $ap_media] as $ap_id) {
    wp_delete_post($ap_id, true);
}

$ap_tags = $ap->hashtags([['type' => 'Hashtag', 'name' => '#second', 'href' => 'https://example.org/t']], $ap_bit_post);
$ap_names = array_column($ap_tags, 'name');
assert_test("ActivityPub: a bit's hashtags are sent as Hashtag tags linking to their BitStream feed, without duplicates", in_array('#apcheck', $ap_names, true) && count(array_filter($ap_names, static function ($n) { return strtolower($n) === '#second'; })) === 1 && strpos((string) ($ap_tags[1]['href'] ?? ''), 'bitstream_hashtag=apcheck') !== false, wp_json_encode($ap_tags));

if (class_exists('\Activitypub\Transformer\Factory')) {
    update_post_meta($ap_bit, '_bitstream_quoted_bit', $ap_quoted);
    $ap_transformer = \Activitypub\Transformer\Factory::get_transformer(get_post($ap_bit));
    $ap_object = is_wp_error($ap_transformer) ? [] : $ap_transformer->to_object()->to_array();
    $ap_content = (string) ($ap_object['content'] ?? '');
    assert_test("ActivityPub (plugin active): a bit becomes a Note with its text, links and hashtags, without BitStream's page or title", ($ap_object['type'] ?? '') === 'Note' && strpos($ap_content, 'Fediverse ' . $ap_suffix) !== false && strpos($ap_content, 'RE: ') !== false && strpos($ap_content, 'bitstream-back-link') === false && strpos($ap_content, 'Bit #') === false && in_array('#apcheck', array_column((array) ($ap_object['tag'] ?? []), 'name'), true), $ap_content);
} else {
    echo "  [SKIP] ActivityPub plugin not active\n";
}

foreach ([$ap_bit, $ap_quoted, $ap_locked] as $ap_id) {
    wp_delete_post($ap_id, true);
}
wp_delete_user($ap_author);
echo "\n";

// -----------------------------------------------------------------------------
// Hashtag taxonomy: tags are terms of a hidden taxonomy; a site upgrading from the old
// `_bitstream_hashtag` meta keeps filtering on it until the background indexing is done.
// -----------------------------------------------------------------------------
echo "Hashtag taxonomy\n";
$ht_sfx = strtolower(wp_generate_password(6, false, false));
$ht_tax = get_taxonomy(BitStream_Hashtags::TAXONOMY);
assert_test("Hashtags: a hidden taxonomy of bits (no admin screens, URLs or REST)", $ht_tax && !$ht_tax->public && !$ht_tax->show_ui && !$ht_tax->show_in_rest && $ht_tax->rewrite === false && in_array('bit', $ht_tax->object_type, true));
$ht_a = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'one #mig' . $ht_sfx]);
$ht_b = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'two #Mig' . $ht_sfx . ' #café' . $ht_sfx]);
$ht_c = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'three #cafe' . $ht_sfx]);
$ht_terms = static function ($id) {
    return wp_get_object_terms($id, BitStream_Hashtags::TAXONOMY, ['fields' => 'ids']);
};
assert_test("Hashtags: #Mig and #mig, #café and #cafe are one tag each", count($ht_terms($ht_a)) === 1 && count($ht_terms($ht_b)) === 2 && in_array($ht_terms($ht_a)[0], $ht_terms($ht_b), true) && in_array($ht_terms($ht_c)[0] ?? -1, $ht_terms($ht_b), true), wp_json_encode([$ht_terms($ht_a), $ht_terms($ht_b), $ht_terms($ht_c)]));
$ht_filter = static function ($tag) {
    $lm = bs_sec_ajax([bitstream_component('feed_ajax'), 'handle_load_more'], ['page' => 1, 'per_page' => 50, 'filter_hashtag' => $tag], 0);
    preg_match_all('/id="bit-(\d+)"/', $lm['raw'] ?? '', $m);
    $ids = array_map('intval', $m[1]);
    sort($ids);
    return $ids;
};
assert_test("Hashtags: the feed filter finds every spelling of a tag", $ht_filter('MIG' . $ht_sfx) === [$ht_a, $ht_b] && $ht_filter('cafe' . $ht_sfx) === [$ht_b, $ht_c], wp_json_encode([$ht_filter('MIG' . $ht_sfx), $ht_filter('cafe' . $ht_sfx)]));
delete_transient('bitstream_hashtag_counts');
$ht_counts = BitStream_Hashtags::get_hashtag_counts();
assert_test("Hashtags: sidebar counts per tag, named as first written", ($ht_counts['mig' . $ht_sfx] ?? 0) === 2 && ($ht_counts['café' . $ht_sfx] ?? 0) === 2, wp_json_encode(array_intersect_key($ht_counts, array_flip(['mig' . $ht_sfx, 'café' . $ht_sfx]))));

// Upgrade from the meta index: until indexing is done the meta is used, then removed.
foreach ([$ht_a, $ht_b, $ht_c] as $ht_id) {
    wp_set_object_terms($ht_id, [], BitStream_Hashtags::TAXONOMY);
}
add_post_meta($ht_a, '_bitstream_hashtag', 'mig' . $ht_sfx);
add_post_meta($ht_b, '_bitstream_hashtag', 'Mig' . $ht_sfx);
update_option('bitstream_hashtags_indexed', '2');
wp_clear_scheduled_hook(BitStream_Hashtags::INDEX_HOOK);
BitStream_Hashtags::maybe_schedule_index();
$ht_scheduled = wp_next_scheduled(BitStream_Hashtags::INDEX_HOOK) !== false;
$ht_during = $ht_filter('mig' . $ht_sfx);
$ht_new = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'four #mig' . $ht_sfx]);
$ht_during_new = $ht_filter('mig' . $ht_sfx);
assert_test("Hashtags upgrade: indexing runs in the background, not during a page view", $ht_scheduled && !BitStream_Hashtags::terms_ready());
assert_test("Hashtags upgrade: meanwhile the old index is used, and bits saved meanwhile are in it", $ht_during === [$ht_a, $ht_b] && $ht_during_new === [$ht_a, $ht_b, $ht_new], wp_json_encode([$ht_during, $ht_during_new]));
$ht_runs = 0;
while (get_option('bitstream_hashtags_indexed') !== BitStream_Hashtags::HASHTAG_INDEX_VERSION && $ht_runs < 200) {
    wp_clear_scheduled_hook(BitStream_Hashtags::INDEX_HOOK);
    BitStream_Hashtags::index_batch();
    $ht_runs++;
}
wp_clear_scheduled_hook(BitStream_Hashtags::INDEX_HOOK);
$ht_left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_bitstream_hashtag'");
assert_test("Hashtags upgrade: once indexed, tags come from the taxonomy and the old meta is gone", BitStream_Hashtags::terms_ready() && $ht_left === 0 && $ht_filter('mig' . $ht_sfx) === [$ht_a, $ht_b, $ht_new] && $ht_filter('café' . $ht_sfx) === [$ht_b, $ht_c], "runs {$ht_runs}, meta left {$ht_left}");
foreach ([$ht_a, $ht_b, $ht_c, $ht_new] as $ht_id) {
    wp_delete_post($ht_id, true);
}
echo "\n";

// -----------------------------------------------------------------------------
// Feed performance: a page of cards loads its comments and quoted bits in bulk, with the same
// output as rendering each card on its own.
// -----------------------------------------------------------------------------
echo "Feed performance\n";
$fp_suffix = wp_generate_password(6, false);
$fp_quoted = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'FP quoted ' . $fp_suffix]);
$fp_a = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'FP a', 'comment_status' => 'open']);
$fp_b = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'FP b', 'comment_status' => 'open']);
$fp_locked = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'FP locked', 'post_password' => 'pw']);
update_post_meta($fp_b, '_bitstream_quoted_bit', $fp_quoted);
$fp_c1 = wp_insert_comment(['comment_post_ID' => $fp_a, 'comment_content' => 'FPONE' . $fp_suffix, 'comment_approved' => 1, 'comment_author' => 'x', 'comment_date_gmt' => '2020-01-01 00:00:00']);
wp_insert_comment(['comment_post_ID' => $fp_a, 'comment_content' => 'FPTWO' . $fp_suffix, 'comment_approved' => 1, 'comment_author' => 'x', 'comment_parent' => $fp_c1, 'comment_date_gmt' => '2020-01-02 00:00:00']);
wp_insert_comment(['comment_post_ID' => $fp_b, 'comment_content' => 'FPPENDING' . $fp_suffix, 'comment_approved' => 0, 'comment_author' => 'x']);
wp_insert_comment(['comment_post_ID' => $fp_locked, 'comment_content' => 'FPSECRET' . $fp_suffix, 'comment_approved' => 1, 'comment_author' => 'x']);
wp_set_current_user(0);
$fp_ids = [$fp_a, $fp_b, $fp_locked];
$fp_single = array_map([BitStream_Content_Display::class, 'render_card'], $fp_ids);
wp_cache_flush();
_prime_post_caches($fp_ids, false, true); // what the feed's WP_Query has already loaded
$fp_posts = array_map('get_post', $fp_ids);
$fp_queries = $wpdb->num_queries;
BitStream_Content_Display::prime_cards($fp_posts);
$fp_prime_queries = $wpdb->num_queries - $fp_queries;
$fp_queries = $wpdb->num_queries;
$fp_comments = [BitStream_Comments::card_comments($fp_a), BitStream_Comments::card_comments($fp_b)];
$fp_card_queries = $wpdb->num_queries - $fp_queries;
BitStream_Content_Display::prime_cards($fp_ids);
$fp_batched = array_map([BitStream_Content_Display::class, 'render_card'], $fp_ids);
$fp_strip_time = static function ($html) {
    // WordPress picks one of Gravatar's servers at random on sites without https.
    return preg_replace(['#<span class="bit-timestamp-relative">[^<]*</span>#', '#//\d\.gravatar\.com#'], ['', '//gravatar.com'], $html);
};
assert_test("Feed performance: cards render the same with their comments loaded in bulk", array_map($fp_strip_time, $fp_single) === array_map($fp_strip_time, $fp_batched));
assert_test("Feed performance: bulk-loaded comments are the card's own, approved ones, newest first", wp_list_pluck($fp_comments[0], 'comment_content') === ['FPTWO' . $fp_suffix, 'FPONE' . $fp_suffix] && $fp_comments[1] === [], wp_json_encode(wp_list_pluck($fp_comments[0], 'comment_content')));
assert_test("Feed performance: no query per card once comments and quoted bits are loaded", $fp_card_queries === 0 && $fp_prime_queries <= 5, "prime: {$fp_prime_queries}, cards: {$fp_card_queries}");
assert_test("Feed performance: a locked bit's comments and quote are not shown", strpos($fp_batched[2], 'FPSECRET') === false && strpos($fp_batched[2], 'post-password-form') !== false);
assert_test("Feed performance: comments are read again after their bulk copy was used", count(BitStream_Comments::card_comments($fp_a)) === 2);
$fp_hashtags = bitstream_component('hashtags');
$GLOBALS['post'] = get_post($fp_a);
assert_test("Feed performance: text without '#' passes through the hashtag filter unchanged", $fp_hashtags->linkify_hashtags('<p>No tags here</p>') === '<p>No tags here</p>');
$GLOBALS['post'] = null;
$fp_img = '<img alt="x" src="https://e.example/a.jpg?t=1" class="alignnone wp-image-' . $fp_quoted . '">';
$fp_busted = bitstream_component('content_display') ? bitstream_component('content_display')->refresh_media_cache_busters($fp_img) : '';
assert_test("Feed performance: image cache busters follow the attachment's last change", $fp_busted === '<img alt="x" src="https://e.example/a.jpg?t=' . get_post_modified_time('U', false, $fp_quoted) . '" class="alignnone wp-image-' . $fp_quoted . '">', $fp_busted);
foreach ([$fp_a, $fp_b, $fp_locked, $fp_quoted] as $fp_id) {
    wp_delete_post($fp_id, true);
}
echo "\n";

// -----------------------------------------------------------------------------
// Security audit 2026-12-19 (AUDIT.md section 7)
// -----------------------------------------------------------------------------
echo "Security audit (unauthorised access):\n";
$s7_suffix = strtolower(wp_generate_password(6, false, false));
$s7_author = wp_insert_user(['user_login' => 'bs_s7a_' . $s7_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 's7a' . $s7_suffix . '@example.com', 'role' => 'author']);
$s7_reader = wp_insert_user(['user_login' => 'bs_s7r_' . $s7_suffix, 'user_pass' => wp_generate_password(20), 'user_email' => 's7r' . $s7_suffix . '@example.com', 'role' => 'subscriber']);
$s7_posts = [];

// Rate limits count an IPv6 client by its /64.
assert_test(
    "Audit7: rate limits count IPv6 clients per /64 and IPv4 per address",
    BitStream_Rate_Limit::network_of('2001:db8:1:2:aaaa::1') === BitStream_Rate_Limit::network_of('2001:db8:1:2:bbbb:cccc:dddd:9')
        && BitStream_Rate_Limit::network_of('2001:db8:1:3::1') !== BitStream_Rate_Limit::network_of('2001:db8:1:2::1')
        && BitStream_Rate_Limit::network_of('203.0.113.7') === '203.0.113.7'
        && BitStream_Rate_Limit::network_of('::ffff:203.0.113.7') === '203.0.113.7'
);

// Push: subscriptions rejected (400/403) several times in a row are removed.
$s7_saved_subs = get_option('bitstream_push_subscriptions', null);
$s7_key = 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM';
$s7_sub = static function ($id, $extra = []) use ($s7_key) {
    return ['endpoint' => 'https://fcm.googleapis.com/fcm/send/s7-' . $id, 'keys' => ['p256dh' => $s7_key, 'auth' => 'tBHItJI5svbpez7KI4CCXg']] + $extra;
};
update_option('bitstream_push_subscriptions', [$s7_sub('junk'), $s7_sub('gone'), $s7_sub('real', ['failures' => 2])], false);
$s7_push_http = static function ($pre, $args, $url) {
    $code = strpos($url, 's7-junk') !== false ? 400 : (strpos($url, 's7-gone') !== false ? 410 : 201);
    return ['headers' => [], 'body' => '', 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
};
add_filter('pre_http_request', $s7_push_http, 5, 3);
$s7_endpoints = static function () {
    return array_map(static function ($s) {
        return substr($s['endpoint'], strrpos($s['endpoint'], '-') + 1) . ':' . (int) ($s['failures'] ?? 0);
    }, (array) get_option('bitstream_push_subscriptions', []));
};
bitstream_component('push_notifications')->send_push_notifications_cron(0);
$s7_after_one = $s7_endpoints();
bitstream_component('push_notifications')->send_push_notifications_cron(0);
bitstream_component('push_notifications')->send_push_notifications_cron(0);
$s7_after_three = $s7_endpoints();
remove_filter('pre_http_request', $s7_push_http, 5);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job');
$s7_saved_subs === null ? delete_option('bitstream_push_subscriptions') : update_option('bitstream_push_subscriptions', $s7_saved_subs, false);
assert_test("Audit7: an expired push subscription goes at once, a rejected one is counted, a delivered one is cleared", $s7_after_one === ['junk:1', 'real:0'], wp_json_encode($s7_after_one));
assert_test("Audit7: a push subscription rejected " . BitStream_Push_Notifications::PUSH_MAX_FAILURES . " times in a row is removed", $s7_after_three === ['real:0'], wp_json_encode($s7_after_three));
assert_test("Audit7: visitors cannot set a subscription's failure count", !isset(BitStream_Push_Notifications::sanitize_push_subscription($s7_sub('x', ['failures' => -50]))['failures']));

// Editing a private bit in the composer keeps it private; a trashed bit is not saved over.
$s7_private = wp_insert_post(['post_type' => 'bit', 'post_status' => 'private', 'post_author' => $s7_author, 'post_content' => 'Private s7', 'post_date' => '2024-01-02 03:04:05']);
$s7_trashed = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $s7_author, 'post_content' => 'Trashed s7']);
wp_trash_post($s7_trashed);
$s7_posts = [$s7_private, $s7_trashed];
wp_set_current_user($s7_author);
$s7_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
$s7_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $s7_nonce, 'composer_type' => 'bit', 'bit_content' => 'Private s7 edited', 'edit_post_id' => $s7_private], $s7_author);
clean_post_cache($s7_private);
assert_test("Audit7: editing a private bit in the composer keeps it private and its date", !empty($s7_res['success']) && get_post_status($s7_private) === 'private' && get_post_field('post_date', $s7_private) === '2024-01-02 03:04:05' && strpos(get_post_field('post_content', $s7_private), 'edited') !== false, wp_json_encode($s7_res));
$s7_res = bs_sec_ajax([bitstream_component('composer_ajax'), 'handle_submit_composer'], ['nonce' => $s7_nonce, 'composer_type' => 'bit', 'bit_content' => 'Back from trash', 'edit_post_id' => $s7_trashed], $s7_author);
clean_post_cache($s7_trashed);
assert_test("Audit7: the composer does not save over a bit in the Trash", empty($s7_res['success']) && get_post_status($s7_trashed) === 'trash', wp_json_encode($s7_res));

// Share images: only files in uploads/bitstream-shares named like a share image are deleted.
$s7_up = wp_upload_dir();
$s7_victim = trailingslashit($s7_up['basedir']) . 's7-victim-' . $s7_suffix . '.txt';
file_put_contents($s7_victim, 'keep');
wp_mkdir_p(trailingslashit($s7_up['basedir']) . 'bitstream-shares');
$s7_share = trailingslashit($s7_up['basedir']) . 'bitstream-shares/bit-' . $s7_private . '-1.png';
file_put_contents($s7_share, 'png');
update_post_meta($s7_private, '_bitstream_share_image_path', trailingslashit($s7_up['basedir']) . 'bitstream-shares/../s7-victim-' . $s7_suffix . '.txt');
BitStream_Share_Images::clear_share_image_cache($s7_private);
$s7_victim_kept = file_exists($s7_victim);
update_post_meta($s7_private, '_bitstream_share_image_path', $s7_share);
BitStream_Share_Images::clear_share_image_cache($s7_private);
assert_test("Audit7: clearing a share image never deletes a file outside bitstream-shares", $s7_victim_kept && !file_exists($s7_share));
@unlink($s7_victim);

// SVG is never a composer media type, even where the site allows it.
$s7_svg = static function ($mimes) {
    $mimes['svg'] = 'image/svg+xml';
    return $mimes;
};
add_filter('upload_mimes', $s7_svg);
$s7_types = BitStream_Media::allowed_media_mimes();
remove_filter('upload_mimes', $s7_svg);
assert_test("Audit7: SVG is not accepted by the composer even where the site allows it", !in_array('image/svg+xml', $s7_types, true) && in_array('image/jpeg', $s7_types, true));

// The REST link meta is a URL, and only writable on bits the user can edit.
$s7_meta = get_registered_meta_keys('post', 'bit')['bitstream_rebit_url'] ?? [];
wp_set_current_user($s7_author);
$s7_other = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => 'Not mine']);
$s7_posts[] = $s7_other;
$s7_can_own = !empty($s7_meta['auth_callback']) && call_user_func($s7_meta['auth_callback'], false, 'bitstream_rebit_url', $s7_private, $s7_author);
$s7_can_other = !empty($s7_meta['auth_callback']) && call_user_func($s7_meta['auth_callback'], false, 'bitstream_rebit_url', $s7_other, $s7_author);
assert_test("Audit7: the REST link meta is sanitized as a URL and only editable on one's own bits", sanitize_meta('bitstream_rebit_url', 'javascript:alert(1)', 'post', 'bit') === '' && $s7_can_own && !$s7_can_other);

// Search does not reveal which locked bit holds a word, except to people who can edit it.
$s7_word = 'sevenlocked' . $s7_suffix;
$s7_locked = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $s7_author, 'post_content' => 'Secret ' . $s7_word, 'post_password' => 'pw']);
$s7_posts[] = $s7_locked;
$s7_search = static function ($user) use ($s7_word) {
    wp_set_current_user($user);
    $q = new WP_Query(['post_type' => 'bit', 's' => $s7_word, 'fields' => 'ids', 'post_status' => 'publish']);
    return $q->posts;
};
assert_test("Audit7: logged-in readers do not find locked bits by their words; their author and editors do", $s7_search($s7_reader) === [] && $s7_search(0) === [] && $s7_search($s7_author) === [$s7_locked] && $s7_search(1) === [$s7_locked]);

// Anonymous likes need a browser's origin headers.
$s7_server = $_SERVER;
unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
$s7_share_ok = BitStream_Share_Target::is_trusted_share_request();
$s7_like_res = bs_sec_ajax([bitstream_component('likes'), 'handle_like'], ['post_id' => $s7_other], 0);
$_SERVER = $s7_server;
assert_test("Audit7: anonymous likes without Sec-Fetch-Site/Origin/Referer are refused (old share sheets still accepted)", $s7_share_ok && empty($s7_like_res['success']));

// Logged-in BitStream pages cannot be framed by other sites; the saved feed is purged when logged out.
$s7_sc = bs_src('includes/class-shortcodes.php');
assert_test("Audit7: logged-in BitStream pages send X-Frame-Options", strpos($s7_sc, "add_action('template_redirect', [__CLASS__, 'send_frame_options_header'])") !== false && strpos($s7_sc, 'send_frame_options_header();') !== false);
wp_set_current_user(0);
$_COOKIE[BitStream_PWA_Manager::CACHE_OWNER_COOKIE] = '1';
ob_start();
BitStream_PWA_Manager::print_cache_purge_script();
$s7_purge = ob_get_clean();
unset($_COOKIE[BitStream_PWA_Manager::CACHE_OWNER_COOKIE]);
ob_start();
BitStream_PWA_Manager::print_cache_purge_script();
$s7_no_purge = ob_get_clean();
assert_test("Audit7: a logged-out page in a browser that saw a logged-in feed deletes the saved feed", strpos($s7_purge, 'caches.delete') !== false && $s7_no_purge === '');

foreach ($s7_posts as $s7_id) {
    wp_delete_post($s7_id, true);
}
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Fixes from the line-by-line review before the release
// -----------------------------------------------------------------------------
echo "Release review:\n";
$rr_admin = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 0);
wp_set_current_user($rr_admin);
$rr_composer = bitstream_component('composer_ajax');
$rr_save = static function (array $fields) use ($rr_admin, $rr_composer) {
    wp_set_current_user($rr_admin);
    $res = bs_sec_ajax([$rr_composer, 'handle_submit_composer'], $fields + ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'composer_type' => 'bit'], $rr_admin);
    clean_post_cache((int) ($res['data']['post_id'] ?? 0));
    return $res;
};

// A draft made in WP Admin has no date yet ("0000-00-00"): WordPress ignored the date it was given.
$rr_draft = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_author' => $rr_admin, 'post_content' => 'Draft from WP Admin']);
$rr_no_date = get_post_field('post_date_gmt', $rr_draft) === '0000-00-00 00:00:00';
$rr_when = gmdate('Y-m-d\TH:i', time() + 2 * DAY_IN_SECONDS);
$rr_res = $rr_save(['edit_post_id' => $rr_draft, 'bit_content' => 'Later', 'bit_schedule_enabled' => '1', 'bit_schedule_datetime' => $rr_when, 'bit_schedule_utc' => $rr_when . ':00.000Z']);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [$rr_draft]);
assert_test("Review: scheduling a draft made in WP Admin schedules it instead of publishing it at once", $rr_no_date && get_post_status($rr_draft) === 'future' && get_post_field('post_date_gmt', $rr_draft) === str_replace('T', ' ', $rr_when) . ':00', wp_json_encode([$rr_res, get_post_status($rr_draft), get_post_field('post_date_gmt', $rr_draft)]));
wp_delete_post($rr_draft, true);
$rr_old = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_author' => $rr_admin, 'post_content' => 'Old draft', 'post_date' => '2020-01-01 10:00:00', 'edit_date' => true]);
$rr_save(['edit_post_id' => $rr_old, 'bit_content' => 'Old draft, published today']);
wp_clear_scheduled_hook('bitstream_send_push_notifications_job', [$rr_old]);
assert_test("Review: an old draft is published with today's date", get_post_status($rr_old) === 'publish' && abs(get_post_time('U', true, $rr_old) - time()) < 120, get_post_field('post_date', $rr_old));
wp_delete_post($rr_old, true);

// Comments: open on a new bit, and left as they are on an edited one.
$rr_open = (int) ($rr_save(['bit_content' => 'New bit', 'save_as_draft' => '1'])['data']['post_id'] ?? 0);
$rr_closed = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $rr_admin, 'post_content' => 'No comments please', 'comment_status' => 'closed']);
$rr_created_closed = get_post_field('comment_status', $rr_closed);
$rr_save(['edit_post_id' => $rr_closed, 'bit_content' => 'No comments please, edited']);
assert_test("Review: a new bit has comments open; editing a bit keeps its comments closed", get_post_field('comment_status', $rr_open) === 'open' && $rr_created_closed === 'closed' && get_post_field('comment_status', $rr_closed) === 'closed');
wp_delete_post($rr_open, true);
wp_delete_post($rr_closed, true);

// A rebit with a photo of its own: the photo is not the link's image.
$rr_rebit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_author' => $rr_admin, 'post_content' => 'Rebit with photo']);
update_post_meta($rr_rebit, 'bitstream_rebit_url', 'https://example.com/rr');
update_post_meta($rr_rebit, '_bitstream_attachment_id', 123456);
$rr_edit = bs_sec_ajax([$rr_composer, 'handle_get_post_edit_data'], ['nonce' => wp_create_nonce('bitstream_composer_submit_nonce'), 'post_id' => $rr_rebit], $rr_admin);
assert_test("Review: editing a rebit does not offer the bit's photo as the link's image", !empty($rr_edit['success']) && $rr_edit['data']['rebit_attachment_id'] === 0, wp_json_encode($rr_edit));
wp_delete_post($rr_rebit, true);

$rr_assemble = new ReflectionMethod('BitStream_Composer_Ajax', 'assemble_post_content');
$rr_assemble->setAccessible(true);
$rr_photo = wp_insert_attachment(['post_title' => 'rr', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], 'rr-' . wp_generate_password(6, false) . '.png');
assert_test("Review: the text \"0\" stays apart from the photo under it", strpos($rr_assemble->invoke($rr_composer, '0', [$rr_photo]), "0\n\n<") === 0);

// Cache busters: only BitStream's own image addresses are touched.
$rr_display = bitstream_component('content_display');
$rr_foreign = '<img src="https://e.example/a.jpg" class="wp-image-' . $rr_photo . '">';
$rr_gone = '<img src="https://e.example/a.jpg?t=5" class="wp-image-999999999">';
assert_test("Review: images without BitStream's ?t= and images of deleted files keep their address", $rr_display->refresh_media_cache_busters($rr_foreign) === $rr_foreign && $rr_display->refresh_media_cache_busters($rr_gone . $rr_foreign) === $rr_gone . $rr_foreign);
wp_delete_attachment($rr_photo, true);

assert_test("Review: a month that does not exist is not a filter", BitStream_Feed_Query::read_filters(['bitstream_month' => '2024-13'], 'bitstream_')['month'] === '' && BitStream_Feed_Query::read_filters(['bitstream_month' => '2024-12'], 'bitstream_')['month'] === '2024-12');

// Photos keep their colour profile when their metadata is removed.
$rr_icc = '/usr/share/color/icc/ghostscript/srgb.icc';
if (class_exists('Imagick') && is_readable($rr_icc)) {
    $rr_file = trailingslashit(get_temp_dir()) . 'bs-icc-' . wp_generate_password(6, false) . '.jpg';
    $rr_img = new Imagick();
    $rr_img->newImage(20, 20, new ImagickPixel('red'));
    $rr_img->setImageFormat('jpeg');
    $rr_img->profileImage('icc', file_get_contents($rr_icc));
    $rr_img->commentImage('secret-place');
    $rr_img->writeImage($rr_file);
    BitStream_Plugin::get_instance()->strip_metadata_from_file($rr_file);
    $rr_profiles = (new Imagick($rr_file))->getImageProfiles('icc', true);
    assert_test("Review: removing a photo's metadata keeps its colour profile", !empty($rr_profiles['icc']) && strpos(file_get_contents($rr_file), 'secret-place') === false);
    unlink($rr_file);
} else {
    echo "  [SKIP] No Imagick or no colour profile to test with\n";
}

// Push keys: OpenSSL leaves out leading zeros, about once in 128 keys.
$rr_short = 0;
for ($i = 0; $i < 1000; $i++) {
    $rr_key = BitStream_Push_Notifications::generate_vapid_keys();
    $rr_short += strlen((string) base64_decode(strtr($rr_key['public_key'], '-_', '+/'))) === 65 ? 0 : 1;
}
assert_test("Review: every push key has its full length", $rr_short === 0, "{$rr_short} of 1000 too short");

$rr_push = [];
foreach (['bitstream_push_subject', 'bitstream_vapid_public_key', 'bitstream_vapid_private_key', 'bitstream_push_subscriptions'] as $rr_name) {
    $rr_push[$rr_name] = get_option($rr_name, null);
}
$rr_subjects = [];
foreach (['me@example.com', 'mailto:me@example.com', 'https://example.com/contact', 'example.com', 'http://example.com'] as $rr_subject) {
    update_option('bitstream_push_subject', $rr_subject, false);
    $rr_subjects[] = BitStream_Push_Notifications::push_subject();
}
$rr_fallback = 'mailto:' . get_option('admin_email');
assert_test("Review: the push contact is always an address push services accept", $rr_subjects === ['mailto:me@example.com', 'mailto:me@example.com', 'https://example.com/contact', $rr_fallback, $rr_fallback], wp_json_encode($rr_subjects));
update_option('bitstream_push_subscriptions', [['endpoint' => 'https://fcm.googleapis.com/fcm/send/rr']], false);
wp_set_current_user($rr_admin);
$_POST = ['bitstream_regenerate_vapid' => '1', 'bitstream_push_settings_nonce' => wp_create_nonce('bitstream_push_settings_save')];
$rr_dispatch = new ReflectionMethod('BitStream_Settings_Actions', 'dispatch');
$rr_dispatch->setAccessible(true);
$rr_result = $rr_dispatch->invoke((new ReflectionClass('BitStream_Settings_Actions'))->newInstanceWithoutConstructor());
$_POST = [];
$rr_new_key = get_option('bitstream_vapid_public_key');
$rr_subs_left = get_option('bitstream_push_subscriptions');
foreach ($rr_push as $rr_name => $rr_value) {
    $rr_value === null ? delete_option($rr_name) : update_option($rr_name, $rr_value, false);
}
assert_test("Review: new push keys drop the subscriptions made with the old ones", ($rr_result['type'] ?? '') === 'success' && $rr_new_key !== $rr_push['bitstream_vapid_public_key'] && $rr_subs_left === [], wp_json_encode([$rr_result, $rr_subs_left]));

// Embeds: a refresh that works again starts counting failures anew; dead links do not fill the daily sweep.
$rr_soon = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $rr_admin, 'post_content' => 'Expires soon']);
$rr_dead = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $rr_admin, 'post_content' => 'Expired long ago']);
update_post_meta($rr_soon, BitStream_Embeds::META_EXPIRES, time() + HOUR_IN_SECONDS);
update_post_meta($rr_dead, BitStream_Embeds::META_EXPIRES, time() - WEEK_IN_SECONDS);
BitStream_Embeds::sweep_expiring();
$rr_swept = [(bool) wp_next_scheduled(BitStream_Embeds::REFRESH_HOOK, [$rr_soon]), (bool) wp_next_scheduled(BitStream_Embeds::REFRESH_HOOK, [$rr_dead])];
wp_clear_scheduled_hook(BitStream_Embeds::REFRESH_HOOK, [$rr_soon]);
wp_clear_scheduled_hook(BitStream_Embeds::REFRESH_HOOK, [$rr_dead]);
assert_test("Review: the daily refresh takes cards about to expire, not ones expired long ago", $rr_swept === [true, false], wp_json_encode($rr_swept));
update_post_meta($rr_soon, BitStream_Embeds::META_FAILURES, 4);
BitStream_Embeds::attach_to_post($rr_soon, 'https://mastodon.social/@Mastodon/117746010667745733', $em_m);
assert_test("Review: a card refreshed after failures starts counting them anew", get_post_meta($rr_soon, BitStream_Embeds::META_FAILURES, true) === '');
wp_delete_post($rr_soon, true);
wp_delete_post($rr_dead, true);

// Link data from sites that answer with unexpected types.
$rr_http = static function ($pre, $args, $url) {
    $reply = ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    if (strpos($url, 'flickr.com/services/oembed') !== false) {
        return ['body' => '{"type":"photo","title":"A photo","description":["not","text"],"author_name":"Ann","provider_name":"Flickr","thumbnail_url":{"a":1}}'] + $reply;
    }
    if (strpos($url, 'rr-twice.example') !== false) {
        return ['headers' => ['content-type' => ['text/html', 'text/html; charset=utf-8']], 'body' => '<html><head><meta property="og:title" content="Twice"></head></html>'] + $reply;
    }
    return $pre;
};
add_filter('pre_http_request', $rr_http, 20, 3);
$rr_odd = $rr_twice = null;
$rr_error = '';
try {
    $rr_odd = (new BitStream_OG_Fetcher())->fetch_og_data('https://www.flickr.com/photos/ann/424242424242/');
    $rr_twice = (new BitStream_OG_Fetcher())->fetch_og_data('https://rr-twice.example/page');
} catch (Throwable $e) {
    $rr_error = $e->getMessage();
}
remove_filter('pre_http_request', $rr_http, 20);
foreach (['https://www.flickr.com/photos/ann/424242424242/', 'https://rr-twice.example/page'] as $rr_url) {
    delete_transient('bitstream_og_' . md5($rr_url));
}
assert_test("Review: odd values in a site's link data are left out, not a crash", $rr_error === '' && ($rr_odd['description'] ?? '') === 'Ann on Flickr' && ($rr_odd['image'] ?? null) === '' && ($rr_twice['title'] ?? '') === 'Twice', $rr_error . wp_json_encode([$rr_odd, $rr_twice]));

// A bit's page: another bit's text on it (a widget, a quote) is not turned into this page's card.
$rr_page_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $rr_admin, 'post_content' => 'This page']);
$rr_widget_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $rr_admin, 'post_content' => 'In a widget']);
$rr_prev_post = $GLOBALS['post'] ?? null;
query_posts(['p' => $rr_page_bit, 'post_type' => 'bit']);
$GLOBALS['post'] = get_post($rr_widget_bit);
$rr_other = $single_bit->single_bit_content('<p>In a widget</p>');
$GLOBALS['post'] = get_post($rr_page_bit);
$rr_own = $single_bit->single_bit_content('<p>This page</p>');
wp_reset_query();
$GLOBALS['post'] = $rr_prev_post;
assert_test("Review: only the page's own bit is shown as its card", $rr_other === '<p>In a widget</p>' && strpos($rr_own, 'id="bit-' . $rr_page_bit . '"') !== false, $rr_other);
wp_delete_post($rr_page_bit, true);
wp_delete_post($rr_widget_bit, true);

// WP Admin → Add New Bit with shared text: "&" and "#" survive the redirect to the composer.
$rr_state = [$_GET, $GLOBALS['pagenow'] ?? null, $GLOBALS['typenow'] ?? null, $GLOBALS['current_screen'] ?? null];
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
$GLOBALS['current_screen'] = WP_Screen::get('edit-bit');
$GLOBALS['pagenow'] = 'post-new.php';
$GLOBALS['typenow'] = 'bit';
$_GET = ['shared_text' => 'Tom & Jerry #1', 'shared_url' => 'https://a.example/?x=1&y=2'];
$rr_to = '';
$rr_catch = static function ($location) use (&$rr_to) { $rr_to = $location; throw new BitStream_Test_Ajax_Done(); };
add_filter('wp_redirect', $rr_catch, 1);
wp_set_current_user($rr_admin);
try { bitstream_component('admin_interface')->redirect_new_bit_creation(); } catch (BitStream_Test_Ajax_Done $e) {}
remove_filter('wp_redirect', $rr_catch, 1);
[$_GET, $GLOBALS['pagenow'], $GLOBALS['typenow'], $GLOBALS['current_screen']] = $rr_state;
parse_str((string) wp_parse_url($rr_to, PHP_URL_QUERY), $rr_q);
assert_test("Review: Add New Bit keeps \"&\" and \"#\" in the text and link it is given", ($rr_q['shared_text'] ?? '') === 'Tom & Jerry #1' && ($rr_q['shared_url'] ?? '') === 'https://a.example/?x=1&y=2', $rr_to);

// The saved feed address is looked up again when the site's own addresses change.
$rr_feed = get_option('bitstream_feed_page_url', '');
$rr_kept = [];
foreach (['permalink_structure', 'home', 'show_on_front', 'page_on_front'] as $rr_name) {
    update_option('bitstream_feed_page_url', 'https://example.com/rr/');
    do_action('update_option_' . $rr_name, 'a', 'b', $rr_name);
    if (get_option('bitstream_feed_page_url', '') !== '') {
        $rr_kept[] = $rr_name;
    }
}
$rr_feed === '' ? delete_option('bitstream_feed_page_url') : update_option('bitstream_feed_page_url', $rr_feed);
assert_test("Review: changing the permalinks, the site address or the front page looks the feed page up again", !$rr_kept, implode(', ', $rr_kept));
wp_set_current_user(0);
echo "\n";

// -----------------------------------------------------------------------------
// Uninstall: deleting the plugin removes its settings, caches and temporary files, keeps bits.
// Runs the real uninstall.php, so the site's own BitStream data is saved first and put back after.
// -----------------------------------------------------------------------------
echo "Uninstall\n";
global $wpdb;
$un_suffix = wp_generate_password(6, false);
$un_uploads = wp_upload_dir();
$un_base = trailingslashit($un_uploads['basedir']);

// Save what uninstall removes: options and transients, user meta, share-image meta, the cron list,
// the rewrite rules, and the real cache folders (moved aside).
$un_saved_options = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'bitstream\\_%' OR option_name LIKE '\\_transient\\_bitstream\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bitstream\\_%' OR option_name IN ('cron', 'rewrite_rules')", ARRAY_A);
$un_saved_usermeta = $wpdb->get_results("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE '\\_bitstream\\_%'", ARRAY_A);
$un_saved_postmeta = $wpdb->get_results("SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_bitstream_share_image_url', '_bitstream_share_image_path')", ARRAY_A);
$un_moved = [];
// Put back even when a test below stops PHP: the site must never be left without its settings.
$un_restored = false;
$un_restore = static function () use (&$un_restored, &$un_moved, $un_saved_options, $un_saved_usermeta, $un_saved_postmeta, $un_base) {
    global $wpdb;
    if ($un_restored) {
        return;
    }
    $un_restored = true;
    foreach ([[$wpdb->usermeta, $un_saved_usermeta], [$wpdb->postmeta, $un_saved_postmeta]] as [$un_table, $un_rows]) {
        foreach (array_unique(array_column($un_rows, 'meta_key')) as $un_key) {
            $wpdb->delete($un_table, ['meta_key' => $un_key]); // not removed yet if it stopped early
        }
    }
    foreach ($un_saved_options as $un_row) {
        $wpdb->replace($wpdb->options, $un_row);
    }
    foreach ($un_saved_usermeta as $un_row) {
        $wpdb->insert($wpdb->usermeta, $un_row);
    }
    foreach ($un_saved_postmeta as $un_row) {
        $wpdb->insert($wpdb->postmeta, $un_row);
    }
    foreach ($un_moved as $un_folder => $un_path) {
        // An empty folder, or one with the probe files only, may have been made again meanwhile.
        if (is_dir($un_base . $un_folder)) {
            exec('rm -rf ' . escapeshellarg($un_base . $un_folder));
        }
        rename($un_path, $un_base . $un_folder);
    }
    wp_cache_flush();
};
register_shutdown_function($un_restore);
foreach (BitStream_Uninstaller::CACHE_FOLDERS as $un_folder) {
    if (is_dir($un_base . $un_folder)) {
        $un_moved[$un_folder] = $un_base . $un_folder . '-kept-' . $un_suffix;
        rename($un_base . $un_folder, $un_moved[$un_folder]);
    }
}

// Probe data.
$un_user = wp_insert_user(['user_login' => 'bs_uninstall_' . $un_suffix, 'user_pass' => wp_generate_password(), 'role' => 'author']);
update_user_meta($un_user, '_bitstream_custom_moods', [['emoji' => '🙂', 'emotion' => 'probe']]);
update_user_meta($un_user, 'bitstreamer_probe', 'keep');
$un_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_author' => $un_user, 'post_content' => 'Uninstall probe ' . $un_suffix]);
update_post_meta($un_bit, '_bitstream_mood_emotion', 'probe');
update_post_meta($un_bit, '_bitstream_share_image_url', 'https://example.org/probe.png');
update_option('bitstream_uninstall_probe', 'x');
update_option('bitstreamer_uninstall_probe', 'keep'); // not BitStream's: the "_" in the prefix is literal
set_transient('bitstream_uninstall_probe', 'x', HOUR_IN_SECONDS);
wp_schedule_single_event(time() + 3600, 'bitstream_send_push_notifications_job', [$un_bit]);
wp_mkdir_p($un_base . 'bitstream-chunks/' . $un_user . '/probe');
file_put_contents($un_base . 'bitstream-chunks/' . $un_user . '/probe/0.part', 'x');
file_put_contents($un_base . 'bitstream-chunks/.htaccess', 'Require all denied');
wp_mkdir_p($un_base . 'bitstream-shares');
file_put_contents($un_base . 'bitstream-shares/probe.png', 'x');
wp_mkdir_p($un_base . 'bitstream-uninstall-neighbour-' . $un_suffix);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', 'bitstream/bitstream.php');
}
get_post_meta($un_bit, '_bitstream_share_image_url', true); // now in WordPress's meta cache
include BITSTREAM_PLUGIN_PATH . 'uninstall.php';
// Before the cache is emptied: visits to the site, where the plugin is still active, schedule them again.
$un_left = array_filter(array_merge(...array_map('array_keys', array_filter((array) _get_cron_array(), 'is_array'))) ?: [], static function ($hook) { return strpos($hook, 'bitstream') === 0; });
$un_cached_share_url = get_post_meta($un_bit, '_bitstream_share_image_url', true);
wp_cache_flush();

assert_test("Uninstall: BitStream's options and transients are removed", get_option('bitstream_uninstall_probe') === false && get_transient('bitstream_uninstall_probe') === false && get_option('bitstream_rebit_mappings') === false && get_option('rewrite_rules') === false);
assert_test("Uninstall: other plugins' options and user meta are kept", get_option('bitstreamer_uninstall_probe') === 'keep' && get_user_meta($un_user, 'bitstreamer_probe', true) === 'keep');
assert_test("Uninstall: per-user data (moods) is removed", get_user_meta($un_user, '_bitstream_custom_moods', true) === '');
assert_test("Uninstall: scheduled events are removed", !$un_left, 'Left: ' . implode(', ', $un_left));
assert_test("Uninstall: unfinished uploads and cached share images are deleted, with their folders", !file_exists($un_base . 'bitstream-chunks') && !file_exists($un_base . 'bitstream-shares') && get_post_meta($un_bit, '_bitstream_share_image_url', true) === '');
assert_test("Clearing share images also clears WordPress's meta cache (sites with an object cache)", $un_cached_share_url === '', (string) $un_cached_share_url);
assert_test("Uninstall: other folders in uploads are left alone", is_dir($un_base . 'bitstream-uninstall-neighbour-' . $un_suffix));
assert_test("Uninstall: bits and their data are kept", get_post_status($un_bit) === 'publish' && get_post_meta($un_bit, '_bitstream_mood_emotion', true) === 'probe');
$un_src = (string) file_get_contents(BITSTREAM_PLUGIN_PATH . 'uninstall.php');
assert_test("Uninstall: uninstall.php only runs when WordPress deletes the plugin", strpos($un_src, "if (!defined('WP_UNINSTALL_PLUGIN'))") !== false);
assert_test("Uninstall: uninstall.php ships in the release zip", !preg_match('#^/?uninstall\.php$#m', (string) @file_get_contents(BITSTREAM_PLUGIN_PATH . '.distignore')));

// Put everything back.
@rmdir($un_base . 'bitstream-uninstall-neighbour-' . $un_suffix);
delete_option('bitstreamer_uninstall_probe');
wp_delete_post($un_bit, true);
wp_delete_user($un_user);
$un_restore();
echo "\n";

// -----------------------------------------------------------------------------
// Files (upload parts and folders)
// -----------------------------------------------------------------------------
echo "Files:\n";
$fl_dir = trailingslashit(get_temp_dir()) . 'bs-files-' . wp_generate_password(6, false);
wp_mkdir_p($fl_dir);
$fl_a = random_bytes(70000);
$fl_b = random_bytes(3);
file_put_contents($fl_dir . '/0.part', $fl_a);
file_put_contents($fl_dir . '/1.part', $fl_b);
assert_test("Files: parts are joined in order, byte for byte", BitStream_Files::join([$fl_dir . '/0.part', $fl_dir . '/1.part'], $fl_dir . '/whole') && file_get_contents($fl_dir . '/whole') === $fl_a . $fl_b);
assert_test("Files: joining fails when a part is missing", @BitStream_Files::join([$fl_dir . '/0.part', $fl_dir . '/2.part'], $fl_dir . '/whole') === false);
BitStream_Files::remove_empty_folder($fl_dir);
assert_test("Files: a folder with files in it is kept", is_dir($fl_dir));
array_map('wp_delete_file', glob($fl_dir . '/*'));
BitStream_Files::remove_empty_folder($fl_dir);
assert_test("Files: an empty folder is removed", !is_dir($fl_dir));
assert_test("Files: uploads are joined without holding the whole file in memory or using fopen", strpos((string) bs_src('includes/class-files.php'), 'fopen(') === false);
$fl_fake = ['name' => 'x', 'type' => '', 'tmp_name' => BITSTREAM_PLUGIN_PATH . 'readme.txt', 'error' => 0, 'size' => 10];
assert_test("Files: a file that was not uploaded cannot be saved as an upload part", !empty(wp_handle_upload($fl_fake, BitStream_Files::part_overrides('x.part'))['error']));

// Activation on a new site: BitStream's own addresses must come before the general "one bit" rule.
$ac_rewrite = $GLOBALS['wp_rewrite'];
$ac_saved = [get_option('rewrite_rules'), get_option('bitstream_flushed_version'), $ac_rewrite->extra_rules_top];
delete_option('bitstream_flushed_version');
$ac_rewrite->extra_rules_top = [];
bitstream_plugin_activate();
$ac_order = array_keys((array) get_option('rewrite_rules'));
$ac_base = BitStream_Addresses::base();
$ac_bit = array_search($ac_base . '/([^/]+)(?:/([0-9]+))?/?$', $ac_order, true);
$ac_late = array_filter(['^sw\.js$', "^$ac_base/feed/?$", "^$ac_base/feed/bits/?$", '^' . preg_quote($ac_base . '/new-bit', '#') . '/?$', '^' . preg_quote($ac_base . '/new-rebit', '#') . '/?$'], static function ($rule) use ($ac_order, $ac_bit) {
    $at = array_search($rule, $ac_order, true);
    return $at === false || $at > $ac_bit;
});
[$ac_rules, $ac_flushed, $ac_rewrite->extra_rules_top] = $ac_saved;
update_option('rewrite_rules', $ac_rules);
update_option('bitstream_flushed_version', $ac_flushed);
assert_test("Activation: RSS, share and service worker addresses work right after installing", $ac_bit !== false && !$ac_late, implode(', ', $ac_late));

// -----------------------------------------------------------------------------
// Addresses: everything follows the page the feed is on (includes/class-addresses.php).
echo "Testing BitStream at any address...\n";

$ad_id = strtolower(wp_generate_password(6, false));
$ad_rewrite = $GLOBALS['wp_rewrite'];
$ad_names = ['bitstream_feed_page_id', 'bitstream_feed_page_url', 'bitstream_url_bases', 'bitstream_flushed_version', 'rewrite_rules', 'permalink_structure', 'show_on_front', 'page_on_front'];
$ad_saved = [];
foreach ($ad_names as $ad_name) {
    $ad_saved[$ad_name] = get_option($ad_name);
}
$ad_rules_top = $ad_rewrite->extra_rules_top;
$ad_state = [$_SERVER, $_GET, $GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query']];
$ad_posts = [];
$ad_post = static function (array $args) use (&$ad_posts) {
    $id = wp_insert_post($args + ['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'ad', 'post_content' => '']);
    $ad_posts[] = $id;
    return $id;
};
// What a page load does before answering: 'init', with the rewrite rules saved.
$ad_load = static function () use ($ad_rewrite) {
    BitStream_Addresses::follow_feed_page();
    $ad_rewrite->extra_rules_top = [];
    bitstream_component('post_type')->register_post_type();
    BitStream_Addresses::add_rewrite_rules();
    $ad_rewrite->flush_rules(false);
};
$ad_structure = static function ($structure) use ($ad_rewrite, $ad_load) {
    $ad_rewrite->set_permalink_structure($structure);
    $ad_load();
};
// Open an address: the query vars, the post shown, and where it redirects.
$ad_open = static function ($url) use ($ad_state) {
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    $query = (string) wp_parse_url($url, PHP_URL_QUERY);
    parse_str($query, $_GET);
    $_SERVER['REQUEST_URI'] = $path . ($query !== '' ? '?' . $query : '');
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['PHP_SELF'] = '/index.php';
    unset($_SERVER['PATH_INFO']);
    if (strpos($path, '/index.php/') === 0) {
        $_SERVER['PATH_INFO'] = substr($path, 10);
        $_SERVER['PHP_SELF'] = $path;
    }
    $GLOBALS['wp'] = clone $ad_state[2];
    $GLOBALS['wp']->query_vars = [];
    $GLOBALS['wp']->request = null;
    $GLOBALS['wp']->parse_request();
    $vars = $GLOBALS['wp']->query_vars;
    $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query();
    $GLOBALS['wp_query']->query($vars);
    $found = $GLOBALS['wp_query']->is_singular() ? (int) $GLOBALS['wp_query']->get_queried_object_id() : 0;
    if ($GLOBALS['wp_query']->is_singular() && !$found) {
        $GLOBALS['wp_query']->set_404();
    }
    $to = '';
    $catch = static function ($location) {
        throw new Exception($location);
    };
    add_filter('wp_redirect', $catch, 1);
    try {
        bitstream_component('addresses')->redirect_old_address();
    } catch (Exception $e) {
        $to = $e->getMessage();
    }
    remove_filter('wp_redirect', $catch, 1);
    return ['id' => $found, 'to' => $to, 'feed' => $vars['bitstream_feed'] ?? '', 'action' => $vars['bitstream_action'] ?? '', 'vars' => $vars];
};
$ad_use = static function ($page_id) use ($ad_load) {
    update_option('bitstream_feed_page_id', $page_id);
    BitStream_Shortcodes::clear_feed_page_url_cache();
    $ad_load();
};
wp_set_current_user(0);

try {
    update_option('bitstream_url_bases', ['bitstream']);
    $ad_bit = $ad_post(['post_type' => 'bit', 'post_content' => 'Address test ' . $ad_id]);
    $ad_slug = get_post_field('post_name', $ad_bit);
    $ad_feed = $ad_post(['post_name' => 'notes-' . $ad_id, 'post_content' => '[bitstream]', 'post_date' => '2020-01-01 10:00:00']);
    $ad_use($ad_feed);
    $ad_structure('/%postname%/');
    $ad_base = home_url('/notes-' . $ad_id . '/');

    assert_test("Addresses: bits, RSS and the app shortcuts are under the feed page", get_permalink($ad_bit) === $ad_base . $ad_slug . '/' && BitStream_Addresses::url('feed/bits') === $ad_base . 'feed/bits/' && BitStream_Addresses::url('new-bit') === $ad_base . 'new-bit/', get_permalink($ad_bit));
    assert_test("Addresses: the feed page, a bit, RSS and a shortcut open there", $ad_open($ad_base)['id'] === $ad_feed && $ad_open(get_permalink($ad_bit))['id'] === $ad_bit && $ad_open($ad_base . 'feed/')['feed'] === 'all' && $ad_open($ad_base . 'feed/rebits/')['feed'] === 'rebits' && $ad_open($ad_base . 'new-rebit/')['action'] === 'new-rebit');
    $ad_open($ad_base . 'nothing-here/');
    $ad_below = BitStream_Shortcodes::is_bitstream_request();
    assert_test("Addresses: offline use covers the feed page, wherever it is", BitStream_PWA_Manager::service_worker_scopes() === ['/notes-' . $ad_id . '/'] && $ad_below, implode(' ', BitStream_PWA_Manager::service_worker_scopes()));

    // Former addresses.
    $ad_old = $ad_open(home_url('/bitstream/' . $ad_slug . '/?a=1%202&b=https%3A%2F%2Fx.example%2F'));
    assert_test("Addresses: an old link to a bit redirects to its new address, with its query", $ad_old['to'] === get_permalink($ad_bit) . '?a=1%202&b=https%3A%2F%2Fx.example%2F', $ad_old['to']);
    $ad_old = $ad_open(home_url('/bitstream/' . $ad_slug . '/embed/'));
    assert_test("Addresses: so does an address below the bit", $ad_old['to'] === get_permalink($ad_bit) . 'embed/', $ad_old['to']);
    assert_test("Addresses: old RSS and shortcut addresses still answer (feed readers and installed apps keep them)", $ad_open(home_url('/bitstream/feed/'))['feed'] === 'all' && $ad_open(home_url('/bitstream/feed/bits/'))['feed'] === 'bits' && $ad_open(home_url('/bitstream/new-bit/'))['action'] === 'new-bit');
    assert_test("Addresses: old links to this site's bits are still recognised", url_to_postid(home_url('/bitstream/' . $ad_slug . '/')) === $ad_bit && BitStream_Embed_Provider_BitStream::local_id(home_url('/bitstream/' . $ad_slug . '/')) === $ad_bit);
    $ad_draft = $ad_post(['post_type' => 'bit', 'post_status' => 'draft', 'post_name' => 'draft-' . $ad_id]);
    assert_test("Addresses: an old address says nothing about a draft", $ad_open(home_url('/bitstream/draft-' . $ad_id . '/'))['to'] === '');

    // The feed page is renamed, then placed under another page.
    wp_update_post(['ID' => $ad_feed, 'post_name' => 'journal-' . $ad_id]);
    $ad_load();
    $ad_moved = $ad_open($ad_base . '?pwa=1')['to'];
    assert_test("Addresses: renaming the feed page moves everything and redirects the old page address", get_permalink($ad_bit) === home_url('/journal-' . $ad_id . '/' . $ad_slug . '/') && $ad_moved === home_url('/journal-' . $ad_id . '/?pwa=1'), $ad_moved);
    assert_test("Addresses: addresses from two moves ago still work", $ad_open(home_url('/bitstream/' . $ad_slug . '/'))['to'] === get_permalink($ad_bit));
    $ad_parent = $ad_post(['post_name' => 'about-' . $ad_id]);
    wp_update_post(['ID' => $ad_feed, 'post_parent' => $ad_parent]);
    $ad_load();
    assert_test("Addresses: the feed can be under another page", get_permalink($ad_bit) === home_url('/about-' . $ad_id . '/journal-' . $ad_id . '/' . $ad_slug . '/') && $ad_open(get_permalink($ad_bit))['id'] === $ad_bit && $ad_open(BitStream_Addresses::url('feed'))['feed'] === 'all', get_permalink($ad_bit));
    wp_update_post(['ID' => $ad_feed, 'post_parent' => 0]);
    $ad_load();
    $ad_base = home_url('/journal-' . $ad_id . '/');
    $ad_back = $ad_open(get_permalink($ad_bit));
    assert_test("Addresses: moving back does not send links in circles", $ad_back['id'] === $ad_bit && $ad_back['to'] === '' && count(array_keys((array) get_option('bitstream_url_bases'), 'journal-' . $ad_id, true)) === 1);

    // A new page takes the place of the old one.
    $ad_new = $ad_post(['post_name' => 'notes-' . $ad_id]);
    assert_test("Addresses: a new page at a former address is shown, not redirected", $ad_open(home_url('/notes-' . $ad_id . '/'))['id'] === $ad_new && $ad_open(home_url('/notes-' . $ad_id . '/'))['to'] === '');
    update_option('show_on_front', 'page');
    update_option('page_for_posts', $ad_new);
    $ad_blog = $ad_open(home_url('/notes-' . $ad_id . '/feed/'))['feed'];
    delete_option('page_for_posts');
    update_option('show_on_front', $ad_saved['show_on_front']);
    assert_test("Addresses: when that page is the blog, its RSS address is the blog's", $ad_blog === '' && $ad_open(home_url('/notes-' . $ad_id . '/feed/'))['feed'] === 'all');

    // Other content that shares the feed's address.
    $ad_child = $ad_post(['post_name' => 'team', 'post_parent' => $ad_feed]);
    $ad_deep = $ad_post(['post_name' => 'lead', 'post_parent' => $ad_child]);
    $ad_paged = $ad_open($ad_base . 'team/page/2/');
    $ad_open(get_permalink($ad_child));
    $ad_unrelated = BitStream_Shortcodes::is_bitstream_request();
    assert_test("Addresses: pages under the feed page open, at every depth and with page numbers", $ad_open(get_permalink($ad_child))['id'] === $ad_child && $ad_open(get_permalink($ad_deep))['id'] === $ad_deep && $ad_paged['id'] === $ad_child && (int) ($ad_paged['vars']['paged'] ?? 0) === 2, wp_json_encode($ad_paged['vars']));
    assert_test("Addresses: such a page does not load BitStream", !$ad_unrelated);
    $ad_cat = wp_insert_term('journal-' . $ad_id, 'category');
    $ad_news = $ad_post(['post_type' => 'post', 'post_name' => 'hello-' . $ad_id, 'post_category' => [$ad_cat['term_id']]]);
    $ad_structure('/%category%/%postname%/');
    assert_test("Addresses: posts of a category with the feed's name open, and so do bits", get_permalink($ad_news) === $ad_base . 'hello-' . $ad_id . '/' && $ad_open(get_permalink($ad_news))['id'] === $ad_news && $ad_open(get_permalink($ad_bit))['id'] === $ad_bit);
    $ad_structure('/journal-' . $ad_id . '/%postname%/');
    assert_test("Addresses: posts and bits can share one start", $ad_open(get_permalink($ad_news))['id'] === $ad_news && $ad_open(get_permalink($ad_bit))['id'] === $ad_bit, wp_json_encode($ad_open(get_permalink($ad_bit))['vars']));
    $ad_structure('/blog/%postname%/');
    assert_test("Addresses: the start of post addresses is not added to bits; links that had it redirect", get_permalink($ad_bit) === $ad_base . $ad_slug . '/' && $ad_open(home_url('/blog/bitstream/' . $ad_slug . '/'))['to'] === get_permalink($ad_bit) && $ad_open(home_url('/blog/journal-' . $ad_id . '/' . $ad_slug . '/'))['to'] === get_permalink($ad_bit));

    // Other permalink settings.
    $ad_structure('/index.php/%year%/%postname%/');
    assert_test("Addresses: servers that need index.php in addresses work", strpos(get_permalink($ad_bit), home_url('/index.php/journal-')) === 0 && $ad_open(get_permalink($ad_bit))['id'] === $ad_bit && BitStream_Addresses::url('feed') === home_url('/index.php/journal-' . $ad_id . '/feed/') && $ad_open(BitStream_Addresses::url('feed'))['feed'] === 'all', get_permalink($ad_bit) . ' ' . BitStream_Addresses::url('feed'));
    $ad_structure('');
    assert_test("Addresses: plain permalinks work, and keep the former addresses for later", BitStream_Addresses::url('feed/bits') === home_url('/?bitstream_feed=bits') && $ad_open(BitStream_Addresses::url('new-bit'))['action'] === 'new-bit' && $ad_open(get_permalink($ad_bit))['id'] === $ad_bit && BitStream_Addresses::base() === 'journal-' . $ad_id);
    $ad_structure('/%postname%/');

    // Only a move of the feed itself moves the addresses.
    $ad_second = $ad_post(['post_name' => 'second-' . $ad_id, 'post_content' => '[bitstream]']);
    $ad_post(['post_type' => 'post', 'post_name' => 'third-' . $ad_id, 'post_content' => '[bitstream]']);
    $ad_load();
    assert_test("Addresses: another page or post with the feed does not move them", BitStream_Shortcodes::get_feed_page_url() === $ad_base && BitStream_Addresses::base() === 'journal-' . $ad_id, BitStream_Shortcodes::get_feed_page_url());
    update_option('show_on_front', 'page');
    update_option('page_on_front', $ad_feed);
    $ad_load();
    assert_test("Addresses: with the feed on the front page, the rest keeps its address and offline use covers the site", BitStream_Shortcodes::get_feed_page_url() === home_url('/') && get_permalink($ad_bit) === $ad_base . $ad_slug . '/' && BitStream_PWA_Manager::service_worker_scopes() === ['/', '/journal-' . $ad_id . '/'], implode(' ', BitStream_PWA_Manager::service_worker_scopes()));
    update_option('show_on_front', $ad_saved['show_on_front']);
    update_option('page_on_front', $ad_saved['page_on_front']);

    // Letters outside English.
    wp_update_post(['ID' => $ad_feed, 'post_name' => 'заметки-' . $ad_id]);
    $ad_load();
    assert_test("Addresses: a page address in another alphabet works", $ad_open(get_permalink($ad_bit))['id'] === $ad_bit && $ad_open(BitStream_Addresses::url('feed'))['feed'] === 'all' && $ad_open(get_permalink($ad_feed))['id'] === $ad_feed && strpos(BitStream_Addresses::url('feed'), get_permalink($ad_feed)) === 0, get_permalink($ad_bit) . ' ' . BitStream_Addresses::url('feed'));

    // A feed the page's text does not show (page builders) is remembered when it is displayed.
    global $wpdb;
    $ad_holders = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('page', 'post') AND post_status = 'publish' AND post_content LIKE '%[bitstream%'");
    $wpdb->query("UPDATE {$wpdb->posts} SET post_status = 'bs-test-hidden' WHERE ID IN (" . implode(',', array_map('intval', $ad_holders)) . ')');
    $ad_builder = $ad_post(['post_name' => 'built-' . $ad_id, 'post_content' => 'made elsewhere']);
    update_option('bitstream_feed_page_id', 0);
    BitStream_Shortcodes::clear_feed_page_url_cache();
    $ad_open(get_permalink($ad_builder));
    the_post();
    do_shortcode('[bitstream]');
    BitStream_Shortcodes::clear_feed_page_url_cache($ad_builder); // the page is saved again
    $ad_load();
    $ad_learned = BitStream_Addresses::base();
    $wpdb->query("UPDATE {$wpdb->posts} SET post_status = 'publish' WHERE post_status = 'bs-test-hidden'");
    foreach ($ad_holders as $ad_holder) {
        clean_post_cache((int) $ad_holder);
    }
    assert_test("Addresses: a feed added by a page builder is found when it is shown", $ad_learned === 'built-' . $ad_id, $ad_learned);
} finally {
    $wpdb->query("UPDATE {$wpdb->posts} SET post_status = 'publish' WHERE post_status = 'bs-test-hidden'");
    foreach (array_reverse($ad_posts) as $ad_p) {
        wp_delete_post($ad_p, true);
    }
    if (!empty($ad_cat['term_id'])) {
        wp_delete_term($ad_cat['term_id'], 'category');
    }
    [$_SERVER, $_GET, $GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query']] = $ad_state;
    foreach ($ad_saved as $ad_name => $ad_value) {
        $ad_value === false ? delete_option($ad_name) : update_option($ad_name, $ad_value);
    }
    $ad_rewrite->init();
    BitStream_Shortcodes::clear_feed_page_url_cache();
    $ad_load();
    $ad_rewrite->extra_rules_top = $ad_rules_top;
    update_option('rewrite_rules', $ad_saved['rewrite_rules']);
}
assert_test("Addresses: the site is back at its own", get_option('bitstream_url_bases') === $ad_saved['bitstream_url_bases'] && get_option('permalink_structure') === $ad_saved['permalink_structure']);

// Nothing else may write an address with BitStream's default base in it.
$ad_written = [];
$ad_files = glob(BITSTREAM_PLUGIN_PATH . '*.{php,js,json}', GLOB_BRACE);
foreach (['includes', 'assets/js'] as $ad_folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BITSTREAM_PLUGIN_PATH . $ad_folder, FilesystemIterator::SKIP_DOTS)) as $ad_file) {
        $ad_files[] = $ad_file->getPathname();
    }
}
foreach ($ad_files as $ad_file) {
    $ad_name = substr($ad_file, strlen(BITSTREAM_PLUGIN_PATH));
    foreach (file($ad_file) as $ad_n => $ad_line) {
        // Not addresses of pages: the plugin's and its styles' folders, its GitHub page, the REST namespace.
        $ad_line = preg_replace('#(plugins|css)/bitstream|github\.com/[\w-]+/bitstream|bitstream/v1#i', '', $ad_line);
        if (preg_match('#[\'"^/]bitstream/(?!rebit-url)#', $ad_line)) {
            $ad_written[] = $ad_name . ':' . ($ad_n + 1);
        }
    }
}
assert_test("Addresses: no file writes /bitstream/ itself", !$ad_written, implode(', ', $ad_written));
echo "\n";

// Plugin Check: nothing is hidden from it (no "phpcs:ignore" comments), and what replaced direct calls.
echo "Testing the Plugin Check fixes...\n";
$pk_silenced = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BITSTREAM_PLUGIN_PATH . 'includes', FilesystemIterator::SKIP_DOTS)) as $pk_file) {
    if ($pk_file->getExtension() === 'php' && preg_match('/phpcs:|@codingStandards/', (string) file_get_contents($pk_file->getPathname()))) {
        $pk_silenced[] = $pk_file->getFilename();
    }
}
assert_test("Plugin Check: no warning is silenced with a comment", $pk_silenced === [], implode(', ', $pk_silenced));

$pk_to = null;
$pk_catch = static function ($location) use (&$pk_to) { $pk_to = $location; return false; }; // false: send no header
add_filter('wp_redirect', $pk_catch);
BitStream_Redirect::to('https://login.example.org/x', 'https://login.example.org/');
$pk_trusted = $pk_to;
BitStream_Redirect::to('https://evil.example.net/x', 'https://login.example.org/');
$pk_foreign = $pk_to;
wp_safe_redirect('https://login.example.org/x');
$pk_after = $pk_to;
remove_filter('wp_redirect', $pk_catch);
assert_test("Redirects: only the trusted address's host is accepted, and only for that redirect", $pk_trusted === 'https://login.example.org/x' && strpos($pk_foreign, 'evil') === false && strpos($pk_after, 'login.example.org') === false, wp_json_encode([$pk_trusted, $pk_foreign, $pk_after]));

$pk_cookie = $_COOKIE;
$_COOKIE = [];
wp_set_current_user(0);
apply_filters('wp_login_errors', new WP_Error('loggedout', 'x', 'message'), '');
$pk_purge = bs_out(['BitStream_PWA_Manager', 'print_cache_purge_script']);
apply_filters('wp_login_errors', new WP_Error(), '');
$pk_no_purge = bs_out(['BitStream_PWA_Manager', 'print_cache_purge_script']);
$_COOKIE = $pk_cookie;
assert_test("Login page: cached pages are cleared on the logged-out message only", strpos($pk_purge, 'caches.delete') !== false && $pk_no_purge === '');

kses_remove_filters(); // as an administrator, who may save any HTML
$pk_bit = wp_insert_post(['post_type' => 'bit', 'post_status' => 'publish', 'post_title' => 'pk', 'post_content' => 'Hi <script>alert(1)</script><form action="/x"><input name="a"></form><iframe src="https://example.com/embed"></iframe><img src="https://example.com/a.jpg" srcset="https://example.com/a.jpg 1x" alt="">']);
$pk_card = bs_out(['BitStream_Content_Display', 'print_nested_quoted_card'], $pk_bit, 0);
wp_delete_post($pk_bit, true);
assert_test("Quoted cards: scripts and forms are stripped, embeds and responsive images kept", strpos($pk_card, '<script') === false && strpos($pk_card, 'alert(1)') === false && strpos($pk_card, '<form') === false && strpos($pk_card, '<iframe') !== false && strpos($pk_card, 'srcset=') !== false, $pk_card);


echo "\n";

// -----------------------------------------------------------------------------
// Licence and readme (what WordPress.org reads must match the plugin header)
// -----------------------------------------------------------------------------
echo "Licence and readme:\n";
$lr_header = get_file_data(BITSTREAM_PLUGIN_PATH . 'bitstream.php', ['Version' => 'Version', 'Requires at least' => 'Requires at least', 'Requires PHP' => 'Requires PHP', 'License' => 'License', 'License URI' => 'License URI']);
$lr_readme = (string) @file_get_contents(BITSTREAM_PLUGIN_PATH . 'readme.txt');
$lr_field = function ($name) use ($lr_readme) {
    return preg_match('/^' . preg_quote($name, '/') . ':[ \t]*(.+)$/m', $lr_readme, $m) ? trim($m[1]) : '';
};
assert_test("Licence: the plugin header says GPL-2.0-or-later", $lr_header['License'] === 'GPL-2.0-or-later');
assert_test("Licence: LICENSE holds the GPL version 2 text", (bool) preg_match('/GNU GENERAL PUBLIC LICENSE\s+Version 2, June 1991/', (string) @file_get_contents(BITSTREAM_PLUGIN_PATH . 'LICENSE')));
assert_test("Readme: Stable tag is the plugin version", $lr_field('Stable tag') === $lr_header['Version'], 'Found: ' . $lr_field('Stable tag'));
foreach (['Requires at least', 'Requires PHP', 'License', 'License URI'] as $lr_name) {
    assert_test("Readme: {$lr_name} matches the plugin header", $lr_header[$lr_name] !== '' && $lr_field($lr_name) === $lr_header[$lr_name], 'Found: ' . $lr_field($lr_name));
}
assert_test("Readme: at most 5 tags", $lr_field('Tags') !== '' && count(explode(',', $lr_field('Tags'))) <= 5);
$lr_short = preg_match('/^License URI:.*\n\n(.+)\n\n== Description ==/m', $lr_readme, $lr_m) ? $lr_m[1] : '';
assert_test("Readme: short description of at most 150 characters", $lr_short !== '' && strlen($lr_short) <= 150, 'Length: ' . strlen($lr_short));
assert_test("Readme: external services are disclosed", strpos($lr_readme, '== External services ==') !== false);
$lr_services = preg_match('/^### External Services$(.+?)^### /ms', (string) @file_get_contents(BITSTREAM_PLUGIN_PATH . 'README.md'), $lr_m) ? $lr_m[1] : '';
preg_match_all('/`((?:[a-z0-9-]+\.)+[a-z]{2,})(?:\/[^`]*)?`/', $lr_services, $lr_m);
$lr_missing = array_filter(array_unique($lr_m[1]), function ($lr_host) use ($lr_readme) {
    return strpos($lr_readme, $lr_host) === false;
});
assert_test("Readme: every service host in README.md is in readme.txt", count($lr_m[1]) > 10 && !$lr_missing, 'Missing: ' . implode(', ', $lr_missing));
$lr_shots = preg_match('/^== Screenshots ==$(.+?)^== /ms', $lr_readme, $lr_m) ? preg_match_all('/^\d+\. /m', $lr_m[1]) : 0;
assert_test("Readme: one caption per screenshot", $lr_shots > 0 && $lr_shots === count(glob(BITSTREAM_PLUGIN_PATH . '.wordpress-org/screenshot-*.png')), 'Captions: ' . $lr_shots);
$lr_ignored = array_map('trim', (array) @file(BITSTREAM_PLUGIN_PATH . '.distignore'));
assert_test("Licence and readme ship in the release zip", !array_intersect(['/LICENSE', 'LICENSE', '/readme.txt', 'readme.txt', '*.txt'], $lr_ignored));
echo "\n";

// Theme fit: only Twenty Twenty-One needs BitStream's buttons marked as having their own colours.
$tc_script = static function ($mark, $page) {
    $mark_filter = static function () use ($mark) { return $mark; };
    $page_filter = static function () use ($page) { return $page; };
    add_filter('bitstream_mark_button_colors', $mark_filter);
    add_filter('bitstream_is_bitstream_request', $page_filter);
    ob_start();
    BitStream_Theme_Compat::print_button_colours_script();
    $out = ob_get_clean();
    remove_filter('bitstream_mark_button_colors', $mark_filter);
    remove_filter('bitstream_is_bitstream_request', $page_filter);
    return $out;
};
assert_test("Theme fit: buttons are marked only when the theme needs it, and only on BitStream pages", strpos($tc_script(true, true), 'has-background') !== false && $tc_script(false, true) === '' && $tc_script(true, false) === '');
$tc_rem = array_filter(array_merge(glob(BITSTREAM_PLUGIN_PATH . 'assets/css/*.css'), glob(BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream/*.css')), static function ($file) {
    $css = str_replace('--bitstream-rem: max(1rem, 16px);', '', preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file)));
    return (bool) preg_match('/\d+rem\b/', $css);
});
assert_test("Theme fit: no stylesheet uses a plain rem, which some themes shrink", !$tc_rem, implode(', ', array_map('basename', $tc_rem)));
$tc_feed = do_shortcode('[bitstream]');
assert_test("Theme fit: the feed asks for the theme's wide width and is measured before it is painted", strpos($tc_feed, 'class="bitstream-feed-layout alignwide" data-three-column-min="' . BitStream_Theme_Compat::THREE_COLUMN_MIN_WIDTH . '"><script') !== false);
echo "\n";

// -----------------------------------------------------------------------------
// Summary
// -----------------------------------------------------------------------------
echo "=======================================================\n";
echo " Test Results: Passed: {$passed}, Failed: {$failed}\n";
echo "=======================================================\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
