-- Customer feedback and post-delivery concerns.
-- Run after database/customer_orders.sql and database/delivery_tracking.sql.

CREATE TABLE IF NOT EXISTS customer_order_feedback (
    id BIGSERIAL PRIMARY KEY,
    order_reference VARCHAR(100) NOT NULL
        REFERENCES customer_orders(order_reference) ON DELETE CASCADE,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    recipient_type VARCHAR(24) NOT NULL
        CHECK (recipient_type IN ('shopkeeper', 'delivery_partner')),
    recipient_scope VARCHAR(100) NOT NULL,
    shop_id BIGINT REFERENCES shops(id) ON DELETE CASCADE,
    rating SMALLINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment TEXT NOT NULL CHECK (
        CHAR_LENGTH(BTRIM(comment)) <= 1000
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

ALTER TABLE customer_order_feedback
    ADD COLUMN IF NOT EXISTS recipient_scope VARCHAR(100),
    ADD COLUMN IF NOT EXISTS shop_id BIGINT REFERENCES shops(id) ON DELETE CASCADE;

UPDATE customer_order_feedback
SET recipient_scope = CASE
        WHEN recipient_type = 'delivery_partner' THEN 'delivery_partner'
        ELSE 'shopkeeper:' || shop_id::TEXT
    END
WHERE recipient_scope IS NULL;

DELETE FROM customer_order_feedback
WHERE recipient_type = 'shopkeeper' AND shop_id IS NULL;

ALTER TABLE customer_order_feedback
    ALTER COLUMN recipient_scope SET NOT NULL;

ALTER TABLE customer_order_feedback
    DROP CONSTRAINT IF EXISTS customer_order_feedback_order_reference_recipient_type_key;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'customer_order_feedback_order_reference_scope_key'
          AND conrelid = 'public.customer_order_feedback'::regclass
    ) THEN
        ALTER TABLE customer_order_feedback
            ADD CONSTRAINT customer_order_feedback_order_reference_scope_key
            UNIQUE (order_reference, recipient_scope);
    END IF;
END
$$;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'customer_order_feedback_recipient_scope_check'
          AND conrelid = 'public.customer_order_feedback'::regclass
    ) THEN
        ALTER TABLE customer_order_feedback
            ADD CONSTRAINT customer_order_feedback_recipient_scope_check
            CHECK (
                (recipient_type = 'delivery_partner'
                    AND recipient_scope = 'delivery_partner'
                    AND shop_id IS NULL)
                OR
                (recipient_type = 'shopkeeper'
                    AND recipient_scope = 'shopkeeper:' || shop_id::TEXT
                    AND shop_id IS NOT NULL)
            );
    END IF;
END
$$;

CREATE INDEX IF NOT EXISTS customer_order_feedback_recipient_idx
    ON customer_order_feedback (recipient_type, order_reference);

CREATE TABLE IF NOT EXISTS customer_order_concerns (
    id BIGSERIAL PRIMARY KEY,
    order_reference VARCHAR(100) NOT NULL
        REFERENCES customer_orders(order_reference) ON DELETE CASCADE,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    request_type VARCHAR(16) NOT NULL
        CHECK (request_type IN ('concern', 'complaint')),
    category VARCHAR(24) NOT NULL
        CHECK (category IN ('delivery', 'product', 'billing', 'other')),
    details TEXT NOT NULL CHECK (
        CHAR_LENGTH(BTRIM(details)) BETWEEN 10 AND 1000
    ),
    status VARCHAR(16) NOT NULL DEFAULT 'open'
        CHECK (status IN ('open', 'in_progress', 'resolved', 'closed')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS customer_order_concerns_customer_idx
    ON customer_order_concerns (customer_id, created_at DESC);
CREATE INDEX IF NOT EXISTS customer_order_concerns_order_idx
    ON customer_order_concerns (order_reference, created_at DESC);
