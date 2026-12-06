<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

final class DeliveryAuth
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
        $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name('BUDDYDUKAAN_DELIVERY');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/Delivery',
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

    public function csrfToken(): string
    {
        if (empty($_SESSION['delivery_csrf_token'])) {
            $_SESSION['delivery_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['delivery_csrf_token'];
    }

    public function verifyCsrf($token): bool
    {
        return is_string($token)
            && isset($_SESSION['delivery_csrf_token'])
            && hash_equals($_SESSION['delivery_csrf_token'], $token);
    }

    public function register(string $fullName, string $email, string $phone, string $password): array
    {
        $fullName = trim($fullName);
        $email = strtolower(trim($email));
        $phone = trim($phone);
        if ($fullName === '' || strlen($fullName) > 255
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255
            || !preg_match('/^\+?[0-9]{7,15}$/', $phone) || strlen($phone) > 20
            || strlen($password) < 12 || strlen($password) > 1024) {
            throw new InvalidArgumentException(
                'Enter your name, a valid email and phone number, and a password of at least 12 characters.'
            );
        }
        if (!$this->allowEmailRequest('signup', $email, 5, 15)) {
            return [
                'success' => true,
                'email_sent' => true,
                'message' => 'Your request has been received. If this email can be registered, check your inbox for a verification link. Email verification and administrator approval are required before you can sign in.',
            ];
        }

        $token = bin2hex(random_bytes(32));
        try {
            $statement = $this->db->prepare(
                "INSERT INTO delivery_persons
                    (full_name, email, phone, password_hash, status,
                     verification_token_hash, verification_expires_at, verification_sent_at)
                 VALUES (?, ?, ?, ?, 'pending_email', ?, NOW() + INTERVAL '24 hours', NOW())"
            );
            $statement->execute([
                $fullName,
                $email,
                $phone,
                password_hash($password, PASSWORD_DEFAULT),
                hash('sha256', $token),
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23505') {
                return [
                    'success' => true,
                    'email_sent' => true,
                    'message' => 'Your request has been received. If this email can be registered, check your inbox for a verification link. Email verification and administrator approval are required before you can sign in.',
                ];
            }
            throw $exception;
        }

        try {
            $this->sendPortalEmail(
                $email,
                $fullName,
                'Verify your delivery partner email',
                'verify-email.php',
                $token,
                24
            );
            return [
                'success' => true,
                'email_sent' => true,
                'message' => 'Your request has been received. If this email can be registered, check your inbox for a verification link. Email verification and administrator approval are required before you can sign in.',
            ];
        } catch (Throwable $exception) {
            error_log('Delivery verification email delivery failed: ' . $exception->getMessage());
            return [
                'success' => true,
                'email_sent' => false,
                'message' => 'Your account was created, but the verification email could not be sent. Use the resend verification page or contact support.',
            ];
        }
    }

    public function verifyEmail(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            throw new InvalidArgumentException('This verification link is invalid or expired.');
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "SELECT id
                 FROM delivery_persons
                 WHERE verification_token_hash = ?
                   AND status = 'pending_email'
                   AND verification_expires_at > NOW()
                 FOR UPDATE"
            );
            $statement->execute([hash('sha256', $token)]);
            $personId = $statement->fetchColumn();
            if ($personId === false) {
                throw new InvalidArgumentException('This verification link is invalid or expired.');
            }

            $update = $this->db->prepare(
                "UPDATE delivery_persons
                 SET status = 'pending_review', email_verified_at = NOW(),
                     verification_token_hash = NULL, verification_expires_at = NULL,
                     updated_at = NOW()
                 WHERE id = ? AND status = 'pending_email'"
            );
            $update->execute([$personId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The delivery account status changed during verification.');
            }
            $this->db->commit();
            return 'Your email is verified. An administrator will review your application before enabling delivery work.';
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function resendVerification(string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255
            || !$this->allowEmailRequest('verification', $email, 3, 10)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $statement = $this->db->prepare(
            "UPDATE delivery_persons
             SET verification_token_hash = ?, verification_expires_at = NOW() + INTERVAL '24 hours',
                 verification_sent_at = NOW(), updated_at = NOW()
             WHERE email = ? AND status = 'pending_email'
               AND (verification_sent_at IS NULL OR verification_sent_at < NOW() - INTERVAL '1 minute')
             RETURNING full_name"
        );
        $statement->execute([hash('sha256', $token), $email]);
        $person = $statement->fetch();
        if (!$person) {
            return;
        }

        try {
            $this->sendPortalEmail(
                $email,
                $person['full_name'],
                'Verify your delivery partner email',
                'verify-email.php',
                $token,
                24
            );
        } catch (Throwable $exception) {
            error_log('Delivery verification email resend failed: ' . $exception->getMessage());
            throw new RuntimeException('The verification email could not be sent. Please try again later.');
        }
    }

    public function login(string $email, string $password): string
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || strlen($password) > 1024) {
            throw new InvalidArgumentException('Invalid email or password.');
        }
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
        if (!$ip) {
            throw new RuntimeException('Could not verify the client address for sign-in.');
        }

        $emailHash = hash('sha256', $email);
        $this->db->prepare(
            "DELETE FROM delivery_auth_attempts
             WHERE attempted_at < NOW() - INTERVAL '24 hours'"
        )->execute();
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lock->execute(['delivery:login-rate-limit']);
            $lock->fetchColumn();
            $throttle = $this->db->prepare(
                "SELECT COUNT(*)
                 FROM delivery_auth_attempts
                 WHERE attempted_at > NOW() - INTERVAL '15 minutes'
                   AND (email_hash = ? OR ip_address = ?::INET)"
            );
            $throttle->execute([$emailHash, $ip]);
            if ((int)$throttle->fetchColumn() >= 10) {
                $this->db->commit();
                throw new RuntimeException('Too many sign-in attempts. Please wait 15 minutes and try again.');
            }
            $attempt = $this->db->prepare(
                'INSERT INTO delivery_auth_attempts (email_hash, ip_address) VALUES (?, ?::INET)'
            );
            $attempt->execute([$emailHash, $ip]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }

        $statement = $this->db->prepare(
            'SELECT id, email, full_name, password_hash, status, session_version
             FROM delivery_persons WHERE email = ?'
        );
        $statement->execute([$email]);
        $person = $statement->fetch();
        $hash = $person['password_hash'] ?? password_hash('nonexistent-delivery-account', PASSWORD_DEFAULT);
        if (!$person || !password_verify($password, $hash)) {
            throw new InvalidArgumentException('Invalid email or password.');
        }
        if ($person['status'] === 'pending_email') {
            throw new InvalidArgumentException('Verify your email before signing in. You can request a new verification link.');
        }
        if ($person['status'] === 'pending_review') {
            throw new InvalidArgumentException('Your email is verified and your application is awaiting administrator approval.');
        }
        if ($person['status'] !== 'active') {
            throw new InvalidArgumentException('This delivery account is not active. Contact support for assistance.');
        }

        $this->db->beginTransaction();
        try {
            $clearAttempts = $this->db->prepare(
                'DELETE FROM delivery_auth_attempts WHERE email_hash = ?'
            );
            $clearAttempts->execute([$emailHash]);
            $lastLogin = $this->db->prepare(
                'UPDATE delivery_persons SET last_login_at = NOW(), updated_at = NOW() WHERE id = ?'
            );
            $lastLogin->execute([$person['id']]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }

        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Could not establish a secure delivery session.');
        }
        $_SESSION['delivery_person_id'] = (int)$person['id'];
        $_SESSION['delivery_session_version'] = (int)$person['session_version'];
        $_SESSION['delivery_authenticated_at'] = time();
        $_SESSION['delivery_last_activity'] = time();
        unset($_SESSION['delivery_csrf_token']);

        return 'Signed in.';
    }

    public function currentUser(): ?array
    {
        $personId = $_SESSION['delivery_person_id'] ?? null;
        if (!$personId) {
            return null;
        }
        $now = time();
        if ($now - (int)($_SESSION['delivery_last_activity'] ?? 0) > 1800
            || $now - (int)($_SESSION['delivery_authenticated_at'] ?? 0) > 43200) {
            $this->logout();
            return null;
        }

        $statement = $this->db->prepare(
            "SELECT id, full_name, email, phone, session_version
             FROM delivery_persons
             WHERE id = ? AND status = 'active' AND email_verified_at IS NOT NULL"
        );
        $statement->execute([(int)$personId]);
        $person = $statement->fetch();
        if (!$person
            || (int)$person['session_version'] !== (int)($_SESSION['delivery_session_version'] ?? -1)) {
            $this->logout();
            return null;
        }
        $_SESSION['delivery_last_activity'] = $now;
        return $person;
    }

    public function logout(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }

    public function requestPasswordReset(string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255
            || !$this->allowEmailRequest('password_reset', $email, 3, 10)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $statement = $this->db->prepare(
            "UPDATE delivery_persons
             SET reset_token_hash = ?, reset_expires_at = NOW() + INTERVAL '1 hour',
                 reset_sent_at = NOW(), updated_at = NOW()
             WHERE email = ? AND status = 'active'
               AND (reset_sent_at IS NULL OR reset_sent_at < NOW() - INTERVAL '1 minute')
             RETURNING full_name"
        );
        $statement->execute([hash('sha256', $token), $email]);
        $person = $statement->fetch();
        if (!$person) {
            return;
        }

        try {
            $this->sendPortalEmail(
                $email,
                $person['full_name'],
                'Reset your delivery portal password',
                'reset-password.php',
                $token,
                1
            );
        } catch (Throwable $exception) {
            error_log('Delivery password reset email failed: ' . $exception->getMessage());
            throw new RuntimeException('The password reset email could not be sent. Please try again later.');
        }
    }

    public function resetPassword(string $token, string $password): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)
            || strlen($password) < 12 || strlen($password) > 1024) {
            throw new InvalidArgumentException('Use a valid reset link and a password of at least 12 characters.');
        }

        $statement = $this->db->prepare(
            "UPDATE delivery_persons
             SET password_hash = ?, reset_token_hash = NULL, reset_expires_at = NULL,
                 reset_sent_at = NULL, session_version = session_version + 1,
                 updated_at = NOW()
             WHERE reset_token_hash = ? AND reset_expires_at > NOW() AND status = 'active'"
        );
        $statement->execute([password_hash($password, PASSWORD_DEFAULT), hash('sha256', $token)]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('This password reset link is invalid or expired.');
        }
    }

    public function pendingApplications(): array
    {
        return $this->db->query(
            "SELECT id, full_name, email, phone, created_at
             FROM delivery_persons
             WHERE status = 'pending_review'
             ORDER BY created_at ASC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function reviewApplication(int $personId, string $decision, int $adminId): void
    {
        if ($personId < 1 || !in_array($decision, ['approve', 'reject'], true) || $adminId < 1) {
            throw new InvalidArgumentException('Choose a valid application and review decision.');
        }

        $newStatus = $decision === 'approve' ? 'active' : 'rejected';
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                "SELECT id FROM delivery_persons
                 WHERE id = ? AND status = 'pending_review'
                 FOR UPDATE"
            );
            $find->execute([$personId]);
            if ($find->fetchColumn() === false) {
                throw new InvalidArgumentException('That application is no longer awaiting review.');
            }

            $update = $this->db->prepare(
                "UPDATE delivery_persons
                 SET status = ?, updated_at = NOW()
                 WHERE id = ? AND status = 'pending_review'"
            );
            $update->execute([$newStatus, $personId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The application status could not be updated.');
            }

            $audit = $this->db->prepare(
                'INSERT INTO admin_audit_log (actor_user_id, action, target_user_id, details)
                 VALUES (?, ?, ?, ?::jsonb)'
            );
            $audit->execute([
                $adminId,
                'delivery_person_application_' . $decision,
                null,
                json_encode([
                    'delivery_person_id' => $personId,
                    'status' => $newStatus,
                ], JSON_THROW_ON_ERROR),
            ]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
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
            $lock = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lock->execute(['delivery:email-rate-limit:' . $type]);
            $lock->fetchColumn();
            $this->db->prepare(
                "DELETE FROM delivery_email_requests
                 WHERE requested_at < NOW() - INTERVAL '24 hours'"
            )->execute();
            $byEmail = $this->db->prepare(
                "SELECT COUNT(*) FROM delivery_email_requests
                 WHERE request_type = ? AND email_hash = ?
                   AND requested_at > NOW() - INTERVAL '15 minutes'"
            );
            $byEmail->execute([$type, $emailHash]);
            $byIp = $this->db->prepare(
                "SELECT COUNT(*) FROM delivery_email_requests
                 WHERE request_type = ? AND ip_address = ?::INET
                   AND requested_at > NOW() - INTERVAL '15 minutes'"
            );
            $byIp->execute([$type, $ip]);
            if ((int)$byEmail->fetchColumn() >= $maxPerEmail
                || (int)$byIp->fetchColumn() >= $maxPerIp) {
                $this->db->commit();
                return false;
            }

            $insert = $this->db->prepare(
                'INSERT INTO delivery_email_requests (request_type, email_hash, ip_address)
                 VALUES (?, ?, ?::INET)'
            );
            $insert->execute([$type, $emailHash, $ip]);
            $this->db->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function sendPortalEmail(
        string $email,
        string $name,
        string $subject,
        string $path,
        string $token,
        int $hours
    ): void {
        $host = trim((string)($_ENV['SMTP_HOST'] ?? ''));
        $username = trim((string)($_ENV['SMTP_USERNAME'] ?? ''));
        $password = (string)($_ENV['SMTP_PASSWORD'] ?? '');
        $port = (int)($_ENV['SMTP_PORT'] ?? 587);
        $from = trim((string)($_ENV['SMTP_FROM_EMAIL'] ?? $username));
        $appUrl = rtrim(trim((string)($_ENV['APP_URL'] ?? '')), '/');
        $parts = parse_url($appUrl);
        if ($host === '' || $username === '' || $password === ''
            || !filter_var($from, FILTER_VALIDATE_EMAIL)
            || !$parts || empty($parts['host'])
            || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || (($parts['scheme'] ?? '') !== 'https'
                && !in_array($parts['host'], ['localhost', '127.0.0.1'], true))) {
            throw new RuntimeException(
                'Set valid SMTP_HOST, SMTP_USERNAME, SMTP_PASSWORD, SMTP_FROM_EMAIL, and APP_URL settings.'
            );
        }

        $url = $appUrl . '/Delivery/' . rawurlencode($path) . '?token=' . rawurlencode($token);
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
        $mail->setFrom($from, (string)($_ENV['SMTP_FROM_NAME'] ?? 'BuddyDukaan'));
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        $mail->Body = '<p>Hello ' . self::escape($name) . ',</p><p>Use this secure link to ' .
            self::escape(strtolower($subject)) . ':</p><p><a href="' . self::escape($url) . '">' .
            self::escape($subject) . '</a></p><p>This link expires in ' . $hours .
            ' hour(s). If you did not request this, you can ignore this message.</p>';
        $mail->AltBody = "Hello {$name},\n\n{$subject}: {$url}\n\nThis link expires in {$hours} hour(s).";
        $mail->send();
    }
}
