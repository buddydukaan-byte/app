<?php

require_once __DIR__ . '/../src/ReturnReplacementService.php';

$deliveredAt = new DateTimeImmutable('2025-02-01 10:00:00+05:30');
if (!ReturnReplacementService::isWithinWindow(
    'return',
    7,
    $deliveredAt->format(DATE_ATOM),
    new DateTimeImmutable('2025-02-08 10:00:00+05:30')
)
    || ReturnReplacementService::isWithinWindow(
        'replacement',
        7,
        $deliveredAt->format(DATE_ATOM),
        new DateTimeImmutable('2025-02-08 10:00:01+05:30')
    )
    || !ReturnReplacementService::isWithinWindow(
        'both',
        7,
        $deliveredAt->format(DATE_ATOM),
        new DateTimeImmutable('2025-02-02 10:00:00+05:30')
    )
    || ReturnReplacementService::allowedRequestTypes('both') !== ['return', 'replacement']
    || ReturnReplacementService::allowedRequestTypes('return') !== ['return']
    || ReturnReplacementService::allowedRequestTypes('replacement') !== ['replacement']
    || ReturnReplacementService::allowedRequestTypes('none') !== []
    || ReturnReplacementService::isWithinWindow(
        'none',
        7,
        $deliveredAt->format(DATE_ATOM),
        new DateTimeImmutable('2025-02-02 10:00:00+05:30')
    )
    || ReturnReplacementService::isWithinWindow(
        'return',
        null,
        $deliveredAt->format(DATE_ATOM),
        new DateTimeImmutable('2025-02-02 10:00:00+05:30')
    )) {
    throw new RuntimeException('Return/replacement eligibility window boundaries are incorrect.');
}

$sources = [
    'migration' => file_get_contents(__DIR__ . '/../database/return_replacement.sql'),
    'product_api' => file_get_contents(__DIR__ . '/../dukaan/api/products.php'),
    'product_modal' => file_get_contents(__DIR__ . '/../dukaan/Dashboard.php'),
    'order_service' => file_get_contents(__DIR__ . '/../src/CustomerOrderService.php'),
    'order_summary' => file_get_contents(__DIR__ . '/../cust/order_summary.php'),
    'return_service' => file_get_contents(__DIR__ . '/../src/ReturnReplacementService.php'),
    'customer_form' => file_get_contents(__DIR__ . '/../cust/return-replacement-request.php'),
    'customer_tracking' => file_get_contents(__DIR__ . '/../cust/Return_Replacement.php'),
    'shop_requests' => file_get_contents(__DIR__ . '/../dukaan/return_replacement.php'),
    'shop_orders' => file_get_contents(__DIR__ . '/../dukaan/get_orders.php'),
];
foreach ($sources as $name => $source) {
    if ($source === false) {
        throw new RuntimeException('Return/replacement source could not be read: ' . $name);
    }
}

$requiredFragments = [
    'migration' => [
        'return_replacement_policy',
        'return_replacement_policy_snapshot',
        "return_replacement_policy IN ('return', 'replacement', 'both')",
        "return_replacement_policy_snapshot IN ('return', 'replacement', 'both')",
        'return_replacement_policy_snapshot_captured',
        'UPDATE customer_order_items AS item',
        'return_replacement_requests',
        'return_replacement_request_items',
        'awaiting_customer_confirmation',
    ],
    'product_api' => [
        "\$_POST['return_replacement_policy']",
        "\$_POST['return_replacement_options']",
        "'both'",
        'return_replacement_window_days = ?',
        'p.return_replacement_window_days',
    ],
    'product_modal' => [
        'name="return_replacement_options[]" value="return"',
        'name="return_replacement_options[]" value="replacement"',
        "'return', 'replacement', 'both'].includes(product.return_replacement_policy)",
        'return_replacement_window_days',
    ],
    'order_service' => [
        'p.return_replacement_policy, p.return_replacement_window_days',
        'return_replacement_policy_snapshot, return_replacement_window_days_snapshot',
        'return_replacement_policy_snapshot_captured)',
        'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, TRUE)',
    ],
    'order_summary' => [
        'Return or Replacement',
        'return-replacement-request.php?order_id=',
        '$isDelivered',
    ],
    'customer_form' => [
        'submitCustomerRequests',
        'items[<?= (int)$item[\'id\'] ?>][selected]',
        'items[<?= (int)$item[\'id\'] ?>][request_type]',
        'Return or replacement eligible',
        'Call store',
        'View store address on map',
    ],
    'return_service' => [
        'ReturnReplacementDatabaseException',
        'preparing request statements',
        'prepareChecked(',
        'creating request items',
        'pg_advisory_xact_lock(hashtext(?))',
        'return-replacement-order:',
        "tracking.status = 'delivered' OR orders.status = 'delivered'",
        'COALESCE(tracking.delivered_at, orders.updated_at) AS delivered_at',
        'COALESCE(reserved.reserved_quantity, 0) AS reserved_quantity',
        'CASE WHEN item.return_replacement_policy_snapshot_captured',
        'LEFT JOIN products AS product ON product.id = item.product_id',
        'GROUP BY request_item.order_item_id',
    ],
    'customer_tracking' => [
        'confirmCompletionByCustomer',
        'awaiting_customer_confirmation',
        'Refund for returned items initiated. It will be processed soon.',
        'Return_Replacement.php?request_id=',
    ],
    'shop_requests' => [
        'approveForShop',
        'rejectForShop',
        'markHandoffCompleteForShop',
        'customer_visits_shop',
        'shopkeeper_visits_customer',
        'class="topbar" aria-label="Shop navigation"',
        'orders_history.php?shop_id=',
        'aria-current="page"',
    ],
    'shop_orders' => [
        'return_replacement.php?shop_id=',
        'Return and Replacement Requests',
    ],
];
foreach ($requiredFragments as $name => $fragments) {
    foreach ($fragments as $fragment) {
        if (!str_contains($sources[$name], $fragment)) {
            throw new RuntimeException('Return/replacement fragment is missing from ' . $name . ': ' . $fragment);
        }
    }
}

$prepareRequestsPosition = strpos(
    $sources['return_service'],
    "\$stage = 'preparing request statements'"
);
$beginRequestTransactionPosition = strpos(
    $sources['return_service'],
    '$this->db->beginTransaction()'
);
if ($prepareRequestsPosition === false
    || $beginRequestTransactionPosition === false
    || $prepareRequestsPosition >= $beginRequestTransactionPosition) {
    throw new RuntimeException('Request statements must be prepared before starting the write transaction.');
}

echo "Return/replacement workflow test passed.\n";
