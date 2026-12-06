<?php

require_once __DIR__ . '/Database.php';

final class OrderOptimization
{
    private const DEFAULT_SETTINGS = [
        'maximum_shops_per_order' => 3,
        'small_cost_difference' => 25,
        'low_margin_split_penalty' => 10,
        'maximum_collection_distance_km' => 15,
        'estimated_travel_cost_per_km' => 2.5,
        'additional_store_cost' => 20,
        'maximum_delivery_cost' => 100,
        'customer_delivery_contribution' => 20,
        'shopkeeper_delivery_contribution_per_shop' => 15,
        'platform_delivery_contribution' => 20,
    ];

    public static function settings(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT setting_key, setting_value
             FROM order_optimization_settings
             ORDER BY setting_key'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $settings = [];
        foreach (self::DEFAULT_SETTINGS as $key => $default) {
            if (!array_key_exists($key, $rows)) {
                throw new RuntimeException('An optimization setting is missing: ' . $key);
            }
            $settings[$key] = (float)$rows[$key];
        }
        return $settings;
    }

    public static function saveSettings(PDO $pdo, array $values): array
    {
        $settings = [];
        foreach (self::DEFAULT_SETTINGS as $key => $default) {
            $value = $values[$key] ?? null;
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
                throw new InvalidArgumentException('Enter a valid non-negative value for ' . str_replace('_', ' ', $key) . '.');
            }
            $maximum = $key === 'maximum_shops_per_order' ? 10 : 1000000;
            if ((float)$value > $maximum) {
                throw new InvalidArgumentException('The value for ' . str_replace('_', ' ', $key) . ' is too large.');
            }
            $settings[$key] = round((float)$value, 2);
        }

