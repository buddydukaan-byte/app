-- Extend delivery tracking with customer-visible partner phases.
-- Run once after database/delivery_tracking.sql.

ALTER TABLE delivery_tracking_sessions
    DROP CONSTRAINT IF EXISTS delivery_tracking_sessions_status_check;
ALTER TABLE delivery_tracking_sessions
    ADD CONSTRAINT delivery_tracking_sessions_status_check
    CHECK (status IN (
        'pending_partner_acceptance', 'assigned',
        'going_to_shop', 'arrived_at_shop', 'collecting',
        'picked_up', 'in_transit', 'delivered', 'cancelled'
    ));

ALTER TABLE delivery_tracking_events
    DROP CONSTRAINT IF EXISTS delivery_tracking_events_to_status_check;
ALTER TABLE delivery_tracking_events
    ADD CONSTRAINT delivery_tracking_events_to_status_check
    CHECK (to_status IN (
        'pending_partner_acceptance', 'assigned',
        'going_to_shop', 'arrived_at_shop', 'collecting',
        'picked_up', 'in_transit', 'delivered', 'cancelled'
    ));

ALTER TABLE delivery_tracking_sessions
    ALTER COLUMN status TYPE VARCHAR(32),
    ALTER COLUMN status SET DEFAULT 'pending_partner_acceptance';

ALTER TABLE delivery_tracking_sessions
    ADD COLUMN IF NOT EXISTS accepted_at TIMESTAMPTZ;

ALTER TABLE delivery_tracking_events
    ALTER COLUMN from_status TYPE VARCHAR(32),
    ALTER COLUMN to_status TYPE VARCHAR(32);
