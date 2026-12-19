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
        
        // Get post ID for editor context
        $current_post_id = 0;
        if (is_admin() && isset($_GET['post'])) {
            $current_post_id = abs((int) wp_unslash($_GET['post']));
        } elseif (is_admin() && isset($_POST['post_ID'])) {
            $current_post_id = abs((int) wp_unslash($_POST['post_ID']));
        }

        // Determine post type to ensure we only load on 'bit' editor screens
        $post_type = '';
        if ($current_post_id) {
            $post_type = get_post_type($current_post_id);
        } elseif (isset($_GET['post_type'])) {
            $post_type = sanitize_text_field(wp_unslash($_GET['post_type']));
        }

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
