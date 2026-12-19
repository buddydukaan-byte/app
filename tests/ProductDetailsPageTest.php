<?php

$productDetailsPage = file_get_contents(__DIR__ . '/../product_details.php');
$categoryPage = file_get_contents(__DIR__ . '/../category.php');
$storePage = file_get_contents(__DIR__ . '/../dukaan/store.php');
if ($productDetailsPage === false || $categoryPage === false || $storePage === false) {
    throw new RuntimeException('Customer product detail pages could not be read.');
}

foreach ([
    'WHERE p.id = ? AND p.is_active = TRUE',
    '<h1 class="product-title">',
    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">',
    '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>',
    "(\$returnToParts['path'] ?? '') === '/category.php'",
    "(\$returnToParts['path'] ?? '') === '/dukaan/store.php'",
    'href="<?= productDetailsEscape($backUrl) ?>"',
    'p.description',
    'p.images',
    'p.price',
    'GoogleDriveFileLink::imageProxyUrl(',
    'id="description-heading"',
    'id="product-cart-control"',
    'Decrease product quantity',
    'Increase product quantity',
    "'add_to_cart'",
    "'update_cart'",
    "'remove_from_cart'",
    'window.CustomerPendingCart.resume()',
] as $requiredFragment) {
    if (!str_contains($productDetailsPage, $requiredFragment)) {
        throw new RuntimeException('Product details page fragment is missing: ' . $requiredFragment);
    }
}

$titlePosition = strpos($productDetailsPage, '<h1 class="product-title">');
$galleryPosition = strpos($productDetailsPage, '<section class="gallery"');
if ($titlePosition === false || $galleryPosition === false || $titlePosition >= $galleryPosition) {
    throw new RuntimeException('Product image must appear below the product name heading.');
}

foreach ([
    "imageLink.href = '/product_details.php?product_id='",
    'window.location.pathname + window.location.search',
    "encodeURIComponent(returnTo)",
    'imageLink.setAttribute(\'aria-label\', `View details for',
] as $requiredFragment) {
    if (!str_contains($categoryPage, $requiredFragment)) {
        throw new RuntimeException('Category product detail link is missing: ' . $requiredFragment);
    }
}

if (!str_contains($storePage, '&amp;return_to=<?= rawurlencode(\'/dukaan/store.php?slug=\' . (string)$shop[\'slug\']) ?>')) {
    throw new RuntimeException('Store product image detail link is missing.');
}

echo "Customer product details test passed.\n";
