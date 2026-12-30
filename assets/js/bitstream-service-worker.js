/**
 * BitStream's service worker (sw.js: offline use, shares from other apps, push notifications).
 *
 * - BitStream.serviceWorker()                             registers it once per page; resolves with the
 *   registration, or null when this browser or address cannot have one. Runs by itself after load.
 * - BitStream.savePushSubscription(subscription, action)  'subscribe' or 'unsubscribe' on the server;
 *   resolves with its answer.
 *
 * It controls the feed page and everything below it, so its scope changes when the feed moves.
 */
(function () {
    'use strict';

    window.BitStream = window.BitStream || {};

    let registering = null;

    // Workers of the theme or other plugins are left alone.
    function isOurs(registration) {
        const worker = registration.active || registration.waiting || registration.installing;
        return !!worker && worker.scriptURL.indexOf('bitstream_sw=') !== -1;
    }

    function whenActive(registration) {
        if (registration.active) return Promise.resolve();
        const worker = registration.installing || registration.waiting;
        if (!worker) return Promise.reject(new Error('no worker'));
        return new Promise(function (resolve, reject) {
            worker.addEventListener('statechange', function () {
                if (worker.state === 'activated') resolve();
                if (worker.state === 'redundant') reject(new Error('worker replaced'));
            });
        });
    }

    window.BitStream.savePushSubscription = function (subscription, action) {
        return fetch(bitstream_ajax.ajax_url + '?action=bitstream_save_push_subscription', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign(subscription.toJSON(), { action: action }))
        }).then(function (response) { return response.json(); });
    };

    // Removes a worker made for a former address of the feed. Its push subscription goes with it, so
    // this device is subscribed on the new worker first. If that fails the old worker stays (it still
    // shows notifications) and the next page tries again.
    function retire(old, registration) {
        const canPush = old.pushManager && 'Notification' in window && Notification.permission === 'granted';
        return (canPush ? old.pushManager.getSubscription() : Promise.resolve(null)).then(function (subscription) {
            if (!subscription) return null;
            return whenActive(registration)
                .then(function () { return registration.pushManager.getSubscription(); })
                .then(function (current) {
                    return current || registration.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: subscription.options.applicationServerKey
                    });
                })
                .then(function (current) { return window.BitStream.savePushSubscription(current, 'subscribe'); })
                .then(function (saved) {
                    if (!saved.success) throw new Error('subscription not saved');
                    return window.BitStream.savePushSubscription(subscription, 'unsubscribe');
                });
        }).then(function () {
            return old.unregister();
        }).catch(function (error) {
            console.warn('BitStream SW: the previous worker stays for now:', error);
        });
    }

    function register() {
        // One script address everywhere: another one for the same scope would install a second worker
        // that replaces the active one, aborting the page's navigations.
        const url = new URL(bitstream_ajax.sw_url, window.location.href);
        if (!window.isSecureContext) {
            console.warn('BitStream SW skipped: service workers require HTTPS (or localhost).');
            return Promise.resolve(null);
        }
        if (url.origin !== window.location.origin) {
            console.warn('BitStream SW skipped: the site address (' + url.origin + ') is not the address of this page.');
            return Promise.resolve(null);
        }

        return navigator.serviceWorker.getRegistrations().then(function (registrations) {
            // A scope holds one worker: never take the place of another plugin's.
            const scope = bitstream_ajax.sw_scopes.find(function (path) {
                const href = new URL(path, window.location.origin).href;
                return !registrations.some(function (other) { return other.scope === href && !isOurs(other); });
            });
            if (!scope) return null;

            return navigator.serviceWorker.register(url.pathname + url.search, { scope: scope, updateViaCache: 'none' }).then(function (registration) {
                registration.update().catch(function () {});
                return Promise.all(registrations.filter(function (other) {
                    return isOurs(other) && other.scope !== registration.scope;
                }).map(function (old) { return retire(old, registration); })).then(function () { return registration; });
            });
        }).catch(function (error) {
            console.warn('BitStream SW registration failed:', error);
            return null;
        });
    }

    window.BitStream.serviceWorker = function () {
        if (!registering) {
            registering = 'serviceWorker' in navigator && window.bitstream_ajax && bitstream_ajax.sw_url ? register() : Promise.resolve(null);
        }
        return registering;
    };

    // After the page has loaded, to leave it the connection.
    if (document.readyState === 'complete') {
        window.BitStream.serviceWorker();
    } else {
        window.addEventListener('load', function () { window.BitStream.serviceWorker(); });
    }
})();
