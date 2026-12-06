<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/StoreSelectionCriteria.php';
require_once __DIR__ . '/../Maps/TrackingService.php';

final class CustomerOrderService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
        // The native-prepared path leaves this multi-statement PostgreSQL transaction aborted.
        $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    }

    public function placeFromCart(int $customerId, int $addressId, string $checkoutToken): string
    {
        if ($customerId < 1 || $addressId < 1 || !preg_match('/^[a-f0-9]{64}$/', $checkoutToken)) {
            throw new InvalidArgumentException('Choose a valid delivery address and try placing the order again.');
        }

        $selection = StoreSelectionCriteria::get($this->db);
        $this->db->beginTransaction();
        $stage = 'locking this checkout request';
        try {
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
            if (!self::validCoordinate($address['latitude'] ?? null, -90, 90)
                || !self::validCoordinate($address['longitude'] ?? null, -180, 180)) {
                throw new InvalidArgumentException('Update this saved address with a map location before ordering.');
            }

            $stage = 'locking the cart';
            $cartStatement = $this->db->prepare(
                'SELECT id, product_id, shop_id, selected_offer_product_id, quantity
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

            $baseProductStatement = $this->db->prepare(
                'SELECT catalog_product_id, product_type, unit
                 FROM products
                 WHERE id = ? AND shop_id = ?
                 FOR SHARE'
            );
            $offerStatement = $this->db->prepare(
                'SELECT p.id, p.shop_id, p.catalog_product_id, p.product_type,
                        p.name, p.price, p.unit, p.stock_quantity, p.is_active,
                        s.name AS shop_name, s.is_active AS shop_is_active,
                        s.is_online, s.latitude, s.longitude
                 FROM products AS p
                 JOIN shops AS s ON s.id = p.shop_id
                 WHERE p.id = ?
                 FOR UPDATE OF p, s'
            );

            $stage = 'validating cart products and pickup stores';
            $orderLines = [];
            $shopIds = [];
            $cartRowIds = [];
            $subtotal = 0.0;
            foreach ($cartItems as $cartItem) {
                $quantity = (int)$cartItem['quantity'];
                $cartRowIds[] = (int)$cartItem['id'];
                $baseProductStatement->execute([
                    (int)$cartItem['product_id'],
                    (int)$cartItem['shop_id'],
                ]);
                $baseProduct = $baseProductStatement->fetch(PDO::FETCH_ASSOC);
                $baseProductStatement->closeCursor();
                if (!$baseProduct) {
                    throw new InvalidArgumentException('A cart product is no longer available. Refresh your cart and try again.');
                }

                $offerId = filter_var($cartItem['selected_offer_product_id'], FILTER_VALIDATE_INT);
                if ($offerId === false || $offerId < 1) {
                    throw new InvalidArgumentException('Choose an available store offer for every product before ordering.');
                }
                $offerStatement->execute([$offerId]);
                $offer = $offerStatement->fetch(PDO::FETCH_ASSOC);
                $offerStatement->closeCursor();
                if (!$offer
                    || !self::databaseBoolean($offer['is_active'])
                    || !self::databaseBoolean($offer['shop_is_active'])
                    || !self::databaseBoolean($offer['is_online'])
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

                $productId = (int)$offer['id'];
                $shopId = (int)$offer['shop_id'];
                $unitPrice = round((float)$offer['price'], 2);
                $lineTotal = round($unitPrice * $quantity, 2);
                $subtotal = round($subtotal + $lineTotal, 2);
                $orderLines[] = [
                    'product_id' => $productId,
                    'shop_id' => $shopId,
                    'product_name' => (string)$offer['name'],
                    'shop_name' => (string)$offer['shop_name'],
                    'product_type' => (string)($offer['product_type'] ?? ''),
                    'unit' => (string)$offer['unit'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
                if (!in_array($shopId, $shopIds, true)) {
                    $shopIds[] = $shopId;
                }
            }

            if (count($shopIds) > 10) {
                throw new InvalidArgumentException('A delivery can include pickups from at most 10 stores.');
            }

            $deliveryAddress = self::formatAddress($address);
            $deliveryFee = round((float)$selection['settings']['standard_delivery_fee'], 2);
            $platformFee = round((float)$selection['settings']['platform_fee'], 2);
            $total = round($subtotal + $deliveryFee + $platformFee, 2);
            $orderReference = 'BDK-' . gmdate('ymd') . '-' . strtoupper(bin2hex(random_bytes(8)));

            $stage = 'saving the order';
            $insertOrder = $this->db->prepare(
                "INSERT INTO customer_orders
                    (order_reference, checkout_token, customer_id, delivery_person_id,
                     delivery_address_id, delivery_address, destination_latitude,
                     destination_longitude, subtotal, delivery_fee, platform_fee, total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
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
                $subtotal,
                $deliveryFee,
                $platformFee,
                $total,
            ]);
            $orderId = (int)$insertOrder->fetchColumn();
            $insertOrder->closeCursor();

            $insertLine = $this->db->prepare(
                'INSERT INTO customer_order_items
                    (order_id, product_id, shop_id, product_name, shop_name,
                     product_type, unit, quantity, unit_price, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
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
                    $line['line_total'],
                ]);
                $insertLine->closeCursor();
            }

            $stage = 'creating the delivery assignment';
            (new TrackingService())->createTrackingForOrder(
                $orderReference,
                $customerId,
                $driverId,
                $shopIds,
                $addressId
            );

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
