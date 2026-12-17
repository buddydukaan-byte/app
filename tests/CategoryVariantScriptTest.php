<?php

$categoryPage = file_get_contents(__DIR__ . '/../category.php');
if ($categoryPage === false) {
    throw new RuntimeException('Category page could not be read.');
}
if (!str_contains($categoryPage, 'class="category-back-link" href="/index.php"')
    || !str_contains($categoryPage, 'aria-label="Back to home"')) {
    throw new RuntimeException('Category page home back link is missing.');
}

if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $categoryPage, $matches)) {
    throw new RuntimeException('Category scripts could not be found.');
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
$scriptPath = __DIR__ . '/category-variant-script.js';
file_put_contents($scriptPath, $script);
$output = [];
$exitCode = 0;
exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
unlink($scriptPath);

if ($exitCode !== 0) {
    throw new RuntimeException(implode("\n", $output));
}
foreach ([
    'variantDialog',
    'productsByTypeAndCatalog',
    'variant_name',
    'productType',
    'openVariantDialog',
    'variant-quantity-control',
    'changeProductQuantity(variant, currentQuantity - 1)',
    'changeProductQuantity(variant, currentQuantity + 1)',
    'increaseButton.disabled = !isAvailable || currentQuantity >= stockQuantity',
    'productGroup',
    'synchronizeCartQuantity',
    'serverCartQuantities',
    'touchedProducts',
] as $requiredFragment) {
    if (!str_contains($script, $requiredFragment)) {
        throw new RuntimeException('Category script fragment is missing: ' . $requiredFragment);
    }
}

$changeStart = strpos($script, 'async function changeProductQuantity');
$optimisticUpdate = strpos($script, 'cartQuantities.set(productId, nextQuantity)', $changeStart);
$optimisticCount = strpos($script, 'renderCartCount();', $changeStart);
$syncStart = strpos($script, 'if (cartStateReady) return synchronizeCartQuantity(product, entry);', $changeStart);
if ($changeStart === false || $optimisticUpdate === false || $optimisticCount === false
    || $syncStart === false || $optimisticUpdate > $optimisticCount || $optimisticCount > $syncStart) {
    throw new RuntimeException('Cart quantity and count should update before the server sync starts.');
}

if (!str_contains($script, "addButton.textContent = 'Add'")
    || !str_contains($script, 'Edit variants (')) {
    throw new RuntimeException('Category product cards must support managing variant quantities.');
}

echo "Category variant and cart script test passed.\n";
