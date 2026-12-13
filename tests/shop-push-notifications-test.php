<?php

require_once __DIR__ . '/../src/ShopPushNotifications.php';

Minishlink\WebPush\VAPID::validate([
    'subject' => 'mailto:push-test@example.com',
    'publicKey' => str_repeat('A', 87),
    'privateKey' => str_repeat('A', 43),
]);

$supportedEndpoints = [
    'https://fcm.googleapis.com/fcm/send/subscription-token',
    'https://updates.push.services.mozilla.com/wpush/v2/subscription-token',
    'https://web.push.apple.com/subscription-token',
    'https://example.notify.windows.com/wpush/v1/subscription-token',
];
foreach ($supportedEndpoints as $endpoint) {
    if (!ShopPushNotifications::supportsEndpoint($endpoint)) {
        throw new RuntimeException('Expected supported push endpoint: ' . $endpoint);
    }
}

$rejectedEndpoints = [
    'http://fcm.googleapis.com/fcm/send/subscription-token',
    'https://127.0.0.1/subscription-token',
    'https://fcm.googleapis.com.attacker.example/subscription-token',
    'https://user@fcm.googleapis.com/subscription-token',
    'https://fcm.googleapis.com:8443/subscription-token',
];
foreach ($rejectedEndpoints as $endpoint) {
    if (ShopPushNotifications::supportsEndpoint($endpoint)) {
        throw new RuntimeException('Unexpectedly accepted push endpoint: ' . $endpoint);
    }
}

echo "Shop push endpoint checks passed.\n";
