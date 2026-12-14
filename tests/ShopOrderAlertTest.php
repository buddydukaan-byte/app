<?php

$ordersPage = file_get_contents(__DIR__ . '/../dukaan/get_orders.php');
$historyPage = file_get_contents(__DIR__ . '/../dukaan/orders_history.php');
$pushScript = file_get_contents(__DIR__ . '/../dukaan/shop-push-notifications.js');
$serviceWorker = file_get_contents(__DIR__ . '/../service-worker.js');
$pushSender = file_get_contents(__DIR__ . '/../src/ShopPushNotifications.php');
if ($ordersPage === false || $historyPage === false || $pushScript === false || $serviceWorker === false || $pushSender === false) {
    throw new RuntimeException('Shop order alert sources could not be read.');
}

foreach ([
    'history-notification-button',
    'history-notification-mode-options',
    'name="history-order-alert-mode"',
    'value="sound-vibrate"',
    'value="sound"',
    'value="vibrate"',
    'value="silent"',
    "let alertMode = 'sound-vibrate';",
    'navigator.vibrate([250, 100, 250])',
    'buddydukaan:order-alert-mode-change',
    'max-height: min(70vh, 520px)',
    'position: fixed',
    'max-height: calc(100dvh - 86px',
    'button:not(.notification-button), .button',
    '.notification-button { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px;',
    '.notification-mode-option input { width: auto; min-height: 0; margin: 0; padding: 0; border: 0; border-radius: 0;',
] as $requiredFragment) {
    if (!str_contains($historyPage, $requiredFragment)) {
        throw new RuntimeException('Order history alert mode fragment is missing: ' . $requiredFragment);
    }
}

foreach ([
    'value="sound-vibrate"',
    'value="sound"',
    'value="vibrate"',
    'value="silent"',
    "let alertMode = 'sound-vibrate';",
    'navigator.vibrate([250, 100, 250])',
    'buddydukaan:order-alert-mode-change',
    'max-height: min(70vh, 520px)',
    'position: fixed',
    'max-height: calc(100dvh - 86px',
] as $requiredFragment) {
    if (!str_contains($ordersPage, $requiredFragment)) {
        throw new RuntimeException('Order alert mode fragment is missing: ' . $requiredFragment);
    }
}

foreach ([
    "data.type !== 'set-order-alert-mode'",
    "mode === 'sound-vibrate'",
    "mode === 'vibrate'",
    "mode === 'silent'",
    'options.vibrate = [250, 100, 250]',
] as $requiredFragment) {
    if (!str_contains($serviceWorker, $requiredFragment)) {
        throw new RuntimeException('Push alert mode fragment is missing: ' . $requiredFragment);
    }
}

if (!str_contains($pushScript, 'set-order-alert-mode')
    || !str_contains($pushSender, "'shop_id' => \$shopId")) {
    throw new RuntimeException('Push notifications must receive the shop-specific alert preference.');
}

$inlineScripts = [];
if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $ordersPage, $orderMatches)) {
    throw new RuntimeException('Order page scripts could not be found.');
}

$historyInlineScripts = [];
if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $historyPage, $historyMatches)) {
    throw new RuntimeException('Order history scripts could not be found.');
}
foreach ($historyMatches[1] as $source) {
    $historyInlineScripts[] = preg_replace(
        ['/<\?php[\s\S]*?\?>/', '/<\?=[\s\S]*?\?>/'],
        ['null', 'null'],
        $source
    ) ?? '';
}
foreach ($orderMatches[1] as $source) {
    $inlineScripts[] = preg_replace(
        ['/<\?php[\s\S]*?\?>/', '/<\?=[\s\S]*?\?>/'],
        ['null', 'null'],
        $source
    ) ?? '';
}

$scriptsToCheck = [
    'order-page' => implode("\n", $inlineScripts),
    'order-history-page' => implode("\n", $historyInlineScripts),
    'push-script' => $pushScript,
    'service-worker' => $serviceWorker,
];
foreach ($scriptsToCheck as $name => $source) {
    $scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shop-order-alert-' . uniqid('', true) . '.js';
    try {
        if (file_put_contents($scriptPath, $source) === false) {
            throw new RuntimeException('The ' . $name . ' script could not be written for syntax checking.');
        }

        $output = [];
        $exitCode = 0;
        exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
        if ($exitCode !== 0) {
            throw new RuntimeException(implode("\n", $output));
        }
    } finally {
        if (is_file($scriptPath) && !unlink($scriptPath)) {
            throw new RuntimeException('Temporary ' . $name . ' script could not be removed.');
        }
    }
}

echo "Shop order alert test passed.\n";
