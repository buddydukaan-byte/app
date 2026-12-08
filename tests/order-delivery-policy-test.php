<?php

require_once __DIR__ . '/../src/OrderDeliveryPolicy.php';

$settings = [
    'minimum_free_delivery_subtotal' => 199,
    'handling_fee' => 15,
    'customer_delivery_fee_below_minimum' => 35,
    'minimum_driver_payout' => 50,
    'driver_payout_per_km' => 8,
    'selected_store_customer_share_percent' => 50,
    'shopkeeper_profit_contribution_percent' => 25,
];

$belowThreshold = OrderDeliveryPolicy::quote($settings, 150, 3, [], []);
assert($belowThreshold['customer_contribution'] === 50.0);
assert($belowThreshold['driver_payout'] === 50.0);
assert($belowThreshold['platform_contribution'] === 0.0);
assert($belowThreshold['funding_total'] === $belowThreshold['driver_payout']);

$freeDelivery = OrderDeliveryPolicy::quote($settings, 250, 10, [7 => 400], []);
assert($freeDelivery['customer_delivery_fee'] === 0.0);
assert($freeDelivery['handling_fee'] === 15.0);
assert($freeDelivery['driver_payout'] === 80.0);
assert($freeDelivery['shopkeeper_contribution'] === 65.0);
assert($freeDelivery['platform_contribution'] === 0.0);
assert($freeDelivery['shop_contributions'][7] <= 100.0);
assert($freeDelivery['funding_total'] === $freeDelivery['driver_payout']);

$selectedStore = OrderDeliveryPolicy::quote(
    $settings,
    250,
    10,
    [7 => 10],
    [7 => 20]
);
assert($selectedStore['customer_selected_store_surcharge'] === 10.0);
assert($selectedStore['shopkeeper_contribution'] === 2.5);
assert($selectedStore['platform_contribution'] === 52.5);
assert($selectedStore['shop_contributions'][7] <= 10.0);
assert($selectedStore['funding_total'] === $selectedStore['driver_payout']);

$zeroMargin = OrderDeliveryPolicy::quote($settings, 250, 10, [7 => 0], []);
assert($zeroMargin['shopkeeper_contribution'] === 0.0);
assert($zeroMargin['platform_contribution'] === 65.0);
assert($zeroMargin['customer_contribution'] <= $zeroMargin['driver_payout']);
assert($zeroMargin['funding_total'] === $zeroMargin['driver_payout']);

$invalidCustomerFee = false;
try {
    OrderDeliveryPolicy::quote(
        array_replace($settings, ['customer_delivery_fee_below_minimum' => 60]),
        150,
        0,
        [],
        []
    );
} catch (LogicException $exception) {
    $invalidCustomerFee = true;
}
assert($invalidCustomerFee);

echo "Order delivery policy checks passed.\n";
