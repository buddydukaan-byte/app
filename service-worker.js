const ALERT_PREFERENCES_DB = 'buddydukaan-notification-preferences';
const ALERT_PREFERENCES_STORE = 'shop-alert-modes';
const ALERT_MODES = ['sound-vibrate', 'sound', 'vibrate', 'silent'];

function openAlertPreferences() {
    return new Promise(function (resolve, reject) {
        const request = indexedDB.open(ALERT_PREFERENCES_DB, 1);
        request.onupgradeneeded = function () {
            if (!request.result.objectStoreNames.contains(ALERT_PREFERENCES_STORE)) {
                request.result.createObjectStore(ALERT_PREFERENCES_STORE);
            }
        };
        request.onsuccess = function () {
            resolve(request.result);
        };
        request.onerror = function () {
            reject(request.error || new Error('Order alert preferences could not be opened.'));
        };
    });
}

function saveAlertMode(shopId, mode) {
    return openAlertPreferences().then(function (database) {
        return new Promise(function (resolve, reject) {
            const transaction = database.transaction(ALERT_PREFERENCES_STORE, 'readwrite');
            transaction.objectStore(ALERT_PREFERENCES_STORE).put(mode, String(shopId));
            transaction.oncomplete = function () {
                database.close();
                resolve();
            };
            transaction.onerror = function () {
                database.close();
                reject(transaction.error || new Error('Order alert preference could not be saved.'));
            };
            transaction.onabort = function () {
                database.close();
                reject(transaction.error || new Error('Order alert preference update was cancelled.'));
            };
        });
    });
}

function getAlertMode(shopId) {
    return openAlertPreferences().then(function (database) {
        return new Promise(function (resolve, reject) {
            const transaction = database.transaction(ALERT_PREFERENCES_STORE, 'readonly');
            const request = transaction.objectStore(ALERT_PREFERENCES_STORE).get(String(shopId));
            let mode = 'sound-vibrate';
            request.onsuccess = function () {
                if (ALERT_MODES.includes(request.result)) mode = request.result;
            };
            transaction.oncomplete = function () {
                database.close();
                resolve(mode);
            };
            transaction.onerror = function () {
                database.close();
                reject(transaction.error || new Error('Order alert preference could not be read.'));
            };
            transaction.onabort = function () {
                database.close();
                reject(transaction.error || new Error('Order alert preference read was cancelled.'));
            };
        });
    });
}

self.addEventListener('message', function (event) {
    const data = event.data;
    if (!data || data.type !== 'set-order-alert-mode') return;

    const shopId = Number(data.shopId);
    if (!Number.isInteger(shopId) || shopId < 1 || !ALERT_MODES.includes(data.mode)) return;

    event.waitUntil(saveAlertMode(shopId, data.mode).catch(function (error) {
        console.error('Could not save the shop order alert preference:', error);
    }));
});

self.addEventListener('push', function (event) {
    let payload = {};
    if (event.data) {
        try {
            const parsedPayload = event.data.json();
            payload = parsedPayload && typeof parsedPayload === 'object' ? parsedPayload : {};
        } catch (error) {
            payload = { body: event.data.text() };
        }
    }

    const shopId = Number(payload.shop_id);
    const modePromise = Number.isInteger(shopId) && shopId > 0
        ? getAlertMode(shopId)
        : Promise.resolve('sound-vibrate');
    event.waitUntil(modePromise.catch(function (error) {
        console.error('Could not load the shop order alert preference:', error);
        return 'sound-vibrate';
    }).then(function (mode) {
        const options = {
            body: payload.body || 'A new order is waiting for your store.',
            tag: payload.tag || 'shop-order',
            icon: '/images/buddydukaan-push-icon.svg',
            badge: '/images/buddydukaan-push-icon.svg',
            data: { url: payload.url || '/dukaan/get_orders.php' },
            requireInteraction: true,
        };
        if (mode === 'sound-vibrate') {
            options.vibrate = [250, 100, 250];
        } else if (mode === 'vibrate') {
            options.silent = true;
            options.vibrate = [250, 100, 250];
        } else if (mode === 'silent') {
            options.silent = true;
        }

        return self.registration.showNotification(payload.title || 'New customer order', options);
    }));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    const target = new URL(event.notification.data.url || '/dukaan/get_orders.php', self.location.origin);
    if (target.origin !== self.location.origin) {
        return;
    }

    event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (windows) {
        for (const client of windows) {
            if (new URL(client.url).origin === self.location.origin) {
                if ('navigate' in client) {
                    return client.navigate(target.href).then(function (navigatedClient) {
                        return (navigatedClient || client).focus();
                    });
                }
                return client.focus();
            }
        }
        return clients.openWindow(target.href);
    }));
});
