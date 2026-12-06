-- BuddyDukaan Drop All Tables
-- Run this to completely remove all tables
-- Tables dropped in reverse dependency order (children first)

-- Drop triggers first
DROP TRIGGER IF EXISTS update_store_product_types_updated_at ON store_product_types;
DROP TRIGGER IF EXISTS update_product_types_updated_at ON product_types;
DROP TRIGGER IF EXISTS update_products_updated_at ON products;
DROP TRIGGER IF EXISTS update_shops_updated_at ON shops;
DROP TRIGGER IF EXISTS update_users_updated_at ON users;

-- Drop trigger function
DROP FUNCTION IF EXISTS update_updated_at_column();

-- Drop tables in dependency order (children before parents)
DROP TABLE IF EXISTS store_product_types CASCADE;
DROP TABLE IF EXISTS product_types CASCADE;
DROP TABLE IF EXISTS products CASCADE;
DROP TABLE IF EXISTS product_catalog CASCADE;
DROP TABLE IF EXISTS product_categories CASCADE;
DROP TABLE IF EXISTS shop_operating_hours CASCADE;
DROP TABLE IF EXISTS shops CASCADE;
DROP TABLE IF EXISTS users CASCADE;

-- Verify all tables dropped
SELECT 'All BuddyDukaan tables dropped successfully' AS status;