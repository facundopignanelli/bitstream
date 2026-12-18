/**
 * BitStream social embed cards (markup: includes/embeds/class-embed-renderer.php).
 *
 * - Players (YouTube, Vimeo, TikTok, Spotify, SoundCloud) load only when clicked.
 * - Official Instagram/Threads widgets load only when asked for.
 * - Broken hotlinked images: avatars fall back to an initial, media items, article covers
 *   and site icons are hidden.
 * - Long post text is clamped with a "Show more" toggle.
 *
 * Everything uses event delegation, so cards added later (infinite scroll, previews) work too.
 */
(function () {
    'use strict';

    // Read when needed: the localized data is printed after this script.
    function label(key, fallback) {
        var i18n = (window.bitstream_ajax && window.bitstream_ajax.embeds_i18n) || {};
        return i18n[key] || fallback;
    }
    var loadedScripts = {};

    function startPlayer(button) {
        var player = button.closest('.bs-embed-player');
        if (!player || !player.dataset.src) {
            return;
        }
        var iframe = document.createElement('iframe');
        iframe.src = player.dataset.src;
        iframe.title = player.dataset.title || '';
        iframe.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen; clipboard-write';
        iframe.setAttribute('allowfullscreen', '');
        iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        iframe.loading = 'lazy';
        player.replaceChildren(iframe);
        player.classList.add('is-playing');
    }

    function loadWidget(button) {
        var widget = button.closest('.bs-embed-widget');
        var template = widget && widget.querySelector('template');
        if (!template) {
            return;
        }
        var holder = document.createElement('div');
        holder.className = 'bs-embed-widget-content';
        holder.appendChild(template.content.cloneNode(true));
        widget.appendChild(holder);
        widget.classList.add('is-loaded');

        var src = widget.dataset.script;
        if (!src) {
            return;
        }
        if (src.indexOf('instagram.com') !== -1 && window.instgrm && window.instgrm.Embeds) {
            window.instgrm.Embeds.process();
            return;
        }
        // Threads' script scans the page when it runs, so it is added again for each widget.
        if (loadedScripts[src] && src.indexOf('threads.') === -1) {
            return;
        }
        loadedScripts[src] = true;
        var script = document.createElement('script');
        script.async = true;
        script.src = src;
        document.body.appendChild(script);
    }

    function toggleText(button) {
        var text = button.previousElementSibling;
        if (!text) {
            return;
        }
        var clamped = text.classList.toggle('is-clamped');
        button.textContent = clamped ? label('more', 'Show more') : label('less', 'Show less');
        button.setAttribute('aria-expanded', clamped ? 'false' : 'true');
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element)) {
            return;
        }
        var start = target.closest('.bs-embed-player-start');
        if (start) {
            event.preventDefault();
            event.stopPropagation();
            startPlayer(start);
            return;
        }
        var load = target.closest('.bs-embed-widget-load');
        if (load) {
            event.preventDefault();
            event.stopPropagation();
            loadWidget(load);
            return;
        }
        var more = target.closest('.bs-embed-more');
        if (more) {
            event.preventDefault();
            event.stopPropagation();
            toggleText(more);
            return;
        }
        // Links inside a card open the original post; keep them from triggering card-level handlers.
        if (target.closest('.bs-embed a')) {
            event.stopPropagation();
        }
    }, true);

    // Hotlinked images can disappear (deleted posts, expired links).
    document.addEventListener('error', function (event) {
        var img = event.target;
        if (!(img instanceof HTMLImageElement) || !img.closest('.bs-embed')) {
            return;
        }
        if (img.classList.contains('bs-embed-avatar')) {
            var initial = document.createElement('span');
            initial.className = img.className + ' bs-embed-avatar--initial';
            initial.setAttribute('aria-hidden', 'true');
            initial.textContent = img.dataset.initial || '';
            img.replaceWith(initial);
            return;
        }
        var item = img.closest('.bs-embed-media-item, .bs-embed-link-image, .bs-embed-player-start');
        if (img.classList.contains('bs-embed-article-site-icon')) {
            img.remove(); // the network icon next to it shows instead
            return;
        }
        var cover = img.closest('.bs-embed-article-cover');
        if (cover) {
            cover.remove();
            return;
        }
        if (img.classList.contains('bs-embed-link-image')) {
            img.remove();
            return;
        }
        if (item && item.classList.contains('bs-embed-player-start')) {
            img.remove();
            return;
        }
        if (item) {
            var grid = item.parentElement;
            item.remove();
            if (grid && !grid.querySelector('.bs-embed-media-item')) {
                grid.remove();
            }
        }
    }, true);

    function clampLongText(root) {
        var scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('.bs-embed-text:not([data-clamp])').forEach(function (text) {
            text.setAttribute('data-clamp', '1');
            if (text.closest('.bs-embed-quote')) {
                return;
            }
            var lineHeight = parseFloat(getComputedStyle(text).lineHeight) || 24;
            if (text.scrollHeight <= lineHeight * 11) {
                return;
            }
            text.classList.add('is-clamped');
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'bs-embed-more';
            button.setAttribute('aria-expanded', 'false');
            button.textContent = label('more', 'Show more');
            text.after(button);
        });
    }

    var pending = false;
    function scheduleClamp() {
        if (pending) {
            return;
        }
        pending = true;
        window.requestAnimationFrame(function () {
            pending = false;
            clampLongText(document);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scheduleClamp);
    } else {
        scheduleClamp();
    }
    if ('MutationObserver' in window) {
        // Only insertions that bring embed text (cards from Load More, previews) need a check.
        new MutationObserver(function (mutations) {
            for (var i = 0; i < mutations.length; i++) {
                var added = mutations[i].addedNodes;
                for (var j = 0; j < added.length; j++) {
                    var node = added[j];
                    if (node.nodeType === 1 && (node.matches('.bs-embed-text') || node.querySelector('.bs-embed-text'))) {
                        scheduleClamp();
                        return;
                    }
                }
            }
        }).observe(document.documentElement, { childList: true, subtree: true });
    }

})();
