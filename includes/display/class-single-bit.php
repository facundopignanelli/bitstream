<?php
/**
 * A bit's own page (/bitstream/<slug>/): the theme's page template with the bit's card, its
 * comments open and the theme's own comments area left out.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Single_Bit
{
    public function __construct()
    {
        add_action('template_redirect', [$this, 'handle_single_bit_display']);
    }

    /**
     * Handle single bit post display using theme template
     */
    public function handle_single_bit_display()
    {
        global $post;

        if (is_single() && $post && $post->post_type === 'bit') {
            // Ensure assets are loaded with proper priority
            wp_enqueue_style('bitstream-css');
            wp_enqueue_script('bitstream-js');

            // Add body class for better targeting
            add_filter('body_class', function ($classes) {
                $classes[] = 'bitstream-single-bit';
                return $classes;
            });

            // Use the theme's page template by filtering the content
            add_filter('the_content', [$this, 'single_bit_content']);

            // The card shows the comments (opened, with BitStream's comment form): leave out the
            // theme's comments area, whose form would share the IDs WordPress's reply script and
            // the card rely on (respond, commentform, comment_post_ID…).
            add_filter('comments_template', [__CLASS__, 'no_comments_template'], 99);
            foreach (['core/comments', 'core/post-comments', 'core/post-comments-form'] as $block) {
                add_filter('render_block_' . $block, '__return_empty_string', 99);
            }
        }
    }

    /**
     * The empty comments template used on a single bit's page (see handle_single_bit_display()).
     */
    public static function no_comments_template()
    {
        return BITSTREAM_PLUGIN_PATH . 'includes/no-comments-template.php';
    }

    /**
     * Filter content for single bit posts
     */
    public function single_bit_content($content)
    {
        global $post;

        // Prevent infinite loop by checking if we're already processing
        static $processing = false;
        if ($processing) {
            return $content;
        }

        if (is_single() && $post && $post->post_type === 'bit') {
            $processing = true;

            // Temporarily remove our filter to prevent infinite loop
            remove_filter('the_content', [$this, 'single_bit_content']);

            ob_start(); ?>
            <div class="bitstream-single-wrapper">
                <a href="<?php echo esc_url(BitStream_Shortcodes::get_feed_page_url()); ?>" class="bitstream-back-link">← Back to BitStream</a>
                 <?php echo BitStream_Content_Display::render_card($post->ID, true, ['comments_open' => true]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_card() ?>
            </div>
            <?php
            $output = ob_get_clean();

            // Re-add our filter
            add_filter('the_content', [$this, 'single_bit_content']);

            $processing = false;
            return $output;
        }

        return $content;
    }
}
