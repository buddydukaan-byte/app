<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/OrderDeliveryPolicy.php';
require_once __DIR__ . '/StoreSelectionCriteria.php';
require_once __DIR__ . '/StoreSelectionScorer.php';
require_once __DIR__ . '/ShopAvailability.php';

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
        'minimum_free_delivery_subtotal' => 199,
        'handling_fee' => 15,
        'customer_delivery_fee_below_minimum' => 35,
        'minimum_driver_payout' => 50,
        'driver_payout_per_km' => 8,
        'selected_store_customer_share_percent' => 50,
        'shopkeeper_profit_contribution_percent' => 25,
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
        if ($settings['minimum_driver_payout'] < 50
            || $settings['driver_payout_per_km'] <= 0
            || $settings['handling_fee'] + $settings['customer_delivery_fee_below_minimum']
                > $settings['minimum_driver_payout']
            || $settings['selected_store_customer_share_percent'] <= 0
            || $settings['selected_store_customer_share_percent'] >= 100
            || $settings['shopkeeper_profit_contribution_percent'] <= 0
            || $settings['shopkeeper_profit_contribution_percent'] >= 100) {
            throw new RuntimeException('The delivery policy settings are outside their supported safety limits.');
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
            if (in_array($key, [
                'selected_store_customer_share_percent',
                'shopkeeper_profit_contribution_percent',
            ], true)) {
                $maximum = 99.99;
            }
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
        if ($settings['minimum_driver_payout'] < 50) {
            throw new InvalidArgumentException('The minimum driver payout cannot be less than ₹50.');
        }
        if ($settings['handling_fee'] + $settings['customer_delivery_fee_below_minimum']
            > $settings['minimum_driver_payout']) {
            throw new InvalidArgumentException('Handling plus below-minimum delivery charges cannot exceed the minimum driver payout.');
        }
        if ($settings['driver_payout_per_km'] <= 0) {
            throw new InvalidArgumentException('Driver payout per road kilometre must be greater than zero.');
        }
        if ($settings['selected_store_customer_share_percent'] <= 0) {
            throw new InvalidArgumentException('The customer must share a positive portion of an explicitly requested store detour.');
        }
        if ($settings['shopkeeper_profit_contribution_percent'] <= 0) {
            throw new InvalidArgumentException('Set a positive shopkeeper contribution share; individual contributions remain capped by gross profit.');
        }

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

    public static function simulate(
        PDO $pdo,
        array $requestedItems,
        float $destinationLatitude,
        float $destinationLongitude,
        array $selectionConfig
    ): array
    {
        if ($requestedItems === [] || count($requestedItems) > 10
            || !self::validCoordinate($destinationLatitude, -90, 90)
            || !self::validCoordinate($destinationLongitude, -180, 180)) {
            throw new InvalidArgumentException('Provide 1–10 products and a valid customer map location.');
        }

        $settings = self::settings($pdo);
        $selectionWeights = $selectionConfig['criteria_weights'] ?? null;
        $selectionSettings = $selectionConfig['settings'] ?? null;
        if (!is_array($selectionWeights) || !is_array($selectionSettings)) {
            throw new InvalidArgumentException('Store selection weights and settings are required to run the optimizer.');
        }
        $lowMarginThreshold = null;
        foreach (self::marginRules($pdo) as $rule) {
            if ($rule['category'] === 'Low' && $rule['maximum_margin_percent'] !== null) {
                $lowMarginThreshold = (float)$rule['maximum_margin_percent'];
                break;
            }
        }
        $choices = [];
        $selectedStoreExtraDistances = [];
        foreach ($requestedItems as $item) {
            $baseProductId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($baseProductId === false || $baseProductId < 1 || $quantity === false || $quantity < 1 || $quantity > 1000) {
                throw new InvalidArgumentException('Each simulated item needs a valid product variant and quantity.');
            }
            $baseStatement = $pdo->prepare(
                'SELECT catalog_product_id, product_type, unit, variant_attributes::text AS variant_attributes
                 FROM products
                 WHERE id = ? AND is_active = TRUE'
            );
            $baseStatement->execute([$baseProductId]);
            $baseProduct = $baseStatement->fetch(PDO::FETCH_ASSOC);
            if (!$baseProduct) {
                throw new InvalidArgumentException('A selected product variant is no longer available.');
            }

            $statement = $pdo->prepare(
                'SELECT p.id AS product_id, p.name AS product_name, p.product_type, p.unit,
                        p.price, p.packaging_charge_enabled, p.packaging_charge,
                        p.purchase_price, p.stock_quantity,
                        s.id AS shop_id, s.name AS shop_name,
                        s.latitude, s.longitude, s.delivery_fee, s.free_delivery_above,
                        s.min_order_amount, s.delivery_radius_km, s.delivery_mode
                 FROM products p
                 JOIN shops s ON s.id = p.shop_id
                 WHERE p.catalog_product_id = ?
                   AND LOWER(BTRIM(COALESCE(p.product_type, \'\'))) = LOWER(BTRIM(COALESCE(?, \'\')))
                   AND LOWER(BTRIM(p.unit)) = LOWER(BTRIM(?))
                   AND p.variant_attributes = CAST(? AS JSONB)
                   AND p.is_active = TRUE AND p.stock_quantity >= ?
                   AND s.is_active = TRUE AND s.is_online = TRUE
                   AND ' . ShopAvailability::presenceSql('s') . '
                   AND s.latitude IS NOT NULL AND s.longitude IS NOT NULL
                 ORDER BY p.id'
            );
            $statement->execute([
                $baseProduct['catalog_product_id'],
                $baseProduct['product_type'],
                $baseProduct['unit'],
                $baseProduct['variant_attributes'],
                $quantity,
            ]);
            $offers = $statement->fetchAll(PDO::FETCH_ASSOC);
            $preferredShopId = null;
            if (array_key_exists('preferred_shop_id', $item)
                && $item['preferred_shop_id'] !== null && $item['preferred_shop_id'] !== '') {
                $preferredShopId = filter_var($item['preferred_shop_id'], FILTER_VALIDATE_INT);
                if ($preferredShopId === false || $preferredShopId < 1) {
                    throw new InvalidArgumentException('A selected store preference is invalid.');
                }
            }
            if ($preferredShopId === null) {
                $offers = array_values(array_filter(
                    $offers,
                    static function (array $offer): bool {
                        return (string)($offer['delivery_mode'] ?? 'buddydukaan') === 'buddydukaan';
                    }
                ));
            }
            if ($offers === []) {
                throw new InvalidArgumentException('No eligible online, in-stock shop offers were found for product variant ' . $baseProductId . '.');
            }
            $nearestOfferDistance = null;
            $preferredOfferDistance = null;
            foreach ($offers as $offer) {
                $distance = self::distanceKm(
                    $destinationLatitude,
                    $destinationLongitude,
                    (float)$offer['latitude'],
                    (float)$offer['longitude']
                );
                $nearestOfferDistance = $nearestOfferDistance === null
                    ? $distance
                    : min($nearestOfferDistance, $distance);
                if ($preferredShopId !== null && (int)$offer['shop_id'] === $preferredShopId) {
                    $preferredOfferDistance = $preferredOfferDistance === null
                        ? $distance
                        : min($preferredOfferDistance, $distance);
                }
            }
            if ($preferredShopId !== null && $preferredOfferDistance === null) {
                throw new InvalidArgumentException(
                    'Your selected store cannot fulfill this product quantity. Choose another store or update the quantity.'
                );
            }
            if ($preferredShopId !== null
                && (string)($offers[0]['delivery_mode'] ?? 'buddydukaan') === 'self_delivery'
                && $preferredOfferDistance > (float)$offers[0]['delivery_radius_km']) {
                throw new InvalidArgumentException(
                    'Your selected store is outside its configured self-delivery radius.'
                );
            }
            if ($preferredShopId !== null && $nearestOfferDistance !== null
                && (string)($offers[0]['delivery_mode'] ?? 'buddydukaan') === 'buddydukaan') {
                $selectedStoreExtraDistances[$preferredShopId] = max(
                    $selectedStoreExtraDistances[$preferredShopId] ?? 0.0,
                    max(0.0, $preferredOfferDistance - $nearestOfferDistance)
                );
                $offers = array_values(array_filter(
                    $offers,
                    static function (array $offer) use ($preferredShopId): bool {
                        return (int)$offer['shop_id'] === $preferredShopId;
                    }
                ));
            }
            $requestedItemIndex = count($choices);
            foreach ($offers as &$offer) {
                $offer['product_id'] = (int)$offer['product_id'];
                $offer['shop_id'] = (int)$offer['shop_id'];
                $offer['requested_item_index'] = $requestedItemIndex;
                $offer['quantity'] = $quantity;
                $offer['price'] = (float)$offer['price'];
                $offer['packaging_charge_enabled'] = in_array(
                    $offer['packaging_charge_enabled'],
                    [true, 1, '1', 't', 'true'],
                    true
                );
                $offer['packaging_charge'] = $offer['packaging_charge_enabled']
                    ? (float)$offer['packaging_charge']
                    : 0.0;
                $offer['purchase_price'] = $offer['purchase_price'] === null
                    ? null
                    : (float)$offer['purchase_price'];
                $offer['packaging_line_total'] = round($offer['packaging_charge'] * $quantity, 2);
                $offer['line_total'] = round(
                    ($offer['price'] + $offer['packaging_charge']) * $quantity,
                    2
                );
                $offer['latitude'] = (float)$offer['latitude'];
                $offer['longitude'] = (float)$offer['longitude'];
                $offer['delivery_fee'] = (float)$offer['delivery_fee'];
                $offer['free_delivery_above'] = (float)$offer['free_delivery_above'];
                $offer['min_order_amount'] = (float)$offer['min_order_amount'];
                $offer['delivery_radius_km'] = (float)$offer['delivery_radius_km'];
                $offer['delivery_mode'] = (string)($offer['delivery_mode'] ?? 'buddydukaan');
            }
            unset($offer);
            $choices[] = $offers;
        }

        $maximumProductSubtotal = 0.0;
        $maximumOfferDeliveryFee = 0.0;
        foreach ($choices as $itemOffers) {
            $maximumLineTotal = 0.0;
            foreach ($itemOffers as $offer) {
                $maximumLineTotal = max($maximumLineTotal, (float)$offer['line_total']);
                $maximumOfferDeliveryFee = max(
                    $maximumOfferDeliveryFee,
                    (float)$offer['delivery_fee']
                );
            }
            $maximumProductSubtotal += $maximumLineTotal;
        }
        $maximumShops = (int)$settings['maximum_shops_per_order'];
        $scoringScales = [
            'product_price' => $maximumProductSubtotal,
            'store_delivery_fee' => $maximumOfferDeliveryFee * $maximumShops,
            'route_cost' => (float)$settings['maximum_collection_distance_km']
                * (float)$selectionSettings['estimated_travel_cost_per_km'],
            'store_consolidation' => max(0, $maximumShops - 1)
                * (float)$selectionSettings['additional_store_cost'],
        ];

        $best = null;
        $evaluated = 0;
        $searchLimitReached = false;
        $search = function (int $index, array $chosen, array $shopIds) use (
            &$search,
            &$best,
            &$evaluated,
            &$searchLimitReached,
            $choices,
            $selectedStoreExtraDistances,
            $settings,
            $selectionWeights,
            $selectionSettings,
            $scoringScales,
            $maximumProductSubtotal,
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
            $platformChosen = [];
            $selfDeliveryChosen = [];
            foreach ($chosen as $offer) {
                $productsTotal += $offer['line_total'];
                if ($offer['delivery_mode'] === 'self_delivery') {
                    $selfDeliveryChosen[] = $offer;
                    continue;
                }
                $platformChosen[] = $offer;
                if (!isset($shops[$offer['shop_id']])) {
                    $shops[$offer['shop_id']] = [
                        'offer' => $offer,
                        'line_total' => 0.0,
                    ];
                }
                $shops[$offer['shop_id']]['line_total'] += $offer['line_total'];
            }
            $selfDeliveryFees = 0.0;
            $selfDeliveryFeeBreakdown = [];
            $selfDeliveryShops = [];
            foreach ($selfDeliveryChosen as $offer) {
                $shopId = (int)$offer['shop_id'];
                if (!isset($selfDeliveryShops[$shopId])) {
                    $selfDeliveryShops[$shopId] = [
                        'offer' => $offer,
                        'line_total' => 0.0,
                    ];
                }
                $selfDeliveryShops[$shopId]['line_total'] += (float)$offer['line_total'];
            }
            foreach ($selfDeliveryShops as $shopId => $shopData) {
                $shopOffer = $shopData['offer'];
                $shopSubtotal = (float)$shopData['line_total'];
                $deliveryFee = StoreSelectionScorer::storeDeliveryFee(
                    $shopSubtotal,
                    (float)$shopOffer['delivery_fee'],
                    (float)$shopOffer['free_delivery_above']
                );
                $selfDeliveryFees += $deliveryFee;
                $selfDeliveryFeeBreakdown[(int)$shopId] = [
                    'shop_id' => (int)$shopId,
                    'shop_name' => (string)$shopOffer['shop_name'],
                    'shop_subtotal' => round($shopSubtotal, 2),
                    'minimum_order_amount' => round((float)$shopOffer['min_order_amount'], 2),
                    'minimum_order_met' => $shopSubtotal >= (float)$shopOffer['min_order_amount'],
                    'delivery_fee' => round((float)$shopOffer['delivery_fee'], 2),
                    'free_delivery_above' => round((float)$shopOffer['free_delivery_above'], 2),
                    'fee_charged' => round($deliveryFee, 2),
                ];
            }
            $shopDeliveryFees = 0.0;
            $shopDeliveryFeeBreakdown = [];
            foreach ($shops as $shopId => $shopData) {
                $shopOffer = $shopData['offer'];
                $shopSubtotal = (float)$shopData['line_total'];
                $shopDeliveryFee = StoreSelectionScorer::storeDeliveryFee(
                    $shopSubtotal,
                    (float)$shopOffer['delivery_fee'],
                    (float)$shopOffer['free_delivery_above']
                );
                $shopDeliveryFees += $shopDeliveryFee;
                $shopDeliveryFeeBreakdown[(int)$shopId] = [
                    'shop_id' => (int)$shopId,
                    'shop_name' => (string)$shopOffer['shop_name'],
                    'shop_subtotal' => round($shopSubtotal, 2),
                    'delivery_fee' => round((float)$shopOffer['delivery_fee'], 2),
                    'free_delivery_above' => round((float)$shopOffer['free_delivery_above'], 2),
                    'fee_charged' => $shopDeliveryFee,
                ];
            }
            $shopOrder = self::nearestShopOrder($shops, $destinationLatitude, $destinationLongitude);
            $routeKm = self::estimatedRouteDistanceKm(
                $shops,
                $shopOrder,
                $destinationLatitude,
                $destinationLongitude
            );
            if ($routeKm > $settings['maximum_collection_distance_km']) {
                return;
            }

            $shopGrossProfits = [];
            foreach ($shops as $shopData) {
                $shopId = (int)$shopData['offer']['shop_id'];
                $shopGrossProfits[$shopId] = 0.0;
            }
            foreach ($chosen as $offer) {
                if ($offer['delivery_mode'] === 'buddydukaan'
                    && $offer['purchase_price'] !== null) {
                    $shopGrossProfits[$offer['shop_id']] += max(
                        0.0,
                        ($offer['price'] - $offer['purchase_price']) * $offer['quantity']
                    );
                }
            }
            $selectedExtraCosts = [];
            foreach ($selectedStoreExtraDistances as $shopId => $extraDistance) {
                if (isset($shops[$shopId])) {
                    $selectedExtraCosts[$shopId] = round(
                        $extraDistance * (float)$settings['driver_payout_per_km'],
                        2
                    );
                }
            }
            $allocation = count($shops) > 0
                ? OrderDeliveryPolicy::quote(
                    $settings,
                    array_sum(array_map(
                        static function (array $offer): float {
                            return (float)$offer['line_total'];
                        },
                        $platformChosen
                    )),
                    $routeKm,
                    $shopGrossProfits,
                    $selectedExtraCosts,
                    max(0, count($shops) - 1) * (float)$settings['additional_store_cost']
                )
                : [
                    'customer_delivery_fee' => 0.0,
                    'handling_fee' => 0.0,
                    'customer_selected_store_surcharge' => 0.0,
                    'customer_contribution' => 0.0,
                    'shopkeeper_contribution' => 0.0,
                    'shop_contributions' => [],
                    'platform_contribution' => 0.0,
                    'driver_payout' => 0.0,
                    'route_distance_km' => 0.0,
                    'funding_total' => 0.0,
                ];
            $deliveryExpense = $allocation['driver_payout'];
            if ($deliveryExpense > $settings['maximum_delivery_cost']) {
                return;
            }

            $contributions = $allocation['funding_total'];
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
            $splitPenaltyPoints = $maximumProductSubtotal > 0
                ? ($splitPenalty / $maximumProductSubtotal) * 100
                : 0.0;
            $selectionScore = StoreSelectionScorer::score(
                [
                    'product_price' => $productsTotal,
                    'store_delivery_fee' => $shopDeliveryFees,
                    'route_cost' => $routeKm * (float)$selectionSettings['estimated_travel_cost_per_km'],
                    'store_consolidation' => max(0, count($shops) - 1)
                        * (float)$selectionSettings['additional_store_cost'],
                ],
                $selectionWeights,
                $scoringScales
            );
            $economicTotal = round(
                $productsTotal + $shopDeliveryFees + $selfDeliveryFees + $deliveryExpense,
                2
            );
            $candidate = [
                'offers' => $chosen,
                'shop_count' => count($shops),
                'product_cost' => round($productsTotal, 2),
                'store_delivery_fees' => round($shopDeliveryFees, 2),
                'shop_delivery_fee_breakdown' => $shopDeliveryFeeBreakdown,
                'self_delivery_fees' => round($selfDeliveryFees, 2),
                'self_delivery_fee_breakdown' => $selfDeliveryFeeBreakdown,
                'platform_shop_count' => count($shops),
                'self_delivery_shop_count' => count($selfDeliveryShops),
                'route_distance_km' => $allocation['route_distance_km'],
                'delivery_expense' => $deliveryExpense,
                'total_cost' => $economicTotal,
                'delivery_contributions' => $contributions,
                'delivery_allocation' => $allocation,
                'shop_gross_profits' => $shopGrossProfits,
                'selected_store_extra_costs' => $selectedExtraCosts,
                'customer_delivery_fee' => $allocation['customer_delivery_fee'],
                'handling_fee' => $allocation['handling_fee'],
                'customer_selected_store_surcharge' => $allocation['customer_selected_store_surcharge'],
                'shopkeeper_delivery_contribution' => $allocation['shopkeeper_contribution'],
                'platform_delivery_contribution' => $allocation['platform_contribution'],
                'driver_payout' => $allocation['driver_payout'],
                'low_margin_split_count' => $lowMarginSplitCount,
                'business_rule_penalty' => $splitPenalty,
                'optimization_score' => round($selectionScore['score'] + $splitPenaltyPoints, 4),
                'selection_score_breakdown' => $selectionScore['breakdown'],
                'business_rule_penalty_points' => round($splitPenaltyPoints, 4),
                'buddydukaan_net' => round(
                    $allocation['platform_contribution'],
                    2
                ),
            ];
            if (self::candidateIsBetter($candidate, $best, $settings)) {
                $best = $candidate;
            }
        };
        $search(0, [], []);

        if ($searchLimitReached) {
            throw new InvalidArgumentException('This simulation has more than 50,000 possible combinations. Reduce the number of products or offers and try again.');
        }
        if ($best === null) {
            throw new InvalidArgumentException('No combination satisfies the configured shop, distance, and delivery-cost limits.');
        }
        $platformOffers = array_values(array_filter(
            $best['offers'],
            static function (array $offer): bool {
                return $offer['delivery_mode'] === 'buddydukaan';
            }
        ));
        $route = $platformOffers === []
            ? null
            : self::googleRoute(
                $platformOffers,
                $destinationLatitude,
                $destinationLongitude
            );
        $routeWarning = null;
        if (is_array($route) && isset($route['route_error'])) {
            $routeWarning = (string)$route['route_error'];
            $route = null;
        }
        if ($route !== null) {
            $actualRouteDistanceKm = $route['distance_meters'] / 1000;
            $allocation = OrderDeliveryPolicy::quote(
                $settings,
                $best['product_cost'],
                $actualRouteDistanceKm,
                $best['shop_gross_profits'],
                $best['selected_store_extra_costs'],
                max(0, $best['shop_count'] - 1) * (float)$settings['additional_store_cost']
            );
            if ($actualRouteDistanceKm > $settings['maximum_collection_distance_km']
                || $allocation['driver_payout'] > $settings['maximum_delivery_cost']) {
                throw new InvalidArgumentException('The route through the selected stores exceeds the configured distance or delivery-cost limit.');
            }
            $best['route_distance_km'] = round($actualRouteDistanceKm, 2);
            $best['delivery_expense'] = $allocation['driver_payout'];
            $best['total_cost'] = round(
                $best['product_cost'] + $best['store_delivery_fees']
                    + $best['self_delivery_fees'] + $best['delivery_expense'],
                2
            );
            $best['delivery_allocation'] = $allocation;
            $best['delivery_contributions'] = $allocation['funding_total'];
            $best['customer_delivery_fee'] = $allocation['customer_delivery_fee'];
            $best['handling_fee'] = $allocation['handling_fee'];
            $best['customer_selected_store_surcharge'] = $allocation['customer_selected_store_surcharge'];
            $best['shopkeeper_delivery_contribution'] = $allocation['shopkeeper_contribution'];
            $best['platform_delivery_contribution'] = $allocation['platform_contribution'];
            $best['driver_payout'] = $allocation['driver_payout'];
            $best['buddydukaan_net'] = round($allocation['platform_contribution'], 2);
            $best['optimized_shop_order'] = $route['shop_order'];
            $best['optimized_shop_sequence'] = $route['shop_sequence'];
            $best['route_polyline'] = $route['encoded_polyline'];
            $best['route_source'] = 'google_routes';
        } else {
            $shopData = [];
            foreach ($platformOffers as $offer) {
                if (!isset($shopData[$offer['shop_id']])) {
                    $shopData[$offer['shop_id']] = ['offer' => $offer];
                }
            }
            $best['optimized_shop_order'] = $shopData === []
                ? []
                : self::nearestShopOrder(
                    $shopData,
                    $destinationLatitude,
                    $destinationLongitude
                );
            $best['optimized_shop_sequence'] = [];
            foreach ($best['optimized_shop_order'] as $shopId) {
                foreach ($platformOffers as $offer) {
                    if ((int)$offer['shop_id'] === $shopId) {
                        $best['optimized_shop_sequence'][] = (string)$offer['shop_name'];
                        break;
                    }
                }
            }
            $best['route_polyline'] = null;
            $best['route_source'] = 'straight_line_estimate';
        }
        if ($routeWarning !== null) {
            $best['route_warning'] = $routeWarning;
        }
        $best['route_points'] = self::routePoints(
            $platformOffers,
            $best['optimized_shop_order'],
            $destinationLatitude,
            $destinationLongitude
        );
        if ($best['route_polyline'] !== null) {
            $best['delivery_route_polyline'] = $best['route_polyline'];
            $best['delivery_route_distance_km'] = $best['route_distance_km'];
            $best['delivery_route_source'] = 'google_routes';
        } else {
            $best['delivery_route_warning'] = $routeWarning
                ?? 'Google Maps road routing is not configured; the map shows a straight-line estimate.';
            $best['delivery_route_polyline'] = null;
            $best['delivery_route_distance_km'] = null;
        }
        $best['evaluated_combinations'] = $evaluated;
        return $best;
    }

    private static function candidateIsBetter(
        array $candidate,
        ?array $current,
        array $settings
    ): bool {
        if ($current === null) {
            return true;
        }

        $scoreDifference = $candidate['optimization_score'] - $current['optimization_score'];
        if ($scoreDifference < -0.0001) {
            return true;
        }
        if (abs($scoreDifference) > 0.0001) {
            return false;
        }

        if ($candidate['shop_count'] !== $current['shop_count']) {
            $singleShopCandidate = $candidate['shop_count'] === 1 ? $candidate : $current;
            $multiShopCandidate = $candidate['shop_count'] === 1 ? $current : $candidate;
            if ($singleShopCandidate['total_cost']
                <= $multiShopCandidate['total_cost'] + $settings['small_cost_difference']) {
                return $candidate['shop_count'] === 1;
            }
        }

        if ($candidate['business_rule_penalty'] !== $current['business_rule_penalty']) {
            return $candidate['business_rule_penalty'] < $current['business_rule_penalty'];
        }

        return $candidate['total_cost'] < $current['total_cost'];
    }

    private static function googleRoute(
        array $offers,
        float $destinationLatitude,
        float $destinationLongitude
    ): ?array {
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
        $shopData = [];
        foreach ($shops as $shopId => $shop) {
            $shopData[$shopId] = ['offer' => $shop];
        }
        $shopOrder = self::nearestShopOrder($shopData, $destinationLatitude, $destinationLongitude);
        $shopSequence = [];
        foreach ($shopOrder as $shopId) {
            $shopSequence[] = $shops[$shopId]['shop_name'];
        }
        $routeOrder = array_reverse($shopOrder);
        $originShop = $shops[$routeOrder[0]];
        $customer = [
            'location' => [
                'latLng' => [
                    'latitude' => $destinationLatitude,
                    'longitude' => $destinationLongitude,
                ],
            ],
        ];
        $body = [
            'origin' => [
                'location' => [
                    'latLng' => [
                        'latitude' => $originShop['latitude'],
                        'longitude' => $originShop['longitude'],
                    ],
                ],
            ],
            'destination' => $customer,
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_AWARE',
        ];
        if (count($routeOrder) > 1) {
            $body['intermediates'] = [];
            foreach (array_slice($routeOrder, 1) as $shopId) {
                $shop = $shops[$shopId];
                $body['intermediates'][] = [
                    'location' => [
                        'latLng' => [
                            'latitude' => $shop['latitude'],
                            'longitude' => $shop['longitude'],
                        ],
                    ],
                ];
            }
        }
        try {
            $client = new \GuzzleHttp\Client(['connect_timeout' => 3, 'timeout' => 12]);
            $response = $client->post(
                'https://routes.googleapis.com/directions/v2:computeRoutes',
                [
                    'headers' => [
                        'X-Goog-Api-Key' => $apiKey,
                        'X-Goog-FieldMask' => 'routes.distanceMeters,routes.polyline.encodedPolyline',
                        'Content-Type' => 'application/json',
                    ],
                    'json' => $body,
                    'http_errors' => false,
                ]
            );
            $status = $response->getStatusCode();
            $responseBody = (string)$response->getBody();
            if ($status < 200 || $status >= 300) {
                $errorPayload = json_decode($responseBody, true);
                $providerStatus = is_array($errorPayload)
                    ? (string)($errorPayload['error']['status'] ?? 'unknown')
                    : 'unknown';
                $providerMessage = is_array($errorPayload)
                    ? (string)($errorPayload['error']['message'] ?? 'No provider message returned.')
                    : 'Google returned a non-JSON error response.';
                $providerMessage = substr(
                    preg_replace('/[\x00-\x1F\x7F]+/', ' ', strip_tags($providerMessage)) ?? '',
                    0,
                    300
                );
                error_log(
                    'Google Routes request failed; HTTP ' . $status
                    . ', status ' . $providerStatus . ': ' . $providerMessage
                );
                if ($status === 403) {
                    return ['route_error' => 'Google Maps denied road routing; the displayed route is a straight-line estimate.'];
                }
                if ($status === 429) {
                    return ['route_error' => 'Google Maps Routes quota or rate limit was reached; the displayed route is a straight-line estimate.'];
                }
                if ($status === 400) {
                    return ['route_error' => 'Google Maps rejected the road-route request; the displayed route is a straight-line estimate.'];
                }
                return ['route_error' => 'Google Maps road routing is unavailable; the displayed route is a straight-line estimate.'];
            }
            $payload = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\GuzzleHttp\Exception\GuzzleException $exception) {
            error_log('Google Routes request failed: ' . get_class($exception));
            return ['route_error' => 'Google Maps road routing is unavailable; the displayed route is a straight-line estimate.'];
        } catch (JsonException $exception) {
            error_log('Google Routes returned invalid JSON.');
            return ['route_error' => 'Google Maps returned an invalid road route; the displayed route is a straight-line estimate.'];
        }

        $route = $payload['routes'][0] ?? null;
        $encodedPolyline = $route['polyline']['encodedPolyline'] ?? null;
        if (!is_array($route) || !is_numeric($route['distanceMeters'] ?? null)
            || !is_string($encodedPolyline) || $encodedPolyline === '') {
            error_log('Google Routes response did not contain a usable route.');
            return ['route_error' => 'Google Maps did not return a usable road route; the displayed route is a straight-line estimate.'];
        }
        return [
            'distance_meters' => (float)$route['distanceMeters'],
            'shop_order' => $shopOrder,
            'shop_sequence' => $shopSequence,
            'encoded_polyline' => $encodedPolyline,
        ];
    }

    private static function estimatedRouteDistanceKm(
        array $shops,
        array $shopOrder,
        float $destinationLatitude,
        float $destinationLongitude
    ): float {
        $routeOrder = array_reverse($shopOrder);
        if ($routeOrder === []) {
            throw new RuntimeException('A delivery route requires at least one selected store.');
        }
        $distanceKm = 0.0;
        $latitude = (float)$shops[$routeOrder[0]]['offer']['latitude'];
        $longitude = (float)$shops[$routeOrder[0]]['offer']['longitude'];
        foreach (array_slice($routeOrder, 1) as $shopId) {
            $shop = $shops[$shopId]['offer'];
            $distanceKm += self::distanceKm(
                $latitude,
                $longitude,
                (float)$shop['latitude'],
                (float)$shop['longitude']
            );
            $latitude = (float)$shop['latitude'];
            $longitude = (float)$shop['longitude'];
        }

        return $distanceKm + self::distanceKm(
            $latitude,
            $longitude,
            $destinationLatitude,
            $destinationLongitude
        );
    }

    private static function nearestShopOrder(
        array $shops,
        float $destinationLatitude,
        float $destinationLongitude
    ): array {
        $remaining = array_fill_keys(array_keys($shops), true);
        $order = [];
        $latitude = $destinationLatitude;
        $longitude = $destinationLongitude;
        while ($remaining !== []) {
            $nearestShopId = null;
            $nearestDistance = null;
            foreach (array_keys($remaining) as $shopId) {
                $shop = $shops[$shopId]['offer'];
                $distance = self::distanceKm(
                    $latitude,
                    $longitude,
                    (float)$shop['latitude'],
                    (float)$shop['longitude']
                );
                if ($nearestDistance === null || $distance < $nearestDistance) {
                    $nearestDistance = $distance;
                    $nearestShopId = $shopId;
                }
            }
            if ($nearestShopId === null) {
                break;
            }
            $order[] = (int)$nearestShopId;
            $latitude = (float)$shops[$nearestShopId]['offer']['latitude'];
            $longitude = (float)$shops[$nearestShopId]['offer']['longitude'];
            unset($remaining[$nearestShopId]);
        }

        return $order;
    }

    private static function routePoints(
        array $offers,
        array $shopOrder,
        float $destinationLatitude,
        float $destinationLongitude
    ): array {
        $offersByShop = [];
        foreach ($offers as $offer) {
            $shopId = (int)$offer['shop_id'];
            if (!isset($offersByShop[$shopId])) {
                $offersByShop[$shopId] = $offer;
            }
        }
        $routeOrder = array_reverse($shopOrder);
        if (count($routeOrder) !== count($offersByShop)
            || count(array_unique($routeOrder)) !== count($offersByShop)
            || array_diff(array_keys($offersByShop), $routeOrder) !== []) {
            throw new RuntimeException('The optimized route does not include every selected store.');
        }
        $points = [];
        foreach ($routeOrder as $shopId) {
            $shop = $offersByShop[$shopId];
            $points[] = [
                'kind' => 'shop',
                'shop_id' => (int)$shopId,
                'name' => (string)$shop['shop_name'],
                'latitude' => (float)$shop['latitude'],
                'longitude' => (float)$shop['longitude'],
            ];
        }
        $points[] = [
            'kind' => 'customer',
            'name' => 'Delivery address',
            'latitude' => $destinationLatitude,
            'longitude' => $destinationLongitude,
        ];

        return $points;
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
