-- Global shop order service levels and per-order deadline snapshots.
-- Run after database/shop_order_acceptance.sql and database/admin_portal.sql.

BEGIN;

CREATE TABLE IF NOT EXISTS shop_order_policy_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value INTEGER NOT NULL CHECK (setting_value BETWEEN 1 AND 480),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO shop_order_policy_settings (setting_key, setting_value) VALUES
    ('acceptance_deadline_minutes', 5),
    ('preparation_deadline_minutes', 30)
ON CONFLICT (setting_key) DO NOTHING;

ALTER TABLE customer_order_shop_allocations
    ADD COLUMN IF NOT EXISTS shop_accept_by TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS shop_prepare_by TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS shop_prepared_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS shop_acceptance_reviewed_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS shop_preparation_reviewed_at TIMESTAMPTZ;

ALTER TABLE customer_order_shop_allocations
    DROP CONSTRAINT IF EXISTS customer_order_shop_allocations_shop_order_status_check;

ALTER TABLE customer_order_shop_allocations
    ADD CONSTRAINT customer_order_shop_allocations_shop_order_status_check
        CHECK (shop_order_status IN ('pending', 'accepted', 'ready'));

UPDATE customer_order_shop_allocations AS allocation
SET shop_accept_by = orders.created_at
    + (settings.setting_value * INTERVAL '1 minute')
FROM customer_orders AS orders
CROSS JOIN shop_order_policy_settings AS settings
WHERE allocation.order_id = orders.id
  AND allocation.shop_order_status IN ('pending', 'accepted', 'ready')
  AND allocation.shop_accept_by IS NULL
  AND settings.setting_key = 'acceptance_deadline_minutes';

UPDATE customer_order_shop_allocations AS allocation
SET shop_prepare_by = allocation.shop_accepted_at
    + (settings.setting_value * INTERVAL '1 minute')
FROM shop_order_policy_settings AS settings
WHERE allocation.shop_order_status IN ('accepted', 'ready')
  AND allocation.shop_accepted_at IS NOT NULL
  AND allocation.shop_prepare_by IS NULL
  AND settings.setting_key = 'preparation_deadline_minutes';

INSERT INTO admin_permissions (code, description) VALUES
    ('admin.shop_order_policy.view', 'View shop order service-level rules and overdue orders'),
    ('admin.shop_order_policy.manage', 'Change global shop order service-level rules')
ON CONFLICT (code) DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role.id, permission.id
FROM admin_roles AS role
CROSS JOIN admin_permissions AS permission
WHERE role.slug = 'admin'
  AND permission.code IN ('admin.shop_order_policy.view', 'admin.shop_order_policy.manage')
ON CONFLICT DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role.id, permission.id
FROM admin_roles AS role
JOIN admin_permissions AS permission
  ON permission.code = 'admin.shop_order_policy.view'
WHERE role.slug = 'staff'
ON CONFLICT DO NOTHING;

COMMIT;