        $shopLimit = $settings['maximum_shops_per_order'];
        if ($shopLimit < 1 || floor($shopLimit) !== $shopLimit) {
            throw new InvalidArgumentException('Maximum shops per order must be a whole number between 1 and 10.');
        }
        $settings['maximum_shops_per_order'] = (int)$shopLimit;

        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'INSERT INTO order_optimization_settings (setting_key, setting_value, updated_at)
                 VALUES (?, ?, NOW())
                 ON CONFLICT (setting_key) DO UPDATE
                 SET setting_value = EXCLUDED.setting_value, updated_at = NOW()'
            );
            foreach ($settings as $key => $value) {
                $statement->execute([$key, $value]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        return $settings;
    }

    public static function saveMarginRules(PDO $pdo, array $rules): void
    {
        $expected = ['Low', 'Standard', 'High'];
        if (count($rules) !== count($expected)) {
            throw new InvalidArgumentException('Submit all three margin categories in the configured order.');
        }

        $thresholds = [];
        foreach ($expected as $category) {
            if (!array_key_exists($category, $rules)) {
                throw new InvalidArgumentException('Submit all three margin categories in the configured order.');
            }
            if ($category === 'High') {
                if (($rules[$category] ?? '') !== '') {
                    throw new InvalidArgumentException('High is the catch-all category and does not have an upper threshold.');
                }
                $thresholds[$category] = null;
                continue;
            }
            $value = $rules[$category] ?? null;
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0 || (float)$value > 10000) {
                throw new InvalidArgumentException('Enter valid non-negative margin thresholds.');
            }
            $thresholds[$category] = round((float)$value, 2);
        }
        if ($thresholds['Low'] === null || $thresholds['Standard'] === null
            || $thresholds['Low'] >= $thresholds['Standard']) {
            throw new InvalidArgumentException('The Low threshold must be lower than the Standard threshold.');
        }

        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'UPDATE product_margin_rules
                 SET maximum_margin_percent = ?, updated_at = NOW()
                 WHERE category = ?'
            );
            foreach ($thresholds as $category => $threshold) {
                $statement->execute([$threshold, $category]);
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('A configured product margin category is missing: ' . $category);
                }
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function inventory(PDO $pdo, int $limit = 500): array
    {
        $statement = $pdo->prepare(
            'SELECT p.id AS product_id, p.name AS product_name, p.product_type,
                    p.price AS selling_price, p.purchase_price, p.stock_quantity,
                    p.is_active AS product_is_active, p.updated_at AS inventory_updated_at,
                    s.id AS shop_id, s.name AS shop_name, s.address AS shop_address,
                    s.city, s.latitude, s.longitude, s.is_active AS shop_is_active,
                    s.is_online
             FROM products p
             JOIN shops s ON s.id = p.shop_id
             ORDER BY p.updated_at DESC, p.id DESC
             LIMIT ?'
        );
        $statement->bindValue(1, max(1, min(2000, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function marginRules(PDO $pdo): array
    {
        return $pdo->query(
            'SELECT category, maximum_margin_percent
             FROM product_margin_rules
             ORDER BY sort_order, id'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function recordHistory(
        PDO $pdo,
        ?int $adminUserId,
        string $runType,
        string $outcome,
        array $input,
        array $result
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO order_optimization_history
                (admin_user_id, run_type, outcome, input, result)
             VALUES (?, ?, ?, CAST(? AS JSONB), CAST(? AS JSONB))'
        );
        $statement->execute([
            $adminUserId,
            $runType,
            $outcome,
            json_encode($input, JSON_THROW_ON_ERROR),
            json_encode($result, JSON_THROW_ON_ERROR),
        ]);
    }

    public static function simulate(PDO $pdo, array $requestedItems, float $destinationLatitude, float $destinationLongitude): array
    {
        if ($requestedItems === [] || count($requestedItems) > 10
            || !self::validCoordinate($destinationLatitude, -90, 90)
            || !self::validCoordinate($destinationLongitude, -180, 180)) {
            throw new InvalidArgumentException('Provide 1–10 products and a valid customer map location.');
        }

        $settings = self::settings($pdo);
        $lowMarginThreshold = null;
        foreach (self::marginRules($pdo) as $rule) {
            if ($rule['category'] === 'Low' && $rule['maximum_margin_percent'] !== null) {
                $lowMarginThreshold = (float)$rule['maximum_margin_percent'];
                break;
            }
        }
        $choices = [];
        foreach ($requestedItems as $item) {
            $baseProductId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($baseProductId === false || $baseProductId < 1 || $quantity === false || $quantity < 1 || $quantity > 1000) {
                throw new InvalidArgumentException('Each simulated item needs a valid product variant and quantity.');
            }
            $baseStatement = $pdo->prepare(
                'SELECT catalog_product_id, product_type, unit
                 FROM products
                 WHERE id = ? AND is_active = TRUE'
            );
            $baseStatement->execute([$baseProductId]);
            $baseProduct = $baseStatement->fetch(PDO::FETCH_ASSOC);
            if (!$baseProduct) {
                throw new InvalidArgumentException('A selected product variant is no longer available.');
            }

            $statement = $pdo->prepare(
                'SELECT p.id AS product_id, p.name AS product_name, p.price, p.purchase_price,
                        p.stock_quantity, s.id AS shop_id, s.name AS shop_name,
                        s.latitude, s.longitude, s.delivery_fee, s.free_delivery_above
                 FROM products p
                 JOIN shops s ON s.id = p.shop_id
                 WHERE p.catalog_product_id = ?
                   AND LOWER(BTRIM(COALESCE(p.product_type, \'\'))) = LOWER(BTRIM(COALESCE(?, \'\')))
                   AND LOWER(BTRIM(p.unit)) = LOWER(BTRIM(?))
                   AND p.is_active = TRUE AND p.stock_quantity >= ?
                   AND s.is_active = TRUE AND s.is_online = TRUE
                   AND s.latitude IS NOT NULL AND s.longitude IS NOT NULL
                 ORDER BY p.id'
            );
            $statement->execute([
                $baseProduct['catalog_product_id'],
                $baseProduct['product_type'],
                $baseProduct['unit'],
                $quantity,
            ]);
            $offers = $statement->fetchAll(PDO::FETCH_ASSOC);
            if ($offers === []) {
                throw new InvalidArgumentException('No online, in-stock shop offers were found for product variant ' . $baseProductId . '.');
            }
            foreach ($offers as &$offer) {
                $offer['product_id'] = (int)$offer['product_id'];
                $offer['shop_id'] = (int)$offer['shop_id'];
                $offer['quantity'] = $quantity;
                $offer['price'] = (float)$offer['price'];
                $offer['line_total'] = round($offer['price'] * $quantity, 2);
                $offer['latitude'] = (float)$offer['latitude'];
                $offer['longitude'] = (float)$offer['longitude'];
                $offer['delivery_fee'] = (float)$offer['delivery_fee'];
                $offer['free_delivery_above'] = (float)$offer['free_delivery_above'];
            }
            unset($offer);
            $choices[] = $offers;
        }

        $best = null;
        $singleShopBest = null;
        $evaluated = 0;
        $searchLimitReached = false;
        $search = function (int $index, array $chosen, array $shopIds) use (
            &$search,
            &$best,
            &$singleShopBest,
            &$evaluated,
            &$searchLimitReached,
            $choices,
            $settings,
            $lowMarginThreshold,
            $destinationLatitude,
            $destinationLongitude
        ): void {
            if ($evaluated >= 50000) {
                $searchLimitReached = true;
                return;
            }
            if ($searchLimitReached) {
                return;
            }
            if ($index < count($choices)) {
                foreach ($choices[$index] as $offer) {
                    $nextShopIds = $shopIds;
                    if (!in_array($offer['shop_id'], $nextShopIds, true)) {
                        $nextShopIds[] = $offer['shop_id'];
                    }
                    if (count($nextShopIds) > $settings['maximum_shops_per_order']) {
                        continue;
                    }
                    $nextChosen = $chosen;
                    $nextChosen[] = $offer;
                    $search($index + 1, $nextChosen, $nextShopIds);
                    if ($searchLimitReached) {
                        return;
                    }
                }
                return;
            }

            $evaluated++;
            $shops = [];
            $productsTotal = 0.0;
            foreach ($chosen as $offer) {
                $productsTotal += $offer['line_total'];
                if (!isset($shops[$offer['shop_id']])) {
                    $shops[$offer['shop_id']] = [
                        'offer' => $offer,
                        'line_total' => 0.0,
                    ];
                }
                $shops[$offer['shop_id']]['line_total'] += $offer['line_total'];
            }
            $routeKm = 0.0;
            $previous = [$destinationLatitude, $destinationLongitude];
            foreach ($shops as $shopData) {
                $shop = $shopData['offer'];
                $routeKm += self::distanceKm($previous[0], $previous[1], $shop['latitude'], $shop['longitude']);
                $previous = [$shop['latitude'], $shop['longitude']];
            }
            $routeKm += self::distanceKm($previous[0], $previous[1], $destinationLatitude, $destinationLongitude);
            if ($routeKm > $settings['maximum_collection_distance_km']) {
                return;
            }

            $storeDelivery = 0.0;
            foreach ($shops as $shopData) {
                $shop = $shopData['offer'];
                if ($shop['free_delivery_above'] <= 0 || $shopData['line_total'] < $shop['free_delivery_above']) {
                    $storeDelivery += $shop['delivery_fee'];
                }
            }
            $travelCost = round($routeKm * (float)$settings['estimated_travel_cost_per_km'], 2);
            $deliveryExpense = round(
                max($storeDelivery, 0)
                + $travelCost
                + max(0, count($shops) - 1) * (float)$settings['additional_store_cost'],
                2
            );
            if ($deliveryExpense > $settings['maximum_delivery_cost']) {
                return;
            }

            $totalCost = round($productsTotal + $deliveryExpense, 2);
            $contributions = round(
                $settings['customer_delivery_contribution']
                + count($shops) * $settings['shopkeeper_delivery_contribution_per_shop']
                + $settings['platform_delivery_contribution'],
                2
            );
            $allocation = [
                'customer' => round($settings['customer_delivery_contribution'], 2),
                'shopkeepers' => round(count($shops) * $settings['shopkeeper_delivery_contribution_per_shop'], 2),
                'platform' => round($settings['platform_delivery_contribution'], 2),
                'total' => $contributions,
            ];
            $shopLineCounts = [];
            foreach ($chosen as $offer) {
                $shopLineCounts[$offer['shop_id']] = ($shopLineCounts[$offer['shop_id']] ?? 0) + 1;
            }
            arsort($shopLineCounts);
            $primaryShopId = (int)array_key_first($shopLineCounts);
            $lowMarginSplitCount = 0;
            if ($lowMarginThreshold !== null) {
                foreach ($chosen as $offer) {
                    if ($offer['purchase_price'] !== null && $offer['price'] > 0) {
                        $margin = (($offer['price'] - (float)$offer['purchase_price']) / $offer['price']) * 100;
                        if ($margin <= $lowMarginThreshold && $offer['shop_id'] !== $primaryShopId) {
                            $lowMarginSplitCount++;
                        }
                    }
                }
            }
            $splitPenalty = round($lowMarginSplitCount * $settings['low_margin_split_penalty'], 2);
            $candidate = [
                'offers' => $chosen,
                'shop_count' => count($shops),
                'product_cost' => round($productsTotal, 2),
                'route_distance_km' => round($routeKm, 2),
                'delivery_expense' => $deliveryExpense,
                'store_delivery_fees' => round($storeDelivery, 2),
                'total_cost' => $totalCost,
                'delivery_contributions' => $contributions,
                'delivery_allocation' => $allocation,
                'low_margin_split_count' => $lowMarginSplitCount,
                'business_rule_penalty' => $splitPenalty,
                'optimization_score' => round($totalCost + $splitPenalty, 2),
                'buddydukaan_net' => round(
                    $settings['platform_delivery_contribution']
                    + $settings['customer_delivery_contribution']
                    + count($shops) * $settings['shopkeeper_delivery_contribution_per_shop']
                    - $deliveryExpense,
                    2
                ),
            ];
            if ($best === null || $candidate['optimization_score'] < $best['optimization_score']) {
                $best = $candidate;
            }
            if (count($shops) === 1
                && ($singleShopBest === null || $totalCost < $singleShopBest['total_cost'])) {
                $singleShopBest = $candidate;
            }
        };
        $search(0, [], []);

        if ($searchLimitReached) {
            throw new InvalidArgumentException('This simulation has more than 50,000 possible combinations. Reduce the number of products or offers and try again.');
        }
        if ($best === null) {
            throw new InvalidArgumentException('No combination satisfies the configured shop, distance, and delivery-cost limits.');
        }
        if ($singleShopBest !== null
            && $singleShopBest['total_cost'] <= $best['total_cost'] + $settings['small_cost_difference']) {
            $best = $singleShopBest;
        }
        $route = self::googleRoute($best['offers'], $destinationLatitude, $destinationLongitude);
        if ($route !== null) {
            $actualRouteDistanceKm = $route['distance_meters'] / 1000;
            $best['route_distance_km'] = round($actualRouteDistanceKm, 2);
            $actualDeliveryExpense =
                $best['store_delivery_fees']
                + $actualRouteDistanceKm * $settings['estimated_travel_cost_per_km']
                + max(0, $best['shop_count'] - 1) * $settings['additional_store_cost'];
            if ($actualRouteDistanceKm > $settings['maximum_collection_distance_km']
                || $actualDeliveryExpense > $settings['maximum_delivery_cost']) {
                throw new InvalidArgumentException('The Google Maps route exceeds the configured collection-distance or delivery-cost limit.');
            }
            $best['delivery_expense'] = round($actualDeliveryExpense, 2);
            $best['total_cost'] = round($best['product_cost'] + $best['delivery_expense'], 2);
            $best['buddydukaan_net'] = round(
                $settings['customer_delivery_contribution']
                + $best['shop_count'] * $settings['shopkeeper_delivery_contribution_per_shop']
                + $settings['platform_delivery_contribution']
                - $best['delivery_expense'],
                2
            );
            $best['optimized_shop_order'] = $route['shop_order'];
            $best['optimized_shop_sequence'] = $route['shop_sequence'];
            $best['route_source'] = 'google_routes';
        } else {
            $best['optimized_shop_order'] = [];
            $best['optimized_shop_sequence'] = [];
            foreach ($best['offers'] as $offer) {
                if (!in_array((int)$offer['shop_id'], $best['optimized_shop_order'], true)) {
                    $best['optimized_shop_order'][] = (int)$offer['shop_id'];
                    $best['optimized_shop_sequence'][] = (string)$offer['shop_name'];
                }
            }
            $best['route_source'] = 'straight_line_estimate';
        }
        $best['evaluated_combinations'] = $evaluated;
        return $best;
    }

    private static function googleRoute(array $offers, float $destinationLatitude, float $destinationLongitude): ?array
    {
        $apiKey = trim((string)($_ENV['GOOGLE_MAPS_API_KEY'] ?? ''));
        if ($apiKey === '') {
            return null;
        }
        $shops = [];
        foreach ($offers as $offer) {
            if (!isset($shops[$offer['shop_id']])) {
                $shops[$offer['shop_id']] = [
                    'shop_id' => (int)$offer['shop_id'],
                    'shop_name' => (string)$offer['shop_name'],
                    'latitude' => (float)$offer['latitude'],
                    'longitude' => (float)$offer['longitude'],
                ];
            }
        }
        $customer = [
            'location' => [
                'latLng' => [
                    'latitude' => $destinationLatitude,
                    'longitude' => $destinationLongitude,
                ],
            ],
        ];
        $intermediates = [];
        foreach ($shops as $shop) {
            $intermediates[] = [
                'location' => [
                    'latLng' => [
                        'latitude' => $shop['latitude'],
                        'longitude' => $shop['longitude'],
                    ],
                ],
            ];
        }
        $body = [
            'origin' => $customer,
            'destination' => $customer,
            'intermediates' => $intermediates,
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_AWARE',
            'optimizeWaypointOrder' => count($intermediates) > 1,
        ];
        try {
            $client = new \GuzzleHttp\Client(['connect_timeout' => 3, 'timeout' => 12]);
            $response = $client->post(
                'https://routes.googleapis.com/directions/v2:computeRoutes',
                [
                    'headers' => [
                        'X-Goog-Api-Key' => $apiKey,
                        'X-Goog-FieldMask' => 'routes.distanceMeters,routes.optimizedIntermediateWaypointIndex',
                        'Content-Type' => 'application/json',
                    ],
                    'json' => $body,
                    'http_errors' => false,
                ]
            );
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                error_log('Google Routes request failed; HTTP status ' . $status . '.');
                throw new InvalidArgumentException('Google Maps could not calculate this route. Check the Routes API key, enabled services, and quota.');
            }
            $payload = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\GuzzleHttp\Exception\GuzzleException $exception) {
            error_log('Google Routes request failed: ' . get_class($exception));
            throw new InvalidArgumentException('Google Maps route service is currently unavailable. Try again later.');
        } catch (JsonException $exception) {
            error_log('Google Routes returned invalid JSON.');
            throw new InvalidArgumentException('Google Maps returned an unreadable route response.');
        }

        $route = $payload['routes'][0] ?? null;
        if (!is_array($route) || !is_numeric($route['distanceMeters'] ?? null)) {
            throw new InvalidArgumentException('Google Maps did not return a usable route for these locations.');
        }
        $order = $route['optimizedIntermediateWaypointIndex'] ?? array_keys(array_values($shops));
        if (!is_array($order) || count($order) !== count($shops)) {
            throw new InvalidArgumentException('Google Maps returned an invalid collection sequence.');
        }
        $shopList = array_values($shops);
        $shopOrder = [];
        $shopSequence = [];
        foreach ($order as $index) {
            if (!is_int($index) || !isset($shopList[$index])) {
                throw new InvalidArgumentException('Google Maps returned an invalid collection sequence.');
            }
            $shopOrder[] = $shopList[$index]['shop_id'];
            $shopSequence[] = $shopList[$index]['shop_name'];
        }
        return [
            'distance_meters' => (float)$route['distanceMeters'],
            'shop_order' => $shopOrder,
            'shop_sequence' => $shopSequence,
        ];
    }

    private static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadiusKm = 6371;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;
        return 2 * $earthRadiusKm * atan2(sqrt($a), sqrt(1 - $a));
    }

    private static function validCoordinate(float $coordinate, float $minimum, float $maximum): bool
    {
        return is_finite($coordinate) && $coordinate >= $minimum && $coordinate <= $maximum;
    }
}
