-- Shopkeeper-selected fulfillment mode.
-- Run after database/schema.sql.

BEGIN;

ALTER TABLE shops
    ADD COLUMN IF NOT EXISTS delivery_mode VARCHAR(20) NOT NULL DEFAULT 'buddydukaan'
        CHECK (delivery_mode IN ('buddydukaan', 'self_delivery'));

ALTER TABLE customer_orders
    ALTER COLUMN delivery_person_id DROP NOT NULL;

ALTER TABLE customer_order_shop_allocations
    ADD COLUMN IF NOT EXISTS delivery_mode VARCHAR(20) NOT NULL DEFAULT 'buddydukaan'
        CHECK (delivery_mode IN ('buddydukaan', 'self_delivery'));

ALTER TABLE customer_order_items
    ADD COLUMN IF NOT EXISTS delivery_mode VARCHAR(20) NOT NULL DEFAULT 'buddydukaan'
        CHECK (delivery_mode IN ('buddydukaan', 'self_delivery'));

COMMIT;
