/**
 * Small helpers shared by the BitStream scripts.
 *
 * - BitStream.isMobileLayout()            true below 1024px (the mobile layout breakpoint).
 * - BitStream.updateUrlParams(changes)     set (value) or remove (null) query parameters without
 *                                          reloading or adding a history entry.
 * - BitStream.copyText(text)               copy to the clipboard (with a fallback for http pages
 *                                          and older browsers); resolves true when copied.
 * - BitStream.setBusy(button, busy, label) show a spinner in a button while work runs, then
 *                                          restore its content.
 * - BitStream.placePopup(rect, w, h, opts) where to put a popup of w×h next to an anchor rect
 *                                          (viewport coordinates), kept on screen.
 * - BitStream.onDismiss(el, close, opts)   call close() on a press outside el or on Escape;
 *                                          returns a function that stops listening.
 * - BitStream.twemojiBase()                base URL of the pinned Twemoji image release.
 * - BitStream.emojiFallback(img)           show the emoji as text if its Twemoji image fails.
 * - BitStream.applyMediaDeterrents(scope)  no download / picture-in-picture buttons on videos and
 *                                          no dragging images out, inside scope (default document).
 * - BitStream.escapeHtml(str)              escape text for use in HTML or an attribute value.
 * - BitStream.lockScroll(lock)             lock (true) or release (false) page scrolling; counted,
 *                                          so nested dialogs only release it when the last closes.
 * - BitStream.modal(el, opts)              open()/close()/isOpen() for a dialog element: toggles
 *                                          `hidden` and `.is-open`, locks scrolling, and Escape
 *                                          closes the dialog opened last. Clicks on
 *                                          [data-composer-modal-close] inside it close it (opts.closeSelector
 *                                          changes that; null wires nothing). opts.onClose runs after closing.
 */
