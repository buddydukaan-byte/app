-- Configurable maximum distance from a customer's selected delivery address
-- for stores whose products appear in the customer catalog.
-- Run after database/admin_portal.sql.

BEGIN;

CREATE TABLE IF NOT EXISTS customer_catalog_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value NUMERIC(8, 2) NOT NULL
        CHECK (setting_value >= 0.1 AND setting_value <= 100),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO customer_catalog_settings (setting_key, setting_value)
VALUES ('store_radius_km', 3.00)
ON CONFLICT (setting_key) DO NOTHING;

INSERT INTO admin_permissions (code, description)
VALUES
    ('admin.customer_catalog.view', 'View customer catalog settings'),
    ('admin.customer_catalog.manage', 'Change customer catalog settings')
ON CONFLICT (code) DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role_row.id, permission_row.id
FROM admin_roles AS role_row
CROSS JOIN admin_permissions AS permission_row
WHERE role_row.slug = 'admin'
  AND permission_row.code IN (
      'admin.customer_catalog.view',
      'admin.customer_catalog.manage'
  )
ON CONFLICT DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role_row.id, permission_row.id
FROM admin_roles AS role_row
JOIN admin_permissions AS permission_row
  ON permission_row.code = 'admin.customer_catalog.view'
WHERE role_row.slug = 'staff'
ON CONFLICT DO NOTHING;

COMMIT;
