<?php

$ordersPage = file_get_contents(__DIR__ . '/../dukaan/get_orders.php');
if ($ordersPage === false) {
    throw new RuntimeException('Shop order page could not be read.');
}

foreach ([
    "Use GET to view or refresh shop orders.",
    'action="/dukaan/shop-order-action.php"',
    "'Accept': 'application/json'",
    "response.headers.get('content-type')",
    "response.redirected",
    "Shop order update was redirected:",
    "The server redirected this update to ",
    "force_html",
    'async function refreshOrders(forceHtml)',
    'const refreshed = await refreshOrders(true);',
] as $requiredFragment) {
    if (!str_contains($ordersPage, $requiredFragment)) {
        throw new RuntimeException('Shop order AJAX response fragment is missing: ' . $requiredFragment);
    }
}

$actionPage = file_get_contents(__DIR__ . '/../dukaan/shop-order-action.php');
if ($actionPage === false) {
    throw new RuntimeException('Shop order action endpoint could not be read.');
}

foreach ([
    "if (\$_SERVER['REQUEST_METHOD'] !== 'POST')",
    "Your shopkeeper session expired. Sign in again and retry.",
    "hash_equals(\$sessionToken, \$postedToken)",
    "SELECT id FROM shops WHERE id = ? AND user_id = ?",
    "AND allocation.shop_order_status = 'pending'",
    "AND orders.status = 'placed'",
    "RETURNING allocation.id",
    "This order was already updated or is no longer available.",
    "'Order accepted.'",
] as $requiredFragment) {
    if (!str_contains($actionPage, $requiredFragment)) {
        throw new RuntimeException('Shop order action fragment is missing: ' . $requiredFragment);
    }
}

if (str_contains($actionPage, 'shop_accept_by')) {
    throw new RuntimeException('The acceptance deadline must not block accepting an order.');
}

echo "Shop order AJAX response test passed.\n";
