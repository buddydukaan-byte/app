<?php

require_once __DIR__ . '/../src/IndiaTime.php';

$utcValue = '2025-01-01 18:30:00+00';
$indiaValue = '2025-01-02 00:00:00+05:30';
$expected = 'Jan 2, 2025, 12:00 AM IST';
if (IndiaTime::format($utcValue) !== $expected
    || IndiaTime::format($indiaValue) !== $expected
    || IndiaTime::timestamp($utcValue) !== IndiaTime::timestamp($indiaValue)
    || IndiaTime::format(null) !== null) {
    throw new RuntimeException('Shop order timestamps must be rendered as India time.');
}

$ordersPage = file_get_contents(__DIR__ . '/../dukaan/get_orders.php');
$historyPage = file_get_contents(__DIR__ . '/../dukaan/orders_history.php');
if ($ordersPage === false || $historyPage === false) {
    throw new RuntimeException('Shop order pages could not be read.');
}

foreach ([
    'IndiaTime::format($order[\'created_at\'])',
    'IndiaTime::format($deadlineAt)',
    'IndiaTime::format($order[\'accepted_at\'])',
    '(orders.created_at AT TIME ZONE \'Asia/Kolkata\')::date AS placed_on',
    '$today = IndiaTime::today();',
] as $fragment) {
    if (!str_contains($ordersPage, $fragment)) {
        throw new RuntimeException('Get orders India-time fragment is missing: ' . $fragment);
    }
}

foreach ([
    'IndiaTime::format($order[\'created_at\'])',
    'IndiaTime::format($order[\'accepted_at\'])',
    'IndiaTime::format($order[\'prepared_at\'])',
    "(orders.created_at AT TIME ZONE 'Asia/Kolkata')::date",
] as $fragment) {
    if (!str_contains($historyPage, $fragment)) {
        throw new RuntimeException('Order history India-time fragment is missing: ' . $fragment);
    }
}

echo "Shop order timezone test passed.\n";
