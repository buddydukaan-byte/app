-- Delivery partner accounts and authentication.
-- Run after database/admin_portal.sql so application review permissions exist.

CREATE TABLE IF NOT EXISTS delivery_persons (
    id BIGSERIAL PRIMARY KEY,
    full_name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    phone VARCHAR(20) NOT NULL,
    profile_image_url TEXT,
    password_hash VARCHAR(255) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending_email'
        CHECK (status IN ('pending_email', 'pending_review', 'active', 'rejected', 'suspended')),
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

ALTER TABLE delivery_persons
    DROP CONSTRAINT IF EXISTS delivery_persons_profile_image_url_length_check;
ALTER TABLE delivery_persons
    ADD CONSTRAINT delivery_persons_profile_image_url_length_check
    CHECK (
        profile_image_url IS NULL
        OR (length(profile_image_url) <= 2048 AND profile_image_url <> '')
    );

CREATE UNIQUE INDEX IF NOT EXISTS delivery_persons_email_lower_uq
    ON delivery_persons (LOWER(email));
CREATE UNIQUE INDEX IF NOT EXISTS delivery_persons_verification_token_hash_uq
    ON delivery_persons (verification_token_hash)
    WHERE verification_token_hash IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS delivery_persons_reset_token_hash_uq
    ON delivery_persons (reset_token_hash)
    WHERE reset_token_hash IS NOT NULL;
CREATE INDEX IF NOT EXISTS delivery_persons_status_created_idx
    ON delivery_persons (status, created_at);

CREATE TABLE IF NOT EXISTS delivery_auth_attempts (
    id BIGSERIAL PRIMARY KEY,
    email_hash CHAR(64) NOT NULL,
    ip_address INET NOT NULL,
    attempted_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS delivery_auth_attempts_email_time_idx
    ON delivery_auth_attempts (email_hash, attempted_at);
CREATE INDEX IF NOT EXISTS delivery_auth_attempts_ip_time_idx
    ON delivery_auth_attempts (ip_address, attempted_at);

CREATE TABLE IF NOT EXISTS delivery_email_requests (
    id BIGSERIAL PRIMARY KEY,
    request_type VARCHAR(24) NOT NULL
        CHECK (request_type IN ('signup', 'verification', 'password_reset')),
    email_hash CHAR(64) NOT NULL,
    ip_address INET NOT NULL,
    requested_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS delivery_email_requests_email_time_idx
    ON delivery_email_requests (request_type, email_hash, requested_at);
CREATE INDEX IF NOT EXISTS delivery_email_requests_ip_time_idx
    ON delivery_email_requests (request_type, ip_address, requested_at);

INSERT INTO admin_permissions (code, description)
VALUES
    ('admin.delivery_persons.view', 'View delivery partner applications'),
    ('admin.delivery_persons.manage', 'Approve or reject delivery partner applications')
ON CONFLICT (code) DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role_row.id, permission_row.id
FROM admin_roles AS role_row
CROSS JOIN admin_permissions AS permission_row
WHERE role_row.slug = 'admin'
  AND permission_row.code IN ('admin.delivery_persons.view', 'admin.delivery_persons.manage')
ON CONFLICT DO NOTHING;

INSERT INTO admin_role_permissions (role_id, permission_id)
SELECT role_row.id, permission_row.id
FROM admin_roles AS role_row
JOIN admin_permissions AS permission_row
  ON permission_row.code = 'admin.delivery_persons.view'
WHERE role_row.slug = 'staff'
ON CONFLICT DO NOTHING;
