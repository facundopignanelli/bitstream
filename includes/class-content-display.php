<?php
/**
 * BitStream Content Display Handler
 * 
 * Handles content filtering, single bit display, and frontend rendering
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Content_Display
{
    public function __construct()
    {
        add_filter('the_content', [$this, 'display_quoted_content']);
        add_filter('the_content', [$this, 'refresh_media_cache_busters'], 30);
        add_action('save_post_bit', [$this, 'save_rebit_og_data']);
    }
    /**
     * Update any BitStream image cache busters in content to match latest attachment timestamps.
     */
    public function refresh_media_cache_busters($content)
    {
        if (empty($content) || strpos($content, 'wp-image-') === false) {
            return $content;
        }

        // Attribute-order independent: any <img> with a wp-image-ID class and a src.
        return preg_replace_callback('/<img\s+([^>]+)>/i', static function ($matches) {
            $attrs_str = $matches[1];
            if (!preg_match('/class=["\'][^"\']*wp-image-([1-9][0-9]*)/i', $attrs_str, $class_match)
                || !preg_match('/src=["\']([^"\']+)["\']/i', $attrs_str, $src_match)) {
                return $matches[0];
            }

            $url_base = explode('?t=', $src_match[1])[0];
            $latest_buster = get_post_modified_time('U', false, (int) $class_match[1]);
            $new_src_attr = 'src="' . $url_base . '?t=' . $latest_buster . '"';

            return '<img ' . str_replace($src_match[0], $new_src_attr, $attrs_str) . '>';
        }, $content);
    }

    /**
     * Save ReBit OpenGraph data when post is saved
     */
    public function save_rebit_og_data($post_id)
    {
        // Check if this is a ReBit (has a rebit_url)
        $rebit_url = BitStream_Bit::rebit_url($post_id);

        if (empty($rebit_url)) {
            BitStream_Link_Data::clear($post_id);
            return;
        }

        $card = BitStream_Embeds::get_post_card($post_id);
        if ($card && ($card['source_url'] ?? '') === $rebit_url) {
            return;
        }

        // Link-card data is only filled in when it was never set (e.g. a rebit created in WP
        // Admin). Once a title exists the author's edits are final: later saves — publishing a
        // scheduled rebit, admin edits — never refetch, overwrite the description or bring back a
        // removed image. (Older rebits a provider can now handle are converted in the background
        // by render_rebit_section().)
        $existing_title = BitStream_Link_Data::get_summary($post_id)['title'];
        $is_placeholder = in_array($existing_title, ['Instagram Reel', 'Instagram Post', 'Instagram Story'], true);
        if (!empty($existing_title) && !$is_placeholder && !$card) {
            return;
        }

        // Never filled in yet (or a placeholder): an embed card or the page's link data.
        BitStream_Link_Data::save($post_id, $rebit_url);
    }

    /**
     * Display quoted content in posts
     */
    public function display_quoted_content($content)
    {
        global $post;
        static $already_rendered = [];

        if (!isset($post) || !is_object($post) || $post->post_type !== 'bit')
            return $content;
        if (!empty($GLOBALS['bitstream_is_rendering_card']))
            return $content;

        if (!empty($already_rendered[$post->ID]))
            return $content;
        if (!empty($GLOBALS['bitstream_is_rendering_quote']))
            return $content;

        $quoted_id = BitStream_Bit::quote_id($post->ID);
        if ($quoted_id) {
            $nested_card = self::render_nested_quoted_card($quoted_id);

            if (!empty($nested_card)) {
                $quoted_box = self::quoted_box($quoted_id, $nested_card);
                $GLOBALS['bitstream_is_rendering_quote'] = true;
                $content = $content . $quoted_box; // Put quoted content after new content (social media style)
                unset($GLOBALS['bitstream_is_rendering_quote']);
            }
        }
        $already_rendered[$post->ID] = true;
        return $content;
    }

    /**
     * Render ReBit media/preview section for a card
     *
     * @param int $post_id
     * @return string
     */
    public static function render_rebit_section($post_id)
    {
        $rebit_url = BitStream_Bit::rebit_url($post_id);
        if (empty($rebit_url)) {
            return '';
        }

        // Social posts, videos, music and bits: one card layout (includes/embeds/).
        $card = BitStream_Embeds::get_post_card($post_id);
        if ($card) {
            return BitStream_Embed_Renderer::render($post_id, $card, $rebit_url);
        }

        // Rebit saved before 4.0 that a provider can now handle: show the link card and
        // build its embed card in the background.
        if (BitStream_Embeds::provider_for($rebit_url)) {
            BitStream_Embeds::maybe_schedule_refresh($post_id, ['expires_at' => 1]);
        }

        $summary = BitStream_Link_Data::get_summary($post_id);
        return self::render_link_card($rebit_url, $summary['image'], $summary['title'], $summary['description']);
    }

    /**
     * Render the link card of a rebit that has no embed card (also used by the live preview).
     *
     * @param string $rebit_url Shared URL.
     * @param string $og_img    Preview image URL.
     * @param string $og_title  Title.
     * @param string $og_desc   Description.
     * @return string
     */
    public static function render_link_card($rebit_url, $og_img, $og_title, $og_desc)
    {
        ob_start();

        echo BitStream_Embed_Renderer::label([], $rebit_url); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in label()

        echo '<div class="bit-rebit-preview">';
        if ($og_img) {
            echo '<img src="' . esc_url($og_img) . '" alt="">';
        }

        echo '<div class="bit-rebit-preview-body">';
        if ($og_title) {
            echo '<h4 class="bit-rebit-preview-title">'
                . '<a href="' . esc_url($rebit_url) . '" target="_blank" rel="noopener">' . wp_kses_post($og_title) . '</a></h4>';
        }
        if ($og_desc) {
            echo '<p class="bit-rebit-preview-desc">' . wp_kses_post($og_desc) . '</p>';
        }
        if (!$og_desc) {
            echo '<a href="' . esc_url($rebit_url) . '" target="_blank" rel="noopener" class="bit-rebit-link">' . esc_html($rebit_url) . '</a>';
        }
        echo '</div></div>';

        return ob_get_clean();
    }

    /**
     * Render a nested quoted Bit card without action buttons/comments
     *
     * @param int $post_id
     * @param int $depth
     * @return string
     */
    public static function render_nested_quoted_card($post_id, $depth = 0)
    {
        $quoted_post = get_post($post_id);
        $is_protected = $quoted_post instanceof WP_Post && post_password_required($quoted_post);
        if (!BitStream_Bit::is_published($quoted_post) || $is_protected) {
            $unavailable_text = $is_protected ? __('This bit is password protected.', 'bitstream') : __('Original Bit unavailable.', 'bitstream');
            ob_start();
        ?>
            <div id="bit-quoted-missing-<?php echo esc_attr($post_id); ?>" class="bit-card bit-card-quoted-nested bit-card-quoted-unavailable">
                <div class="bit-card-content">
                    <p><?php echo esc_html($unavailable_text); ?></p>
                </div>
            </div>
            <?php
            return ob_get_clean();
        }

        $content = wpautop(get_post_field('post_content', $post_id));

        global $post;
        $original_post = $post;
        $post = $quoted_post;
        $hashtags = bitstream_component('hashtags');
        if ($hashtags) {
            $content = $hashtags->linkify_hashtags($content);
        }
        $post = $original_post;

        $card = self::card_parts($post_id);
        $card['content'] = $content;
        $card['rebit_markup'] = self::render_rebit_section($post_id);
        $card['quoted_markup'] = ($card['quoted_id'] > 0 && $depth < 1)
            ? self::render_nested_quoted_card($card['quoted_id'], $depth + 1)
            : '';

        return '<div id="bit-quoted-' . esc_attr($post_id) . '" class="bit-card bit-card-quoted-nested">'
            . '<header class="bit-card-header">' . self::card_meta_html($post_id, $card, true) . '</header>'
            . self::card_body_html($card)
            . '</div>';
    }

    /**
     * The box around a quoted bit; clicking it opens that bit in the feed.
     */
    public static function quoted_box($quoted_id, $inner_html, $extra_class = '')
    {
        return '<div class="bitstream-quoted-preview' . ($extra_class !== '' ? ' ' . esc_attr($extra_class) : '') . '" data-permalink="' . esc_url(BitStream_Bit::url($quoted_id)) . '">'
            . $inner_html
            . '</div>';
    }

    /**
     * Data shared by full and quoted cards.
     */
    private static function card_parts($post_id)
    {
        $raw_content = trim((string) get_post_field('post_content', $post_id));
        $has_attachments = BitStream_Bit::media_ids($post_id) !== [];
        $quoted_id = BitStream_Bit::quote_id($post_id);
        $is_rebit_card = BitStream_Bit::is_rebit($post_id);
        $mood = BitStream_Bit::mood($post_id);
        $mood_emotion = $mood['emotion'];
        $is_edited = get_post_modified_time('U', false, $post_id) > get_post_time('U', false, $post_id);

        return [
            'author_name' => get_the_author_meta('display_name', get_post_field('post_author', $post_id)),
            'mood_emoji' => $mood['emoji'],
            'mood_emotion' => $mood_emotion,
            'raw_content' => $raw_content,
            'quoted_id' => $quoted_id,
            'is_rebit_card' => $is_rebit_card,
            'is_pure_mood' => $raw_content === '' && !$has_attachments && $quoted_id <= 0 && !$is_rebit_card && $mood_emotion !== '',
            'timestamp' => human_time_diff(get_post_time('U', true, $post_id), time()) . ' ago',
            'timestamp_tooltip' => 'Posted: ' . get_post_time('d/m/Y H:i', false, $post_id) . ($is_edited ? ' • Edited' : ''),
        ];
    }

    /**
     * Author line (with mood) and timestamp of a card.
     */
    private static function card_meta_html($post_id, array $card, $with_tooltip = false)
    {
        $mood = '';
        if ($card['mood_emotion'] !== '' && !$card['is_pure_mood']) {
            $mood = ' <span class="bit-mood-status">is feeling ' . esc_html($card['mood_emoji']) . ' <strong>' . esc_html($card['mood_emotion']) . '</strong></span>';
        }
        $title = $with_tooltip ? ' title="' . esc_attr($card['timestamp_tooltip']) . '"' : '';
        $full_date = get_post_time(get_option('date_format') . ' ' . get_option('time_format'), false, $post_id);

        return '<div class="bit-meta">'
            . '<span class="bit-author-line">' . esc_html($card['author_name']) . $mood . '</span>'
            . '<span class="bit-timestamp"' . $title . ' tabindex="0"><span class="bit-timestamp-relative">' . esc_html($card['timestamp']) . '</span>'
            . '<span class="bit-timestamp-full" style="display:none;"><span class="bit-timestamp-separator"> | </span>' . esc_html($full_date) . '</span></span>'
            . '</div>';
    }

    /**
     * Body of a card: text (or the mood on its own), link card and quoted bit.
     * $card['content'] is trusted HTML (filtered post content or the password form).
     */
    private static function card_body_html(array $card)
    {
        $html = '';
        if ($card['is_pure_mood']) {
            $html .= '<div class="bit-card-content bit-card-pure-mood">'
                . '<span class="bit-pure-mood-emoji">' . esc_html($card['mood_emoji']) . '</span>'
                . '<span class="bit-pure-mood-text"> is feeling <strong>' . esc_html($card['mood_emotion']) . '</strong></span>'
                . '</div>';
        } elseif ($card['raw_content'] !== '') {
            $html .= '<div class="bit-card-content">' . $card['content'] . '</div>';
        }

        $html .= $card['rebit_markup'];

        if (!empty($card['quoted_markup'])) {
            $html .= self::quoted_box($card['quoted_id'], $card['quoted_markup']);
        }

        return $html;
    }

    /**
     * Loads in bulk what render_card() reads for each of these bits: their comments and the bits
     * they quote (posts and meta), so a page of cards does not query once per card.
     *
     * @param WP_Post[]|int[] $posts Bits about to be rendered.
     */
    public static function prime_cards(array $posts)
    {
        $ids = array_map(static function ($post) {
            return $post instanceof WP_Post ? (int) $post->ID : (int) $post;
        }, $posts);

        $quoted_ids = array_filter(array_map([BitStream_Bit::class, 'quote_id'], $ids));
        if ($quoted_ids) {
            _prime_post_caches(array_unique($quoted_ids), false, true);
        }

        BitStream_Comments::prime_cards(array_filter($ids, static function ($id) {
            return !post_password_required($id);
        }));
    }

    /**
     * Render a bit card
     *
     * @param int  $post_id
     * @param bool $skip_content_filter
     * @param array $options
     * @return string
     */
    public static function render_card($post_id, $skip_content_filter = false, $options = [])
    {
        $options = wp_parse_args($options, [
            'comment_action' => 'toggle',
            'comments_open'  => false,
            'is_preview'     => false,
        ]);

        // A locked bit only shows the password form: its text is never built.
        $is_locked = post_password_required($post_id);

        // Avoid infinite loop by skipping content filter when rendering in single bit context
        if ($is_locked) {
            $content = '';
        } elseif ($skip_content_filter) {
            $content = get_post_field('post_content', $post_id);
            $content = wpautop($content); // Basic paragraph formatting
        }
        else {
            $GLOBALS['bitstream_is_rendering_card'] = true;
            $content = apply_filters('the_content', get_post_field('post_content', $post_id));
            unset($GLOBALS['bitstream_is_rendering_card']);

            // Ensure paragraph formatting is applied even if the theme disables wpautop filter
            if (strpos($content, '<p>') === false && strpos($content, '<p ') === false) {
                $content = wpautop($content);
            }
        }

        // Normalize WordPress video shortcode output so feed cards do not depend on
        // MediaElement wrapper sizing, which can collapse in the timeline.
        if (strpos($content, 'wp-video') !== false || strpos($content, 'mejs-container') !== false) {
            $previous_dom_state = libxml_use_internal_errors(true);
            $document = new DOMDocument();
            $wrapped_content = '<div id="bitstream-card-content-root">' . $content . '</div>';
            $document->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped_content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

            $xpath = new DOMXPath($document);
            $wrapper_nodes = $xpath->query('//*[@id="bitstream-card-content-root"]//*[contains(concat(" ", normalize-space(@class), " "), " wp-video ")]');
            if ($wrapper_nodes) {
                for ($index = $wrapper_nodes->length - 1; $index >= 0; $index--) {
                    $wrapper = $wrapper_nodes->item($index);
                    if (!$wrapper || !$wrapper->parentNode) {
                        continue;
                    }

                    $video_node = null;
                    foreach ($wrapper->getElementsByTagName('video') as $candidate_video) {
                        $video_node = $candidate_video;
                        break;
                    }

                    if ($video_node) {
                        $clean_video_node = $video_node->cloneNode(true);
                        $clean_video_node->setAttribute('class', 'bitstream-video-attachment');
                        $clean_video_node->removeAttribute('width');
                        $clean_video_node->removeAttribute('height');
                        $clean_video_node->removeAttribute('style');
                        $wrapper->parentNode->replaceChild($document->importNode($clean_video_node, true), $wrapper);
                    }
                }
            }

            $root = $document->getElementById('bitstream-card-content-root');
            if ($root) {
                $normalized_content = '';
                foreach ($root->childNodes as $child_node) {
                    $normalized_content .= $document->saveHTML($child_node);
                }
                if ($normalized_content !== '') {
                    $content = $normalized_content;
                }
            }

            libxml_clear_errors();
            libxml_use_internal_errors($previous_dom_state);
        }

        $card = self::card_parts($post_id);
        $avatar = get_avatar(get_post_field('post_author', $post_id), 96, '', '', ['class' => 'bit-avatar-img', 'extra_attr' => 'style="width:100%;height:100%;object-fit:cover;"']);
        $likes = (int)get_post_meta($post_id, '_bitstream_likes', true);
        $comments = get_comments_number($post_id);
        $quoted_id = $card['quoted_id'];

        // Password-protected bit the visitor has not unlocked: only the password form is shown
        // (no text, media, link card, quote or mood), so those are not built at all.
        if ($is_locked) {
            $card['content'] = get_the_password_form($post_id);
            $card['raw_content'] = 'protected';
            $card['rebit_markup'] = '';
            $card['quoted_markup'] = '';
            $card['mood_emoji'] = '';
            $card['mood_emotion'] = '';
            $card['is_pure_mood'] = false;
        } else {
            $card['content'] = $content;
            $card['rebit_markup'] = self::render_rebit_section($post_id);
            $card['quoted_markup'] = $quoted_id > 0 ? self::render_nested_quoted_card($quoted_id) : '';
        }

        ob_start(); ?>
    <article id="bit-<?php echo esc_attr($post_id); ?>" class="bit-card">
        <header class="bit-card-header">
            <div class="bit-avatar">
                <?php echo $avatar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in get_avatar() ?>
            </div>
            <?php echo self::card_meta_html($post_id, $card); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in card_meta_html() ?>
        </header>

        <?php echo self::card_body_html($card); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in card_body_html() ?>

        <?php
        $brand = BitStream_PWA_Manager::branding();
        $watermark_logo = $brand['logo_192'];
        $watermark_name = $brand['name'];
        ?>
        <div class="bit-card-watermark">
            <img src="<?php echo esc_url(BITSTREAM_PLUGIN_URL . 'assets/images/' . $watermark_logo); ?>" alt="" aria-hidden="true">
            <span><?php echo esc_html($watermark_name); ?></span>
        </div>

        <?php
        $can_quote = current_user_can('edit_posts');
        $can_edit = current_user_can('edit_post', $post_id);
        $can_delete = is_user_logged_in() && current_user_can('delete_post', $post_id);
        $show_admin_actions = !$options['is_preview'] && ($can_quote || $can_edit || $can_delete);
        ?>
        <footer class="bit-card-footer">
            <div class="bit-card-footer-main-actions">
                <?php if ($is_locked): ?>
                    <?php // Comments of a locked bit stay hidden, like its text. ?>
                <?php elseif ($options['comment_action'] === 'link'): ?>
                    <a class="bit-comment-preview-link bit-action" href="<?php echo esc_url(BitStream_Bit::url($post_id, ['open_comments' => $post_id])); ?>" title="View comments">
                        <i class="fas fa-comment-dots"></i> <?php echo esc_html($comments); ?>
                    </a>
                <?php else: ?>
                <button class="bit-comment-toggle bit-action" data-target="comments-<?php echo esc_attr($post_id); ?>" title="View and add comments">
                    <i class="fas fa-comment-dots"></i> <?php echo esc_html($comments); ?>
                </button>
                <?php endif; ?>
                <?php $user_liked = is_user_logged_in() && in_array('user_' . get_current_user_id(), (array) get_post_meta($post_id, '_bitstream_like_voter', false), true); ?>
                <button class="bit-like bit-action<?php echo $user_liked ? ' liked' : ''; ?>" data-post-id="<?php echo esc_attr($post_id); ?>" data-liked="<?php echo $user_liked ? '1' : '0'; ?>" title="Like this bit">
                    <i class="fas fa-heart"></i> <span class="bit-like-count"><?php echo esc_html($likes); ?></span>
                </button>

                <?php
                $share_url = BitStream_Bit::url($post_id);
                ?>
                <button class="bit-share bit-action" data-post-id="<?php echo esc_attr($post_id); ?>" data-url="<?php echo esc_url($share_url); ?>" data-title="<?php echo esc_attr(get_the_title($post_id)); ?>" data-share-image="<?php echo esc_url(get_post_meta($post_id, '_bitstream_share_image_url', true)); ?>" title="Share this bit">
                    <i class="fa-solid fa-share-nodes"></i>
                </button>
            </div>
            <?php if ($show_admin_actions): ?>
                <span class="bit-card-footer-spacer" aria-hidden="true"></span>
                <div class="bit-card-footer-admin-actions">
                    <?php if ($can_quote): ?>
                    <button class="bit-quote bit-action" data-post-id="<?php echo esc_attr($post_id); ?>" title="Quote this bit">
                        <i class="fa-solid fa-retweet"></i>
                    </button>
                    <?php
            endif; ?>
                    <?php if ($can_edit): ?>
                    <button class="bit-edit bit-action" data-post-id="<?php echo esc_attr($post_id); ?>" data-post-type="<?php echo esc_attr(($card['is_rebit_card'] && $quoted_id <= 0) ? 'rebit' : 'bit'); ?>" title="Edit this bit">
                        <i class="fa-solid fa-pencil"></i>
                    </button>
                    <?php
            endif; ?>
                    <?php if ($can_delete): ?>
                    <button class="bit-delete bit-action" data-post-id="<?php echo esc_attr($post_id); ?>" title="Delete this bit">
                        <i class="fa-solid fa-trash"></i>
                    </button>
                    <?php
            endif; ?>
                </div>
            <?php
        endif; ?>
        </footer>

        <?php if (!$is_locked): ?>
        <div id="comments-<?php echo esc_attr($post_id); ?>" class="bit-comments<?php echo $options['comments_open'] ? ' open' : ''; ?>">
            <ol class="comment-list">
                <?php wp_list_comments(['style' => 'ol', 'callback' => ['BitStream_Comments', 'comment_callback'], 'avatar_size' => 48, 'short_ping' => true, 'max_depth' => 3], BitStream_Comments::card_comments($post_id)); ?>
            </ol>
            <?php if (comments_open($post_id)):
                BitStream_Comments::claim_comment_form($post_id); ?>
            <div class="bit-comment-form" data-post-id="<?php echo esc_attr($post_id); ?>"></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </article>
    <?php
        return ob_get_clean();
    }
}
