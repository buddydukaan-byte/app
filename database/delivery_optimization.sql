-- Live checkout delivery policy and per-store contribution snapshots.
-- Run after database/customer_orders.sql and database/order_optimization.sql.

BEGIN;

ALTER TABLE cart_items
    ADD COLUMN IF NOT EXISTS customer_selected_shop_id BIGINT
        REFERENCES shops(id) ON DELETE SET NULL;

ALTER TABLE customer_orders
    ADD COLUMN IF NOT EXISTS handling_fee NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (handling_fee >= 0),
    ADD COLUMN IF NOT EXISTS selected_store_surcharge NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (selected_store_surcharge >= 0),
    ADD COLUMN IF NOT EXISTS store_delivery_fees NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (store_delivery_fees >= 0),
    ADD COLUMN IF NOT EXISTS driver_payout NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (driver_payout >= 0),
    ADD COLUMN IF NOT EXISTS shopkeeper_delivery_contribution NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (shopkeeper_delivery_contribution >= 0),
    ADD COLUMN IF NOT EXISTS platform_delivery_contribution NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (platform_delivery_contribution >= 0),
    ADD COLUMN IF NOT EXISTS route_distance_km NUMERIC(10, 2) NOT NULL DEFAULT 0
        CHECK (route_distance_km >= 0),
    ADD COLUMN IF NOT EXISTS optimized_route JSONB NOT NULL DEFAULT '{}'::JSONB;

CREATE TABLE IF NOT EXISTS customer_order_shop_allocations (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES customer_orders(id) ON DELETE CASCADE,
    shop_id BIGINT NOT NULL REFERENCES shops(id) ON DELETE RESTRICT,
    shop_name VARCHAR(255) NOT NULL,
    pickup_order SMALLINT NOT NULL CHECK (pickup_order > 0),
    estimated_gross_profit NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (estimated_gross_profit >= 0),
    delivery_contribution NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (delivery_contribution >= 0),
    store_delivery_fee NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (store_delivery_fee >= 0),
    customer_selected BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (order_id, shop_id),
    UNIQUE (order_id, pickup_order)
);

ALTER TABLE customer_order_shop_allocations
    ADD COLUMN IF NOT EXISTS store_delivery_fee NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (store_delivery_fee >= 0);

CREATE INDEX IF NOT EXISTS customer_order_shop_allocations_shop_idx
    ON customer_order_shop_allocations (shop_id, created_at DESC);
CREATE INDEX IF NOT EXISTS customer_order_items_shop_order_idx
    ON customer_order_items (shop_id, order_id);

INSERT INTO order_optimization_settings (setting_key, setting_value) VALUES
    ('minimum_free_delivery_subtotal', 199),
    ('handling_fee', 15),
    ('customer_delivery_fee_below_minimum', 35),
    ('minimum_driver_payout', 50),
    ('driver_payout_per_km', 8),
    ('selected_store_customer_share_percent', 50),
    ('shopkeeper_profit_contribution_percent', 25)
ON CONFLICT (setting_key) DO NOTHING;

COMMIT;
