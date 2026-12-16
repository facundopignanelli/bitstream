document.addEventListener('DOMContentLoaded', function () {
    // Check if this is a PWA share target launch
    const urlParams = new URLSearchParams(window.location.search);
    const isShareTarget = urlParams.has('url') || urlParams.has('shared_url') || urlParams.has('share_target') || urlParams.has('media_ids');

    if (isShareTarget && window.BitStream && typeof window.BitStream.notify === 'function') {
        window.BitStream.notify('Content shared to BitStream!', { type: 'success' });
    }

    // Initialize modules
    if (window.BitStream) {
        if (window.BitStream.Lightbox && typeof window.BitStream.Lightbox.init === 'function') {
            window.BitStream.Lightbox.init();
        }
        if (window.BitStream.Cropper && typeof window.BitStream.Cropper.init === 'function') {
            window.BitStream.Cropper.init();
        }
        if (window.BitStream.Composer && typeof window.BitStream.Composer.init === 'function') {
            window.BitStream.Composer.init();
        }
        if (window.BitStream.Timeline && typeof window.BitStream.Timeline.init === 'function') {
            window.BitStream.Timeline.init();
        }
        if (window.BitStream.Settings && typeof window.BitStream.Settings.init === 'function') {
            window.BitStream.Settings.init();
        }
    }
});

// UI helpers, shared through BitStream.UI (kept out of the global scope).
(function () {
    // Textarea auto-grow helper: resizes element cleanly without mutating parent container flex-basis
    function bsMobileAutoResize(el) {
        if (!el) return;

        // Contenteditable elements (.bitstream-composer-textarea, .bitstream-editor) expand naturally via CSS
        if (el.isContentEditable || el.classList.contains('bitstream-editor') || el.classList.contains('bitstream-composer-textarea')) {
            el.style.height = 'auto';
            return;
        }

        // For standard textareas, adjust height directly on the textarea element itself
        el.style.height = 'auto';
        const newHeight = Math.max(el.scrollHeight, 80);
        el.style.height = newHeight + 'px';
    }

    function updateQuickActionCounter(triggerName) {
        document.querySelectorAll('[data-composer-modal-trigger="' + triggerName + '"]').forEach(trigger => {
            const countBadge = trigger.querySelector('.bitstream-composer-pill-count');
            if (countBadge) {
                const currentCount = parseInt(countBadge.textContent.trim(), 10) || 0;
                const newCount = Math.max(0, currentCount - 1);
                countBadge.textContent = String(newCount);
                if (newCount === 0) {
                    trigger.hidden = true;
                }
            }
        });
    }

    // Namespace exports
    window.BitStream = window.BitStream || {};
    window.BitStream.UI = window.BitStream.UI || {};
    window.BitStream.UI.bsMobileAutoResize = bsMobileAutoResize;
    window.BitStream.UI.updateQuickActionCounter = updateQuickActionCounter;
})();
