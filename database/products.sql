-- Product catalog shared across stores, with store-specific product listings.
-- Run this script on the BuddyDukaan PostgreSQL database.

CREATE UNIQUE INDEX IF NOT EXISTS idx_shops_id_user_id
    ON shops (id, user_id);

CREATE TABLE IF NOT EXISTS product_categories (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_categories_name_lower
    ON product_categories (LOWER(name));

CREATE TABLE IF NOT EXISTS product_catalog (
    id BIGSERIAL PRIMARY KEY,
    product_category_id BIGINT NOT NULL REFERENCES product_categories(id) ON DELETE RESTRICT,
    product_type_id BIGINT,
    name VARCHAR(255) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_catalog_category_type_name_lower
    ON product_catalog (product_category_id, COALESCE(product_type_id, 0), LOWER(name));

CREATE TABLE IF NOT EXISTS products (
    id BIGSERIAL PRIMARY KEY,
    shop_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    catalog_product_id BIGINT NOT NULL REFERENCES product_catalog(id) ON DELETE RESTRICT,
    category_id BIGINT NOT NULL REFERENCES product_categories(id) ON DELETE RESTRICT,
    product_type_id BIGINT,
    product_type VARCHAR(255),
    variant_attributes JSONB NOT NULL DEFAULT '{}'::jsonb,
    name VARCHAR(255) NOT NULL,
    category VARCHAR(100) NOT NULL,
    description TEXT,
    price NUMERIC(10, 2) NOT NULL CHECK (price >= 0),
    packaging_charge_enabled BOOLEAN NOT NULL DEFAULT FALSE,
    packaging_charge NUMERIC(10, 2) NOT NULL DEFAULT 0 CHECK (packaging_charge >= 0),
    purchase_price NUMERIC(10, 2) CHECK (purchase_price IS NULL OR purchase_price >= 0),
    compare_at_price NUMERIC(10, 2) CHECK (compare_at_price IS NULL OR compare_at_price >= 0),
    stock_quantity INTEGER NOT NULL DEFAULT 0 CHECK (stock_quantity >= 0),
    unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
    images JSONB NOT NULL DEFAULT '[]'::jsonb,
    is_featured BOOLEAN NOT NULL DEFAULT FALSE,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    CONSTRAINT products_shop_owner_fk
        FOREIGN KEY (shop_id, user_id) REFERENCES shops (id, user_id) ON DELETE CASCADE
);

ALTER TABLE products ADD COLUMN IF NOT EXISTS product_type VARCHAR(255);
ALTER TABLE products
    ADD COLUMN IF NOT EXISTS variant_attributes JSONB NOT NULL DEFAULT '{}'::jsonb;
ALTER TABLE products
    ADD COLUMN IF NOT EXISTS purchase_price NUMERIC(10, 2)
        CHECK (purchase_price IS NULL OR purchase_price >= 0);
ALTER TABLE products
    ADD COLUMN IF NOT EXISTS packaging_charge_enabled BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE products
    ADD COLUMN IF NOT EXISTS packaging_charge NUMERIC(10, 2) NOT NULL DEFAULT 0
        CHECK (packaging_charge >= 0);
ALTER TABLE products DROP CONSTRAINT IF EXISTS products_shop_catalog_unique;

CREATE INDEX IF NOT EXISTS idx_products_shop_active
    ON products (shop_id, is_active);

CREATE INDEX IF NOT EXISTS idx_products_shop_listing
    ON products (shop_id, user_id, is_active, created_at DESC, id DESC);

CREATE INDEX IF NOT EXISTS idx_products_catalog_product
    ON products (catalog_product_id);

CREATE INDEX IF NOT EXISTS idx_products_shop_catalog_type
    ON products (shop_id, catalog_product_id, LOWER(product_type));

-- Product types/variants table
-- Stores variations of catalog products (e.g., "Amul Cow Milk", "Amul Buffalo Milk" under "Milk")
CREATE TABLE IF NOT EXISTS product_types (
    id BIGSERIAL PRIMARY KEY,
    product_category_id BIGINT NOT NULL REFERENCES product_categories(id) ON DELETE CASCADE,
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
    CONSTRAINT product_types_category_name_unique UNIQUE (product_category_id, LOWER(name))
);

CREATE INDEX IF NOT EXISTS idx_product_types_category_product
    ON product_types (product_category_id);

CREATE INDEX IF NOT EXISTS idx_product_types_category_active
    ON product_types (product_category_id, is_active);

ALTER TABLE products
    ADD CONSTRAINT products_product_type_id_fkey
    FOREIGN KEY (product_type_id) REFERENCES product_types(id) ON DELETE SET NULL;

ALTER TABLE product_catalog
    ADD CONSTRAINT product_catalog_product_type_id_fkey
    FOREIGN KEY (product_type_id) REFERENCES product_types(id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_product_catalog_type
    ON product_catalog (product_type_id);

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
