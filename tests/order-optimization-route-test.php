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
        'shop_name' => 'Middle store',
        'latitude' => 12.08,
        'longitude' => 77.08,
    ],
    [
        'shop_id' => 11,
        'shop_name' => 'Far store',
        'latitude' => 12.12,
        'longitude' => 77.12,
    ],
];

$routePointsMethod = new ReflectionMethod(OrderOptimization::class, 'routePoints');
$routePointsMethod->setAccessible(true);
$routePoints = $routePointsMethod->invoke(null, $offers, [3, 8, 11], 12.0, 77.0);
assert(count($routePoints) === 4);
assert($routePoints[0]['kind'] === 'shop');
assert($routePoints[0]['shop_id'] === 11);
assert($routePoints[1]['shop_id'] === 8);
assert($routePoints[2]['shop_id'] === 3);
assert($routePoints[3]['kind'] === 'customer');

$shops = [];
foreach ($offers as $offer) {
    $shops[$offer['shop_id']] = ['offer' => $offer];
}
$estimatedDistanceMethod = new ReflectionMethod(OrderOptimization::class, 'estimatedRouteDistanceKm');
$estimatedDistanceMethod->setAccessible(true);
$estimatedRouteKm = $estimatedDistanceMethod->invoke(null, $shops, [3, 8, 11], 12.0, 77.0);
$distanceMethod = new ReflectionMethod(OrderOptimization::class, 'distanceKm');
$distanceMethod->setAccessible(true);
$directDistanceKm = $distanceMethod->invoke(null, 12.0, 77.0, 12.12, 77.12);
assert($estimatedRouteKm > $directDistanceKm);

echo "Order optimization route checks passed.\n";
