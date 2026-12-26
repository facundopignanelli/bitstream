<?php
/**
 * BitStream Block Editor Handler
 * 
 * Handles block registration, editor scripts, and JavaScript functionality
 * 
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH')) exit;

class BitStream_Block_Editor {

    public function __construct() {
        add_action('init', [$this, 'register_meta_and_block']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_block_editor_assets']);
        add_filter('rest_prepare_bit', [__CLASS__, 'hide_locked_rest_meta'], 10, 3);
    }

    /**
     * The REST API hides a password-protected bit's content but not its meta: drop the rebit
     * link too, unless the request may edit the bit (context=edit).
     */
    public static function hide_locked_rest_meta($response, $post, $request)
    {
        if (!($response instanceof WP_REST_Response) || !post_password_required($post)) {
            return $response;
        }
        if ($request instanceof WP_REST_Request && $request['context'] === 'edit' && current_user_can('edit_post', $post->ID)) {
            return $response;
        }
        $data = $response->get_data();
        if (isset($data['meta']['bitstream_rebit_url'])) {
            $data['meta']['bitstream_rebit_url'] = '';
            $response->set_data($data);
        }
        return $response;
    }
    
    /**
     * Register meta fields and blocks
     */
    public function register_meta_and_block() {
        register_post_meta('bit', 'bitstream_rebit_url', [
            'show_in_rest'  => true,
            'single'        => true,
            'type'          => 'string',
            'sanitize_callback' => 'esc_url_raw',
            // Only for the bit being edited (core checks the post too; this keeps it true on its own).
            'auth_callback' => static function ($allowed, $meta_key, $object_id) {
                return $object_id ? current_user_can('edit_post', (int) $object_id) : current_user_can('edit_posts');
            },
        ]);
        register_block_type('bitstream/rebit-url', ['editor_script' => 'bitstream-block', 'api_version' => 3]);
    }
    
    /**
     * Enqueue block editor assets
     */
    public function enqueue_block_editor_assets() {
        wp_register_script(
            'bitstream-block',
            BITSTREAM_PLUGIN_URL . 'assets/js/bitstream-block.js',
            ['wp-blocks','wp-element','wp-block-editor','wp-components','wp-data'],
            bitstream_asset_version('assets/js/bitstream-block.js'),
            true
        );
        
        // Only on the editor screen of a bit.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $post_type = $screen ? $screen->post_type : '';
        $current_post_id = (int) get_the_ID();

        if ($post_type !== 'bit') {
            return;
        }

        // Localize script for block editor
        wp_localize_script('bitstream-block', 'bitstream_ajax', array_merge(BitStream_Client_Data::get_localized_data(), [
            'post_id'   => $current_post_id,
        ]));
        
        wp_enqueue_script('bitstream-block');
    }
}
