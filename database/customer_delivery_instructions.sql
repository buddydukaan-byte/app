-- Customer delivery instructions for delivery partners and pickup stores.
-- Run after database/customer_orders.sql, database/delivery_tracking.sql,
-- and database/delivery_optimization.sql.

CREATE TABLE IF NOT EXISTS customer_delivery_instructions (
    id BIGSERIAL PRIMARY KEY,
    order_reference VARCHAR(100) NOT NULL
        REFERENCES customer_orders(order_reference) ON DELETE CASCADE,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    recipient_type VARCHAR(16) NOT NULL
        CHECK (recipient_type IN ('delivery_partner', 'shopkeeper')),
    recipient_scope VARCHAR(100) NOT NULL,
    shop_id BIGINT REFERENCES shops(id) ON DELETE CASCADE,
    instruction TEXT NOT NULL CHECK (
        CHAR_LENGTH(BTRIM(instruction)) BETWEEN 1 AND 500
    ),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (order_reference, recipient_scope),
    CHECK (
        (recipient_type = 'delivery_partner'
            AND recipient_scope = 'delivery_partner'
            AND shop_id IS NULL)
        OR
        (recipient_type = 'shopkeeper'
            AND recipient_scope = 'shopkeeper:' || shop_id::TEXT
            AND shop_id IS NOT NULL)
    )
);

CREATE INDEX IF NOT EXISTS customer_delivery_instructions_customer_idx
    ON customer_delivery_instructions (customer_id, updated_at DESC);
CREATE INDEX IF NOT EXISTS customer_delivery_instructions_shop_idx
    ON customer_delivery_instructions (shop_id, order_reference)
    WHERE recipient_type = 'shopkeeper';
