<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/StoreSelectionCriteria.php';
require_once __DIR__ . '/OrderOptimization.php';
require_once __DIR__ . '/CartOrderQuote.php';
require_once __DIR__ . '/StoreSelectionScorer.php';
require_once __DIR__ . '/ShopDeliverySettings.php';
require_once __DIR__ . '/ShopOrderPolicy.php';
require_once __DIR__ . '/ShopAvailability.php';
require_once __DIR__ . '/ShopPushNotifications.php';
require_once __DIR__ . '/CustomerInvoiceSchema.php';
require_once __DIR__ . '/../Maps/TrackingService.php';

final class CustomerOrderService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
        ShopDeliverySettings::ensureSchema($this->db);
        CustomerInvoiceSchema::ensureSchema($this->db);
        // The native-prepared path leaves this multi-statement PostgreSQL transaction aborted.
        $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    }

    public function placeFromCart(
        int $customerId,
        int $addressId,
        string $checkoutToken,
        array $deliveryQuote
    ): string
    {
        if ($customerId < 1 || $addressId < 1 || !preg_match('/^[a-f0-9]{64}$/', $checkoutToken)) {
            throw new InvalidArgumentException('Choose a valid delivery address and try placing the order again.');
        }

        if ((int)($deliveryQuote['customer_id'] ?? 0) !== $customerId
            || (int)($deliveryQuote['address_id'] ?? 0) !== $addressId
            || !is_int($deliveryQuote['created_at'] ?? null)
            || time() - $deliveryQuote['created_at'] > 600
            || time() < $deliveryQuote['created_at']
            || !is_string($deliveryQuote['cart_fingerprint'] ?? null)
            || !is_string($deliveryQuote['address_fingerprint'] ?? null)
            || !is_string($deliveryQuote['settings_fingerprint'] ?? null)) {
            throw new InvalidArgumentException('Your delivery plan expired. Refresh the cart before placing the order.');
        }
        $this->db->beginTransaction();
        $stage = 'locking this checkout request';
        try {
            $stage = 'locking delivery policy settings';
            $this->db->query(
                'SELECT setting_key FROM shop_order_policy_settings
                 ORDER BY setting_key FOR SHARE'
            )->fetchAll(PDO::FETCH_COLUMN);
            $shopOrderPolicy = ShopOrderPolicy::get($this->db);
            $this->db->query(
                'SELECT setting_key FROM order_optimization_settings
                 ORDER BY setting_key FOR SHARE'
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->db->query(
                'SELECT setting_key FROM store_selection_settings
                 ORDER BY setting_key FOR SHARE'
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->db->query(
                'SELECT criterion_key FROM store_selection_criteria
                 ORDER BY criterion_key FOR SHARE'
            )->fetchAll(PDO::FETCH_COLUMN);
            $selection = StoreSelectionCriteria::get($this->db);
            $optimizationSettings = OrderOptimization::settings($this->db);
            if (!hash_equals(
                $deliveryQuote['settings_fingerprint'],
            CartOrderQuote::settingsFingerprint(
                $optimizationSettings,
                $selection['settings'],
                $selection['criteria_weights']
            )
            )) {
                throw new InvalidArgumentException('Your delivery plan or prices changed. Refresh the cart before placing the order.');
            }

            $requestLock = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $requestLock->execute(['customer-order:' . $checkoutToken]);
            $requestLock->fetchColumn();
            $requestLock->closeCursor();

            $existingOrder = $this->db->prepare(
                'SELECT order_reference
                 FROM customer_orders
                 WHERE customer_id = ? AND checkout_token = ?'
            );
            $existingOrder->execute([$customerId, $checkoutToken]);
            $existingReference = $existingOrder->fetchColumn();
            $existingOrder->closeCursor();
            if ($existingReference !== false) {
                $this->db->commit();
                return (string)$existingReference;
            }

            $stage = 'validating the delivery address';
            $addressStatement = $this->db->prepare(
                'SELECT recipient_name, phone, address_line1, address_line2, landmark,
                        city, state, pincode, country, latitude, longitude
                 FROM cust_address
                 WHERE id = ? AND customer_id = ?
                 FOR SHARE'
            );
            $addressStatement->execute([$addressId, $customerId]);
            $address = $addressStatement->fetch(PDO::FETCH_ASSOC);
            $addressStatement->closeCursor();
            if (!$address) {
                throw new InvalidArgumentException('The selected delivery address is no longer available.');
            }
            if (!hash_equals(
                $deliveryQuote['address_fingerprint'],
                hash('sha256', json_encode($address, JSON_THROW_ON_ERROR))
            )) {
                throw new InvalidArgumentException('Your delivery address changed after the route was calculated. Refresh the cart.');
            }
            if (!self::validCoordinate($address['latitude'] ?? null, -90, 90)
                || !self::validCoordinate($address['longitude'] ?? null, -180, 180)) {
                throw new InvalidArgumentException('Update this saved address with a map location before ordering.');
            }

            $stage = 'locking the cart';
            $cartStatement = $this->db->prepare(
                'SELECT id, product_id, shop_id, selected_offer_product_id,
                        customer_selected_shop_id, quantity
                 FROM cart_items
                 WHERE customer_id = ?
                 ORDER BY id
                 FOR UPDATE'
            );
            $cartStatement->execute([$customerId]);
            $cartItems = $cartStatement->fetchAll(PDO::FETCH_ASSOC);
            $cartStatement->closeCursor();
            if ($cartItems === []) {
                throw new InvalidArgumentException('Your cart is empty.');
            }
            if (!hash_equals(
                $deliveryQuote['cart_fingerprint'],
                CartOrderQuote::cartFingerprint($cartItems)
            )) {
                throw new InvalidArgumentException('Your cart changed after the delivery plan was calculated. Refresh the cart.');
            }

            $quotedOffers = [];
            foreach ($deliveryQuote['offers'] ?? [] as $quotedOffer) {
                if (!is_array($quotedOffer)
                    || !isset($quotedOffer['cart_product_id'], $quotedOffer['cart_row_id'])
                    || isset($quotedOffers[(int)$quotedOffer['cart_product_id']])) {
                    throw new InvalidArgumentException('The delivery plan is invalid. Refresh the cart.');
                }
                $quotedOffers[(int)$quotedOffer['cart_product_id']] = $quotedOffer;
            }
            if (count($quotedOffers) !== count($cartItems)) {
                throw new InvalidArgumentException('The delivery plan is missing a cart item. Refresh the cart.');
            }

            $baseProductStatement = $this->db->prepare(
                'SELECT catalog_product_id, product_type, unit, variant_attributes::text AS variant_attributes
                 FROM products
                 WHERE id = ? AND shop_id = ?
                 FOR SHARE'
            );
            $offerStatement = $this->db->prepare(
                'SELECT p.id, p.shop_id, p.catalog_product_id, p.product_type,
                        p.name, p.price, p.packaging_charge_enabled, p.packaging_charge,
                        p.purchase_price, p.unit, p.stock_quantity, p.is_active,
                        p.hsn_code, p.hsn_description, p.gst_rate,
                        p.return_replacement_policy, p.return_replacement_window_days,
                        s.name AS shop_name, s.is_active AS shop_is_active,
                        s.is_online, s.latitude, s.longitude, s.delivery_mode,
                        s.delivery_fee, s.free_delivery_above, s.min_order_amount,
                        s.delivery_radius_km,
                        ' . ShopAvailability::presenceSql('s') . ' AS shop_has_recent_presence
                 FROM products AS p
                 JOIN shops AS s ON s.id = p.shop_id
                 WHERE p.id = ?
                   AND p.variant_attributes = CAST(? AS JSONB)
                 FOR UPDATE OF p, s'
            );

            $stage = 'validating cart products and pickup stores';
            $orderLines = [];
            $shopIds = [];
            $cartRowIds = [];
            $currentShopGrossProfits = [];
            $deliveryModeByShopId = [];
            $subtotal = 0.0;
            $packagingChargesTotal = 0.0;
            foreach ($cartItems as $cartItem) {
                $quantity = (int)$cartItem['quantity'];
                $cartRowIds[] = (int)$cartItem['id'];
                $quotedOffer = $quotedOffers[(int)$cartItem['product_id']] ?? null;
                if (!$quotedOffer
                    || (int)$quotedOffer['cart_row_id'] !== (int)$cartItem['id']
                    || (int)$quotedOffer['cart_product_id'] !== (int)$cartItem['product_id']) {
                    throw new InvalidArgumentException('The delivery plan no longer matches your cart. Refresh the cart.');
                }
                $baseProductStatement->execute([
                    (int)$cartItem['product_id'],
                    (int)$cartItem['shop_id'],
                ]);
                $baseProduct = $baseProductStatement->fetch(PDO::FETCH_ASSOC);
                $baseProductStatement->closeCursor();
                if (!$baseProduct) {
                    throw new InvalidArgumentException('A cart product is no longer available. Refresh your cart and try again.');
                }

                $offerId = filter_var($quotedOffer['product_id'] ?? null, FILTER_VALIDATE_INT);
                if ($offerId === false || $offerId < 1) {
                    throw new InvalidArgumentException('The delivery plan has an invalid store offer. Refresh the cart.');
                }
                $offerStatement->execute([$offerId, $baseProduct['variant_attributes']]);
                $offer = $offerStatement->fetch(PDO::FETCH_ASSOC);
                $offerStatement->closeCursor();
                if (!$offer
                    || !self::databaseBoolean($offer['is_active'])
                    || !self::databaseBoolean($offer['shop_is_active'])
                    || !self::databaseBoolean($offer['is_online'])
                    || !ShopAvailability::isDatabaseTrue($offer['shop_has_recent_presence'])
                    || (int)$offer['stock_quantity'] < $quantity) {
                    throw new InvalidArgumentException('A selected store offer is no longer available in the requested quantity.');
                }
                if ((int)$offer['catalog_product_id'] !== (int)$baseProduct['catalog_product_id']
                    || self::normalizeVariant($offer['product_type']) !== self::normalizeVariant($baseProduct['product_type'])
                    || self::normalizeVariant($offer['unit']) !== self::normalizeVariant($baseProduct['unit'])) {
                    throw new InvalidArgumentException('A selected store offer no longer matches its cart product. Refresh your cart and try again.');
                }
                if (!self::validCoordinate($offer['latitude'], -90, 90)
                    || !self::validCoordinate($offer['longitude'], -180, 180)) {
                    throw new InvalidArgumentException('A selected pickup store is missing its map location and cannot be dispatched.');
                }
                $shopId = (int)$offer['shop_id'];
                $deliveryMode = (string)($offer['delivery_mode'] ?? 'buddydukaan');
                if (!in_array($deliveryMode, ['buddydukaan', 'self_delivery'], true)) {
                    throw new InvalidArgumentException('A selected store has an invalid delivery method.');
                }
                if ((string)($quotedOffer['delivery_mode'] ?? '') !== $deliveryMode) {
                    throw new InvalidArgumentException('A store delivery method changed. Refresh the delivery plan.');
                }
                if ($deliveryMode === 'self_delivery'
                    && (int)($cartItem['customer_selected_shop_id'] ?? 0) !== $shopId) {
                    throw new InvalidArgumentException('A shop-delivery store must be explicitly selected by the customer.');
                }
                if ($deliveryMode === 'self_delivery'
                    && self::distanceKm(
                        (float)$address['latitude'],
                        (float)$address['longitude'],
                        (float)$offer['latitude'],
                        (float)$offer['longitude']
                    ) > (float)$offer['delivery_radius_km']) {
                    throw new InvalidArgumentException('A shop-delivery store is outside its configured delivery radius.');
                }

                $productId = (int)$offer['id'];
                $deliveryModeByShopId[$shopId] = $deliveryMode;
                $unitPrice = round((float)$offer['price'], 2);
                $packagingCharge = self::databaseBoolean($offer['packaging_charge_enabled'])
                    ? round((float)$offer['packaging_charge'], 2)
                    : 0.0;
                if (abs($unitPrice - (float)($quotedOffer['price'] ?? -1)) > 0.009
                    || abs($packagingCharge - (float)($quotedOffer['packaging_charge'] ?? -1)) > 0.009
                    || abs((float)$offer['latitude'] - (float)($quotedOffer['latitude'] ?? 999)) > 0.000001
                    || abs((float)$offer['longitude'] - (float)($quotedOffer['longitude'] ?? 999)) > 0.000001
                    || (string)$offer['shop_name'] !== (string)($quotedOffer['shop_name'] ?? '')
                    || (string)$offer['name'] !== (string)($quotedOffer['product_name'] ?? '')
                    || (int)$offer['stock_quantity'] < $quantity
                    || ($cartItem['customer_selected_shop_id'] !== null
                        && (int)$cartItem['customer_selected_shop_id'] !== $shopId)) {
                    throw new InvalidArgumentException('A store price, stock level, or preference changed. Refresh the delivery plan.');
                }
                $lineTotal = round(($unitPrice + $packagingCharge) * $quantity, 2);
                if (abs($lineTotal - (float)($quotedOffer['line_total'] ?? -1)) > 0.009) {
                    throw new InvalidArgumentException('A product total changed. Refresh the delivery plan.');
                }
                $subtotal = round($subtotal + $lineTotal, 2);
                $packagingChargesTotal = round(
                    $packagingChargesTotal + $packagingCharge * $quantity,
                    2
                );
                if ($deliveryMode === 'buddydukaan' && $offer['purchase_price'] !== null) {
                    $currentShopGrossProfits[$shopId] = ($currentShopGrossProfits[$shopId] ?? 0.0)
                        + max(0.0, ($unitPrice - (float)$offer['purchase_price']) * $quantity);
                } elseif ($deliveryMode === 'buddydukaan') {
                    $currentShopGrossProfits[$shopId] = $currentShopGrossProfits[$shopId] ?? 0.0;
                }
                $orderLines[] = [
                    'product_id' => $productId,
                    'shop_id' => $shopId,
                    'product_name' => (string)$offer['name'],
                    'shop_name' => (string)$offer['shop_name'],
                    'product_type' => (string)($offer['product_type'] ?? ''),
                    'unit' => (string)$offer['unit'],
                    'hsn_code' => $offer['hsn_code'] !== null ? (string)$offer['hsn_code'] : null,
                    'hsn_description' => $offer['hsn_description'] !== null
                        ? (string)$offer['hsn_description']
                        : null,
                    'gst_rate' => $offer['gst_rate'] !== null ? (float)$offer['gst_rate'] : null,
                    'return_replacement_policy' => (string)$offer['return_replacement_policy'],
                    'return_replacement_window_days' => $offer['return_replacement_window_days'] === null
                        ? null
                        : (int)$offer['return_replacement_window_days'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'packaging_charge' => $packagingCharge,
                    'line_total' => $lineTotal,
                    'delivery_mode' => $deliveryMode,
                    'delivery_fee' => (float)$offer['delivery_fee'],
                    'free_delivery_above' => (float)$offer['free_delivery_above'],
                    'min_order_amount' => (float)$offer['min_order_amount'],
                ];
                if (!in_array($shopId, $shopIds, true)) {
                    $shopIds[] = $shopId;
                }
            }

            if (count($shopIds) > 10) {
                throw new InvalidArgumentException('A delivery can include pickups from at most 10 stores.');
            }
            $platformShopIds = array_values(array_filter(
                $shopIds,
                static function (int $shopId) use ($deliveryModeByShopId): bool {
                    return $deliveryModeByShopId[$shopId] === 'buddydukaan';
                }
            ));
            $selfDeliveryShopIds = array_values(array_filter(
                $shopIds,
                static function (int $shopId) use ($deliveryModeByShopId): bool {
                    return $deliveryModeByShopId[$shopId] === 'self_delivery';
                }
            ));

            if (abs($subtotal - (float)($deliveryQuote['subtotal'] ?? -1)) > 0.009) {
                throw new InvalidArgumentException('The basket total changed. Refresh the delivery plan.');
            }
            if (abs($packagingChargesTotal - (float)($deliveryQuote['packaging_charges'] ?? -1)) > 0.009) {
                throw new InvalidArgumentException('The packaging charges changed. Refresh the delivery plan.');
            }
            $quotedGrossProfits = $deliveryQuote['shop_gross_profits'] ?? null;
            if (!is_array($quotedGrossProfits)) {
                throw new InvalidArgumentException('The delivery plan is missing shop contribution data.');
            }
            foreach ($shopIds as $shopId) {
                $quotedProfit = (float)($quotedGrossProfits[$shopId] ?? $quotedGrossProfits[(string)$shopId] ?? 0);
                if (abs(($currentShopGrossProfits[$shopId] ?? 0.0) - $quotedProfit) > 0.009) {
                    throw new InvalidArgumentException('A shop’s recorded purchase cost changed. Refresh the delivery plan.');
                }
            }

            $deliveryAddress = self::formatAddress($address);
            $deliveryFee = round((float)($deliveryQuote['delivery_fee'] ?? -1), 2);
            $handlingFee = round((float)($deliveryQuote['handling_fee'] ?? -1), 2);
            $platformFee = round((float)($deliveryQuote['platform_fee'] ?? -1), 2);
            $selectedStoreSurcharge = round((float)($deliveryQuote['selected_store_surcharge'] ?? -1), 2);
            $storeDeliveryFees = round((float)($deliveryQuote['store_delivery_fees'] ?? -1), 2);
            $driverPayout = round((float)($deliveryQuote['driver_payout'] ?? 0), 2);
            $shopkeeperContribution = round(
                (float)($deliveryQuote['shopkeeper_delivery_contribution'] ?? -1),
                2
            );
            $platformContribution = round(
                (float)($deliveryQuote['platform_delivery_contribution'] ?? -1),
                2
            );
            if (min($deliveryFee, $handlingFee, $platformFee, $selectedStoreSurcharge, $storeDeliveryFees) < 0
                || ($platformShopIds !== [] && $driverPayout < (float)$optimizationSettings['minimum_driver_payout'])
                || ($platformShopIds === [] && $driverPayout !== 0.0)
                || $shopkeeperContribution < 0
                || $platformContribution < 0) {
                throw new InvalidArgumentException('The delivery plan contains invalid charges. Refresh the cart.');
            }
            $total = round(
                $subtotal + $storeDeliveryFees + $deliveryFee + $handlingFee
                    + $platformFee + $selectedStoreSurcharge,
                2
            );
            if (abs($total - (float)($deliveryQuote['total'] ?? -1)) > 0.009
                || abs($driverPayout - $shopkeeperContribution - $platformContribution
                    - (float)($deliveryQuote['delivery_allocation']['customer_contribution'] ?? -1)) > 0.02) {
                throw new InvalidArgumentException('The delivery fee breakdown changed. Refresh the delivery plan.');
            }
            $optimizedShopOrder = array_map('intval', $deliveryQuote['optimized_shop_order'] ?? []);
            if (count($optimizedShopOrder) !== count($platformShopIds)
                || count(array_unique($optimizedShopOrder)) !== count($platformShopIds)
                || array_diff($optimizedShopOrder, $platformShopIds) !== []
                || array_diff($platformShopIds, $optimizedShopOrder) !== []) {
                throw new InvalidArgumentException('The delivery route no longer matches the selected stores. Refresh the cart.');
            }
            $quotedSelfDeliveryFees = $deliveryQuote['self_delivery_fees'] ?? null;
            if (!is_numeric($quotedSelfDeliveryFees)) {
                throw new InvalidArgumentException('The delivery plan is missing shop-delivery charges. Refresh the cart.');
            }
            $expectedSelfDeliveryFees = 0.0;
            $selfDeliveryFeesByShop = [];
            $selfDeliverySubtotalByShop = [];
            foreach ($orderLines as $line) {
                if ($line['delivery_mode'] === 'self_delivery') {
                    $selfDeliverySubtotalByShop[$line['shop_id']] =
                        ($selfDeliverySubtotalByShop[$line['shop_id']] ?? 0.0) + $line['line_total'];
                }
            }
            foreach ($selfDeliveryShopIds as $shopId) {
                $offer = null;
                foreach ($orderLines as $line) {
                    if ($line['shop_id'] === $shopId) {
                        $offer = $line;
                        break;
                    }
                }
                if (!$offer) {
                    throw new InvalidArgumentException('The shop-delivery plan is incomplete. Refresh the cart.');
                }
                if ($selfDeliverySubtotalByShop[$shopId] < (float)$offer['min_order_amount']) {
                    throw new InvalidArgumentException('A shop-delivery section is below its configured minimum order.');
                }
                $shopDeliveryFee = StoreSelectionScorer::storeDeliveryFee(
                    (float)$selfDeliverySubtotalByShop[$shopId],
                    (float)($offer['delivery_fee'] ?? 0),
                    (float)($offer['free_delivery_above'] ?? 0)
                );
                $selfDeliveryFeesByShop[$shopId] = round($shopDeliveryFee, 2);
                $expectedSelfDeliveryFees += $shopDeliveryFee;
            }
            if (abs($storeDeliveryFees - (float)$quotedSelfDeliveryFees) > 0.009
                || abs($storeDeliveryFees - $expectedSelfDeliveryFees) > 0.009) {
                throw new InvalidArgumentException('The shop-delivery charges changed. Refresh the cart.');
            }
            $allocation = $deliveryQuote['delivery_allocation'] ?? null;
            $shopContributions = is_array($allocation) && is_array($allocation['shop_contributions'] ?? null)
                ? $allocation['shop_contributions']
                : [];
            $shopContributionTotal = 0.0;
            foreach ($platformShopIds as $shopId) {
                $contribution = round((float)($shopContributions[$shopId] ?? $shopContributions[(string)$shopId] ?? 0), 2);
                $profitCap = round(
                    ($currentShopGrossProfits[$shopId] ?? 0.0)
                    * (float)$optimizationSettings['shopkeeper_profit_contribution_percent'] / 100,
                    2
                );
                if ($contribution < 0 || $contribution > $profitCap + 0.009) {
                    throw new InvalidArgumentException('A shop contribution exceeds its recorded profit limit. Refresh the delivery plan.');
                }
                $shopContributionTotal += $contribution;
            }
            if (abs($shopContributionTotal - $shopkeeperContribution) > 0.009) {
                throw new InvalidArgumentException('The shop contribution breakdown changed. Refresh the delivery plan.');
            }
            $routeSnapshot = [
                'source' => (string)($deliveryQuote['route_source'] ?? ''),
                'polyline' => $deliveryQuote['route_polyline'] ?? null,
                'points' => $deliveryQuote['route_points'] ?? [],
                'shop_order' => $optimizedShopOrder,
                'shop_sequence' => $deliveryQuote['optimized_shop_sequence'] ?? [],
            ];
            $driverId = null;
            if ($platformShopIds !== []) {
                $stage = 'selecting an active delivery partner';
                $dispatchLock = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
                $dispatchLock->execute(['customer-order-driver-dispatch']);
                $dispatchLock->fetchColumn();
                $dispatchLock->closeCursor();
                $driverStatement = $this->db->query(
                    "SELECT person.id
                     FROM delivery_persons AS person
                     WHERE person.status = 'active'
                       AND person.email_verified_at IS NOT NULL
                     ORDER BY (
                         SELECT COUNT(*)
                         FROM delivery_tracking_sessions AS tracking
                         WHERE tracking.delivery_person_id = person.id
                           AND tracking.status IN ('assigned', 'picked_up', 'in_transit')
                     ), person.id
                     LIMIT 1
                     FOR UPDATE OF person"
                );
                $driverId = $driverStatement->fetchColumn();
                $driverStatement->closeCursor();
                if ($driverId === false) {
                    throw new DomainException('No active delivery partner is available right now. Please try again later.');
                }
                $driverId = (int)$driverId;
            }
            $orderReference = 'BDK-' . gmdate('ymd') . '-' . strtoupper(bin2hex(random_bytes(8)));

            $stage = 'saving the order';
            $insertOrder = $this->db->prepare(
                "INSERT INTO customer_orders
                    (order_reference, checkout_token, customer_id, delivery_person_id,
                     delivery_address_id, delivery_address, destination_latitude,
                     destination_longitude, delivery_state, delivery_recipient_name, delivery_phone,
                     subtotal, delivery_fee, store_delivery_fees,
                     platform_fee, total,
                     handling_fee, selected_store_surcharge, driver_payout,
                     shopkeeper_delivery_contribution, platform_delivery_contribution,
                     route_distance_km, optimized_route)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS JSONB))
                 RETURNING id"
            );
            $insertOrder->execute([
                $orderReference,
                $checkoutToken,
                $customerId,
                $driverId,
                $addressId,
                $deliveryAddress,
                $address['latitude'],
                $address['longitude'],
                (string)$address['state'],
                (string)($address['recipient_name'] ?? ''),
                (string)($address['phone'] ?? ''),
                $subtotal,
                $deliveryFee,
                $storeDeliveryFees,
                $platformFee,
                $total,
                $handlingFee,
                $selectedStoreSurcharge,
                $driverPayout,
                $shopkeeperContribution,
                $platformContribution,
                (float)($deliveryQuote['route_distance_km'] ?? 0),
                json_encode($routeSnapshot, JSON_THROW_ON_ERROR),
            ]);
            $orderId = (int)$insertOrder->fetchColumn();
            $insertOrder->closeCursor();

            $insertLine = $this->db->prepare(
                'INSERT INTO customer_order_items
                    (order_id, product_id, shop_id, product_name, shop_name,
                     product_type, unit, quantity, unit_price, packaging_charge, line_total, delivery_mode,
                     hsn_code, hsn_description, gst_rate,
                     return_replacement_policy_snapshot, return_replacement_window_days_snapshot,
                     return_replacement_policy_snapshot_captured)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, TRUE)'
            );
            $decreaseStock = $this->db->prepare(
                'UPDATE products
                 SET stock_quantity = stock_quantity - ?, updated_at = NOW()
                 WHERE id = ? AND stock_quantity >= ?'
            );
            $stage = 'reserving stock and saving order items';
            foreach ($orderLines as $line) {
                $decreaseStock->execute([
                    $line['quantity'],
                    $line['product_id'],
                    $line['quantity'],
                ]);
                $stockUpdated = $decreaseStock->rowCount() === 1;
                $decreaseStock->closeCursor();
                if (!$stockUpdated) {
                    throw new InvalidArgumentException('A selected product just ran out of stock. Refresh your cart and try again.');
                }
                $insertLine->execute([
                    $orderId,
                    $line['product_id'],
                    $line['shop_id'],
                    $line['product_name'],
                    $line['shop_name'],
                    $line['product_type'],
                    $line['unit'],
                    $line['quantity'],
                    $line['unit_price'],
                    $line['packaging_charge'],
                    $line['line_total'],
                    $line['delivery_mode'],
                    $line['hsn_code'],
                    $line['hsn_description'],
                    $line['gst_rate'],
                    $line['return_replacement_policy'],
                    $line['return_replacement_window_days'],
                ]);
                $insertLine->closeCursor();
            }

            $shopNameById = [];
            foreach ($orderLines as $line) {
                $shopNameById[$line['shop_id']] = $line['shop_name'];
            }
            $insertAllocation = $this->db->prepare(
                'INSERT INTO customer_order_shop_allocations
                    (order_id, shop_id, shop_name, pickup_order,
                     estimated_gross_profit, delivery_contribution, store_delivery_fee,
                     customer_selected, delivery_mode, shop_accept_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?,
                         NOW() + (? * INTERVAL \'1 minute\'))'
            );
            $selectedShopIds = [];
            foreach ($cartItems as $cartItem) {
                if ($cartItem['customer_selected_shop_id'] !== null) {
                    $selectedShopIds[(int)$cartItem['customer_selected_shop_id']] = true;
                }
            }
            $stage = 'saving per-store delivery allocations';
            $allocationShopOrder = array_merge($optimizedShopOrder, $selfDeliveryShopIds);
            foreach ($allocationShopOrder as $index => $shopId) {
                $insertAllocation->execute([
                    $orderId,
                    $shopId,
                    $shopNameById[$shopId],
                    $index + 1,
                    round((float)($currentShopGrossProfits[$shopId] ?? 0.0), 2),
                    round((float)($shopContributions[$shopId] ?? $shopContributions[(string)$shopId] ?? 0), 2),
                    $selfDeliveryFeesByShop[$shopId] ?? 0.0,
                    isset($selectedShopIds[$shopId]) ? 'true' : 'false',
                    $deliveryModeByShopId[$shopId],
                    $shopOrderPolicy['acceptance_deadline_minutes'],
                ]);
                $insertAllocation->closeCursor();
            }

            if ($platformShopIds !== []) {
                $stage = 'creating the delivery assignment';
                (new TrackingService())->createTrackingForOrder(
                    $orderReference,
                    $customerId,
                    (int)$driverId,
                    $optimizedShopOrder,
                    $addressId
                );
            }

            $stage = 'clearing ordered cart items';
            $placeholders = implode(', ', array_fill(0, count($cartRowIds), '?'));
            $deleteCart = $this->db->prepare(
                "DELETE FROM cart_items
                 WHERE customer_id = ? AND id IN ({$placeholders})"
            );
            $deleteCart->execute(array_merge([$customerId], $cartRowIds));
            $deletedCartRows = $deleteCart->rowCount();
            $deleteCart->closeCursor();
            if ($deletedCartRows !== count($cartRowIds)) {
                throw new RuntimeException('The cart changed while the order was being placed.');
            }

            $stage = 'committing the order';
            $this->db->commit();
            try {
                ShopPushNotifications::sendOrderNotifications($this->db, $orderReference);
            } catch (Throwable $notificationException) {
                error_log('Shop push notification dispatch failed after order commit: ' . $notificationException->getMessage());
            }
            return $orderReference;
        } catch (Throwable $exception) {
            error_log('Customer order failed at stage "' . $stage . '": ' . $exception->getMessage());
            if ($this->db->inTransaction()) {
                try {
                    $this->db->rollBack();
                } catch (Throwable $rollbackException) {
                    error_log('Customer order rollback failed: ' . $rollbackException->getMessage());
                }
            }
            if ($exception instanceof PDOException) {
                throw new RuntimeException(
                    'Database error while ' . $stage . ': ' . $exception->getMessage(),
                    0,
                    $exception
                );
            }
            throw $exception;
        }
    }

    private static function databaseBoolean($value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private static function normalizeVariant($value): string
    {
        return strtolower(trim((string)$value));
    }

    private static function distanceKm(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $earthRadiusKm = 6371.0;
        $latitudeDelta = deg2rad($latitudeB - $latitudeA);
        $longitudeDelta = deg2rad($longitudeB - $longitudeA);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitudeA))
                * cos(deg2rad($latitudeB))
                * sin($longitudeDelta / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    }

    private static function validCoordinate($value, float $minimum, float $maximum): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        $coordinate = (float)$value;
        return is_finite($coordinate) && $coordinate >= $minimum && $coordinate <= $maximum;
    }

    private static function formatAddress(array $address): string
    {
        $parts = [
            $address['address_line1'] ?? '',
            $address['address_line2'] ?? '',
            $address['landmark'] ?? '',
            $address['city'] ?? '',
            $address['state'] ?? '',
            $address['pincode'] ?? '',
            $address['country'] ?? '',
        ];
        $parts = array_filter(
            array_map('trim', $parts),
            static function (string $part): bool {
                return $part !== '';
            }
        );

        return implode(', ', $parts);
    }
}
