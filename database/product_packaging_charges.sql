-- Add optional per-unit packaging charges to store product variants.
-- Run against existing databases before using the product editor.

BEGIN;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS packaging_charge_enabled BOOLEAN NOT NULL DEFAULT FALSE;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS packaging_charge NUMERIC(10, 2) NOT NULL DEFAULT 0
        CHECK (packaging_charge >= 0);

DO $$
BEGIN
    IF to_regclass('customer_order_items') IS NOT NULL THEN
        ALTER TABLE customer_order_items
            ADD COLUMN IF NOT EXISTS packaging_charge NUMERIC(12, 2) NOT NULL DEFAULT 0
                CHECK (packaging_charge >= 0);
    END IF;
END
$$;

COMMIT;
