-- BuddyDukaan Database Schema
-- Run this on your Neon PostgreSQL database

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

-- Indexes for performance
CREATE INDEX IF NOT EXISTS idx_users_email ON users(email);
CREATE INDEX IF NOT EXISTS idx_users_verification_token ON users(verification_token);
CREATE INDEX IF NOT EXISTS idx_users_reset_token ON users(reset_token);
CREATE INDEX IF NOT EXISTS idx_users_is_verified ON users(is_verified);

-- Shops table (for future expansion)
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

-- Function to update updated_at timestamp
CREATE OR REPLACE FUNCTION update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ language 'plpgsql';

-- Triggers for updated_at
DROP TRIGGER IF EXISTS update_users_updated_at ON users;
CREATE TRIGGER update_users_updated_at BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_shops_updated_at ON shops;
CREATE TRIGGER update_shops_updated_at BEFORE UPDATE ON shops FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_product_types_updated_at ON product_types;
CREATE TRIGGER update_product_types_updated_at BEFORE UPDATE ON product_types FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

DROP TRIGGER IF EXISTS update_store_product_types_updated_at ON store_product_types;
CREATE TRIGGER update_store_product_types_updated_at BEFORE UPDATE ON store_product_types FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

COMMENT ON TABLE users IS 'Registered shopkeepers and customers';
COMMENT ON TABLE shops IS 'Online stores created by users';
COMMENT ON TABLE product_types IS 'Product variants/types under catalog products (e.g., Amul Cow Milk, Amul Buffalo Milk under Milk)';
COMMENT ON TABLE store_product_types IS 'Store-specific pricing and inventory for product types';




CREATE TABLE shop_operating_hours (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    day_of_week VARCHAR(10) NOT NULL, -- 'monday', 'tuesday', etc.
    is_open BOOLEAN DEFAULT true,
    open_time TIME DEFAULT '09:00',
    close_time TIME DEFAULT '21:00',
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW(),
    UNIQUE(user_id, day_of_week)
);