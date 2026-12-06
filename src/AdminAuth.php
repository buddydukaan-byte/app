<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

final class AdminAuth
{
    private const SUPER_ADMIN_EMAIL = 'buddydukaan@gmail.com';

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
        // The configured PostgreSQL pooler aborts transactions on subsequent server-side prepares.
        $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name('BUDDYDUKAAN_ADMIN');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/Admin',
            'secure' => !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function isProtectedAdminEmail(string $email): bool
    {
        return strtolower(trim($email)) === self::SUPER_ADMIN_EMAIL;
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['admin_csrf_token'])) {
            $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['admin_csrf_token'];
    }

    public function verifyCsrf($token): bool
    {
        return is_string($token)
            && isset($_SESSION['admin_csrf_token'])
            && hash_equals($_SESSION['admin_csrf_token'], $token);
    }

    public function register(string $name, string $email, string $password): void
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if ($name === '' || strlen($name) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 255 || strlen($password) < 12 || strlen($password) > 1024) {
            throw new InvalidArgumentException('Enter a valid name and email, and use a password of at least 12 characters.');
        }
        if (!$this->allowEmailRequest('signup', $email, 5, 15)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        try {
            $statement = $this->db->prepare(
                "INSERT INTO admin_users
                    (email, full_name, password_hash, verification_token_hash, verification_expires_at, verification_sent_at)
                 VALUES (?, ?, ?, ?, NOW() + INTERVAL '24 hours', NOW())"
            );
            $statement->execute([$email, $name, password_hash($password, PASSWORD_DEFAULT), hash('sha256', $token)]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23505') {
                return;
            }
            throw $exception;
        }

        try {
            $this->sendPortalEmail($email, $name, 'Verify your admin portal email', 'verify', $token, 24);
        } catch (Throwable $exception) {
            error_log('Admin verification email delivery failed: ' . $exception->getMessage());
        }
    }

    public function resendVerification(string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (!$this->allowEmailRequest('verification', $email, 3, 15)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "SELECT id, full_name FROM admin_users
                 WHERE email = ? AND status = 'pending_email'
                   AND (verification_sent_at IS NULL OR verification_sent_at < NOW() - INTERVAL '1 minute')
                 FOR UPDATE"
            );
            $statement->execute([$email]);
            $user = $statement->fetch();
            if (!$user) {
                $this->db->commit();
                return;
            }
            $update = $this->db->prepare(
                "UPDATE admin_users
                 SET verification_token_hash = ?, verification_expires_at = NOW() + INTERVAL '24 hours',
                     verification_sent_at = NOW(), updated_at = NOW()
                 WHERE id = ?"
            );
            $update->execute([hash('sha256', $token), $user['id']]);
            $this->db->commit();
            $this->sendPortalEmail($email, $user['full_name'], 'Verify your admin portal email', 'verify', $token, 24);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function verifyEmail(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new InvalidArgumentException('This verification link is invalid or expired.');
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "SELECT id, email FROM admin_users
                 WHERE verification_token_hash = ? AND verification_expires_at > NOW()
                   AND status = 'pending_email'
                 FOR UPDATE"
            );
            $statement->execute([hash('sha256', $token)]);
            $user = $statement->fetch();
            if (!$user) {
                throw new InvalidArgumentException('This verification link is invalid or expired.');
            }

            $state = $this->db->query('SELECT bootstrap_admin_user_id FROM admin_portal_state WHERE id = 1 FOR UPDATE')->fetch();
            if (!$state) {
                throw new RuntimeException('Admin portal database setup is incomplete.');
            }

            $bootstrapEmail = strtolower(trim((string)($_ENV['ADMIN_BOOTSTRAP_EMAIL'] ?? '')));
            $isBootstrap = empty($state['bootstrap_admin_user_id'])
                && $bootstrapEmail !== ''
                && hash_equals($bootstrapEmail, strtolower($user['email']));

            $roleSlug = $isBootstrap ? 'admin' : 'staff';
            $roleQuery = $this->db->prepare(
                "SELECT id FROM admin_roles WHERE slug = ? AND is_system = TRUE FOR SHARE"
            );
            $roleQuery->execute([$roleSlug]);
            $roleId = $roleQuery->fetchColumn();
            if ($roleId === false) {
                throw new RuntimeException('Admin portal roles are not initialized.');
            }

            $assign = $this->db->prepare(
                'INSERT INTO admin_user_roles (user_id, role_id)
                 VALUES (?, ?) ON CONFLICT DO NOTHING'
            );
            $assign->execute([$user['id'], $roleId]);

            $update = $this->db->prepare(
                'UPDATE admin_users
                 SET status = ?, email_verified_at = NOW(), verification_token_hash = NULL,
                     verification_expires_at = NULL, updated_at = NOW()
                 WHERE id = ?'
            );
            $update->execute(['active', $user['id']]);

            if ($isBootstrap) {
                $claim = $this->db->prepare('UPDATE admin_portal_state SET bootstrap_admin_user_id = ? WHERE id = 1');
                $claim->execute([$user['id']]);
                $this->audit(null, 'bootstrap_admin_created', (int)$user['id']);
            } else {
                $this->audit(null, 'member_email_verified', (int)$user['id'], ['role' => 'staff']);
            }

            $this->db->commit();
            return $isBootstrap
                ? 'Your email is verified and the administrator account is ready. You can sign in.'
                : 'Your email is verified and portal access is ready. You can sign in.';
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function login(string $email, string $password): string
    {
        $email = strtolower(trim($email));
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
        if (!$ip) {
            throw new RuntimeException('Could not verify the client address for sign-in.');
        }
        $emailHash = hash('sha256', $email);
        $prune = $this->db->prepare("DELETE FROM admin_auth_attempts WHERE attempted_at < NOW() - INTERVAL '24 hours'");
        $prune->execute();
        $this->db->beginTransaction();
        try {
            $lockStatement = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lockStatement->execute(['admin:login-rate-limit']);
            $lockStatement->fetchColumn();
            $throttle = $this->db->prepare(
                "SELECT COUNT(*) FROM admin_auth_attempts
                 WHERE attempted_at > NOW() - INTERVAL '15 minutes'
                   AND (email_hash = ? OR ip_address = ?::INET)"
            );
            $throttle->execute([$emailHash, $ip]);
            if ((int)$throttle->fetchColumn() >= 10) {
                $this->db->commit();
                throw new RuntimeException('Too many sign-in attempts. Please wait 15 minutes and try again.');
            }
            $attempt = $this->db->prepare('INSERT INTO admin_auth_attempts (email_hash, ip_address) VALUES (?, ?::INET)');
            $attempt->execute([$emailHash, $ip]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }

        if (strlen($email) > 255 || strlen($password) > 1024) {
            throw new InvalidArgumentException('Invalid email or password.');
        }
        $statement = $this->db->prepare('SELECT id, email, full_name, password_hash, status, session_version FROM admin_users WHERE email = ?');
        $statement->execute([$email]);
        $user = $statement->fetch();
        $hash = $user['password_hash'] ?? password_hash('nonexistent-admin-account', PASSWORD_DEFAULT);
        if (!password_verify($password, $hash) || !$user) {
            throw new InvalidArgumentException('Invalid email or password.');
        }

        if ($user['status'] !== 'active') {
            throw new InvalidArgumentException('Invalid email or password.');
        }

        $this->db->beginTransaction();
        try {
            $clear = $this->db->prepare('DELETE FROM admin_auth_attempts WHERE email_hash = ?');
            $clear->execute([$emailHash]);
            $lastLogin = $this->db->prepare('UPDATE admin_users SET last_login_at = NOW(), updated_at = NOW() WHERE id = ?');
            $lastLogin->execute([$user['id']]);
            $this->audit((int)$user['id'], 'login', (int)$user['id']);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }

        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Could not establish a secure admin session.');
        }
        $_SESSION['admin_user_id'] = (int)$user['id'];
        $_SESSION['admin_session_version'] = (int)$user['session_version'];
        $_SESSION['admin_authenticated_at'] = time();
        $_SESSION['admin_last_activity'] = time();
        unset($_SESSION['admin_csrf_token']);

        return 'Signed in.';
    }

    public function requestPasswordReset(string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (!$this->allowEmailRequest('password_reset', $email, 3, 15)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $statement = $this->db->prepare(
            "UPDATE admin_users
             SET reset_token_hash = ?, reset_expires_at = NOW() + INTERVAL '1 hour',
                 reset_sent_at = NOW(), updated_at = NOW()
             WHERE email = ? AND status = 'active'
               AND (reset_sent_at IS NULL OR reset_sent_at < NOW() - INTERVAL '1 minute')
             RETURNING full_name"
        );
        $statement->execute([$tokenHash, $email]);
        $user = $statement->fetch();
        if ($user) {
            try {
                $this->sendPortalEmail($email, $user['full_name'], 'Reset your admin portal password', 'reset', $token, 1);
            } catch (Throwable $exception) {
                error_log('Admin password reset email delivery failed; exception='
                    . get_class($exception) . '; ' . $exception->getMessage());
                try {
                    $clearFailedReset = $this->db->prepare(
                        'UPDATE admin_users
                         SET reset_token_hash = NULL, reset_expires_at = NULL, reset_sent_at = NULL
                         WHERE email = ? AND reset_token_hash = ?'
                    );
                    $clearFailedReset->execute([$email, $tokenHash]);
                } catch (Throwable $cleanupException) {
                    error_log('Failed to clear undelivered admin password reset token; exception='
                        . get_class($cleanupException) . '; ' . $cleanupException->getMessage());
                }
            }
        }
    }

    public function resetPassword(string $token, string $password): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || strlen($password) < 12 || strlen($password) > 1024) {
            throw new InvalidArgumentException('Use a valid reset link and a password of at least 12 characters.');
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "UPDATE admin_users
                 SET password_hash = ?, session_version = session_version + 1,
                     reset_token_hash = NULL, reset_expires_at = NULL,
                     reset_sent_at = NULL, updated_at = NOW()
                 WHERE reset_token_hash = ? AND reset_expires_at > NOW() AND status = 'active'
                 RETURNING id, email"
            );
            $statement->execute([password_hash($password, PASSWORD_DEFAULT), hash('sha256', $token)]);
            $user = $statement->fetch();
            if (!$user) {
                throw new InvalidArgumentException('This reset link is invalid or expired. Request a new one.');
            }
            $clearAttempts = $this->db->prepare('DELETE FROM admin_auth_attempts WHERE email_hash = ?');
            $clearAttempts->execute([hash('sha256', strtolower($user['email']))]);
            $this->audit((int)$user['id'], 'password_reset', (int)$user['id']);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function currentUser(): ?array
    {
        $userId = $_SESSION['admin_user_id'] ?? null;
        if (!$userId) {
            return null;
        }
        $now = time();
        if ($now - (int)($_SESSION['admin_last_activity'] ?? 0) > 1800
            || $now - (int)($_SESSION['admin_authenticated_at'] ?? 0) > 43200) {
            $this->logout();
            return null;
        }

        $statement = $this->db->prepare(
            "SELECT id, email, full_name, session_version FROM admin_users
             WHERE id = ? AND status = 'active' AND email_verified_at IS NOT NULL"
        );
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user || (int)$user['session_version'] !== (int)($_SESSION['admin_session_version'] ?? -1)) {
            $this->logout();
            return null;
        }
        $_SESSION['admin_last_activity'] = $now;
        return $user;
    }

    public function hasPermission(string $permission): bool
    {
        $user = $this->currentUser();
        if (!$user) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        $statement = $this->db->prepare(
            'SELECT 1
             FROM admin_user_roles ur
             JOIN admin_role_permissions rp ON rp.role_id = ur.role_id
             JOIN admin_permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = ? AND p.code = ?
             LIMIT 1'
        );
        $statement->execute([$user['id'], $permission]);
        return $statement->fetchColumn() !== false;
    }

    public function requirePermission(string $permission): void
    {
        if (!$this->currentUser()) {
            header('Location: index.php?action=login');
            exit;
        }
        if (!$this->hasPermission($permission)) {
            http_response_code(403);
            exit('You do not have permission to access this page.');
        }
    }

    public function requireSuperAdmin(): array
    {
        $user = $this->currentUser();
        if (!$user) {
            header('Location: index.php?action=login');
            exit;
        }
        if (!$this->isSuperAdmin($user)) {
            http_response_code(403);
            exit('Only the protected administrator can manage portal roles.');
        }

        return $user;
    }

    private function isSuperAdmin(array $user): bool
    {
        return self::isProtectedAdminEmail((string)$user['email']);
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
    }

    public function members(): array
    {
        return $this->db->query(
            "SELECT u.id, u.email, u.full_name, u.status, u.created_at,
                    COALESCE(string_agg(r.name, ', ' ORDER BY r.name), '') AS roles,
                    COALESCE(string_agg(r.slug, ',' ORDER BY r.slug), '') AS role_slugs
             FROM admin_users u
             LEFT JOIN admin_user_roles ur ON ur.user_id = u.id
             LEFT JOIN admin_roles r ON r.id = ur.role_id
             GROUP BY u.id
             ORDER BY CASE WHEN u.status = 'active' THEN 0 ELSE 1 END, u.created_at DESC"
        )->fetchAll();
    }

    public function assignMemberRole(int $actorId, int $memberId, int $roleId): void
    {
        $actor = $this->currentUser();
        if (!$actor || (int)$actor['id'] !== $actorId || !$this->isSuperAdmin($actor)) {
            throw new InvalidArgumentException('Only the protected administrator can assign member roles.');
        }
        if ($memberId === $actorId) {
            throw new InvalidArgumentException('You cannot change your own role.');
        }
        if ($roleId < 1) {
            throw new InvalidArgumentException('Choose a valid role.');
        }

        $this->db->beginTransaction();
        try {
            $lockStatement = $this->db->query("SELECT pg_advisory_xact_lock(hashtext('admin:admin-role-assignments'))");
            $lockStatement->fetchColumn();
            $memberQuery = $this->db->prepare('SELECT id, email, status FROM admin_users WHERE id = ? FOR UPDATE');
            $memberQuery->execute([$memberId]);
            $member = $memberQuery->fetch();
            if (!$member) {
                throw new InvalidArgumentException('Member not found.');
            }
            if (strtolower((string)$member['email']) === self::SUPER_ADMIN_EMAIL) {
                throw new InvalidArgumentException('The protected administrator account cannot be changed.');
            }
            if ($member['status'] !== 'active') {
                throw new InvalidArgumentException('Roles can only be changed for active members.');
            }

            $checkRole = $this->db->prepare(
                'SELECT id, slug FROM admin_roles WHERE id = ? FOR SHARE'
            );
            $checkRole->execute([$roleId]);
            $role = $checkRole->fetch();
            if (!$role) {
                throw new InvalidArgumentException('Choose a valid role.');
            }

            $remove = $this->db->prepare('DELETE FROM admin_user_roles WHERE user_id = ?');
            $remove->execute([$memberId]);
            $add = $this->db->prepare(
                'INSERT INTO admin_user_roles (user_id, role_id, assigned_by) VALUES (?, ?, ?)'
            );
            $add->execute([$memberId, $roleId, $actorId]);

            $adminCount = (int)$this->db->query(
                "SELECT COUNT(*)
                 FROM admin_users u
                 WHERE u.status = 'active' AND u.email_verified_at IS NOT NULL
                   AND (
                       LOWER(u.email) = 'buddydukaan@gmail.com'
                       OR EXISTS (
                           SELECT 1
                           FROM admin_user_roles ur
                           JOIN admin_roles r ON r.id = ur.role_id
                           WHERE ur.user_id = u.id AND r.slug = 'admin'
                       )
                   )"
            )->fetchColumn();
            if ($adminCount === 0) {
                throw new InvalidArgumentException('At least one active administrator must remain.');
            }

            $this->audit($actorId, 'member_role_changed', $memberId, ['role' => $role['slug']]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function portalRoles(): array
    {
        return $this->db->query(
            "SELECT id, name, slug, CASE WHEN is_system THEN 1 ELSE 0 END AS is_system FROM admin_roles
             ORDER BY CASE slug WHEN 'admin' THEN 0 WHEN 'staff' THEN 1 ELSE 2 END, name"
        )->fetchAll();
    }

    public function availablePermissions(): array
    {
        return $this->db->query(
            'SELECT id, code, description FROM admin_permissions ORDER BY code'
        )->fetchAll();
    }

    public function rolePermissionIds(int $roleId): array
    {
        $statement = $this->db->prepare(
            'SELECT permission_id FROM admin_role_permissions WHERE role_id = ? ORDER BY permission_id'
        );
        $statement->execute([$roleId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function savePortalRole(int $actorId, ?int $roleId, string $name, string $slug, array $permissionIds): int
    {
        $actor = $this->currentUser();
        if (!$actor || (int)$actor['id'] !== $actorId || !$this->isSuperAdmin($actor)) {
            throw new InvalidArgumentException('Only the protected administrator can manage portal roles.');
        }

        $name = trim($name);
        $slug = strtolower(trim($slug));
        if ($roleId === null && ($name === '' || strlen($name) > 80
            || !preg_match('/^[a-z0-9][a-z0-9_-]{1,79}$/', $slug)
            || in_array($slug, ['admin', 'staff'], true))) {
            throw new InvalidArgumentException('Enter a role name and a unique slug (2-80 lowercase letters, numbers, hyphens, or underscores).');
        }
        if ($roleId !== null && $roleId < 1) {
            throw new InvalidArgumentException('Choose a valid role.');
        }

        $normalizedPermissionIds = [];
        foreach ($permissionIds as $permissionId) {
            $validatedId = filter_var($permissionId, FILTER_VALIDATE_INT);
            if ($validatedId === false || $validatedId < 1) {
                throw new InvalidArgumentException('One or more selected permissions are invalid.');
            }
            $normalizedPermissionIds[(int)$validatedId] = (int)$validatedId;
        }
        $normalizedPermissionIds = array_values($normalizedPermissionIds);

        $this->db->beginTransaction();
        try {
            if ($roleId === null) {
                $create = $this->db->prepare(
                    'INSERT INTO admin_roles (name, slug, is_system) VALUES (?, ?, FALSE) RETURNING id'
                );
                try {
                    $create->execute([$name, $slug]);
                } catch (PDOException $exception) {
                    if ($exception->getCode() === '23505') {
                        throw new InvalidArgumentException('That role name or slug is already in use.');
                    }
                    throw $exception;
                }
                $roleId = (int)$create->fetchColumn();
                $role = ['slug' => $slug, 'is_system' => false];
                $action = 'role_created';
            } else {
                $load = $this->db->prepare(
                    'SELECT id, name, slug, CASE WHEN is_system THEN 1 ELSE 0 END AS is_system
                     FROM admin_roles WHERE id = ? FOR UPDATE'
                );
                $load->execute([$roleId]);
                $role = $load->fetch();
                if (!$role) {
                    throw new InvalidArgumentException('Role not found.');
                }
                if (!$role['is_system']) {
                    if ($name === '' || strlen($name) > 80
                        || !preg_match('/^[a-z0-9][a-z0-9_-]{1,79}$/', $slug)
                        || in_array($slug, ['admin', 'staff'], true)) {
                        throw new InvalidArgumentException('Enter a role name and a unique slug (2-80 lowercase letters, numbers, hyphens, or underscores).');
                    }
                    $update = $this->db->prepare('UPDATE admin_roles SET name = ?, slug = ? WHERE id = ?');
                    try {
                        $update->execute([$name, $slug, $roleId]);
                    } catch (PDOException $exception) {
                        if ($exception->getCode() === '23505') {
                            throw new InvalidArgumentException('That role name or slug is already in use.');
                        }
                        throw $exception;
                    }
                    $role['slug'] = $slug;
                }
                $action = 'role_updated';
            }

            if ($normalizedPermissionIds !== []) {
                $placeholders = implode(',', array_fill(0, count($normalizedPermissionIds), '?'));
                $validatePermissions = $this->db->prepare(
                    "SELECT COUNT(*) FROM admin_permissions WHERE id IN ($placeholders)"
                );
                $validatePermissions->execute($normalizedPermissionIds);
                if ((int)$validatePermissions->fetchColumn() !== count($normalizedPermissionIds)) {
                    throw new InvalidArgumentException('One or more selected permissions are no longer available.');
                }
            }

            $removePermissions = $this->db->prepare('DELETE FROM admin_role_permissions WHERE role_id = ?');
            $removePermissions->execute([$roleId]);
            $addPermission = $this->db->prepare(
                'INSERT INTO admin_role_permissions (role_id, permission_id) VALUES (?, ?)'
            );
            foreach ($normalizedPermissionIds as $permissionId) {
                $addPermission->execute([$roleId, $permissionId]);
            }

            $permissionCodes = [];
            if ($normalizedPermissionIds !== []) {
                $placeholders = implode(',', array_fill(0, count($normalizedPermissionIds), '?'));
                $codes = $this->db->prepare(
                    "SELECT code FROM admin_permissions WHERE id IN ($placeholders) ORDER BY code"
                );
                $codes->execute($normalizedPermissionIds);
                $permissionCodes = $codes->fetchAll(PDO::FETCH_COLUMN);
            }
            $this->audit($actorId, $action, null, [
                'role_id' => $roleId,
                'role_slug' => $role['slug'],
                'permissions' => $permissionCodes,
            ]);
            $this->db->commit();
            return $roleId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function deletePortalRole(int $actorId, int $roleId): void
    {
        $actor = $this->currentUser();
        if (!$actor || (int)$actor['id'] !== $actorId || !$this->isSuperAdmin($actor)) {
            throw new InvalidArgumentException('Only the protected administrator can manage portal roles.');
        }
        if ($roleId < 1) {
            throw new InvalidArgumentException('Choose a valid role.');
        }

        $this->db->beginTransaction();
        try {
            $load = $this->db->prepare(
                'SELECT id, slug, CASE WHEN is_system THEN 1 ELSE 0 END AS is_system
                 FROM admin_roles WHERE id = ? FOR UPDATE'
            );
            $load->execute([$roleId]);
            $role = $load->fetch();
            if (!$role) {
                throw new InvalidArgumentException('Role not found.');
            }
            if ($role['is_system']) {
                throw new InvalidArgumentException('Built-in roles cannot be deleted.');
            }

            $assigned = $this->db->prepare('SELECT COUNT(*) FROM admin_user_roles WHERE role_id = ?');
            $assigned->execute([$roleId]);
            if ((int)$assigned->fetchColumn() > 0) {
                throw new InvalidArgumentException('Reassign all members before deleting this role.');
            }

            $delete = $this->db->prepare('DELETE FROM admin_roles WHERE id = ?');
            $delete->execute([$roleId]);
            $this->audit($actorId, 'role_deleted', null, ['role_id' => $roleId, 'role_slug' => $role['slug']]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function sendPortalEmail(string $email, string $name, string $subject, string $path, string $token, int $hours): void
    {
        $host = trim((string)($_ENV['SMTP_HOST'] ?? ''));
        $username = trim((string)($_ENV['SMTP_USERNAME'] ?? ''));
        $password = (string)($_ENV['SMTP_PASSWORD'] ?? '');
        $port = (int)($_ENV['SMTP_PORT'] ?? 587);
        $from = trim((string)($_ENV['SMTP_FROM_EMAIL'] ?? $username));
        $appUrl = rtrim(trim((string)($_ENV['APP_URL'] ?? '')), '/');
        $parts = parse_url($appUrl);
        if ($host === '' || $username === '' || $password === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)
            || !$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || (($parts['scheme'] ?? '') !== 'https' && !in_array($parts['host'], ['localhost', '127.0.0.1'], true))) {
            throw new RuntimeException('Set valid SMTP_HOST, SMTP_USERNAME, SMTP_PASSWORD, SMTP_FROM_EMAIL, and APP_URL settings.');
        }

        $url = $appUrl . '/Admin/index.php?action=' . rawurlencode($path) . '&token=' . rawurlencode($token);
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->SMTPAuth = true;
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->SMTPSecure = $port === 465
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $port;
        $mail->Timeout = 15;
        $mail->getSMTPInstance()->Timelimit = 15;
        $mail->setFrom($from, (string)($_ENV['SMTP_FROM_NAME'] ?? 'BuddyDukaan Admin'));
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $escapedName = self::escape($name);
        $escapedUrl = self::escape($url);
        $mail->Body = '<p>Hello ' . $escapedName . ',</p><p>Use the secure link below to ' .
            self::escape(strtolower($subject)) . ':</p><p><a href="' . $escapedUrl . '">' .
            self::escape($subject) . '</a></p><p>This link expires in ' . $hours .
            ' hour(s). If you did not request this, you can ignore this message.</p>';
        $mail->AltBody = "Hello {$name},\n\n{$subject}: {$url}\n\nThis link expires in {$hours} hour(s).";
        $mail->send();
    }

    private function allowEmailRequest(string $type, string $email, int $maxPerEmail, int $maxPerIp): bool
    {
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
        if (!$ip) {
            throw new RuntimeException('Could not verify the client address for this request.');
        }

        $emailHash = hash('sha256', strtolower(trim($email)));
        $this->db->beginTransaction();
        try {
            $lockStatement = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lockStatement->execute(['admin:email-rate-limit:' . $type]);
            $lockStatement->fetchColumn();
            $prune = $this->db->prepare("DELETE FROM admin_email_requests WHERE requested_at < NOW() - INTERVAL '24 hours'");
            $prune->execute();
            $byEmail = $this->db->prepare(
                "SELECT COUNT(*) FROM admin_email_requests
                 WHERE request_type = ? AND email_hash = ? AND requested_at > NOW() - INTERVAL '15 minutes'"
            );
            $byEmail->execute([$type, $emailHash]);
            $byIp = $this->db->prepare(
                "SELECT COUNT(*) FROM admin_email_requests
                 WHERE request_type = ? AND ip_address = ?::INET AND requested_at > NOW() - INTERVAL '15 minutes'"
            );
            $byIp->execute([$type, $ip]);
            if ((int)$byEmail->fetchColumn() >= $maxPerEmail || (int)$byIp->fetchColumn() >= $maxPerIp) {
                $this->db->commit();
                return false;
            }

            $record = $this->db->prepare(
                'INSERT INTO admin_email_requests (request_type, email_hash, ip_address) VALUES (?, ?, ?::INET)'
            );
            $record->execute([$type, $emailHash, $ip]);
            $this->db->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function audit(?int $actorId, string $action, ?int $targetId, array $details = []): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO admin_audit_log (actor_user_id, action, target_user_id, details)
             VALUES (?, ?, ?, ?::JSONB)'
        );
        $statement->execute([
            $actorId,
            $action,
            $targetId,
            json_encode($details, JSON_THROW_ON_ERROR),
        ]);
    }
}
