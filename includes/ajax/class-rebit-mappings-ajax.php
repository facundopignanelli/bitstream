<?php
/**
 * AJAX endpoints of the ReBit Mappings hub (save, delete, reset to presets).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Rebit_Mappings_Ajax
{
    public function __construct()
    {
        add_action('wp_ajax_bitstream_save_rebit_mapping', [$this, 'handle_save_rebit_mapping']);
        add_action('wp_ajax_bitstream_delete_rebit_mapping', [$this, 'handle_delete_rebit_mapping']);
        add_action('wp_ajax_bitstream_reset_rebit_mappings', [$this, 'handle_reset_rebit_mappings']);
    }

    /**
     * AJAX handler to save (add or update) a ReBit mapping
     */
    public function handle_save_rebit_mapping()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $mode = sanitize_key($_POST['mode'] ?? 'add');
        $domain = sanitize_text_field(wp_unslash($_POST['domain'] ?? ''));
        $label = sanitize_text_field(wp_unslash($_POST['label'] ?? ''));
        $icon = sanitize_text_field(wp_unslash($_POST['icon'] ?? ''));
        $original_domain = sanitize_text_field(wp_unslash($_POST['original_domain'] ?? ''));

        if (empty($domain) || empty($label) || empty($icon)) {
            wp_send_json_error(['message' => __('Domain, label, and icon are all required.', 'bitstream')], 400);
        }

        if ($mode === 'edit') {
            if (empty($original_domain)) {
                $original_domain = $domain;
            }
            $success = BitStream_ReBit_Mappings::update_mapping($original_domain, $domain, $label, $icon);
            if (!$success) {
                wp_send_json_error(['message' => __('Failed to update mapping. Check for duplicate domain or invalid data.', 'bitstream')], 400);
            }
            $message = __('Mapping updated successfully.', 'bitstream');
        } else {
            $success = BitStream_ReBit_Mappings::add_mapping($domain, $label, $icon);
            if (!$success) {
                wp_send_json_error(['message' => __('A mapping for this domain already exists.', 'bitstream')], 400);
            }
            $message = __('Mapping added successfully.', 'bitstream');
        }

        wp_send_json_success([
            'message'  => $message,
            'mapping'  => [
                'domain' => BitStream_ReBit_Mappings::normalize_domain($domain),
                'label'  => $label,
                'icon'   => $icon,
            ],
            'mappings' => BitStream_ReBit_Mappings::get_all_mappings(),
        ]);
    }

    /**
     * AJAX handler to delete a ReBit mapping
     */
    public function handle_delete_rebit_mapping()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $domain = sanitize_text_field(wp_unslash($_POST['domain'] ?? ''));
        if (empty($domain)) {
            wp_send_json_error(['message' => __('Domain is required.', 'bitstream')], 400);
        }

        $normalized = BitStream_ReBit_Mappings::normalize_domain($domain);
        $all = BitStream_ReBit_Mappings::get_all_mappings();
        $deleted_item = null;
        foreach ($all as $item) {
            if (BitStream_ReBit_Mappings::normalize_domain($item['domain']) === $normalized) {
                $deleted_item = $item;
                break;
            }
        }

        $success = BitStream_ReBit_Mappings::remove_mapping($domain);
        if (!$success) {
            wp_send_json_error(['message' => __('Mapping not found or could not be removed.', 'bitstream')], 404);
        }

        wp_send_json_success([
            'message' => __('Mapping removed.', 'bitstream'),
            'deleted' => $deleted_item,
            'mappings' => BitStream_ReBit_Mappings::get_all_mappings(),
        ]);
    }

    /**
     * AJAX handler to reset mappings to factory defaults
     */
    public function handle_reset_rebit_mappings()
    {
        check_ajax_referer('bitstream_rebit_mappings_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You do not have permission to manage ReBit mappings.', 'bitstream')], 403);
        }

        $defaults = BitStream_ReBit_Mappings::reset_default_mappings();

        wp_send_json_success([
            'message'  => __('ReBit mappings have been reset to factory defaults.', 'bitstream'),
            'mappings' => $defaults,
        ]);
    }
}
