-- Compatibility migration for product add/import.
-- Run against existing databases before using the Excel import.

BEGIN;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS product_type VARCHAR(255);

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS purchase_price NUMERIC(10, 2)
        CHECK (purchase_price IS NULL OR purchase_price >= 0);

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS packaging_charge_enabled BOOLEAN NOT NULL DEFAULT FALSE;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS packaging_charge NUMERIC(10, 2) NOT NULL DEFAULT 0
        CHECK (packaging_charge >= 0);

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS variant_attributes JSONB NOT NULL DEFAULT '{}'::jsonb;

ALTER TABLE products
    DROP CONSTRAINT IF EXISTS products_shop_catalog_unique;

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_categories_name_lower
    ON product_categories (LOWER(name));

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_catalog_category_type_name_lower
    ON product_catalog (product_category_id, COALESCE(product_type_id, 0), LOWER(name));

CREATE INDEX IF NOT EXISTS idx_products_shop_catalog_type
    ON products (shop_id, catalog_product_id, LOWER(product_type));

COMMIT;
