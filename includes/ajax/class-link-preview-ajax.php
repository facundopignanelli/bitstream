<?php
/**
 * AJAX endpoints for a bit's link: the composer's link metadata and the live rebit preview.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Link_Preview_Ajax
{
    public function __construct()
    {
        add_action('wp_ajax_bitstream_fetch_og_data', [$this, 'handle_fetch_og_data']);
        add_action('wp_ajax_bitstream_render_rebit_preview', [$this, 'handle_render_rebit_preview']);
    }

    /**
     * Handle OG data fetch for ReBit block preview
     */
    public function handle_fetch_og_data()
    {
        try {
            check_ajax_referer('bitstream_og_fetch_nonce', 'nonce');

            BitStream_Error_Logger::debug('BitStream OG Fetch: request received');

            // Check permissions
            if (!current_user_can('edit_posts')) {
                BitStream_Error_Logger::debug('BitStream OG Fetch: insufficient permissions');
                wp_send_json_error('Insufficient permissions.');
            }

            $url = sanitize_url(wp_unslash($_POST['url'] ?? ''));
            $post_id = intval($_POST['post_id'] ?? 0);
            // Only read or write link data of bits this user can edit.
            if ($post_id > 0 && (get_post_type($post_id) !== 'bit' || !current_user_can('edit_post', $post_id))) {
                $post_id = 0;
            }

            if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                BitStream_Error_Logger::debug('BitStream OG Fetch: invalid URL supplied');
                wp_send_json_error('Invalid URL.');
            }

            $embed_data = $this->get_rebit_embed_preview_data($url);

            // Check if we already have this data cached
            if ($post_id > 0) {
                $cached_url = BitStream_Bit::rebit_url($post_id);
                $cached = BitStream_Link_Data::get_summary($post_id);

                if ($cached_url === $url && $cached['title'] !== '') {
                    wp_send_json_success($cached + [
                        'url' => $url,
                        'cached' => true,
                        'is_embeddable' => $embed_data['is_embeddable'],
                        'embed_type' => $embed_data['embed_type'],
                        'embed_url' => $embed_data['embed_url'],
                    ]);
                    return;
                }
            }

            // Social posts, videos, music and bits: summary of the embed card.
            $card = $embed_data['is_embeddable'] ? BitStream_Embeds::fetch_card($url) : null;

            // The block editor sends the bit it edits: its link is saved now, because the editor
            // saves the URL after save_post has run.
            if ($post_id > 0) {
                $data = BitStream_Link_Data::save($post_id, $url, [], $card ?: false);
            } elseif ($card) {
                $data = BitStream_Embeds::summary($card);
            } else {
                $og = BitStream_Link_Data::fetch_og($url);
                $data = ['title' => $og['title'] ?? '', 'description' => $og['description'] ?? '', 'image' => $og['image'] ?? ''];
            }

            wp_send_json_success([
                'title' => (string) $data['title'],
                'description' => (string) $data['description'],
                'image' => (string) $data['image'],
                'avatar' => $card ? ($card['author']['avatar'] ?? '') : '',
                'url' => $url,
                'stored' => $post_id > 0,
                'is_embeddable' => $card ? true : $embed_data['is_embeddable'],
                'embed_type' => $card ? $card['provider'] : $embed_data['embed_type'],
                'embed_url' => $card ? $url : $embed_data['embed_url'],
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error('An error occurred while fetching preview data.');
        }
    }

    /**
     * Render a live ReBit preview using the same frontend card renderer.
     */
    public function handle_render_rebit_preview()
    {
        try {
            check_ajax_referer('bitstream_og_fetch_nonce', 'nonce');

            if (!is_user_logged_in() || !current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $url = esc_url_raw(wp_unslash($_POST['rebit_url'] ?? ''));
            if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                wp_send_json_error('A valid URL is required for preview.');
            }

            // Social posts, videos, music and bits: render the embed card directly.
            $embed_data = $this->get_rebit_embed_preview_data($url);
            $card = $embed_data['is_embeddable'] ? BitStream_Embeds::fetch_card($url) : null;
            if ($card) {
                $summary = BitStream_Embeds::summary($card);
                $local_id = (int) ($card['local_id'] ?? 0);
                $rendered_html = BitStream_Embed_Renderer::label($card, $url) . ($local_id > 0
                    ? BitStream_Content_Display::quoted_box($local_id, BitStream_Content_Display::render_nested_quoted_card($local_id, 1), 'bs-embed-local')
                    : BitStream_Embed_Renderer::card($card));
                wp_send_json_success([
                    'rendered_html' => $rendered_html,
                    'is_embeddable' => true,
                    'embed_type' => $card['provider'],
                    'embed_url' => $url,
                    'og' => $summary,
                ]);
            }

            $link = BitStream_Link_Data::resolve($url, BitStream_Composer_Ajax::read_link_fields(0));
            $og_title = $link['title'];
            $og_desc = $link['description'];
            $og_image = $link['image'];

            // Rendered from the values directly: no temporary post is written to the database.
            $rendered_html = $this->sanitize_live_preview_markup(BitStream_Content_Display::render_link_card(
                esc_url_raw($url),
                esc_url_raw($og_image),
                sanitize_text_field($og_title),
                sanitize_text_field($og_desc)
            ));

            wp_send_json_success([
                'rendered_html' => $rendered_html,
                'is_embeddable' => !empty($embed_data['is_embeddable']),
                'embed_type' => $embed_data['embed_type'] ?? '',
                'embed_url' => $embed_data['embed_url'] ?? '',
                'og' => [
                    'title' => $og_title,
                    'description' => $og_desc,
                    'image' => $og_image,
                ],
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not render preview.');
        }
    }

    /**
     * Resolve embeddable preview metadata for a ReBit URL.
     */
    private function get_rebit_embed_preview_data($url)
    {
        $class = BitStream_Embeds::provider_for($url);
        if (!$class) {
            // Bits on other BitStream sites and blog posts are found by reading the page.
            $card = BitStream_Embeds::fetch_card($url);
            if ($card) {
                return [
                    'is_embeddable' => true,
                    'embed_type' => $card['provider'],
                    'embed_url' => $url,
                ];
            }
        }
        if (!$class) {
            return [
                'is_embeddable' => false,
                'embed_type' => '',
                'embed_url' => '',
            ];
        }
        $type = strtolower(str_replace('BitStream_Embed_Provider_', '', $class));
        if ($class === 'BitStream_Embed_Provider_OEmbed') {
            $type = (string) BitStream_Embed_Provider_OEmbed::service($url);
        }
        return [
            'is_embeddable' => true,
            'embed_type' => $type,
            'embed_url' => $url,
        ];
    }

    /**
     * Keep live composer previews visually accurate while removing interactive markup
     * that can break nested form structures (comments/actions).
     */
    private function sanitize_live_preview_markup($markup)
    {
        $markup = (string)$markup;
        if ($markup === '') {
            return '';
        }

        if (!class_exists('DOMDocument')) {
            $markup = preg_replace('#<footer class="bit-card-footer"[\s\S]*?</footer>#', '', $markup);
            $markup = preg_replace('#<div[^>]*class="[^"]*bit-comments[^"]*"[^>]*>[\s\S]*</div>#', '', $markup);
            $markup = preg_replace('#<form\b[\s\S]*?</form>#i', '', $markup);
            return $markup;
        }

        $previous_state = libxml_use_internal_errors(true);

        $document = new DOMDocument();
        $wrapped_markup = '<div id="bitstream-live-preview-root">' . $markup . '</div>';
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $wrapped_markup, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $xpath = new DOMXPath($document);

        $selectors = [
            '//*[@id="bitstream-live-preview-root"]//*[contains(concat(" ", normalize-space(@class), " "), " bit-card-footer ")]'
            . ' | //*[@id="bitstream-live-preview-root"]//*[contains(concat(" ", normalize-space(@class), " "), " bit-comments ")]'
            . ' | //*[@id="bitstream-live-preview-root"]//form'
            . ' | //*[@id="bitstream-live-preview-root"]//hr',
        ];

        foreach ($selectors as $query) {
            $nodes = $xpath->query($query);
            if (!$nodes) {
                continue;
            }

            for ($index = $nodes->length - 1; $index >= 0; $index--) {
                $node = $nodes->item($index);
                if ($node && $node->parentNode) {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        $root = $document->getElementById('bitstream-live-preview-root');
        $clean_markup = '';
        if ($root) {
            foreach ($root->childNodes as $child_node) {
                $clean_markup .= $document->saveHTML($child_node);
            }
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous_state);

        return $clean_markup !== '' ? $clean_markup : $markup;
    }
}
