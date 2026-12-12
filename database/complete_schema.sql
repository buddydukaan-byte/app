-- BuddyDukaan Complete Database Schema
-- Run this single script on your Neon PostgreSQL database
-- Idempotent: safe to re-execute multiple times
-- Execution order: schema → categories → catalog → products → product_types → store_product_types

-- ============================================================
-- CORE SCHEMA (users, shops)
-- ============================================================

-- Users table
CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    email VARCHAR(255) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(255) NOT NULL,
    phone VARCHAR(20),
    shop_name VARCHAR(255),
    shop_category VARCHAR(100),
    shop_address TEXT,
    city VARCHAR(100),
    state VARCHAR(100),
    pincode VARCHAR(10),
    gst_number VARCHAR(15),
    is_verified BOOLEAN DEFAULT FALSE,
    verification_token VARCHAR(255),
    verification_token_expires TIMESTAMP WITH TIME ZONE,
    reset_token VARCHAR(255),
    reset_token_expires TIMESTAMP WITH TIME ZONE,
    last_login TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_users_email ON users(email);
CREATE INDEX IF NOT EXISTS idx_users_verification_token ON users(verification_token);
CREATE INDEX IF NOT EXISTS idx_users_reset_token ON users(reset_token);
CREATE INDEX IF NOT EXISTS idx_users_is_verified ON users(is_verified);

-- Shops table
CREATE TABLE IF NOT EXISTS shops (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    slug VARCHAR(255) UNIQUE NOT NULL,
    category VARCHAR(100),
    description TEXT,
    address TEXT,
    city VARCHAR(100),
    state VARCHAR(100),
    pincode VARCHAR(10),
    latitude DECIMAL(10, 8),
    longitude DECIMAL(11, 8),
    phone VARCHAR(20),
    email VARCHAR(255),
    gst_number VARCHAR(15),
    logo_url VARCHAR(500),
    banner_url VARCHAR(500),
    store_theme VARCHAR(20) CHECK (store_theme IS NULL OR store_theme IN ('ocean', 'sunset', 'forest', 'violet', 'rose', 'amber', 'cyan', 'indigo')),
    business_documents JSONB NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(business_documents) = 'object'),
    is_active BOOLEAN DEFAULT TRUE,
    is_online BOOLEAN DEFAULT FALSE,
    delivery_radius_km INTEGER DEFAULT 5,
    min_order_amount DECIMAL(10, 2) DEFAULT 0,
    delivery_fee DECIMAL(10, 2) DEFAULT 0,
    free_delivery_above DECIMAL(10, 2) DEFAULT 0,
    delivery_mode VARCHAR(20) NOT NULL DEFAULT 'buddydukaan'
        CHECK (delivery_mode IN ('buddydukaan', 'self_delivery')),
    opening_time TIME DEFAULT '09:00',
    closing_time TIME DEFAULT '22:00',
    working_days INTEGER[] DEFAULT '{1,2,3,4,5,6,7}',
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_shops_user_id ON shops(user_id);
CREATE INDEX IF NOT EXISTS idx_shops_slug ON shops(slug);
CREATE INDEX IF NOT EXISTS idx_shops_is_active ON shops(is_active);
CREATE UNIQUE INDEX IF NOT EXISTS idx_shops_id_user_id ON shops (id, user_id);

-- Shop operating hours
CREATE TABLE IF NOT EXISTS shop_operating_hours (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    day_of_week VARCHAR(10) NOT NULL,
    is_open BOOLEAN DEFAULT true,
    open_time TIME DEFAULT '09:00',
    close_time TIME DEFAULT '21:00',
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW(),
    UNIQUE(user_id, day_of_week)
);

-- ============================================================
-- PRODUCT CATALOG HIERARCHY
-- ============================================================

-- Product categories (e.g., "Dairy Products", "Beverages")
CREATE TABLE IF NOT EXISTS product_categories (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_categories_name_lower
    ON product_categories (LOWER(name));

-- Product catalog - shared products across stores (e.g., "Milk" under "Dairy Products")
CREATE TABLE IF NOT EXISTS product_catalog (
    id BIGSERIAL PRIMARY KEY,
    product_category_id BIGINT NOT NULL REFERENCES product_categories(id) ON DELETE RESTRICT,
    product_type_id BIGINT,
    name VARCHAR(255) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_product_catalog_category_type_name_lower
    ON product_catalog (product_category_id, COALESCE(product_type_id, 0), LOWER(name));

-- ============================================================
-- PRODUCTS (store-specific listings)
-- ============================================================

-- Products table with product_type_id for variant support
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

CREATE INDEX IF NOT EXISTS idx_products_product_type
    ON products (product_type_id);

-- ============================================================
-- PRODUCT TYPES / VARIANTS (e.g., "Amul Cow Milk", "Amul Buffalo Milk" under "Milk")
-- ============================================================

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

-- ============================================================
-- STORE PRODUCT TYPES (store-specific pricing/inventory for variants)
-- ============================================================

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

-- ============================================================
-- TRIGGERS FOR updated_at
-- ============================================================

CREATE OR REPLACE FUNCTION update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ language 'plpgsql';

DROP TRIGGER IF EXISTS update_users_updated_at ON users;
CREATE TRIGGER update_users_updated_at BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_shops_updated_at ON shops;
CREATE TRIGGER update_shops_updated_at BEFORE UPDATE ON shops FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_products_updated_at ON products;
CREATE TRIGGER update_products_updated_at BEFORE UPDATE ON products FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_product_types_updated_at ON product_types;
CREATE TRIGGER update_product_types_updated_at BEFORE UPDATE ON product_types FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_store_product_types_updated_at ON store_product_types;
CREATE TRIGGER update_store_product_types_updated_at BEFORE UPDATE ON store_product_types FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

-- ============================================================
-- TABLE COMMENTS
-- ============================================================

COMMENT ON TABLE users IS 'Registered shopkeepers and customers';
COMMENT ON TABLE shops IS 'Online stores created by users';
COMMENT ON TABLE shop_operating_hours IS 'Store operating hours per day of week';
COMMENT ON TABLE product_categories IS 'Product categories (e.g., Dairy Products, Beverages)';
COMMENT ON TABLE product_catalog IS 'Shared product catalog across all stores (e.g., Milk, Bread)';
COMMENT ON TABLE products IS 'Store-specific product listings with price, stock, images';
COMMENT ON TABLE product_types IS 'Product types under categories (e.g., Amul Cow Milk, Amul Buffalo Milk under Dairy)';
COMMENT ON TABLE store_product_types IS 'Store-specific pricing and inventory for product types';