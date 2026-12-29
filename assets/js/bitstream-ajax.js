/**
 * BitStream AJAX helper: one way to call admin-ajax.php.
 *
 * BitStream.ajax(action, fields, options) POSTs `fields` (a plain object or a FormData) with the
 * WordPress `action`, sends the login cookie, and resolves with the parsed JSON reply
 * ({ success, data }). Pass action null to keep the one already in a FormData.
 * options.signal aborts it; options.responseType 'text' resolves with the reply as text and
 * rejects when the server answers with an error status. options.keepalive lets the request finish
 * when the page is left.
 *
 * Expired nonces: WordPress nonces last 12–24 hours, so a page or the installed app left open
 * longer gets "-1" (HTTP 403) for everything. The helpers below fetch fresh nonces
 * (bitstream_refresh_nonces) and repeat the request once; stale copies of a nonce (e.g. one a
 * script kept in a variable, or a hidden field) are swapped for the fresh one on the way out.
 *
 * - BitStream.refreshNonces()       fetch fresh nonces into bitstream_ajax; resolves true on success.
 * - BitStream.freshenNonces(body)   replace stale nonces in a FormData (in place) and return it.
 * - BitStream.isNonceFailure(status, text)  true for WordPress's expired-nonce reply.
 */
(function () {
    'use strict';

    window.BitStream = window.BitStream || {};

    // Old nonce value → current value, for every refresh so far.
    const replacements = {};
    let refreshing = null;
    let lastRefresh = Date.now();

    function ajaxUrl(opts) {
        return (opts && opts.url) || (window.bitstream_ajax && window.bitstream_ajax.ajax_url) || '/wp-admin/admin-ajax.php';
    }

    window.BitStream.isNonceFailure = function (status, text) {
        return status === 403 && String(text || '').trim() === '-1';
    };

    window.BitStream.refreshNonces = function () {
        if (refreshing) return refreshing;
        const data = window.bitstream_ajax;
        if (!data || !data.is_logged_in) return Promise.resolve(false);

        const body = new FormData();
        body.append('action', 'bitstream_refresh_nonces');
        refreshing = fetch(ajaxUrl(), { method: 'POST', credentials: 'same-origin', body: body })
            .then(response => response.ok ? response.json() : null)
            .then(reply => {
                if (!reply || !reply.success || !reply.data) return false;
                Object.keys(reply.data).forEach(key => {
                    const oldValue = data[key];
                    const newValue = reply.data[key];
                    if (oldValue && oldValue !== newValue) {
                        replacements[oldValue] = newValue;
                        Object.keys(replacements).forEach(k => {
                            if (replacements[k] === oldValue) replacements[k] = newValue;
                        });
                        // Copies already in the page (the composer's data-submit-nonce, hidden fields).
                        document.querySelectorAll('[data-submit-nonce="' + oldValue + '"]').forEach(el => { el.dataset.submitNonce = newValue; });
                        document.querySelectorAll('input[type="hidden"][value="' + oldValue + '"]').forEach(el => { el.value = newValue; });
                    }
                    data[key] = newValue;
                });
                lastRefresh = Date.now();
                return true;
            })
            .catch(() => false)
            .finally(() => { refreshing = null; });
        return refreshing;
    };

    window.BitStream.freshenNonces = function (body) {
        if (!(body instanceof FormData)) return body;
        Array.from(body.entries()).forEach(([key, value]) => {
            if (typeof value === 'string' && replacements[value]) {
                body.set(key, replacements[value]);
            }
        });
        return body;
    };

    window.BitStream.ajax = function (action, fields, options) {
        const opts = options || {};
        const asText = opts.responseType === 'text';

        let body = fields;
        if (!(fields instanceof FormData)) {
            body = new FormData();
            Object.keys(fields || {}).forEach(function (key) {
                const value = fields[key];
                if (value !== undefined && value !== null) {
                    body.append(key, value);
                }
            });
        }
        if (action) {
            body.set('action', action);
        }

        const send = (retried) => fetch(ajaxUrl(opts), {
            method: 'POST',
            credentials: 'same-origin',
            body: window.BitStream.freshenNonces(body),
            signal: opts.signal,
            keepalive: !!opts.keepalive
        }).then(function (response) {
            return response.text().then(function (text) {
                if (!retried && window.BitStream.isNonceFailure(response.status, text)) {
                    return window.BitStream.refreshNonces().then(ok => ok ? send(true) : finish(response, text));
                }
                return finish(response, text);
            });
        });

        function finish(response, text) {
            if (asText) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return text;
            }
            return JSON.parse(text);
        }

        return send(false);
    };

    // Coming back to a page open for hours: get fresh nonces before the next click needs them,
    // so requests that cannot be repeated (the auto-save beacon, form posts) still go through.
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && Date.now() - lastRefresh > 6 * 60 * 60 * 1000) {
            window.BitStream.refreshNonces();
        }
    });
})();
