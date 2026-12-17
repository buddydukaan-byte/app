<?php

$cartPage = file_get_contents(__DIR__ . '/../cust/cart.php');
if ($cartPage === false) {
    throw new RuntimeException('Customer cart page could not be read.');
}

$requiredFragments = [
    'FROM cart_items ci',
    'JOIN products base ON base.id = ci.product_id AND base.shop_id = ci.shop_id',
    'p.catalog_product_id = base.catalog_product_id',
    'p.variant_attributes = base.variant_attributes',
    'p.stock_quantity >= ci.quantity',
    '$offersByProductId[$cartProductId][] = $offer',
    '$offersByProductId[$cartRow[\'product_id\']] ?? []',
];
foreach ($requiredFragments as $fragment) {
    if (!str_contains($cartPage, $fragment)) {
        throw new RuntimeException('Customer cart store offer matching is missing: ' . $fragment);
    }
}

echo "Customer cart store offers test passed.\n";
