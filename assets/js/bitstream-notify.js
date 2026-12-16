/**
 * BitStream messages: one way to tell the user something.
 *
 * - BitStream.notify(message, { type, duration, action })  toast at the bottom of the screen;
 *   type is 'info' (default), 'success' or 'error'; action is { label, onClick }.
 * - BitStream.undoable(message, onCommit, onUndo, delay)       "message [Undo]" toast: runs onCommit
 *   after `delay` ms (default 5000) unless Undo is pressed, which runs onUndo instead.
 * - BitStream.confirm({ kind, title, confirmLabel, message, onConfirm, onSaveDraft })
 *   confirmation dialog built with the modal design system.
 * - BitStream.setStatus(element, message, isError)           inline status line in a form.
 */
(function () {
    'use strict';

    window.BitStream = window.BitStream || {};

    let current = null;

    function closeToast(toast) {
        if (!toast || !toast.parentNode) return;
        clearTimeout(toast._bitstreamTimer);
        toast.classList.remove('is-visible');
        setTimeout(function () {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 250);
        if (current === toast) current = null;
    }

    window.BitStream.notify = function (message, options) {
        const opts = options || {};
        const type = ['success', 'error'].indexOf(opts.type) !== -1 ? opts.type : 'info';
        if (current) closeToast(current);

        const toast = document.createElement('div');
        toast.className = 'bitstream-toast is-' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

        const text = document.createElement('span');
        text.className = 'bitstream-toast-message';
        text.textContent = String(message || '');
        toast.appendChild(text);

        if (opts.action && opts.action.label) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'bitstream-toast-action';
            btn.textContent = opts.action.label;
            btn.addEventListener('click', function () {
                closeToast(toast);
                if (typeof opts.action.onClick === 'function') opts.action.onClick();
            });
            toast.appendChild(btn);
        }

        document.body.appendChild(toast);
        current = toast;
        requestAnimationFrame(function () {
            toast.classList.add('is-visible');
        });

        const duration = typeof opts.duration === 'number' ? opts.duration : (type === 'error' ? 6000 : 3000);
        toast._bitstreamTimer = setTimeout(function () {
            closeToast(toast);
            if (typeof opts.onTimeout === 'function') opts.onTimeout();
        }, duration);

        return { close: function () { closeToast(toast); } };
    };

    window.BitStream.undoable = function (message, onCommit, onUndo, delay) {
        let settled = false;
        const settle = function (fn) {
            if (settled) return;
            settled = true;
            if (typeof fn === 'function') fn();
        };
        const toast = window.BitStream.notify(message, {
            duration: typeof delay === 'number' ? delay : 5000,
            action: { label: 'Undo', onClick: function () { settle(onUndo); } },
            onTimeout: function () { settle(onCommit); }
        });
        return {
            // Commit now (e.g. when another delete starts) or cancel.
            commit: function () { toast.close(); settle(onCommit); },
            undo: function () { toast.close(); settle(onUndo); }
        };
    };

    // One dialog per kind, built on first use.
    window.BitStream.confirm = function (options) {
        const opts = options || {};
        const kind = opts.kind || 'delete';
        const name = kind + '-confirm';
        let confirmModal = document.querySelector('.bitstream-composer-modal-' + name);
        const close = function () {
            confirmModal.hidden = true;
            document.body.style.overflow = '';
        };

        if (!confirmModal) {
            confirmModal = document.createElement('div');
            confirmModal.className = 'bitstream-composer-modal bitstream-composer-modal-' + name;
            confirmModal.hidden = true;
            confirmModal.innerHTML = `
                <div class="bitstream-composer-modal-backdrop" data-composer-modal-close="${name}"></div>
                <div class="bitstream-composer-modal-dialog" role="dialog" aria-modal="true">
                    <header class="bitstream-composer-modal-header">
                        <h3></h3>
                        <button type="button" class="bitstream-composer-modal-close" data-composer-modal-close="${name}" aria-label="Close">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                        </button>
                    </header>
                    <div class="bitstream-composer-modal-body">
                        <p class="bitstream-${name}-message" style="margin: 0; font-size: 0.95rem; color: var(--bitstream-text-secondary, #4a5568); line-height: 1.5;"></p>
                    </div>
                    <footer class="bitstream-composer-modal-footer">
                        <button type="button" class="bitstream-composer-modal-cancel" data-composer-modal-close="${name}">Cancel</button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-composer-${name}-btn is-${kind}"></button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-composer-save-draft-action" style="display:none; background: var(--bitstream-text-muted, #64748b); box-shadow:none;">Save Draft</button>
                    </footer>
                </div>
            `;
            document.body.appendChild(confirmModal);

            confirmModal.querySelectorAll('[data-composer-modal-close="' + name + '"]').forEach(function (el) {
                el.addEventListener('click', close);
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !confirmModal.hidden) {
                    close();
                }
            });
        }

        const title = opts.title || 'Are you sure?';
        confirmModal.querySelector('h3').textContent = title;
        confirmModal.querySelector('.bitstream-composer-modal-dialog').setAttribute('aria-label', title);
        confirmModal.querySelector('.bitstream-' + name + '-message').textContent = opts.message || '';

        // Replace the buttons so handlers from an earlier call do not run again.
        const rebind = function (selector, handler) {
            const oldBtn = confirmModal.querySelector(selector);
            const btn = oldBtn.cloneNode(true);
            oldBtn.parentNode.replaceChild(btn, oldBtn);
            btn.addEventListener('click', function () {
                close();
                if (typeof handler === 'function') handler();
            });
            return btn;
        };
        rebind('.bitstream-composer-' + name + '-btn', opts.onConfirm).textContent = opts.confirmLabel || 'Confirm';
        if (opts.onSaveDraft) {
            rebind('.bitstream-composer-save-draft-action', opts.onSaveDraft).style.display = 'inline-block';
        } else {
            confirmModal.querySelector('.bitstream-composer-save-draft-action').style.display = 'none';
        }

        confirmModal.hidden = false;
        document.body.style.overflow = 'hidden';
    };

    window.BitStream.setStatus = function (element, message, isError) {
        if (!element) return;
        element.textContent = message || '';
        element.classList.toggle('is-error', !!isError);
        element.style.color = isError ? 'var(--bitstream-danger-strong, #c81e1e)' : 'var(--bitstream-accent, #2c6e49)';
    };
})();
