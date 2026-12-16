<?php
/**
 * A bit's link (rebit): saving its card data.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One set of rules for saving a link, used by the composer (bits with a link and rebits), the
 * block editor's preview and bits saved anywhere else (BitStream_Content_Display::save_rebit_og_data).
 */
class BitStream_Link_Data
{
    /**
     * Save the link of $post_id.
     *
     * Social posts, videos, music, bits and articles become an embed card (its title, description
     * and image are copied for feeds and previews). Other links get a link card: the author's own
     * fields when there are any, otherwise the page's Open Graph data.
     *
     * @param int        $post_id
     * @param string     $url
     * @param array      $manual Author's fields: title, description, image, image_removed,
     *                           attachment_id (an image uploaded for this link, already validated).
     * @param array|null $card   An embed card already fetched for $url.
     * @return array{title: string, description: string, image: string} What was saved.
     */
    public static function save($post_id, $url, array $manual = [], $card = null)
    {
        $post_id = (int) $post_id;
        $url = esc_url_raw($url);
        update_post_meta($post_id, 'bitstream_rebit_url', $url);

        $embeds = class_exists('BitStream_Embeds');
        if ($card === null && $embeds) {
            $card = BitStream_Embeds::fetch_card($url);
        }
        if ($card) {
            BitStream_Embeds::attach_to_post($post_id, $url, $card);
            delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
            $summary = BitStream_Embeds::summary($card);
            return [
                'title' => (string) $summary['title'],
                'description' => (string) $summary['description'],
                'image' => (string) $summary['image'],
            ];
        }
        if ($embeds) {
            BitStream_Embeds::clear_post($post_id);
        }

        $link = self::resolve($url, $manual);
        if ($link['attachment_id'] > 0) {
            update_post_meta($post_id, '_bitstream_rebit_attachment_id', $link['attachment_id']);
        } else {
            delete_post_meta($post_id, '_bitstream_rebit_attachment_id');
        }
        return self::save_summary($post_id, $link);
    }

    /**
     * Store a link's title, description and image as the bit's summary meta
     * (_bitstream_og_title/_desc/_image), which feeds, push notifications, search and the block
     * editor read. Used for plain links and for embed cards.
     *
     * @return array{title: string, description: string, image: string} The stored values.
     */
    public static function save_summary($post_id, array $summary)
    {
        $stored = [
            'title' => sanitize_text_field((string) ($summary['title'] ?? '')),
            'description' => sanitize_textarea_field((string) ($summary['description'] ?? '')),
            'image' => esc_url_raw((string) ($summary['image'] ?? '')),
        ];
        update_post_meta($post_id, '_bitstream_og_title', $stored['title']);
        update_post_meta($post_id, '_bitstream_og_desc', $stored['description']);
        if ($stored['image'] !== '') {
            update_post_meta($post_id, '_bitstream_og_image', $stored['image']);
        } else {
            delete_post_meta($post_id, '_bitstream_og_image');
        }
        return $stored;
    }

    /**
     * The bit's stored link summary (see save_summary()).
     *
     * @return array{title: string, description: string, image: string}
     */
    public static function get_summary($post_id)
    {
        return [
            'title' => (string) get_post_meta($post_id, '_bitstream_og_title', true),
            'description' => (string) get_post_meta($post_id, '_bitstream_og_desc', true),
            'image' => (string) get_post_meta($post_id, '_bitstream_og_image', true),
        ];
    }

    /**
     * Link card values for $url from the author's fields (see save()), read from the page where
     * the author gave none. Writes nothing: the composer's live preview uses it too.
     *
     * @return array{title: string, description: string, image: string, attachment_id: int}
     */
    public static function resolve($url, array $manual = [])
    {
        $title = trim((string) ($manual['title'] ?? ''));
        $description = (string) ($manual['description'] ?? '');
        $image = (string) ($manual['image'] ?? '');
        $image_removed = !empty($manual['image_removed']);
        $attachment_id = (int) ($manual['attachment_id'] ?? 0);
        $has_manual = $title !== '' || $description !== '' || $image !== '' || $image_removed || $attachment_id > 0;

        // The author's edits are kept as they are (an emptied description stays empty); the page
        // is only read for what the author did not provide.
        if (!$has_manual || $title === '') {
            $og = self::fetch_og($url);
            if ($title === '') {
                $title = (string) ($og['title'] ?? '');
            }
            if (!$has_manual) {
                $description = (string) ($og['description'] ?? '');
                $image = (string) ($og['image'] ?? '');
            }
        }

        $attachment_url = $attachment_id > 0 && !$image_removed ? (string) wp_get_attachment_url($attachment_id) : '';
        if ($image_removed) {
            $image = '';
        } elseif ($attachment_url !== '') {
            $image = $attachment_url;
        }

        return [
            'title' => sanitize_text_field($title !== '' ? $title : $url),
            'description' => sanitize_textarea_field($description),
            'image' => esc_url_raw($image),
            'attachment_id' => $attachment_url !== '' ? $attachment_id : 0,
        ];
    }

    /**
     * Remove a bit's link and everything saved with it.
     */
    public static function clear($post_id)
    {
        foreach (['bitstream_rebit_url', '_bitstream_og_title', '_bitstream_og_desc', '_bitstream_og_image', '_bitstream_rebit_attachment_id'] as $key) {
            delete_post_meta((int) $post_id, $key);
        }
        if (class_exists('BitStream_Embeds')) {
            BitStream_Embeds::clear_post((int) $post_id);
        }
    }

    /**
     * Open Graph data of a page (title, description, image), or [] when it cannot be read.
     */
    public static function fetch_og($url)
    {
        if (!class_exists('BitStream_OG_Fetcher')) {
            return [];
        }
        $fetcher = new BitStream_OG_Fetcher();
        $data = $fetcher->fetch_og_data($url);
        return is_array($data) ? $data : [];
    }
}
