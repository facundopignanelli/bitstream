document.addEventListener('DOMContentLoaded', function () {
    // Check if this is a PWA share target launch
    const urlParams = new URLSearchParams(window.location.search);
    const isShareTarget = urlParams.has('url') || urlParams.has('shared_url') || urlParams.has('share_target') || urlParams.has('media_ids');

    if (isShareTarget) {
        console.log('BitStream: PWA Share target detected');

        const notification = document.createElement('div');
        notification.style.cssText = `
            position: fixed;
            top: 20px;
            right: 20px;
            background: var(--bitstream-accent, #2c6e49);
            color: var(--bitstream-accent-contrast, #fff);
            padding: 12px 20px;
            border-radius: 8px;
            box-shadow: 0 4px 12px color-mix(in srgb, var(--bitstream-accent, #2c6e49) 30%, transparent);
            z-index: 100002;
            font-size: 14px;
            opacity: 0;
            transform: translateY(-20px);
            transition: all 0.3s ease;
        `;
        notification.textContent = 'Content shared to BitStream!';
        document.body.appendChild(notification);

        setTimeout(() => {
            notification.style.opacity = '1';
            notification.style.transform = 'translateY(0)';
        }, 100);

        setTimeout(() => {
            notification.style.opacity = '0';
            notification.style.transform = 'translateY(-20px)';
            setTimeout(() => notification.remove(), 300);
        }, 3000);
    }

    // Initialize modules
    if (window.BitStream) {
        if (window.BitStream.Lightbox && typeof window.BitStream.Lightbox.init === 'function') {
            window.BitStream.Lightbox.init();
        }
        if (window.BitStream.Cropper && typeof window.BitStream.Cropper.init === 'function') {
            window.BitStream.Cropper.init();
        }
        if (window.BitStream.Uploader && typeof window.BitStream.Uploader.init === 'function') {
            window.BitStream.Uploader.init();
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
        const span = trigger.querySelector('span:not(.bitstream-composer-pill-count)');
        if (span) {
            const match = span.textContent.match(/\((\d+)\)/);
            if (match) {
                const currentCount = parseInt(match[1], 10);
                const newCount = Math.max(0, currentCount - 1);
                span.textContent = span.textContent.replace(/\(\d+\)/, '(' + newCount + ')');
                if (newCount === 0 && trigger.classList.contains('bitstream-composer-pill-btn')) {
                    trigger.hidden = true;
                }
            }
        }
    });
}

// Namespace exports under window.BitStream.UI with backwards-compatibility aliases
window.BitStream = window.BitStream || {};
window.BitStream.UI = window.BitStream.UI || {};
window.BitStream.UI.bsMobileAutoResize = bsMobileAutoResize;
window.BitStream.UI.updateQuickActionCounter = updateQuickActionCounter;

window.bsMobileAutoResize = bsMobileAutoResize;
window.updateQuickActionCounter = updateQuickActionCounter;
