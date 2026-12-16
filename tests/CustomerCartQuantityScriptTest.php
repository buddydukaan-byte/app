<?php

$cartPage = file_get_contents(__DIR__ . '/../cust/cart.php');
if ($cartPage === false) {
    throw new RuntimeException('Customer cart page could not be read.');
}
if (!str_contains($cartPage, 'class="cart-back-link" id="cartBackLink"')
    || !str_contains($cartPage, 'aria-label="Go back to the previous page"')) {
    throw new RuntimeException('Customer cart back link is missing.');
}

if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $cartPage, $matches)) {
    throw new RuntimeException('Customer cart scripts could not be found.');
}

$script = implode("\n", array_map(
    static function (string $source): string {
        return preg_replace(
            ['/<\?php[\s\S]*?\?>/', '/<\?=[\s\S]*?\?>/'],
            ['null', 'null'],
            $source
        ) ?? '';
    },
    $matches[1]
));

$scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'customer-cart-quantity-' . uniqid('', true) . '.js';
try {
    if (file_put_contents($scriptPath, $script) === false) {
        throw new RuntimeException('Customer cart script could not be written for syntax checking.');
    }

    $output = [];
    $exitCode = 0;
    exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException(implode("\n", $output));
    }
} finally {
    if (is_file($scriptPath) && !unlink($scriptPath)) {
        throw new RuntimeException('Temporary customer cart script could not be removed.');
    }
}

foreach ([
    'async function synchronizeQuantity(syncState)',
    'while (syncState.confirmedQuantity !== item.quantity)',
    'const quantitySyncs = new Map()',
    'window.history.length > 1',
    'window.history.back()',
] as $requiredFragment) {
    if (!str_contains($script, $requiredFragment)) {
        throw new RuntimeException('Customer cart quantity fragment is missing: ' . $requiredFragment);
    }
}

$updateStart = strpos($script, 'function updateQuantity(newQuantity)');
$optimisticUpdate = strpos($script, 'item.quantity = targetQuantity', $updateStart);
$syncStart = strpos($script, 'synchronizeQuantity(syncState);', $updateStart);
if ($updateStart === false || $optimisticUpdate === false || $syncStart === false
    || $optimisticUpdate > $syncStart) {
    throw new RuntimeException('Cart quantity should update before its server sync starts.');
}

echo "Customer cart quantity script test passed.\n";
