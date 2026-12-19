<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/ShopDeliverySettings.php';
require_once __DIR__ . '/ShopThemeSettings.php';
require_once __DIR__ . '/ShopBusinessDocuments.php';

use Dotenv\Dotenv;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

class Auth
{
    private const SHOP_SELECT_COLUMNS = 'id, user_id, name, slug, category, description, address,
        city, state, pincode, latitude, longitude, phone, email, gst_number, logo_url, banner_url,
        store_theme, business_documents, is_active, is_online, delivery_radius_km,
        min_order_amount, delivery_fee, free_delivery_above, delivery_mode,
        opening_time, closing_time, working_days, created_at, updated_at';

    private PDO $db;
    private PHPMailer $mailer;

    public function __construct()
    {
        $dotenv = Dotenv::createImmutable(__DIR__ . '/../');
        $dotenv->safeLoad();

        $this->db = $this->getDbConnection();
        $this->mailer = $this->configureMailer();
    }

    public function getDbConnection(): PDO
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

    private function configureMailer(): PHPMailer
    {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $_ENV['SMTP_HOST'] ?? 'smtp.gmail.com';
            $mail->SMTPAuth = true;
            $mail->Username = $_ENV['SMTP_USERNAME'] ?? 'buddydukaan@gmail.com';
            $mail->Password = $_ENV['SMTP_PASSWORD'] ?? '';
            $mail->Port = (int)($_ENV['SMTP_PORT'] ?? 587);
            $mail->SMTPSecure = $mail->Port === 465
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Timeout = 15;
            $mail->getSMTPInstance()->Timelimit = 15;
            $fromEmail = trim((string)($_ENV['SMTP_FROM_EMAIL'] ?? ''));
            if ($fromEmail === '') {
                $fromEmail = $mail->Username;
            }
            $mail->setFrom(
                $fromEmail,
                $_ENV['SMTP_FROM_NAME'] ?? 'BuddyDukaan'
            );
            $mail->isHTML(true);
            $mail->CharSet = 'UTF-8';
        } catch (Exception $e) {
            error_log('Mailer configuration failed: ' . $e->getMessage() . '; ' . $mail->ErrorInfo);
        }
        return $mail;
    }

        /**
         * Generate a URL-friendly slug from a string
         */
        private function generateSlug(string $name): string
        {
            $slug = strtolower(trim($name));
            $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
            $slug = trim($slug, '-');
        
            // Ensure uniqueness by appending a number if needed
            $originalSlug = $slug;
            $counter = 1;
            while ($this->slugExists($slug)) {
                $slug = $originalSlug . '-' . $counter;
                $counter++;
            }
        
            return $slug;
        }

        /**
         * Check if a slug already exists in the shops table
         */
        private function slugExists(string $slug): bool
        {
            $stmt = $this->db->prepare('SELECT 1 FROM shops WHERE slug = ?');
            $stmt->execute([$slug]);
            return $stmt->fetch() !== false;
        }

        /**
                 * Create a new shop for a user (always creates new, doesn't update existing)
         */
                public function createShop(int $userId, array $shopData): array
        {
                    ShopDeliverySettings::ensureSchema($this->db);
                    ShopThemeSettings::ensureSchema($this->db);
                    ShopBusinessDocuments::ensureSchema($this->db);
            $slug = $shopData['slug'] ?? $this->generateSlug($shopData['name'] ?? 'shop');
        
            $workingDays = $shopData['working_days'] ?? [1,2,3,4,5,6,7];
            if (is_array($workingDays)) {
                $workingDays = '{' . implode(',', $workingDays) . '}';
            }

                    try {
                        // Create new shop (always insert new)
                        $stmt = $this->db->prepare(
                            'INSERT INTO shops (
                                user_id, name, slug, category, description,
                                address, city, state, pincode,
                                latitude, longitude, phone, email,
                                gst_number, store_theme, delivery_radius_km,
                                min_order_amount, delivery_fee,
                                free_delivery_above, delivery_mode, opening_time,
                                closing_time, working_days
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id'
                        );
                        $stmt->execute([
                            $userId,
                            $shopData['name'] ?? '',
                            $slug,
                            $shopData['category'] ?? '',
                            $shopData['description'] ?? '',
                            $shopData['address'] ?? '',
                            $shopData['city'] ?? '',
                            $shopData['state'] ?? '',
                            $shopData['pincode'] ?? '',
                            $shopData['latitude'] ?? null,
                            $shopData['longitude'] ?? null,
                            $shopData['phone'] ?? '',
                            $shopData['email'] ?? '',
                            $shopData['gst_number'] ?? '',
                            $shopData['store_theme'] ?? null,
                            $shopData['delivery_radius_km'] ?? 5,
                            $shopData['min_order_amount'] ?? 0,
                            $shopData['delivery_fee'] ?? 0,
                            $shopData['free_delivery_above'] ?? 0,
                            $shopData['delivery_mode'] ?? 'buddydukaan',
                            $shopData['opening_time'] ?? '09:00',
                            $shopData['closing_time'] ?? '22:00',
                            $workingDays
                        ]);
                        $shop = $stmt->fetch();
                        $shopId = $shop['id'];

                                // Save operating hours to shop_operating_hours table
                                $this->saveOperatingHours($userId, $shopData['operating_hours'] ?? []);

                        if (isset($shopData['logo_url'])) {
                            $logoStmt = $this->db->prepare('UPDATE shops SET logo_url = ?, updated_at = NOW() WHERE id = ? AND user_id = ?');
                            $logoStmt->execute([$shopData['logo_url'], $shopId, $userId]);
                        }

                        return [
                            'success' => true,
                            'shop_id' => $shopId,
                            'slug' => $slug,
                            'logo_url' => $shopData['logo_url'] ?? null,
                            'store_theme' => $shopData['store_theme'] ?? null,
                        ];
                    } catch (PDOException $e) {
                        error_log("Create shop failed: " . $e->getMessage());
                        // Check for unique constraint violation on slug
                        if ($e->getCode() === '23505') {
                            return ['success' => false, 'message' => 'A store with this name already exists. Please choose a different name.'];
                        }
                        return ['success' => false, 'message' => 'Failed to create store: ' . $e->getMessage()];
                    }
        }

                /**
                 * Save operating hours to shop_operating_hours table
                 */
                private function saveOperatingHours(int $userId, array $operatingHours): void
                {
                    if (empty($operatingHours)) {
                        error_log("saveOperatingHours: No operating hours provided for user_id=$userId");
                        return;
                    }

                    error_log("saveOperatingHours: Saving operating hours for user_id=$userId, data=" . json_encode($operatingHours));

                    $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
            
                    $stmt = $this->db->prepare(
                        'INSERT INTO shop_operating_hours (user_id, day_of_week, is_open, open_time, close_time)
                         VALUES (?, ?, ?, ?, ?)
                         ON CONFLICT (user_id, day_of_week) DO UPDATE SET
                             is_open = EXCLUDED.is_open,
                             open_time = EXCLUDED.open_time,
                             close_time = EXCLUDED.close_time,
                             updated_at = NOW()'
                    );

                    foreach ($days as $day) {
                        $hours = $operatingHours[$day] ?? ['open' => 1, 'open_time' => '09:00', 'close_time' => '21:00'];
                        $isOpen = $hours['open'] ?? 1;
                        $openTime = $hours['open_time'] ?? '09:00';
                        $closeTime = $hours['close_time'] ?? '21:00';
                
                        error_log("saveOperatingHours: Saving day=$day, is_open=$isOpen, open_time=$openTime, close_time=$closeTime");
                
                        $stmt->execute([
                            $userId,
                            $day,
                            $isOpen,
                            $openTime,
                            $closeTime
                        ]);
                    }
            
                    error_log("saveOperatingHours: Completed saving for user_id=$userId");
                }

                /**
                 * Update existing shop for a user
                 */
                public function updateShop(int $userId, array $shopData, ?int $shopId = null): array
                {
                    ShopDeliverySettings::ensureSchema($this->db);
                    ShopThemeSettings::ensureSchema($this->db);
                    ShopBusinessDocuments::ensureSchema($this->db);
                    // If shopId is provided, use it; otherwise get the first shop for the user
                    if ($shopId !== null) {
                        $stmt = $this->db->prepare('SELECT id, slug, logo_url, store_theme FROM shops WHERE id = ? AND user_id = ? AND is_active = TRUE');
                        $stmt->execute([$shopId, $userId]);
                        $existingShop = $stmt->fetch();
                    } else {
                        // Fallback to first shop for backward compatibility
                        $stmt = $this->db->prepare('SELECT id, slug, logo_url, store_theme FROM shops WHERE user_id = ? AND is_active = TRUE ORDER BY created_at ASC LIMIT 1');
                        $stmt->execute([$userId]);
                        $existingShop = $stmt->fetch();
                    }

                    if (!$existingShop) {
                        if ($shopId !== null) {
                            return ['success' => false, 'message' => 'Store not found or you do not have permission to edit it.'];
                        }

                        // No existing shop, create new one
                        return $this->createShop($userId, $shopData);
                    }

                    $slug = $shopData['slug'] ?? $existingShop['slug'];
                    $workingDays = $shopData['working_days'] ?? [1,2,3,4,5,6,7];
                    if (is_array($workingDays)) {
                        $workingDays = '{' . implode(',', $workingDays) . '}';
                    }

                    try {
                        // Update existing shop
                        $stmt = $this->db->prepare(
                            'UPDATE shops SET 
                                name = ?, slug = ?, category = ?, description = ?, 
                                address = ?, city = ?, state = ?, pincode = ?, 
                                latitude = ?, longitude = ?, phone = ?, email = ?, 
                                gst_number = ?, gst_registration_type = ?, store_theme = ?, delivery_radius_km = ?,
                                min_order_amount = ?, delivery_fee = ?, 
                                free_delivery_above = ?, delivery_mode = ?, opening_time = ?,
                                closing_time = ?, working_days = ?, 
                                updated_at = NOW()
                            WHERE id = ? AND user_id = ?'
                        );
                        $stmt->execute([
                            $shopData['name'] ?? '',
                            $slug,
                            $shopData['category'] ?? '',
                            $shopData['description'] ?? '',
                            $shopData['address'] ?? '',
                            $shopData['city'] ?? '',
                            $shopData['state'] ?? '',
                            $shopData['pincode'] ?? '',
                            $shopData['latitude'] ?? null,
                            $shopData['longitude'] ?? null,
                            $shopData['phone'] ?? '',
                            $shopData['email'] ?? '',
                            $shopData['gst_number'] ?? '',
                            $shopData['gst_registration_type'] ?? 'unconfirmed',
                            $shopData['store_theme'] ?? $existingShop['store_theme'] ?? null,
                            $shopData['delivery_radius_km'] ?? 5,
                            $shopData['min_order_amount'] ?? 0,
                            $shopData['delivery_fee'] ?? 0,
                            $shopData['free_delivery_above'] ?? 0,
                            $shopData['delivery_mode'] ?? 'buddydukaan',
                            $shopData['opening_time'] ?? '09:00',
                            $shopData['closing_time'] ?? '22:00',
                            $workingDays,
                            $existingShop['id'],
                            $userId
                        ]);

                                            // Save operating hours to shop_operating_hours table
                                            $this->saveOperatingHours($userId, $shopData['operating_hours'] ?? []);

                        if (isset($shopData['logo_url'])) {
                            $logoStmt = $this->db->prepare('UPDATE shops SET logo_url = ?, updated_at = NOW() WHERE id = ? AND user_id = ?');
                            $logoStmt->execute([$shopData['logo_url'], $existingShop['id'], $userId]);
                        }

                        return [
                            'success' => true,
                            'shop_id' => $existingShop['id'],
                            'slug' => $slug,
                            'logo_url' => $shopData['logo_url'] ?? $existingShop['logo_url'],
                            'store_theme' => $shopData['store_theme'] ?? $existingShop['store_theme'] ?? null,
                        ];
                    } catch (PDOException $e) {
                        error_log("Update shop failed: " . $e->getMessage());
                        return ['success' => false, 'message' => 'Failed to update store: ' . $e->getMessage()];
                    }
                }

        /**
                 * Get all shops for a user
                 */
                public function getShopsByUserId(int $userId): array
                {
                    $stmt = $this->db->prepare(
                        'SELECT ' . self::SHOP_SELECT_COLUMNS . '
                         FROM shops
                         WHERE user_id = ? AND is_active = TRUE
                         ORDER BY created_at DESC'
                    );
                    $stmt->execute([$userId]);
                    return $stmt->fetchAll();
                }

                /**
                 * Get shop by user ID (first shop for backward compatibility)
         */
        public function getShopByUserId(int $userId): ?array
        {
                    $stmt = $this->db->prepare(
                        'SELECT ' . self::SHOP_SELECT_COLUMNS . '
                         FROM shops
                         WHERE user_id = ? AND is_active = TRUE
                         ORDER BY created_at ASC
                         LIMIT 1'
                    );
            $stmt->execute([$userId]);
            return $stmt->fetch() ?: null;
        }

        /**
                 * Get shop by ID
                 */
                public function getShopById(int $shopId, int $userId, bool $includeInactive = false): ?array
                {
                    $sql = 'SELECT ' . self::SHOP_SELECT_COLUMNS . '
                            FROM shops
                            WHERE id = ? AND user_id = ?';
                    if (!$includeInactive) {
                        $sql .= ' AND is_active = TRUE';
                    }
                    $stmt = $this->db->prepare($sql);
                    $stmt->execute([$shopId, $userId]);
                    return $stmt->fetch() ?: null;
                }

                /**
         * Get shop by slug
         */
        public function getShopBySlug(string $slug): ?array
        {
            $stmt = $this->db->prepare(
                'SELECT ' . self::SHOP_SELECT_COLUMNS . '
                 FROM shops
                 WHERE slug = ? AND is_active = TRUE'
            );
            $stmt->execute([$slug]);
            return $stmt->fetch() ?: null;
        }

    public function register(array $data): array
    {
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $fullName = trim($data['full_name'] ?? '');
        $phone = trim($data['phone'] ?? '');
        $shopName = trim($data['shop_name'] ?? '');
        $shopCategory = trim($data['shop_category'] ?? '');
        $shopAddress = trim($data['shop_address'] ?? '');
        $city = trim($data['city'] ?? '');
        $state = trim($data['state'] ?? '');
        $pincode = trim($data['pincode'] ?? '');
        $gstNumber = trim($data['gst_number'] ?? '');

        // Validation
        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid email address';
        }
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters';
        }
        if (empty($fullName)) {
            $errors[] = 'Full name is required';
        }
                // Shop fields are optional during initial signup
        if (empty($phone) || !preg_match('/^[6-9]\d{9}$/', $phone)) {
            $errors[] = 'Valid 10-digit Indian mobile number required';
        }
        // Pincode is optional during initial signup
                if (!empty($pincode) && !preg_match('/^\d{6}$/', $pincode)) {
            $errors[] = 'Valid 6-digit pincode required';
        }

        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        // Check if email exists
        $stmt = $this->db->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            return ['success' => false, 'errors' => ['Email already registered']];
        }

        // Hash password
        $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

        // Generate verification token
        $verificationToken = bin2hex(random_bytes(32));
        $tokenExpires = (new DateTime())->modify('+24 hours')->format('Y-m-d H:i:s');

        // Insert user
        $stmt = $this->db->prepare(
            'INSERT INTO users (email, password_hash, full_name, phone, shop_name, shop_category, shop_address, city, state, pincode, gst_number, verification_token, verification_token_expires) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id'
        );
        $stmt->execute([
            $email, $passwordHash, $fullName, $phone, $shopName, $shopCategory,
            $shopAddress, $city, $state, $pincode, $gstNumber, $verificationToken, $tokenExpires
        ]);
        $user = $stmt->fetch();

                // Create shop entry for the user
                if (!empty($shopName)) {
                    $shopData = [
                        'name' => $shopName,
                        'category' => $shopCategory,
                        'address' => $shopAddress,
                        'city' => $city,
                        'state' => $state,
                        'pincode' => $pincode,
                        'phone' => $phone,
                        'email' => $email,
                        'gst_number' => $gstNumber,
                    ];
                    $this->createOrUpdateShop($user['id'], $shopData);
                }

        // Send verification email
        $emailSent = $this->sendVerificationEmail($email, $fullName, $verificationToken);
        if (!$emailSent) {
            $clearToken = $this->db->prepare(
                'UPDATE users
                 SET verification_token = NULL, verification_token_expires = NULL
                 WHERE id = ? AND verification_token = ?'
            );
            $clearToken->execute([$user['id'], $verificationToken]);
        }

        return [
            'success' => true,
            'user_id' => $user['id'],
            'email_sent' => $emailSent,
            'message' => $emailSent
                ? 'Registration successful! Please check your email to verify your account.'
                : 'Your account was created, but the verification email could not be sent. Please try resending the verification email.'
        ];
    }

    private function sendVerificationEmail(string $email, string $name, string $token): bool
    {
        try {
            $appUrl = rtrim((string)($_ENV['APP_URL'] ?? 'http://localhost'), '/');
            $verifyUrl = $appUrl . "/dukaan/verify-email.php?token={$token}";

            $this->mailer->clearAddresses();
            $this->mailer->addAddress($email, $name);
            $this->mailer->Subject = 'Verify your BuddyDukaan account 🎉';

            // Beautiful HTML email template
            $htmlBody = $this->getVerificationEmailTemplate($name, $verifyUrl);
            $this->mailer->Body = $htmlBody;
            $this->mailer->AltBody = $this->getVerificationEmailText($name, $verifyUrl);

            $this->mailer->send();
            return true;
        } catch (Exception $e) {
            error_log('Verification email failed: ' . $e->getMessage() . '; ' . $this->mailer->ErrorInfo);
            return false;
        }
    }

    private function getVerificationEmailTemplate(string $name, string $verifyUrl): string
    {
        return '
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify your BuddyDukaan account</title>
</head>
<body style="margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, \'Helvetica Neue\', Arial, sans-serif; background-color: #f1f5f9; line-height: 1.6;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width: 600px; margin: 0 auto; padding: 40px 20px;">
        <!-- Header -->
        <tr>
            <td style="text-align: center; padding: 20px 0;">
                <table role="presentation" cellspacing="0" cellpadding="0" style="display: inline-block;">
                    <tr>
                        <td style="width: 56px; height: 56px; background: linear-gradient(135deg, #3b82f6, #06b6d4); border-radius: 16px; text-align: center; vertical-align: middle;">
                            <span style="font-size: 24px; font-weight: 800; color: #ffffff; line-height: 1;">B</span>
                        </td>
                        <td style="padding-left: 12px; text-align: left; vertical-align: middle;">
                            <span style="font-size: 24px; font-weight: 800; color: #0f172a; letter-spacing: -0.02em;">BuddyDukaan</span>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>

        <!-- Main Card -->
        <tr>
            <td>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background: #ffffff; border-radius: 24px; box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1); overflow: hidden;">
                    <!-- Hero Section -->
                    <tr>
                        <td style="background: linear-gradient(135deg, #3b82f6 0%, #06b6d4 100%); padding: 48px 40px; text-align: center;">
                            <div style="width: 80px; height: 80px; background: rgba(255,255,255,0.2); border-radius: 50%; margin: 0 auto 24px; display: inline-flex; align-items: center; justify-content: center;">
                                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="display: block;">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                            </div>
                            <h1 style="margin: 0 0 12px; font-size: 28px; font-weight: 800; color: #ffffff; letter-spacing: -0.02em;">Welcome to BuddyDukaan!</h1>
                            <p style="margin: 0; font-size: 16px; color: rgba(255,255,255,0.9);">Verify your email to start your journey</p>
                        </td>
                    </tr>

                    <!-- Content -->
                    <tr>
                        <td style="padding: 48px 40px;">
                            <p style="margin: 0 0 24px; font-size: 16px; color: #475569;">Hi <strong style="color: #0f172a;">' . htmlspecialchars($name) . '</strong>,</p>
                            
                            <p style="margin: 0 0 24px; font-size: 16px; color: #475569;">Thanks for signing up! We\'re excited to help you take your shop online. Just one quick step to verify your email address.</p>

                            <!-- CTA Button -->
                            <table role="presentation" cellspacing="0" cellpadding="0" style="margin: 32px auto;">
                                <tr>
                                    <td style="background: linear-gradient(135deg, #3b82f6, #06b6d4); border-radius: 12px; padding: 0;">
                                        <a href="' . htmlspecialchars($verifyUrl) . '" style="display: inline-block; padding: 16px 32px; font-family: inherit; font-size: 16px; font-weight: 700; color: #ffffff; text-decoration: none; border-radius: 12px; background: linear-gradient(135deg, #3b82f6, #06b6d4); box-shadow: 0 4px 14px rgba(59, 130, 246, 0.4);" target="_blank">
                                            Verify Email Address
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin: 24px 0 0; font-size: 14px; color: #94a3b8; text-align: center;">Or copy this link:<br><a href="' . htmlspecialchars($verifyUrl) . '" style="color: #3b82f6; word-break: break-all; font-size: 13px;">' . htmlspecialchars($verifyUrl) . '</a></p>

                            <!-- Divider -->
                            <hr style="border: none; border-top: 1px solid #e2e8f0; margin: 32px 0;">

                            <!-- Benefits -->
                            <p style="margin: 0 0 16px; font-size: 14px; font-weight: 600; color: #0f172a;">What you\'ll get:</p>
                            <ul style="margin: 0; padding: 0 0 0 20px; font-size: 14px; color: #475569;">
                                <li style="margin-bottom: 10px;"><strong>Zero-code storefront</strong> - Live in 5 minutes</li>
                                <li style="margin-bottom: 10px;"><strong>30-min delivery network</strong> - 500+ riders</li>
                                <li style="margin-bottom: 10px;"><strong>Lowest delivery rates</strong> - Save up to 40%</li>
                                <li style="margin-bottom: 10px;"><strong>WhatsApp & SMS orders</strong> - All in one dashboard</li>
                                <li><strong>Daily settlements</strong> - Direct to your bank</li>
                            </ul>

                            <!-- Expiry Notice -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top: 32px; background: #fef3c7; border-radius: 12px; padding: 16px;">
                                <tr>
                                    <td style="text-align: center;">
                                        <span style="display: inline-flex; align-items: center; gap: 8px; color: #92400e; font-size: 13px; font-weight: 500;">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><path d="M12 6v6l4 2"></path></svg>
                                            This link expires in 24 hours
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background: #f8fafc; padding: 32px 40px; border-top: 1px solid #e2e8f0; text-align: center;">
                            <p style="margin: 0 0 16px; font-size: 13px; color: #94a3b8;">Didn\'t create an account? You can safely ignore this email.</p>
                            <p style="margin: 0 0 16px; font-size: 13px; color: #94a3b8;">Need help? <a href="mailto:support@buddydukaan.com" style="color: #3b82f6; text-decoration: none;">Contact support</a></p>
                            
                            <table role="presentation" cellspacing="0" cellpadding="0" style="margin: 0 auto;">
                                <tr>
                                    <td style="padding: 0 8px;"><a href="#" style="color: #94a3b8; text-decoration: none;"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M23 3a10.9 10.9 0 0 1-3.14 1.53 4.48 4.48 0 0 0-7.86 3v1A10.66 10.66 0 0 1 3 4s-4 9 5 13a11.64 11.64 0 0 1-7 2c9 5 20 0 20-11.5a4.5 4.5 0 0 0-.08-.83A7.72 7.72 0 0 0 23 3z"></path></svg></a></td>
                                    <td style="padding: 0 8px;"><a href="#" style="color: #94a3b8; text-decoration: none;"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6z"></path><rect x="2" y="9" width="4" height="12"></rect><circle cx="4" cy="4" r="2"></circle></svg></a></td>
                                    <td style="padding: 0 8px;"><a href="#" style="color: #94a3b8; text-decoration: none;"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M22.54 6.42a2.78 2.78 0 0 0-1.94-2C18.88 4 12 4 12 4s-6.88 0-8.6.46a2.78 2.78 0 0 0-1.94 2A29 29 0 0 0 1 11.75a29 29 0 0 0 .46 5.33A2.78 2.78 0 0 0 3.4 19c1.72.46 8.6.46 8.6.46s6.88 0 8.6-.46a2.78 2.78 0 0 0 1.94-2 29 29 0 0 0 .46-5.25 29 29 0 0 0-.46-5.33z"></path><polygon points="9.75 15.02 15.5 11.75 9.75 8.48 9.75 15.02"></polygon></svg></a></td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>

        <!-- Copyright -->
        <tr>
            <td style="text-align: center; padding: 24px 20px 0;">
                <p style="margin: 0; font-size: 12px; color: #94a3b8;">&copy; 2025 BuddyDukaan. All rights reserved.</p>
                <p style="margin: 8px 0 0; font-size: 12px; color: #94a3b8;">Empowering local shopkeepers to thrive in the digital economy.</p>
            </td>
        </tr>
    </table>
</body>
</html>';
    }

    private function getVerificationEmailText(string $name, string $verifyUrl): string
    {
        return "Hi $name,\n\nWelcome to BuddyDukaan!\n\nThanks for signing up! Please verify your email address by clicking the link below:\n\n$verifyUrl\n\nThis link expires in 24 hours.\n\nWhat you'll get:\n- Zero-code storefront - Live in 5 minutes\n- 30-min delivery network - 500+ riders\n- Lowest delivery rates - Save up to 40%\n- WhatsApp & SMS orders - All in one dashboard\n- Daily settlements - Direct to your bank\n\nIf you didn't create an account, you can safely ignore this email.\n\nNeed help? Contact support@buddydukaan.com\n\n© 2025 BuddyDukaan. All rights reserved.";
    }

    public function verifyEmail(string $token): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, email, full_name, verification_token_expires FROM users WHERE verification_token = ?'
        );
        $stmt->execute([$token]);
        $user = $stmt->fetch();

        if (!$user) {
            return ['success' => false, 'message' => 'Invalid or expired verification link'];
        }

        if (new DateTime($user['verification_token_expires']) < new DateTime()) {
            return ['success' => false, 'message' => 'Verification link has expired. Please register again.'];
        }

        // Update user as verified
        $stmt = $this->db->prepare(
            'UPDATE users SET is_verified = TRUE, verification_token = NULL, verification_token_expires = NULL WHERE id = ?'
        );
        $stmt->execute([$user['id']]);

        return [
            'success' => true,
            'message' => 'Email verified successfully! You can now log in.',
            'user' => ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['full_name']]
        ];
    }

            public function resendVerificationEmail(int $userId, string $email, string $name): bool
            {
                // Generate new verification token
                $verificationToken = bin2hex(random_bytes(32));
                $tokenExpires = (new DateTime())->modify('+24 hours')->format('Y-m-d H:i:s');

                // Update user with new token
                $stmt = $this->db->prepare(
                    'UPDATE users SET verification_token = ?, verification_token_expires = ? WHERE id = ?'
                );
                $stmt->execute([$verificationToken, $tokenExpires, $userId]);

                $sent = $this->sendVerificationEmail($email, $name, $verificationToken);
                if (!$sent) {
                    $clearToken = $this->db->prepare(
                        'UPDATE users
                         SET verification_token = NULL, verification_token_expires = NULL
                         WHERE id = ? AND verification_token = ?'
                    );
                    $clearToken->execute([$userId, $verificationToken]);
                }

                return $sent;
            }

    public function login(string $email, string $password): array
    {
        $stmt = $this->db->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([strtolower(trim($email))]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            return ['success' => false, 'message' => 'Invalid email or password'];
        }

        if (!$user['is_verified']) {
                // Check if verification token exists and is not expired
                $hasValidToken = !empty($user['verification_token']) 
                    && !empty($user['verification_token_expires'])
                    && new DateTime($user['verification_token_expires']) > new DateTime();
            
                if ($hasValidToken) {
                    return [
                        'success' => false, 
                        'message' => 'Please verify your email first. A verification link was already sent to your email.',
                        'needs_verification' => true,
                        'email' => $user['email'],
                        'can_resend' => false,
                        'resend_after' => null
                    ];
                } else {
                    // Generate new verification token and send email
                    $emailSent = $this->resendVerificationEmail($user['id'], $user['email'], $user['full_name']);
                    return [
                        'success' => false, 
                        'message' => $emailSent
                            ? 'Your email is not verified. We\'ve sent a new verification link to your email.'
                            : 'Your email is not verified, and we could not send a new verification link. Please try again later.',
                        'needs_verification' => true,
                        'email' => $user['email'],
                        'can_resend' => true,
                        'resend_after' => 60 // seconds
                    ];
                }
        }

        // Update last login
        $stmt = $this->db->prepare('UPDATE users SET last_login = NOW() WHERE id = ?');
        $stmt->execute([$user['id']]);

        return [
            'success' => true,
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'full_name' => $user['full_name'],
                'shop_name' => $user['shop_name']
            ]
        ];
    }

            public function requestPasswordReset(string $email): array
            {
                $stmt = $this->db->prepare('SELECT id, email, full_name FROM users WHERE email = ?');
                $stmt->execute([strtolower(trim($email))]);
                $user = $stmt->fetch();

                // Always return success for security (don't reveal if email exists)
                if (!$user) {
                    return ['success' => true, 'message' => 'If the email exists, a reset link has been sent.'];
                }

                // Generate reset token
                $resetToken = bin2hex(random_bytes(32));
                $tokenExpires = (new DateTime())->modify('+1 hour')->format('Y-m-d H:i:s');

                // Update user with reset token
                $stmt = $this->db->prepare(
                    'UPDATE users SET reset_token = ?, reset_token_expires = ? WHERE id = ?'
                );
                $stmt->execute([$resetToken, $tokenExpires, $user['id']]);

                // Send reset email
                $sent = $this->sendPasswordResetEmail($user['email'], $user['full_name'], $resetToken);
                if (!$sent) {
                    $clearToken = $this->db->prepare(
                        'UPDATE users SET reset_token = NULL, reset_token_expires = NULL
                         WHERE id = ? AND reset_token = ?'
                    );
                    $clearToken->execute([$user['id'], $resetToken]);
                }

                return ['success' => true, 'message' => 'If the email exists, a reset link has been sent.'];
            }

            private function sendPasswordResetEmail(string $email, string $name, string $token): bool
            {
                try {
                    $appUrl = rtrim((string)($_ENV['APP_URL'] ?? 'http://localhost'), '/');
                    $resetUrl = $appUrl . "/dukaan/reset-password.php?token={$token}";

                    $this->mailer->clearAddresses();
                    $this->mailer->addAddress($email, $name);
                    $this->mailer->Subject = 'Reset your BuddyDukaan password';

                    $htmlBody = $this->getPasswordResetEmailTemplate($name, $resetUrl);
                    $this->mailer->Body = $htmlBody;
                    $this->mailer->AltBody = $this->getPasswordResetEmailText($name, $resetUrl);

                    $this->mailer->send();
                    return true;
                } catch (Exception $e) {
                    error_log('Password reset email failed: ' . $e->getMessage() . '; ' . $this->mailer->ErrorInfo);
                    return false;
                }
            }

            private function getPasswordResetEmailTemplate(string $name, string $resetUrl): string
            {
                return '
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Reset your BuddyDukaan password</title>
        </head>
        <body style="margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, \'Helvetica Neue\', Arial, sans-serif; background-color: #f1f5f9; line-height: 1.6;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width: 600px; margin: 0 auto; padding: 40px 20px;">
                <tr>
                    <td style="text-align: center; padding: 20px 0;">
                        <table role="presentation" cellspacing="0" cellpadding="0" style="display: inline-block;">
                            <tr>
                                <td style="width: 56px; height: 56px; background: linear-gradient(135deg, #3b82f6, #06b6d4); border-radius: 16px; text-align: center; vertical-align: middle;">
                                    <span style="font-size: 24px; font-weight: 800; color: #ffffff; line-height: 1;">B</span>
                                </td>
                                <td style="padding-left: 12px; text-align: left; vertical-align: middle;">
                                    <span style="font-size: 24px; font-weight: 800; color: #0f172a; letter-spacing: -0.02em;">BuddyDukaan</span>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <tr>
                    <td>
                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background: #ffffff; border-radius: 24px; box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1); overflow: hidden;">
                            <tr>
                                <td style="background: linear-gradient(135deg, #3b82f6 0%, #06b6d4 100%); padding: 48px 40px; text-align: center;">
                                    <div style="width: 80px; height: 80px; background: rgba(255,255,255,0.2); border-radius: 50%; margin: 0 auto 24px; display: inline-flex; align-items: center; justify-content: center;">
                                        <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="display: block;">
                                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                        </svg>
                                    </div>
                                    <h1 style="margin: 0 0 12px; font-size: 28px; font-weight: 800; color: #ffffff; letter-spacing: -0.02em;">Reset Your Password</h1>
                                    <p style="margin: 0; font-size: 16px; color: rgba(255,255,255,0.9);">Secure link to create a new password</p>
                                </td>
                            </tr>

                            <tr>
                                <td style="padding: 48px 40px;">
                                    <p style="margin: 0 0 24px; font-size: 16px; color: #475569;">Hi <strong style="color: #0f172a;">' . htmlspecialchars($name) . '</strong>,</p>
                            
                                    <p style="margin: 0 0 24px; font-size: 16px; color: #475569;">You requested to reset your password. Click the button below to create a new password.</p>

                                    <table role="presentation" cellspacing="0" cellpadding="0" style="margin: 32px auto;">
                                        <tr>
                                            <td style="background: linear-gradient(135deg, #3b82f6, #06b6d4); border-radius: 12px; padding: 0;">
                                                <a href="' . htmlspecialchars($resetUrl) . '" style="display: inline-block; padding: 16px 32px; font-family: inherit; font-size: 16px; font-weight: 700; color: #ffffff; text-decoration: none; border-radius: 12px; background: linear-gradient(135deg, #3b82f6, #06b6d4); box-shadow: 0 4px 14px rgba(59, 130, 246, 0.4);" target="_blank">
                                                    Reset Password
                                                </a>
                                            </td>
                                        </tr>
                                    </table>

                                    <p style="margin: 24px 0 0; font-size: 14px; color: #94a3b8; text-align: center;">Or copy this link:<br><a href="' . htmlspecialchars($resetUrl) . '" style="color: #3b82f6; word-break: break-all; font-size: 13px;">' . htmlspecialchars($resetUrl) . '</a></p>

                                    <hr style="border: none; border-top: 1px solid #e2e8f0; margin: 32px 0;">

                                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background: #fef3c7; border-radius: 12px; padding: 16px;">
                                        <tr>
                                            <td style="text-align: center;">
                                                <span style="display: inline-flex; align-items: center; gap: 8px; color: #92400e; font-size: 13px; font-weight: 500;">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><path d="M12 6v6l4 2"></path></svg>
                                                    This link expires in 1 hour
                                                </span>
                                            </td>
                                        </tr>
                                    </table>

                                    <p style="margin: 24px 0 0; font-size: 14px; color: #94a3b8;">If you didn\'t request this, you can safely ignore this email. Your password won\'t change.</p>
                                </td>
                            </tr>

                            <tr>
                                <td style="background: #f8fafc; padding: 32px 40px; border-top: 1px solid #e2e8f0; text-align: center;">
                                    <p style="margin: 0 0 16px; font-size: 13px; color: #94a3b8;">Need help? <a href="mailto:support@buddydukaan.com" style="color: #3b82f6; text-decoration: none;">Contact support</a></p>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <tr>
                    <td style="text-align: center; padding: 24px 20px 0;">
                        <p style="margin: 0; font-size: 12px; color: #94a3b8;">&copy; 2025 BuddyDukaan. All rights reserved.</p>
                    </td>
                </tr>
            </table>
        </body>
        </html>';
            }

            private function getPasswordResetEmailText(string $name, string $resetUrl): string
            {
                return "Hi $name,\n\nYou requested to reset your password. Click the link below to create a new password:\n\n$resetUrl\n\nThis link expires in 1 hour.\n\nIf you didn't request this, you can safely ignore this email. Your password won't change.\n\nNeed help? Contact support@buddydukaan.com\n\n© 2025 BuddyDukaan. All rights reserved.";
            }

            public function resetPassword(string $token, string $newPassword): array
            {
                $stmt = $this->db->prepare(
                    'SELECT id, email, full_name, reset_token_expires FROM users WHERE reset_token = ?'
                );
                $stmt->execute([$token]);
                $user = $stmt->fetch();

                if (!$user) {
                    return ['success' => false, 'message' => 'Invalid or expired reset link'];
                }

                if (new DateTime($user['reset_token_expires']) < new DateTime()) {
                    return ['success' => false, 'message' => 'Reset link has expired. Please request a new one.'];
                }

                if (strlen($newPassword) < 8) {
                    return ['success' => false, 'message' => 'Password must be at least 8 characters'];
                }

                // Hash new password
                $passwordHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);

                // Update password and clear reset token
                $stmt = $this->db->prepare(
                    'UPDATE users SET password_hash = ?, reset_token = NULL, reset_token_expires = NULL WHERE id = ?'
                );
                $stmt->execute([$passwordHash, $user['id']]);

                return [
                    'success' => true,
                    'message' => 'Password reset successfully! You can now log in.',
                    'user' => ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['full_name']]
                ];
            }
}