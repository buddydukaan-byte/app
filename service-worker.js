self.addEventListener('push', function (event) {
    let payload = {};
    if (event.data) {
        try {
            payload = event.data.json();
        } catch (error) {
            payload = { body: event.data.text() };
        }
    }

    event.waitUntil(self.registration.showNotification(payload.title || 'New customer order', {
        body: payload.body || 'A new order is waiting for your store.',
        tag: payload.tag || 'shop-order',
        icon: '/images/buddydukaan-push-icon.svg',
        badge: '/images/buddydukaan-push-icon.svg',
        data: { url: payload.url || '/dukaan/get_orders.php' },
        requireInteraction: true,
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
