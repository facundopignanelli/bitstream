document.addEventListener('DOMContentLoaded', function () {
    // Check if this is a PWA share target launch
    const urlParams = new URLSearchParams(window.location.search);
    const isShareTarget = urlParams.has('url') || urlParams.has('shared_url') || urlParams.has('share_target') || urlParams.has('media_ids');

    if (isShareTarget) {
        window.BitStream.notify('Content shared to BitStream!', { type: 'success' });
    }

    // Initialize modules. The composer, cropper and settings scripts only load for people who can
    // use them (BitStream_Plugin::enqueue_role_scripts()), so they are optional here.
    ['Lightbox', 'Cropper', 'Composer', 'Timeline', 'Settings'].forEach(function (name) {
        if (window.BitStream[name] && typeof window.BitStream[name].init === 'function') {
            window.BitStream[name].init();
        }
    });
});

// UI helpers, shared through BitStream.UI (kept out of the global scope).
(function () {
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
    window.BitStream.UI.updateQuickActionCounter = updateQuickActionCounter;
})();
