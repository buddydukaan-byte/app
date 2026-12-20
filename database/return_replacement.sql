-- Product return/replacement policies and customer request workflow.
-- Apply after database/customer_orders.sql and database/delivery_tracking.sql.

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS return_replacement_policy VARCHAR(20) NOT NULL DEFAULT 'none',
    ADD COLUMN IF NOT EXISTS return_replacement_window_days INTEGER;

ALTER TABLE products
    DROP CONSTRAINT IF EXISTS products_return_replacement_policy_check;
ALTER TABLE products
    ADD CONSTRAINT products_return_replacement_policy_check
        CHECK (
            (return_replacement_policy = 'none' AND return_replacement_window_days IS NULL)
            OR (
                return_replacement_policy IN ('return', 'replacement', 'both')
                AND return_replacement_window_days IS NOT NULL
                AND return_replacement_window_days >= 1
            )
        );

ALTER TABLE customer_order_items
    ADD COLUMN IF NOT EXISTS return_replacement_policy_snapshot VARCHAR(20) NOT NULL DEFAULT 'none',
    ADD COLUMN IF NOT EXISTS return_replacement_window_days_snapshot INTEGER,
    ADD COLUMN IF NOT EXISTS return_replacement_policy_snapshot_captured BOOLEAN NOT NULL DEFAULT FALSE;

ALTER TABLE customer_order_items
    DROP CONSTRAINT IF EXISTS customer_order_items_return_replacement_policy_check;
ALTER TABLE customer_order_items
    ADD CONSTRAINT customer_order_items_return_replacement_policy_check
        CHECK (
            (return_replacement_policy_snapshot = 'none' AND return_replacement_window_days_snapshot IS NULL)
            OR (
                return_replacement_policy_snapshot IN ('return', 'replacement', 'both')
                AND return_replacement_window_days_snapshot IS NOT NULL
                AND return_replacement_window_days_snapshot >= 1
            )
        );

-- Backfill legacy orders once from each product's current shop policy. The capture flag
-- prevents rerunning this migration from changing eligibility for newer orders.
UPDATE customer_order_items AS item
SET return_replacement_policy_snapshot = product.return_replacement_policy,
    return_replacement_window_days_snapshot = product.return_replacement_window_days,
    return_replacement_policy_snapshot_captured = TRUE
FROM products AS product
WHERE item.product_id = product.id
  AND item.return_replacement_policy_snapshot_captured = FALSE
  AND item.return_replacement_policy_snapshot = 'none'
  AND product.return_replacement_policy <> 'none';

UPDATE customer_order_items
SET return_replacement_policy_snapshot_captured = TRUE
WHERE return_replacement_policy_snapshot_captured = FALSE
  AND return_replacement_policy_snapshot <> 'none';

CREATE TABLE IF NOT EXISTS return_replacement_requests (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES customer_orders(id) ON DELETE CASCADE,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    shop_id BIGINT NOT NULL REFERENCES shops(id) ON DELETE RESTRICT,
    status VARCHAR(40) NOT NULL DEFAULT 'requested'
        CHECK (status IN (
            'requested', 'approved', 'rejected',
            'awaiting_customer_confirmation', 'completed'
        )),
    details TEXT NOT NULL CHECK (CHAR_LENGTH(BTRIM(details)) BETWEEN 10 AND 1000),
    shop_response TEXT,
    handoff_method VARCHAR(40)
        CHECK (handoff_method IS NULL OR handoff_method IN (
            'customer_visits_shop', 'shopkeeper_visits_customer'
        )),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    approved_at TIMESTAMPTZ,
    rejected_at TIMESTAMPTZ,
    handoff_completed_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ,
    CHECK (
        status NOT IN ('approved', 'awaiting_customer_confirmation', 'completed')
        OR handoff_method IS NOT NULL
    )
);

CREATE TABLE IF NOT EXISTS return_replacement_request_items (
    id BIGSERIAL PRIMARY KEY,
    request_id BIGINT NOT NULL
        REFERENCES return_replacement_requests(id) ON DELETE CASCADE,
    order_item_id BIGINT NOT NULL
        REFERENCES customer_order_items(id) ON DELETE RESTRICT,
    request_type VARCHAR(20) NOT NULL
        CHECK (request_type IN ('return', 'replacement')),
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (request_id, order_item_id)
);

CREATE INDEX IF NOT EXISTS return_replacement_requests_shop_status_idx
    ON return_replacement_requests (shop_id, status, created_at DESC);
CREATE INDEX IF NOT EXISTS return_replacement_requests_customer_idx
    ON return_replacement_requests (customer_id, created_at DESC);
CREATE INDEX IF NOT EXISTS return_replacement_requests_order_idx
    ON return_replacement_requests (order_id, created_at DESC);
CREATE INDEX IF NOT EXISTS return_replacement_request_items_order_item_idx
    ON return_replacement_request_items (order_item_id);
