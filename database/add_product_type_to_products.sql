-- Add product type text to existing product listings.
-- Safe to re-run on databases where the column already exists.
ALTER TABLE products
    ADD COLUMN IF NOT EXISTS product_type VARCHAR(255);

-- A store can list multiple variants of one catalog product.
ALTER TABLE products
    DROP CONSTRAINT IF EXISTS products_shop_catalog_unique;

CREATE INDEX IF NOT EXISTS idx_products_shop_catalog_type
    ON products (shop_id, catalog_product_id, LOWER(product_type));
