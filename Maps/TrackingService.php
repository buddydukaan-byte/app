<?php

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/CustomerPushNotifications.php';
require_once __DIR__ . '/../src/DeliveryInstructionsService.php';

final class TrackingService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function createTrackingForOrder(
        string $orderReference,
        int $customerId,
        int $deliveryPersonId,
        array $shopIds,
        int $addressId
    ): int {
        $orderReference = trim($orderReference);
        if ($orderReference === '' || strlen($orderReference) > 100
            || $customerId < 1 || $deliveryPersonId < 1 || $addressId < 1
            || $shopIds === [] || count($shopIds) > 10) {
            throw new InvalidArgumentException('Valid order, customer, delivery person, pickup stores, and address details are required.');
        }
        foreach ($shopIds as $index => $shopId) {
            $validatedShopId = filter_var($shopId, FILTER_VALIDATE_INT);
            if ($validatedShopId === false || $validatedShopId < 1) {
                throw new InvalidArgumentException('Every pickup store must have a valid identifier.');
            }
            $shopIds[$index] = $validatedShopId;
        }
        $shopIds = array_values(array_unique($shopIds));

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $lockOrder = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lockOrder->execute(['delivery-tracking:' . $orderReference]);
            $lockOrder->fetchColumn();
            $lockOrder->closeCursor();
            $existingStatement = $this->db->prepare(
                'SELECT id, customer_id, delivery_person_id
                 FROM delivery_tracking_sessions
                 WHERE order_reference = ?
                 FOR UPDATE'
            );
            $existingStatement->execute([$orderReference]);
            $existingTracking = $existingStatement->fetch();
            $existingStatement->closeCursor();
            if ($existingTracking) {
                if ((int)$existingTracking['customer_id'] !== $customerId
                    || (int)$existingTracking['delivery_person_id'] !== $deliveryPersonId) {
                    throw new InvalidArgumentException('This order already has a different tracking assignment.');
                }
                if ($ownsTransaction) {
                    $this->db->commit();
                }
                return (int)$existingTracking['id'];
            }

            $addressStatement = $this->db->prepare(
                'SELECT recipient_name, phone, address_line1, address_line2, landmark,
                        city, state, pincode, country, latitude, longitude
                 FROM cust_address
                 WHERE id = ? AND customer_id = ?
                 FOR SHARE'
            );
            $addressStatement->execute([$addressId, $customerId]);
            $address = $addressStatement->fetch();
            $addressStatement->closeCursor();
            if (!$address || $address['latitude'] === null || $address['longitude'] === null) {
                throw new InvalidArgumentException('The selected delivery address must belong to the customer and include coordinates.');
            }

            $shopStatement = $this->db->prepare(
                'SELECT id, name, address, city, state, pincode, latitude, longitude
                 FROM shops
                 WHERE id = ? AND is_active = TRUE
                 FOR SHARE'
            );
            $shopsById = [];
            $lockShopIds = $shopIds;
            sort($lockShopIds, SORT_NUMERIC);
            foreach ($lockShopIds as $shopId) {
                $shopStatement->execute([$shopId]);
                $shop = $shopStatement->fetch();
                $shopStatement->closeCursor();
                if (!$shop || $shop['latitude'] === null || $shop['longitude'] === null) {
                    throw new InvalidArgumentException('Every pickup store must be active and include coordinates.');
                }
                $shopsById[$shopId] = $shop;
            }

            $driverStatement = $this->db->prepare(
                "SELECT id FROM delivery_persons
                 WHERE id = ? AND status = 'active' AND email_verified_at IS NOT NULL
                 FOR SHARE"
            );
            $driverStatement->execute([$deliveryPersonId]);
            $driverExists = $driverStatement->fetchColumn() !== false;
            $driverStatement->closeCursor();
            if (!$driverExists) {
                throw new InvalidArgumentException('The assigned delivery person is not active.');
            }

            $deliveryAddress = $this->joinAddress([
                $address['address_line1'] ?? '',
                $address['address_line2'] ?? '',
                $address['landmark'] ?? '',
                $address['city'] ?? '',
                $address['state'] ?? '',
                $address['pincode'] ?? '',
                $address['country'] ?? '',
            ]);

            $latestDriverLocationStatement = $this->db->prepare(
                "SELECT driver_latitude, driver_longitude, driver_accuracy_meters,
                        driver_heading_degrees, driver_speed_mps, location_updated_at
                 FROM delivery_tracking_sessions
                 WHERE delivery_person_id = ?
                   AND status IN (
                       'assigned', 'going_to_shop', 'arrived_at_shop', 'collecting',
                       'picked_up', 'in_transit'
                   )
                   AND driver_latitude IS NOT NULL
                   AND location_updated_at >= NOW() - INTERVAL '2 minutes'
                 ORDER BY location_updated_at DESC, id DESC
                 LIMIT 1
                 FOR SHARE"
            );
            $latestDriverLocationStatement->execute([$deliveryPersonId]);
            $latestDriverLocation = $latestDriverLocationStatement->fetch(PDO::FETCH_ASSOC) ?: null;
            $latestDriverLocationStatement->closeCursor();

            $insert = $this->db->prepare(
                "INSERT INTO delivery_tracking_sessions
                    (order_reference, customer_id, delivery_person_id,
                     delivery_address, destination_latitude, destination_longitude,
                     driver_latitude, driver_longitude, driver_accuracy_meters,
                     driver_heading_degrees, driver_speed_mps, location_updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 RETURNING id"
            );
            $insert->execute([
                $orderReference,
                $customerId,
                $deliveryPersonId,
                $deliveryAddress,
                $address['latitude'],
                $address['longitude'],
                $latestDriverLocation['driver_latitude'] ?? null,
                $latestDriverLocation['driver_longitude'] ?? null,
                $latestDriverLocation['driver_accuracy_meters'] ?? null,
                $latestDriverLocation['driver_heading_degrees'] ?? null,
                $latestDriverLocation['driver_speed_mps'] ?? null,
                $latestDriverLocation['location_updated_at'] ?? null,
            ]);
            $trackingId = (int)$insert->fetchColumn();
            $insert->closeCursor();

            $insertStop = $this->db->prepare(
                "INSERT INTO delivery_tracking_stops
                    (tracking_session_id, shop_id, stop_order, store_name,
                     store_address, latitude, longitude)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($shopIds as $index => $shopId) {
                $shop = $shopsById[$shopId];
                $storeAddress = $this->joinAddress([
                    $shop['address'] ?? '',
                    $shop['city'] ?? '',
                    $shop['state'] ?? '',
                    $shop['pincode'] ?? '',
                ]);
                $insertStop->execute([
                    $trackingId,
                    $shopId,
                    $index + 1,
                    $shop['name'],
                    $storeAddress,
                    $shop['latitude'],
                    $shop['longitude'],
                ]);
                $insertStop->closeCursor();
            }

            $event = $this->db->prepare(
                "INSERT INTO delivery_tracking_events
                    (tracking_session_id, actor_type, from_status, to_status)
                 VALUES (?, 'system', NULL, 'pending_partner_acceptance')"
            );
            $event->execute([$trackingId]);
            $event->closeCursor();
            if ($ownsTransaction) {
                $this->db->commit();
            }

            return $trackingId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                try {
                    $this->db->rollBack();
                } catch (Throwable $rollbackException) {
                    error_log('Delivery tracking rollback failed: ' . $rollbackException->getMessage());
                }
            }
            throw $exception;
        }
    }

    public function getForCustomer(int $trackingId, int $customerId): ?array
    {
        if ($trackingId < 1 || $customerId < 1) {
            return null;
        }

        $statement = $this->db->query(
            'SELECT t.id, t.order_reference, t.status, t.delivery_address,
                    t.destination_latitude, t.destination_longitude,
                    t.driver_latitude, t.driver_longitude, t.driver_accuracy_meters,
                    t.driver_heading_degrees, t.driver_speed_mps, t.location_updated_at,
                    t.updated_at, d.full_name AS delivery_person_name, d.phone AS delivery_person_phone
             FROM delivery_tracking_sessions AS t
             JOIN delivery_persons AS d ON d.id = t.delivery_person_id
             WHERE t.id = ' . $trackingId . ' AND t.customer_id = ' . $customerId
        );
        $tracking = $statement->fetch();

        if (!$tracking) {
            return null;
        }
        $tracking = $this->normalizeCoordinates($tracking);
        try {
            $routeStatement = $this->db->query(
                'SELECT optimized_route
                 FROM customer_orders
                 WHERE order_reference = ' . $this->db->quote((string)$tracking['order_reference'])
            );
            $routeSnapshot = $routeStatement->fetchColumn();
            $routeStatement->closeCursor();
            if (is_string($routeSnapshot)) {
                $routeSnapshot = json_decode($routeSnapshot, true);
            }
            $tracking['optimized_route'] = is_array($routeSnapshot) ? $routeSnapshot : null;
        } catch (Throwable $routeException) {
            error_log('Customer route snapshot could not be loaded: ' . $routeException->getMessage());
            $tracking['optimized_route'] = null;
        }
        if (in_array($tracking['status'], ['pending_partner_acceptance', 'delivered'], true)) {
            $tracking['delivery_person_name'] = null;
            $tracking['delivery_person_phone'] = null;
        }
        $stops = $this->stopsForSessions([(int)$tracking['id']]);
        $tracking['stops'] = $stops[(int)$tracking['id']] ?? [];

        return $tracking;
    }

    public function feedbackStoresForCustomer(int $trackingId, int $customerId): array
    {
        if ($trackingId < 1 || $customerId < 1) {
            return [];
        }

        $statement = $this->db->prepare(
            'SELECT allocation.shop_id, allocation.shop_name
             FROM customer_order_shop_allocations AS allocation
             JOIN customer_orders AS orders ON orders.id = allocation.order_id
             JOIN delivery_tracking_sessions AS tracking
               ON tracking.order_reference = orders.order_reference
             WHERE tracking.id = ? AND tracking.customer_id = ? AND orders.customer_id = ?
             ORDER BY allocation.pickup_order'
        );
        $statement->execute([$trackingId, $customerId, $customerId]);
        $stores = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $store) {
            $stores[] = [
                'shop_id' => (int)$store['shop_id'],
                'store_name' => (string)$store['shop_name'],
            ];
        }
        $statement->closeCursor();
        return $stores;
    }

    public function activeForDriver(int $deliveryPersonId): array
    {
        $statement = $this->db->query(
            "SELECT tracking.id, tracking.order_reference, tracking.status, tracking.delivery_address,
                    tracking.destination_latitude, tracking.destination_longitude,
                    tracking.driver_latitude, tracking.driver_longitude,
                    tracking.driver_accuracy_meters, tracking.assigned_at,
                    tracking.driver_heading_degrees, tracking.driver_speed_mps,
                    tracking.location_updated_at,
                    COALESCE(orders.driver_payout, 0) AS driver_payout,
                    orders.optimized_route
             FROM delivery_tracking_sessions AS tracking
             LEFT JOIN customer_orders AS orders
               ON orders.order_reference = tracking.order_reference
             WHERE tracking.delivery_person_id = " . $deliveryPersonId . "
               AND tracking.status IN (
                   'pending_partner_acceptance', 'assigned',
                   'going_to_shop', 'arrived_at_shop', 'collecting',
                   'picked_up', 'in_transit'
               )
             ORDER BY tracking.assigned_at ASC, tracking.id ASC"
        );
        $assignments = array_map(
            fn(array $tracking): array => $this->normalizeCoordinates($tracking),
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
        if ($assignments === []) {
            return [];
        }

        $stops = $this->stopsForSessions(array_map(
            static fn(array $tracking): int => (int)$tracking['id'],
            $assignments
        ));
        $instructionsService = new DeliveryInstructionsService();
        foreach ($assignments as &$tracking) {
            $tracking['stops'] = $stops[(int)$tracking['id']] ?? [];
            $tracking['customer_instructions'] = $instructionsService->forDriver(
                (int)$tracking['id'],
                $deliveryPersonId
            );
        }
        unset($tracking);

        return $assignments;
    }

    public function dashboardDataForDriver(int $deliveryPersonId): array
    {
        if ($deliveryPersonId < 1) {
            throw new InvalidArgumentException('A valid delivery person is required.');
        }

        $completedTodayStatement = $this->db->prepare(
            "SELECT COUNT(*), COALESCE(SUM(orders.driver_payout), 0)
             FROM delivery_tracking_sessions AS tracking
             LEFT JOIN customer_orders AS orders
               ON orders.order_reference = tracking.order_reference
             WHERE tracking.delivery_person_id = ?
               AND tracking.status = 'delivered'
               AND tracking.delivered_at >= date_trunc('day', NOW())
               AND tracking.delivered_at < date_trunc('day', NOW()) + INTERVAL '1 day'"
        );
        $completedTodayStatement->execute([$deliveryPersonId]);
        $completedTodayRow = $completedTodayStatement->fetch(PDO::FETCH_NUM);
        $completedToday = (int)($completedTodayRow[0] ?? 0);
        $completedPayoutToday = (float)($completedTodayRow[1] ?? 0);

        $recentCompletedStatement = $this->db->prepare(
            "SELECT tracking.id, tracking.order_reference, tracking.delivery_address,
                tracking.delivered_at, COALESCE(orders.driver_payout, 0) AS driver_payout,
                feedback.rating AS feedback_rating, feedback.comment AS feedback_comment
             FROM delivery_tracking_sessions AS tracking
             LEFT JOIN customer_orders AS orders
               ON orders.order_reference = tracking.order_reference
         LEFT JOIN customer_order_feedback AS feedback
           ON feedback.order_reference = tracking.order_reference
          AND feedback.recipient_type = 'delivery_partner'
             WHERE tracking.delivery_person_id = ? AND tracking.status = 'delivered'
             ORDER BY tracking.delivered_at DESC, tracking.id DESC
             LIMIT 5"
        );
        $recentCompletedStatement->execute([$deliveryPersonId]);
        $recentCompleted = $recentCompletedStatement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($recentCompleted as &$delivery) {
            $delivery['id'] = (int)$delivery['id'];
        }
        unset($delivery);

        $activeAssignments = $this->activeForDriver($deliveryPersonId);

        return [
            'active_assignments' => $activeAssignments,
            'active_count' => count($activeAssignments),
            'completed_today' => $completedToday,
            'completed_payout_today' => $completedPayoutToday,
            'recent_completed' => $recentCompleted,
        ];
    }

    public function updateDriverLocation(
        int $trackingId,
        int $deliveryPersonId,
        float $latitude,
        float $longitude,
        ?float $accuracyMeters,
        ?float $headingDegrees,
        ?float $speedMetersPerSecond
    ): void {
        self::validateCoordinate($latitude, -90, 90, 'latitude');
        self::validateCoordinate($longitude, -180, 180, 'longitude');
        if ($trackingId < 1 || $deliveryPersonId < 1) {
            throw new InvalidArgumentException('A valid active delivery assignment is required.');
        }
        if ($accuracyMeters !== null && (!is_finite($accuracyMeters) || $accuracyMeters < 0 || $accuracyMeters > 10000)) {
            throw new InvalidArgumentException('The reported location accuracy is invalid.');
        }
        if ($headingDegrees !== null && (!is_finite($headingDegrees) || $headingDegrees < 0 || $headingDegrees > 360)) {
            throw new InvalidArgumentException('The reported direction is invalid.');
        }
        if ($speedMetersPerSecond !== null
            && (!is_finite($speedMetersPerSecond) || $speedMetersPerSecond < 0 || $speedMetersPerSecond > 100)) {
            throw new InvalidArgumentException('The reported speed is invalid.');
        }

        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare(
                "SELECT id
                 FROM delivery_tracking_sessions
                 WHERE id = ? AND delivery_person_id = ?
                   AND status IN (
                       'assigned', 'going_to_shop', 'arrived_at_shop', 'collecting',
                       'picked_up', 'in_transit'
                   )
                   AND (location_updated_at IS NULL
                        OR location_updated_at < NOW() - INTERVAL '5 seconds')
                 FOR UPDATE"
            );
            $lock->execute([$trackingId, $deliveryPersonId]);
            if ($lock->fetchColumn() === false) {
                throw new InvalidArgumentException('This tracking assignment is not active or an update was sent too soon.');
            }

            $update = $this->db->prepare(
                'UPDATE delivery_tracking_sessions
                 SET driver_latitude = ?, driver_longitude = ?,
                     driver_accuracy_meters = ?, driver_heading_degrees = ?,
                     driver_speed_mps = ?, location_updated_at = NOW(), updated_at = NOW()
                 WHERE id = ? AND delivery_person_id = ?'
            );
            $update->execute([
                $latitude,
                $longitude,
                $accuracyMeters,
                $headingDegrees,
                $speedMetersPerSecond,
                $trackingId,
                $deliveryPersonId,
            ]);

            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateStatus(int $trackingId, int $deliveryPersonId, string $nextStatus): void
    {
        $allowedTransitions = [
            'pending_partner_acceptance' => 'assigned',
            'assigned' => 'going_to_shop',
            'going_to_shop' => 'arrived_at_shop',
            'arrived_at_shop' => 'collecting',
            'picked_up' => 'in_transit',
            'in_transit' => 'delivered',
        ];
        if ($trackingId < 1 || $deliveryPersonId < 1
            || !in_array($nextStatus, [
                'assigned', 'going_to_shop', 'arrived_at_shop', 'collecting',
                'in_transit', 'delivered',
            ], true)) {
            throw new InvalidArgumentException('Choose a valid delivery status.');
        }

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                'SELECT status FROM delivery_tracking_sessions
                 WHERE id = ? AND delivery_person_id = ?
                 FOR UPDATE'
            );
            $find->execute([$trackingId, $deliveryPersonId]);
            $currentStatus = $find->fetchColumn();
            if ($currentStatus === false) {
                throw new InvalidArgumentException('That delivery status transition is not available.');
            }
            if ($currentStatus === $nextStatus) {
                $this->db->commit();
                return;
            }
            if (($allowedTransitions[$currentStatus] ?? null) !== $nextStatus) {
                throw new InvalidArgumentException('That delivery status transition is not available.');
            }

            $update = $this->db->prepare(
                'UPDATE delivery_tracking_sessions
                 SET status = ?, accepted_at = CASE WHEN ? = \'assigned\' THEN NOW() ELSE accepted_at END,
                     delivered_at = CASE WHEN ? = \'delivered\' THEN NOW() ELSE NULL END,
                     driver_latitude = CASE WHEN ? = \'delivered\' THEN NULL ELSE driver_latitude END,
                     driver_longitude = CASE WHEN ? = \'delivered\' THEN NULL ELSE driver_longitude END,
                     driver_accuracy_meters = CASE WHEN ? = \'delivered\' THEN NULL ELSE driver_accuracy_meters END,
                     driver_heading_degrees = CASE WHEN ? = \'delivered\' THEN NULL ELSE driver_heading_degrees END,
                     driver_speed_mps = CASE WHEN ? = \'delivered\' THEN NULL ELSE driver_speed_mps END,
                     location_updated_at = CASE WHEN ? = \'delivered\' THEN NULL ELSE location_updated_at END,
                     updated_at = NOW()
                 WHERE id = ? AND delivery_person_id = ?'
            );
            $update->execute([
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $nextStatus,
                $trackingId,
                $deliveryPersonId,
            ]);

            $event = $this->db->prepare(
                "INSERT INTO delivery_tracking_events
                    (tracking_session_id, actor_type, from_status, to_status)
                 VALUES (?, 'delivery_person', ?, ?)"
            );
            $event->execute([$trackingId, $currentStatus, $nextStatus]);
            $this->db->commit();

            $trackingReference = $this->db->prepare(
                'SELECT order_reference FROM delivery_tracking_sessions WHERE id = ?'
            );
            $trackingReference->execute([$trackingId]);
            $orderReference = $trackingReference->fetchColumn();
            $trackingReference->closeCursor();
            if (is_string($orderReference) && $orderReference !== '') {
                try {
                    CustomerPushNotifications::sendTrackingUpdate($this->db, $orderReference, $nextStatus);
                } catch (Throwable $notificationException) {
                    error_log('Customer tracking push failed: ' . $notificationException->getMessage());
                }
            }
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function completeNextPickup(int $trackingId, int $deliveryPersonId): void
    {
        if ($trackingId < 1 || $deliveryPersonId < 1) {
            throw new InvalidArgumentException('A valid active delivery assignment is required.');
        }

        $this->db->beginTransaction();
        try {
            $session = $this->db->prepare(
                "SELECT status FROM delivery_tracking_sessions
                 WHERE id = ? AND delivery_person_id = ? AND status = 'collecting'
                 FOR UPDATE"
            );
            $session->execute([$trackingId, $deliveryPersonId]);
            if ($session->fetchColumn() === false) {
                throw new InvalidArgumentException('This delivery is not waiting for a store pickup.');
            }

            $nextStop = $this->db->prepare(
                "SELECT id FROM delivery_tracking_stops
                 WHERE tracking_session_id = ? AND status = 'pending'
                 ORDER BY stop_order ASC
                 LIMIT 1
                 FOR UPDATE"
            );
            $nextStop->execute([$trackingId]);
            $stopId = $nextStop->fetchColumn();
            if ($stopId === false) {
                throw new InvalidArgumentException('There are no pending store pickups for this delivery.');
            }

            $completeStop = $this->db->prepare(
                "UPDATE delivery_tracking_stops
                 SET status = 'completed', completed_at = NOW()
                 WHERE id = ? AND status = 'pending'"
            );
            $completeStop->execute([$stopId]);

            $remaining = $this->db->prepare(
                "SELECT COUNT(*) FROM delivery_tracking_stops
                 WHERE tracking_session_id = ? AND status = 'pending'"
            );
            $remaining->execute([$trackingId]);
            $completedAllStops = (int)$remaining->fetchColumn() === 0;
            if ($completedAllStops) {
                $update = $this->db->prepare(
                    "UPDATE delivery_tracking_sessions
                     SET status = 'picked_up', updated_at = NOW()
                     WHERE id = ? AND status = 'collecting'"
                );
                $update->execute([$trackingId]);

                $event = $this->db->prepare(
                    "INSERT INTO delivery_tracking_events
                        (tracking_session_id, actor_type, from_status, to_status)
                     VALUES (?, 'delivery_person', 'collecting', 'picked_up')"
                );
                $event->execute([$trackingId]);
            }

            $this->db->commit();

            $trackingReference = $this->db->prepare(
                'SELECT order_reference FROM delivery_tracking_sessions WHERE id = ?'
            );
            $trackingReference->execute([$trackingId]);
            $orderReference = $trackingReference->fetchColumn();
            $trackingReference->closeCursor();
            if ($completedAllStops && is_string($orderReference) && $orderReference !== '') {
                try {
                    CustomerPushNotifications::sendTrackingUpdate($this->db, $orderReference, 'picked_up');
                } catch (Throwable $notificationException) {
                    error_log('Customer tracking push failed: ' . $notificationException->getMessage());
                }
            }
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function stopsForSessions(array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($sessionIds), '?'));
        $statement = $this->db->query(
            "SELECT id, tracking_session_id, shop_id, stop_order, store_name, store_address,
                    latitude, longitude, status, completed_at
             FROM delivery_tracking_stops
             WHERE tracking_session_id IN (" . implode(', ', $sessionIds) . ")
             ORDER BY tracking_session_id, stop_order"
        );
        $stopsBySession = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $stop) {
            $stop['id'] = (int)$stop['id'];
            $stop['tracking_session_id'] = (int)$stop['tracking_session_id'];
            $stop['shop_id'] = $stop['shop_id'] === null ? null : (int)$stop['shop_id'];
            $stop['stop_order'] = (int)$stop['stop_order'];
            $stop['latitude'] = (float)$stop['latitude'];
            $stop['longitude'] = (float)$stop['longitude'];
            $stopsBySession[$stop['tracking_session_id']][] = $stop;
        }

        return $stopsBySession;
    }

    private function joinAddress(array $parts): string
    {
        return implode(', ', array_values(array_filter(
            array_map(static fn($part): string => trim((string)$part), $parts),
            static fn(string $part): bool => $part !== ''
        )));
    }

    private function normalizeCoordinates(array $tracking): array
    {
        foreach ([
            'destination_latitude',
            'destination_longitude',
            'driver_latitude',
            'driver_longitude',
            'driver_accuracy_meters',
            'driver_heading_degrees',
            'driver_speed_mps',
        ] as $field) {
            $tracking[$field] = $tracking[$field] === null ? null : (float)$tracking[$field];
        }

        if (array_key_exists('optimized_route', $tracking)) {
            if (is_string($tracking['optimized_route'])) {
                $tracking['optimized_route'] = json_decode($tracking['optimized_route'], true);
            }
            if (!is_array($tracking['optimized_route'])) {
                $tracking['optimized_route'] = null;
            }
        }

        return $tracking;
    }

    private static function validateCoordinate(float $value, float $minimum, float $maximum, string $label): void
    {
        if (!is_finite($value) || $value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException('The reported ' . $label . ' is invalid.');
        }
    }
}
