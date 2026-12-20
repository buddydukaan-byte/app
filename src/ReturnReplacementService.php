<?php

require_once __DIR__ . '/Database.php';

final class ReturnReplacementDatabaseException extends RuntimeException
{
    public string $stage;
    public string $sqlState;

    public function __construct(string $stage, string $sqlState, Throwable $previous)
    {
        $this->stage = $stage;
        $this->sqlState = $sqlState;
        parent::__construct('Return/replacement database operation failed.', 0, $previous);
    }
}

final class ReturnReplacementService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public static function isWithinWindow(
        string $policy,
        ?int $windowDays,
        ?string $deliveredAt,
        ?DateTimeImmutable $now = null
    ): bool {
        if (self::allowedRequestTypes($policy) === []
            || $windowDays === null || $windowDays < 1
            || $deliveredAt === null || trim($deliveredAt) === '') {
            return false;
        }

        $deliveredTime = new DateTimeImmutable($deliveredAt, new DateTimeZone('UTC'));
        $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $now->getTimestamp() <= $deliveredTime->getTimestamp() + ($windowDays * 86400);
    }

    public static function allowedRequestTypes(string $policy): array
    {
        return match ($policy) {
            'return' => ['return'],
            'replacement' => ['replacement'],
            'both' => ['return', 'replacement'],
            default => [],
        };
    }

    public function customerOrder(int $customerId, int $orderId): ?array
    {
        $order = $this->deliveredOrder($customerId, $orderId);
        if ($order === null) {
            return null;
        }

        $order['items'] = $this->customerOrderItems($orderId);
        return $order;
    }

    public function customerRequestsForOrder(int $customerId, int $orderId): array
    {
        $statement = $this->db->prepare(
            'SELECT id, status, created_at
             FROM return_replacement_requests
             WHERE customer_id = ? AND order_id = ?
             ORDER BY created_at DESC, id DESC'
        );
        $statement->execute([$customerId, $orderId]);
        $requests = array_map(
            static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'status' => (string)$row['status'],
                    'created_at' => (string)$row['created_at'],
                ];
            },
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
        $statement->closeCursor();
        return $requests;
    }

    public function submitCustomerRequests(
        int $customerId,
        int $orderId,
        array $submittedItems,
        string $details
    ): array {
        $details = trim($details);
        if ($customerId < 1 || $orderId < 1) {
            throw new InvalidArgumentException('A valid delivered order is required.');
        }
        if (mb_strlen($details, 'UTF-8') < 10 || mb_strlen($details, 'UTF-8') > 1000) {
            throw new InvalidArgumentException('Describe the issue in 10 to 1000 characters.');
        }

        $order = $this->deliveredOrder($customerId, $orderId);
        if ($order === null) {
            throw new InvalidArgumentException('Return or replacement requests are available only for your delivered orders.');
        }

        $transactionStarted = false;
        $stage = 'preparing request statements';
        try {
            $lockOrderRequests = $this->prepareChecked(
                'SELECT pg_advisory_xact_lock(hashtext(?))',
                $stage
            );
            $orderItemsStatement = $this->prepareCustomerOrderItems($stage);
            $insertRequest = $this->prepareChecked(
                "INSERT INTO return_replacement_requests
                    (order_id, customer_id, shop_id, details)
                 VALUES (?, ?, ?, ?)
                 RETURNING id",
                $stage
            );
            $insertItem = $this->prepareChecked(
                'INSERT INTO return_replacement_request_items
                    (request_id, order_item_id, request_type, quantity)
                 VALUES (?, ?, ?, ?)',
                $stage
            );

            $stage = 'starting request transaction';
            $this->db->beginTransaction();
            $transactionStarted = true;
            $stage = 'serializing requests for this order';
            $this->executeChecked(
                $lockOrderRequests,
                ['return-replacement-order:' . $orderId],
                $stage
            );
            $lockOrderRequests->fetchColumn();
            $lockOrderRequests->closeCursor();

            $stage = 'loading item eligibility and reserved quantities';
            $availableItems = [];
            foreach ($this->fetchCustomerOrderItems($orderItemsStatement, $orderId, $stage) as $item) {
                $availableItems[(int)$item['id']] = $item;
            }

            $requestsByShop = [];
            foreach ($submittedItems as $submittedId => $selection) {
                if (!is_array($selection) || (string)($selection['selected'] ?? '') !== '1') {
                    continue;
                }
                $itemId = filter_var($submittedId, FILTER_VALIDATE_INT);
                $quantity = filter_var($selection['quantity'] ?? null, FILTER_VALIDATE_INT);
                if ($itemId === false || $itemId < 1 || !isset($availableItems[$itemId])) {
                    throw new InvalidArgumentException('A selected order item is invalid.');
                }

                $item = $availableItems[$itemId];
                $policy = (string)$item['return_replacement_policy_snapshot'];
                $allowedRequestTypes = self::allowedRequestTypes($policy);
                $requestType = $selection['request_type'] ?? null;
                if ($requestType === null && count($allowedRequestTypes) === 1) {
                    $requestType = $allowedRequestTypes[0];
                }
                if (!is_string($requestType) || !in_array($requestType, $allowedRequestTypes, true)) {
                    throw new InvalidArgumentException('Choose a return or replacement option allowed for each selected item.');
                }
                $availableQuantity = (int)$item['quantity'] - (int)$item['reserved_quantity'];
                if ($quantity === false || $quantity < 1 || $quantity > $availableQuantity) {
                    throw new InvalidArgumentException('Choose an available quantity for each selected item.');
                }
                if (!self::isWithinWindow(
                    $policy,
                    $item['return_replacement_window_days_snapshot'] === null
                        ? null
                        : (int)$item['return_replacement_window_days_snapshot'],
                    (string)$order['delivered_at']
                )) {
                    throw new InvalidArgumentException('One selected item is not eligible for a return or replacement now.');
                }

                $shopId = (int)$item['shop_id'];
                $requestsByShop[$shopId][] = [
                    'item_id' => $itemId,
                    'request_type' => $requestType,
                    'quantity' => (int)$quantity,
                ];
            }

            if ($requestsByShop === []) {
                throw new InvalidArgumentException('Select at least one eligible item.');
            }

            $requestIds = [];
            foreach ($requestsByShop as $shopId => $requestItems) {
                $stage = 'creating request header';
                $this->executeChecked(
                    $insertRequest,
                    [$orderId, $customerId, $shopId, $details],
                    $stage
                );
                $requestId = (int)$insertRequest->fetchColumn();
                $insertRequest->closeCursor();
                if ($requestId < 1) {
                    throw new RuntimeException('The return or replacement request could not be saved.');
                }
                $requestIds[] = $requestId;

                $stage = 'creating request items';
                foreach ($requestItems as $requestItem) {
                    $this->executeChecked(
                        $insertItem,
                        [
                            $requestId,
                            $requestItem['item_id'],
                            $requestItem['request_type'],
                            $requestItem['quantity'],
                        ],
                        $stage
                    );
                    $insertItem->closeCursor();
                }
            }

            $stage = 'committing requests';
            $this->db->commit();
            $transactionStarted = false;
            return $requestIds;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                try {
                    $this->db->rollBack();
                } catch (Throwable $rollbackException) {
                    error_log(
                        'Customer return/replacement rollback failed during ' . $stage . ': '
                        . $rollbackException
                    );
                }
            }
            if (!$exception instanceof InvalidArgumentException) {
                $sqlState = $exception instanceof ReturnReplacementDatabaseException
                    ? $exception->sqlState
                    : ($exception instanceof PDOException ? (string)$exception->getCode() : 'n/a');
                error_log(
                    'Customer return/replacement transaction failed during ' . $stage
                    . ' (SQLSTATE ' . $sqlState . '): ' . $exception
                );
            }
            if ($exception instanceof PDOException) {
                throw new ReturnReplacementDatabaseException(
                    $stage,
                    (string)$exception->getCode(),
                    $exception
                );
            }
            throw $exception;
        }
    }

    public function shopRequests(int $shopId, int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT request.id, request.order_id, request.customer_id, request.shop_id,
                    request.status, request.details, request.shop_response,
                    request.handoff_method, request.created_at, request.approved_at,
                    request.rejected_at, request.handoff_completed_at, request.completed_at,
                    orders.order_reference, orders.delivery_address,
                    orders.destination_latitude, orders.destination_longitude,
                    customer.full_name AS customer_name, customer.phone AS customer_phone,
                    item.id AS order_item_id, item.product_name, item.product_type,
                    item.unit, request_item.request_type, request_item.quantity
             FROM return_replacement_requests AS request
             JOIN shops AS shop ON shop.id = request.shop_id
             JOIN customer_orders AS orders ON orders.id = request.order_id
             JOIN customers AS customer ON customer.id = request.customer_id
             JOIN return_replacement_request_items AS request_item
               ON request_item.request_id = request.id
             JOIN customer_order_items AS item ON item.id = request_item.order_item_id
             WHERE request.shop_id = ? AND shop.user_id = ?
             ORDER BY request.created_at DESC, request.id DESC, item.id'
        );
        $statement->execute([$shopId, $userId]);

        $requests = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $requestId = (int)$row['id'];
            if (!isset($requests[$requestId])) {
                $requests[$requestId] = [
                    'id' => $requestId,
                    'order_id' => (int)$row['order_id'],
                    'customer_id' => (int)$row['customer_id'],
                    'status' => (string)$row['status'],
                    'details' => (string)$row['details'],
                    'shop_response' => $row['shop_response'] === null ? null : (string)$row['shop_response'],
                    'handoff_method' => $row['handoff_method'] === null ? null : (string)$row['handoff_method'],
                    'created_at' => (string)$row['created_at'],
                    'order_reference' => (string)$row['order_reference'],
                    'delivery_address' => (string)$row['delivery_address'],
                    'destination_latitude' => (string)$row['destination_latitude'],
                    'destination_longitude' => (string)$row['destination_longitude'],
                    'customer_name' => (string)($row['customer_name'] ?? 'Customer'),
                    'customer_phone' => (string)$row['customer_phone'],
                    'items' => [],
                ];
            }
            $requests[$requestId]['items'][] = [
                'name' => (string)$row['product_name'],
                'product_type' => (string)($row['product_type'] ?? ''),
                'unit' => (string)$row['unit'],
                'request_type' => (string)$row['request_type'],
                'quantity' => (int)$row['quantity'],
            ];
        }
        $statement->closeCursor();

        return array_values($requests);
    }

    public function customerRequest(int $requestId, int $customerId): ?array
    {
        $statement = $this->db->prepare(
            'SELECT request.id, request.order_id, request.status, request.details,
                    request.shop_response, request.handoff_method, request.created_at,
                    request.approved_at, request.rejected_at,
                    request.handoff_completed_at, request.completed_at,
                    orders.order_reference, orders.delivery_address,
                    orders.destination_latitude, orders.destination_longitude,
                    shop.name AS shop_name, shop.phone AS shop_phone, shop.address AS shop_address,
                    shop.latitude AS shop_latitude, shop.longitude AS shop_longitude
             FROM return_replacement_requests AS request
             JOIN customer_orders AS orders ON orders.id = request.order_id
             JOIN shops AS shop ON shop.id = request.shop_id
             WHERE request.id = ? AND request.customer_id = ?
             LIMIT 1'
        );
        $statement->execute([$requestId, $customerId]);
        $request = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (!$request) {
            return null;
        }

        $itemStatement = $this->db->prepare(
            'SELECT item.product_name, item.product_type, item.unit,
                    request_item.request_type, request_item.quantity
             FROM return_replacement_request_items AS request_item
             JOIN customer_order_items AS item ON item.id = request_item.order_item_id
             WHERE request_item.request_id = ?
             ORDER BY item.id'
        );
        $itemStatement->execute([$requestId]);
        $request['items'] = $itemStatement->fetchAll(PDO::FETCH_ASSOC);
        $itemStatement->closeCursor();
        return $request;
    }

    public function approveForShop(
        int $requestId,
        int $shopId,
        int $userId,
        string $handoffMethod
    ): void {
        if (!in_array($handoffMethod, ['customer_visits_shop', 'shopkeeper_visits_customer'], true)) {
            throw new InvalidArgumentException('Choose a valid handoff method.');
        }

        $this->changeRequestedStatus(
            $requestId,
            $shopId,
            $userId,
            'approved',
            $handoffMethod,
            null
        );
    }

    public function rejectForShop(
        int $requestId,
        int $shopId,
        int $userId,
        string $response
    ): void {
        $response = trim($response);
        if (mb_strlen($response, 'UTF-8') < 3 || mb_strlen($response, 'UTF-8') > 1000) {
            throw new InvalidArgumentException('Add a rejection explanation between 3 and 1000 characters.');
        }

        $this->changeRequestedStatus($requestId, $shopId, $userId, 'rejected', null, $response);
    }

    private function changeRequestedStatus(
        int $requestId,
        int $shopId,
        int $userId,
        string $nextStatus,
        ?string $handoffMethod,
        ?string $shopResponse
    ): void {
        if ($requestId < 1 || $shopId < 1 || $userId < 1) {
            throw new InvalidArgumentException('A valid shop request is required.');
        }

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                'SELECT request.status
                 FROM return_replacement_requests AS request
                 JOIN shops AS shop ON shop.id = request.shop_id
                 WHERE request.id = ? AND request.shop_id = ? AND shop.user_id = ?
                 FOR UPDATE OF request'
            );
            $find->execute([$requestId, $shopId, $userId]);
            $currentStatus = $find->fetchColumn();
            $find->closeCursor();
            if ($currentStatus !== 'requested') {
                throw new InvalidArgumentException('This request is no longer waiting for a shopkeeper decision.');
            }

            $update = $this->db->prepare(
                'UPDATE return_replacement_requests
                 SET status = ?, handoff_method = ?, shop_response = ?,
                     approved_at = CASE WHEN ? = \'approved\' THEN NOW() ELSE NULL END,
                     rejected_at = CASE WHEN ? = \'rejected\' THEN NOW() ELSE NULL END,
                     updated_at = NOW()
                 WHERE id = ?'
            );
            $update->execute([
                $nextStatus,
                $handoffMethod,
                $shopResponse,
                $nextStatus,
                $nextStatus,
                $requestId,
            ]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function markHandoffCompleteForShop(int $requestId, int $shopId, int $userId): void
    {
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                'SELECT request.status
                 FROM return_replacement_requests AS request
                 JOIN shops AS shop ON shop.id = request.shop_id
                 WHERE request.id = ? AND request.shop_id = ? AND shop.user_id = ?
                 FOR UPDATE OF request'
            );
            $find->execute([$requestId, $shopId, $userId]);
            $currentStatus = $find->fetchColumn();
            $find->closeCursor();
            if ($currentStatus !== 'approved') {
                throw new InvalidArgumentException('Only an approved request can be marked ready for customer confirmation.');
            }

            $update = $this->db->prepare(
                "UPDATE return_replacement_requests
                 SET status = 'awaiting_customer_confirmation',
                     handoff_completed_at = NOW(), updated_at = NOW()
                 WHERE id = ?"
            );
            $update->execute([$requestId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function confirmCompletionByCustomer(int $requestId, int $customerId): void
    {
        if ($requestId < 1 || $customerId < 1) {
            throw new InvalidArgumentException('A valid request is required.');
        }

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                'SELECT status FROM return_replacement_requests
                 WHERE id = ? AND customer_id = ?
                 FOR UPDATE'
            );
            $find->execute([$requestId, $customerId]);
            $status = $find->fetchColumn();
            $find->closeCursor();
            if ($status === 'completed') {
                $this->db->commit();
                return;
            }
            if ($status !== 'awaiting_customer_confirmation') {
                throw new InvalidArgumentException('This request is not ready for your completion confirmation.');
            }

            $update = $this->db->prepare(
                "UPDATE return_replacement_requests
                 SET status = 'completed', completed_at = NOW(), updated_at = NOW()
                 WHERE id = ?"
            );
            $update->execute([$requestId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function deliveredOrder(int $customerId, int $orderId): ?array
    {
        $statement = $this->db->prepare(
            "SELECT orders.id, orders.order_reference, orders.delivery_address,
                    orders.destination_latitude, orders.destination_longitude,
                    COALESCE(tracking.delivered_at, orders.updated_at) AS delivered_at
             FROM customer_orders AS orders
             LEFT JOIN delivery_tracking_sessions AS tracking
               ON tracking.order_reference = orders.order_reference
              AND tracking.customer_id = orders.customer_id
             WHERE orders.id = ? AND orders.customer_id = ?
               AND (tracking.status = 'delivered' OR orders.status = 'delivered')
             LIMIT 1"
        );
        $statement->execute([$orderId, $customerId]);
        $order = $statement->fetch(PDO::FETCH_ASSOC) ?: null;
        $statement->closeCursor();
        return $order;
    }

    private function customerOrderItems(int $orderId, string $stage = 'loading order items'): array
    {
        $statement = $this->prepareCustomerOrderItems($stage);
        return $this->fetchCustomerOrderItems($statement, $orderId, $stage);
    }

    private function prepareCustomerOrderItems(string $stage): PDOStatement
    {
        return $this->prepareChecked(
            'SELECT item.id, item.shop_id, item.product_name, item.product_type,
                    item.unit, item.quantity,
                    CASE WHEN item.return_replacement_policy_snapshot_captured
                         THEN item.return_replacement_policy_snapshot
                         ELSE COALESCE(product.return_replacement_policy, \'none\')
                    END AS return_replacement_policy_snapshot,
                    CASE WHEN item.return_replacement_policy_snapshot_captured
                         THEN item.return_replacement_window_days_snapshot
                         ELSE product.return_replacement_window_days
                    END AS return_replacement_window_days_snapshot,
                    shop.name AS shop_name, shop.phone AS shop_phone,
                    shop.address AS shop_address, shop.latitude AS shop_latitude,
                    shop.longitude AS shop_longitude,
                    COALESCE(reserved.reserved_quantity, 0) AS reserved_quantity
             FROM customer_order_items AS item
             JOIN shops AS shop ON shop.id = item.shop_id
             LEFT JOIN products AS product ON product.id = item.product_id
             LEFT JOIN (
                 SELECT request_item.order_item_id,
                        SUM(CASE WHEN request.status <> \'rejected\' THEN request_item.quantity ELSE 0 END)
                            AS reserved_quantity
                 FROM return_replacement_request_items AS request_item
                 JOIN return_replacement_requests AS request
                   ON request.id = request_item.request_id
                 GROUP BY request_item.order_item_id
             ) AS reserved ON reserved.order_item_id = item.id
             WHERE item.order_id = ?
             ORDER BY item.id',
            $stage
        );
    }

    private function fetchCustomerOrderItems(
        PDOStatement $statement,
        int $orderId,
        string $stage
    ): array {
        $this->executeChecked($statement, [$orderId], $stage);

        $items = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $item['id'] = (int)$item['id'];
            $item['shop_id'] = (int)$item['shop_id'];
            $item['quantity'] = (int)$item['quantity'];
            $item['reserved_quantity'] = (int)$item['reserved_quantity'];
            $item['return_replacement_window_days_snapshot'] =
                $item['return_replacement_window_days_snapshot'] === null
                    ? null
                    : (int)$item['return_replacement_window_days_snapshot'];
            $items[] = $item;
        }
        $statement->closeCursor();
        return $items;
    }

    private function executeChecked(PDOStatement $statement, array $parameters, string $stage): void
    {
        if ($statement->execute($parameters)) {
            return;
        }

        $errorInfo = $statement->errorInfo();
        $sqlState = is_string($errorInfo[0] ?? null) ? $errorInfo[0] : 'HY000';
        $message = is_string($errorInfo[2] ?? null)
            ? $errorInfo[2]
            : 'Database statement failed without an error message.';
        $previous = new RuntimeException($message);
        error_log(
            'Customer return/replacement statement failed during ' . $stage
            . ' (SQLSTATE ' . $sqlState . '): ' . $message
        );
        throw new ReturnReplacementDatabaseException($stage, $sqlState, $previous);
    }

    private function prepareChecked(string $sql, string $stage): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        if ($statement instanceof PDOStatement) {
            return $statement;
        }

        $errorInfo = $this->db->errorInfo();
        $sqlState = is_string($errorInfo[0] ?? null) ? $errorInfo[0] : 'HY000';
        $message = is_string($errorInfo[2] ?? null)
            ? $errorInfo[2]
            : 'Database statement could not be prepared.';
        $previous = new RuntimeException($message);
        error_log(
            'Customer return/replacement statement preparation failed during ' . $stage
            . ' (SQLSTATE ' . $sqlState . '): ' . $message
        );
        throw new ReturnReplacementDatabaseException($stage, $sqlState, $previous);
    }
}
