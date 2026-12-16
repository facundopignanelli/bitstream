(function () {
    /**
     * Push notifications: the subscribe buttons and widgets (permission, service worker
     * subscription, saving it on the server).
     *
     * Part of the timeline (assets/js/bitstream-timeline.js): run once by that script with the
     * shared context `ctx` (the helpers the parts share); the functions it puts on `ctx` are
     * called from there.
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.TimelineParts = window.BitStream.TimelineParts || {};
    window.BitStream.TimelineParts.push = function (ctx) {
        function initPushNotifications() {
            const subscribeButtons = document.querySelectorAll('.bitstream-push-subscribe-btn');
            const widgetContainers = document.querySelectorAll('.bitstream-push-widget-container');
            const unsupportedDiv = document.getElementById('bitstream-push-device-unsupported');

            if (subscribeButtons.length > 0) {
                if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                    if (unsupportedDiv) unsupportedDiv.style.display = 'block';
                    subscribeButtons.forEach(btn => { btn.style.display = 'none'; });
                    widgetContainers.forEach(container => { container.style.display = 'none'; });
                } else {
                    widgetContainers.forEach(container => { container.style.display = 'block'; });

                    if (Notification.permission === 'denied') {
                        subscribeButtons.forEach(btn => {
                            updateSubscriptionButton(btn, false, true);
                            btn.disabled = false;
                        });
                    }

                    const swScope = bitstream_ajax.sw_scope || '/bitstream/';
                    let getRegistrationPromise;
                    if (navigator.serviceWorker.controller) {
                        getRegistrationPromise = navigator.serviceWorker.getRegistration();
                    } else {
                        getRegistrationPromise = navigator.serviceWorker.getRegistration(swScope);
                    }

                    getRegistrationPromise.then(function (registration) {
                        if (!registration && bitstream_ajax.sw_url) {
                            // Same script URL as the head registration: a different URL would
                            // install a second worker that replaces the active one mid-navigation.
                            return navigator.serviceWorker.register(bitstream_ajax.sw_url, {
                                scope: swScope,
                                updateViaCache: 'none'
                            }).then(function (newReg) {
                                return newReg;
                            }).catch(function (err) {
                                return null;
                            });
                        }
                        return registration;
                    }).then(function (registration) {
                        if (!registration) {
                            subscribeButtons.forEach(btn => {
                                btn.disabled = false;
                                if (btn.classList.contains('bitstream-filter-link')) {
                                    const span = btn.querySelector('span');
                                    if (span) span.textContent = 'SW Active Check Failed';
                                } else {
                                    btn.textContent = 'Service Worker inactive. Visit homepage feed once.';
                                    setSubscribeButtonStyle(btn, 'button-secondary');
                                }
                            });
                            return;
                        }

                        registration.pushManager.getSubscription().then(function (subscription) {
                            let isSubscribed = !(subscription === null);
                            subscribeButtons.forEach(btn => {
                                updateSubscriptionButton(btn, isSubscribed);
                                btn.disabled = false;
                            });

                            subscribeButtons.forEach(btn => {
                                btn.addEventListener('click', function (e) {
                                    if (btn.tagName.toLowerCase() === 'a') {
                                        e.preventDefault();
                                    }

                                    subscribeButtons.forEach(b => { b.disabled = true; });

                                    if (isSubscribed) {
                                        subscription.unsubscribe().then(function (successful) {
                                            if (successful) {
                                                sendSubscriptionToServer(subscription, 'unsubscribe', function (res) {
                                                    if (res.success) {
                                                        isSubscribed = false;
                                                        subscribeButtons.forEach(b => {
                                                            updateSubscriptionButton(b, false);
                                                            b.disabled = false;
                                                        });
                                                    } else {
                                                        window.BitStream.notify('Failed to remove subscription from server.', { type: 'error' });
                                                        subscribeButtons.forEach(b => { b.disabled = false; });
                                                    }
                                                });
                                            } else {
                                                window.BitStream.notify('Failed to unsubscribe from device.', { type: 'error' });
                                                subscribeButtons.forEach(b => { b.disabled = false; });
                                            }
                                        }).catch(function (err) {
                                            console.error('Error unsubscribing:', err);
                                            subscribeButtons.forEach(b => { b.disabled = false; });
                                        });
                                    } else {
                                        if (Notification.permission === 'denied') {
                                            subscribeButtons.forEach(b => {
                                                updateSubscriptionButton(b, false, true);
                                                b.disabled = false;
                                            });
                                            return;
                                        }

                                        const doSubscribe = function () {
                                            const vapidKeyB64 = btn.getAttribute('data-vapid-public');
                                            if (!vapidKeyB64) {
                                                window.BitStream.notify('VAPID public key not configured.', { type: 'error' });
                                                subscribeButtons.forEach(b => { b.disabled = false; });
                                                return;
                                            }

                                            try {
                                                const applicationServerKey = urlBase64ToUint8Array(vapidKeyB64);
                                                registration.pushManager.subscribe({
                                                    userVisibleOnly: true,
                                                    applicationServerKey: applicationServerKey
                                                }).then(function (newSubscription) {
                                                    sendSubscriptionToServer(newSubscription, 'subscribe', function (res) {
                                                        if (res.success) {
                                                            isSubscribed = true;
                                                            subscription = newSubscription;
                                                            subscribeButtons.forEach(b => {
                                                                updateSubscriptionButton(b, true);
                                                                b.disabled = false;
                                                            });
                                                        } else {
                                                            window.BitStream.notify('Subscription registration failed on server.', { type: 'error' });
                                                            newSubscription.unsubscribe();
                                                            subscribeButtons.forEach(b => { b.disabled = false; });
                                                        }
                                                    });
                                                }).catch(function (err) {
                                                    console.error('Failed to subscribe:', err);
                                                    if (err.name === 'NotAllowedError') {
                                                        subscribeButtons.forEach(b => {
                                                            updateSubscriptionButton(b, false, true);
                                                            b.disabled = false;
                                                        });
                                                    } else {
                                                        window.BitStream.notify('Subscription failed: ' + err.message, { type: 'error' });
                                                        subscribeButtons.forEach(b => { b.disabled = false; });
                                                    }
                                                });
                                            } catch (e) {
                                                console.error('VAPID key parsing error:', e);
                                                subscribeButtons.forEach(b => { b.disabled = false; });
                                            }
                                        };

                                        if (Notification.permission === 'granted') {
                                            doSubscribe();
                                        } else {
                                            Notification.requestPermission().then(function (result) {
                                                if (result === 'granted') {
                                                    doSubscribe();
                                                } else {
                                                    subscribeButtons.forEach(b => {
                                                        updateSubscriptionButton(b, false, result === 'denied');
                                                        b.disabled = false;
                                                    });
                                                }
                                            });
                                        }
                                    }
                                });
                            });
                        }).catch(function (err) {
                            console.error('Error getting subscription:', err);
                        });
                    });
                }
            }
        }

        // The Settings button's look: button-primary, button-secondary or button-danger.
        function setSubscribeButtonStyle(btn, style) {
            btn.classList.remove('button-primary', 'button-secondary', 'button-danger');
            btn.classList.add(style);
        }

        function updateSubscriptionButton(btn, isSubscribed, isBlocked) {
            const span = btn.querySelector('span');
            let icon = ctx.bsFindIcon(btn);

            if (isBlocked) {
                if (btn.classList.contains('bitstream-filter-link')) {
                    if (span) span.textContent = 'Notifications Blocked';
                    if (icon) icon = ctx.bsSetIcon(icon, 'fa-solid fa-bell-slash');
                    btn.title = 'Notifications are blocked. Go to your browser\'s site settings to re-enable them.';
                } else {
                    btn.textContent = 'Notifications Blocked — Enable in Browser Settings';
                    setSubscribeButtonStyle(btn, 'button-secondary');
                    btn.title = 'Tap to learn how to re-enable notifications for this site in your browser settings.';
                }
                return;
            }

            if (btn.classList.contains('bitstream-filter-link')) {
                if (span) span.textContent = isSubscribed ? 'Mute Notifications' : 'Get Notifications';
                if (icon) icon = ctx.bsSetIcon(icon, isSubscribed ? 'fa-solid fa-bell-slash' : 'fa-solid fa-bell');
                btn.title = '';
            } else {
                if (isSubscribed) {
                    btn.textContent = 'Unsubscribe this Device';
                    setSubscribeButtonStyle(btn, 'button-danger');
                } else {
                    btn.textContent = 'Subscribe this Device';
                    setSubscribeButtonStyle(btn, 'button-primary');
                }
                btn.title = '';
            }
        }

        function sendSubscriptionToServer(subscription, action, callback) {
            const payload = subscription.toJSON();
            payload.action = action;

            fetch(bitstream_ajax.ajax_url + '?action=bitstream_save_push_subscription', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
                .then(response => response.json())
                .then(data => callback(data))
                .catch(error => {
                    console.error('Error saving subscription:', error);
                    callback({ success: false });
                });
        }

        function urlBase64ToUint8Array(base64String) {
            const padding = '='.repeat((4 - base64String.length % 4) % 4);
            const base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
            const rawData = window.atob(base64);
            const outputArray = new Uint8Array(rawData.length);
            for (let i = 0; i < rawData.length; ++i) {
                outputArray[i] = rawData.charCodeAt(i);
            }
            return outputArray;
        }

        Object.assign(ctx, { initPushNotifications });
    };
})();
