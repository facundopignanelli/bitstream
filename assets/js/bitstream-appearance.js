/**
 * Visitor light/dark choice (mobile More sheet and desktop sidebar → Appearance; markup from
 * BitStream_Colors::visitor_toggle_html(), tokens in
 * BitStream_Colors::inline_css()). "Auto" follows the site's Appearance setting; Light/Dark are saved on
 * this device and applied as html.bitstream-scheme-light / -dark. The head script printed by
 * BitStream_Colors::print_visitor_scheme_script() applies the saved choice before first paint.
 */
(function () {
    'use strict';

    var KEY = 'bitstream-color-scheme';
    var PREFIX = 'bitstream-scheme-';

    function read() {
        try {
            var v = window.localStorage.getItem(KEY);
            return v === 'light' || v === 'dark' ? v : 'auto';
        } catch (e) {
            return 'auto';
        }
    }

    function apply(scheme) {
        var root = document.documentElement;
        root.classList.remove(PREFIX + 'light', PREFIX + 'dark');
        if (scheme === 'light' || scheme === 'dark') {
            root.classList.add(PREFIX + scheme);
        }
        var buttons = document.querySelectorAll('[data-bitstream-scheme]');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-pressed', buttons[i].getAttribute('data-bitstream-scheme') === scheme ? 'true' : 'false');
        }
    }

    function set(scheme) {
        try {
            if (scheme === 'light' || scheme === 'dark') {
                window.localStorage.setItem(KEY, scheme);
            } else {
                window.localStorage.removeItem(KEY);
            }
        } catch (e) { /* storage unavailable: still apply for this page view */ }
        apply(scheme);
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('[data-bitstream-scheme]');
        if (btn) {
            e.preventDefault();
            set(btn.getAttribute('data-bitstream-scheme'));
        }
    });

    // Keep other open tabs / PWA windows in sync.
    window.addEventListener('storage', function (e) {
        if (e.key === KEY) {
            apply(read());
        }
    });

    // The admin can turn visitor choice off: then the head script is not printed and nothing is applied.
    if (!document.getElementById('bitstream-visitor-scheme')) {
        document.documentElement.classList.remove(PREFIX + 'light', PREFIX + 'dark');
        return;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { apply(read()); });
    } else {
        apply(read());
    }

    window.BitStream = window.BitStream || {};
    window.BitStream.setColorScheme = set;
})();
