/**
 * BitStream AJAX helper: one way to call admin-ajax.php.
 *
 * BitStream.ajax(action, fields) POSTs `fields` (a plain object or a FormData) with the
 * WordPress `action`, sends the login cookie, and resolves with the parsed JSON reply
 * ({ success, data }). Pass action null to keep the one already in a FormData.
 */
(function () {
    'use strict';

    window.BitStream = window.BitStream || {};

    window.BitStream.ajax = function (action, fields, options) {
        const opts = options || {};
        const url = opts.url || (window.bitstream_ajax && window.bitstream_ajax.ajax_url) || '/wp-admin/admin-ajax.php';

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

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            body: body,
            signal: opts.signal
        }).then(function (response) {
            return response.json();
        });
    };
})();
