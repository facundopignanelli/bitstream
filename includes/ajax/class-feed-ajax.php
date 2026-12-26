<?php
/**
 * AJAX endpoints for the feed: Load More / infinite scroll and the quote preview.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Feed_Ajax
{
    public function __construct()
    {
        add_action('wp_ajax_bitstream_load_more', [$this, 'handle_load_more']);
        add_action('wp_ajax_nopriv_bitstream_load_more', [$this, 'handle_load_more']);
        add_action('wp_ajax_bitstream_get_quote_preview', [$this, 'handle_get_quote_preview']);
        add_filter('posts_where', ['BitStream_Feed_Query', 'filter_where_before'], 10, 2);
    }

    /**
     * Handle load more posts AJAX requests with security checks
     */
    public function handle_load_more()
    {
        // Read-only on published bits: logged-out visitors need no nonce, so cached feed
        // pages keep working after their nonce would have expired.
        if (is_user_logged_in()) {
            check_ajax_referer('bitstream_load_more_nonce', 'nonce');
        }

        $page = isset($_POST['page']) ? intval($_POST['page']) : 1;
        // The feed's own page size ([bitstream posts_per_page="…"]), so no bit is skipped.
        $per_page = isset($_POST['per_page']) ? max(1, min(100, intval($_POST['per_page']))) : 10;

        $filters = BitStream_Feed_Query::read_filters($_POST, 'filter_');
        $highlight_id = isset($_POST['highlight_bit']) ? intval($_POST['highlight_bit']) : 0;
        $before_id = isset($_POST['before_id']) ? absint($_POST['before_id']) : 0;
        $query_args = BitStream_Feed_Query::build_args($filters, $per_page, $page, $highlight_id, $before_id);

        $q = new WP_Query($query_args);

        if ($q->have_posts()) {
            BitStream_Content_Display::prime_cards($q->posts);
            while ($q->have_posts()) {
                $q->the_post();
                echo BitStream_Content_Display::render_card(get_the_ID()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_card()
            }
        }

        wp_reset_postdata();
        wp_die();
    }

    /**
     * Return quote preview markup for the timeline modal.
     */
    public function handle_get_quote_preview()
    {
        try {
            check_ajax_referer('bitstream_composer_submit_nonce', 'nonce');

            if (!current_user_can('edit_posts')) {
                wp_send_json_error('Insufficient permissions.');
            }

            $post_id = intval($_POST['post_id'] ?? $_POST['quote_post_id'] ?? 0);
            if ($post_id <= 0) {
                wp_send_json_error('Invalid post ID.');
            }

            if (!BitStream_Bit::is_published($post_id)) {
                wp_send_json_error('Post not found.');
            }

            $quote_preview_html = BitStream_Content_Display::render_nested_quoted_card($post_id);

            if ($quote_preview_html === '') {
                wp_send_json_error('Could not build quote preview.');
            }

            wp_send_json_success([
                'post_id' => $post_id,
                'post_title' => get_the_title($post_id),
                'quote_preview_html' => $quote_preview_html,
            ]);
        }
        catch (Exception $e) {
            wp_send_json_error($e->getMessage() ?: 'Could not load quote preview.');
        }
    }
}
