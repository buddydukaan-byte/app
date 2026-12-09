<?php

require_once __DIR__ . '/../src/OrderOptimization.php';

$offers = [
    [
        'shop_id' => 3,
        'shop_name' => 'Near store',
        'latitude' => 12.01,
        'longitude' => 77.01,
    ],
    [
        'shop_id' => 8,
        'shop_name' => 'Far store',
        'latitude' => 12.08,
        'longitude' => 77.08,
    ],
];

$farthestShopMethod = new ReflectionMethod(OrderOptimization::class, 'farthestShop');
$farthestShopMethod->setAccessible(true);
$farthestShop = $farthestShopMethod->invoke(null, $offers, 12.0, 77.0);
assert($farthestShop['shop_id'] === 8);

$routePointsMethod = new ReflectionMethod(OrderOptimization::class, 'routePoints');
$routePointsMethod->setAccessible(true);
$routePoints = $routePointsMethod->invoke(null, $offers, $farthestShop['shop_id'], 12.0, 77.0);
assert(count($routePoints) === 2);
assert($routePoints[0]['kind'] === 'shop');
assert($routePoints[0]['shop_id'] === 8);
assert($routePoints[1]['kind'] === 'customer');

echo "Order optimization route checks passed.\n";
