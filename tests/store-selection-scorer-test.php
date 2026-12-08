<?php

require_once __DIR__ . '/../src/StoreSelectionScorer.php';

$weights = [
    'product_price' => 50,
    'store_delivery_fee' => 50,
];
$scales = [
    'product_price' => 100,
    'store_delivery_fee' => 20,
];
$lowerTotal = StoreSelectionScorer::score(
    ['product_price' => 80, 'store_delivery_fee' => 0],
    $weights,
    $scales
);
$higherTotal = StoreSelectionScorer::score(
    ['product_price' => 50, 'store_delivery_fee' => 20],
    $weights,
    $scales
);
assert($lowerTotal['score'] < $higherTotal['score']);
assert($lowerTotal['breakdown']['store_delivery_fee']['weight_percent'] === 50.0);

assert(StoreSelectionScorer::storeDeliveryFee(100, 25, 100) === 0.0);
assert(StoreSelectionScorer::storeDeliveryFee(99.99, 25, 100) === 25.0);

$invalidWeights = false;
try {
    StoreSelectionScorer::score(
        ['product_price' => 80, 'store_delivery_fee' => 0],
        ['product_price' => 60, 'store_delivery_fee' => 30],
        $scales
    );
} catch (InvalidArgumentException $exception) {
    $invalidWeights = true;
}
assert($invalidWeights);

echo "Store selection scorer checks passed.\n";
