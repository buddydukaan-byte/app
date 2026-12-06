-- Admin portal identity, email verification, built-in roles, and audit tables.
-- Run once against the same PostgreSQL database used by BuddyDukaan.
-- Set ADMIN_BOOTSTRAP_EMAIL in the server environment before inviting the initial administrator.
-- That email receives the first Administrator role after verification; the protected administrator manages role groups in the portal.

CREATE TABLE IF NOT EXISTS admin_users (
    id BIGSERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    full_name VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending_email'
        CHECK (status IN ('pending_email', 'pending_approval', 'active', 'rejected', 'suspended')),
    email_verified_at TIMESTAMPTZ,
    verification_token_hash CHAR(64),
    verification_expires_at TIMESTAMPTZ,
    verification_sent_at TIMESTAMPTZ,
    reset_token_hash CHAR(64),
    reset_expires_at TIMESTAMPTZ,
    reset_sent_at TIMESTAMPTZ,
    session_version INTEGER NOT NULL DEFAULT 0,
    last_login_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CHECK ((status = 'pending_email') = (email_verified_at IS NULL))
);

CREATE UNIQUE INDEX IF NOT EXISTS admin_users_email_lower_uq ON admin_users (LOWER(email));
CREATE UNIQUE INDEX IF NOT EXISTS admin_users_verification_token_hash_uq
    ON admin_users (verification_token_hash) WHERE verification_token_hash IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS admin_users_reset_token_hash_uq
    ON admin_users (reset_token_hash) WHERE reset_token_hash IS NOT NULL;
CREATE INDEX IF NOT EXISTS admin_users_status_created_idx
    ON admin_users (status, created_at);

CREATE TABLE IF NOT EXISTS admin_roles (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    slug VARCHAR(80) NOT NULL UNIQUE,
    is_system BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS admin_permissions (
    id BIGSERIAL PRIMARY KEY,
    code VARCHAR(100) NOT NULL UNIQUE,
    description VARCHAR(255) NOT NULL
);

CREATE TABLE IF NOT EXISTS admin_user_roles (
    user_id BIGINT NOT NULL REFERENCES admin_users(id) ON DELETE CASCADE,
    role_id BIGINT NOT NULL REFERENCES admin_roles(id) ON DELETE RESTRICT,
    assigned_by BIGINT REFERENCES admin_users(id) ON DELETE SET NULL,
    assigned_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (user_id, role_id)
);
CREATE INDEX IF NOT EXISTS admin_user_roles_role_idx ON admin_user_roles (role_id);

CREATE TABLE IF NOT EXISTS admin_role_permissions (
    role_id BIGINT NOT NULL REFERENCES admin_roles(id) ON DELETE CASCADE,
    permission_id BIGINT NOT NULL REFERENCES admin_permissions(id) ON DELETE CASCADE,
    PRIMARY KEY (role_id, permission_id)
);

CREATE TABLE IF NOT EXISTS admin_portal_state (
    id SMALLINT PRIMARY KEY CHECK (id = 1),
    bootstrap_admin_user_id BIGINT REFERENCES admin_users(id) ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
INSERT INTO admin_portal_state (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

CREATE TABLE IF NOT EXISTS admin_auth_attempts (
    id BIGSERIAL PRIMARY KEY,
    email_hash CHAR(64) NOT NULL,
    ip_address INET NOT NULL,
    attempted_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS admin_auth_attempts_email_time_idx
    ON admin_auth_attempts (email_hash, attempted_at);
CREATE INDEX IF NOT EXISTS admin_auth_attempts_ip_time_idx
    ON admin_auth_attempts (ip_address, attempted_at);

CREATE TABLE IF NOT EXISTS admin_email_requests (
    id BIGSERIAL PRIMARY KEY,
    request_type VARCHAR(24) NOT NULL CHECK (request_type IN ('signup', 'verification', 'password_reset')),
    email_hash CHAR(64) NOT NULL,
    ip_address INET NOT NULL,
    requested_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS admin_email_requests_email_time_idx
    ON admin_email_requests (request_type, email_hash, requested_at);
CREATE INDEX IF NOT EXISTS admin_email_requests_ip_time_idx
    ON admin_email_requests (request_type, ip_address, requested_at);

CREATE TABLE IF NOT EXISTS admin_audit_log (
    id BIGSERIAL PRIMARY KEY,
    actor_user_id BIGINT REFERENCES admin_users(id) ON DELETE SET NULL,
    action VARCHAR(100) NOT NULL,
    target_user_id BIGINT REFERENCES admin_users(id) ON DELETE SET NULL,
    details JSONB NOT NULL DEFAULT '{}'::JSONB,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS admin_audit_log_created_idx ON admin_audit_log (created_at DESC);

INSERT INTO admin_roles (name, slug, is_system)
VALUES ('Administrator', 'admin', TRUE)
ON CONFLICT (slug) DO NOTHING;

INSERT INTO admin_roles (name, slug, is_system)
VALUES ('Staff', 'staff', TRUE)
ON CONFLICT (slug) DO UPDATE SET name = EXCLUDED.name, is_system = TRUE;

INSERT INTO admin_permissions (code, description) VALUES
    ('admin.dashboard.view', 'View the admin dashboard'),
    ('admin.checkout_pricing.view', 'View checkout pricing settings'),
    ('admin.checkout_pricing.manage', 'Change checkout pricing settings'),
    ('admin.customer_catalog.view', 'View customer catalog settings'),
    ('admin.customer_catalog.manage', 'Change customer catalog settings'),
    ('admin.delivery_persons.view', 'View delivery partner applications'),
    ('admin.delivery_persons.manage', 'Approve or reject delivery partner applications')
ON CONFLICT (code) DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT ar.id, ap.id
FROM admin_roles ar
CROSS JOIN admin_permissions ap
WHERE ar.slug = 'admin'
ON CONFLICT DO NOTHING;

DELETE FROM admin_role_permissions
WHERE role_id = (SELECT id FROM admin_roles WHERE slug = 'staff');

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT ar.id, ap.id
FROM admin_roles ar
JOIN admin_permissions ap ON ap.code IN (
    'admin.dashboard.view',
    'admin.checkout_pricing.view',
    'admin.customer_catalog.view',
    'admin.delivery_persons.view'
)
WHERE ar.slug = 'staff'
ON CONFLICT DO NOTHING;
