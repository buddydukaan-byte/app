<?php

$catalogApi = file_get_contents(__DIR__ . '/../dukaan/api/customer-catalog.php');
$storePage = file_get_contents(__DIR__ . '/../dukaan/store.php');
if ($catalogApi === false || $storePage === false) {
    throw new RuntimeException('Customer store sources could not be read.');
}

$shopsActionStart = strpos($catalogApi, "=== 'shops'");
$shopsActionEnd = $shopsActionStart === false
    ? false
    : strpos($catalogApi, "['locations', 'reverse-location']", $shopsActionStart);
if ($shopsActionStart === false || $shopsActionEnd === false) {
    throw new RuntimeException('Shop search query could not be found.');
}
$shopsAction = substr($catalogApi, $shopsActionStart, $shopsActionEnd - $shopsActionStart);
if (str_contains($shopsAction, 'is_active = TRUE')
    || str_contains($shopsAction, 'is_online = TRUE')
    || str_contains($shopsAction, 'ShopAvailability::presenceSql')) {
    throw new RuntimeException('Shop search should include inactive stores.');
}

$productQueryStart = strpos($storePage, '// Get products for this shop');
$productQueryEnd = $productQueryStart === false
    ? false
    : strpos($storePage, '$productTypes = []', $productQueryStart);
if ($productQueryStart === false || $productQueryEnd === false) {
    throw new RuntimeException('Store product query could not be found.');
}
$productQuery = substr($storePage, $productQueryStart, $productQueryEnd - $productQueryStart);
if (str_contains($productQuery, 'if ($storeActive)')
    || str_contains($productQuery, 'ShopAvailability::presenceSql')) {
    throw new RuntimeException('Store products should remain visible while the store is inactive.');
}

$cartControlStart = strpos($storePage, '<?php if ($storeActive): ?>', $productQueryEnd);
$cartControlEnd = $cartControlStart === false
    ? false
    : strpos($storePage, '<?php endif; ?>', $cartControlStart);
if ($cartControlStart === false || $cartControlEnd === false
    || !str_contains(substr($storePage, $cartControlStart, $cartControlEnd - $cartControlStart), 'data-store-cart-control')
    || !str_contains($catalogApi, 'if (!ShopAvailability::isAvailable($product))')) {
    throw new RuntimeException('Inactive stores must not expose cart controls or accept add-to-cart requests.');
}

echo "Customer store visibility test passed.\n";
