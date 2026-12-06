-- Order optimization policies, product purchase costs, and simulation history.
-- Run against the same PostgreSQL database used by BuddyDukaan, after the
-- application schema, customer_orders.sql, and admin_portal.sql have been applied.

BEGIN;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS purchase_price NUMERIC(10, 2)
        CHECK (purchase_price IS NULL OR purchase_price >= 0);

CREATE TABLE IF NOT EXISTS order_optimization_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value NUMERIC(12, 2) NOT NULL CHECK (setting_value >= 0),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO order_optimization_settings (setting_key, setting_value) VALUES
    ('maximum_shops_per_order', 3),
    ('small_cost_difference', 25),
    ('low_margin_split_penalty', 10),
    ('maximum_collection_distance_km', 15),
    ('estimated_travel_cost_per_km', 2.5),
    ('additional_store_cost', 20),
    ('maximum_delivery_cost', 100),
    ('customer_delivery_contribution', 20),
    ('shopkeeper_delivery_contribution_per_shop', 15),
    ('platform_delivery_contribution', 20)
ON CONFLICT (setting_key) DO NOTHING;

CREATE TABLE IF NOT EXISTS product_margin_rules (
    id BIGSERIAL PRIMARY KEY,
    category VARCHAR(80) NOT NULL UNIQUE,
    maximum_margin_percent NUMERIC(8, 2),
    sort_order SMALLINT NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CHECK (maximum_margin_percent IS NULL OR maximum_margin_percent >= 0)
);

INSERT INTO product_margin_rules (category, maximum_margin_percent, sort_order) VALUES
    ('Low', 5, 10),
    ('Standard', 15, 20),
    ('High', NULL, 30)
ON CONFLICT (category) DO NOTHING;

CREATE TABLE IF NOT EXISTS order_optimization_history (
    id BIGSERIAL PRIMARY KEY,
    admin_user_id BIGINT REFERENCES admin_users(id) ON DELETE SET NULL,
    run_type VARCHAR(24) NOT NULL CHECK (run_type IN ('simulation', 'configuration')),
    outcome VARCHAR(32) NOT NULL,
    input JSONB NOT NULL DEFAULT '{}'::JSONB,
    result JSONB NOT NULL DEFAULT '{}'::JSONB,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS order_optimization_history_created_idx
    ON order_optimization_history (created_at DESC);

COMMIT;
