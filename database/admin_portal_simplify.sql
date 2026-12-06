-- Apply once to an existing portal database before deploying the simplified admin code.
-- Verified accounts awaiting approval are activated and converted to the Staff role.

BEGIN;

INSERT INTO admin_roles (name, slug, is_system)
VALUES ('Staff', 'staff', TRUE)
ON CONFLICT (slug) DO UPDATE SET name = EXCLUDED.name, is_system = TRUE;

INSERT INTO admin_permissions (code, description) VALUES
    ('admin.dashboard.view', 'View the admin dashboard'),
    ('admin.checkout_pricing.view', 'View checkout pricing settings'),
    ('admin.checkout_pricing.manage', 'Change checkout pricing settings'),
    ('admin.customer_catalog.view', 'View customer catalog settings'),
    ('admin.customer_catalog.manage', 'Change customer catalog settings')
ON CONFLICT (code) DO NOTHING;

DELETE FROM admin_permissions WHERE code IN ('admin.users.manage', 'admin.roles.manage');

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM admin_roles r
CROSS JOIN admin_permissions p
WHERE r.slug = 'admin'
ON CONFLICT DO NOTHING;

DELETE FROM admin_role_permissions
WHERE role_id = (SELECT id FROM admin_roles WHERE slug = 'staff');

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM admin_roles r
JOIN admin_permissions p ON p.code IN (
    'admin.dashboard.view',
    'admin.checkout_pricing.view',
    'admin.customer_catalog.view'
)
WHERE r.slug = 'staff';

UPDATE admin_users
SET status = 'active', updated_at = NOW()
WHERE status = 'pending_approval' AND email_verified_at IS NOT NULL;

DELETE FROM admin_user_roles ur
USING admin_users u, admin_roles assigned_role
WHERE ur.user_id = u.id
  AND assigned_role.id = ur.role_id
  AND u.status = 'active'
  AND u.email_verified_at IS NOT NULL
  AND assigned_role.slug <> 'admin'
  AND EXISTS (
      SELECT 1
      FROM admin_user_roles admin_ur
      JOIN admin_roles admin_role ON admin_role.id = admin_ur.role_id
      WHERE admin_ur.user_id = u.id AND admin_role.slug = 'admin'
  );

DELETE FROM admin_user_roles ur
USING admin_users u
WHERE ur.user_id = u.id
  AND u.status = 'active'
  AND u.email_verified_at IS NOT NULL
  AND NOT EXISTS (
      SELECT 1
      FROM admin_user_roles admin_ur
      JOIN admin_roles admin_role ON admin_role.id = admin_ur.role_id
      WHERE admin_ur.user_id = u.id AND admin_role.slug = 'admin'
  );

INSERT INTO admin_user_roles (user_id, role_id)
SELECT u.id, r.id
FROM admin_users u
CROSS JOIN admin_roles r
WHERE u.status = 'active'
  AND u.email_verified_at IS NOT NULL
  AND r.slug = 'staff'
  AND NOT EXISTS (
      SELECT 1
      FROM admin_user_roles ur
      JOIN admin_roles existing_role ON existing_role.id = ur.role_id
      WHERE ur.user_id = u.id AND existing_role.slug = 'admin'
  )
ON CONFLICT DO NOTHING;

COMMIT;
