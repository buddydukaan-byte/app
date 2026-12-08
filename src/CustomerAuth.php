<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class CustomerAuth
{
    private PDO $db;
    private Client $httpClient;
    private string $msg91AuthKey;
    private string $msg91TemplateId;
    private string $msg91SenderId;
    private string $msg91Mode;
    private string $msg91WidgetId;
    private string $msg91WidgetToken;
    private int $msg91OtpLength;
    private int $msg91OtpExpiry;

    public function __construct()
    {
        $dotenv = Dotenv::createImmutable(__DIR__ . '/../');
        $dotenv->safeLoad();

        $this->db = $this->createDbConnection();
        $this->httpClient = new Client([
            'base_uri' => 'https://control.msg91.com/api/v5/',
            'timeout' => 10.0,
        ]);

        $this->msg91AuthKey = $_ENV['MSG91_AUTH_KEY'] ?? '';
        $this->msg91TemplateId = $_ENV['MSG91_TEMPLATE_ID'] ?? '';
        $this->msg91SenderId = $_ENV['MSG91_SENDER_ID'] ?? 'BDKAAN';
        $this->msg91Mode = strtolower(trim($_ENV['MSG91_MODE'] ?? 'msg91'));
        $this->msg91WidgetId = trim($_ENV['MSG91_WIDGET_ID'] ?? '');
        $this->msg91WidgetToken = trim($_ENV['MSG91_WIDGET_TOKEN'] ?? '');
        $this->msg91OtpLength = (int)($_ENV['MSG91_OTP_LENGTH'] ?? 6);
        $this->msg91OtpExpiry = (int)($_ENV['MSG91_OTP_EXPIRY'] ?? 300);
    }

    public function getDbConnection(): PDO
    {
        return $this->db;
    }

    public function getOtpMode(): string
    {
        return $this->msg91Mode;
    }

    public function getWidgetClientConfig(): array
    {
        return [
            'widget_id' => $this->msg91WidgetId,
            'token_auth' => $this->msg91WidgetToken,
            'configured' => $this->msg91AuthKey !== ''
                && $this->msg91AuthKey !== 'your_msg91_auth_key_here'
                && $this->msg91WidgetId !== ''
                && $this->msg91WidgetToken !== '',
        ];
    }

        public function verifyRecaptcha(string $token): array
        {
            $secretKey = $_ENV['RECAPTCHA_SECRET_KEY'] ?? '';
            $verifyUrl = $_ENV['RECAPTCHA_VERIFY_URL'] ?? 'https://www.google.com/recaptcha/api/siteverify';

            if ($secretKey === '') {
                return ['success' => false, 'message' => 'reCAPTCHA is not configured.'];
            }

            try {
                $response = $this->httpClient->post($verifyUrl, [
                    'form_params' => [
                        'secret' => $secretKey,
                        'response' => $token,
                    ],
                ]);

                $result = json_decode((string)$response->getBody(), true);

                if (($result['success'] ?? false) === true) {
                    return ['success' => true, 'message' => 'reCAPTCHA verified successfully.'];
                }

                $errorCodes = $result['error-codes'] ?? [];
                $message = 'reCAPTCHA verification failed.';
                if (in_array('missing-input-secret', $errorCodes)) {
                    $message = 'reCAPTCHA secret key is missing.';
                } elseif (in_array('invalid-input-secret', $errorCodes)) {
                    $message = 'reCAPTCHA secret key is invalid.';
                } elseif (in_array('missing-input-response', $errorCodes)) {
                    $message = 'reCAPTCHA response is missing.';
                } elseif (in_array('invalid-input-response', $errorCodes)) {
                    $message = 'reCAPTCHA response is invalid or expired.';
                } elseif (in_array('bad-request', $errorCodes)) {
                    $message = 'reCAPTCHA request is malformed.';
                } elseif (in_array('timeout-or-duplicate', $errorCodes)) {
                    $message = 'reCAPTCHA response has already been used or timed out.';
                }

                return ['success' => false, 'message' => $message];
            } catch (GuzzleException $e) {
                error_log('reCAPTCHA verification request failed: ' . $e->getMessage());
                return ['success' => false, 'message' => 'Could not verify reCAPTCHA. Please try again.'];
            }
        }

    public function normalizeCustomerPhone(string $phone, string $countryCode = '+91'): string
    {
        $normalized = $this->normalizePhone($phone, $countryCode);
        $digits = preg_replace('/\D/', '', $normalized);
        if ($countryCode === '+91' && !preg_match('/^91[6-9]\d{9}$/', $digits)) {
            throw new InvalidArgumentException('Enter a valid 10-digit Indian mobile number.');
        }

        return $normalized;
    }

    private function createDbConnection(): PDO
    {
        $databaseUrl = $_ENV['DATABASE_URL'] ?? null;
        if (!$databaseUrl) {
            throw new Exception('DATABASE_URL environment variable is not set');
        }

        $parsed = parse_url($databaseUrl);
        $host = $parsed['host'] ?? '';
        $port = $parsed['port'] ?? 5432;
        $dbname = ltrim($parsed['path'] ?? '', '/');
        $user = $parsed['user'] ?? '';
        $pass = $parsed['pass'] ?? '';

        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";
        if (isset($parsed['query'])) {
            parse_str($parsed['query'], $queryParams);
            if (isset($queryParams['sslmode'])) {
                $dsn .= ";sslmode={$queryParams['sslmode']}";
            }
        }

        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /**
     * Initialize customer tables
     */
    public function initializeTables(): void
    {
        // Customers table
        $this->db->exec("
            CREATE TABLE IF NOT EXISTS customers (
                id BIGSERIAL PRIMARY KEY,
                phone VARCHAR(20) UNIQUE NOT NULL,
                country_code VARCHAR(5) DEFAULT '+91',
                full_name VARCHAR(255),
                email VARCHAR(255),
                password_hash VARCHAR(255),
                is_verified BOOLEAN DEFAULT FALSE,
                otp_code VARCHAR(10),
                otp_expires TIMESTAMP WITH TIME ZONE,
                otp_attempts INT DEFAULT 0,
                last_otp_sent TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW()
            )
        ");

        // Customer delivery addresses
        $this->db->exec("
            CREATE TABLE IF NOT EXISTS cust_address (
                id BIGSERIAL PRIMARY KEY,
                customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
                address_label VARCHAR(50) NOT NULL DEFAULT 'Home',
                recipient_name VARCHAR(255),
                phone VARCHAR(20),
                address_line1 VARCHAR(255) NOT NULL,
                address_line2 VARCHAR(255),
                landmark VARCHAR(255),
                city VARCHAR(100) NOT NULL,
                state VARCHAR(100) NOT NULL,
                pincode VARCHAR(10) NOT NULL,
                country VARCHAR(100) NOT NULL DEFAULT 'India',
                latitude DECIMAL(10, 8),
                longitude DECIMAL(11, 8),
                is_default BOOLEAN NOT NULL DEFAULT FALSE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
                CHECK ((latitude IS NULL) = (longitude IS NULL)),
                CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
                CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)
            )
        ");

            // Cart items table
            $this->db->exec("
                CREATE TABLE IF NOT EXISTS cart_items (
                    id BIGSERIAL PRIMARY KEY,
                    customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
                    product_id BIGINT NOT NULL,
                    shop_id BIGINT NOT NULL,
                    selected_offer_product_id BIGINT,
                    customer_selected_shop_id BIGINT REFERENCES shops(id) ON DELETE SET NULL,
                    quantity INTEGER NOT NULL DEFAULT 1 CHECK (quantity > 0),
                    created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
                    updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW(),
                    UNIQUE(customer_id, product_id)
                )
            ");

        // Indexes
        $this->db->exec("
            CREATE INDEX IF NOT EXISTS idx_customers_phone ON customers(phone);
            CREATE INDEX IF NOT EXISTS idx_customers_email ON customers(email);
            CREATE INDEX IF NOT EXISTS idx_customers_is_verified ON customers(is_verified);
            CREATE INDEX IF NOT EXISTS idx_cust_address_customer ON cust_address(customer_id);
            CREATE UNIQUE INDEX IF NOT EXISTS idx_cust_address_default_customer
                ON cust_address(customer_id) WHERE is_default = TRUE;
                CREATE INDEX IF NOT EXISTS idx_cart_items_customer ON cart_items(customer_id);
                CREATE INDEX IF NOT EXISTS idx_cart_items_product ON cart_items(product_id);
        ");

        // Function to update updated_at timestamp
        $this->db->exec("
            CREATE OR REPLACE FUNCTION update_customers_updated_at_column()
            RETURNS TRIGGER AS \$\$
            BEGIN
                NEW.updated_at = NOW();
                RETURN NEW;
            END;
            \$\$ language 'plpgsql';
        ");

        // Trigger for updated_at
        $this->db->exec("
            DROP TRIGGER IF EXISTS update_customers_updated_at ON customers;
            CREATE TRIGGER update_customers_updated_at BEFORE UPDATE ON customers FOR EACH ROW EXECUTE FUNCTION update_customers_updated_at_column();
        ");

        $this->db->exec("
            CREATE OR REPLACE FUNCTION update_cust_address_updated_at_column()
            RETURNS TRIGGER AS \$\$
            BEGIN
                NEW.updated_at = NOW();
                RETURN NEW;
            END;
            \$\$ language 'plpgsql';
        ");
        $this->db->exec("
            DROP TRIGGER IF EXISTS update_cust_address_updated_at ON cust_address;
            CREATE TRIGGER update_cust_address_updated_at
                BEFORE UPDATE ON cust_address
                FOR EACH ROW EXECUTE FUNCTION update_cust_address_updated_at_column();
        ");

            // Function to update cart_items updated_at timestamp
            $this->db->exec("
                CREATE OR REPLACE FUNCTION update_cart_items_updated_at_column()
                RETURNS TRIGGER AS \$\$
                BEGIN
                    NEW.updated_at = NOW();
                    RETURN NEW;
                END;
                \$\$ language 'plpgsql';
            ");

            // Trigger for cart_items updated_at
            $this->db->exec("
                DROP TRIGGER IF EXISTS update_cart_items_updated_at ON cart_items;
                CREATE TRIGGER update_cart_items_updated_at BEFORE UPDATE ON cart_items FOR EACH ROW EXECUTE FUNCTION update_cart_items_updated_at_column();
            ");
    }

    public function verifyWidgetAccessToken(string $accessToken, string $expectedPhone, string $countryCode = '+91'): array
    {
        if ($this->msg91AuthKey === '' || $this->msg91WidgetId === '' || $this->msg91WidgetToken === '') {
            return ['success' => false, 'message' => 'MSG91 widget is not configured. Set its ID, widget token, and server auth key in .env.'];
        }

        if (strlen($accessToken) < 20 || strlen($accessToken) > 8192) {
            return ['success' => false, 'message' => 'MSG91 did not provide a valid verification token. Please try again.'];
        }

        try {
            $response = $this->httpClient->post('widget/verifyAccessToken', [
                'headers' => [
                    'authkey' => $this->msg91AuthKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'authkey' => $this->msg91AuthKey,
                    'access-token' => $accessToken,
                ],
            ]);
        } catch (GuzzleException $e) {
            $providerResponse = method_exists($e, 'getResponse') ? $e->getResponse() : null;
            if ($providerResponse !== null) {
                $statusCode = $providerResponse->getStatusCode();
                $providerResult = json_decode((string)$providerResponse->getBody(), true);
                $providerMessage = $this->getMsg91ResponseMessage($providerResult);
                error_log(sprintf(
                    'MSG91 widget token verification rejected (HTTP %d): %s',
                    $statusCode,
                    $providerMessage !== '' ? $providerMessage : 'No provider message'
                ));

                return [
                    'success' => false,
                    'message' => $this->widgetVerificationFailureMessage($providerMessage, $statusCode),
                ];
            }

            $connectionError = strtolower($e->getMessage());
            if (str_contains($connectionError, 'curl error 60') || str_contains($connectionError, 'certificate verify failed')) {
                error_log('MSG91 widget access-token request failed TLS certificate validation: ' . $e->getMessage());
                return [
                    'success' => false,
                    'message' => "PHP cannot verify MSG91's TLS certificate. Configure curl.cainfo in the active php.ini with a current CA bundle, then restart the PHP server. Do not disable certificate verification.",
                ];
            }

            error_log('MSG91 widget access-token request could not connect: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not connect to MSG91 to verify the code. Check the server connection and try again.'];
        }

        $providerResult = json_decode((string)$response->getBody(), true);
        if (!is_array($providerResult) || strtolower((string)($providerResult['type'] ?? '')) !== 'success') {
            $providerMessage = $this->getMsg91ResponseMessage($providerResult);
            error_log('MSG91 widget access-token verification rejected: ' . ($providerMessage !== '' ? $providerMessage : 'Unexpected response'));
            return [
                'success' => false,
                'message' => $this->widgetVerificationFailureMessage($providerMessage, $response->getStatusCode()),
            ];
        }

        $verifiedPhone = $this->findVerifiedPhone($providerResult);
        if ($verifiedPhone === null) {
            $verifiedPhone = $this->findVerifiedPhone($this->decodeJwtPayload($accessToken));
        }

        if ($verifiedPhone === null) {
            error_log('MSG91 verified the widget token but returned no mobile identifier.');
            return ['success' => false, 'message' => 'MSG91 did not return the verified mobile number. Check that the widget is configured for mobile OTP.'];
        }

        try {
            $verifiedPhone = $this->normalizeCustomerPhone($verifiedPhone, $countryCode);
            $expectedPhone = $this->normalizeCustomerPhone($expectedPhone, $countryCode);
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'message' => 'The verified mobile number does not match the number entered.'];
        }

        if ($verifiedPhone !== $expectedPhone) {
            return ['success' => false, 'message' => 'The verified mobile number does not match the number entered.'];
        }

        $stmt = $this->db->prepare("
            INSERT INTO customers (phone, country_code, is_verified)
            VALUES (?, ?, TRUE)
            ON CONFLICT (phone) DO UPDATE
            SET country_code = EXCLUDED.country_code,
                is_verified = TRUE,
                otp_code = NULL,
                otp_expires = NULL,
                otp_attempts = 0
            RETURNING id, phone, country_code, full_name, email, is_verified, password_hash
        ");
        $stmt->execute([$expectedPhone, $countryCode]);
        $customer = $stmt->fetch();

        return [
            'success' => true,
            'message' => 'OTP verified successfully.',
            'customer' => [
                'id' => $customer['id'],
                'phone' => $customer['phone'],
                'country_code' => $customer['country_code'],
                'full_name' => $customer['full_name'],
                'email' => $customer['email'],
                'is_verified' => $customer['is_verified'],
                'has_password' => !empty($customer['password_hash']),
            ],
        ];
    }

    private function getMsg91ResponseMessage($value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (!is_array($value)) {
            return '';
        }

        foreach (['message', 'error', 'description', 'details'] as $key) {
            if (isset($value[$key])) {
                $message = $this->getMsg91ResponseMessage($value[$key]);
                if ($message !== '') {
                    return $message;
                }
            }
        }

        foreach (['data', 'errors'] as $key) {
            if (isset($value[$key])) {
                $message = $this->getMsg91ResponseMessage($value[$key]);
                if ($message !== '') {
                    return $message;
                }
            }
        }

        return '';
    }

    private function widgetVerificationFailureMessage(string $providerMessage, ?int $statusCode = null): string
    {
        $detail = strtolower($providerMessage);
        if (str_contains($detail, 'ipblocked') || str_contains($detail, 'ip blocked')) {
            return "MSG91 blocked this server's IP while verifying the OTP. Check the public server IP allowlist in MSG91.";
        }
        if (str_contains($detail, 'authkey') || str_contains($detail, 'authentication') || str_contains($detail, 'unauthorized')) {
            return 'MSG91 rejected server authorization. Check MSG91_AUTH_KEY in .env.';
        }
        if (str_contains($detail, 'access-token') || str_contains($detail, 'access token') || str_contains($detail, 'expired') || str_contains($detail, 'invalid token')) {
            return 'MSG91 rejected the verification token. Request a new OTP and verify it again.';
        }

        if ($statusCode !== null) {
            return "MSG91 token verification failed (HTTP {$statusCode}). Check the PHP error log for the provider response.";
        }

        return 'MSG91 could not verify the code. Request a new OTP and try again.';
    }

    private function findVerifiedPhone($value): ?string
    {
        if (!is_array($value)) {
            return null;
        }

        foreach (['mobile', 'phone', 'identifier', 'mobile_number', 'phone_number', 'sub', 'message'] as $key) {
            if (isset($value[$key]) && is_string($value[$key])) {
                $candidate = trim($value[$key]);
                if (preg_match('/^\+?\d{7,15}$/', $candidate)) {
                    return $candidate;
                }
            }
        }

        foreach (['data', 'payload', 'user'] as $key) {
            if (isset($value[$key])) {
                $candidate = $this->findVerifiedPhone($value[$key]);
                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function decodeJwtPayload(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) < 2) {
            return [];
        }

        $payload = strtr($parts[1], '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $decoded = base64_decode($payload, true);
        if ($decoded === false) {
            return [];
        }

        $claims = json_decode($decoded, true);
        return is_array($claims) ? $claims : [];
    }

    /**
     * Send OTP via MSG91
     */
    public function sendOtp(string $phone, string $countryCode = '+91'): array
    {
        // Normalize phone number
        $phone = $this->normalizePhone($phone, $countryCode);
        
        // Check if customer exists
        $stmt = $this->db->prepare('SELECT id, otp_attempts, last_otp_sent FROM customers WHERE phone = ?');
        $stmt->execute([$phone]);
        $customer = $stmt->fetch();

        // Rate limiting: max 3 OTP requests per 5 minutes
        if ($customer) {
            if ($customer['otp_attempts'] >= 3 && $customer['last_otp_sent']) {
                $lastSent = new DateTime($customer['last_otp_sent']);
                $now = new DateTime();
                $diff = $now->getTimestamp() - $lastSent->getTimestamp();
                if ($diff < 300) { // 5 minutes
                    $waitTime = 300 - $diff;
                    return [
                        'success' => false,
                        'message' => "Too many requests. Please wait {$waitTime} seconds before requesting another OTP."
                    ];
                }
            }
        }

        // Generate OTP
        $otp = $this->generateOtp();
        $otpExpires = (new DateTime())->modify("+{$this->msg91OtpExpiry} seconds")->format('Y-m-d H:i:s');

        $sendResult = $this->msg91Mode === 'log'
            ? $this->logDevelopmentOtp($phone, $otp)
            : $this->sendMsg91Otp($phone, $otp);
        if (!$sendResult['success']) {
            return ['success' => false, 'message' => $sendResult['message']];
        }

        // Save or update customer with OTP
        if ($customer) {
            $stmt = $this->db->prepare(
                'UPDATE customers SET otp_code = ?, otp_expires = ?, otp_attempts = otp_attempts + 1, last_otp_sent = NOW() WHERE phone = ?'
            );
            $stmt->execute([$otp, $otpExpires, $phone]);
        } else {
            $stmt = $this->db->prepare(
                'INSERT INTO customers (phone, country_code, otp_code, otp_expires, otp_attempts, last_otp_sent) VALUES (?, ?, ?, ?, 1, NOW()) RETURNING id'
            );
            $stmt->execute([$phone, $countryCode, $otp, $otpExpires]);
            $customer = $stmt->fetch();
        }

        return [
            'success' => true,
            'message' => $sendResult['message'],
            'phone' => $phone,
            'expires_in' => $this->msg91OtpExpiry
        ];
    }

    /**
     * Verify OTP
     */
    public function verifyOtp(string $phone, string $otp, string $countryCode = '+91'): array
    {
        $phone = $this->normalizePhone($phone, $countryCode);

        $stmt = $this->db->prepare('SELECT * FROM customers WHERE phone = ?');
        $stmt->execute([$phone]);
        $customer = $stmt->fetch();

        if (!$customer) {
            return ['success' => false, 'message' => 'No account found with this number. Please sign up first.'];
        }

        if (!$customer['otp_code'] || !$customer['otp_expires']) {
            return ['success' => false, 'message' => 'No OTP found. Please request a new OTP.'];
        }

        if (new DateTime($customer['otp_expires']) < new DateTime()) {
            return ['success' => false, 'message' => 'OTP has expired. Please request a new one.'];
        }

        if ($customer['otp_code'] !== $otp) {
            return ['success' => false, 'message' => 'Invalid OTP. Please try again.'];
        }

        // OTP verified successfully
        $stmt = $this->db->prepare(
            'UPDATE customers SET is_verified = TRUE, otp_code = NULL, otp_expires = NULL, otp_attempts = 0 WHERE phone = ?'
        );
        $stmt->execute([$phone]);

        // Fetch updated customer
        $stmt = $this->db->prepare('SELECT * FROM customers WHERE phone = ?');
        $stmt->execute([$phone]);
        $customer = $stmt->fetch();

        return [
            'success' => true,
            'message' => 'OTP verified successfully',
            'customer' => [
                'id' => $customer['id'],
                'phone' => $customer['phone'],
                'country_code' => $customer['country_code'],
                'full_name' => $customer['full_name'],
                'email' => $customer['email'],
                'is_verified' => $customer['is_verified'],
                'has_password' => !empty($customer['password_hash'])
            ]
        ];
    }

    /**
     * Set up password for customer (after first OTP login)
     */
    public function setupPassword(int $customerId, string $password): array
    {
        if (strlen($password) < 8) {
            return ['success' => false, 'message' => 'Password must be at least 8 characters'];
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

        $stmt = $this->db->prepare('UPDATE customers SET password_hash = ? WHERE id = ? AND password_hash IS NULL AND is_verified = TRUE');
        $stmt->execute([$passwordHash, $customerId]);

        if ($stmt->rowCount() !== 1) {
            return ['success' => false, 'message' => 'Could not set the password. Please sign in again.'];
        }

        return ['success' => true, 'message' => 'Password set successfully'];
    }

    /**
     * Reset an existing customer password after OTP verification.
     */
    public function resetPasswordAfterOtp(int $customerId, string $password): array
    {
        if (strlen($password) < 8) {
            return ['success' => false, 'message' => 'Password must be at least 8 characters'];
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $this->db->prepare(
            'UPDATE customers SET password_hash = ? WHERE id = ? AND password_hash IS NOT NULL AND is_verified = TRUE'
        );
        $stmt->execute([$passwordHash, $customerId]);

        if ($stmt->rowCount() !== 1) {
            return ['success' => false, 'message' => 'Could not reset the password. Please verify your mobile number again.'];
        }

        return ['success' => true, 'message' => 'Password reset successfully'];
    }

    public function changePasswordWithOtpAndCurrentPassword(
        int $customerId,
        string $currentPassword,
        string $newPassword,
        string $otp
    ): array {
        if (strlen($newPassword) < 8) {
            return ['success' => false, 'message' => 'Password must be at least 8 characters'];
        }

        if (!preg_match('/^\d{6}$/', $otp)) {
            return ['success' => false, 'message' => 'Enter the 6-digit verification code.'];
        }

        $stmt = $this->db->prepare(
            'SELECT password_hash, otp_code, otp_expires, is_verified FROM customers WHERE id = ?'
        );
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();

        if (!$customer || !$customer['is_verified'] || empty($customer['password_hash'])) {
            return ['success' => false, 'message' => 'This account cannot change its password right now. Sign in again and retry.'];
        }

        if (empty($customer['otp_code']) || empty($customer['otp_expires'])
            || new DateTime($customer['otp_expires']) < new DateTime()) {
            return ['success' => false, 'message' => 'The verification code expired. Request a new one.'];
        }

        if (!hash_equals((string)$customer['otp_code'], $otp)) {
            return ['success' => false, 'message' => 'The verification code is incorrect.'];
        }

        if (!password_verify($currentPassword, $customer['password_hash'])) {
            return ['success' => false, 'message' => 'Current password is incorrect.'];
        }

        $passwordHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $this->db->prepare(
            'UPDATE customers
             SET password_hash = ?, otp_code = NULL, otp_expires = NULL, otp_attempts = 0
             WHERE id = ? AND password_hash = ? AND otp_code = ? AND otp_expires >= NOW() AND is_verified = TRUE'
        );
        $stmt->execute([$passwordHash, $customerId, $customer['password_hash'], $otp]);

        if ($stmt->rowCount() !== 1) {
            return ['success' => false, 'message' => 'The verification code expired or the account changed. Request a new code.'];
        }

        return ['success' => true, 'message' => 'Password changed successfully.'];
    }

    public function changePasswordWithCurrentPassword(
        int $customerId,
        string $currentPassword,
        string $newPassword
    ): array {
        if (strlen($newPassword) < 8) {
            return ['success' => false, 'message' => 'Password must be at least 8 characters'];
        }

        $stmt = $this->db->prepare('SELECT password_hash, is_verified FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();

        if (!$customer || !$customer['is_verified'] || empty($customer['password_hash'])) {
            return ['success' => false, 'message' => 'This account cannot change its password right now. Sign in again and retry.'];
        }

        if (!password_verify($currentPassword, $customer['password_hash'])) {
            return ['success' => false, 'message' => 'Current password is incorrect.'];
        }

        $passwordHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $this->db->prepare(
            'UPDATE customers SET password_hash = ? WHERE id = ? AND password_hash = ? AND is_verified = TRUE'
        );
        $stmt->execute([$passwordHash, $customerId, $customer['password_hash']]);

        if ($stmt->rowCount() !== 1) {
            return ['success' => false, 'message' => 'The account changed before the password could be updated. Retry the request.'];
        }

        return ['success' => true, 'message' => 'Password changed successfully.'];
    }

    /**
     * Find a verified customer account that has a password configured.
     */
    public function getCustomerIdForPasswordLogin(string $phone, string $countryCode = '+91'): ?int
    {
        $phone = $this->normalizePhone($phone, $countryCode);
        $stmt = $this->db->prepare(
            'SELECT id FROM customers WHERE phone = ? AND password_hash IS NOT NULL AND is_verified = TRUE'
        );
        $stmt->execute([$phone]);
        $customerId = $stmt->fetchColumn();

        return $customerId === false ? null : (int)$customerId;
    }

    /**
     * Login with phone and password
     */
    public function loginWithPassword(string $phone, string $password, string $countryCode = '+91'): array
    {
        $phone = $this->normalizePhone($phone, $countryCode);

        $stmt = $this->db->prepare('SELECT * FROM customers WHERE phone = ?');
        $stmt->execute([$phone]);
        $customer = $stmt->fetch();

        if (!$customer || !$customer['password_hash']) {
            return ['success' => false, 'message' => 'Invalid phone number or password'];
        }

        if (!password_verify($password, $customer['password_hash'])) {
            return ['success' => false, 'message' => 'Invalid phone number or password'];
        }

        if (!$customer['is_verified']) {
            return ['success' => false, 'message' => 'Account not verified. Please verify via OTP first.'];
        }

        return [
            'success' => true,
            'message' => 'Login successful',
            'customer' => [
                'id' => $customer['id'],
                'phone' => $customer['phone'],
                'country_code' => $customer['country_code'],
                'full_name' => $customer['full_name'],
                'email' => $customer['email'],
                'is_verified' => $customer['is_verified']
            ]
        ];
    }

    /**
     * Update customer profile
     */
    public function updateProfile(int $customerId, array $data): array
    {
        $allowedFields = ['full_name', 'email'];
        $updates = [];
        $params = [];

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $updates[] = "{$field} = ?";
                $params[] = $data[$field];
            }
        }

        if (empty($updates)) {
            return ['success' => false, 'message' => 'No valid fields to update'];
        }

        $params[] = $customerId;
        $stmt = $this->db->prepare('UPDATE customers SET ' . implode(', ', $updates) . ' WHERE id = ?');
        $stmt->execute($params);

        return ['success' => true, 'message' => 'Profile updated successfully'];
    }

    /**
     * Get customer by ID
     */
    public function getCustomerById(int $customerId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, phone, country_code, full_name, email, is_verified, created_at FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Get customer by phone
     */
    public function getCustomerByPhone(string $phone, string $countryCode = '+91'): ?array
    {
        $phone = $this->normalizePhone($phone, $countryCode);
        $stmt = $this->db->prepare('SELECT * FROM customers WHERE phone = ?');
        $stmt->execute([$phone]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Normalize phone number to E.164 format
     */
    private function normalizePhone(string $phone, string $countryCode): string
    {
        // Remove all non-digits
        $phone = preg_replace('/\D/', '', $phone);
        
        // Remove leading zeros
        $phone = ltrim($phone, '0');
        
        // Remove country code if present
        $countryCodeDigits = ltrim($countryCode, '+');
        if (str_starts_with($phone, $countryCodeDigits)) {
            $phone = substr($phone, strlen($countryCodeDigits));
        }
        
        // Return in E.164 format
        return $countryCode . $phone;
    }

    /**
     * Generate random OTP
     */
    private function generateOtp(): string
    {
        $min = pow(10, $this->msg91OtpLength - 1);
        $max = pow(10, $this->msg91OtpLength) - 1;
        return (string)random_int($min, $max);
    }

    private function logDevelopmentOtp(string $phone, string $otp): array
    {
        error_log(sprintf(
            'BuddyDukaan local OTP for mobile ending %s: %s',
            substr($phone, -4),
            $otp
        ));

        return [
            'success' => true,
            'message' => 'Development OTP created. Check the PHP server log; no SMS was sent.'
        ];
    }

    /**
     * Send the generated OTP through MSG91's OTP API.
     */
    private function sendMsg91Otp(string $phone, string $otp): array
    {
        if ($this->msg91Mode !== 'msg91') {
            return ['success' => false, 'message' => 'Invalid MSG91_MODE. Use "msg91" for SMS or "log" for local development.'];
        }

        if ($this->msg91AuthKey === '') {
            return ['success' => false, 'message' => 'MSG91 is not configured. Add MSG91_AUTH_KEY to the project .env file.'];
        }

        if ($this->msg91TemplateId === '' || $this->msg91TemplateId === 'your_msg91_template_id_here') {
            return [
                'success' => false,
                'message' => 'MSG91 cannot send this OTP yet: create an approved OTP SMS template in MSG91 and set its ID as MSG91_TEMPLATE_ID in .env.'
            ];
        }

        $expiryMinutes = max(1, (int)ceil($this->msg91OtpExpiry / 60));

        try {
            $response = $this->httpClient->post('otp', [
                'query' => ['template_id' => $this->msg91TemplateId],
                'headers' => ['authkey' => $this->msg91AuthKey],
                'json' => [
                    'mobile' => ltrim($phone, '+'),
                    'otp' => $otp,
                    'otp_length' => $this->msg91OtpLength,
                    'otp_expiry' => $expiryMinutes,
                    'realTimeResponse' => 1,
                ],
            ]);

            $result = json_decode($response->getBody()->getContents(), true);
            if (is_array($result) && strtolower((string)($result['type'] ?? '')) === 'success') {
                return ['success' => true, 'message' => 'OTP sent successfully.'];
            }

            $providerMessage = is_array($result)
                ? (string)($result['message'] ?? $result['description'] ?? '')
                : '';
            error_log('MSG91 OTP send rejected: ' . ($providerMessage !== '' ? $providerMessage : 'Unexpected response'));

            return [
                'success' => false,
                'message' => $providerMessage !== ''
                    ? 'MSG91 did not accept the OTP request: ' . $providerMessage
                    : 'MSG91 returned an unexpected response. Check the PHP error log for details.'
            ];
        } catch (GuzzleException $e) {
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
            $responseBody = $response ? (string)$response->getBody() : '';
            $providerResult = json_decode($responseBody, true);
            $providerMessage = is_array($providerResult)
                ? (string)($providerResult['message'] ?? $providerResult['description'] ?? '')
                : '';
            error_log('MSG91 OTP API request failed: ' . ($providerMessage !== '' ? $providerMessage : $e->getMessage()));

            return [
                'success' => false,
                'message' => $providerMessage !== ''
                    ? 'MSG91 could not send the OTP: ' . $providerMessage
                    : 'Could not reach MSG91. Check the server connection and PHP error log, then try again.'
            ];
        }
    }
}