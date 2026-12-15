<?php

require_once __DIR__ . '/Database.php';

final class DeliveryInstructionsService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function saveForCustomer(
        int $customerId,
        string $orderReference,
        string $recipientType,
        ?int $shopId,
        string $instruction
    ): array {
        $orderReference = trim($orderReference);
        $instruction = trim($instruction);
        if ($customerId < 1 || $orderReference === '' || strlen($orderReference) > 100) {
            throw new InvalidArgumentException('A valid customer and order are required.');
        }
        if ($instruction === '' || mb_strlen($instruction, 'UTF-8') > 500) {
            throw new InvalidArgumentException('Delivery instructions must be between 1 and 500 characters.');
        }
        if (!in_array($recipientType, ['delivery_partner', 'shopkeeper'], true)) {
            throw new InvalidArgumentException('Choose a valid instruction recipient.');
        }
        if ($recipientType === 'delivery_partner' && $shopId !== null) {
            throw new InvalidArgumentException('A delivery partner instruction cannot target a store.');
        }
        if ($recipientType === 'shopkeeper' && ($shopId === null || $shopId < 1)) {
            throw new InvalidArgumentException('A shopkeeper instruction requires a valid store.');
        }

        $this->db->beginTransaction();
        try {
            $trackingStatement = $this->db->prepare(
                "SELECT id, status
                 FROM delivery_tracking_sessions
                 WHERE order_reference = ? AND customer_id = ?
                 FOR UPDATE"
            );
            $trackingStatement->execute([$orderReference, $customerId]);
            $tracking = $trackingStatement->fetch(PDO::FETCH_ASSOC);
            $trackingStatement->closeCursor();
            if (!$tracking) {
                throw new InvalidArgumentException('This order does not have an available delivery tracking record.');
            }
            if (in_array($tracking['status'], ['delivered', 'cancelled'], true)) {
                throw new InvalidArgumentException('Instructions can no longer be changed for this order.');
            }

            if ($recipientType === 'shopkeeper') {
                $stopStatement = $this->db->prepare(
                    'SELECT id
                     FROM delivery_tracking_stops
                     WHERE tracking_session_id = ? AND shop_id = ?
                     FOR SHARE'
                );
                $stopStatement->execute([(int)$tracking['id'], $shopId]);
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
                'INSERT INTO customer_delivery_instructions
                    (order_reference, customer_id, recipient_type, recipient_scope, shop_id, instruction)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (order_reference, recipient_scope)
                 DO UPDATE SET instruction = EXCLUDED.instruction, updated_at = NOW()
                 RETURNING id, order_reference, recipient_type, shop_id, instruction, updated_at'
            );
            $insert->execute([
                $orderReference,
                $customerId,
                $recipientType,
                $recipientScope,
                $recipientType === 'shopkeeper' ? $shopId : null,
                $instruction,
            ]);
            $saved = $insert->fetch(PDO::FETCH_ASSOC);
            $insert->closeCursor();
            if (!$saved) {
                throw new RuntimeException('The delivery instruction could not be saved.');
            }

            $this->db->commit();
            return $this->normalizeInstruction($saved);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function forCustomer(int $customerId, string $orderReference): array
    {
        if ($customerId < 1 || trim($orderReference) === '') {
            return ['delivery_partner' => null, 'shopkeeper' => []];
        }

        $statement = $this->db->prepare(
            'SELECT recipient_type, shop_id, instruction, updated_at
             FROM customer_delivery_instructions
             WHERE order_reference = ? AND customer_id = ?
             ORDER BY recipient_type, shop_id'
        );
        $statement->execute([$orderReference, $customerId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        $result = ['delivery_partner' => null, 'shopkeeper' => []];
        foreach ($rows as $row) {
            $instruction = $this->normalizeInstruction($row);
            if ($instruction['recipient_type'] === 'delivery_partner') {
                $result['delivery_partner'] = $instruction;
            } else {
                $result['shopkeeper'][(int)$instruction['shop_id']] = $instruction;
            }
        }
        return $result;
    }

    public function forDriver(int $trackingId, int $deliveryPersonId): array
    {
        $statement = $this->db->prepare(
            'SELECT order_reference
             FROM delivery_tracking_sessions
             WHERE id = ? AND delivery_person_id = ?'
        );
        $statement->execute([$trackingId, $deliveryPersonId]);
        $orderReference = $statement->fetchColumn();
        $statement->closeCursor();
        if (!is_string($orderReference) || $orderReference === '') {
            return ['delivery_partner' => null, 'shopkeeper' => []];
        }

        $instructions = $this->db->prepare(
            'SELECT recipient_type, shop_id, instruction, updated_at
             FROM customer_delivery_instructions
             WHERE order_reference = ?'
        );
        $instructions->execute([$orderReference]);
        $rows = $instructions->fetchAll(PDO::FETCH_ASSOC);
        $instructions->closeCursor();

        $result = ['delivery_partner' => null, 'shopkeeper' => []];
        foreach ($rows as $row) {
            $instruction = $this->normalizeInstruction($row);
            if ($instruction['recipient_type'] === 'delivery_partner') {
                $result['delivery_partner'] = $instruction;
            } else {
                $result['shopkeeper'][(int)$instruction['shop_id']] = $instruction;
            }
        }
        return $result;
    }

    private function normalizeInstruction(array $instruction): array
    {
        return [
            'id' => (int)($instruction['id'] ?? 0),
            'order_reference' => (string)($instruction['order_reference'] ?? ''),
            'recipient_type' => (string)$instruction['recipient_type'],
            'shop_id' => $instruction['shop_id'] === null ? null : (int)$instruction['shop_id'],
            'instruction' => (string)$instruction['instruction'],
            'updated_at' => (string)$instruction['updated_at'],
        ];
    }
}
