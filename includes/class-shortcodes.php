<?php
/**
 * BitStream Shortcodes
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Shortcodes
{

    /**
     * Resolve a primary attachment id used by a Bit post.
     */
    private function get_primary_attachment_id($post_id)
    {
        $post_id = intval($post_id);
        if ($post_id <= 0) {
            return 0;
        }

        $tracked_id = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
        if ($tracked_id > 0) {
            return $tracked_id;
        }

        $thumb_id = intval(get_post_thumbnail_id($post_id));
        if ($thumb_id > 0) {
            return $thumb_id;
        }

        $children = get_children([
            'post_parent' => $post_id,
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'fields' => 'ids',
            'numberposts' => 1,
        ]);

        if (!empty($children)) {
            return intval(reset($children));
        }

        return 0;
    }

    /**
     * Render preview content and meta badges for an item in Drafts or Scheduled list.
     */
    private static function render_composer_item_preview($post_id, $context = 'draft')
    {
        $post_id = intval($post_id);
        if ($post_id <= 0) {
            return;
        }

        $rebit_url = get_post_meta($post_id, 'bitstream_rebit_url', true);
        $is_rebit = !empty($rebit_url);
        $og_title = get_post_meta($post_id, '_bitstream_og_title', true);
        $rebit_display_title = !empty($og_title) ? $og_title : $rebit_url;

        $raw_content = get_post_field('post_content', $post_id);
        $clean_content = trim(wp_strip_all_tags($raw_content));

        $mood_emoji = wp_strip_all_tags(get_post_meta($post_id, '_bitstream_mood_emoji', true));
        $mood_emotion = get_post_meta($post_id, '_bitstream_mood_emotion', true);

        $quote_id = intval(get_post_meta($post_id, '_bitstream_quoted_bit', true));

        // Media count check
        $media_count = 0;
        $attachment_ids_meta = get_post_meta($post_id, '_bitstream_attachment_ids', true);
        if (!empty($attachment_ids_meta)) {
            $ids = array_filter(array_map('intval', explode(',', $attachment_ids_meta)));
            $media_count = count($ids);
        }
        if ($media_count <= 0) {
            $single_att = intval(get_post_meta($post_id, '_bitstream_attachment_id', true));
            $rebit_att = intval(get_post_meta($post_id, '_bitstream_rebit_attachment_id', true));
            $og_img = get_post_meta($post_id, '_bitstream_og_image', true);
            $thumb = has_post_thumbnail($post_id);
            if ($single_att > 0 || $rebit_att > 0 || $thumb || !empty($og_img)) {
                $media_count = 1;
            } else {
                $children = get_children([
                    'post_parent' => $post_id,
                    'post_type'   => 'attachment',
                    'post_status' => 'inherit',
                    'fields'      => 'ids',
                ]);
                $media_count = count($children);
            }
        }

        echo '<strong>' . ($is_rebit ? 'Rebit' : 'Bit') . '</strong>';

        if ($is_rebit && !empty($rebit_display_title)) {
            echo '<div class="bitstream-composer-item-rebit-preview">';
            echo '<i class="fa-solid fa-link" aria-hidden="true"></i>';
            echo '<span>' . esc_html(wp_trim_words($rebit_display_title, 12)) . '</span>';
            echo '</div>';
        }

        if ($clean_content !== '') {
            echo '<p>' . esc_html(wp_trim_words($clean_content, 16)) . '</p>';
        } elseif (!$is_rebit && empty($mood_emotion) && $media_count <= 0 && $quote_id <= 0) {
            echo '<p class="bitstream-composer-item-empty">(Empty draft)</p>';
        }

        if (!empty($mood_emotion) || $media_count > 0 || $quote_id > 0) {
            echo '<div class="bitstream-composer-item-badges">';

            if (!empty($mood_emotion)) {
                echo '<span class="bitstream-item-badge bitstream-item-badge-mood">';
                if (!empty($mood_emoji)) {
                    echo '<span class="bs-badge-emoji">' . esc_html($mood_emoji) . '</span> ';
                }
                echo 'Feeling ' . esc_html($mood_emotion);
                echo '</span>';
            }

            if ($media_count > 0) {
                echo '<span class="bitstream-item-badge bitstream-item-badge-media">';
                echo '<i class="fa-solid fa-image" aria-hidden="true"></i> ';
                echo ($media_count > 1 ? esc_html($media_count . ' Media') : 'Media');
                echo '</span>';
            }

            if ($quote_id > 0) {
                echo '<span class="bitstream-item-badge bitstream-item-badge-quote">';
                echo '<i class="fa-solid fa-quote-left" aria-hidden="true"></i> Quote';
                echo '</span>';
            }

            echo '</div>';
        }

        if ($context === 'scheduled') {
            echo '<small>Scheduled for ' . esc_html(get_the_date('Y-m-d H:i', $post_id)) . '</small>';
        } else {
            echo '<small>Last modified ' . esc_html(get_the_modified_date('Y-m-d H:i', $post_id)) . '</small>';
        }
    }


    /**
     * Strip media markup from a Bit body for textarea editing.
     */
    private function get_editable_text_content($content)
    {
        $content = (string) $content;
        if ($content === '') {
            return '';
        }

        $content = strip_shortcodes($content);
        $content = preg_replace('#<figure[^>]*>[\s\S]*?</figure>#i', '', $content);
        $content = preg_replace('#<(audio|video)[^>]*>[\s\S]*?</\1>#i', '', $content);
        $content = preg_replace('#<img[^>]*>#i', '', $content);
        $content = preg_replace('#<(p|div|br|hr)[^>]*>#i', "\n", $content);

        return trim(html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Render a compact quote preview card without interactive controls/forms
     */
    private function render_quote_preview_card($post_id)
    {
        $post = get_post($post_id);
        if (!($post instanceof WP_Post) || $post->post_type !== 'bit' || $post->post_status !== 'publish') {
            return '';
        }

        if (class_exists('BitStream_Content_Display')) {
            return BitStream_Content_Display::render_nested_quoted_card($post_id);
        }

        return wpautop(get_post_field('post_content', $post_id));
    }

    /**
     * Resolve the frontend composer page URL
     */
    public static function get_composer_page_url($query_args = [])
    {
        return self::get_feed_page_url($query_args);
    }

    /**
     * Resolve the frontend feed page URL
     */
    public static function get_feed_page_url($query_args = [])
    {
        static $cached_url = null;

        if ($cached_url === null) {
            $cached_url = get_option('bitstream_feed_page_url', '');

            if (empty($cached_url)) {
                $candidates = get_posts([
                    'post_type' => ['page', 'post'],
                    'post_status' => 'publish',
                    'posts_per_page' => -1,
                    'fields' => 'ids',
                    'no_found_rows' => true,
                ]);

                foreach ($candidates as $candidate_id) {
                    $content = get_post_field('post_content', $candidate_id);
                    if ($content && has_shortcode($content, 'bitstream')) {
                        if (strpos($content, 'mode="preview"') !== false || strpos($content, "mode='preview'") !== false) {
                            continue;
                        }
                        $cached_url = get_permalink($candidate_id);
                        break;
                    }
                }

                if (empty($cached_url)) {
                    $cached_url = home_url('/bitstream/');
                } else {
                    update_option('bitstream_feed_page_url', $cached_url);
                }
            }
        }

        if (!empty($query_args)) {
            return add_query_arg($query_args, $cached_url);
        }

        return $cached_url;
    }


    /**
     * Shared quick actions used by both right rail and floating menu
     */
    public static function get_quick_actions()
    {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) {
            return [];
        }

        $author_id = get_current_user_id();

        // Try to get cached counts from user meta
        $draft_count = get_user_meta($author_id, '_bitstream_draft_count', true);
        if ($draft_count === '') {
            $draft_count = (int) (new WP_Query([
                'post_type' => 'bit',
                'post_status' => 'draft',
                'author' => $author_id,
                'posts_per_page' => 1,
                'fields' => 'ids'
            ]))->found_posts;
            update_user_meta($author_id, '_bitstream_draft_count', $draft_count);
        } else {
            $draft_count = (int) $draft_count;
        }

        // Try to get cached scheduled counts from user meta
        $future_count = get_user_meta($author_id, '_bitstream_scheduled_count', true);
        if ($future_count === '') {
            $future_count = (int) (new WP_Query([
                'post_type' => 'bit',
                'post_status' => 'future',
                'author' => $author_id,
                'posts_per_page' => 1,
                'fields' => 'ids'
            ]))->found_posts;
            update_user_meta($author_id, '_bitstream_scheduled_count', $future_count);
        } else {
            $future_count = (int) $future_count;
        }

        $actions = [
            [
                'url' => self::get_composer_page_url(['composer_tab' => 'bit']),
                'icon' => 'fa-solid fa-comment',
                'label' => 'New Bit',
                'type' => 'link',
                'modal' => 'new-bit',
            ],
            [
                'url' => self::get_composer_page_url(['composer_tab' => 'rebit']),
                'icon' => 'fa-solid fa-link',
                'label' => 'New Rebit',
                'type' => 'link',
                'modal' => 'new-rebit',
            ],
            [
                'type' => 'divider',
                'class' => 'hide-on-desktop',
            ],
            [
                'url' => self::get_composer_page_url(['composer_tab' => 'drafts']),
                'icon' => 'fa-solid fa-file-lines',
                'label' => 'Drafts (' . $draft_count . ')',
                'type' => 'link',
                'modal' => 'drafts',
            ],
            [
                'url' => self::get_composer_page_url(['composer_tab' => 'scheduled']),
                'icon' => 'fa-solid fa-clock',
                'label' => 'Scheduled (' . $future_count . ')',
                'type' => 'link',
                'modal' => 'scheduled-list',
            ],
        ];

        if (current_user_can('manage_options')) {
            $actions[] = [
                'type' => 'divider',
            ];
            $actions[] = [
                'url' => self::get_composer_page_url(['composer_tab' => 'settings']),
                'icon' => 'fa-solid fa-gear',
                'label' => 'Settings',
                'type' => 'link',
                'modal' => 'settings',
            ];
        }

        return $actions;
    }

    /**
     * Render quick action links with a shared source of options
     */
    public static function render_quick_action_links($link_class = 'bitstream-filter-link')
    {
        $actions = self::get_quick_actions();
        if (empty($actions)) {
            return '';
        }

        $html = '';
        foreach ($actions as $action) {
            $classes = [];
            if (isset($action['class'])) {
                $classes[] = $action['class'];
            }
            if (isset($action['modal']) && in_array($action['modal'], ['new-bit', 'new-rebit'], true)) {
                $classes[] = 'hide-on-desktop';
            }

            if (isset($action['type']) && $action['type'] === 'divider') {
                $class_list = !empty($classes) ? ' ' . implode(' ', $classes) : '';
                $html .= '<hr class="bitstream-quick-action-divider' . esc_attr($class_list) . '" style="margin: 0.5rem 0; border: 0; border-top: 1px solid var(--bitstream-border, #e0e0e0);">';
            } else {
                $classes[] = $link_class;
                $classes[] = 'bitstream-quick-action-link';
                $class_list = implode(' ', $classes);
                $modal_attr = isset($action['modal']) ? ' data-composer-modal-trigger="' . esc_attr($action['modal']) . '"' : '';
                $html .= '<a class="' . esc_attr(trim($class_list)) . '" href="' . esc_url($action['url']) . '"' . $modal_attr . '>';
                $html .= '<i class="' . esc_attr($action['icon']) . '" aria-hidden="true"></i>';
                $html .= '<span>' . esc_html($action['label']) . '</span>';
                $html .= '</a>';
            }
        }

        return $html;
    }

    /**
     * Public RSS feeds links
     */
    public static function get_public_rss_links()
    {
        return [
            [
                'url' => home_url('/bitstream/feed/'),
                'icon' => 'fa-solid fa-rss',
                'label' => 'All Feed',
            ],
            [
                'url' => home_url('/bitstream/feed/bits/'),
                'icon' => 'fa-solid fa-comment',
                'label' => 'Bits Only',
            ],
            [
                'url' => home_url('/bitstream/feed/rebits/'),
                'icon' => 'fa-solid fa-link',
                'label' => 'ReBits Only',
            ],
        ];
    }

    public static function render_public_rss_links($link_class = 'bitstream-filter-link')
    {
        $links = self::get_public_rss_links();
        $html = '';
        foreach ($links as $link) {
            $html .= '<a class="' . esc_attr(trim($link_class . ' bitstream-quick-action-link')) . '" href="' . esc_url($link['url']) . '">';
            $html .= '<i class="' . esc_attr($link['icon']) . '" aria-hidden="true"></i>';
            $html .= '<span>' . esc_html($link['label']) . '</span>';
            $html .= '</a>';
        }
        return $html;
    }

    public static function render_public_push_subscription_button($class = 'bitstream-filter-link')
    {
        if (get_option('bitstream_enable_push_notifications', '1') !== '1') {
            return '';
        }

        $keys = class_exists('BitStream_PWA_Manager') ? BitStream_PWA_Manager::get_vapid_keys() : null;
        $vapid_public = isset($keys['public_key']) ? $keys['public_key'] : '';
        if (empty($vapid_public)) {
            return '';
        }

        ob_start();
        ?>
        <div id="bitstream-push-widget-container" class="bitstream-push-widget-container" style="display: none;">
            <a href="#" role="button" data-vapid-public="<?php echo esc_attr($vapid_public); ?>"
                class="<?php echo esc_attr(trim($class . ' bitstream-quick-action-link bitstream-push-subscribe-btn')); ?>"
                style="cursor: pointer;">
                <i class="fa-solid fa-bell" aria-hidden="true"></i>
                <span>Get Notifications</span>
            </a>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the shared media field used by the composer and composer cards.
     */
    private static function render_media_field($attachment_input_id, $preview_id, $edit_post_id = 0)
    {
        $attachment_id = 0;
        $attachment_ids = '';
        if ($edit_post_id > 0) {
            $attachment_id = intval(get_post_meta($edit_post_id, '_bitstream_attachment_id', true));
            if ($attachment_id <= 0) {
                $attachment_id = intval(get_post_thumbnail_id($edit_post_id));
            }
            if ($attachment_id <= 0) {
                $children = get_children([
                    'post_parent' => $edit_post_id,
                    'post_type' => 'attachment',
                    'post_status' => 'inherit',
                    'fields' => 'ids',
                    'numberposts' => 1,
                ]);
                if (!empty($children)) {
                    $attachment_id = intval(reset($children));
                }
            }
            $attachment_ids = get_post_meta($edit_post_id, '_bitstream_attachment_ids', true);
            if (empty($attachment_ids) && $attachment_id > 0) {
                $attachment_ids = (string) $attachment_id;
            }
        }

        ob_start();
        ?>
        <div class="bitstream-media-field">
            <?php if ($edit_post_id > 0): ?>
                <input type="hidden" name="edit_post_id" value="<?php echo esc_attr($edit_post_id); ?>">
            <?php endif; ?>
            <input type="hidden" id="<?php echo esc_attr($attachment_input_id); ?>" class="bs-edit-attachment-id"
                name="bit_attachment_id" value="<?php echo $attachment_id > 0 ? esc_attr($attachment_id) : ''; ?>">
            <input type="hidden" id="<?php echo esc_attr($attachment_input_id); ?>s" class="bs-edit-attachment-ids"
                name="bit_attachment_ids" value="<?php echo esc_attr($attachment_ids); ?>">
            <div class="bitstream-media-dropzone" data-target-input="<?php echo esc_attr($attachment_input_id); ?>"
                data-target-preview="<?php echo esc_attr($preview_id); ?>" data-accept="image/*,video/*">
                <i class="fa-solid fa-photo-film bitstream-media-dropzone-icon" aria-hidden="true"></i>
                <span>Drag and drop media here, or click to upload</span>
                <div class="bitstream-media-preview" id="<?php echo esc_attr($preview_id); ?>"></div>
                <input type="file" class="bitstream-media-file" accept="image/*,video/*" multiple>
            </div>
            <div class="bitstream-media-progress is-hidden" data-progress-bar="<?php echo esc_attr($attachment_input_id); ?>">
                <div class="bitstream-media-progress-track">
                    <div class="bitstream-media-progress-bar"></div>
                </div>
                <span class="bitstream-media-progress-text">Uploading...</span>
            </div>
            <div class="bitstream-media-controls">
                <button type="button" class="bitstream-media-control-icon bitstream-media-paste"
                    data-target-input="<?php echo esc_attr($attachment_input_id); ?>"
                    data-target-preview="<?php echo esc_attr($preview_id); ?>" title="Paste from clipboard"
                    aria-label="Paste from clipboard"><i class="fa-solid fa-paste" aria-hidden="true"></i></button>
                <button type="button" class="bitstream-media-control-icon bitstream-media-library"
                    data-target-input="<?php echo esc_attr($attachment_input_id); ?>"
                    data-target-preview="<?php echo esc_attr($preview_id); ?>" title="Media Library"
                    aria-label="Media Library"><i class="fa-solid fa-images" aria-hidden="true"></i></button>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the shared cropper dialog used by composer-style media controls.
     */
    private static function render_media_modals()
    {
        ob_start();
        ?>
        <div class="bitstream-cropper-modal" hidden>
            <div class="bitstream-cropper-backdrop" data-cropper-close="true"></div>
            <div class="bitstream-cropper-dialog" role="dialog" aria-modal="true" aria-label="Crop Image">
                <div class="bitstream-cropper-header">
                    <h3>Crop Image</h3>
                    <button type="button" class="bitstream-cropper-close" data-cropper-close="true"
                        aria-label="Close">&times;</button>
                </div>
                <div class="bitstream-cropper-body">
                    <div class="bitstream-cropper-stage">
                        <img class="bitstream-cropper-image" src="" alt="">
                        <div class="bitstream-cropper-selection" aria-hidden="true">
                            <span class="bitstream-cropper-handle handle-nw" data-handle="nw"></span>
                            <span class="bitstream-cropper-handle handle-ne" data-handle="ne"></span>
                            <span class="bitstream-cropper-handle handle-n" data-handle="n"></span>
                            <span class="bitstream-cropper-handle handle-e" data-handle="e"></span>
                            <span class="bitstream-cropper-handle handle-s" data-handle="s"></span>
                            <span class="bitstream-cropper-handle handle-w" data-handle="w"></span>
                            <span class="bitstream-cropper-handle handle-sw" data-handle="sw"></span>
                            <span class="bitstream-cropper-handle handle-se" data-handle="se"></span>
                        </div>
                    </div>
                    <div class="bitstream-cropper-meta">
                        <p class="bitstream-cropper-help"><i class="fa-solid fa-circle-info"></i> Drag to select or resize the
                            crop area.</p>
                    </div>
                </div>
                <div class="bitstream-cropper-footer">
                    <button type="button" class="bitstream-cropper-cancel" data-cropper-close="true">Cancel</button>
                    <button type="button" class="bitstream-cropper-apply">Crop &amp; Use Image</button>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the Composer sidebar box
     */
    public static function render_composer_form()
    {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) {
            return '';
        }

        wp_enqueue_media();

        $submit_nonce = wp_create_nonce('bitstream_composer_submit_nonce');
        $author_id = get_current_user_id();

        // Prefill values
        $shared_url_param = isset($_GET['shared_url']) ? wp_unslash($_GET['shared_url']) : (isset($_GET['url']) ? wp_unslash($_GET['url']) : '');
        if (!empty($shared_url_param) && strpos($shared_url_param, '%') !== false) {
            $shared_url_param = urldecode($shared_url_param);
        }
        $shared_url = !empty($shared_url_param) ? esc_url_raw($shared_url_param) : '';

        $shared_title_param = isset($_GET['shared_title']) ? wp_unslash($_GET['shared_title']) : (isset($_GET['title']) ? wp_unslash($_GET['title']) : '');
        if (!empty($shared_title_param) && strpos($shared_title_param, '%') !== false) {
            $shared_title_param = urldecode($shared_title_param);
        }
        $shared_title = !empty($shared_title_param) ? sanitize_text_field($shared_title_param) : '';

        $shared_text_param = isset($_GET['shared_text']) ? wp_unslash($_GET['shared_text']) : (isset($_GET['text']) ? wp_unslash($_GET['text']) : '');
        if (!empty($shared_text_param) && strpos($shared_text_param, '%') !== false) {
            $shared_text_param = urldecode($shared_text_param);
        }
        $shared_text = !empty($shared_text_param) ? sanitize_textarea_field($shared_text_param) : '';
        $edit_post_id = isset($_GET['edit_post_id']) ? intval($_GET['edit_post_id']) : 0;
        $quote_post_id_prefill = isset($_GET['quote_post_id']) ? intval($_GET['quote_post_id']) : 0;
        if ($quote_post_id_prefill > 0) {
            $quoted_check = get_post($quote_post_id_prefill);
            if (!$quoted_check || $quoted_check->post_type !== 'bit' || $quoted_check->post_status !== 'publish') {
                $quote_post_id_prefill = 0;
            }
        }

        if (!empty($_GET['shared_key'])) {
            $shared_key = preg_replace('/[^A-Za-z0-9_]/', '', (string) wp_unslash($_GET['shared_key']));
            // Only share hand-offs created by BitStream_PWA_Manager, never arbitrary transients.
            $shared_data = strpos($shared_key, 'bitstream_shared_') === 0 ? get_transient($shared_key) : false;
            if (is_array($shared_data)) {
                delete_transient($shared_key);
                $shared_url = !empty($shared_data['url']) ? esc_url_raw($shared_data['url']) : $shared_url;
                $shared_title = !empty($shared_data['title']) ? sanitize_text_field($shared_data['title']) : $shared_title;
                $shared_text = !empty($shared_data['text']) ? sanitize_textarea_field($shared_data['text']) : $shared_text;
            }
        }

        $bit_attachment_id_prefill = 0;
        $bit_attachment_ids_prefill = '';
        if (!empty($_GET['media_ids'])) {
            $media_ids_raw = sanitize_text_field(wp_unslash($_GET['media_ids']));
            $media_ids = array_filter(array_map('intval', explode(',', $media_ids_raw)));
            if (!empty($media_ids)) {
                $bit_attachment_id_prefill = intval(reset($media_ids));
                $bit_attachment_ids_prefill = implode(',', $media_ids);
            }
        }

        $bit_content_prefill = '';
        $composer_type_prefill = 'bit';
        if (!empty($shared_url)) {
            $composer_type_prefill = 'rebit';
        }
        if (!empty($shared_text)) {
            $bit_content_prefill = $shared_text;
        }

        // Query drafts for the modal
        $drafts_query = new WP_Query([
            'post_type' => 'bit',
            'post_status' => 'draft',
            'posts_per_page' => 50,
            'orderby' => 'modified',
            'order' => 'DESC',
            'author' => $author_id,
            'no_found_rows' => true,
        ]);

        // Query scheduled for the modal
        $scheduled_query = new WP_Query([
            'post_type' => 'bit',
            'post_status' => 'future',
            'posts_per_page' => 50,
            'orderby' => 'date',
            'order' => 'ASC',
            'author' => $author_id,
            'no_found_rows' => true,
        ]);

        $highlight_scheduled_id = isset($_GET['highlight_scheduled']) ? intval($_GET['highlight_scheduled']) : 0;
        $highlight_draft_id = isset($_GET['highlight_draft']) ? intval($_GET['highlight_draft']) : 0;

        $draft_count = get_user_meta($author_id, '_bitstream_draft_count', true);
        if ($draft_count === '') {
            $draft_count = (int) $drafts_query->post_count;
            update_user_meta($author_id, '_bitstream_draft_count', $draft_count);
        } else {
            $draft_count = (int) $draft_count;
        }

        $future_count = get_user_meta($author_id, '_bitstream_scheduled_count', true);
        if ($future_count === '') {
            $future_count = (int) $scheduled_query->post_count;
            update_user_meta($author_id, '_bitstream_scheduled_count', $future_count);
        } else {
            $future_count = (int) $future_count;
        }

        $should_open_composer = !empty($shared_url) || !empty($bit_attachment_id_prefill) || (isset($_GET['composer_tab']) && in_array($_GET['composer_tab'], ['bit', 'rebit'], true)) || isset($_GET['focus_composer']) || isset($_GET['show_rebit']);

        ob_start();
        ?>
        <section class="bitstream-composer bitstream-composer" data-submit-nonce="<?php echo esc_attr($submit_nonce); ?>"<?php echo $should_open_composer ? '' : ' hidden'; ?>>
            <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="composer"></div>
            <div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true" aria-label="Post a Bit">
                <header class="bitstream-composer-modal-header">
                    <h3>Post a Bit</h3>
                    <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="composer"
                        aria-label="Close">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </header>
                <div class="bitstream-composer-modal-body">
                    <div class="bitstream-composer-top-bar hide-on-mobile">
                        <h3 class="bitstream-feed-sidebar-title"
                            style="color: var(--bitstream-accent, #2c6e49); margin-bottom: 0;">Post a Bit</h3>
                    </div>
                    <form class="bitstream-sidebar-composer-form bitstream-composer-form"
                        data-composer-type="<?php echo esc_attr($composer_type_prefill); ?>">
                        <!-- Drag & Drop Overlay -->
                        <div class="bitstream-composer-drop-overlay" aria-hidden="true">
                            <div class="bitstream-composer-drop-overlay-content">
                                <i class="fa-solid fa-cloud-arrow-up bitstream-composer-drop-icon" aria-hidden="true"></i>
                                <span class="bitstream-composer-drop-title">Drop media here to attach</span>
                                <span class="bitstream-composer-drop-subtitle">Images or videos</span>
                            </div>
                        </div>

                        <!-- Edit Mode Banner -->
                        <div class="bitstream-composer-edit-banner" id="bitstream-composer-edit-banner" hidden>
                            <div class="bitstream-composer-edit-banner-info">
                                <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                                <span id="bitstream-composer-edit-title">Editing Bit</span>
                            </div>
                            <button type="button" class="bitstream-composer-edit-cancel-btn" id="bitstream-composer-edit-cancel-btn" title="Cancel editing" aria-label="Cancel editing">
                                <i class="fa-solid fa-xmark" aria-hidden="true"></i> Cancel
                            </button>
                        </div>

                        <div class="bs-textarea-container" style="position: relative; width: 100%;">
                            <div id="bitstream-quick-bit-content" class="bitstream-composer-field bitstream-composer-textarea"
                                contenteditable="plaintext-only" role="textbox" aria-multiline="true"
                                data-placeholder="What's on your mind?" style="padding-right: 36px;"><?php echo esc_html($bit_content_prefill); ?></div>
                            <input type="hidden" id="bitstream-quick-bit-content-value" name="bit_content" value="<?php echo esc_attr($bit_content_prefill); ?>">
                            <button type="button" class="bs-insert-emoji-btn" data-target-input="#bitstream-quick-bit-content" title="Insert Emoji" aria-label="Insert Emoji" style="position: absolute; right: 8px; bottom: 8px; background: none; border: none; font-size: 1.1rem; color: var(--bitstream-text-subtle, #94a3b8); cursor: pointer; padding: 4px; display: flex; align-items: center; justify-content: center; transition: color 0.15s;">
                                <i class="fa-regular fa-face-smile" aria-hidden="true"></i>
                            </button>
                        </div>

                        <!-- Upload Progress Bar -->
                        <div class="bitstream-media-progress is-hidden" data-progress-bar="bitstream-composer-attachment-id">
                            <div class="bitstream-media-progress-track">
                                <div class="bitstream-media-progress-bar"></div>
                            </div>
                            <span class="bitstream-media-progress-text">Uploading...</span>
                        </div>



                        <!-- Hidden Native File Input for Direct Uploads -->
                        <input type="file" id="bitstream-composer-file-input" class="bitstream-composer-file-input" accept="image/*,video/*" multiple style="display:none;" aria-hidden="true">

                        <!-- Hidden inputs for rebit / schedule / edit -->
                        <input type="hidden" id="bitstream-composer-attachment-id" name="bit_attachment_id"
                            value="<?php echo $bit_attachment_id_prefill > 0 ? esc_attr($bit_attachment_id_prefill) : ''; ?>">
                        <input type="hidden" id="bitstream-composer-attachment-ids" name="bit_attachment_ids"
                            value="<?php echo esc_attr($bit_attachment_ids_prefill); ?>">
                        <input type="hidden" id="bitstream-composer-rebit-url" name="rebit_url"
                            value="<?php echo esc_url($shared_url); ?>">
                        <input type="hidden" id="bitstream-composer-rebit-og-title" name="rebit_og_title"
                            value="<?php echo esc_attr($shared_title); ?>">
                        <input type="hidden" id="bitstream-composer-rebit-og-desc" name="rebit_og_desc" value="">
                        <input type="hidden" id="bitstream-composer-rebit-og-image" name="rebit_og_image" value="">
                        <input type="hidden" id="bitstream-composer-rebit-og-image-removed" name="rebit_og_image_removed"
                            value="0">
                        <input type="hidden" id="bitstream-composer-rebit-attachment-id" name="rebit_attachment_id" value="">
                        <input type="hidden" id="bitstream-composer-schedule-enabled" name="bit_schedule_enabled" value="0">
                        <input type="hidden" id="bitstream-composer-schedule-datetime" name="bit_schedule_datetime" value="">
                        <input type="hidden" id="bitstream-composer-edit-post-id" name="edit_post_id"
                            value="<?php echo esc_attr($edit_post_id); ?>">
                        <input type="hidden" id="bitstream-composer-quote-post-id" name="quote_post_id"
                            value="<?php echo esc_attr($quote_post_id_prefill); ?>">
                        <input type="hidden" id="bitstream-composer-mood-emoji" name="bit_mood_emoji" value="">
                        <input type="hidden" id="bitstream-composer-mood-emotion" name="bit_mood_emotion" value="">

                        <!-- Preview area -->
                        <div class="bitstream-composer-preview-area" hidden>
                            <!-- Swipeable carousel: rebit + media share this slot -->
                            <div class="bitstream-composer-preview-carousel">
                                <!-- Rebit preview card -->
                                <div class="bitstream-composer-preview-rebit" hidden>
                                    <div class="bitstream-composer-preview-header">
                                        <span class="bitstream-composer-preview-label"><i class="fa-solid fa-link"
                                                aria-hidden="true"></i> Rebit</span>
                                        <div class="bitstream-composer-preview-actions">
                                            <button type="button" class="bitstream-composer-preview-edit"
                                                data-composer-edit="rebit" title="Edit rebit metadata" aria-label="Edit rebit metadata"><i
                                                    class="fa-solid fa-pencil" aria-hidden="true"></i></button>
                                            <button type="button" class="bitstream-composer-preview-remove"
                                                data-composer-remove="rebit" title="Remove rebit" aria-label="Remove rebit"><i
                                                    class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="bitstream-composer-preview-rebit-card"></div>
                                    
                                    <!-- Inline Rebit Metadata Editor -->
                                    <div class="bitstream-composer-rebit-inline-meta" id="bitstream-composer-rebit-inline-meta" hidden>
                                        <div class="bitstream-rebit-inline-meta-header">
                                            <span class="bitstream-rebit-inline-meta-title">
                                                <i class="fa-solid fa-sliders" aria-hidden="true"></i> Edit Link Preview
                                            </span>
                                            <div class="bitstream-rebit-inline-meta-actions">
                                                <button type="button" class="bitstream-rebit-inline-meta-btn-action bitstream-rebit-inline-meta-save" id="bitstream-composer-rebit-meta-save" title="Save changes" aria-label="Save changes">
                                                    <i class="fa-solid fa-check" aria-hidden="true"></i>
                                                </button>
                                                <button type="button" class="bitstream-rebit-inline-meta-btn-action bitstream-rebit-inline-meta-close" id="bitstream-composer-rebit-meta-close" title="Cancel" aria-label="Cancel">
                                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="bitstream-rebit-inline-meta-body">
                                            <div class="bitstream-rebit-inline-meta-field">
                                                <label for="bitstream-composer-rebit-inline-title">
                                                    <i class="fa-solid fa-heading" aria-hidden="true"></i> Title
                                                </label>
                                                <input type="text" id="bitstream-composer-rebit-inline-title" placeholder="Preview title">
                                            </div>
                                            <div class="bitstream-rebit-inline-meta-field">
                                                <label for="bitstream-composer-rebit-inline-desc">
                                                    <i class="fa-solid fa-align-left" aria-hidden="true"></i> Description
                                                </label>
                                                <textarea id="bitstream-composer-rebit-inline-desc" rows="2" placeholder="Preview description"></textarea>
                                            </div>
                                            <div class="bitstream-rebit-inline-meta-field bitstream-rebit-inline-meta-img-field">
                                                <label>
                                                    <i class="fa-solid fa-image" aria-hidden="true"></i> Preview Image
                                                </label>
                                                <div class="bitstream-rebit-inline-img-card">
                                                    <div class="bitstream-rebit-inline-img-thumb" id="bitstream-composer-rebit-img-preview">
                                                        <img src="" alt="" id="bitstream-composer-rebit-img-el" hidden>
                                                        <div class="bitstream-rebit-inline-img-empty" id="bitstream-composer-rebit-img-empty">
                                                            <i class="fa-regular fa-image" aria-hidden="true"></i>
                                                            <span>No image</span>
                                                        </div>
                                                    </div>
                                                    <div class="bitstream-rebit-inline-img-actions">
                                                        <button type="button" class="bitstream-rebit-inline-img-btn" id="bitstream-composer-rebit-img-change" title="Change Image">
                                                            <i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> Change
                                                        </button>
                                                        <button type="button" class="bitstream-rebit-inline-img-btn" id="bitstream-composer-rebit-img-crop" title="Crop Image">
                                                            <i class="fa-solid fa-crop-simple" aria-hidden="true"></i> Crop
                                                        </button>
                                                        <button type="button" class="bitstream-rebit-inline-img-btn is-danger" id="bitstream-composer-rebit-img-remove" title="Remove Image">
                                                            <i class="fa-solid fa-trash-can" aria-hidden="true"></i> Remove
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <!-- Media preview -->
                                <div class="bitstream-composer-preview-media" hidden>
                                    <div class="bitstream-composer-preview-header">
                                        <span class="bitstream-composer-preview-label"><i class="fa-solid fa-photo-film"
                                                aria-hidden="true"></i> Media</span>
                                        <div class="bitstream-composer-preview-actions">
                                            <button type="button" class="bitstream-composer-preview-edit"
                                                data-composer-edit="media" title="Crop image" aria-label="Crop image" hidden><i
                                                    class="fa-solid fa-crop-simple" aria-hidden="true"></i></button>
                                            <button type="button" class="bitstream-composer-preview-remove"
                                                data-composer-remove="media" title="Remove media" aria-label="Remove media"><i
                                                    class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="bitstream-composer-preview-media-thumb" id="bitstream-composer-preview-media-thumb"></div>
                                </div>
                                <!-- Mood preview card -->
                                <div class="bitstream-composer-preview-mood" hidden>
                                    <div class="bitstream-composer-preview-header">
                                        <span class="bitstream-composer-preview-label"><i class="fa-solid fa-face-smile"
                                                aria-hidden="true"></i> Mood</span>
                                        <div class="bitstream-composer-preview-actions">
                                            <button type="button" class="bitstream-composer-preview-edit" data-composer-edit="mood"
                                                title="Edit mood" aria-label="Edit mood"><i class="fa-solid fa-pencil"
                                                    aria-hidden="true"></i></button>
                                            <button type="button" class="bitstream-composer-preview-remove"
                                                data-composer-remove="mood" title="Remove mood" aria-label="Remove mood"><i
                                                    class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="bitstream-composer-preview-mood-body">
                                        <span class="bitstream-composer-preview-mood-emoji"></span>
                                        <span class="bitstream-composer-preview-mood-text"></span>
                                    </div>
                                </div>
                            </div>
                            <!-- Dot indicators (shown by JS only when multiple cards are visible on mobile/tablet) -->
                            <div class="bitstream-composer-preview-dots" hidden aria-hidden="true"></div>
                            <!-- Schedule badge — always below the carousel, never inside it -->
                            <div class="bitstream-composer-preview-schedule" hidden>
                                <div class="bitstream-composer-preview-header">
                                    <span class="bitstream-composer-preview-label"><i class="fa-solid fa-clock"
                                            aria-hidden="true"></i> Scheduled</span>
                                    <div class="bitstream-composer-preview-actions">
                                        <button type="button" class="bitstream-composer-preview-edit"
                                            data-composer-edit="schedule" title="Edit schedule" aria-label="Edit schedule"><i
                                                class="fa-solid fa-pencil" aria-hidden="true"></i></button>
                                        <button type="button" class="bitstream-composer-preview-remove"
                                            data-composer-remove="schedule" title="Remove schedule"
                                            aria-label="Remove schedule"><i class="fa-solid fa-xmark"
                                                aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <span class="bitstream-composer-preview-schedule-date"></span>
                            </div>
                            <!-- Quoted Bit preview -->
                            <div class="bitstream-composer-preview-quote" hidden>
                                <button type="button" class="bitstream-composer-preview-remove bitstream-composer-quote-remove"
                                    data-composer-remove="quote" title="Remove quote" aria-label="Remove quote"><i
                                        class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                <div class="bitstream-composer-preview-quote-card"></div>
                            </div>
                        </div>

                        <!-- Bottom bar: actions + status + submit — sticky on mobile -->
                        <div class="bitstream-composer-bottom-bar">
                            <!-- Action buttons row with anchored popovers -->
                            <div class="bitstream-composer-actions-row">
                                <!-- Rebit Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="rebit"
                                        title="Add Link / Rebit" aria-label="Add Link / Rebit">
                                        <i class="fa-solid fa-link" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-rebit" id="bitstream-composer-popover-rebit" hidden>
                                        <div class="bitstream-composer-popover-header">
                                            <h4>Add Link</h4>
                                            <button type="button" class="bitstream-composer-popover-close" data-popover-close="rebit" aria-label="Close">&times;</button>
                                        </div>
                                        <div class="bitstream-composer-popover-body">
                                            <div class="bitstream-rebit-popover-row">
                                                <label for="bitstream-composer-rebit-popover-input">Link URL:</label>
                                                <div class="bitstream-rebit-popover-input-wrap">
                                                    <i class="fa-solid fa-link bitstream-rebit-popover-icon" aria-hidden="true"></i>
                                                    <input type="url" id="bitstream-composer-rebit-popover-input" class="bitstream-rebit-popover-input" placeholder="https://..." aria-label="Link URL" value="<?php echo esc_url($shared_url); ?>">
                                                </div>
                                            </div>
                                            <div class="bitstream-rebit-popover-status" id="bitstream-composer-rebit-popover-status" hidden></div>
                                        </div>
                                        <div class="bitstream-composer-popover-footer">
                                            <button type="button" class="bitstream-composer-popover-btn-clear" id="bitstream-composer-rebit-popover-cancel" data-popover-close="rebit">Cancel</button>
                                            <button type="button" class="bitstream-composer-popover-btn-confirm" id="bitstream-composer-rebit-popover-fetch">Attach Link</button>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Media Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="media"
                                        title="Add Media" aria-label="Add Media">
                                        <i class="fa-solid fa-photo-film" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-media" id="bitstream-composer-popover-media" hidden>
                                        <button type="button" class="bitstream-composer-popover-option" id="bitstream-popover-media-upload">
                                            <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                                            <span>Upload from Device</span>
                                        </button>
                                        <button type="button" class="bitstream-composer-popover-option" id="bitstream-popover-media-library">
                                            <i class="fa-solid fa-images" aria-hidden="true"></i>
                                            <span>WordPress Media Library</span>
                                        </button>
                                    </div>
                                </div>

                                <button type="button" class="bitstream-composer-action-btn bitstream-composer-save-draft-action"
                                    title="Save to Drafts" aria-label="Save to Drafts">
                                    <i class="fa-solid fa-file-lines" aria-hidden="true"></i>
                                </button>

                                <!-- Schedule Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="schedule"
                                        title="Schedule" aria-label="Schedule">
                                        <i class="fa-solid fa-clock" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-schedule" id="bitstream-composer-popover-schedule" hidden>
                                        <div class="bitstream-composer-popover-header">
                                            <h4>Schedule Bit</h4>
                                            <button type="button" class="bitstream-composer-popover-close" data-popover-close="schedule" aria-label="Close">&times;</button>
                                        </div>
                                        <div class="bitstream-composer-popover-body">
                                            <div class="bitstream-schedule-custom-row">
                                                <label for="bitstream-popover-schedule-datetime">Date &amp; Time:</label>
                                                <input type="datetime-local" id="bitstream-popover-schedule-datetime" class="bitstream-composer-schedule-datetime-input">
                                            </div>
                                        </div>
                                        <div class="bitstream-composer-popover-footer">
                                            <button type="button" class="bitstream-composer-popover-btn-clear" id="bitstream-popover-schedule-clear">Clear</button>
                                            <button type="button" class="bitstream-composer-popover-btn-confirm" id="bitstream-popover-schedule-set">Set Schedule</button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Mood Popover Anchor -->
                                <div class="bitstream-composer-popover-anchor">
                                    <button type="button" class="bitstream-composer-action-btn" data-composer-popover-trigger="mood"
                                        title="Mood" aria-label="Mood">
                                        <i class="fa-solid fa-face-smile" aria-hidden="true"></i>
                                    </button>
                                    <div class="bitstream-composer-popover bitstream-composer-popover-mood" id="bitstream-composer-popover-mood" hidden>
                                        <!-- Reaction bar (normal + edit mode) -->
                                        <div class="bitstream-mood-reactions-bar" id="bitstream-mood-reactions-bar">
                                            <div class="bitstream-mood-reactions-list" id="bitstream-mood-reactions-list"></div>
                                            <div class="bitstream-mood-actions-row">
                                                <div class="bitstream-mood-actions-left">
                                                    <button type="button" class="bitstream-mood-add-btn" id="bitstream-mood-add-trigger"
                                                        title="Add mood" aria-label="Add mood">
                                                        <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                                    </button>
                                                    <button type="button" class="bitstream-mood-edit-btn" id="bitstream-mood-edit-trigger"
                                                        title="Edit moods" aria-label="Edit moods">
                                                        <i class="fa-solid fa-pencil" aria-hidden="true"></i>
                                                    </button>
                                                </div>
                                                <span class="bitstream-mood-edit-hint" id="bitstream-mood-edit-hint"></span>
                                            </div>
                                        </div>
                                        <!-- Inline creator / editor form -->
                                        <div class="bitstream-mood-creator" id="bitstream-mood-creator" hidden>
                                            <button type="button" class="bitstream-mood-creator-emoji-btn" id="bitstream-mood-creator-emoji-trigger"
                                                title="Choose emoji" aria-label="Choose emoji">
                                                <span class="bs-creator-emoji-val">😊</span>
                                            </button>
                                            <input type="hidden" id="bitstream-mood-custom-emoji" value="😊">
                                            <input type="text" id="bitstream-mood-custom-emotion" class="bitstream-mood-creator-input"
                                                placeholder="Feeling..." maxlength="25" autocomplete="off">
                                            <button type="button" class="bitstream-mood-creator-confirm" id="bitstream-mood-creator-confirm"
                                                title="Save mood" aria-label="Save mood">
                                                <i class="fa-solid fa-check" aria-hidden="true"></i>
                                            </button>
                                            <button type="button" class="bitstream-mood-creator-back" id="bitstream-mood-creator-back"
                                                title="Cancel" aria-label="Cancel">
                                                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                        <!-- Undo toast -->
                                        <div class="bitstream-mood-undo-toast" id="bitstream-mood-undo-toast" hidden>
                                            <span class="bitstream-mood-undo-msg">Mood removed</span>
                                            <button type="button" class="bitstream-mood-undo-btn" id="bitstream-mood-undo-btn">Undo</button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Right-aligned Drafts & Scheduled List triggers (icon + counter) -->
                                <div class="bitstream-composer-actions-right">
                                    <button type="button" class="bitstream-composer-action-btn bitstream-composer-count-btn" data-composer-modal-trigger="drafts" title="Drafts" aria-label="Drafts"<?php echo ($draft_count === 0 ? ' hidden' : ''); ?>>
                                        <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                        <span class="bitstream-composer-pill-count"><?php echo $draft_count; ?></span>
                                    </button>
                                    <button type="button" class="bitstream-composer-action-btn bitstream-composer-count-btn" data-composer-modal-trigger="scheduled-list" title="Scheduled Bits" aria-label="Scheduled Bits"<?php echo ($future_count === 0 ? ' hidden' : ''); ?>>
                                        <i class="fa-regular fa-clock" aria-hidden="true"></i>
                                        <span class="bitstream-composer-pill-count"><?php echo $future_count; ?></span>
                                    </button>
                                </div>
                            </div>

                            <!-- Status row -->
                            <div class="bitstream-composer-status bitstream-sidebar-composer-status" aria-live="polite"></div>

                            <!-- Submit Row -->
                            <div class="bitstream-composer-submit-row" style="width: 100%;">
                                <button type="submit" class="bitstream-composer-submit bitstream-composer-submit"
                                    style="width: 100%;">Post Bit</button>
                            </div>
                        </div>
                    </form>

                </div>
            </div>

            <!-- ═══ DRAFTS LIST MODAL ═══ -->
            <div class="bitstream-composer-modal bitstream-composer-modal-drafts" hidden>
                <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="drafts"></div>
                <div class="bitstream-composer-modal-dialog bitstream-composer-modal-dialog-wide" role="dialog"
                    aria-modal="true" aria-label="Drafts">
                    <header class="bitstream-composer-modal-header">
                        <h3>Drafts</h3>
                        <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="drafts"
                            aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                    </header>
                    <div class="bitstream-settings-tabs" style="padding: 0 1.4rem; margin-bottom: 0;">
                        <button type="button"
                            class="bitstream-settings-tab bitstream-composer-drafts-filter-btn is-active"
                            data-filter="all"><i class="fa-solid fa-list" aria-hidden="true"></i> <span>All</span></button>
                        <button type="button" class="bitstream-settings-tab bitstream-composer-drafts-filter-btn"
                            data-filter="bit"><i class="fa-solid fa-comment" aria-hidden="true"></i> <span>Bits</span></button>
                        <button type="button" class="bitstream-settings-tab bitstream-composer-drafts-filter-btn"
                            data-filter="rebit"><i class="fa-solid fa-link" aria-hidden="true"></i> <span>Rebits</span></button>
                    </div>
                    <div class="bitstream-composer-modal-body">
                        <div class="bitstream-scheduled-list bitstream-composer-drafts-list">
                            <?php if ($drafts_query->have_posts()): ?>
                                <?php while ($drafts_query->have_posts()):
                                    $drafts_query->the_post(); ?>
                                    <?php
                                    $draft_id = get_the_ID();
                                    $is_rebit = !empty(get_post_meta($draft_id, 'bitstream_rebit_url', true));
                                    $row_type = $is_rebit ? 'rebit' : 'bit';
                                    $is_highlighted = ($highlight_draft_id > 0 && $highlight_draft_id === $draft_id);
                                    ?>
                                    <article
                                        class="bitstream-scheduled-item bitstream-composer-draft-item <?php echo $is_highlighted ? 'is-highlighted' : ''; ?>"
                                        data-type="<?php echo esc_attr($row_type); ?>"
                                        data-post-id="<?php echo esc_attr($draft_id); ?>">
                                        <div class="bitstream-composer-scheduled-info">
                                            <?php self::render_composer_item_preview($draft_id, 'draft'); ?>
                                        </div>
                                        <div class="bitstream-composer-scheduled-actions">
                                            <button type="button"
                                                class="bitstream-composer-draft-load bitstream-composer-action-btn"
                                                data-post-id="<?php echo esc_attr($draft_id); ?>" title="Edit draft"
                                                aria-label="Edit draft">
                                                <i class="fa-solid fa-pencil" aria-hidden="true"></i>
                                            </button>
                                            <button type="button"
                                                class="bitstream-composer-draft-delete bitstream-composer-action-btn is-danger"
                                                data-post-id="<?php echo esc_attr($draft_id); ?>" title="Delete draft"
                                                aria-label="Delete draft">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </article>
                                <?php endwhile; ?>
                                <?php wp_reset_postdata(); ?>
                            <?php else: ?>
                                <p class="bitstream-composer-scheduled-empty">No drafts yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ═══ CROPPER MODAL ═══ -->
            <div class="bitstream-cropper-modal" hidden>
                <div class="bitstream-cropper-backdrop" data-cropper-close="true"></div>
                <div class="bitstream-cropper-dialog" role="dialog" aria-modal="true" aria-label="Crop Image">
                    <header class="bitstream-cropper-header">
                        <h3>Crop Image</h3>
                        <button type="button" class="bitstream-cropper-close" data-cropper-close="true"
                            aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                    </header>
                    <div class="bitstream-cropper-body">
                        <div class="bitstream-cropper-stage">
                            <img class="bitstream-cropper-image" src="" alt="">
                            <div class="bitstream-cropper-selection" aria-hidden="true">
                                <span class="bitstream-cropper-handle handle-nw" data-handle="nw"></span>
                                <span class="bitstream-cropper-handle handle-ne" data-handle="ne"></span>
                                <span class="bitstream-cropper-handle handle-n" data-handle="n"></span>
                                <span class="bitstream-cropper-handle handle-e" data-handle="e"></span>
                                <span class="bitstream-cropper-handle handle-s" data-handle="s"></span>
                                <span class="bitstream-cropper-handle handle-w" data-handle="w"></span>
                                <span class="bitstream-cropper-handle handle-sw" data-handle="sw"></span>
                                <span class="bitstream-cropper-handle handle-se" data-handle="se"></span>
                            </div>
                        </div>
                        <div class="bitstream-cropper-meta">
                            <p class="bitstream-cropper-help"><i class="fa-solid fa-circle-info"></i> Drag to select or resize the
                                crop area.</p>
                            <span class="bitstream-cropper-size">Size: --</span>
                        </div>
                    </div>
                    <footer class="bitstream-cropper-footer">
                        <button type="button" class="bitstream-cropper-cancel" data-cropper-close="true">Cancel</button>
                        <button type="button" class="bitstream-cropper-apply">Crop &amp; Use Image</button>
                    </footer>
                </div>
            </div>

            <!-- ═══ SCHEDULED POSTS LIST MODAL ═══ -->
            <div class="bitstream-composer-modal bitstream-composer-modal-scheduled-list" hidden>
                <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="scheduled-list"></div>
                <div class="bitstream-composer-modal-dialog bitstream-composer-modal-dialog-wide" role="dialog"
                    aria-modal="true" aria-label="Scheduled Posts">
                    <header class="bitstream-composer-modal-header">
                        <h3>Scheduled Posts</h3>
                        <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="scheduled-list"
                            aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                    </header>
                    <div class="bitstream-settings-tabs" style="padding: 0 1.4rem; margin-bottom: 0;">
                        <button type="button"
                            class="bitstream-settings-tab bitstream-composer-scheduled-filter-btn is-active"
                            data-filter="all"><i class="fa-solid fa-list" aria-hidden="true"></i> <span>All</span></button>
                        <button type="button" class="bitstream-settings-tab bitstream-composer-scheduled-filter-btn"
                            data-filter="bit"><i class="fa-solid fa-comment" aria-hidden="true"></i> <span>Bits</span></button>
                        <button type="button" class="bitstream-settings-tab bitstream-composer-scheduled-filter-btn"
                            data-filter="rebit"><i class="fa-solid fa-link" aria-hidden="true"></i> <span>Rebits</span></button>
                    </div>
                    <div class="bitstream-composer-modal-body">
                        <div class="bitstream-scheduled-list bitstream-composer-scheduled-list">
                            <?php if ($scheduled_query->have_posts()): ?>
                                <?php while ($scheduled_query->have_posts()):
                                    $scheduled_query->the_post(); ?>
                                    <?php
                                    $scheduled_id = get_the_ID();
                                    $is_rebit = !empty(get_post_meta($scheduled_id, 'bitstream_rebit_url', true));
                                    $row_type = $is_rebit ? 'rebit' : 'bit';
                                    $is_highlighted = ($highlight_scheduled_id > 0 && $highlight_scheduled_id === $scheduled_id);
                                    ?>
                                    <article
                                        class="bitstream-scheduled-item bitstream-composer-scheduled-item <?php echo $is_highlighted ? 'is-highlighted' : ''; ?>"
                                        data-type="<?php echo esc_attr($row_type); ?>"
                                        data-post-id="<?php echo esc_attr($scheduled_id); ?>">
                                        <div class="bitstream-composer-scheduled-info">
                                            <?php self::render_composer_item_preview($scheduled_id, 'scheduled'); ?>
                                        </div>
                                        <div class="bitstream-composer-scheduled-actions">
                                            <button type="button"
                                                class="bitstream-composer-scheduled-load bitstream-composer-action-btn"
                                                data-post-id="<?php echo esc_attr($scheduled_id); ?>" title="Edit scheduled bit"
                                                aria-label="Edit scheduled bit">
                                                <i class="fa-solid fa-pencil" aria-hidden="true"></i>
                                            </button>
                                            <button type="button"
                                                class="bitstream-composer-scheduled-delete bitstream-composer-action-btn is-danger"
                                                data-post-id="<?php echo esc_attr($scheduled_id); ?>" title="Delete scheduled bit"
                                                aria-label="Delete scheduled bit">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </article>
                                <?php endwhile; ?>
                                <?php wp_reset_postdata(); ?>
                            <?php else: ?>
                                <p class="bitstream-composer-scheduled-empty">No scheduled Bits or Rebits yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <?php if (current_user_can('manage_options')): ?>
                <!-- ═══ SETTINGS MODAL ═══ -->
                <div class="bitstream-composer-modal bitstream-composer-modal-settings" hidden>
                    <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="settings"></div>
                    <div class="bitstream-composer-modal-dialog bitstream-composer-modal-dialog-wide" role="dialog"
                        aria-modal="true" aria-label="Settings">
                        <header class="bitstream-composer-modal-header">
                            <h3>Settings</h3>
                            <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="settings"
                                aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                        </header>
                        <div class="bitstream-composer-modal-body">
                            <?php
                            if (class_exists('BitStream_Plugin')) {
                                $plugin = BitStream_Plugin::get_instance();
                                $shortcodes = $plugin ? $plugin->get_component('shortcodes') : null;
                                if ($shortcodes && method_exists($shortcodes, 'render_settings')) {
                                    echo $shortcodes->render_settings([]);
                                } else {
                                    echo do_shortcode('[bitstream_settings]');
                                }
                            } else {
                                echo do_shortcode('[bitstream_settings]');
                            }
                            ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the About Box
     */
    public static function render_about_box()
    {
        ob_start();
        ?>
        <div class="bitstream-about-box"
            style="font-size: 0.85rem; color: var(--wp--preset--color--secondary, #666); text-align: center;">
            <p style="margin: 0 0 0.5rem; font-weight: 600;">
                BitStream v<?php echo esc_html(BITSTREAM_VERSION); ?>
            </p>
            <p style="margin: 0;">
                <a href="https://github.com/facundopignanelli/bitstream" target="_blank" rel="noopener"
                    style="color: inherit; text-decoration: none; display: inline-flex; align-items: center; gap: 0.35rem;">
                    <i class="fa-brands fa-github" aria-hidden="true" style="font-size: 1.1em;"></i> GitHub Repository
                </a>
            </p>
        </div>
        <?php
        return ob_get_clean();
    }

    public function __construct()
    {
        $this->register_shortcodes();
        add_action('wp_enqueue_scripts', [$this, 'enqueue_shortcode_assets']);
        add_filter('show_admin_bar', [__CLASS__, 'hide_mobile_admin_bar']);
        add_action('clean_post_cache', [__CLASS__, 'clear_feed_page_url_cache']);
        add_action('transition_post_status', [__CLASS__, 'flush_user_post_counts_on_transition'], 10, 3);
        add_action('before_delete_post', [__CLASS__, 'flush_user_post_counts_on_delete']);
    }

    /**
     * Hide the WordPress admin bar on mobile BitStream frontend screens.
     *
     * @param bool $show Whether to show the admin bar.
     * @return bool
     */
    public static function hide_mobile_admin_bar($show)
    {
        if (!$show || is_admin() || !wp_is_mobile()) {
            return $show;
        }

        if (is_singular('bit') || is_post_type_archive('bit')) {
            return false;
        }

        if (is_singular()) {
            $post = get_post();
            if ($post instanceof WP_Post) {
                $content = (string) $post->post_content;
                if (has_shortcode($content, 'bitstream') || has_shortcode($content, 'bitstream_settings')) {
                    return false;
                }
            }
        }

        return $show;
    }

    /**
     * Register all shortcodes
     */
    public function register_shortcodes()
    {
        add_shortcode('bitstream', [$this, 'render_feed']);
        add_shortcode('bitstream_settings', [$this, 'render_settings']);
    }

    /**
     * Enqueue assets required by shortcodes
     */
    public function enqueue_shortcode_assets()
    {
        if (is_admin()) {
            return;
        }

        wp_enqueue_style('bitstream-font-awesome');
        wp_enqueue_style('bitstream-css', BITSTREAM_PLUGIN_URL . 'assets/css/bitstream.css', ['bitstream-font-awesome'], BITSTREAM_VERSION . '.' . filemtime(BITSTREAM_PLUGIN_PATH . 'assets/css/bitstream.css'));
        wp_enqueue_script('bitstream-js');
        wp_enqueue_script('comment-reply');

        if (is_user_logged_in() && current_user_can('edit_posts')) {
            wp_enqueue_media();
        }
    }

    /**
     * Render the main BitStream feed
     */
    public function render_feed($atts)
    {
        $atts = shortcode_atts([
            'posts_per_page' => 10,
            'paged' => get_query_var('paged') ?: 1,
            'limit' => '', // Preview mode: maximum number of posts to render
            'exact_limit' => '', // Preview mode: display exactly this many posts
            'infinite_scroll' => 'false', // Enable infinite scroll instead of load more button
            'show_load_more' => 'true', // Control whether to show load more button
            'mode' => '' // 'preview' = compact grid without sidebars/filters
        ], $atts);

        // Preview mode: render a minimal grid of the latest N bits
        if ($atts['mode'] === 'preview') {
            return $this->render_feed_preview($atts);
        }

        $requested_type = isset($_GET['bitstream_type']) ? sanitize_key(wp_unslash($_GET['bitstream_type'])) : 'all';
        $selected_type = in_array($requested_type, ['all', 'bits', 'rebits', 'emotions'], true) ? $requested_type : 'all';

        $requested_emotion = isset($_GET['bitstream_emotion']) ? sanitize_text_field(wp_unslash($_GET['bitstream_emotion'])) : '';
        $selected_emotion = trim($requested_emotion);

        $requested_month = isset($_GET['bitstream_month']) ? sanitize_text_field(wp_unslash($_GET['bitstream_month'])) : '';
        $selected_month = preg_match('/^\d{4}-\d{2}$/', $requested_month) ? $requested_month : '';

        $requested_search = isset($_GET['bitstream_search']) ? sanitize_text_field(wp_unslash($_GET['bitstream_search'])) : '';
        $selected_search = trim($requested_search);

        $requested_hashtag = isset($_GET['bitstream_hashtag']) ? sanitize_text_field(wp_unslash($_GET['bitstream_hashtag'])) : '';
        $selected_hashtag = preg_match('/^[A-Za-z][A-Za-z0-9_\x{00C0}-\x{024F}]*$/u', $requested_hashtag) ? $requested_hashtag : '';

        $intro_title = get_option('bitstream_feed_intro_title', 'About BitStream');
        $intro_text = get_option('bitstream_feed_intro_text', 'BitStream is a lightweight microblog where you can post Bits, share Rebits, and follow updates in one place.');

        // If limit is set, override posts_per_page and disable pagination
        $posts_per_page = !empty($atts['limit']) ? intval($atts['limit']) : intval($atts['posts_per_page']);
        $paged = !empty($atts['limit']) ? 1 : intval($atts['paged']);

        $query_args = [
            'post_type' => 'bit',
            'post_status' => 'publish',
            'posts_per_page' => $posts_per_page,
            'paged' => $paged,
            'orderby' => 'date',
            'order' => 'DESC'
        ];

        $meta_query = [];

        if ($selected_type === 'bits') {
            $meta_query[] = [
                'relation' => 'OR',
                [
                    'key' => 'bitstream_rebit_url',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key' => 'bitstream_rebit_url',
                    'value' => '',
                    'compare' => '=',
                ],
            ];
        } elseif ($selected_type === 'rebits') {
            $meta_query[] = [
                'key' => 'bitstream_rebit_url',
                'value' => '',
                'compare' => '!=',
            ];
        } elseif ($selected_type === 'emotions') {
            $meta_query[] = [
                'key' => '_bitstream_mood_emotion',
                'value' => '',
                'compare' => '!=',
            ];
        }

        if (!empty($selected_emotion)) {
            $meta_query[] = [
                'key' => '_bitstream_mood_emotion',
                'value' => $selected_emotion,
                'compare' => '=',
            ];
        }

        if (!empty($meta_query)) {
            if (count($meta_query) > 1) {
                $meta_query['relation'] = 'AND';
            }
            $query_args['meta_query'] = $meta_query;
        }

        if (!empty($selected_month)) {
            [$year, $month] = explode('-', $selected_month);
            $query_args['date_query'] = [
                [
                    'year' => intval($year),
                    'monthnum' => intval($month),
                ]
            ];
        }

        if (!empty($selected_search)) {
            $query_args['s'] = $selected_search;
        }

        $highlight_id = isset($_GET['highlight_bit']) ? intval($_GET['highlight_bit']) : 0;
        if ($highlight_id > 0) {
            $query_args['p'] = $highlight_id;
        }

        // Hashtag content filter — applied via posts_where
        if (!empty($selected_hashtag)) {
            $hashtag_term = $selected_hashtag;
            add_filter('posts_where', $bitstream_hashtag_where = static function ($where) use ($hashtag_term) {
                global $wpdb;
                if ($wpdb instanceof \wpdb) {
                    $like = '%#' . $wpdb->esc_like($hashtag_term) . '%';
                    $where .= $wpdb->prepare(" AND {$wpdb->posts}.post_content LIKE %s", $like);
                }
                return $where;
            });
        }

        $q = new WP_Query($query_args);

        // Remove the hashtag where filter after query
        if (!empty($selected_hashtag) && isset($bitstream_hashtag_where)) {
            remove_filter('posts_where', $bitstream_hashtag_where);
        }

        $max = $q->max_num_pages;
        $infinite_scroll = ($atts['infinite_scroll'] === 'true' || $atts['infinite_scroll'] === '1');
        $show_load_more = ($atts['show_load_more'] === 'true' || $atts['show_load_more'] === '1');
        $has_limit = !empty($atts['limit']);

        global $wpdb;
        $archive_rows = [];
        if (is_object($wpdb) && isset($wpdb->posts) && method_exists($wpdb, 'get_results')) {
            $posts_table = (string) $wpdb->posts;
            $archive_rows = $wpdb->get_results(
                "SELECT YEAR(post_date) AS y, MONTH(post_date) AS m, COUNT(ID) AS c
                 FROM {$posts_table}
                 WHERE post_type = 'bit' AND post_status = 'publish'
                 GROUP BY YEAR(post_date), MONTH(post_date)
                 ORDER BY post_date DESC
                 LIMIT 18"
            );
        }

        $base_filter_url = remove_query_arg([
            'bitstream_type',
            'bitstream_month',
            'bitstream_search',
            'bitstream_hashtag',
            'bitstream_emotion',
            'paged',
            'composer_tab',
            'show_drafts',
            'show_scheduled',
            'show_settings',
            'focus_composer',
            'quote_post_id',
            'highlight_bit',
            'highlight_scheduled',
            'open_comments',
            'share_target',
            'shared_id'
        ]);
        $build_filter_url = static function ($base_url, $type, $month, $search, $hashtag = '', $emotion = '') {
            $params = [];
            if (!empty($type) && $type !== 'all') {
                $params['bitstream_type'] = $type;
            }
            if (!empty($month)) {
                $params['bitstream_month'] = $month;
            }
            if (!empty($search)) {
                $params['bitstream_search'] = $search;
            }
            if (!empty($hashtag)) {
                $params['bitstream_hashtag'] = $hashtag;
            }
            if (!empty($emotion)) {
                $params['bitstream_emotion'] = $emotion;
            }
            return empty($params) ? $base_url : add_query_arg($params, $base_url);
        };

        ob_start();
        $current_page = intval($paged);
        $feed_classes = 'bitstream-feed';
        if ($infinite_scroll) {
            $feed_classes .= ' bitstream-infinite-scroll';
        }

        $has_active_filters = ($selected_type !== 'all') || !empty($selected_month) || !empty($selected_search) || !empty($selected_hashtag) || !empty($selected_emotion) || ($highlight_id > 0);
        $selected_month_label = '';
        if (!empty($selected_month)) {
            [$selected_year, $selected_month_num] = explode('-', $selected_month);
            $selected_month_label = date_i18n('F Y', mktime(0, 0, 0, intval($selected_month_num), 1, intval($selected_year)));
        }

        echo '<div class="bitstream-feed-layout">';

        $desktop_composer = self::render_composer_form();
        $desktop_rss_links = self::render_public_rss_links();
        $desktop_push_button = self::render_public_push_subscription_button();
        $desktop_about_box = self::render_about_box();

        echo '<div class="bitstream-feed-sidebar-column">';

        $hide_intro = (get_option('bitstream_hide_intro_for_logged_in', '0') === '1') && is_user_logged_in();
        if (!$hide_intro) {
            echo '<aside class="bitstream-feed-sidebar bitstream-feed-sidebar-intro">';
            echo '<div class="bitstream-intro-box">';
            echo '<h3 class="bitstream-feed-sidebar-title">' . esc_html($intro_title) . '</h3>';
            echo '<p class="bitstream-intro-text">' . nl2br(esc_html($intro_text)) . '</p>';
            echo '</div>';
            echo '</aside>';
        }

        echo '<div class="bitstream-feed-sidebar-left">';

        // Hashtag counts needed for sidebar and search screen
        $hashtag_counts = class_exists('BitStream_Content_Display') ? BitStream_Content_Display::get_hashtag_counts() : [];
        $emotion_counts = class_exists('BitStream_Content_Display') ? BitStream_Content_Display::get_emotion_counts() : [];


        echo '<div class="bitstream-feed-sidebar-tabs">';

        // Search Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-search" data-panel-id="search">';
        echo '<div class="bitstream-feed-sidebar">';
        echo '<form class="bitstream-filter-search" method="get" action="' . esc_url($base_filter_url) . '">';
        if ($selected_type !== 'all') {
            echo '<input type="hidden" name="bitstream_type" value="' . esc_attr($selected_type) . '">';
        }
        if (!empty($selected_month)) {
            echo '<input type="hidden" name="bitstream_month" value="' . esc_attr($selected_month) . '">';
        }
        if (!empty($selected_emotion)) {
            echo '<input type="hidden" name="bitstream_emotion" value="' . esc_attr($selected_emotion) . '">';
        }
        echo '<input type="search" name="bitstream_search" value="' . esc_attr($selected_search) . '" placeholder="Search posts...">';
        echo '<button type="submit">Search</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';

        // RSS Panel
        if (!empty($desktop_rss_links) || !empty($desktop_push_button)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-rss mobile-rss-panel hide-on-desktop" data-panel-id="rss">';
            echo '<div class="bitstream-feed-sidebar">';
            if (!empty($desktop_push_button)) {
                echo $desktop_push_button;
            }
            if (!empty($desktop_rss_links)) {
                echo $desktop_rss_links;
            }
            echo '</div>';
            echo '</div>';
        }

        // Filters Panel
        echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-filters hide-on-desktop" data-panel-id="filters">';
        echo '<div class="bitstream-feed-sidebar">';
        echo '<a class="bitstream-filter-link ' . (empty($selected_month) ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, $selected_type, '', $selected_search, $selected_hashtag, $selected_emotion)) . '">All dates</a>';
        if (!empty($archive_rows)) {
            $archive_by_year = [];
            foreach ($archive_rows as $row) {
                $year = intval($row->y);
                if (!isset($archive_by_year[$year])) {
                    $archive_by_year[$year] = [
                        'total' => 0,
                        'months' => [],
                    ];
                }

                $archive_by_year[$year]['total'] += intval($row->c);
                $archive_by_year[$year]['months'][] = [
                    'm' => intval($row->m),
                    'c' => intval($row->c),
                ];
            }

            $selected_year = !empty($selected_month) ? substr($selected_month, 0, 4) : '';
            $year_index = 0;

            foreach ($archive_by_year as $year => $year_data) {
                $is_open = ($selected_year === strval($year)) || (empty($selected_year) && $year_index === 0);
                echo '<details class="bitstream-archive-year"' . ($is_open ? ' data-default-open="1"' : '') . '>';
                echo '<summary class="bitstream-archive-year-summary">';
                echo '<span class="bitstream-archive-year-label">' . esc_html(strval($year)) . '</span>';
                echo '<span class="bitstream-archive-year-count">(' . intval($year_data['total']) . ')</span>';
                echo '</summary>';
                echo '<div class="bitstream-archive-months">';

                foreach ($year_data['months'] as $month_data) {
                    $month_value = sprintf('%04d-%02d', intval($year), intval($month_data['m']));
                    $is_active = ($selected_month === $month_value) ? ' is-active' : '';
                    $label = date_i18n('F', mktime(0, 0, 0, intval($month_data['m']), 1, intval($year)));
                    echo '<a class="bitstream-filter-link' . $is_active . '" href="' . esc_url($build_filter_url($base_filter_url, $selected_type, $month_value, $selected_search, $selected_hashtag, $selected_emotion)) . '">';
                    echo '<strong class="bitstream-archive-label">' . esc_html($label) . '</strong> <span class="bitstream-archive-count">(' . intval($month_data['c']) . ')</span>';
                    echo '</a>';
                }

                echo '</div>';
                echo '</details>';
                $year_index++;
            }

        }
        echo '</div>';

        echo '<div class="bitstream-feed-sidebar" style="margin-top: 0.75rem;">';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'all' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'all', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">All</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'bits' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'bits', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Bits</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'rebits' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'rebits', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Rebits</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'emotions' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'emotions', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Emotions</a>';
        echo '</div>';
        echo '</div>'; // End filters panel

        // Hashtags Panel
        if (!empty($hashtag_counts)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-hashtags" data-panel-id="hashtags">';
            echo '<div class="bitstream-feed-sidebar bitstream-hashtag-list">';
            foreach ($hashtag_counts as $tag => $count) {
                $is_active_tag = (mb_strtolower($selected_hashtag, 'UTF-8') === mb_strtolower($tag, 'UTF-8')) ? ' is-active' : '';
                // Keep selected type, month, and search when adding a hashtag filter
                $tag_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, $tag, $selected_emotion);
                echo '<a class="bitstream-filter-link bitstream-hashtag-sidebar-link' . $is_active_tag . '" href="' . esc_url($tag_url) . '">';
                echo '<span class="bitstream-hashtag-sidebar-tag">#' . esc_html($tag) . '</span>';
                echo '<span class="bitstream-archive-count">(' . intval($count) . ')</span>';
                echo '</a>';
            }
            echo '</div>';
            echo '</div>';
        }

        // Emotions Panel
        if (!empty($emotion_counts)) {
            echo '<div class="bitstream-feed-sidebar-panel bitstream-feed-sidebar-panel-emotions" data-panel-id="emotions">';
            echo '<div class="bitstream-feed-sidebar bitstream-emotion-list">';
            foreach ($emotion_counts as $key => $data) {
                $is_active_emotion = (mb_strtolower($selected_emotion, 'UTF-8') === $key) ? ' is-active' : '';
                $emotion_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, $selected_hashtag, $data['emotion']);
                echo '<a class="bitstream-filter-link bitstream-emotion-sidebar-link' . $is_active_emotion . '" href="' . esc_url($emotion_url) . '">';
                echo '<span class="bitstream-emotion-sidebar-tag">' . esc_html(trim($data['emoji'] . ' ' . $data['emotion'])) . '</span>';
                echo '<span class="bitstream-archive-count">(' . intval($data['count']) . ')</span>';
                echo '</a>';
            }
            echo '</div>';
            echo '</div>';
        }

        echo '</div>'; // End tabs
        echo '</div>'; // End sidebar left

        echo '</div>';

        echo '<main class="bitstream-feed-main">';

        if (!empty($desktop_composer)) {
            echo '<div class="bitstream-composer-container" style="margin-bottom: 1rem;">';
            echo $desktop_composer;
            echo '</div>';
        }

        if ($has_active_filters) {
            echo '<div class="bitstream-active-filters" aria-label="Active filters">';
            if ($highlight_id > 0) {
                $remove_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, $selected_hashtag, $selected_emotion);
                echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip bitstream-filter-chip-back" title="Go back to timeline"><i class="fa-solid fa-arrow-left" aria-hidden="true" style="margin-right: 6px;"></i> Go back</a>';
            } else {
                if ($selected_type !== 'all') {
                    if ($selected_type === 'rebits') {
                        $type_label = 'Rebits';
                    } elseif ($selected_type === 'emotions') {
                        $type_label = 'Emotions';
                    } else {
                        $type_label = 'Bits';
                    }
                    $remove_url = $build_filter_url($base_filter_url, 'all', $selected_month, $selected_search, $selected_hashtag, $selected_emotion);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">' . esc_html($type_label) . ' <i class="fa-solid fa-xmark" aria-hidden="true" style="margin-left: 6px; font-size: 0.9em; opacity: 0.6;"></i></a>';
                }
                if (!empty($selected_month_label)) {
                    $remove_url = $build_filter_url($base_filter_url, $selected_type, '', $selected_search, $selected_hashtag, $selected_emotion);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">' . esc_html($selected_month_label) . ' <i class="fa-solid fa-xmark" aria-hidden="true" style="margin-left: 6px; font-size: 0.9em; opacity: 0.6;"></i></a>';
                }
                if (!empty($selected_search)) {
                    $remove_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, '', $selected_hashtag, $selected_emotion);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">Search: ' . esc_html($selected_search) . ' <i class="fa-solid fa-xmark" aria-hidden="true" style="margin-left: 6px; font-size: 0.9em; opacity: 0.6;"></i></a>';
                }
                if (!empty($selected_hashtag)) {
                    $remove_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, '', $selected_emotion);
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">#' . esc_html($selected_hashtag) . ' <i class="fa-solid fa-xmark" aria-hidden="true" style="margin-left: 6px; font-size: 0.9em; opacity: 0.6;"></i></a>';
                }
                if (!empty($selected_emotion)) {
                    $remove_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, $selected_hashtag, '');
                    echo '<a href="' . esc_url($remove_url) . '" class="bitstream-filter-chip" title="Remove filter">Emotion: ' . esc_html($selected_emotion) . ' <i class="fa-solid fa-xmark" aria-hidden="true" style="margin-left: 6px; font-size: 0.9em; opacity: 0.6;"></i></a>';
                }
                echo '<a class="bitstream-filter-chip bitstream-filter-chip-clear" href="' . esc_url($base_filter_url) . '">Clear all</a>';
            }
            echo '</div>';
        }

        if ($q->have_posts()) {
            echo '<div class="' . $feed_classes . '" data-page="' . $current_page . '" data-max-page="' . $max . '" data-infinite-scroll="' . ($infinite_scroll ? 'true' : 'false') . '" data-filter-type="' . esc_attr($selected_type) . '" data-filter-month="' . esc_attr($selected_month) . '" data-filter-search="' . esc_attr($selected_search) . '" data-filter-hashtag="' . esc_attr($selected_hashtag) . '" data-filter-emotion="' . esc_attr($selected_emotion) . '" data-highlight-bit="' . esc_attr($highlight_id) . '">';
            while ($q->have_posts()) {
                $q->the_post();
                echo BitStream_Content_Display::render_card(get_the_ID());
            }
            echo '</div>';

            if ($max > 1 && !$has_limit && $show_load_more && !$infinite_scroll) {
                echo '<button id="bitstream-load-more" class="bitstream-load-more">Load More</button>';
            }

            if ($infinite_scroll && $max > 1 && !$has_limit) {
                echo '<div class="bitstream-scroll-trigger" style="height: 1px; margin-top: 20px;"></div>';
            }
        } else {
            echo '<div class="' . $feed_classes . '">';
            echo '<div class="bit-card" style="padding: 3rem 1.5rem; text-align: center; border-radius: 15px; background: var(--bitstream-surface, #fff);">';
            echo '<p style="margin: 0; color: var(--bitstream-text-muted, #666); font-size: 1.05rem;">No Bits found for this filter.</p>';
            echo '</div>';
            echo '</div>';
        }
        echo '</main>';

        echo '<div class="bitstream-feed-sidebar-right">';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'all' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'all', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">All</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'bits' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'bits', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Bits</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'rebits' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'rebits', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Rebits</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'emotions' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'emotions', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Emotions</a>';
        echo '</div>';
        echo '</aside>';

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        echo '<a class="bitstream-filter-link ' . (empty($selected_month) ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, $selected_type, '', $selected_search, $selected_hashtag, $selected_emotion)) . '">All dates</a>';
        if (!empty($archive_rows)) {
            $archive_by_year = [];
            foreach ($archive_rows as $row) {
                $year = intval($row->y);
                if (!isset($archive_by_year[$year])) {
                    $archive_by_year[$year] = [
                        'total' => 0,
                        'months' => [],
                    ];
                }

                $archive_by_year[$year]['total'] += intval($row->c);
                $archive_by_year[$year]['months'][] = [
                    'm' => intval($row->m),
                    'c' => intval($row->c),
                ];
            }

            $selected_year = !empty($selected_month) ? substr($selected_month, 0, 4) : '';
            $year_index = 0;

            foreach ($archive_by_year as $year => $year_data) {
                $is_open = ($selected_year === strval($year)) || (empty($selected_year) && $year_index === 0);
                echo '<details class="bitstream-archive-year"' . ($is_open ? ' data-default-open="1"' : '') . '>';
                echo '<summary class="bitstream-archive-year-summary">';
                echo '<span class="bitstream-archive-year-label">' . esc_html(strval($year)) . '</span>';
                echo '<span class="bitstream-archive-year-count">(' . intval($year_data['total']) . ')</span>';
                echo '</summary>';
                echo '<div class="bitstream-archive-months">';

                foreach ($year_data['months'] as $month_data) {
                    $month_value = sprintf('%04d-%02d', intval($year), intval($month_data['m']));
                    $is_active = ($selected_month === $month_value) ? ' is-active' : '';
                    $label = date_i18n('F', mktime(0, 0, 0, intval($month_data['m']), 1, intval($year)));
                    echo '<a class="bitstream-filter-link' . $is_active . '" href="' . esc_url($build_filter_url($base_filter_url, $selected_type, $month_value, $selected_search, $selected_hashtag, $selected_emotion)) . '">';
                    echo '<strong class="bitstream-archive-label">' . esc_html($label) . '</strong> <span class="bitstream-archive-count">(' . intval($month_data['c']) . ')</span>';
                    echo '</a>';
                }

                echo '</div>';
                echo '</details>';
                $year_index++;
            }

        }
        echo '</div>';
        echo '</aside>';

        if (!empty($desktop_rss_links) || !empty($desktop_push_button) || current_user_can('manage_options')) {
            echo '<aside class="hide-on-mobile">';
            echo '<div class="bitstream-feed-sidebar">';
            if (!empty($desktop_push_button)) {
                echo $desktop_push_button;
            }
            if (!empty($desktop_rss_links)) {
                echo $desktop_rss_links;
            }
            if (current_user_can('manage_options')) {
                echo '<a class="bitstream-filter-link bitstream-quick-action-link bitstream-settings-link" href="#" data-composer-modal-trigger="settings">';
                echo '<i class="fa-solid fa-gear" aria-hidden="true"></i>';
                echo '<span>Settings</span>';
                echo '</a>';
            }
            echo '</div>';
            echo '</aside>';
        }

        // Desktop: visitor light/dark switch (same control as the mobile More sheet).
        $bs_desktop_toggle = class_exists('BitStream_Colors') ? BitStream_Colors::visitor_toggle_html('bs-sidebar-appearance-title') : '';
        if ($bs_desktop_toggle !== '') {
            echo '<aside class="hide-on-mobile">';
            echo '<div class="bitstream-feed-sidebar bitstream-appearance-panel">';
            echo '<p class="bitstream-appearance-panel-title" id="bs-sidebar-appearance-title">Appearance</p>';
            echo $bs_desktop_toggle; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in visitor_toggle_html()
            echo '</div>';
            echo '</aside>';
        }

        echo '<aside class="hide-on-mobile">';
        echo '<div class="bitstream-feed-sidebar">';
        echo $desktop_about_box;
        echo '</div>';
        echo '</aside>';

        echo '</div>'; // End sidebar right
        echo '</div>'; // End feed layout

        $filters_active = $has_active_filters ? '1' : '0';
        $nav_classes = 'bitstream-bottom-nav';

        $highlight_id = isset($_GET['highlight_bit']) ? intval($_GET['highlight_bit']) : 0;
        $home_icon = ($highlight_id > 0) ? 'fa-arrow-left' : 'fa-house';
        $home_label = ($highlight_id > 0) ? 'Go back to timeline' : 'Home';
        $home_text = ($highlight_id > 0) ? 'Back' : 'Home';
        $home_title = ($highlight_id > 0) ? ' title="Go back to timeline"' : '';

        echo '<nav class="' . esc_attr($nav_classes) . '" role="navigation" aria-label="Main navigation" data-filters-active="' . esc_attr($filters_active) . '">';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-home" data-feed-url="' . esc_url($base_filter_url) . '" aria-label="' . esc_attr($home_label) . '"' . $home_title . '>';
        echo '<i class="fa-solid ' . esc_attr($home_icon) . '" aria-hidden="true"></i><span>' . esc_html($home_text) . '</span></button>';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-search" aria-label="Search &amp; Filter">';
        echo '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span>Search</span></button>';
        echo '<button class="bitstream-bottom-nav-btn" id="bs-nav-more" aria-label="More options">';
        echo '<i class="fa-solid fa-ellipsis" aria-hidden="true"></i><span>More</span></button>';
        echo '</nav>';

        // Search Screen (mobile only)
        echo '<div class="bitstream-mobile-screen" id="bs-search-screen" hidden>';
        echo '<div class="bitstream-mobile-screen-header">';
        echo '<h2>Search &amp; Filter</h2>';
        echo '<button class="bitstream-mobile-screen-close" id="bs-search-screen-close" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        echo '</div>';
        echo '<div class="bitstream-mobile-screen-body">';

        // Search form
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Search</p>';
        echo '<form class="bitstream-filter-search" method="get" action="' . esc_url($base_filter_url) . '">';
        if ($selected_type !== 'all') {
            echo '<input type="hidden" name="bitstream_type" value="' . esc_attr($selected_type) . '">';
        }
        if (!empty($selected_month)) {
            echo '<input type="hidden" name="bitstream_month" value="' . esc_attr($selected_month) . '">';
        }
        if (!empty($selected_emotion)) {
            echo '<input type="hidden" name="bitstream_emotion" value="' . esc_attr($selected_emotion) . '">';
        }
        echo '<input type="search" name="bitstream_search" value="' . esc_attr($selected_search) . '" placeholder="Search posts...">';
        echo '<button type="submit">Search</button>';
        echo '</form>';
        echo '</div>';

        // Content type filter
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Content type</p>';
        echo '<div class="bitstream-feed-sidebar">';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'all' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'all', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">All</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'bits' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'bits', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Bits</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'rebits' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'rebits', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Rebits</a>';
        echo '<a class="bitstream-filter-link ' . ($selected_type === 'emotions' ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, 'emotions', $selected_month, $selected_search, $selected_hashtag, $selected_emotion)) . '">Emotions</a>';
        echo '</div>';
        echo '</div>';

        // Date / archive filter
        echo '<div class="bs-search-section">';
        echo '<p class="bs-search-section-title">Date</p>';
        echo '<div class="bitstream-feed-sidebar">';
        echo '<a class="bitstream-filter-link ' . (empty($selected_month) ? 'is-active' : '') . '" href="' . esc_url($build_filter_url($base_filter_url, $selected_type, '', $selected_search, $selected_hashtag, $selected_emotion)) . '">All dates</a>';
        if (!empty($archive_rows)) {
            $archive_by_year_search = [];
            foreach ($archive_rows as $row) {
                $year = intval($row->y);
                if (!isset($archive_by_year_search[$year])) {
                    $archive_by_year_search[$year] = ['total' => 0, 'months' => []];
                }
                $archive_by_year_search[$year]['total'] += intval($row->c);
                $archive_by_year_search[$year]['months'][] = ['m' => intval($row->m), 'c' => intval($row->c)];
            }
            $sel_year_s = !empty($selected_month) ? substr($selected_month, 0, 4) : '';
            $yr_idx_s = 0;
            foreach ($archive_by_year_search as $year => $year_data) {
                $is_open = ($sel_year_s === strval($year)) || (empty($sel_year_s) && $yr_idx_s === 0);
                echo '<details class="bitstream-archive-year"' . ($is_open ? ' open' : '') . '>';
                echo '<summary class="bitstream-archive-year-summary">';
                echo '<span class="bitstream-archive-year-label">' . esc_html(strval($year)) . '</span>';
                echo '<span class="bitstream-archive-year-count">(' . intval($year_data['total']) . ')</span>';
                echo '</summary><div class="bitstream-archive-months">';
                foreach ($year_data['months'] as $month_data) {
                    $month_value = sprintf('%04d-%02d', intval($year), intval($month_data['m']));
                    $is_active = ($selected_month === $month_value) ? ' is-active' : '';
                    $label = date_i18n('F', mktime(0, 0, 0, intval($month_data['m']), 1, intval($year)));
                    echo '<a class="bitstream-filter-link' . $is_active . '" href="' . esc_url($build_filter_url($base_filter_url, $selected_type, $month_value, $selected_search, $selected_hashtag, $selected_emotion)) . '">';
                    echo '<strong class="bitstream-archive-label">' . esc_html($label) . '</strong> <span class="bitstream-archive-count">(' . intval($month_data['c']) . ')</span>';
                    echo '</a>';
                }
                echo '</div></details>';
                $yr_idx_s++;
            }
        }
        echo '</div></div>';

        // Hashtags
        if (!empty($hashtag_counts)) {
            echo '<div class="bs-search-section">';
            echo '<p class="bs-search-section-title">Hashtags</p>';
            echo '<div class="bitstream-feed-sidebar bitstream-hashtag-list">';
            foreach ($hashtag_counts as $tag => $count) {
                $is_active_tag = (mb_strtolower($selected_hashtag, 'UTF-8') === mb_strtolower($tag, 'UTF-8')) ? ' is-active' : '';
                $tag_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, $tag, $selected_emotion);
                echo '<a class="bitstream-filter-link bitstream-hashtag-sidebar-link' . $is_active_tag . '" href="' . esc_url($tag_url) . '">';
                echo '<span class="bitstream-hashtag-sidebar-tag">#' . esc_html($tag) . '</span>';
                echo '<span class="bitstream-archive-count">(' . intval($count) . ')</span>';
                echo '</a>';
            }
            echo '</div></div>';
        }

        // Emotions
        if (!empty($emotion_counts)) {
            echo '<div class="bs-search-section">';
            echo '<p class="bs-search-section-title">Emotions</p>';
            echo '<div class="bitstream-feed-sidebar bitstream-emotion-list">';
            foreach ($emotion_counts as $key => $data) {
                $is_active_emotion = (mb_strtolower($selected_emotion, 'UTF-8') === $key) ? ' is-active' : '';
                $emotion_url = $build_filter_url($base_filter_url, $selected_type, $selected_month, $selected_search, $selected_hashtag, $data['emotion']);
                echo '<a class="bitstream-filter-link bitstream-emotion-sidebar-link' . $is_active_emotion . '" href="' . esc_url($emotion_url) . '">';
                echo '<span class="bitstream-emotion-sidebar-tag">' . esc_html(trim($data['emoji'] . ' ' . $data['emotion'])) . '</span>';
                echo '<span class="bitstream-archive-count">(' . intval($data['count']) . ')</span>';
                echo '</a>';
            }
            echo '</div></div>';
        }

        echo '</div></div>'; // End search screen body + screen

        // More Sheet (mobile only)
        echo '<div class="bitstream-bottom-sheet-backdrop" id="bs-more-backdrop" hidden></div>';
        echo '<div class="bitstream-bottom-sheet" id="bs-more-sheet" hidden role="dialog" aria-modal="true" aria-label="More options">';
        echo '<div class="bitstream-bottom-sheet-handle" aria-hidden="true"></div>';
        echo '<div class="bitstream-bottom-sheet-header">';
        echo '<h2>More</h2>';
        echo '<button class="bitstream-bottom-sheet-close" id="bs-more-sheet-close" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        echo '</div>';
        echo '<div class="bitstream-bottom-sheet-body">';

        if (!is_user_logged_in()) {
            echo '<a class="bs-more-row" href="' . esc_url(wp_login_url(get_permalink())) . '">';
            echo '<i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i><span>Log in</span>';
            echo '</a>';
        }

        if (!empty($desktop_push_button)) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title">Notifications</p>';
            echo $desktop_push_button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
        }

        if (!empty($desktop_rss_links)) {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title">RSS Feeds</p>';
            echo $desktop_rss_links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '</div>';
        }

        // Appearance: each visitor's own light/dark choice, saved on their device (hidden when the admin turned it off).
        $bs_mobile_toggle = class_exists('BitStream_Colors') ? BitStream_Colors::visitor_toggle_html('bs-more-appearance-title') : '';
        if ($bs_mobile_toggle !== '') {
            echo '<div class="bs-more-section">';
            echo '<p class="bs-more-section-title" id="bs-more-appearance-title">Appearance</p>';
            echo $bs_mobile_toggle; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in visitor_toggle_html()
            echo '</div>';
        }

        echo '<div class="bs-more-section">';
        echo '<p class="bs-more-section-title">General</p>';


        if (current_user_can('manage_options')) {
            echo '<a class="bs-more-row" href="#" data-composer-modal-trigger="settings">';
            echo '<i class="fa-solid fa-gear" aria-hidden="true"></i><span>Settings</span>';
            echo '</a>';
        }

        echo '<a class="bs-more-row" href="#" id="bs-more-about-trigger">';
        echo '<i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>About</span>';
        echo '</a>';
        echo '</div>';

        echo '</div></div>'; // End more sheet body + sheet

        // About Modal (mobile only, standalone)
        echo '<div class="bitstream-composer-modal bitstream-composer-modal-about" id="bs-about-modal" hidden>';
        echo '<div class="bitstream-composer-modal-backdrop" id="bs-about-modal-close-backdrop"></div>';
        echo '<div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true" aria-label="About BitStream">';
        echo '<header class="bitstream-composer-modal-header">';
        echo '<h3>About BitStream</h3>';
        echo '<button type="button" class="bitstream-composer-modal-close" id="bs-about-modal-close-btn" aria-label="Close">';
        echo '<i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        echo '</header>';
        echo '<div class="bitstream-composer-modal-body" style="padding: 1.5rem 1.4rem;">';
        echo self::render_about_box(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        echo '<footer class="bitstream-composer-modal-footer">';
        echo '<button type="button" class="bitstream-composer-modal-cancel" id="bs-about-modal-cancel-btn">Close</button>';
        echo '</footer>';
        echo '</div></div>';
        
        if (current_user_can('edit_posts')) {
            echo '<button type="button" class="bitstream-compose-fab hide-on-desktop" id="bs-compose-fab" aria-label="Compose">';
            echo '<i class="fa-solid fa-pen" aria-hidden="true"></i>';
            echo '</button>';
        }

        wp_reset_postdata();
        return ob_get_clean();
    }

    /**
     * Render a compact preview grid of the latest N bits.
     * Used via [bitstream mode="preview" limit="6"] or [bitstream mode="preview" exact_limit="6"].
     * No sidebars, filters, search, or pagination are rendered.
     */
    private function render_feed_preview($atts)
    {
        $exact_limit = !empty($atts['exact_limit']) ? absint($atts['exact_limit']) : 0;
        $has_exact_limit = $exact_limit > 0;
        $cap_limit = (!$has_exact_limit && !empty($atts['limit'])) ? absint($atts['limit']) : 0;
        $batch_size = $has_exact_limit ? $exact_limit : ($cap_limit > 0 ? min(10, $cap_limit) : 10);

        $q = new WP_Query([
            'post_type' => 'bit',
            'post_status' => 'publish',
            'posts_per_page' => $batch_size,
            'paged' => 1,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        ob_start();
        echo '<div class="bitstream-preview-grid" data-preview-auto-fill="' . ($has_exact_limit ? 'false' : 'true') . '" data-preview-page="1" data-preview-max-page="' . esc_attr($q->max_num_pages) . '" data-preview-loaded-count="' . esc_attr($q->post_count) . '" data-preview-max-posts="' . esc_attr($cap_limit) . '">';

        if ($q->have_posts()) {
            while ($q->have_posts()) {
                $q->the_post();
                echo BitStream_Content_Display::render_card(get_the_ID(), false, ['comment_action' => 'link', 'is_preview' => true]);
            }
        } else {
            echo '<p style="grid-column:1/-1;text-align:center;color:var(--bitstream-text-muted, #666);">No Bits found.</p>';
        }

        echo '</div>';
        wp_reset_postdata();
        return ob_get_clean();
    }

    /**
     * Render the BitStream Settings tabbed interface
     */
    public function render_settings($atts)
    {
        if (!is_user_logged_in()) {
            return '<p>Please log in to access settings.</p>';
        }

        if (!current_user_can('manage_options')) {
            return '<p>You do not have permission to access settings.</p>';
        }

        $requested_tab = isset($_GET['settings_tab']) ? sanitize_key(wp_unslash($_GET['settings_tab'])) : 'personalisation';
        $valid_tabs = ['personalisation', 'mappings', 'rss', 'push', 'advanced'];
        $initial_tab = in_array($requested_tab, $valid_tabs, true) ? $requested_tab : 'personalisation';

        $is_personalisation = ($initial_tab === 'personalisation');
        $is_mappings = ($initial_tab === 'mappings');
        $is_rss = ($initial_tab === 'rss');
        $is_push = ($initial_tab === 'push');
        $is_advanced = ($initial_tab === 'advanced');

        ob_start();
        ?>
        <section class="bitstream-settings">
            <div class="bitstream-settings-tabs" role="tablist" aria-label="BitStream Settings">
                <button type="button" class="bitstream-settings-tab <?php echo $is_personalisation ? 'is-active' : ''; ?>"
                    data-settings-tab="personalisation" role="tab"
                    aria-selected="<?php echo $is_personalisation ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-palette" aria-hidden="true"></i> Personalisation
                </button>
                <button type="button" class="bitstream-settings-tab <?php echo $is_mappings ? 'is-active' : ''; ?>"
                    data-settings-tab="mappings" role="tab" aria-selected="<?php echo $is_mappings ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-sitemap" aria-hidden="true"></i> ReBit Mappings
                </button>
                <button type="button" class="bitstream-settings-tab <?php echo $is_rss ? 'is-active' : ''; ?>"
                    data-settings-tab="rss" role="tab" aria-selected="<?php echo $is_rss ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-rss" aria-hidden="true"></i> RSS Feeds
                </button>
                <button type="button" class="bitstream-settings-tab <?php echo $is_push ? 'is-active' : ''; ?>"
                    data-settings-tab="push" role="tab" aria-selected="<?php echo $is_push ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-bell" aria-hidden="true"></i> Notifications
                </button>
                <?php if (current_user_can('manage_options')): ?>
                    <button type="button" class="bitstream-settings-tab <?php echo $is_advanced ? 'is-active' : ''; ?>"
                        data-settings-tab="advanced" role="tab" aria-selected="<?php echo $is_advanced ? 'true' : 'false'; ?>">
                        <i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i> Advanced
                    </button>
                    <?php
                endif; ?>
            </div>

            <!-- Personalisation Panel -->
            <div class="bitstream-settings-panel <?php echo $is_personalisation ? 'is-active' : ''; ?>"
                id="bitstream-settings-panel-personalisation" role="tabpanel" <?php echo $is_personalisation ? '' : 'hidden'; ?>>
                <?php $this->render_settings_personalisation(); ?>
            </div>

            <!-- ReBit Mappings Panel -->
            <div class="bitstream-settings-panel <?php echo $is_mappings ? 'is-active' : ''; ?>"
                id="bitstream-settings-panel-mappings" role="tabpanel" <?php echo $is_mappings ? '' : 'hidden'; ?>>
                <?php $this->render_settings_mappings(); ?>
            </div>

            <!-- RSS Feeds Panel -->
            <div class="bitstream-settings-panel <?php echo $is_rss ? 'is-active' : ''; ?>" id="bitstream-settings-panel-rss"
                role="tabpanel" <?php echo $is_rss ? '' : 'hidden'; ?>>
                <?php $this->render_settings_rss(); ?>
            </div>

            <!-- Notifications Panel -->
            <div class="bitstream-settings-panel <?php echo $is_push ? 'is-active' : ''; ?>" id="bitstream-settings-panel-push"
                role="tabpanel" <?php echo $is_push ? '' : 'hidden'; ?>>
                <?php $this->render_settings_push(); ?>
            </div>

            <!-- Advanced Panel -->
            <?php if (current_user_can('manage_options')): ?>
                <div class="bitstream-settings-panel <?php echo $is_advanced ? 'is-active' : ''; ?>"
                    id="bitstream-settings-panel-advanced" role="tabpanel" <?php echo $is_advanced ? '' : 'hidden'; ?>>
                    <?php $this->render_settings_advanced(); ?>
                </div>
                <?php
            endif; ?>
        </section>
        <?php
        return ob_get_clean();
    }

    /**
     * Settings Tab: Custom Moods
     */
    private function render_settings_moods()
    {
        echo '<h2 style="margin-top: 0;">Custom Moods</h2>';
        echo '<p>Manage your custom moods. Any edits to existing mood labels or emojis will automatically propagate to all matching past posts in the background when saved.</p>';

        ?>
        <div class="bitstream-settings-moods-container" style="display: flex; flex-direction: column; gap: 20px; width: 100%;">
            <!-- Saved Moods Edit List -->
            <div id="bitstream-settings-saved-moods-list" style="display: flex; flex-direction: column; gap: 10px; border: 1.5px solid var(--bitstream-border, #e2e8f0); border-radius: 12px; padding: 15px; background: var(--bitstream-surface-alt, #f8fafc); max-height: 240px; overflow-y: auto;">
                <!-- Dynamically populated by JS -->
            </div>

            <!-- Custom Mood Input Form -->
            <div class="bitstream-settings-custom-mood-form-container" style="border: 1.5px solid var(--bitstream-border, #e2e8f0); border-radius: 12px; padding: 15px; background: var(--bitstream-surface, #fff);">
                <h4 style="margin: 0 0 15px 0; font-size: 0.95rem; font-weight: 600; color: var(--bitstream-text-secondary, #475569);">Add New Custom Mood</h4>
                <div class="bitstream-settings-custom-mood-fields" style="display: flex; gap: 10px; align-items: flex-end;">
                    <div style="flex: 0 0 80px;">
                        <label style="font-size:0.85rem; font-weight:600; color:var(--bitstream-text-secondary, #475569); display:block; margin-bottom:5px;">Emoji</label>
                        <button type="button" id="bitstream-settings-mood-emoji-trigger" class="bs-emoji-trigger"
                            style="width: 100%; height: 46px; border: 1.5px solid var(--bitstream-border, #e2e8f0); border-radius: 12px; background: var(--bitstream-surface-alt, #f8fafc); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; color: var(--bitstream-text-subtle, #94a3b8); box-sizing: border-box;">
                            <i class="fa-solid fa-plus" style="font-size: 1rem;"></i>
                        </button>
                        <input type="hidden" id="bitstream-settings-mood-custom-emoji" value="">
                    </div>
                    <div style="flex: 1;">
                        <label for="bitstream-settings-mood-custom-emotion" style="font-size:0.85rem; font-weight:600; color:var(--bitstream-text-secondary, #475569); display:block; margin-bottom:5px;">Mood Name</label>
                        <input type="text" id="bitstream-settings-mood-custom-emotion" placeholder="e.g. productive, nostalgic..."
                            style="width: 100%; height: 46px; border: 1.5px solid var(--bitstream-border, #e2e8f0); border-radius: 12px; padding: 0 12px; background: var(--bitstream-surface-alt, #f8fafc); box-sizing: border-box; font-size: 0.95rem;">
                    </div>
                    <div>
                        <button type="button" id="bitstream-settings-add-mood-btn" style="height: 46px; background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 12px; padding: 0 1.5rem; cursor: pointer; font-weight: 600; font-size: 0.95rem; box-sizing: border-box; display: flex; align-items: center; gap: 6px;">
                            <i class="fa-solid fa-plus"></i> Add
                        </button>
                    </div>
                </div>
            </div>

            <!-- Save Action -->
            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px;">
                <button type="button" id="bitstream-settings-save-moods-btn" style="background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 10px; padding: 0.75rem 2rem; cursor: pointer; font-weight: 600; font-size: 0.95rem; display: flex; align-items: center; gap: 8px;">
                    <i class="fa-solid fa-floppy-disk"></i> Save Custom Moods
                </button>
                <span id="bitstream-settings-moods-status" style="font-size: 0.9rem; font-weight: 500;"></span>
            </div>
        </div>
        <?php
    }

    /**
     * Settings Tab 1: Personalisation (Feed Intro)
     */
    private function render_settings_personalisation()
    {
        $default_intro_title = 'About BitStream';
        $default_intro_text = 'BitStream is a lightweight microblog where you can post Bits, share Rebits, and follow updates in one place.';

        $intro_title = get_option('bitstream_feed_intro_title', $default_intro_title);
        $intro_text = get_option('bitstream_feed_intro_text', $default_intro_text);
        $hide_intro = get_option('bitstream_hide_intro_for_logged_in', '0');
        $updated = false;

        if (isset($_POST['bitstream_save_feed_intro']) && check_admin_referer('bitstream_feed_intro_save', 'bitstream_feed_intro_nonce')) {
            $new_intro_title = sanitize_text_field(wp_unslash($_POST['bitstream_feed_intro_title'] ?? ''));
            $new_intro_text = sanitize_textarea_field(wp_unslash($_POST['bitstream_feed_intro_text'] ?? ''));
            $new_hide_intro = isset($_POST['bitstream_hide_intro_for_logged_in']) ? '1' : '0';

            $intro_title = !empty($new_intro_title) ? $new_intro_title : $default_intro_title;
            $intro_text = !empty($new_intro_text) ? $new_intro_text : $default_intro_text;
            $hide_intro = $new_hide_intro;

            update_option('bitstream_feed_intro_title', $intro_title, false);
            update_option('bitstream_feed_intro_text', $intro_text, false);
            update_option('bitstream_hide_intro_for_logged_in', $hide_intro, false);
            $updated = true;
        }

        echo '<h2 style="margin-top: 0;">Feed Intro</h2>';
        echo '<p>Edit the intro text shown in the BitStream feed sidebar.</p>';

        if ($updated) {
            echo '<div class="notice notice-success" style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin-bottom: 1rem;"><p style="margin: 0;">Intro text updated.</p></div>';
        }

        echo '<form method="post">';
        wp_nonce_field('bitstream_feed_intro_save', 'bitstream_feed_intro_nonce');
        echo '<input type="hidden" name="settings_tab" value="personalisation">';

        echo '<div style="margin-bottom: 1rem;">';
        echo '<label for="bitstream-feed-intro-title" style="display: block; font-weight: 600; margin-bottom: 0.5rem;">Title</label>';
        echo '<input id="bitstream-feed-intro-title" name="bitstream_feed_intro_title" type="text" style="width: 100%; padding: 0.5rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 8px; box-sizing: border-box;" value="' . esc_attr($intro_title) . '">';
        echo '</div>';

        echo '<div style="margin-bottom: 1rem;">';
        echo '<label for="bitstream-feed-intro-text" style="display: block; font-weight: 600; margin-bottom: 0.5rem;">Description</label>';
        echo '<textarea id="bitstream-feed-intro-text" name="bitstream_feed_intro_text" rows="5" style="width: 100%; padding: 0.5rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 8px; box-sizing: border-box;">' . esc_textarea($intro_text) . '</textarea>';
        echo '</div>';

        echo '<div style="margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.5rem;">';
        $checked = ($hide_intro === '1') ? ' checked' : '';
        echo '<input id="bitstream-hide-intro-for-logged-in" name="bitstream_hide_intro_for_logged_in" type="checkbox" value="1"' . $checked . '>';
        echo '<label for="bitstream-hide-intro-for-logged-in" style="font-weight: 600; cursor: pointer; user-select: none;">Hide intro box for logged-in users</label>';
        echo '</div>';

        echo '<button type="submit" name="bitstream_save_feed_intro" style="background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 10px; padding: 0.6rem 1.5rem; cursor: pointer; font-weight: 600; font-size: 0.95rem;">Save Intro</button>';
        echo '</form>';

        if (class_exists('BitStream_Colors')) {
            BitStream_Colors::render_settings_section();
        }
    }

    /**
     * Settings Tab 2: ReBit Mappings
     */
    private function render_settings_mappings()
    {
        if (!current_user_can('manage_options')) {
            echo '<p>You do not have permission to manage ReBit mappings.</p>';
            return;
        }

        // Delegate to existing admin interface method which handles form processing & rendering
        $admin = new BitStream_Admin_Interface();
        $admin->rebit_mappings_page();
    }

    /**
     * Settings Tab 3: RSS Feeds
     */
    private function render_settings_rss()
    {
        $home_url = home_url();

        // Handle flush rewrite rules request
        if (isset($_POST['flush_feeds']) && check_admin_referer('bitstream_flush_feeds', 'bitstream_flush_feeds_nonce')) {
            flush_rewrite_rules();
            echo '<div style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin-bottom: 1rem;"><p style="margin: 0;">Rewrite rules flushed! RSS feeds should now work properly.</p></div>';
        }

        $feeds = [
            'All Content' => [
                'url' => $home_url . '/bitstream/feed/',
                'description' => 'Complete BitStream feed with all Bits and ReBits'
            ],
            'Bits Only' => [
                'url' => $home_url . '/bitstream/feed/bits/',
                'description' => 'Original Bits only (excluding ReBits)'
            ],
            'ReBits Only' => [
                'url' => $home_url . '/bitstream/feed/rebits/',
                'description' => 'ReBits only (shared content from other platforms)'
            ]
        ];

        echo '<h2 style="margin-top: 0;">RSS Feeds</h2>';
        echo '<p>BitStream provides multiple RSS feeds for different content types.</p>';

        foreach ($feeds as $name => $feed) {
            echo '<div class="bitstream-settings-section">';
            echo '<h3>' . esc_html($name) . '</h3>';
            echo '<p>' . esc_html($feed['description']) . '</p>';

            echo '<div style="margin-bottom: 0.75rem;">';
            echo '<label style="font-weight: 600; display: block; margin-bottom: 0.4rem;">Feed URL:</label>';
            echo '<div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">';
            echo '<input type="text" value="' . esc_attr($feed['url']) . '" readonly style="flex: 1; min-width: 200px; padding: 0.5rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 8px; font-family: monospace; background: var(--bitstream-surface-alt, #f9f9f9); box-sizing: border-box;" onclick="this.select();" />';
            echo '<button type="button" class="bitstream-copy-btn" data-copy-text="' . esc_attr($feed['url']) . '" style="background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600; white-space: nowrap;">Copy</button>';
            echo '<a href="' . esc_url($feed['url']) . '" target="_blank" style="display: inline-block; padding: 0.5rem 1rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 8px; text-decoration: none; color: #333; font-weight: 600; white-space: nowrap;">View Feed</a>';
            echo '</div>';
            echo '</div>';

            $feed_url_encoded = urlencode($feed['url']);
            $subscribe_links = [
                'Feedly' => 'https://feedly.com/i/subscription/feed/' . $feed_url_encoded,
                'Inoreader' => 'https://www.inoreader.com/?add_feed=' . $feed_url_encoded,
                'NewsBlur' => 'https://newsblur.com/?url=' . $feed_url_encoded,
                'Pocket' => 'https://getpocket.com/edit?url=' . $feed_url_encoded
            ];

            echo '<div style="margin-top: 0.5rem;">';
            echo '<strong>Subscribe with:</strong> ';
            echo '<span style="display: inline-flex; gap: 6px; flex-wrap: wrap; margin-top: 0.4rem;">';
            foreach ($subscribe_links as $service => $link) {
                echo '<a href="' . esc_url($link) . '" target="_blank" style="display: inline-block; padding: 0.3rem 0.7rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 6px; text-decoration: none; color: #333; font-size: 0.85rem;">' . esc_html($service) . '</a>';
            }
            echo '</span>';
            echo '</div>';
            echo '</div>';
        }

        // Troubleshooting
        if (current_user_can('manage_options')) {
            echo '<div style="padding: 1rem; background: var(--bitstream-surface-alt, #f9f9f9); border: 1px solid var(--bitstream-border-subtle, #eee); border-radius: 10px;">';
            echo '<h3 style="margin-top: 0;">Troubleshooting</h3>';
            echo '<p>If the RSS feeds are showing 404 errors, try flushing the rewrite rules:</p>';
            echo '<form method="post">';
            wp_nonce_field('bitstream_flush_feeds', 'bitstream_flush_feeds_nonce');
            echo '<input type="hidden" name="settings_tab" value="rss">';
            echo '<button type="submit" name="flush_feeds" style="background: #666; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600;">Flush Rewrite Rules</button>';
            echo '</form>';
            echo '</div>';
        }
    }

    /**
     * Settings Tab 4: Push Notifications
     */
    private function render_settings_push()
    {
        $updated = false;
        $error_message = '';
        $test_sent = false;
        $test_count = 0;

        if (current_user_can('manage_options')) {
            if (isset($_POST['bitstream_save_push_settings']) && check_admin_referer('bitstream_push_settings_save', 'bitstream_push_settings_nonce')) {
                $enable_push = isset($_POST['bitstream_enable_push_notifications']) ? '1' : '0';
                $push_subject = sanitize_text_field(wp_unslash($_POST['bitstream_push_subject'] ?? ''));

                update_option('bitstream_enable_push_notifications', $enable_push, false);
                update_option('bitstream_push_subject', $push_subject, false);
                $updated = true;
            }

            if (isset($_POST['bitstream_regenerate_vapid']) && check_admin_referer('bitstream_push_settings_save', 'bitstream_push_settings_nonce')) {
                if (class_exists('BitStream_PWA_Manager')) {
                    $keys = BitStream_PWA_Manager::generate_vapid_keys();
                    if ($keys) {
                        update_option('bitstream_vapid_public_key', $keys['public_key'], false);
                        update_option('bitstream_vapid_private_key', $keys['private_key'], false);
                        $updated = true;
                    } else {
                        $error_message = 'Failed to generate VAPID keys. Please check if the PHP OpenSSL extension is enabled and configured correctly on your server.';
                    }
                } else {
                    $error_message = 'PWA Manager component is missing.';
                }
            }

            if (isset($_POST['bitstream_send_test_push']) && check_admin_referer('bitstream_push_settings_save', 'bitstream_push_settings_nonce')) {
                if (class_exists('BitStream_PWA_Manager')) {
                    $args = [
                        'post_type' => 'bit',
                        'post_status' => 'publish',
                        'posts_per_page' => 1,
                        'fields' => 'ids'
                    ];
                    $query = new WP_Query($args);
                    $post_id = 0;
                    if ($query->have_posts()) {
                        $post_id = $query->posts[0];
                    }
                    wp_reset_postdata();

                    $pwa = new BitStream_PWA_Manager();
                    $pwa->send_push_notifications_cron($post_id);

                    $test_sent = true;
                    $subscriptions = get_option('bitstream_push_subscriptions', []);
                    $test_count = is_array($subscriptions) ? count($subscriptions) : 0;
                }
            }
        }

        $enable_push = get_option('bitstream_enable_push_notifications', '1') === '1';
        $push_subject = get_option('bitstream_push_subject');
        if (empty($push_subject)) {
            $push_subject = 'mailto:' . get_option('admin_email');
        }

        $vapid_public = '';
        if (class_exists('BitStream_PWA_Manager')) {
            $keys = BitStream_PWA_Manager::get_vapid_keys();
            $vapid_public = isset($keys['public_key']) ? $keys['public_key'] : '';
        }

        $subscriptions = get_option('bitstream_push_subscriptions', []);
        $subscriber_count = is_array($subscriptions) ? count($subscriptions) : 0;

        echo '<h2 style="margin-top: 0;">Push Notifications</h2>';
        echo '<p>Configure push notifications for your installed BitStream PWA application.</p>';

        if ($updated) {
            echo '<div class="notice notice-success" style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin-bottom: 1rem;"><p style="margin: 0;">Push settings updated successfully.</p></div>';
        }
        if (!empty($error_message)) {
            echo '<div class="notice notice-error" style="padding: 10px; border-left: 4px solid #dc3545; background: var(--bitstream-danger-soft, #fff5f5); margin-bottom: 1rem;"><p style="margin: 0; color: #dc3545;">' . esc_html($error_message) . '</p></div>';
        }
        if ($test_sent) {
            echo '<div class="notice notice-success" style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin-bottom: 1rem;"><p style="margin: 0;">Test notification dispatched to ' . intval($test_count) . ' active subscription(s).</p></div>';
        }

        // Section 1: Device Subscription (Available for any logged-in settings user)
        echo '<div class="bitstream-settings-section" style="margin-bottom: 2rem;">';
        echo '<h3>This Device</h3>';
        echo '<p>Subscribe or unsubscribe this specific device from push notifications.</p>';
        echo '<div id="bitstream-push-device-unsupported" style="display: none; padding: 10px; border-left: 4px solid #dc3545; background: var(--bitstream-danger-soft, #fff5f5); margin-bottom: 1rem;">';
        echo '<p style="margin: 0;"><strong>Unsupported Browser:</strong> Push notifications are not supported on this browser or connection. Service workers require a secure HTTPS context or localhost.</p>';
        echo '</div>';
        echo '<div id="bitstream-push-device-control" style="margin-top: 1rem;">';
        echo '<button type="button" id="bitstream-push-subscribe-btn" class="bitstream-push-subscribe-btn" data-vapid-public="' . esc_attr($vapid_public) . '" style="background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 10px; padding: 0.6rem 1.5rem; cursor: pointer; font-weight: 600; font-size: 0.95rem;" disabled>Checking status...</button>';
        echo '</div>';
        echo '</div>';

        // Section 2: Global Configuration (Only for site admins)
        if (current_user_can('manage_options')) {
            echo '<form method="post">';
            wp_nonce_field('bitstream_push_settings_save', 'bitstream_push_settings_nonce');
            echo '<input type="hidden" name="settings_tab" value="push">';

            echo '<div class="bitstream-settings-section" style="margin-bottom: 2rem;">';
            echo '<h3>Global Settings</h3>';

            echo '<div style="margin-bottom: 1rem; display: flex; align-items: center; gap: 8px;">';
            echo '<input type="checkbox" id="bitstream_enable_push_notifications" name="bitstream_enable_push_notifications" value="1" ' . ($enable_push ? 'checked' : '') . ' style="width: auto;">';
            echo '<label for="bitstream_enable_push_notifications" style="font-weight: 600; margin-bottom: 0;">Enable Push Notifications globally</label>';
            echo '</div>';

            echo '<div style="margin-bottom: 1rem;">';
            echo '<label for="bitstream_push_subject" style="display: block; font-weight: 600; margin-bottom: 0.5rem;">VAPID Subject (Email or URL)</label>';
            echo '<input id="bitstream_push_subject" name="bitstream_push_subject" type="text" style="width: 100%; padding: 0.5rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 8px; box-sizing: border-box;" value="' . esc_attr($push_subject) . '" required>';
            echo '<small style="color: var(--bitstream-text-muted, #666); display: block; margin-top: 0.25rem;">Required by browser push endpoints to contact the sender. Format: <code>mailto:your@email.com</code> or <code>https://yoursite.com</code></small>';
            echo '</div>';

            echo '<button type="submit" name="bitstream_save_push_settings" style="background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 10px; padding: 0.6rem 1.5rem; cursor: pointer; font-weight: 600; font-size: 0.95rem;">Save Push Settings</button>';
            echo '</div>';

            echo '<div class="bitstream-settings-section" style="margin-bottom: 2rem;">';
            echo '<h3>VAPID Key Configuration</h3>';
            echo '<p>VAPID keys authenticate your server with push servers.</p>';

            echo '<div style="margin-bottom: 1rem;">';
            echo '<label style="display: block; font-weight: 600; margin-bottom: 0.5rem;">VAPID Public Key</label>';
            echo '<input type="text" value="' . esc_attr($vapid_public) . '" readonly style="width: 100%; padding: 0.5rem; border: 1px solid var(--bitstream-border-strong, #ccc); border-radius: 8px; font-family: monospace; background: var(--bitstream-surface-alt, #f9f9f9); box-sizing: border-box;" onclick="this.select();" />';
            echo '</div>';

            echo '<div style="display: flex; gap: 8px; flex-wrap: wrap;">';
            echo '<button type="submit" name="bitstream_regenerate_vapid" style="background: #666; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1.2rem; cursor: pointer; font-weight: 600; font-size: 0.875rem;" onclick="return confirm(\'Regenerating VAPID keys will invalidate all existing subscribers. They will need to re-subscribe. Are you sure?\');">Regenerate VAPID Keys</button>';
            echo '</div>';
            echo '</div>';

            echo '<div class="bitstream-settings-section">';
            echo '<h3>Subscribers & Testing</h3>';
            echo '<p>Currently active subscriber devices: <strong>' . intval($subscriber_count) . '</strong></p>';

            if ($subscriber_count > 0) {
                echo '<button type="submit" name="bitstream_send_test_push" style="background: #007cba; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1.2rem; cursor: pointer; font-weight: 600; font-size: 0.875rem;">Send Test Push Notification</button>';
            } else {
                echo '<button type="button" style="background: #ccc; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1.2rem; cursor: not-allowed; font-weight: 600; font-size: 0.875rem;" disabled>Send Test Push Notification</button>';
            }
            echo '</div>';
            echo '</form>';
        }
    }

    /**
     * Settings Tab 5: Advanced (Debug Logs, Media Cleanup, Reset)
     */
    private function render_settings_advanced()
    {
        if (!current_user_can('manage_options')) {
            echo '<p>You do not have permission to access advanced settings.</p>';
            return;
        }

        // --- Application Cache & Updates Section ---
        echo '<div class="bitstream-settings-section" style="margin-bottom: 2rem;">';
        echo '<h2 style="margin-top: 0;">Application Cache & Updates</h2>';
        echo '<p>Forces the PWA to check for updates, clears the client-side service worker cache, and hard reloads the application to ensure you are running the latest version.</p>';
        echo '<button type="button" id="bitstream-force-update-btn" style="background: var(--bitstream-accent, #2c6e49); color: var(--bitstream-accent-contrast, #fff); border: none; border-radius: 10px; padding: 0.6rem 1.5rem; cursor: pointer; font-weight: 600; font-size: 0.95rem; display: inline-flex; align-items: center; gap: 8px;">';
        echo '<i class="fa-solid fa-rotate" aria-hidden="true"></i> Force App Update';
        echo '</button>';
        echo '</div>';

        // --- Share Image Cache Section ---
        echo '<div class="bitstream-settings-section" style="margin-bottom: 2rem;">';
        echo '<h2 style="margin-top: 0;">Share Image Cache</h2>';
        echo '<p>Deletes all cached PNG post cards generated for the "Share as Image" feature, forcing a fresh, high-resolution render using your updated profile pictures next time they are shared.</p>';

        if (isset($_POST['bitstream_clear_share_images']) && check_admin_referer('bitstream_clear_share_images_action', 'bitstream_clear_share_images_nonce')) {
            $deleted_count = $this->perform_clear_all_share_images();
            echo '<div style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin-bottom: 1rem;"><p style="margin: 0;"><strong>Share Image Cache Cleared.</strong> Deleted ' . intval($deleted_count) . ' cached image files and metadata.</p></div>';
        }

        echo '<form method="post">';
        wp_nonce_field('bitstream_clear_share_images_action', 'bitstream_clear_share_images_nonce');
        echo '<input type="hidden" name="settings_tab" value="advanced">';
        echo '<button type="submit" name="bitstream_clear_share_images" style="background: #666; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600;">Clear Cached Share Images</button>';
        echo '</form>';
        echo '</div>';

        // --- Debug Logs Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2 style="margin-top: 0;">Debug Logs</h2>';

        if (isset($_POST['clear_logs']) && check_admin_referer('bitstream_clear_logs')) {
            delete_option('bitstream_debug_logs');
            echo '<div style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin-bottom: 1rem;"><p style="margin: 0;">Logs cleared successfully.</p></div>';
        }

        $logs = get_option('bitstream_debug_logs', []);
        if (empty($logs)) {
            echo '<p>No logs found.</p>';
        } else {
            echo '<form method="post" style="margin-bottom: 1rem;">';
            wp_nonce_field('bitstream_clear_logs');
            echo '<input type="hidden" name="settings_tab" value="advanced">';
            echo '<button type="submit" name="clear_logs" style="background: #666; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600;">Clear Logs</button>';
            echo '</form>';

            echo '<div style="max-height: 300px; overflow-y: auto; border: 1px solid var(--bitstream-border-subtle, #eee); border-radius: 8px;">';
            echo '<table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">';
            echo '<thead><tr style="background: var(--bitstream-surface-muted, #f5f5f5);"><th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid var(--bitstream-border, #ddd);">Time</th><th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid var(--bitstream-border, #ddd);">Level</th><th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid var(--bitstream-border, #ddd);">Message</th></tr></thead>';
            echo '<tbody>';
            foreach ($logs as $log) {
                $color = ($log['level'] === 'error') ? '#dc3545' : '#555';
                echo '<tr><td style="padding: 0.4rem 0.5rem; border-bottom: 1px solid var(--bitstream-border-subtle, #f0f0f0); white-space: nowrap;">' . esc_html($log['time']) . '</td>';
                echo '<td style="padding: 0.4rem 0.5rem; border-bottom: 1px solid var(--bitstream-border-subtle, #f0f0f0); color: ' . $color . '; font-weight: 600;">' . esc_html(strtoupper($log['level'])) . '</td>';
                echo '<td style="padding: 0.4rem 0.5rem; border-bottom: 1px solid var(--bitstream-border-subtle, #f0f0f0);">' . esc_html($log['message']) . '</td></tr>';
            }
            echo '</tbody></table>';
            echo '</div>';
        }
        echo '</div>';

        // --- Media Cleanup Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Media Cleanup</h2>';
        echo '<p>Scan BitStream-managed uploads and remove media no longer referenced anywhere on your site.</p>';
        echo '<p><strong>Safety checks:</strong> media is only deleted when not referenced by active content, and recent uploads (&lt; 30 minutes) are skipped.</p>';

        $results = null;
        $did_delete = false;
        $last_weekly = get_option('bitstream_last_weekly_media_cleanup', []);

        if (isset($_POST['bitstream_media_scan']) && check_admin_referer('bitstream_media_cleanup', 'bitstream_media_cleanup_nonce')) {
            $admin = new BitStream_Admin_Interface();
            $results = $admin->run_bitstream_media_cleanup(false);
        }

        if (isset($_POST['bitstream_media_delete']) && check_admin_referer('bitstream_media_cleanup', 'bitstream_media_cleanup_nonce')) {
            $admin = new BitStream_Admin_Interface();
            $results = $admin->run_bitstream_media_cleanup(true);
            $did_delete = true;
        }

        if (!empty($last_weekly) && !empty($last_weekly['timestamp'])) {
            $run_time = wp_date(get_option('date_format') . ' ' . get_option('time_format'), intval($last_weekly['timestamp']));
            echo '<p><strong>Last weekly cleanup:</strong> ' . esc_html($run_time) . ' — Scanned: ' . intval($last_weekly['scanned'] ?? 0) . ', Deleted: ' . intval($last_weekly['deleted'] ?? 0) . ', Protected: ' . intval($last_weekly['protected'] ?? 0) . '</p>';
        }

        if ($results) {
            $bg = $did_delete ? '#f0f9f4' : '#e7f3ff';
            $border = $did_delete ? 'var(--bitstream-accent, #2c6e49)' : '#72aee6';
            echo '<div style="padding: 10px; border-left: 4px solid ' . $border . '; background: ' . $bg . '; margin-bottom: 1rem;"><p style="margin: 0;">';
            echo ($did_delete ? 'Cleanup complete. ' : 'Scan complete. ');
            echo 'Scanned: <strong>' . intval($results['scanned']) . '</strong>, Candidates: <strong>' . intval($results['candidates']) . '</strong>, Deleted: <strong>' . intval($results['deleted']) . '</strong>, Protected: <strong>' . intval($results['protected']) . '</strong>';
            echo '</p></div>';
        }

        echo '<form method="post" style="display: flex; gap: 8px; flex-wrap: wrap;">';
        wp_nonce_field('bitstream_media_cleanup', 'bitstream_media_cleanup_nonce');
        echo '<input type="hidden" name="settings_tab" value="advanced">';
        echo '<button type="submit" name="bitstream_media_scan" style="background: #666; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600;">Scan Only</button>';
        echo '<button type="submit" name="bitstream_media_delete" style="background: #dc3545; color: #fff; border: none; border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600;" onclick="return confirm(\'Delete all currently detected orphaned BitStream media? This cannot be undone.\');">Scan and Delete Orphans</button>';
        echo '</form>';
        echo '</div>';

        // --- Reset Section ---
        echo '<div class="bitstream-settings-section">';
        echo '<h2>Reset BitStream</h2>';
        echo '<div style="padding: 1rem; background: var(--bitstream-danger-soft, #fff5f5); border: 1px solid #dc3545; border-radius: 10px;">';
        echo '<p style="color: #dc3545; font-weight: 600;"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> WARNING: This will permanently delete all Bits, ReBits, associated media files, and plugin settings. This cannot be undone!</p>';

        if (isset($_POST['bitstream_confirm_reset']) && check_admin_referer('bitstream_reset', 'bitstream_reset_nonce')) {
            $admin = new BitStream_Admin_Interface();
            $admin->perform_bitstream_reset();
            echo '<div style="padding: 10px; border-left: 4px solid var(--bitstream-accent, #2c6e49); background: var(--bitstream-accent-soft, #f0f9f4); margin: 1rem 0;"><p style="margin: 0;"><strong>BitStream Reset Complete.</strong> All posts, media, and settings have been removed.</p></div>';
            echo '<script>setTimeout(function() { window.location.href = "' . esc_js(self::get_feed_page_url()) . '"; }, 2000);</script>';
            echo '</div></div>';
            return;
        }

        echo '<form method="post" style="margin-top: 1rem;">';
        wp_nonce_field('bitstream_reset', 'bitstream_reset_nonce');
        echo '<input type="hidden" name="settings_tab" value="advanced">';
        echo '<button type="submit" name="bitstream_confirm_reset" style="background: #dc3545; color: #fff; border: none; border-radius: 8px; padding: 0.6rem 1.5rem; cursor: pointer; font-weight: 600;" onclick="return confirm(\'Permanently delete ALL BitStream data and reset to virgin state? This cannot be undone.\');">Reset Everything</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';
    }

    /**
     * Render the timeline post edit modal in the footer (Deprecated: edits & quotes now use the main composer).
     */
    public function render_timeline_edit_modal()
    {
        return;
    }

    /**
     * Clear the feed page URL cache.
     */
    public static function clear_feed_page_url_cache()
    {
        delete_option('bitstream_feed_page_url');
    }

    /**
     * Flush cached draft and scheduled post counts for a user.
     *
     * @param int $author_id Author user ID
     */
    public static function flush_user_post_counts($author_id)
    {
        $author_id = intval($author_id);
        if ($author_id > 0) {
            delete_user_meta($author_id, '_bitstream_draft_count');
            delete_user_meta($author_id, '_bitstream_scheduled_count');
        }
    }

    /**
     * Flush user post counts when post status transitions.
     */
    public static function flush_user_post_counts_on_transition($new_status, $old_status, $post)
    {
        if ($post && $post->post_type === 'bit') {
            self::flush_user_post_counts($post->post_author);
        }
    }

    /**
     * Flush user post counts when a post is about to be deleted.
     */
    public static function flush_user_post_counts_on_delete($post_id)
    {
        $post = get_post($post_id);
        if ($post && $post->post_type === 'bit') {
            self::flush_user_post_counts($post->post_author);
        }
    }

    /**
     * Clear all cached share images from uploads folder and delete post meta.
     *
     * @return int Number of files deleted
     */
    private function perform_clear_all_share_images()
    {
        global $wpdb;

        $upload_dir = wp_upload_dir();
        $save_dir = trailingslashit($upload_dir['basedir']) . 'bitstream-shares';
        $count = 0;

        if (file_exists($save_dir) && is_dir($save_dir)) {
            $files = glob(trailingslashit($save_dir) . '*.png');
            if ($files) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                        $count++;
                    }
                }
            }
        }

        if ($wpdb instanceof \wpdb) {
            $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_bitstream_share_image_url', '_bitstream_share_image_path')");
        }

        return $count;
    }
}
