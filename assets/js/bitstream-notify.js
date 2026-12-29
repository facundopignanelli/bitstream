/**
 * BitStream messages: one way to tell the user something.
 *
 * - BitStream.notify(message, { type, duration, action })  toast at the bottom of the screen;
 *   type is 'info' (default), 'success' or 'error'; action is { label, onClick }.
 * - BitStream.undoable(message, onCommit, onUndo, delay)       "message [Undo]" toast: runs onCommit
 *   after `delay` ms (default 5000) unless Undo is pressed, which runs onUndo instead. Another
 *   message, or leaving the page, runs it at once.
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
        if (current) {
            const replaced = current;
            closeToast(replaced);
            if (replaced._bitstreamReplaced) replaced._bitstreamReplaced();
        }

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

        // Replaced by the next message: its time is up now.
        toast._bitstreamReplaced = typeof opts.onTimeout === 'function' ? opts.onTimeout : null;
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
            window.removeEventListener('pagehide', commitNow);
            if (typeof fn === 'function') fn();
        };
        const commitNow = function () { toast.close(); settle(onCommit); };
        window.addEventListener('pagehide', commitNow);
        const toast = window.BitStream.notify(message, {
            duration: typeof delay === 'number' ? delay : 5000,
            action: { label: 'Undo', onClick: function () { settle(onUndo); } },
            onTimeout: function () { settle(onCommit); }
        });
        return {
            // Commit now (e.g. when another delete starts) or cancel.
            commit: commitNow,
            undo: function () { toast.close(); settle(onUndo); }
        };
    };

    // One dialog per kind, built on first use.
    window.BitStream.confirm = function (options) {
        const opts = options || {};
        const kind = opts.kind || 'delete';
        const name = kind + '-confirm';
        let confirmModal = document.querySelector('.bitstream-composer-modal-' + name);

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
                        <p class="bitstream-${name}-message bitstream-confirm-message"></p>
                    </div>
                    <footer class="bitstream-composer-modal-footer">
                        <button type="button" class="bitstream-composer-modal-cancel" data-composer-modal-close="${name}">Cancel</button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-composer-${name}-btn is-${kind}"></button>
                        <button type="button" class="bitstream-composer-modal-confirm bitstream-composer-save-draft-action bitstream-confirm-save-draft" hidden>Save Draft</button>
                    </footer>
                </div>
            `;
            document.body.appendChild(confirmModal);
        }
        const dialog = window.BitStream.modal(confirmModal);
        const close = dialog.close;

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
            rebind('.bitstream-composer-save-draft-action', opts.onSaveDraft).hidden = false;
        } else {
            confirmModal.querySelector('.bitstream-composer-save-draft-action').hidden = true;
        }

        dialog.open();
    };

    window.BitStream.setStatus = function (element, message, isError) {
        if (!element) return;
        element.textContent = message || '';
        // Coloured by the .is-error / .is-success rules of each status element; an empty
        // message clears both (boxed statuses such as .bitstream-modal-status then hide).
        element.classList.toggle('is-error', !!message && !!isError);
        element.classList.toggle('is-success', !!message && !isError);
    };
})();
