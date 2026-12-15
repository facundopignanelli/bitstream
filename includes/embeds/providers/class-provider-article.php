<?php
/**
 * Blog posts and articles.
 *
 * - Posts on this site are built from WordPress itself (and kept in sync when rendered).
 * - Medium posts come from the author's or publication's public RSS feed (Medium refuses
 *   direct page requests from servers).
 * - Any other page is read once: WordPress sites are recognised by the REST API link they
 *   print on posts (author, featured image and excerpt come from /wp-json/wp/v2/posts/{id});
 *   Blogger, Ghost, Substack, WordPress.com and news sites by their article metadata
 *   (Open Graph `article`, JSON-LD Article / BlogPosting / NewsArticle).
 *
 * Pages that aren't articles return null and stay plain link cards.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Embed_Provider_Article extends BitStream_Embed_Provider
{
    const ARTICLE_TYPES = ['article', 'blogposting', 'newsarticle', 'techarticle', 'scholarlyarticle', 'reportagenewsarticle', 'analysisnewsarticle', 'opinionnewsarticle', 'reviewnewsarticle', 'socialmediaposting', 'liveblogposting'];
    const WORDS_PER_MINUTE = 225;

    /**
     * Medium posts and posts on this site. Other blogs are found by reading the page
     * (see BitStream_Embeds::fetch_card()).
     */
    public static function matches($url)
    {
        return self::is_medium($url) || self::local_post_id($url) > 0;
    }

    public static function fetch($url)
    {
        $id = self::local_post_id($url);
        if ($id > 0) {
            return self::local_card($id);
        }
        if (self::is_medium($url)) {
            return self::fetch_medium($url);
        }
        return null;
    }

    // ---------------------------------------------------------------------
    // Posts on this site
    // ---------------------------------------------------------------------

    /**
     * Id of a published, public blog post on this site the URL points to, or 0.
     */
    public static function local_post_id($url)
    {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host || strtolower($host) !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) {
            return 0;
        }
        $id = (int) url_to_postid($url);
        return $id > 0 && self::is_public_post($id) ? $id : 0;
    }

    public static function is_public_post($post_id)
    {
        $post = get_post($post_id);
        /**
         * Post types shared as blog posts when linked from a rebit (default: posts).
         *
         * @param string[] $types
         */
        $types = (array) apply_filters('bitstream_article_post_types', ['post']);
        return $post
            && in_array($post->post_type, $types, true)
            && $post->post_status === 'publish'
            && $post->post_password === '';
    }

    /**
     * Card for a post on this site.
     */
    public static function local_card($post_id)
    {
        if (!self::is_public_post($post_id)) {
            return null;
        }
        $post = get_post($post_id);
        $card = [
            'provider'   => 'article',
            'type'       => 'article',
            'network'    => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'url'        => get_permalink($post),
            'title'      => wp_strip_all_tags(html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8')),
            'text'       => self::excerpt(has_excerpt($post) ? $post->post_excerpt : self::html_text(strip_shortcodes($post->post_content))),
            'created_at' => (int) get_post_time('U', true, $post),
            'author'     => [
                'name'   => get_the_author_meta('display_name', $post->post_author),
                'avatar' => (string) get_avatar_url($post->post_author, ['size' => 96]),
                'url'    => get_author_posts_url($post->post_author),
            ],
            'site_icon'  => (string) get_site_icon_url(64),
            'minutes'    => self::minutes($post->post_content),
            'label'      => __('shared a blog post', 'bitstream'),
            'icon'       => 'fa-brands fa-wordpress',
            'local_post' => (int) $post_id,
            'via'        => 'local',
        ];
        $thumb_id = get_post_thumbnail_id($post);
        if ($thumb_id) {
            $img = wp_get_attachment_image_src($thumb_id, 'large');
            if ($img) {
                $card['media'] = [[
                    'type'   => 'image',
                    'url'    => $img[0],
                    'width'  => (int) $img[1],
                    'height' => (int) $img[2],
                    'alt'    => (string) get_post_meta($thumb_id, '_wp_attachment_image_alt', true),
                ]];
            }
        }
        return $card;
    }

    // ---------------------------------------------------------------------
    // Medium
    // ---------------------------------------------------------------------

    public static function is_medium($url)
    {
        $host = BitStream_Embeds::host($url);
        return ($host === 'medium.com' || substr($host, -11) === '.medium.com') && self::medium_post_id($url) !== '';
    }

    /**
     * Medium's post id: the hex suffix of the slug, or /p/{id}.
     */
    public static function medium_post_id($url)
    {
        $path = rtrim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        if (preg_match('#(?:^|/|-)([0-9a-f]{10,16})$#', $path, $m)) {
            return $m[1];
        }
        return '';
    }

    /**
     * RSS feeds that may list a Medium post: the user's or publication's feed.
     */
    public static function medium_feeds($url)
    {
        $host = BitStream_Embeds::host($url);
        $parts = array_values(array_filter(explode('/', trim((string) wp_parse_url($url, PHP_URL_PATH), '/'))));
        $feeds = [];
        if ($host !== 'medium.com') {
            $feeds[] = 'https://' . $host . '/feed';
            $feeds[] = 'https://medium.com/feed/@' . rawurlencode(substr($host, 0, -11));
        } elseif (count($parts) >= 2 && $parts[0] !== 'p') {
            $feeds[] = 'https://medium.com/feed/' . (strpos($parts[0], '@') === 0 ? '@' . rawurlencode(substr($parts[0], 1)) : rawurlencode($parts[0]));
        }
        return $feeds;
    }

    private static function fetch_medium($url)
    {
        $id = self::medium_post_id($url);
        foreach (self::medium_feeds($url) as $feed) {
            $xml = BitStream_Embeds::http_get($feed, ['headers' => ['Accept' => 'application/rss+xml, application/xml']]);
            $card = $xml ? self::parse_medium_feed($xml, $id) : null;
            if ($card) {
                return $card;
            }
        }
        // Older posts drop out of the feed: keep a Medium card with the title from the URL.
        return self::medium_fallback($url);
    }

    /**
     * Medium RSS feed → card for the post with the given id (null if it isn't listed).
     */
    public static function parse_medium_feed($xml, $post_id)
    {
        if (!preg_match_all('#<item>(.*?)</item>#s', $xml, $items)) {
            return null;
        }
        $channel_title = self::xml_text($xml, 'title');
        $channel_image = preg_match('#<image>.*?<url>(.*?)</url>#s', $xml, $im) ? trim(self::cdata($im[1])) : '';
        $user_feed = stripos($channel_title, 'Stories by ') === 0;

        foreach ($items[1] as $item) {
            $guid = self::xml_text($item, 'guid');
            $link = self::xml_text($item, 'link');
            if (!in_array($post_id, [basename($guid), self::medium_post_id(strtok($link, '?'))], true)) {
                continue;
            }
            $content = self::xml_text($item, 'content:encoded');
            $card = [
                'provider'   => 'article',
                'type'       => 'article',
                'network'    => $user_feed ? 'Medium' : trim(preg_replace('/\s+-\s+Medium$/', '', $channel_title)),
                'url'        => strtok($link, '?'),
                'title'      => self::xml_text($item, 'title'),
                // Headings and link-only paragraphs make poor excerpts.
                'text'       => self::excerpt(self::html_text(preg_replace('#<h[1-6]\b.*?</h[1-6]>|<p>\s*<a\b[^>]*>.*?</a>\s*</p>#is', ' ', $content))),
                'created_at' => BitStream_Embeds::to_timestamp(self::xml_text($item, 'pubDate')),
                'author'     => [
                    'name'   => self::xml_text($item, 'dc:creator'),
                    'avatar' => $user_feed ? $channel_image : '',
                ],
                'site_icon'  => $user_feed ? '' : $channel_image,
                'minutes'    => self::minutes($content),
                'label'      => __('shared a blog post', 'bitstream'),
                'icon'       => 'fa-brands fa-medium',
                'via'        => 'medium-rss',
            ];
            if (preg_match('#<img[^>]+src="([^"]+)"#i', $content, $img)) {
                $card['media'] = [['type' => 'image', 'url' => html_entity_decode($img[1])]];
            }
            return $card;
        }
        return null;
    }

    /**
     * Minimal Medium card when the post isn't in a feed: title from the URL slug.
     */
    public static function medium_fallback($url)
    {
        $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        $slug = preg_replace('#-[0-9a-f]{10,16}$#', '', basename($path));
        if ($slug === '' || preg_match('#^[0-9a-f]{10,16}$#', $slug)) {
            return null;
        }
        $parts = explode('/', $path);
        $author = strpos($parts[0], '@') === 0 ? $parts[0] : '';
        $host = BitStream_Embeds::host($url);
        if ($author === '' && $host !== 'medium.com') {
            $author = '@' . substr($host, 0, -11);
        }
        return [
            'provider' => 'article',
            'type'     => 'article',
            'network'  => 'Medium',
            'url'      => strtok($url, '?'),
            'title'    => ucfirst(str_replace('-', ' ', urldecode($slug))),
            'author'   => ['handle' => $author],
            'label'    => __('shared a blog post', 'bitstream'),
            'icon'     => 'fa-brands fa-medium',
            'via'      => 'medium-url',
        ];
    }

    // ---------------------------------------------------------------------
    // Any blog or news page
    // ---------------------------------------------------------------------

    /**
     * Card for a page that describes itself as an article, or null.
     *
     * @param string $url  Page URL.
     * @param string $html Page HTML (already fetched).
     * @param bool   $rest Load author / featured image from the WordPress REST API when the page links to it.
     */
    public static function from_page($url, $html, $rest = true)
    {
        $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        if ($path === '' || !is_string($html) || $html === '') {
            return null; // Home pages aren't articles, whatever their metadata says.
        }
        $end = stripos($html, '</head>');
        $head = $end ? substr($html, 0, $end) : substr($html, 0, 200000);
        $meta = self::meta_tags($head);
        $ld = self::json_ld_article($html);
        $wp_api = self::wp_rest_link($head, $url);

        $og_type = strtolower($meta['og:type'] ?? '');
        if ($og_type !== 'article' && !$ld && $wp_api === '') {
            return null;
        }

        $platform = self::platform($url, $head, $meta, $wp_api);
        $ld_type = strtolower((string) ($ld['@type'] ?? ''));
        $blog = in_array($platform, ['wordpress', 'blogger', 'ghost', 'substack', 'medium'], true)
            && ($ld_type !== 'newsarticle' || $platform === 'substack');

        $author_name = self::ld_name($ld['author'] ?? null);
        if ($author_name === '') {
            $author_name = self::twitter_data($meta, ['written by', 'author']);
        }
        if ($author_name === '' && !empty($meta['author']) && !preg_match('#^https?://#', $meta['author'])) {
            $author_name = $meta['author'];
        }
        if ($author_name === '' && !empty($meta['article:author']) && !preg_match('#^https?://#', $meta['article:author'])) {
            $author_name = $meta['article:author'];
        }

        $published = $meta['article:published_time'] ?? ($ld['datePublished'] ?? '');
        if ($published === '') {
            $published = self::itemprop_date($html);
        }

        $title = $meta['og:title'] ?? ($ld['headline'] ?? ($meta['twitter:title'] ?? ''));
        if ($title === '' && preg_match('#<title[^>]*>(.*?)</title>#is', $head, $t)) {
            $title = $t[1];
        }

        $card = [
            'provider'   => 'article',
            'type'       => 'article',
            'network'    => $meta['og:site_name'] ?? self::ld_name($ld['publisher'] ?? null),
            'url'        => self::absolute($meta['og:url'] ?? '', $url) ?: $url,
            'title'      => self::clean($title),
            'text'       => self::excerpt(self::clean($meta['og:description'] ?? ($ld['description'] ?? ($meta['description'] ?? '')))),
            'created_at' => BitStream_Embeds::to_timestamp($published),
            'author'     => ['name' => self::clean($author_name), 'avatar' => self::ld_image($ld['author'] ?? null)],
            'site_icon'  => self::site_icon($head, $url),
            'minutes'    => self::reading_minutes($meta, $ld),
            'label'      => $blog ? __('shared a blog post', 'bitstream') : __('shared an article', 'bitstream'),
            'icon'       => self::platform_icon($platform),
            'via'        => $platform,
        ];
        if ($card['network'] === '') {
            $card['network'] = BitStream_Embeds::host($url);
        }
        // Only keep the page's URL when it's the same site (some pages advertise a canonical elsewhere).
        if (BitStream_Embeds::host($card['url']) !== BitStream_Embeds::host($url)) {
            $card['url'] = $url;
        }

        $image = self::absolute($meta['og:image'] ?? ($meta['og:image:url'] ?? ($meta['twitter:image'] ?? self::ld_image($ld['image'] ?? null))), $url);
        if ($image !== '') {
            $card['media'] = [[
                'type'   => 'image',
                'url'    => $image,
                'width'  => (int) ($meta['og:image:width'] ?? 0),
                'height' => (int) ($meta['og:image:height'] ?? 0),
                'alt'    => self::clean($meta['og:image:alt'] ?? ''),
            ]];
        }

        if ($wp_api !== '' && $rest) {
            $data = BitStream_Embeds::http_get_json(add_query_arg('_embed', 'author,wp:featuredmedia', $wp_api));
            if (is_array($data)) {
                $card = self::apply_wp_post($card, $data);
            }
        }

        return $card['title'] !== '' ? $card : null;
    }

    /**
     * Merge a WordPress REST API post (with _embed) into a card.
     */
    public static function apply_wp_post(array $card, array $data)
    {
        if (empty($data['id']) || !isset($data['title']['rendered'])) {
            return $card;
        }
        $title = self::clean($data['title']['rendered']);
        if ($title !== '') {
            $card['title'] = $title;
        }
        $excerpt = self::excerpt(self::html_text((string) ($data['excerpt']['rendered'] ?? '')));
        if ($excerpt !== '' && empty($data['excerpt']['protected'])) {
            $card['text'] = $excerpt;
        }
        if (!empty($data['date_gmt'])) {
            $card['created_at'] = BitStream_Embeds::to_timestamp($data['date_gmt'] . 'Z');
        }
        if (!empty($data['link']) && BitStream_Embeds::host($data['link']) === BitStream_Embeds::host($card['url'])) {
            $card['url'] = (string) $data['link'];
        }
        if (!empty($data['content']['rendered']) && empty($data['content']['protected'])) {
            $card['minutes'] = self::minutes((string) $data['content']['rendered']);
        }
        $author = $data['_embedded']['author'][0] ?? null;
        if (is_array($author) && !empty($author['name'])) {
            $card['author'] = [
                'name'   => (string) $author['name'],
                'avatar' => (string) ($author['avatar_urls']['96'] ?? ($author['avatar_urls']['48'] ?? '')),
                'url'    => (string) ($author['link'] ?? ''),
            ];
        }
        $media = $data['_embedded']['wp:featuredmedia'][0] ?? null;
        if (is_array($media) && !empty($media['source_url'])) {
            $size = $media['media_details']['sizes']['large'] ?? null;
            $card['media'] = [[
                'type'   => 'image',
                'url'    => (string) ($size['source_url'] ?? $media['source_url']),
                'width'  => (int) ($size['width'] ?? ($media['media_details']['width'] ?? 0)),
                'height' => (int) ($size['height'] ?? ($media['media_details']['height'] ?? 0)),
                'alt'    => (string) ($media['alt_text'] ?? ''),
            ]];
        }
        $card['icon'] = 'fa-brands fa-wordpress';
        $card['via'] = 'wordpress';
        return $card;
    }

    // ---------------------------------------------------------------------
    // Page parsing helpers
    // ---------------------------------------------------------------------

    /**
     * <meta> tags keyed by lower-case property / name / itemprop (first occurrence wins).
     */
    public static function meta_tags($head)
    {
        $out = [];
        if (!preg_match_all('#<meta\b[^>]*>#i', $head, $tags)) {
            return $out;
        }
        foreach ($tags[0] as $tag) {
            $attrs = self::attributes($tag);
            $key = strtolower($attrs['property'] ?? ($attrs['name'] ?? ($attrs['itemprop'] ?? '')));
            if ($key !== '' && isset($attrs['content']) && !isset($out[$key])) {
                $out[$key] = trim($attrs['content']);
            }
        }
        return $out;
    }

    private static function attributes($tag)
    {
        $attrs = [];
        if (preg_match_all('#([a-zA-Z][a-zA-Z0-9:_-]*)\s*=\s*("([^"]*)"|\'([^\']*)\')#', $tag, $m, PREG_SET_ORDER)) {
            foreach ($m as $a) {
                $attrs[strtolower($a[1])] = html_entity_decode(isset($a[4]) ? $a[4] : $a[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $attrs;
    }

    /**
     * First JSON-LD node that is an article, with @id references to authors / images resolved.
     */
    public static function json_ld_article($html)
    {
        if (!preg_match_all('#<script\b[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $html, $scripts)) {
            return null;
        }
        foreach ($scripts[1] as $json) {
            $data = json_decode(trim($json), true);
            if (!is_array($data)) {
                continue;
            }
            $nodes = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : (self::is_list($data) ? $data : [$data]);
            $by_id = [];
            foreach ($nodes as $node) {
                if (is_array($node) && !empty($node['@id']) && is_string($node['@id'])) {
                    $by_id[$node['@id']] = $node;
                }
            }
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $types = array_map('strtolower', array_filter((array) ($node['@type'] ?? []), 'is_string'));
                $match = array_values(array_intersect($types, self::ARTICLE_TYPES));
                if (!$match) {
                    continue;
                }
                $node['@type'] = $match[0];
                foreach (['author', 'publisher', 'image'] as $key) {
                    $node[$key] = self::ld_resolve($node[$key] ?? null, $by_id);
                }
                return $node;
            }
        }
        return null;
    }

    private static function ld_resolve($value, array $by_id)
    {
        if (is_array($value) && self::is_list($value)) {
            $value = $value[0] ?? null;
        }
        if (is_array($value) && count($value) === 1 && isset($value['@id']) && isset($by_id[$value['@id']])) {
            return $by_id[$value['@id']];
        }
        return $value;
    }

    private static function ld_name($value)
    {
        if (is_string($value)) {
            return preg_match('#^https?://#', $value) ? '' : $value;
        }
        return is_array($value) && isset($value['name']) && is_string($value['name']) ? $value['name'] : '';
    }

    private static function ld_image($value)
    {
        if (is_array($value) && self::is_list($value)) {
            $value = $value[0] ?? '';
        }
        if (is_array($value)) {
            $value = $value['url'] ?? ($value['contentUrl'] ?? ($value['image']['url'] ?? ($value['image'] ?? '')));
        }
        return is_string($value) ? $value : '';
    }

    /**
     * Value of a twitter:dataN tag whose twitter:labelN matches one of the labels (Yoast, Ghost).
     */
    private static function twitter_data(array $meta, array $labels)
    {
        for ($i = 1; $i <= 4; $i++) {
            $label = strtolower($meta['twitter:label' . $i] ?? '');
            foreach ($labels as $l) {
                if ($label !== '' && strpos($label, $l) !== false && !empty($meta['twitter:data' . $i])) {
                    return $meta['twitter:data' . $i];
                }
            }
        }
        return '';
    }

    private static function reading_minutes(array $meta, $ld)
    {
        $value = self::twitter_data($meta, ['reading time']);
        if ($value !== '' && preg_match('/(\d+)/', $value, $m)) {
            return (int) $m[1];
        }
        if (!empty($ld['timeRequired']) && is_string($ld['timeRequired']) && preg_match('/PT(?:(\d+)H)?(?:(\d+)M)?/i', $ld['timeRequired'], $m)) {
            return (int) ($m[1] ?? 0) * 60 + (int) ($m[2] ?? 0);
        }
        return 0;
    }

    /**
     * Blogger's itemprop="datePublished" element (no article:published_time there).
     */
    private static function itemprop_date($html)
    {
        if (!preg_match('#<[a-z]+\b[^>]*itemprop=["\']datePublished["\'][^>]*>([^<]*)#i', $html, $m)) {
            return '';
        }
        $attrs = self::attributes($m[0]);
        foreach (['content', 'datetime', 'title'] as $a) {
            if (!empty($attrs[$a]) && strtotime($attrs[$a])) {
                return $attrs[$a];
            }
        }
        return trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
    }

    /**
     * The page's WordPress REST API post link (same site only), or ''.
     */
    public static function wp_rest_link($head, $url)
    {
        if (!preg_match_all('#<link\b[^>]*>#i', $head, $links)) {
            return '';
        }
        foreach ($links[0] as $tag) {
            $a = self::attributes($tag);
            $href = $a['href'] ?? '';
            if (strtolower($a['rel'] ?? '') !== 'alternate' || stripos($a['type'] ?? '', 'application/json') === false) {
                continue;
            }
            if (!preg_match('#/wp/v2/posts/\d+#', urldecode($href))) {
                continue;
            }
            $href = self::absolute($href, $url);
            return BitStream_Embeds::host($href) === BitStream_Embeds::host($url) ? $href : '';
        }
        return '';
    }

    /**
     * Blogging platform behind a page: wordpress, blogger, ghost, substack or '' (unknown).
     */
    public static function platform($url, $head, array $meta, $wp_api = '')
    {
        $host = BitStream_Embeds::host($url);
        $generator = strtolower($meta['generator'] ?? '');
        if ($wp_api !== '' || strpos($generator, 'wordpress') === 0 || stripos($head, 'https://api.w.org/') !== false) {
            return 'wordpress';
        }
        if ($generator === 'blogger' || substr($host, -13) === '.blogspot.com') {
            return 'blogger';
        }
        if (strpos($generator, 'ghost') === 0) {
            return 'ghost';
        }
        if (substr($host, -13) === '.substack.com' || stripos($head, 'substackcdn.com') !== false) {
            return 'substack';
        }
        return '';
    }

    public static function platform_icon($platform)
    {
        $icons = [
            'wordpress' => 'fa-brands fa-wordpress',
            'blogger'   => 'fa-brands fa-blogger-b',
            'medium'    => 'fa-brands fa-medium',
        ];
        return $icons[$platform] ?? 'fa-solid fa-newspaper';
    }

    /**
     * Best small site icon: the smallest declared icon of at least 32px, else the largest.
     */
    public static function site_icon($head, $url)
    {
        if (!preg_match_all('#<link\b[^>]*>#i', $head, $links)) {
            return '';
        }
        $best = '';
        $best_size = 0;
        foreach ($links[0] as $tag) {
            $a = self::attributes($tag);
            $rel = strtolower($a['rel'] ?? '');
            if (empty($a['href']) || !preg_match('/(^|\s)(icon|apple-touch-icon)(\s|$)/', $rel)) {
                continue;
            }
            $size = preg_match('/(\d+)x\d+/', $a['sizes'] ?? '', $s) ? (int) $s[1] : (strpos($rel, 'apple') !== false ? 180 : 32);
            if (substr(strtolower(strtok($a['href'], '?')), -4) === '.ico') {
                $size = min($size, 16); // .ico files usually hold only a 16px image browsers scale badly.
            }
            $better = $best === ''
                || ($size >= 32 && ($best_size < 32 || $size < $best_size))
                || ($size < 32 && $best_size < 32 && $size > $best_size);
            if ($better) {
                $best = $a['href'];
                $best_size = $size;
            }
        }
        return $best !== '' ? self::absolute($best, $url) : '';
    }

    // ---------------------------------------------------------------------
    // Text helpers
    // ---------------------------------------------------------------------

    private static function xml_text($xml, $tag)
    {
        return preg_match('#<' . preg_quote($tag, '#') . '(?:\s[^>]*)?>(.*?)</' . preg_quote($tag, '#') . '>#s', $xml, $m)
            ? trim(self::cdata($m[1]))
            : '';
    }

    private static function cdata($value)
    {
        if (preg_match('#^\s*<!\[CDATA\[(.*)\]\]>\s*$#s', $value, $m)) {
            return $m[1];
        }
        return html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * HTML → plain text with paragraphs as spaces.
     */
    private static function html_text($html)
    {
        $html = preg_replace('#<(figure|figcaption|script|style)\b.*?</\1>#is', ' ', (string) $html);
        $html = preg_replace('#<!--.*?-->#s', '', $html);
        $text = wp_strip_all_tags(preg_replace('#<br\s*/?>|</(p|li|h[1-6]|div|blockquote)>#i', ' ', $html));
        return self::clean($text);
    }

    private static function clean($value)
    {
        $value = html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Excerpt up to ~280 characters, cut at a word boundary.
     */
    public static function excerpt($text, $length = 280)
    {
        $text = self::clean($text);
        $text = preg_replace('/\s*(\[(?:…|&hellip;|\.\.\.)\]|Continue reading.*)$/u', '…', $text);
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $cut = mb_substr($text, 0, $length);
        $words = preg_replace('/\s+\S*$/u', '', $cut);
        return rtrim(mb_strlen($words) > $length * 0.6 ? $words : $cut, " \t,.;:") . '…';
    }

    /**
     * Reading time in minutes for HTML content.
     */
    public static function minutes($html)
    {
        $words = preg_match_all('/[^\s<>]+/u', wp_strip_all_tags((string) $html));
        return $words > 0 ? max(1, (int) round($words / self::WORDS_PER_MINUTE)) : 0;
    }

    private static function is_list($value)
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    private static function absolute($href, $base)
    {
        $href = trim((string) $href);
        if ($href === '') {
            return '';
        }
        if (strpos($href, '//') === 0) {
            return 'https:' . $href;
        }
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        return class_exists('WP_Http') ? WP_Http::make_absolute_url($href, $base) : '';
    }
}
