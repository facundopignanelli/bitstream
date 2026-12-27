<?php
/**
 * Fits the BitStream feed into whatever theme the site uses: how wide the feed is, the one-column
 * layout for narrow pages, and theme button colours that would hide BitStream's own.
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Theme_Compat
{
    /** Below this width (px) three columns leave too little room for the bits. */
    const THREE_COLUMN_MIN_WIDTH = 860;

    public function __construct()
    {
        add_action('wp_head', [__CLASS__, 'print_button_colours_script'], 0);
    }

    /**
     * Opens the feed layout. `alignwide` asks the theme for its wide width, the way wide blocks do;
     * themes without one ignore it. The theme can still leave little room on a large screen, so a
     * script measures the layout before it is painted; bitstream-layout.js follows later changes.
     */
    public static function print_layout_start()
    {
        echo '<div class="bitstream-feed-layout alignwide" data-three-column-min="' . esc_attr((string) self::THREE_COLUMN_MIN_WIDTH) . '">';
        wp_print_inline_script_tag("(function(s){var l=s&&s.closest('.bitstream-feed-layout');if(l){l.classList.toggle('is-narrow',l.clientWidth<Number(l.dataset.threeColumnMin));}})(document.currentScript);");
        echo '<button type="button" class="bitstream-sidebar-toggle" aria-expanded="false" aria-controls="bitstream-sidebar-start bitstream-sidebar-end">';
        echo '<i class="fa-solid fa-sliders" aria-hidden="true"></i><span>Search, filters and more</span>';
        echo '</button>';
    }

    /**
     * Twenty Twenty-One colours every button with rules stronger than any normal class, except
     * buttons marked as having their own colours. Mark BitStream's, including those added later;
     * the observer runs before the browser paints them.
     */
    public static function print_button_colours_script()
    {
        /**
         * Filters whether BitStream marks its buttons as having their own colours (`has-background`,
         * `has-text-color`). On by default for Twenty Twenty-One and its child themes.
         *
         * @param bool $mark
         */
        if (!apply_filters('bitstream_mark_button_colors', get_template() === 'twentytwentyone') || !BitStream_Shortcodes::is_bitstream_request()) {
            return;
        }
        wp_print_inline_script_tag("(function(){var q='[class*=\"bitstream\"] button,button[class*=\"bitstream\"],[class^=\"bit-\"] button,button[class^=\"bit-\"],[class^=\"bs-\"] button,button[class^=\"bs-\"]';function m(b){b.classList.add('has-background','has-text-color');}new MutationObserver(function(r){r.forEach(function(x){x.addedNodes.forEach(function(n){if(n.nodeType!==1||n.closest('#wpadminbar,.media-modal,.mce-container')){return;}if(n.matches(q)){m(n);}n.querySelectorAll(q).forEach(m);});});}).observe(document.documentElement,{childList:true,subtree:true});})();", ['id' => 'bitstream-button-colours']);
    }
}
