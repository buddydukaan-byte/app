<?php

final class ShopDeliverySettings
{
    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec(
            "ALTER TABLE shops
             ADD COLUMN IF NOT EXISTS delivery_mode VARCHAR(20) NOT NULL DEFAULT 'buddydukaan'
             CHECK (delivery_mode IN ('buddydukaan', 'self_delivery'))"
        );
        $tableStatement = $pdo->prepare(
            'SELECT EXISTS (
                SELECT 1 FROM information_schema.tables
                WHERE table_schema = current_schema() AND table_name = ?
            )'
        );
        foreach (['customer_orders', 'customer_order_shop_allocations', 'customer_order_items'] as $table) {
            $tableStatement->execute([$table]);
            if (!$tableStatement->fetchColumn()) {
                continue;
            }
            if ($table === 'customer_orders') {
                $pdo->exec(
                    'ALTER TABLE customer_orders
                     ALTER COLUMN delivery_person_id DROP NOT NULL'
                );
                continue;
            }
            $pdo->exec(
                "ALTER TABLE {$table}
                 ADD COLUMN IF NOT EXISTS delivery_mode VARCHAR(20) NOT NULL DEFAULT 'buddydukaan'
                 CHECK (delivery_mode IN ('buddydukaan', 'self_delivery'))"
            );
        }
    }
}
