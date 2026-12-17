<?php

$storePage = file_get_contents(__DIR__ . '/../dukaan/store.php');
if ($storePage === false) {
    throw new RuntimeException('Store page could not be read.');
}

if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $storePage, $matches)) {
    throw new RuntimeException('Store scripts could not be found.');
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

$scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'store-product-variant-script-' . uniqid('', true) . '.js';
try {
    if (file_put_contents($scriptPath, $script) === false) {
        throw new RuntimeException('Store script could not be written for syntax checking.');
    }

    $output = [];
    $exitCode = 0;
    exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException(implode("\n", $output));
    }
} finally {
    if (is_file($scriptPath) && !unlink($scriptPath)) {
        throw new RuntimeException('Temporary store script could not be removed.');
    }
}

foreach ([
    'store-variant-quantity-control',
    'changeStoreProductQuantity(group, variant, currentQuantity - 1)',
    'changeStoreProductQuantity(group, variant, currentQuantity + 1)',
    'increaseButton.disabled = !isAvailable || currentQuantity >= stockQuantity',
    'Edit variants (',
    "addButton.textContent = 'Add'",
    'quantity-control',
    'remove_from_cart',
    'update_cart',
    'changeStoreProductQuantity',
    'serverStoreCartQuantities',
    'touchedStoreProducts',
    'preInitializationStoreCartDeltas',
    'storeCartStateHydrated',
    'renderStoreCartCount',
    'while (true)',
] as $requiredFragment) {
    if (!str_contains($script, $requiredFragment)) {
        throw new RuntimeException('Store variant fragment is missing: ' . $requiredFragment);
    }
}

$changeStart = strpos($script, 'function changeStoreProductQuantity');
$optimisticUpdate = strpos($script, 'storeCartQuantities.set(productId, quantity)', $changeStart);
$syncStart = strpos($script, 'if (storeCartStateReady) return synchronizeStoreProductQuantity(group, variant);', $changeStart);
if ($changeStart === false || $optimisticUpdate === false || $syncStart === false
    || $optimisticUpdate > $syncStart
    || str_contains(substr($script, $changeStart, $syncStart - $changeStart), 'busyStoreProducts.has')) {
    throw new RuntimeException('Store cart quantity should update before its ordered server sync starts.');
}

echo "Store product variant and cart script test passed.\n";
