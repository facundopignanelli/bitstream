(function () {
    'use strict';

    /**
     * Emoji in the bundled Twemoji font, so they look the same on every device.
     *
     * - BitStream.emojiSpan(char)          an element that draws one emoji with the font.
     * - BitStream.parseEmojis(container)   wrap the emoji of a container's text in such elements.
     *
     * The emoji stay text (they can be copied, searched and read aloud). Only these elements use the
     * font (.bitstream-emoji in card-text.css), so the theme's text, digits and symbols never do.
     *
     * WordPress's own emoji script turns emoji into images in browsers that lack the newest ones. It
     * leaves the children marked `wp-exclude-emoji` of whatever is added to the page alone, hence the
     * inner element; images it made before BitStream ran become text again.
     */
    window.BitStream = window.BitStream || {};

    // One emoji: a keycap, a flag, or emoji joined by U+200D with their skin tones and tags.
    // © ® ™ ♟ count only when written as emoji (U+FE0F), and nothing marked as text (U+FE0E) does.
    const PART = '(?:[\\u00A9\\u00AE\\u2122\\u265F]\\uFE0F|(?![#*0-9\\u00A9\\u00AE\\u2122\\u265F\\u{1F1E6}-\\u{1F1FF}])\\p{Emoji}(?:\\uFE0F|\\p{Emoji_Modifier})?)(?:[\\u{E0020}-\\u{E007E}]+\\u{E007F})?';
    const EMOJI = new RegExp('(?:[#*0-9]\\uFE0F?\\u20E3|[\\u{1F1E6}-\\u{1F1FF}]{2}|' + PART + '(?:\\u200D' + PART + ')*)(?!\\uFE0E)', 'gu');

    // Text being edited, code that is not text, and emoji that are already wrapped.
    const SKIP = '[contenteditable], [role="textbox"], textarea, select, script, style, svg, .bitstream-emoji';

    window.BitStream.emojiSpan = function (char) {
        const span = document.createElement('span');
        span.className = 'bitstream-emoji';
        const text = document.createElement('span');
        text.className = 'wp-exclude-emoji';
        text.textContent = char;
        span.appendChild(text);
        return span;
    };

    window.BitStream.parseEmojis = function (container) {
        if (!container || (container.closest && container.closest(SKIP))) return;
        container.querySelectorAll('img.emoji[alt]').forEach((img) => {
            if (!img.closest(SKIP)) img.replaceWith(window.BitStream.emojiSpan(img.alt));
        });
        const walker = document.createTreeWalker(container, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, {
            acceptNode: (node) => {
                if (node.nodeType === Node.TEXT_NODE) return NodeFilter.FILTER_ACCEPT;
                return node.matches(SKIP) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_SKIP;
            }
        });
        const texts = [];
        while (walker.nextNode()) texts.push(walker.currentNode);

        texts.forEach((node) => {
            const text = node.nodeValue;
            const parts = [];
            let end = 0;
            for (const match of text.matchAll(EMOJI)) {
                if (match.index > end) parts.push(text.slice(end, match.index));
                parts.push(window.BitStream.emojiSpan(match[0]));
                end = match.index + match[0].length;
            }
            if (!end) return;
            if (end < text.length) parts.push(text.slice(end));
            node.replaceWith(...parts);
        });
    };
})();
