<?php
/**
 * Comments under a bit's card: which comments are shown, how each is printed, and the one
 * comment form of the page (moved by the timeline script into the bit whose comments open).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Comments
{
    /**
     * A bit on this page that takes comments: the page's one shared comment form is printed for it
     * in the footer and moved into whichever bit's comments are opened (see print_comment_form()).
     *
     * @var int
     */
    private static $comment_form_post_id = 0;

    /**
     * Comments of the cards about to be rendered, by bit ID (see prime_cards()).
     *
     * @var array<int, WP_Comment[]>
     */
    private static $card_comments = [];

    public function __construct()
    {
        add_action('wp_footer', [__CLASS__, 'print_comment_form']);
    }

    /**
     * Custom walker callback for modern, comment layouts
     */
    public static function comment_callback($comment, $args, $depth)
    {
        $GLOBALS['comment'] = $comment;
        $tag = ('div' === $args['style']) ? 'div' : 'li';
    ?>
        <<?php echo tag_escape($tag); ?> id="comment-<?php comment_ID(); ?>" <?php comment_class(empty($args['has_children']) ? '' : 'parent'); ?>>
            <article id="div-comment-<?php comment_ID(); ?>" class="bit-modern-comment">
                <div class="bit-modern-comment-avatar">
                    <?php if (0 != $args['avatar_size'])
            echo get_avatar($comment, $args['avatar_size']); ?>
                </div>
                <div class="bit-modern-comment-content">
                    <div class="bit-modern-comment-header">
                        <cite class="fn bit-modern-comment-author"><?php echo get_comment_author_link(); ?></cite>
                        <span class="bit-modern-comment-date">
                            <a href="<?php echo esc_url(get_comment_link($comment, $args)); ?>">
                                <?php echo esc_html(get_comment_date()); ?>
                            </a>
                        </span>
                    </div>
                    
                    <?php if ('0' == $comment->comment_approved): ?>
                        <p class="comment-awaiting-moderation"><?php esc_html_e('Your comment is awaiting moderation.', 'bitstream'); ?></p>
                    <?php
        endif; ?>

                    <div class="bit-modern-comment-text">
                        <?php comment_text(); ?>
                    </div>

                    <div class="bit-modern-comment-actions">
                        <?php edit_comment_link(esc_html__('Edit', 'bitstream'), '<span class="edit-link">', '</span>'); ?>
                        <?php
        comment_reply_link(array_merge($args, [
            'add_below' => 'div-comment',
            'depth' => $depth,
            'max_depth' => $args['max_depth'],
            'before' => '<span class="reply-link">',
            'after' => '</span>'
        ]));
    ?>
                    </div>
                </div>
            </article>
        <?php
    }

    /**
     * The comments shown on a card: approved ones, plus the visitor's own comments still
     * awaiting moderation (shown with a note, as WordPress's own comment lists do).
     */
    public static function comment_query_args($post_id)
    {
        $args = ['post_id' => $post_id, 'status' => 'approve'];
        if (is_user_logged_in()) {
            $args['include_unapproved'] = [get_current_user_id()];
        } else {
            $email = wp_get_unapproved_comment_author_email();
            if ($email) {
                $args['include_unapproved'] = [$email];
            }
        }
        return $args;
    }

    /**
     * Fetches the comments of several cards in one query (instead of one query per card).
     *
     * @param int[] $post_ids Bits about to be rendered.
     */
    public static function prime_cards(array $post_ids)
    {
        $post_ids = array_values(array_unique(array_filter(array_map('intval', $post_ids))));
        if (!$post_ids) {
            return;
        }
        $args = self::comment_query_args(0);
        unset($args['post_id']);
        $args['post__in'] = $post_ids;

        foreach ($post_ids as $post_id) {
            self::$card_comments[$post_id] = [];
        }
        foreach (get_comments($args) as $comment) {
            self::$card_comments[(int) $comment->comment_post_ID][] = $comment;
        }
    }

    /**
     * The comments shown on a card (comment_query_args()), from prime_cards() when it fetched them.
     *
     * @return WP_Comment[]
     */
    public static function card_comments($post_id)
    {
        $post_id = (int) $post_id;
        if (isset(self::$card_comments[$post_id])) {
            $comments = self::$card_comments[$post_id];
            unset(self::$card_comments[$post_id]); // Used once: a later render reads them again.
            return $comments;
        }
        return get_comments(self::comment_query_args($post_id));
    }

    /**
     * The first bit card with open comments on the page hosts the comment form at first.
     */
    public static function claim_comment_form($post_id)
    {
        if (!self::$comment_form_post_id) {
            self::$comment_form_post_id = (int) $post_id;
        }
    }

    /**
     * Prints the page's single comment form (hidden), for a bit that takes comments.
     *
     * Cards only hold an empty `.bit-comment-form` slot: one form per card repeated the form's
     * element IDs (`respond`, `commentform`, `comment_post_ID`…), so WordPress's reply script used
     * the first card's form. The timeline moves this form into the bit whose comments are opened and
     * sets its `comment_post_ID`; replying moves it under the comment.
     */
    public static function print_comment_form()
    {
        if (!self::$comment_form_post_id) {
            return;
        }
        echo '<div id="bitstream-comment-form-home" hidden><div class="bit-comment-form">';
        comment_form([
            'comment_notes_after' => '',
            'title_reply'         => __('Leave a Comment', 'bitstream'),
            'logged_in_as'        => '',
            'comment_field'       => '<p><textarea id="comment" name="comment" required aria-label="' . esc_attr__('Comment', 'bitstream') . '"></textarea></p>',
        ], self::$comment_form_post_id);
        echo '</div></div>';
    }
}
