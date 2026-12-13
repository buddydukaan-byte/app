<?php

require_once __DIR__ . '/../src/ShopPushNotifications.php';

$environmentNames = ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY', 'VAPID_SUBJECT'];
$originalEnvironment = [];
$originalPhpEnvironment = [];
$originalServerEnvironment = [];
foreach ($environmentNames as $name) {
    $originalEnvironment[$name] = getenv($name);
    $originalPhpEnvironment[$name] = $_ENV[$name] ?? null;
    $originalServerEnvironment[$name] = $_SERVER[$name] ?? null;
    unset($_ENV[$name], $_SERVER[$name]);
    putenv($name);
}
$_ENV['VAPID_PUBLIC_KEY'] = str_repeat('A', 87);
$_ENV['VAPID_PRIVATE_KEY'] = str_repeat('A', 43);
$_ENV['VAPID_SUBJECT'] = 'mailto:push-test@example.com';
if (!ShopPushNotifications::configurationStatus()['configured']) {
    throw new RuntimeException('Expected valid VAPID settings in the PHP environment.');
}

unset($_ENV['VAPID_PUBLIC_KEY'], $_ENV['VAPID_PRIVATE_KEY'], $_ENV['VAPID_SUBJECT']);
putenv('VAPID_PUBLIC_KEY=' . str_repeat('B', 87));
putenv('VAPID_PRIVATE_KEY=' . str_repeat('B', 43));
putenv('VAPID_SUBJECT=mailto:push-test@example.com');
if (!ShopPushNotifications::configurationStatus()['configured']) {
    throw new RuntimeException('Expected valid VAPID settings from the process environment.');
}

putenv('VAPID_PRIVATE_KEY');
$configurationStatus = ShopPushNotifications::configurationStatus();
if ($configurationStatus['configured']
    || !in_array('VAPID_PRIVATE_KEY is not available to PHP.', $configurationStatus['issues'], true)) {
    throw new RuntimeException('Expected the missing VAPID private key to be identified without revealing its value.');
}

foreach ($environmentNames as $name) {
    unset($_ENV[$name], $_SERVER[$name]);
    if ($originalPhpEnvironment[$name] !== null) {
        $_ENV[$name] = $originalPhpEnvironment[$name];
    }
    if ($originalServerEnvironment[$name] !== null) {
        $_SERVER[$name] = $originalServerEnvironment[$name];
    }
    if ($originalEnvironment[$name] === false) {
        putenv($name);
    } else {
        putenv($name . '=' . $originalEnvironment[$name]);
    }
}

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
