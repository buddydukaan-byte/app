-- Per-store acceptance state for customer orders.
-- Run after database/delivery_optimization.sql.

BEGIN;

ALTER TABLE customer_order_shop_allocations
    ADD COLUMN IF NOT EXISTS shop_order_status VARCHAR(20) NOT NULL DEFAULT 'accepted'
        CHECK (shop_order_status IN ('pending', 'accepted')),
    ADD COLUMN IF NOT EXISTS shop_accepted_at TIMESTAMPTZ;

ALTER TABLE customer_order_shop_allocations
    ALTER COLUMN shop_order_status SET DEFAULT 'pending';

CREATE INDEX IF NOT EXISTS customer_order_shop_allocations_pending_idx
    ON customer_order_shop_allocations (shop_id, order_id)
    WHERE shop_order_status = 'pending';

COMMIT;
