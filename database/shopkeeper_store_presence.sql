-- Live shopkeeper presence and Admin store enable/disable controls.
-- Run after database/shop_order_policy.sql and database/admin_portal.sql.

BEGIN;

ALTER TABLE shops
    ADD COLUMN IF NOT EXISTS order_inbox_last_seen_at TIMESTAMPTZ;

CREATE INDEX IF NOT EXISTS shops_active_inbox_presence_idx
    ON shops (order_inbox_last_seen_at DESC)
    WHERE is_active IS TRUE AND is_online IS TRUE;

INSERT INTO admin_permissions (code, description) VALUES
    ('admin.store_management.view', 'View shop status and live availability'),
    ('admin.store_management.manage', 'Enable or disable shops')
ON CONFLICT (code) DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role.id, permission.id
FROM admin_roles AS role
CROSS JOIN admin_permissions AS permission
WHERE role.slug = 'admin'
  AND permission.code IN ('admin.store_management.view', 'admin.store_management.manage')
ON CONFLICT DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role.id, permission.id
FROM admin_roles AS role
JOIN admin_permissions AS permission
  ON permission.code = 'admin.store_management.view'
WHERE role.slug = 'staff'
ON CONFLICT DO NOTHING;

COMMIT;
