<?php
/**
 * Small blocks printed around the feed: the About box, the public RSS links, the push
 * subscription button and the empty-feed message.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Feed_Widgets
{
    /**
     * Print the About box
     */
    public static function print_about_box()
    {
        ?>
        <div class="bitstream-about-box">
            <p class="bitstream-about-version">
                BitStream v<?php echo esc_html(BITSTREAM_VERSION); ?>
            </p>
            <p>
                <a href="https://github.com/facundopignanelli/bitstream" target="_blank" rel="noopener" class="bitstream-about-link">
                    <i class="fa-brands fa-github" aria-hidden="true"></i> GitHub Repository
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * Public RSS feeds links
     */
    public static function get_public_rss_links()
    {
        return [
            [
                'url' => BitStream_Addresses::url('feed'),
                'icon' => 'fa-solid fa-rss',
                'label' => 'All Feed',
            ],
            [
                'url' => BitStream_Addresses::url('feed/bits'),
                'icon' => 'fa-solid fa-comment',
                'label' => 'Bits Only',
            ],
            [
                'url' => BitStream_Addresses::url('feed/rebits'),
                'icon' => 'fa-solid fa-link',
                'label' => 'ReBits Only',
            ],
        ];
    }

    /** Print the public RSS links. */
    public static function print_public_rss_links($link_class = 'bitstream-filter-link')
    {
        foreach (self::get_public_rss_links() as $link) {
            echo '<a class="' . esc_attr(trim($link_class . ' bitstream-quick-action-link')) . '" href="' . esc_url($link['url']) . '">';
            echo '<i class="' . esc_attr($link['icon']) . '" aria-hidden="true"></i>';
            echo '<span>' . esc_html($link['label']) . '</span>';
            echo '</a>';
        }
    }

    /** The site's public push key, or '' when notifications are off or not set up. */
    public static function push_public_key()
    {
        if (get_option('bitstream_enable_push_notifications', '1') !== '1') {
            return '';
        }
        $keys = BitStream_Push_Notifications::get_vapid_keys();
        return (string) ($keys['public_key'] ?? '');
    }

    /** Print the "Get Notifications" button (nothing when push_public_key() is empty). */
    public static function print_push_subscription_button($class = 'bitstream-filter-link')
    {
        $vapid_public = self::push_public_key();
        if ($vapid_public === '') {
            return;
        }
        ?>
        <div class="bitstream-push-widget-container" style="display: none;">
            <a href="#" role="button" data-vapid-public="<?php echo esc_attr($vapid_public); ?>"
                class="<?php echo esc_attr(trim($class . ' bitstream-quick-action-link bitstream-push-subscribe-btn')); ?>">
                <i class="fa-solid fa-bell" aria-hidden="true"></i>
                <span>Get Notifications</span>
            </a>
        </div>
        <?php
    }

    /**
     * The "nothing here" card of the feed and the preview grid.
     */
    public static function render_empty_feed($message)
    {
        echo '<div class="bitstream-feed-empty"><p>' . esc_html($message) . '</p></div>';
    }
}
