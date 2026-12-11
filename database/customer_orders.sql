-- Customer orders created from the cart before payment integration is enabled.
-- Run after customer, address, delivery partner, and delivery tracking tables exist.

CREATE TABLE IF NOT EXISTS customer_orders (
    id BIGSERIAL PRIMARY KEY,
    order_reference VARCHAR(100) NOT NULL UNIQUE,
    checkout_token CHAR(64) NOT NULL UNIQUE,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE RESTRICT,
    delivery_person_id BIGINT NOT NULL REFERENCES delivery_persons(id) ON DELETE RESTRICT,
    delivery_address_id BIGINT REFERENCES cust_address(id) ON DELETE SET NULL,
    delivery_address TEXT NOT NULL,
    destination_latitude NUMERIC(10, 8) NOT NULL CHECK (destination_latitude BETWEEN -90 AND 90),
    destination_longitude NUMERIC(11, 8) NOT NULL CHECK (destination_longitude BETWEEN -180 AND 180),
    subtotal NUMERIC(12, 2) NOT NULL CHECK (subtotal >= 0),
    delivery_fee NUMERIC(12, 2) NOT NULL CHECK (delivery_fee >= 0),
    store_delivery_fees NUMERIC(12, 2) NOT NULL DEFAULT 0 CHECK (store_delivery_fees >= 0),
    platform_fee NUMERIC(12, 2) NOT NULL CHECK (platform_fee >= 0),
    total NUMERIC(12, 2) NOT NULL CHECK (total >= 0),
    currency CHAR(3) NOT NULL DEFAULT 'INR',
    status VARCHAR(24) NOT NULL DEFAULT 'placed'
        CHECK (status IN ('placed', 'cancelled', 'delivered')),
    payment_status VARCHAR(24) NOT NULL DEFAULT 'not_started'
        CHECK (payment_status IN ('not_started', 'pending', 'paid', 'failed', 'refunded')),
    payment_provider VARCHAR(60),
    payment_reference VARCHAR(150),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS customer_orders_customer_created_idx
    ON customer_orders (customer_id, created_at DESC);
CREATE INDEX IF NOT EXISTS customer_orders_driver_created_idx
    ON customer_orders (delivery_person_id, created_at DESC);

CREATE TABLE IF NOT EXISTS customer_order_items (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES customer_orders(id) ON DELETE CASCADE,
    product_id BIGINT NOT NULL,
    shop_id BIGINT NOT NULL,
    product_name VARCHAR(255) NOT NULL,
    shop_name VARCHAR(255) NOT NULL,
    product_type VARCHAR(255) NOT NULL DEFAULT '',
    unit VARCHAR(30) NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    unit_price NUMERIC(12, 2) NOT NULL CHECK (unit_price >= 0),
    packaging_charge NUMERIC(12, 2) NOT NULL DEFAULT 0 CHECK (packaging_charge >= 0),
    line_total NUMERIC(12, 2) NOT NULL CHECK (line_total >= 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE customer_order_items
    ADD COLUMN IF NOT EXISTS packaging_charge NUMERIC(12, 2) NOT NULL DEFAULT 0
        CHECK (packaging_charge >= 0);

CREATE INDEX IF NOT EXISTS customer_order_items_order_idx
    ON customer_order_items (order_id, id);
