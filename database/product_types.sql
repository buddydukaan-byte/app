-- Product Types / Variants
-- Run this script on the BuddyDukaan PostgreSQL database
-- Idempotent: safe to re-execute multiple times

-- Product types/variants table
-- Stores variations of catalog products (e.g., "Amul Cow Milk", "Amul Buffalo Milk" under "Milk")
CREATE TABLE IF NOT EXISTS product_types (
    id BIGSERIAL PRIMARY KEY,
    catalog_product_id BIGINT NOT NULL REFERENCES product_catalog(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    brand VARCHAR(100),
    sku VARCHAR(100),
    base_price NUMERIC(10, 2) CHECK (base_price IS NULL OR base_price >= 0),
    compare_at_price NUMERIC(10, 2) CHECK (compare_at_price IS NULL OR compare_at_price >= 0),
    unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
    images JSONB NOT NULL DEFAULT '[]'::jsonb,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    CONSTRAINT product_types_catalog_name_unique UNIQUE (catalog_product_id, LOWER(name))
);

CREATE INDEX IF NOT EXISTS idx_product_types_catalog_product
    ON product_types (catalog_product_id);

CREATE INDEX IF NOT EXISTS idx_product_types_catalog_active
    ON product_types (catalog_product_id, is_active);

-- Store-specific product type inventory/pricing
-- Allows each store to have custom pricing and stock for each product type
CREATE TABLE IF NOT EXISTS store_product_types (
    id BIGSERIAL PRIMARY KEY,
    shop_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    product_type_id BIGINT NOT NULL REFERENCES product_types(id) ON DELETE CASCADE,
    price NUMERIC(10, 2) NOT NULL CHECK (price >= 0),
    compare_at_price NUMERIC(10, 2) CHECK (compare_at_price IS NULL OR compare_at_price >= 0),
    stock_quantity INTEGER NOT NULL DEFAULT 0 CHECK (stock_quantity >= 0),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    CONSTRAINT store_product_types_shop_owner_fk
        FOREIGN KEY (shop_id, user_id) REFERENCES shops (id, user_id) ON DELETE CASCADE,
    CONSTRAINT store_product_types_shop_type_unique UNIQUE (shop_id, product_type_id)
);

CREATE INDEX IF NOT EXISTS idx_store_product_types_shop_active
    ON store_product_types (shop_id, is_active);

CREATE INDEX IF NOT EXISTS idx_store_product_types_type
    ON store_product_types (product_type_id);

-- Trigger function for updated_at (if not already created)
CREATE OR REPLACE FUNCTION update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ language 'plpgsql';

-- Triggers for updated_at
DROP TRIGGER IF EXISTS update_product_types_updated_at ON product_types;
CREATE TRIGGER update_product_types_updated_at BEFORE UPDATE ON product_types FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_store_product_types_updated_at ON store_product_types;
CREATE TRIGGER update_store_product_types_updated_at BEFORE UPDATE ON store_product_types FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

COMMENT ON TABLE product_types IS 'Product variants/types under catalog products (e.g., Amul Cow Milk, Amul Buffalo Milk under Milk)';
COMMENT ON TABLE store_product_types IS 'Store-specific pricing and inventory for product types';