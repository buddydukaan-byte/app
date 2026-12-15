-- Delivery tracking records for the Maps module.
-- Run after shops, customers, and delivery_persons have been created.
-- order_reference remains an application-level link to customer_orders.
-- customers and cust_address are initialized by CustomerAuth; shops are created
-- by the application schema; delivery_persons
-- is created by database/delivery_portal.sql.

CREATE TABLE IF NOT EXISTS delivery_tracking_sessions (
    id BIGSERIAL PRIMARY KEY,
    order_reference VARCHAR(100) NOT NULL UNIQUE,
    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    delivery_person_id BIGINT NOT NULL REFERENCES delivery_persons(id) ON DELETE RESTRICT,
    delivery_address TEXT NOT NULL,
    destination_latitude NUMERIC(10, 8) NOT NULL,
    destination_longitude NUMERIC(11, 8) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending_partner_acceptance'
        CHECK (status IN (
            'pending_partner_acceptance', 'assigned',
            'going_to_shop', 'arrived_at_shop', 'collecting',
            'picked_up', 'in_transit', 'delivered', 'cancelled'
        )),
    driver_latitude NUMERIC(10, 8),
    driver_longitude NUMERIC(11, 8),
    driver_accuracy_meters NUMERIC(7, 2),
    driver_heading_degrees NUMERIC(5, 2),
    driver_speed_mps NUMERIC(7, 2),
    location_updated_at TIMESTAMPTZ,
    assigned_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    accepted_at TIMESTAMPTZ,
    delivered_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CHECK (destination_latitude BETWEEN -90 AND 90),
    CHECK (destination_longitude BETWEEN -180 AND 180),
    CHECK ((driver_latitude IS NULL) = (driver_longitude IS NULL)),
    CHECK (driver_latitude IS NULL OR driver_latitude BETWEEN -90 AND 90),
    CHECK (driver_longitude IS NULL OR driver_longitude BETWEEN -180 AND 180),
    CHECK (driver_accuracy_meters IS NULL OR driver_accuracy_meters >= 0),
    CHECK (driver_heading_degrees IS NULL OR driver_heading_degrees BETWEEN 0 AND 360),
    CHECK (driver_speed_mps IS NULL OR driver_speed_mps >= 0),
    CHECK ((status = 'delivered') = (delivered_at IS NOT NULL))
);

CREATE INDEX IF NOT EXISTS delivery_tracking_customer_status_idx
    ON delivery_tracking_sessions (customer_id, status, created_at DESC);
CREATE INDEX IF NOT EXISTS delivery_tracking_driver_status_idx
    ON delivery_tracking_sessions (delivery_person_id, status, assigned_at);
CREATE INDEX IF NOT EXISTS delivery_tracking_driver_delivered_idx
    ON delivery_tracking_sessions (delivery_person_id, delivered_at DESC)
    WHERE status = 'delivered';

DO $$
DECLARE
    shops_id_attnum SMALLINT;
BEGIN
    IF to_regclass('public.shops') IS NULL THEN
        RAISE EXCEPTION 'The shops table is missing. Run database/complete_schema.sql first.';
    END IF;

    SELECT attnum
    INTO shops_id_attnum
    FROM pg_attribute
    WHERE attrelid = 'public.shops'::regclass
      AND attname = 'id'
      AND NOT attisdropped;

    IF shops_id_attnum IS NULL THEN
        RAISE EXCEPTION 'The shops table has no id column.';
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM pg_index
        WHERE indrelid = 'public.shops'::regclass
          AND indisunique
          AND indisvalid
          AND indpred IS NULL
          AND indnkeyatts = 1
          AND indkey[0] = shops_id_attnum
    ) THEN
        CREATE UNIQUE INDEX IF NOT EXISTS delivery_tracking_shops_id_unique_idx
            ON public.shops (id);
    END IF;
END
$$;

CREATE TABLE IF NOT EXISTS delivery_tracking_stops (
    id BIGSERIAL PRIMARY KEY,
    tracking_session_id BIGINT NOT NULL
        REFERENCES delivery_tracking_sessions(id) ON DELETE CASCADE,
    shop_id BIGINT REFERENCES shops(id) ON DELETE SET NULL,
    stop_order SMALLINT NOT NULL CHECK (stop_order > 0),
    store_name VARCHAR(255) NOT NULL,
    store_address TEXT NOT NULL,
    latitude NUMERIC(10, 8) NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude NUMERIC(11, 8) NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    status VARCHAR(16) NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'completed')),
    completed_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (tracking_session_id, stop_order),
    CHECK ((status = 'completed') = (completed_at IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS delivery_tracking_stops_session_idx
    ON delivery_tracking_stops (tracking_session_id, stop_order);

CREATE TABLE IF NOT EXISTS delivery_tracking_events (
    id BIGSERIAL PRIMARY KEY,
    tracking_session_id BIGINT NOT NULL
        REFERENCES delivery_tracking_sessions(id) ON DELETE CASCADE,
    actor_type VARCHAR(24) NOT NULL CHECK (actor_type IN ('system', 'delivery_person')),
    from_status VARCHAR(32),
    to_status VARCHAR(32) NOT NULL
        CHECK (to_status IN (
            'pending_partner_acceptance', 'assigned',
            'going_to_shop', 'arrived_at_shop', 'collecting',
            'picked_up', 'in_transit', 'delivered', 'cancelled'
        )),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS delivery_tracking_events_session_idx
    ON delivery_tracking_events (tracking_session_id, created_at DESC);
