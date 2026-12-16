<?php

$historyPage = file_get_contents(__DIR__ . '/../cust/history.php');
$summaryPage = file_get_contents(__DIR__ . '/../cust/order_summary.php');
$catalogApi = file_get_contents(__DIR__ . '/../dukaan/api/customer-catalog.php');
if ($historyPage === false || $summaryPage === false || $catalogApi === false) {
    throw new RuntimeException('Customer order history files could not be read.');
}

foreach ([
    'LEFT JOIN products AS product',
    'class="order-products"',
    'class="order-toggle"',
    'href="/cust/order_summary.php?id=<?= $orderId ?>"',
    'class="back-link" href="/cust/dashboard.php" aria-label="Back to dashboard"',
    'class="order-status-actions"',
    '<div class="order-actions">',
    'data-order-again',
    'Unavailable products were not added:',
    'cartLink.hidden = false;',
    'retryHistoryProductImage(this)',
] as $requiredFragment) {
    if (!str_contains($historyPage, $requiredFragment)) {
        throw new RuntimeException('Customer order history fragment is missing: ' . $requiredFragment);
    }
}

$productsPosition = strpos($historyPage, '<div class="order-products"');
$actionsPosition = strpos($historyPage, '<div class="order-actions">');
if ($productsPosition === false || $actionsPosition === false || $actionsPosition < $productsPosition) {
    throw new RuntimeException('Order actions must appear below the product image strip.');
}

$backArrowPosition = strpos($historyPage, '<a class="back-link"');
$brandPosition = strpos($historyPage, '<a class="brand"');
if ($backArrowPosition === false || $brandPosition === false || $backArrowPosition > $brandPosition) {
    throw new RuntimeException('The history back arrow must appear at the start of the navigation bar.');
}

$orderStatusPosition = strpos($historyPage, 'customerHistoryStatus($status)');
$orderSummaryLinkPosition = strpos($historyPage, 'href="/cust/order_summary.php?id=');
if ($orderStatusPosition === false || $orderSummaryLinkPosition === false
    || $orderSummaryLinkPosition < $orderStatusPosition) {
    throw new RuntimeException('The order summary arrow must appear after the order status.');
}

foreach ([
    'WHERE orders.id = ? AND orders.customer_id = ?',
    'LEFT JOIN products AS product',
    'class="product-row"',
    'retryOrderSummaryImage(this)',
    'Track delivery',
] as $requiredFragment) {
    if (!str_contains($summaryPage, $requiredFragment)) {
        throw new RuntimeException('Customer order summary fragment is missing: ' . $requiredFragment);
    }
}

foreach ([
    "'add_order_to_cart'",
    'WHERE id = ? AND customer_id = ?',
    'hash_equals($sessionToken, $requestToken)',
    'ShopAvailability::isAvailable($product)',
    'if ((int)$product[\'stock_quantity\'] < $quantity)',
    'continue;',
    'unavailable_products',
] as $requiredFragment) {
    if (!str_contains($catalogApi, $requiredFragment)) {
        throw new RuntimeException('Order-again API fragment is missing: ' . $requiredFragment);
    }
}

if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $historyPage . $summaryPage, $matches)) {
    throw new RuntimeException('Customer order history scripts could not be found.');
}
$script = implode("\n", $matches[1]);
$scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'customer-order-history-' . uniqid('', true) . '.js';
try {
    if (file_put_contents($scriptPath, $script) === false) {
        throw new RuntimeException('Customer order history script could not be written for syntax checking.');
    }

    $output = [];
    $exitCode = 0;
    exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException(implode("\n", $output));
    }
} finally {
    if (is_file($scriptPath) && !unlink($scriptPath)) {
        throw new RuntimeException('Temporary customer order history script could not be removed.');
    }
}

echo "Customer order history test passed.\n";
