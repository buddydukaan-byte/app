<?php

require_once __DIR__ . '/Database.php';

final class OrderFeedbackService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function isDeliveredForCustomer(int $customerId, string $orderReference): bool
    {
        if ($customerId < 1 || trim($orderReference) === '') {
            return false;
        }

        $statement = $this->db->prepare(
            "SELECT 1
             FROM delivery_tracking_sessions AS tracking
             JOIN customer_orders AS orders
               ON orders.order_reference = tracking.order_reference
             WHERE tracking.order_reference = ?
               AND tracking.customer_id = ?
               AND orders.customer_id = ?
               AND tracking.status = 'delivered'"
        );
        $statement->execute([$orderReference, $customerId, $customerId]);
        $isDelivered = $statement->fetchColumn() !== false;
        $statement->closeCursor();
        return $isDelivered;
    }

    public function saveFeedback(
        int $customerId,
        string $orderReference,
        string $recipientType,
        ?int $shopId,
        int $rating,
        string $comment
    ): array {
        $orderReference = trim($orderReference);
        $comment = trim($comment);
        if ($customerId < 1 || $orderReference === '' || strlen($orderReference) > 100) {
            throw new InvalidArgumentException('A valid customer and order are required.');
        }
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Choose a rating from 1 to 5.');
        }
        if ($rating < 3 && $comment === '') {
            throw new InvalidArgumentException('Add a concern for this rating.');
        }
        if (!in_array($recipientType, ['shopkeeper', 'delivery_partner'], true)) {
            throw new InvalidArgumentException('Choose a valid feedback recipient.');
        }
        if ($recipientType === 'delivery_partner' && $shopId !== null) {
            throw new InvalidArgumentException('Delivery partner feedback cannot target a store.');
        }
        if ($recipientType === 'shopkeeper' && ($shopId === null || $shopId < 1)) {
            throw new InvalidArgumentException('Store feedback requires a valid store.');
        }
        if (mb_strlen($comment, 'UTF-8') > 1000) {
            throw new InvalidArgumentException('Feedback comments must be 1000 characters or fewer.');
        }
        if (!$this->isDeliveredForCustomer($customerId, $orderReference)) {
            throw new InvalidArgumentException('Feedback is available only after delivery is completed.');
        }

        $this->db->beginTransaction();
        try {
            if ($recipientType === 'shopkeeper') {
                $stopStatement = $this->db->prepare(
                    'SELECT id
                     FROM delivery_tracking_stops
                     WHERE tracking_session_id = (
                         SELECT id FROM delivery_tracking_sessions
                         WHERE order_reference = ? AND customer_id = ?
                     )
                       AND shop_id = ?
                     FOR SHARE'
                );
                $stopStatement->execute([$orderReference, $customerId, $shopId]);
                $stopExists = $stopStatement->fetchColumn() !== false;
                $stopStatement->closeCursor();
                if (!$stopExists) {
                    throw new InvalidArgumentException('That store is not part of this delivery.');
                }
            }

            $recipientScope = $recipientType === 'delivery_partner'
                ? 'delivery_partner'
                : 'shopkeeper:' . $shopId;
            $insert = $this->db->prepare(
                'INSERT INTO customer_order_feedback
                    (order_reference, customer_id, recipient_type, recipient_scope, shop_id, rating, comment)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (order_reference, recipient_scope)
                 DO UPDATE SET rating = EXCLUDED.rating,
                               comment = EXCLUDED.comment,
                               updated_at = NOW()
                 RETURNING recipient_type, shop_id, rating, comment, updated_at'
            );
            $insert->execute([
                $orderReference,
                $customerId,
                $recipientType,
                $recipientScope,
                $recipientType === 'shopkeeper' ? $shopId : null,
                $rating,
                $comment,
            ]);
            $row = $insert->fetch(PDO::FETCH_ASSOC);
            $insert->closeCursor();
            if (!$row) {
                throw new RuntimeException('The feedback could not be saved.');
            }
            $this->db->commit();
            return $this->normalizeFeedback($row);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function feedbackForCustomer(int $customerId, string $orderReference): array
    {
        if ($customerId < 1 || trim($orderReference) === '') {
            return [];
        }

        $statement = $this->db->prepare(
            'SELECT recipient_type, shop_id, rating, comment, updated_at
             FROM customer_order_feedback
             WHERE order_reference = ? AND customer_id = ?'
        );
        $statement->execute([$orderReference, $customerId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        $feedback = ['delivery_partner' => null, 'shopkeeper' => []];
        foreach ($rows as $row) {
            $normalized = $this->normalizeFeedback($row);
            if ($normalized['recipient_type'] === 'delivery_partner') {
                $feedback['delivery_partner'] = $normalized;
            } else {
                $feedback['shopkeeper'][(int)$normalized['shop_id']] = $normalized;
            }
        }
        return $feedback;
    }

    public function saveConcern(
        int $customerId,
        string $orderReference,
        string $requestType,
        string $category,
        string $details
    ): array {
        $orderReference = trim($orderReference);
        $details = trim($details);
        if ($customerId < 1 || $orderReference === '' || strlen($orderReference) > 100) {
            throw new InvalidArgumentException('A valid customer and order are required.');
        }
        if (!in_array($requestType, ['concern', 'complaint'], true)) {
            throw new InvalidArgumentException('Choose whether to raise a concern or complaint.');
        }
        if (!in_array($category, ['delivery', 'product', 'billing', 'other'], true)) {
            throw new InvalidArgumentException('Choose a valid concern category.');
        }
        $detailLength = mb_strlen($details, 'UTF-8');
        if ($detailLength < 10 || $detailLength > 1000) {
            throw new InvalidArgumentException('Describe the issue in 10 to 1000 characters.');
        }
        if (!$this->isDeliveredForCustomer($customerId, $orderReference)) {
            throw new InvalidArgumentException('Concerns can be raised only after delivery is completed.');
        }

        $insert = $this->db->prepare(
            'INSERT INTO customer_order_concerns
                (order_reference, customer_id, request_type, category, details)
             VALUES (?, ?, ?, ?, ?)
             RETURNING id, order_reference, request_type, category, details, status, created_at'
        );
        $insert->execute([
            $orderReference,
            $customerId,
            $requestType,
            $category,
            $details,
        ]);
        $saved = $insert->fetch(PDO::FETCH_ASSOC);
        $insert->closeCursor();
        if (!$saved) {
            throw new RuntimeException('The concern could not be saved.');
        }
        return [
            'id' => (int)$saved['id'],
            'order_reference' => (string)$saved['order_reference'],
            'request_type' => (string)$saved['request_type'],
            'category' => (string)$saved['category'],
            'details' => (string)$saved['details'],
            'status' => (string)$saved['status'],
            'created_at' => (string)$saved['created_at'],
        ];
    }

    private function normalizeFeedback(array $feedback): array
    {
        return [
            'recipient_type' => (string)$feedback['recipient_type'],
            'shop_id' => $feedback['shop_id'] === null ? null : (int)$feedback['shop_id'],
            'rating' => (int)$feedback['rating'],
            'comment' => (string)$feedback['comment'],
            'updated_at' => (string)$feedback['updated_at'],
        ];
    }
}
