<?php
/**
 * The data every BitStream script gets as `bitstream_ajax` (URLs, nonces, limits, vendor
 * files, moods, hashtags).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Client_Data
{
    /**
     * The nonces the scripts use, keyed as in `bitstream_ajax` (also sent fresh by the
     * bitstream_refresh_nonces action when a long-open page's nonces have expired).
     */
    public static function nonces()
    {
        $nonces = [];
        foreach (self::NONCE_ACTIONS as $key => $action) {
            $nonces[$key] = wp_create_nonce($action);
        }
        return $nonces;
    }

    /** `bitstream_ajax` key => nonce action. */
    const NONCE_ACTIONS = [
        'like_nonce'             => 'bitstream_like_nonce',
        'load_more_nonce'        => 'bitstream_load_more_nonce',
        'og_fetch_nonce'         => 'bitstream_og_fetch_nonce',
        'media_upload_nonce'     => 'bitstream_media_upload_nonce',
        'media_crop_nonce'       => 'bitstream_media_crop_nonce',
        'delete_post_nonce'      => 'bitstream_delete_post_nonce',
        'composer_submit_nonce'  => 'bitstream_composer_submit_nonce',
        'save_share_image_nonce' => 'bitstream_save_share_image_nonce',
        'rebit_mappings_nonce'   => 'bitstream_rebit_mappings_nonce',
    ];

    /**
     * The whole `bitstream_ajax` object for the current user.
     */
    public static function get_localized_data()
    {
        return self::nonces() + [
            'ajax_url'           => admin_url('admin-ajax.php'),
            'feed_url'           => BitStream_Shortcodes::get_feed_page_url(),
            'composer_url'       => BitStream_Shortcodes::get_feed_page_url(),
            'plugin_url'         => BITSTREAM_PLUGIN_URL,
            'sw_url'             => BitStream_PWA_Manager::service_worker_url(),
            'sw_scopes'          => BitStream_PWA_Manager::service_worker_scopes(),
            'max_upload_bytes'   => BitStream_Media::max_upload_bytes(),
            'upload_part_bytes'  => BitStream_Media::upload_part_bytes(),
            'max_media'          => BitStream_Media::MAX_MEDIA,
            'media_types'        => BitStream_Media::media_types_by_extension(),
            'is_logged_in'       => is_user_logged_in(),
            'vendor'             => [
                'emoji_data'    => bitstream_vendor_url('emoji-data', 'emoji.json'),
                'fa_icons'      => bitstream_vendor_url('fontawesome', 'icons.json'),
                'html_to_image' => bitstream_vendor_url('html-to-image', 'html-to-image.js'),
            ],
            'font_awesome'       => BitStream_Font_Awesome::client_data(),
            'preset_moods'       => BitStream_Moods::PRESET_MOODS,
            'custom_moods'       => is_user_logged_in() ? (get_user_meta(get_current_user_id(), '_bitstream_custom_moods', true) ?: []) : [],
            // Only the composer's autocomplete uses it: visitors get none, writers the 500 most used.
            'hashtags'           => current_user_can('edit_posts') ? array_slice(BitStream_Hashtags::get_hashtag_counts(), 0, 500, true) : [],
            'embeds_i18n'        => ['more' => __('Show more', 'bitstream'), 'less' => __('Show less', 'bitstream')],
        ];
    }
}
