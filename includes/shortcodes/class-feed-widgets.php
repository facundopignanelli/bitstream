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
     * Render the About Box
     */
    public static function render_about_box()
    {
        ob_start();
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
        return ob_get_clean();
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

        $keys = BitStream_Push_Notifications::get_vapid_keys();
        $vapid_public = isset($keys['public_key']) ? $keys['public_key'] : '';
        if (empty($vapid_public)) {
            return '';
        }

        ob_start();
        ?>
        <div class="bitstream-push-widget-container" style="display: none;">
            <a href="#" role="button" data-vapid-public="<?php echo esc_attr($vapid_public); ?>"
                class="<?php echo esc_attr(trim($class . ' bitstream-quick-action-link bitstream-push-subscribe-btn')); ?>">
                <i class="fa-solid fa-bell" aria-hidden="true"></i>
                <span>Get Notifications</span>
            </a>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * The "nothing here" card of the feed and the preview grid.
     */
    private static function render_empty_feed($message)
    {
        echo '<div class="bitstream-feed-empty"><p>' . esc_html($message) . '</p></div>';
    }
}