(function () {
    'use strict';

    window.BitStream = window.BitStream || {};

    window.BitStream.isMobileLayout = function () {
        return window.innerWidth < 1024;
    };

    window.BitStream.updateUrlParams = function (changes) {
        if (!window.history || typeof window.history.replaceState !== 'function') return;
        let url;
        try {
            url = new URL(window.location.href);
        } catch (_) {
            return;
        }
        let changed = false;
        Object.keys(changes || {}).forEach(function (name) {
            const value = changes[name];
            if (value === null || value === undefined || value === false) {
                if (url.searchParams.has(name)) {
                    url.searchParams.delete(name);
                    changed = true;
                }
            } else if (url.searchParams.get(name) !== String(value)) {
                url.searchParams.set(name, String(value));
                changed = true;
            }
        });
        if (changed) {
            window.history.replaceState(window.history.state || {}, document.title, url.pathname + url.search + url.hash);
        }
    };

    // Remove several parameters: BitStream.removeUrlParams(['a', 'b']).
    window.BitStream.removeUrlParams = function (names) {
        const changes = {};
        (names || []).forEach(function (name) { changes[name] = null; });
        window.BitStream.updateUrlParams(changes);
    };

    window.BitStream.escapeHtml = function (str) {
        if (str === undefined || str === null) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    };

    let scrollLocks = 0;
    window.BitStream.lockScroll = function (lock) {
        scrollLocks = Math.max(0, scrollLocks + (lock ? 1 : -1));
        document.body.style.overflow = scrollLocks > 0 ? 'hidden' : '';
    };

    const openModals = [];
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && openModals.length && !event.defaultPrevented) {
            // preventDefault(): other Escape handlers (the composer's dialogs, the mobile screens)
            // leave this press alone, so one press closes one layer.
            event.preventDefault();
            openModals[openModals.length - 1].close();
        }
    });

    window.BitStream.modal = function (el, opts) {
        if (el.bitstreamModal) return el.bitstreamModal;
        const options = opts || {};
        const modal = {
            el: el,
            isOpen: function () { return openModals.indexOf(modal) !== -1; },
            open: function () {
                if (modal.isOpen()) return;
                el.hidden = false;
                el.classList.add('is-open');
                openModals.push(modal);
                window.BitStream.lockScroll(true);
            },
            close: function () {
                if (!modal.isOpen()) return;
                openModals.splice(openModals.indexOf(modal), 1);
                el.hidden = true;
                el.classList.remove('is-open');
                window.BitStream.lockScroll(false);
                if (typeof options.onClose === 'function') options.onClose();
            }
        };
        const closeSelector = options.closeSelector === undefined ? '[data-composer-modal-close]' : options.closeSelector;
        if (closeSelector) {
            el.querySelectorAll(closeSelector).forEach(function (closer) {
                closer.addEventListener('click', function (event) {
                    event.preventDefault();
                    modal.close();
                });
            });
        }
        el.bitstreamModal = modal;
        return modal;
    };

    window.BitStream.copyText = function (text) {
        const fallback = function () {
            const field = document.createElement('textarea');
            field.value = text;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            let ok = false;
            try { ok = document.execCommand('copy'); } catch (_) { ok = false; }
            document.body.removeChild(field);
            return ok;
        };
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).then(function () { return true; }, fallback);
        }
        return Promise.resolve(fallback());
    };

    window.BitStream.setBusy = function (button, busy, label) {
        if (!button) return;
        if (busy) {
            if (button.dataset.bitstreamBusy === '1') return;
            button.dataset.bitstreamBusy = '1';
            button._bitstreamContent = Array.from(button.childNodes);
            button.disabled = true;
            button.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>' + (label ? ' ' : '');
            if (label) button.appendChild(document.createTextNode(label));
            return;
        }
        if (button.dataset.bitstreamBusy !== '1') return;
        delete button.dataset.bitstreamBusy;
        button.disabled = false;
        button.replaceChildren.apply(button, button._bitstreamContent || []);
        button._bitstreamContent = null;
    };

    /**
     * Position for a popup anchored to a rect, in viewport coordinates.
     * opts.align: 'end' (right edges line up, default) or 'start' (left edges line up).
     * opts.prefer: 'below' (default) or 'above'; flips to the other side when it does not fit.
     * opts.gap: space between anchor and popup (6). opts.margin: space kept from the edges (12).
     * Returns {top, left, above}.
     */
    window.BitStream.placePopup = function (rect, width, height, opts) {
        opts = opts || {};
        const gap = opts.gap !== undefined ? opts.gap : 6;
        const margin = opts.margin !== undefined ? opts.margin : 12;
        const vw = window.innerWidth;
        const vh = window.innerHeight;

        let left = opts.align === 'start' ? rect.left : rect.right - width;
        left = Math.max(margin, Math.min(left, vw - width - margin));

        const belowTop = rect.bottom + gap;
        const aboveTop = rect.top - height - gap;
        // Use the preferred side when the popup fits there, otherwise the other one.
        const above = opts.prefer === 'above'
            ? aboveTop >= margin
            : belowTop + height > vh - margin;
        const top = Math.max(margin, above ? aboveTop : belowTop);
        return { top: top, left: left, above: above };
    };

    /**
     * Close a popup when the user presses outside it (or outside opts.ignore, a selector) or hits
     * Escape. Starts listening after the current event, so the press that opened it does not
     * close it. Returns a function that removes the listeners.
     */
    window.BitStream.onDismiss = function (el, close, opts) {
        opts = opts || {};
        let active = true;
        const onPointer = function (e) {
            if (!el.contains(e.target) && !(opts.ignore && e.target.closest && e.target.closest(opts.ignore))) {
                close();
            }
        };
        const onKey = function (e) {
            if (e.key === 'Escape') close();
        };
        const timer = setTimeout(function () {
            if (!active) return;
            document.addEventListener('pointerdown', onPointer, true);
            document.addEventListener('keydown', onKey);
        }, 0);
        return function () {
            active = false;
            clearTimeout(timer);
            document.removeEventListener('pointerdown', onPointer, true);
            document.removeEventListener('keydown', onKey);
        };
    };

    window.BitStream.twemojiBase = function () {
        const ajax = window.bitstream_ajax;
        return (ajax && ajax.vendor && ajax.vendor.twemoji_base)
            || (typeof window.twemoji !== 'undefined' && window.twemoji.base) || '';
    };

    window.BitStream.emojiFallback = function (img) {
        if (!img || img.dataset.hasErrorListener) return;
        img.dataset.hasErrorListener = 'true';
        img.addEventListener('error', function () {
            const alt = img.getAttribute('alt');
            if (!alt) return;
            const span = document.createElement('span');
            span.className = 'bitstream-native-emoji';
            span.textContent = alt;
            img.replaceWith(span);
        });
    };

    window.BitStream.applyMediaDeterrents = function (scope) {
        const root = scope || document;
        root.querySelectorAll('video, audio').forEach(mediaEl => {
            mediaEl.setAttribute('controlsList', 'nodownload noplaybackrate');
            mediaEl.setAttribute('disablepictureinpicture', '');
            mediaEl.disablePictureInPicture = true;
        });
        root.querySelectorAll('img').forEach(img => {
            img.addEventListener('dragstart', (event) => event.preventDefault());
        });
    };
})();
