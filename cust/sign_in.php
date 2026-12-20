<?php
$customerSessionLifetime = 60 * 60 * 24 * 30;
$customerSessionCookieSecure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
ini_set('session.gc_maxlifetime', (string)$customerSessionLifetime);
session_set_cookie_params([
    'lifetime' => $customerSessionLifetime,
    'path' => '/',
    'secure' => $customerSessionCookieSecure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
require_once __DIR__ . '/../src/CustomerAuth.php';
require_once __DIR__ . '/../src/CustomerReturnPath.php';

$redirectAfterSignIn = static function (): void {
    $customerSessionLifetime = 60 * 60 * 24 * 30;
    $customerSessionCookieSecure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    setcookie(session_name(), session_id(), [
        'expires' => time() + $customerSessionLifetime,
        'path' => '/',
        'secure' => $customerSessionCookieSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $returnPath = CustomerReturnPath::validate((string)($_SESSION['customer_signin_return_path'] ?? ''));
    unset($_SESSION['customer_signin_return_path']);
    header('Location: ' . ($returnPath ?? '/index.php'));
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $returnPath = CustomerReturnPath::validate(
        isset($_GET['return']) && is_string($_GET['return']) ? $_GET['return'] : ''
    );
    if ($returnPath !== null) {
        $_SESSION['customer_signin_return_path'] = $returnPath;
    } else {
        unset($_SESSION['customer_signin_return_path']);
    }
}

$csrfSessionKey = 'customer_signin_csrf';
if (empty($_SESSION[$csrfSessionKey])) {
    $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[$csrfSessionKey];
$postString = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
};

$auth = new CustomerAuth();
$auth->initializeTables();
$otpMode = $auth->getOtpMode();
$widgetConfig = $auth->getWidgetClientConfig();
$recaptchaSiteKey = $_ENV['RECAPTCHA_SITE_KEY'] ?? '';
$recaptchaSecretKey = $_ENV['RECAPTCHA_SECRET_KEY'] ?? '';
$recaptchaVerifyUrl = $_ENV['RECAPTCHA_VERIFY_URL'] ?? 'https://www.google.com/recaptcha/api/siteverify';

$errors = [];
$success = false;
$step = 'phone'; // phone, otp_captcha, otp, password_setup, password_login, password_reset
$sendWidgetOtpOnLoad = false;
$formData = [];
$phone = '';
$countryCode = '+91';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $postString('action');

    $csrfProtectedActions = ['setup_password', 'login_password', 'show_password_reset', 'start_password_reset', 'reset_password', 'send_otp_after_captcha'];
    $csrfIsValid = !in_array($action, $csrfProtectedActions, true)
        || hash_equals($csrfToken, $postString('csrf_token'));

    if (!$csrfIsValid) {
        $errors[] = 'Your sign-in session expired. Please try again.';
        $step = !empty($_SESSION['customer_setup_id']) ? 'password_setup'
            : (!empty($_SESSION['customer_password_reset_verified_id']) ? 'password_reset'
                : (!empty($_SESSION['customer_password_login_id']) ? 'password_login' : 'phone'));
    } elseif ($action === 'send_otp') {
        $phone = trim($postString('phone'));
        $countryCode = trim($postString('country_code') ?: '+91');
        $formData = ['phone' => $phone, 'country_code' => $countryCode];
        
        // Validate phone
        if (empty($phone)) {
            $errors[] = 'Phone number is required';
        } elseif (!preg_match('/^[6-9]\d{9}$/', $phone)) {
            $errors[] = 'Please enter a valid 10-digit Indian mobile number';
        }

        if (empty($errors)) {
            unset(
                $_SESSION['customer_setup_id'],
                $_SESSION['customer_setup_verified_at'],
                $_SESSION['customer_password_login_id'],
                $_SESSION['customer_password_login_started_at'],
                $_SESSION['customer_password_reset_id'],
                $_SESSION['customer_password_reset_pending'],
                $_SESSION['customer_password_reset_verified_id'],
                $_SESSION['customer_password_reset_verified_at']
            );
            $passwordCustomerId = $auth->getCustomerIdForPasswordLogin($phone, $countryCode);
            if ($passwordCustomerId !== null) {
                $_SESSION['customer_phone'] = $auth->normalizeCustomerPhone($phone, $countryCode);
                $_SESSION['customer_country_code'] = $countryCode;
                $_SESSION['customer_password_login_id'] = $passwordCustomerId;
                $_SESSION['customer_password_login_started_at'] = time();
                $step = 'password_login';
                $success = 'Enter your password to sign in.';
            } elseif ($recaptchaSiteKey && $recaptchaSecretKey) {
                try {
                    $_SESSION['customer_phone'] = $auth->normalizeCustomerPhone($phone, $countryCode);
                    $_SESSION['customer_country_code'] = $countryCode;
                    $step = 'otp_captcha';
                    $success = 'Complete verification before we send an OTP.';
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            } elseif ($otpMode === 'widget') {
                if (!$widgetConfig['configured']) {
                    $errors[] = 'MSG91 widget is not configured. Set MSG91_AUTH_KEY, MSG91_WIDGET_ID, and MSG91_WIDGET_TOKEN in .env.';
                } else {
                    try {
                        $normalizedPhone = $auth->normalizeCustomerPhone($phone, $countryCode);
                        $_SESSION['customer_phone'] = $normalizedPhone;
                        $_SESSION['customer_country_code'] = $countryCode;
                        $step = 'otp';
                        $success = 'Use the OTP sent by MSG91 to verify your mobile number.';
                        $sendWidgetOtpOnLoad = true;
                    } catch (InvalidArgumentException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
            } else {
                $result = $auth->sendOtp($phone, $countryCode);
                if ($result['success']) {
                    $_SESSION['customer_phone'] = $result['phone'];
                    $_SESSION['customer_country_code'] = $countryCode;
                    $step = 'otp';
                    $success = $result['message'];
                } else {
                    $errors[] = $result['message'];
                }
            }
        }
    } elseif ($action === 'send_otp_after_captcha') {
        $phone = $_SESSION['customer_phone'] ?? '';
        $countryCode = $_SESSION['customer_country_code'] ?? '+91';
        $step = 'otp_captcha';

        if ($phone === '') {
            $errors[] = 'Enter your mobile number and try again.';
            $step = 'phone';
        } elseif (!$recaptchaSiteKey || !$recaptchaSecretKey) {
            $errors[] = 'reCAPTCHA is not configured. Please start again.';
            $step = 'phone';
        } else {
            $recaptchaToken = trim($postString('recaptcha_token'));
            if ($recaptchaToken === '') {
                $errors[] = 'Please complete the reCAPTCHA verification.';
            } else {
                $recaptchaResult = $auth->verifyRecaptcha($recaptchaToken);
                if (!$recaptchaResult['success']) {
                    $errors[] = $recaptchaResult['message'];
                }
            }

            if (empty($errors)) {
                if ($otpMode === 'widget') {
                    if (!$widgetConfig['configured']) {
                        $errors[] = 'MSG91 widget is not configured. Set MSG91_AUTH_KEY, MSG91_WIDGET_ID, and MSG91_WIDGET_TOKEN in .env.';
                    } else {
                        $step = 'otp';
                        $success = 'Use the OTP sent by MSG91 to verify your mobile number.';
                        $sendWidgetOtpOnLoad = true;
                    }
                } else {
                    $result = $auth->sendOtp($phone, $countryCode);
                    if ($result['success']) {
                        $_SESSION['customer_phone'] = $result['phone'];
                        $step = 'otp';
                        $success = $result['message'];
                    } else {
                        $errors[] = $result['message'];
                    }
                }
            }
        }
    } elseif ($action === 'verify_otp' || $action === 'verify_widget_token') {
        $phone = $_SESSION['customer_phone'] ?? '';
        $countryCode = $_SESSION['customer_country_code'] ?? '+91';
        $step = $phone !== '' ? 'otp' : 'phone';

        if ($action === 'verify_widget_token') {
            $accessToken = trim($postString('access_token'));
            if ($otpMode !== 'widget') {
                $errors[] = 'MSG91 widget verification is not enabled.';
            } elseif ($phone === '') {
                $errors[] = 'Enter your mobile number and request a new OTP.';
                $step = 'phone';
            } elseif ($accessToken === '') {
                $errors[] = 'MSG91 did not provide a verification token. Please try again.';
                $step = 'otp';
            }

            if (empty($errors)) {
                $result = $auth->verifyWidgetAccessToken($accessToken, $phone, $countryCode);
            }
        } else {
            $otp = trim($postString('otp'));

            if (empty($otp)) {
                $errors[] = 'OTP is required';
            } elseif (!preg_match('/^\d{6}$/', $otp)) {
                $errors[] = 'Please enter a valid 6-digit OTP';
            }

            if (empty($errors)) {
                $result = $auth->verifyOtp($phone, $otp, $countryCode);
            }
        }

        if (empty($errors) && isset($result)) {
            if ($result['success']) {
                $customer = $result['customer'];
                session_regenerate_id(true);

                if (!empty($_SESSION['customer_password_reset_pending'])) {
                    $resetCustomerId = (int)($_SESSION['customer_password_reset_id'] ?? 0);
                    if ($resetCustomerId !== (int)$customer['id']) {
                        $errors[] = 'The verified mobile number does not match this account. Start again.';
                        $step = 'phone';
                    } else {
                        $_SESSION['customer_password_reset_verified_id'] = (int)$customer['id'];
                        $_SESSION['customer_password_reset_verified_at'] = time();
                        unset($_SESSION['customer_password_reset_pending'], $_SESSION['customer_password_reset_id']);
                        $step = 'password_reset';
                    }
                } elseif ($customer['has_password']) {
                    $_SESSION['customer_password_login_id'] = (int)$customer['id'];
                    $_SESSION['customer_password_login_started_at'] = time();
                    $step = 'password_login';
                } else {
                    $_SESSION['customer_setup_id'] = (int)$customer['id'];
                    $_SESSION['customer_setup_verified_at'] = time();
                    $step = 'password_setup';
                }
                $success = $result['message'];
            } else {
                $errors[] = $result['message'];
                $step = 'otp';
            }
        } elseif ($step !== 'phone') {
            $step = 'otp';
        }
    } elseif ($action === 'setup_password') {
        $customerId = (int)($_SESSION['customer_setup_id'] ?? 0);
        $verifiedAt = (int)($_SESSION['customer_setup_verified_at'] ?? 0);
        $password = $postString('password');
        $confirmPassword = $postString('confirm_password');
        
        if ($customerId <= 0 || $verifiedAt <= 0 || time() - $verifiedAt > 600) {
            $errors[] = 'Please verify your mobile number before setting a password.';
            $step = 'phone';
        } elseif ($password === '') {
            $errors[] = 'Password is required';
        } elseif (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters';
        } elseif ($password !== $confirmPassword) {
            $errors[] = 'Passwords do not match';
        }
        
        if (empty($errors)) {
            $result = $auth->setupPassword($customerId, $password);
            if ($result['success']) {
                session_regenerate_id(true);
                $_SESSION['customer_id'] = $customerId;
                unset(
                    $_SESSION['customer_setup_id'],
                    $_SESSION['customer_setup_verified_at'],
                    $_SESSION['customer_phone'],
                    $_SESSION['customer_country_code']
                );
                $redirectAfterSignIn();
            } else {
                $errors[] = $result['message'];
                $step = 'password_setup';
            }
        } else {
            $step = $customerId > 0 ? 'password_setup' : 'phone';
        }
    } elseif ($action === 'login_password') {
        $customerId = (int)($_SESSION['customer_password_login_id'] ?? 0);
        $startedAt = (int)($_SESSION['customer_password_login_started_at'] ?? 0);
        $phone = $_SESSION['customer_phone'] ?? '';
        $countryCode = $_SESSION['customer_country_code'] ?? '+91';
        $password = $postString('password');

        if ($customerId <= 0 || $phone === '' || $startedAt <= 0 || time() - $startedAt > 600) {
            $errors[] = 'Please verify your mobile number again before signing in.';
            $step = 'phone';
        } elseif ($password === '') {
            $errors[] = 'Password is required';
            $step = 'password_login';
        }
        
        if (empty($errors)) {
            $result = $auth->loginWithPassword($phone, $password, $countryCode);
            if ($result['success'] && (int)$result['customer']['id'] === $customerId) {
                session_regenerate_id(true);
                $_SESSION['customer_id'] = $customerId;
                unset(
                    $_SESSION['customer_password_login_id'],
                    $_SESSION['customer_password_login_started_at'],
                    $_SESSION['customer_password_reset_id'],
                    $_SESSION['customer_password_reset_pending'],
                    $_SESSION['customer_password_reset_verified_id'],
                    $_SESSION['customer_password_reset_verified_at'],
                    $_SESSION['customer_phone'],
                    $_SESSION['customer_country_code']
                );
                $redirectAfterSignIn();
            } else {
                $errors[] = $result['success'] ? 'Invalid phone number or password' : $result['message'];
                $step = 'password_login';
            }
        }
    } elseif ($action === 'show_password_reset') {
        $customerId = (int)($_SESSION['customer_password_login_id'] ?? 0);
        $startedAt = (int)($_SESSION['customer_password_login_started_at'] ?? 0);
        if ($customerId > 0 && $startedAt > 0 && time() - $startedAt <= 600) {
            $step = 'password_reset_request';
        } else {
            $errors[] = 'Please enter your mobile number again.';
            $step = 'phone';
        }
    } elseif ($action === 'start_password_reset') {
        $customerId = (int)($_SESSION['customer_password_login_id'] ?? 0);
        $startedAt = (int)($_SESSION['customer_password_login_started_at'] ?? 0);
        $phone = $_SESSION['customer_phone'] ?? '';
        $countryCode = $_SESSION['customer_country_code'] ?? '+91';
        $step = 'password_reset_request';

        if ($customerId <= 0 || $phone === '' || $startedAt <= 0 || time() - $startedAt > 600) {
            $errors[] = 'Please verify your mobile number again before resetting your password.';
            $step = 'phone';
        } elseif ($otpMode === 'widget' && !$widgetConfig['configured']) {
            $errors[] = 'MSG91 widget is not configured. Set MSG91_AUTH_KEY, MSG91_WIDGET_ID, and MSG91_WIDGET_TOKEN in .env.';
            $step = 'password_reset_request';
        } elseif ($recaptchaSiteKey && $recaptchaSecretKey) {
            $recaptchaToken = trim($postString('recaptcha_token'));
            if ($recaptchaToken === '') {
                $errors[] = 'Please complete the reCAPTCHA verification.';
                $step = 'password_reset_request';
            } else {
                $recaptchaResult = $auth->verifyRecaptcha($recaptchaToken);
                if (!$recaptchaResult['success']) {
                    $errors[] = $recaptchaResult['message'];
                    $step = 'password_reset_request';
                }
            }
        }

        if (empty($errors)) {
            if ($otpMode === 'widget') {
                $_SESSION['customer_password_reset_id'] = $customerId;
                $_SESSION['customer_password_reset_pending'] = true;
                $step = 'otp';
                $success = 'Use the OTP sent by MSG91 to verify your mobile number.';
                $sendWidgetOtpOnLoad = true;
            } else {
                $result = $auth->sendOtp($phone, $countryCode);
                if ($result['success']) {
                    $_SESSION['customer_password_reset_id'] = $customerId;
                    $_SESSION['customer_password_reset_pending'] = true;
                    $step = 'otp';
                    $success = $result['message'];
                } else {
                    $errors[] = $result['message'];
                    $step = 'password_reset_request';
                }
            }
        }
    } elseif ($action === 'reset_password') {
        $customerId = (int)($_SESSION['customer_password_reset_verified_id'] ?? 0);
        $verifiedAt = (int)($_SESSION['customer_password_reset_verified_at'] ?? 0);
        $password = $postString('password');
        $confirmPassword = $postString('confirm_password');
        $step = 'password_reset';

        if ($customerId <= 0 || $verifiedAt <= 0 || time() - $verifiedAt > 600) {
            $errors[] = 'Please verify your mobile number again before setting a new password.';
            $step = 'phone';
        } elseif (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters';
        } elseif ($password !== $confirmPassword) {
            $errors[] = 'Passwords do not match';
        }

        if (empty($errors)) {
            $result = $auth->resetPasswordAfterOtp($customerId, $password);
            if ($result['success']) {
                session_regenerate_id(true);
                $_SESSION['customer_id'] = $customerId;
                unset(
                    $_SESSION['customer_password_login_id'],
                    $_SESSION['customer_password_login_started_at'],
                    $_SESSION['customer_password_reset_id'],
                    $_SESSION['customer_password_reset_pending'],
                    $_SESSION['customer_password_reset_verified_id'],
                    $_SESSION['customer_password_reset_verified_at'],
                    $_SESSION['customer_phone'],
                    $_SESSION['customer_country_code']
                );
                $redirectAfterSignIn();
            } else {
                $errors[] = $result['message'];
            }
        }
    } elseif ($action === 'resend_otp') {
        $phone = $_SESSION['customer_phone'] ?? '';
        $countryCode = $_SESSION['customer_country_code'] ?? '+91';
        
        if ($phone) {
            $result = $auth->sendOtp($phone, $countryCode);
            if ($result['success']) {
                $success = $result['message'];
            } else {
                $errors[] = $result['message'];
            }
        }
        $step = 'otp';
    } elseif ($action === 'switch_to_password') {
        $step = !empty($_SESSION['customer_password_login_id']) ? 'password_login' : 'phone';
    } elseif ($action === 'switch_to_otp') {
        unset(
            $_SESSION['customer_setup_id'],
            $_SESSION['customer_setup_verified_at'],
            $_SESSION['customer_password_login_id'],
            $_SESSION['customer_password_login_started_at'],
            $_SESSION['customer_password_reset_id'],
            $_SESSION['customer_password_reset_pending'],
            $_SESSION['customer_password_reset_verified_id'],
            $_SESSION['customer_password_reset_verified_at'],
            $_SESSION['customer_phone'],
            $_SESSION['customer_country_code']
        );
        $step = 'phone';
    } elseif ($action === 'back_to_password_login') {
        $customerId = (int)($_SESSION['customer_password_login_id'] ?? 0);
        $startedAt = (int)($_SESSION['customer_password_login_started_at'] ?? 0);
        if ($customerId > 0 && $startedAt > 0 && time() - $startedAt <= 600) {
            unset($_SESSION['customer_password_reset_verified_id'], $_SESSION['customer_password_reset_verified_at']);
            $step = 'password_login';
        } else {
            $errors[] = 'Please verify your mobile number again.';
            $step = 'phone';
        }
    } elseif ($action === 'back_to_otp') {
        $step = !empty($_SESSION['customer_phone']) ? 'otp' : 'phone';
    }
}

// Check if already logged in
if (isset($_SESSION['customer_id'])) {
    $redirectAfterSignIn();
}

// Country codes with flags
$countryCodes = [
    '+91' => ['name' => 'India', 'flag' => '🇮🇳', 'pattern' => '[6-9]\d{9}', 'length' => 10],
    '+1' => ['name' => 'USA/Canada', 'flag' => '🇺🇸', 'pattern' => '\d{10}', 'length' => 10],
    '+44' => ['name' => 'UK', 'flag' => '🇬🇧', 'pattern' => '\d{10}', 'length' => 10],
    '+61' => ['name' => 'Australia', 'flag' => '🇦🇺', 'pattern' => '\d{9}', 'length' => 9],
    '+971' => ['name' => 'UAE', 'flag' => '🇦🇪', 'pattern' => '\d{9}', 'length' => 9],
    '+65' => ['name' => 'Singapore', 'flag' => '🇸🇬', 'pattern' => '\d{8}', 'length' => 8],
];
$widgetIdentifier = preg_replace('/\D/', '', $_SESSION['customer_phone'] ?? '');
$isPasswordModal = in_array($step, ['password_login', 'password_reset_request', 'password_reset'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Sign in to BuddyDukaan - Shop from local stores">
    <title>Sign In | BuddyDukaan</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --ink: #0f172a;
            --ink-light: #334155;
            --muted: #64748b;
            --muted-light: #94a3b8;
            --line: #e2e8f0;
            --line-dark: #cbd5e1;
            --surface: #ffffff;
            --canvas: #f8fafc;
            --green: #166534;
            --green-light: #15803d;
            --green-soft: #dcfce7;
            --green-lighter: #f0fdf4;
            --orange: #ea580c;
            --orange-soft: #ffedd5;
            --red: #dc2626;
            --red-soft: #fef2f2;
            --shadow-sm: 0 1px 2px rgba(15, 23, 42, 0.05);
            --shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
            --shadow-lg: 0 12px 32px rgba(15, 23, 42, 0.12);
            --radius-sm: 8px;
            --radius: 12px;
            --radius-lg: 16px;
            --radius-xl: 20px;
            --transition: 150ms cubic-bezier(0.4, 0, 0.2, 1);
        }

        *, *::before, *::after { box-sizing: border-box; }
        
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: 0.01ms !important; transition-duration: 0.01ms !important; }
        }

        html { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }
        
        body {
            margin: 0;
            background: var(--canvas);
            color: var(--ink);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            font-family: 'Inter', ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            line-height: 1.6;
        }

        body.modal-mode::before {
            z-index: 0;
            background: rgba(15, 23, 42, 0.62);
        }

        body.modal-mode .auth-container {
            position: relative;
            z-index: 1;
            box-shadow: 0 24px 80px rgba(15, 23, 42, 0.28);
        }

        /* Background decoration */
        body::before {
            content: '';
            position: fixed;
            inset: 0;
            background: 
                radial-gradient(ellipse 80% 50% at 50% -20%, var(--green-soft) 0%, transparent 70%),
                radial-gradient(ellipse 60% 40% at 100% 100%, var(--orange-soft) 0%, transparent 60%);
            pointer-events: none;
            z-index: -1;
        }

        a { color: var(--green); text-decoration: none; font-weight: 600; transition: color var(--transition); }
        a:hover { color: var(--green-light); text-decoration: underline; }
        a:focus-visible { outline: 2px solid var(--green); outline-offset: 2px; border-radius: 2px; }

        /* Auth Container */
        .auth-container {
            width: 100%;
            max-width: 440px;
            background: var(--surface);
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-lg);
            border: 1px solid var(--line);
            overflow: hidden;
            animation: slideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes slideUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Header */
        .auth-header {
            padding: 36px 32px 24px;
            text-align: center;
            background: linear-gradient(135deg, var(--green) 0%, var(--green-dark) 100%);
            position: relative;
            overflow: hidden;
        }

        .auth-header::before {
            content: '';
            position: absolute;
            inset: 0;
            background: url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
            opacity: 0.5;
        }

        .auth-logo {
            width: 64px;
            height: 64px;
            margin: 0 auto 20px;
            display: grid;
            place-items: center;
            border-radius: 18px;
            background: rgba(255,255,255,0.15);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.2);
            position: relative;
            z-index: 1;
            box-shadow: 0 8px 24px rgba(0,0,0,0.1);
        }

        .auth-header h1 {
            margin: 0 0 8px;
            font-size: 1.875rem;
            font-weight: 800;
            letter-spacing: -0.03em;
            color: white;
            position: relative;
            z-index: 1;
        }

        .auth-header p {
            margin: 0;
            opacity: 0.9;
            font-size: 1rem;
            font-weight: 400;
            color: rgba(255,255,255,0.9);
            position: relative;
            z-index: 1;
        }

        /* Body */
        .auth-body {
            padding: 32px;
        }

        /* Step Indicator */
        .step-indicator {
            display: flex;
            justify-content: center;
            gap: 8px;
            margin-bottom: 28px;
        }

        .step-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: var(--line);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
        }

        .step-dot::before {
            content: '';
            position: absolute;
            inset: -3px;
            border-radius: 50%;
            border: 2px solid transparent;
            transition: border-color var(--transition);
        }

        .step-dot.active {
            background: var(--green);
            transform: scale(1.25);
            box-shadow: 0 0 0 4px var(--green-soft);
        }

        .step-dot.completed {
            background: var(--green);
        }

        .step-dot.completed::after {
            content: '✓';
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            color: white;
            font-size: 7px;
            font-weight: 700;
            line-height: 1;
        }

        /* Messages */
        .message {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 14px 16px;
            border-radius: var(--radius);
            margin-bottom: 24px;
            font-size: 0.9rem;
            line-height: 1.5;
            animation: fadeIn 0.3s ease;
        }
        .message[hidden] { display: none; }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .message-error {
            background: var(--red-soft);
            border: 1px solid #fecaca;
            color: var(--red);
        }

        .message-success {
            background: var(--green-soft);
            border: 1px solid #86efac;
            color: var(--green);
        }

        .message-icon {
            flex-shrink: 0;
            width: 20px;
            height: 20px;
            margin-top: 1px;
        }

        /* Form */
        .form-group {
            margin-bottom: 20px;
        }

        .form-label {
            display: block;
            margin-bottom: 8px;
            font-size: 0.875rem;
            font-weight: 600;
            color: var(--ink);
        }

        .form-label .optional {
            font-weight: 400;
            color: var(--muted);
            font-size: 0.8rem;
        }

        /* Phone Input - Unified Design */
        .phone-input-wrapper {
            position: relative;
            display: flex;
            align-items: stretch;
            border: 1.5px solid var(--line);
            border-radius: var(--radius);
            background: var(--surface);
            transition: all var(--transition);
            overflow: hidden;
        }

        .phone-input-wrapper:focus-within {
            border-color: var(--green);
            box-shadow: 0 0 0 3px var(--green-soft);
        }

        .phone-input-wrapper.error {
            border-color: var(--red);
            box-shadow: 0 0 0 3px var(--red-soft);
        }

        .country-selector {
            position: relative;
            display: flex;
            align-items: center;
            padding: 0 16px;
            background: var(--canvas);
            border-right: 1.5px solid var(--line);
            cursor: pointer;
            min-width: 110px;
            flex-shrink: 0;
            transition: background var(--transition);
            z-index: 10;
        }

        .country-selector:hover {
            background: var(--line);
        }

        .country-selector:focus-within {
            background: var(--green-lighter);
            border-right-color: var(--green);
        }

        .country-trigger {
            display: flex;
            align-items: center;
            gap: 10px;
            width: 100%;
            padding: 16px 0;
            background: none;
            border: none;
            cursor: pointer;
            font: inherit;
            color: var(--ink);
        }

        .country-flag {
            font-size: 1.25rem;
            line-height: 1;
        }

        .country-code {
            font-weight: 700;
            font-size: 1rem;
            letter-spacing: 0.02em;
        }

        .country-chevron {
            margin-left: 4px;
            width: 18px;
            height: 18px;
            color: var(--muted);
            flex-shrink: 0;
            transition: transform var(--transition);
        }

        .country-selector.open .country-chevron {
            transform: rotate(180deg);
        }

        .country-dropdown {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: var(--surface);
            border: 1.5px solid var(--line);
            border-top: none;
            border-radius: 0 0 var(--radius) var(--radius);
            box-shadow: var(--shadow-lg);
            max-height: 240px;
            overflow-y: auto;
            z-index: 100;
            display: none;
            animation: dropdownIn 0.15s ease;
        }

        @keyframes dropdownIn {
            from { opacity: 0; transform: translateY(-4px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .country-selector.open .country-dropdown {
            display: block;
        }

        .country-option {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            cursor: pointer;
            transition: background var(--transition);
            border-bottom: 1px solid var(--line);
        }

        .country-option:last-child { border-bottom: none; }
        .country-option:hover, .country-option.selected { background: var(--green-lighter); }
        .country-option.selected { color: var(--green); font-weight: 600; }

        .country-option-flag { font-size: 1.125rem; }
        .country-option-code { font-weight: 600; font-size: 0.9rem; min-width: 50px; }
        .country-option-name { font-size: 0.9rem; color: var(--ink-light); }

        .phone-input {
            flex: 1;
            width: 100%;
            height: 56px;
            padding: 0 16px;
            border: none;
            outline: none;
            background: transparent;
            font-size: 1.125rem;
            font-weight: 500;
            letter-spacing: 0.05em;
            color: var(--ink);
        }

        .phone-input::placeholder { color: var(--muted-light); letter-spacing: 0.1em; }
        .phone-input:disabled { color: var(--muted); cursor: not-allowed; }

        /* OTP Inputs */
        .otp-inputs {
            display: flex;
            gap: 10px;
            justify-content: center;
            margin-bottom: 8px;
        }

        .otp-input {
            width: 52px !important;
            height: 60px !important;
            text-align: center;
            font-size: 1.5rem;
            font-weight: 700;
            letter-spacing: 0.2em;
            border: 1.5px solid var(--line) !important;
            border-radius: var(--radius) !important;
            background: var(--surface) !important;
            color: var(--ink) !important;
            transition: all var(--transition);
        }

        .otp-input:focus {
            border-color: var(--green) !important;
            box-shadow: 0 0 0 3px var(--green-soft) !important;
            outline: none;
        }

        .otp-input.filled {
            border-color: var(--green) !important;
            background: var(--green-lighter) !important;
        }

        .otp-input.error {
            border-color: var(--red) !important;
            box-shadow: 0 0 0 3px var(--red-soft) !important;
        }

        /* Password Input */
        .password-wrapper {
            position: relative;
        }

        .password-input {
            width: 100%;
            height: 56px;
            padding: 0 52px 0 16px;
            border: 1.5px solid var(--line);
            border-radius: var(--radius);
            outline: none;
            background: var(--surface);
            font-size: 1rem;
            color: var(--ink);
            transition: all var(--transition);
        }

        .password-input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px var(--green-soft);
        }

        .password-input.error {
            border-color: var(--red);
            box-shadow: 0 0 0 3px var(--red-soft);
        }

        .password-toggle {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            width: 24px;
            height: 24px;
            display: grid;
            place-items: center;
            background: none;
            border: none;
            cursor: pointer;
            color: var(--muted);
            padding: 0;
            transition: color var(--transition);
        }

        .password-toggle:hover { color: var(--ink); }
        .password-toggle svg { width: 22px; height: 22px; }

        .password-strength {
            margin-top: 10px;
            display: flex;
            gap: 6px;
        }

        .strength-bar {
            flex: 1;
            height: 4px;
            border-radius: 2px;
            background: var(--line);
            transition: all var(--transition);
        }

        .strength-bar.active { background: var(--red); }
        .strength-bar.active:nth-child(2) { background: var(--orange); }
        .strength-bar.active:nth-child(3) { background: var(--orange); }
        .strength-bar.active:nth-child(4) { background: var(--green); }

        .strength-text {
            font-size: 0.75rem;
            color: var(--muted);
            margin-top: 6px;
            display: block;
        }

        /* Buttons */
        .btn {
            width: 100%;
            height: 56px;
            border: none;
            border-radius: var(--radius);
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            transition: all var(--transition);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            position: relative;
            overflow: hidden;
        }

        .btn:focus-visible { outline: 2px solid var(--green); outline-offset: 2px; }

        .btn-primary {
            background: var(--green);
            color: white;
            box-shadow: 0 4px 14px rgba(22, 101, 52, 0.3);
        }

        .btn-primary:hover:not(:disabled) {
            background: var(--green-light);
            box-shadow: 0 6px 20px rgba(22, 101, 52, 0.4);
            transform: translateY(-1px);
        }

        .btn-primary:active:not(:disabled) { transform: translateY(0); }
        .btn-primary:disabled { opacity: 0.55; cursor: not-allowed; transform: none; box-shadow: none; }

        .btn-secondary {
            background: var(--canvas);
            color: var(--ink);
            border: 1.5px solid var(--line);
        }

        .btn-secondary:hover:not(:disabled) {
            background: var(--line);
            border-color: var(--line-dark);
        }

        .btn-ghost {
            background: transparent;
            color: var(--green);
            border: 1.5px solid transparent;
        }

        .btn-ghost:hover:not(:disabled) {
            background: var(--green-lighter);
            border-color: var(--green-soft);
        }

        .btn-loader {
            display: none;
            width: 22px;
            height: 22px;
            border: 2.5px solid transparent;
            border-top-color: currentColor;
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
        }

        .btn.loading .btn-text { opacity: 0; }
        .btn.loading .btn-loader { display: block; }

        @keyframes spin { to { transform: rotate(360deg); } }

        /* Divider */
        .divider {
            display: flex;
            align-items: center;
            gap: 14px;
            margin: 24px 0;
            color: var(--muted);
            font-size: 0.8rem;
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .divider::before, .divider::after {
            content: "";
            flex: 1;
            height: 1px;
            background: var(--line);
        }

        /* Resend Timer */
        .resend-area {
            text-align: center;
            margin-top: 20px;
            padding-top: 20px;
            border-top: 1px solid var(--line);
        }

        .resend-text {
            color: var(--muted);
            font-size: 0.9rem;
            margin-bottom: 10px;
        }

        .resend-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border-radius: var(--radius);
            font-size: 0.9rem;
            font-weight: 600;
            color: var(--green);
            background: var(--green-lighter);
            border: 1px solid var(--green-soft);
            transition: all var(--transition);
        }

        .resend-link:hover:not(.disabled) {
            background: var(--green-soft);
            text-decoration: none;
        }

        .resend-link.disabled {
            color: var(--muted-light);
            background: var(--canvas);
            border-color: var(--line);
            cursor: not-allowed;
            pointer-events: none;
        }

        .resend-timer {
            font-variant-numeric: tabular-nums;
            font-weight: 700;
        }

        /* Back Link */
        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 24px;
            color: var(--muted);
            font-size: 0.9rem;
            font-weight: 500;
            padding: 8px 0;
            border-radius: var(--radius);
            transition: all var(--transition);
        }

        .back-link:hover {
            color: var(--ink);
            background: var(--canvas);
            text-decoration: none;
        }

        .back-link svg { width: 20px; height: 20px; flex-shrink: 0; }

        /* Footer */
        .auth-footer {
            margin-top: 32px;
            padding-top: 24px;
            border-top: 1px solid var(--line);
            text-align: center;
            color: var(--muted);
            font-size: 0.85rem;
            line-height: 1.7;
        }

        .auth-footer a { font-weight: 600; }

        .auth-footer-links {
            display: flex;
            justify-content: center;
            gap: 16px;
            margin-top: 12px;
            flex-wrap: wrap;
        }

        /* Info Box */
        .info-box {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 14px 16px;
            background: var(--green-lighter);
            border: 1px solid var(--green-soft);
            border-radius: var(--radius);
            margin-bottom: 24px;
            font-size: 0.85rem;
            color: var(--green);
        }

        .info-box svg { flex-shrink: 0; margin-top: 1px; }

        /* Skip Link */
        .skip-link {
            text-align: center;
            margin-top: 16px;
        }

        .skip-link a {
            font-size: 0.9rem;
            color: var(--muted);
            font-weight: 500;
        }

        .skip-link a:hover { color: var(--green); }

        /* Responsive */
        @media (max-width: 480px) {
            .auth-container { border-radius: 0; min-height: 100vh; max-width: 100%; }
            .auth-header { padding: 32px 24px 20px; }
            .auth-body { padding: 24px 20px; }
            .auth-logo { width: 56px; height: 56px; border-radius: 16px; }
            .auth-header h1 { font-size: 1.625rem; }
            .otp-input { width: 46px !important; height: 54px !important; font-size: 1.25rem; }
            .country-selector { min-width: 95px; padding: 0 12px; }
            .country-code { font-size: 0.9rem; }
        }

        @media (max-width: 360px) {
            .otp-input { width: 42px !important; height: 50px !important; font-size: 1.125rem; }
            .country-dropdown { left: -8px; right: -8px; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=6">
    <script src="/cust/theme.js?v=5" defer></script>
</head>
<body class="<?= $isPasswordModal ? 'modal-mode' : '' ?>">
    <div class="auth-container" role="<?= $isPasswordModal ? 'dialog' : 'main' ?>" <?= $isPasswordModal ? 'aria-modal="true" aria-labelledby="authTitle"' : '' ?>>
        <!-- Header -->
        <header class="auth-header">
            <div class="auth-logo" aria-hidden="true">
                <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 10.5 12 3l9 7.5"></path>
                    <path d="M5 9v12h14V9M9 21v-7h6v7"></path>
                </svg>
            </div>
            <h1 id="authTitle"><?= $step === 'password_login' ? 'Welcome back' : ($step === 'password_reset_request' ? 'Reset password' : ($step === 'password_reset' ? 'Set a new password' : 'BuddyDukaan')) ?></h1>
            <p><?= $step === 'phone' ? 'Sign in to continue shopping' : ($step === 'otp_captcha' ? 'Complete verification to receive an OTP' : ($step === 'otp' ? 'Verify your number' : ($step === 'password_login' ? 'Enter your password to continue' : ($step === 'password_reset_request' ? 'Verify your mobile number to reset your password' : ($step === 'password_reset' ? 'Choose a new password for your account' : 'Set up your account')))) ) ?></p>
        </header>

        <!-- Body -->
        <div class="auth-body">
            <!-- Step Indicator -->
            <?php if (!$isPasswordModal): ?>
                <div class="step-indicator" aria-label="Sign in progress">
                    <div class="step-dot <?= $step === 'phone' ? 'active' : ($step !== 'phone' ? 'completed' : '') ?>" data-step="1" aria-label="Step 1: Phone"></div>
                    <div class="step-dot <?= in_array($step, ['otp_captcha', 'otp'], true) ? 'active' : ($step === 'password_setup' || $step === 'done' ? 'completed' : '') ?>" data-step="2" aria-label="Step 2: OTP"></div>
                    <div class="step-dot <?= $step === 'password_setup' ? 'active' : '' ?>" data-step="3" aria-label="Step 3: Password"></div>
                </div>
            <?php endif; ?>

            <!-- Messages -->
            <?php if (!empty($errors)): ?>
                <div class="message message-error" role="alert">
                    <svg class="message-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                    <div><?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($success && empty($errors)): ?>
                <div class="message message-success" role="status">
                    <svg class="message-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    <div><?= htmlspecialchars(is_string($success) ? $success : 'Success!') ?></div>
                </div>
            <?php endif; ?>

            <!-- Step 1: Phone Number -->
            <?php if ($step === 'phone'): ?>
                <form method="POST" id="phoneForm" novalidate>
                    <input type="hidden" name="action" value="send_otp">
                    
                    <div class="form-group">
                        <label class="form-label" for="phone">Mobile Number</label>
                        
                        <div class="phone-input-wrapper" id="phoneWrapper">
                            <!-- Country Selector -->
                            <div class="country-selector" id="countrySelector" role="combobox" aria-expanded="false" aria-haspopup="listbox" aria-label="Select country code">
                                <button type="button" class="country-trigger" id="countryTrigger" aria-label="Open country selector">
                                    <span class="country-flag" id="selectedFlag" aria-hidden="true"><?= $countryCodes[$countryCode]['flag'] ?></span>
                                    <span class="country-code" id="selectedCode"><?= $countryCode ?></span>
                                    <svg class="country-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
                                </button>
                                <div class="country-dropdown" id="countryDropdown" role="listbox" aria-label="Country codes">
                                    <?php foreach ($countryCodes as $code => $info): ?>
                                        <button type="button" class="country-option <?= $code === $countryCode ? 'selected' : '' ?>" 
                                                data-code="<?= $code ?>" 
                                                data-flag="<?= $info['flag'] ?>"
                                                data-pattern="<?= $info['pattern'] ?>"
                                                data-length="<?= $info['length'] ?>"
                                                role="option"
                                                aria-selected="<?= $code === $countryCode ? 'true' : 'false' ?>">
                                            <span class="country-option-flag" aria-hidden="true"><?= $info['flag'] ?></span>
                                            <span class="country-option-code"><?= $code ?></span>
                                            <span class="country-option-name"><?= $info['name'] ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                                <input type="hidden" name="country_code" id="countryCodeInput" value="<?= $countryCode ?>">
                            </div>
                            
                            <!-- Phone Input -->
                            <input 
                                type="tel" 
                                name="phone" 
                                id="phone" 
                                class="phone-input"
                                placeholder="9876543210"
                                value="<?= htmlspecialchars($formData['phone'] ?? '') ?>"
                                maxlength="10"
                                pattern="[6-9]\d{9}"
                                inputmode="numeric"
                                autocomplete="tel"
                                required
                                aria-label="10-digit mobile number"
                                aria-describedby="phoneHelp phoneValidationError"
                            >
                        </div>
                        <p id="phoneHelp" style="margin-top: 6px; font-size: 0.8rem; color: var(--muted);">Enter your password if one is set up, or verify your number by OTP to set one.</p>
                        <p id="phoneValidationError" style="margin-top: 6px; font-size: 0.85rem; color: var(--red);" role="alert" hidden>Please enter a valid 10-digit Indian mobile number.</p>
                    </div>

                                            <button type="submit" class="btn btn-primary" id="sendOtpBtn">
                        <span class="btn-text">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 6v6l4 2"></path></svg>
                            Continue
                        </span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

            <?php elseif ($step === 'otp_captcha'): ?>
                <a href="#" class="back-link" onclick="goBackToPhone(); return false;" aria-label="Back to phone number">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    Change number
                </a>
                <div class="info-box" role="status">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
                    <div>Complete this check to receive a one-time code and set your password.</div>
                </div>
                <form method="POST" id="otpCaptchaForm" novalidate>
                    <input type="hidden" name="action" value="send_otp_after_captcha">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="recaptcha_token" id="recaptchaToken">
                    <div class="form-group">
                        <div class="g-recaptcha" data-sitekey="<?= htmlspecialchars($recaptchaSiteKey) ?>" data-callback="onRecaptchaSuccess" data-expired-callback="onRecaptchaExpired" data-error-callback="onRecaptchaError"></div>
                        <p id="recaptchaError" style="margin-top: 6px; font-size: 0.85rem; color: var(--red);" role="alert" hidden>Please complete the reCAPTCHA verification.</p>
                    </div>
                    <button type="submit" class="btn btn-primary" id="sendOtpBtn">
                        <span class="btn-text">Send OTP</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

            <!-- Step 2: OTP Verification -->
            <?php elseif ($step === 'otp'): ?>
                <a href="#" class="back-link" onclick="goBackToPhone(); return false;" aria-label="Back to phone number">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    Change number
                </a>

                <div class="info-box" role="status">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
                    <div>
                        <?= $otpMode === 'widget' ? 'Enter the OTP sent to' : "We've sent a 6-digit OTP to" ?>
                        <strong><?= htmlspecialchars($countryCode . ' ' . substr(preg_replace('/\D/', '', $_SESSION['customer_phone'] ?? ''), strlen(ltrim($countryCode, '+')), 5) . '****') ?></strong>
                    </div>
                </div>
                <?php if ($otpMode === 'widget'): ?>
                    <div class="message message-error" id="widgetClientError" role="alert" hidden></div>
                <?php endif; ?>

                <form method="POST" id="otpForm" novalidate>
                    <input type="hidden" name="action" value="<?= $otpMode === 'widget' ? 'verify_widget_token' : 'verify_otp' ?>">
                    <?php if ($otpMode === 'widget'): ?>
                        <input type="hidden" name="access_token" id="widgetAccessToken">
                    <?php endif; ?>
                    
                    <div class="form-group">
                        <label class="form-label">Enter OTP</label>
                        <div class="otp-inputs" id="otpInputs" role="group" aria-label="6-digit OTP">
                            <input type="text" class="otp-input" name="otp_1" maxlength="1" pattern="\d" inputmode="numeric" autocomplete="one-time-code" required aria-label="OTP digit 1" data-index="0">
                            <input type="text" class="otp-input" name="otp_2" maxlength="1" pattern="\d" inputmode="numeric" autocomplete="one-time-code" required aria-label="OTP digit 2" data-index="1">
                            <input type="text" class="otp-input" name="otp_3" maxlength="1" pattern="\d" inputmode="numeric" autocomplete="one-time-code" required aria-label="OTP digit 3" data-index="2">
                            <input type="text" class="otp-input" name="otp_4" maxlength="1" pattern="\d" inputmode="numeric" autocomplete="one-time-code" required aria-label="OTP digit 4" data-index="3">
                            <input type="text" class="otp-input" name="otp_5" maxlength="1" pattern="\d" inputmode="numeric" autocomplete="one-time-code" required aria-label="OTP digit 5" data-index="4">
                            <input type="text" class="otp-input" name="otp_6" maxlength="1" pattern="\d" inputmode="numeric" autocomplete="one-time-code" required aria-label="OTP digit 6" data-index="5">
                        </div>
                        <input type="hidden" name="otp" id="otpHidden">
                    </div>

                    <button type="submit" class="btn btn-primary" id="verifyOtpBtn">
                        <span class="btn-text">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"></polyline></svg>
                            Verify OTP
                        </span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

                <div class="resend-area">
                    <p class="resend-text">Didn't receive the code?</p>
                    <a href="#" class="resend-link <?= $sendWidgetOtpOnLoad ? 'disabled' : '' ?>" id="resendLink" onclick="resendOtp(event); return false;" aria-disabled="<?= $sendWidgetOtpOnLoad ? 'true' : 'false' ?>">
                        Resend OTP
                    </a>
                </div>

            <!-- Step 3: Password Setup (First time) -->
            <?php elseif ($step === 'password_setup'): ?>
                <a href="#" class="back-link" onclick="goBackToPhone(); return false;" aria-label="Start sign-in again">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    Start over
                </a>

                <div class="info-box" role="status">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
                    <div>Welcome! Set up a password for faster sign-in next time.</div>
                </div>

                <form method="POST" id="passwordForm" novalidate>
                    <input type="hidden" name="action" value="setup_password">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    
                    <div class="form-group">
                        <label class="form-label" for="password">Create Password</label>
                        <div class="password-wrapper">
                            <input 
                                type="password" 
                                name="password" 
                                id="password" 
                                class="password-input"
                                placeholder="At least 8 characters"
                                minlength="8"
                                required
                                autocomplete="new-password"
                                aria-describedby="passwordHelp"
                            >
                            <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password" aria-pressed="false">
                                <svg class="icon-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                        <div class="password-strength" id="passwordStrength" aria-live="polite">
                            <div class="strength-bar" data-level="1"></div>
                            <div class="strength-bar" data-level="2"></div>
                            <div class="strength-bar" data-level="3"></div>
                            <div class="strength-bar" data-level="4"></div>
                        </div>
                        <span class="strength-text" id="passwordStrengthText">At least 8 characters</span>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="confirm_password">Confirm Password</label>
                        <div class="password-wrapper">
                            <input 
                                type="password" 
                                name="confirm_password" 
                                id="confirm_password" 
                                class="password-input"
                                placeholder="Confirm your password"
                                minlength="8"
                                required
                                autocomplete="new-password"
                            >
                            <button type="button" class="password-toggle" id="toggleConfirmPassword" aria-label="Show password" aria-pressed="false">
                                <svg class="icon-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary" id="setupPasswordBtn" disabled>
                        <span class="btn-text">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                            Set Password & Continue
                        </span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

            <?php elseif ($step === 'password_login'): ?>
                <a href="#" class="back-link" onclick="goBackToPhone(); return false;" aria-label="Start sign-in again">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    Start over
                </a>

                <div class="info-box" role="status">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
                    <div>Enter the password for this account to sign in. Forgot it? Verify your mobile number by OTP to reset it.</div>
                </div>

                <form method="POST" id="passwordLoginForm" novalidate>
                    <input type="hidden" name="action" value="login_password">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <div class="form-group">
                        <label class="form-label" for="password">Password</label>
                        <div class="password-wrapper">
                            <input type="password" name="password" id="password" class="password-input" placeholder="Enter your password" required autocomplete="current-password">
                            <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password" aria-pressed="false">
                                <svg class="icon-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <span class="btn-text">Sign in</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

                <div class="skip-link">
                    <form method="POST" id="showResetForm">
                        <input type="hidden" name="action" value="show_password_reset">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <button type="submit" class="btn btn-ghost">Forgot password?</button>
                    </form>
                </div>

            <?php elseif ($step === 'password_reset_request'): ?>
                <a href="#" class="back-link" onclick="goBackToPasswordLogin(); return false;" aria-label="Back to sign in">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    Back to sign in
                </a>
                <div class="info-box" role="status">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
                    <div>We’ll send a one-time code to the mobile number on your account.</div>
                </div>
                <form method="POST" id="forgotPasswordForm" novalidate>
                    <input type="hidden" name="action" value="start_password_reset">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <?php if ($recaptchaSiteKey && $recaptchaSecretKey): ?>
                        <div class="form-group">
                            <div class="g-recaptcha" data-sitekey="<?= htmlspecialchars($recaptchaSiteKey) ?>" data-callback="onRecaptchaSuccess" data-expired-callback="onRecaptchaExpired" data-error-callback="onRecaptchaError"></div>
                            <input type="hidden" name="recaptcha_token" id="recaptchaToken">
                            <p id="recaptchaError" style="margin-top: 6px; font-size: 0.85rem; color: var(--red);" role="alert" hidden>Please complete the reCAPTCHA verification.</p>
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary" id="sendOtpBtn">
                        <span class="btn-text">Send verification code</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

            <?php elseif ($step === 'password_reset'): ?>
                <a href="#" class="back-link" onclick="goBackToPasswordLogin(); return false;" aria-label="Back to sign in">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    Back to sign in
                </a>

                <div class="info-box" role="status">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
                    <div>Mobile number verified. Create a new password to continue.</div>
                </div>

                <form method="POST" id="passwordForm" novalidate>
                    <input type="hidden" name="action" value="reset_password">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <div class="form-group">
                        <label class="form-label" for="password">New Password</label>
                        <div class="password-wrapper">
                            <input type="password" name="password" id="password" class="password-input" placeholder="At least 8 characters" minlength="8" required autocomplete="new-password">
                            <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password" aria-pressed="false">
                                <svg class="icon-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                        <div class="password-strength" id="passwordStrength" aria-live="polite">
                            <div class="strength-bar" data-level="1"></div>
                            <div class="strength-bar" data-level="2"></div>
                            <div class="strength-bar" data-level="3"></div>
                            <div class="strength-bar" data-level="4"></div>
                        </div>
                        <span class="strength-text" id="passwordStrengthText">At least 8 characters</span>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="confirm_password">Confirm New Password</label>
                        <div class="password-wrapper">
                            <input type="password" name="confirm_password" id="confirm_password" class="password-input" placeholder="Confirm your new password" minlength="8" required autocomplete="new-password">
                            <button type="button" class="password-toggle" id="toggleConfirmPassword" aria-label="Show password" aria-pressed="false">
                                <svg class="icon-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary" id="setupPasswordBtn" disabled>
                        <span class="btn-text">Reset Password & Continue</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

            <?php endif; ?>

            <!-- Footer -->
            <footer class="auth-footer">
                <p>By continuing, you agree to our <a href="#">Terms of Service</a> and <a href="#">Privacy Policy</a></p>
                <div class="auth-footer-links">
                    <a href="/dukaan/signup.php">List your store</a>
                    <span style="color: var(--line-dark);">·</span>
                    <a href="/dukaan.html">Learn more</a>
                </div>
            </footer>
        </div>
    </div>

    <script>
        const otpMode = <?= json_encode($otpMode) ?>;
        const msg91Widget = <?= json_encode($widgetConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const msg91Identifier = <?= json_encode($widgetIdentifier) ?>;
    <?php if ($isPasswordModal): ?>
    document.getElementById('password')?.focus();
    <?php endif; ?>
        let msg91Ready;
        let msg91RequestId = '';
        let widgetVerificationPending = false;
        let widgetSendStarted = false;

        function getWidgetErrorMessage(error, depth = 0) {
            if (typeof error === 'string') return error;
            if (!error || typeof error !== 'object' || depth > 3) return '';

            for (const key of ['message', 'error', 'description', 'code', 'type', 'data']) {
                const message = getWidgetErrorMessage(error[key], depth + 1);
                if (message) return message;
            }
            return '';
        }

        function showWidgetError(error) {
            const element = document.getElementById('widgetClientError');
            if (!element) return;
            const detail = getWidgetErrorMessage(error);
            const lowerDetail = detail.toLowerCase();
            const localHost = ['localhost', '127.0.0.1', '::1'].includes(location.hostname);
            let message = detail || 'MSG91 phone verification failed. Please try again.';

            if (lowerDetail.replace(/[\s_-]/g, '').includes('ipblocked')) {
                message = "MSG91 blocked this request's public IP. Add the public IP of this device/network to the MSG91 widget token IP allowlist (OTP > Tokens > IPs), then retry. Do not allowlist 127.0.0.1.";
            } else if (localHost && (lowerDetail.includes('captcha') || lowerDetail.includes('network-error'))) {
                message = 'MSG91 hCaptcha cannot verify requests from localhost. Test on a public HTTPS hostname allowed in your MSG91 widget settings, or disable CAPTCHA validation only for local development.';
            } else if (lowerDetail.includes('captcha') || lowerDetail.includes('network-error')) {
                message = 'MSG91 hCaptcha failed. Check browser network access and the CAPTCHA settings for your MSG91 widget.';
            }

            element.textContent = message;
            element.hidden = false;
        }

        function loadMsg91Script(source) {
            return new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = source;
                script.async = true;
                script.onload = resolve;
                script.onerror = () => reject(new Error('Could not load the MSG91 OTP service.'));
                document.head.appendChild(script);
            });
        }

        function initializeMsg91Widget() {
            if (msg91Ready) return msg91Ready;
            msg91Ready = (async () => {
                try {
                    await loadMsg91Script('https://verify.msg91.com/otp-provider.js');
                } catch (error) {
                    await loadMsg91Script('https://verify.phone91.com/otp-provider.js');
                }

                if (typeof window.initSendOTP !== 'function') {
                    throw new Error('MSG91 OTP widget did not initialize. Check the widget ID and token.');
                }

                window.initSendOTP({
                    widgetId: msg91Widget.widget_id,
                    tokenAuth: msg91Widget.token_auth,
                    exposeMethods: true,
                    success: () => {},
                    failure: showWidgetError
                });

                const deadline = Date.now() + 8000;
                while (
                    typeof window.sendOtp !== 'function' ||
                    typeof window.verifyOtp !== 'function' ||
                    typeof window.retryOtp !== 'function'
                ) {
                    if (Date.now() >= deadline) {
                        throw new Error('MSG91 OTP methods are unavailable. Check your widget configuration.');
                    }
                    await new Promise(resolve => setTimeout(resolve, 50));
                }
            })().catch(error => {
                msg91Ready = null;
                throw error;
            });
            return msg91Ready;
        }

        function callMsg91(invoke, label) {
            return new Promise((resolve, reject) => {
                let settled = false;
                const timer = setTimeout(() => finish(false, new Error('MSG91 ' + label + ' timed out.')), 25000);
                const finish = (ok, value) => {
                    if (settled) return;
                    settled = true;
                    clearTimeout(timer);
                    ok ? resolve(value) : reject(value);
                };
                try {
                    const result = invoke(value => finish(true, value), error => finish(false, error));
                    if (result && typeof result.then === 'function') {
                        result.then(value => finish(true, value)).catch(error => finish(false, error));
                    }
                } catch (error) {
                    finish(false, error);
                }
            });
        }

        function findWidgetRequestId(data) {
            if (!data || typeof data !== 'object') return '';
            for (const key of ['reqId', 'req_id', 'requestId', 'request_id']) {
                if (typeof data[key] === 'string' && data[key].length > 8) return data[key];
            }
            return findWidgetRequestId(data.data);
        }

        function findWidgetAccessToken(data) {
            if (typeof data === 'string' && data.length >= 20 && !/\s/.test(data)) return data;
            if (!data || typeof data !== 'object') return '';
            for (const key of ['access-token', 'accessToken', 'access_token', 'token', 'message']) {
                if (typeof data[key] === 'string' && data[key].length >= 20 && !/\s/.test(data[key])) return data[key];
            }
            return findWidgetAccessToken(data.data);
        }

        async function sendWidgetOtp() {
            if (widgetSendStarted) return;
            widgetSendStarted = true;

            try {
                await initializeMsg91Widget();
                const result = await callMsg91(
                    (success, failure) => window.sendOtp(msg91Identifier, success, failure),
                    'OTP request'
                );
                msg91RequestId = findWidgetRequestId(result);
                startResendTimer();
            } catch (error) {
                widgetSendStarted = false;
                showWidgetError(error);
                enableResendLink();
            }
        }

        // ===== Country Selector =====
        const countrySelector = document.getElementById('countrySelector');
        const countryTrigger = document.getElementById('countryTrigger');
        const countryDropdown = document.getElementById('countryDropdown');
        const countryOptions = document.querySelectorAll('.country-option');
        const selectedFlag = document.getElementById('selectedFlag');
        const selectedCode = document.getElementById('selectedCode');
        const countryCodeInput = document.getElementById('countryCodeInput');
        const phoneInput = document.getElementById('phone');
        const phoneWrapper = document.getElementById('phoneWrapper');
        const phoneValidationError = document.getElementById('phoneValidationError');

        let selectedCountry = {
            code: <?= json_encode($countryCode, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
            flag: <?= json_encode($countryCodes[$countryCode]['flag'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
            pattern: <?= json_encode($countryCodes[$countryCode]['pattern'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
            length: <?= $countryCodes[$countryCode]['length'] ?>
        };

        function updateCountrySelection(option) {
            const code = option.dataset.code;
            const flag = option.dataset.flag;
            const pattern = option.dataset.pattern;
            const length = parseInt(option.dataset.length);

            selectedCountry = { code, flag, pattern, length };
            
            selectedFlag.textContent = flag;
            selectedCode.textContent = code;
            countryCodeInput.value = code;
            
            // Update active state
            countryOptions.forEach(opt => opt.classList.toggle('selected', opt.dataset.code === code));
            
            // Close dropdown
            countrySelector.classList.remove('open');
            countryTrigger.setAttribute('aria-expanded', 'false');
            
            // Update phone input
            if (phoneInput) {
                phoneInput.maxLength = length;
                phoneInput.pattern = pattern;
                phoneInput.placeholder = '0'.repeat(length);
                phoneInput.value = '';
                phoneInput.removeAttribute('aria-invalid');
                phoneValidationError.hidden = true;
            }
        }

        // Toggle dropdown
        countryTrigger?.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = countrySelector.classList.toggle('open');
            countryTrigger.setAttribute('aria-expanded', isOpen);
        });

        // Select option
        countryOptions.forEach(option => {
            option.addEventListener('click', () => updateCountrySelection(option));
            option.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    updateCountrySelection(option);
                }
            });
        });

        // Close on outside click
        document.addEventListener('click', (e) => {
            if (countrySelector && !countrySelector.contains(e.target)) {
                countrySelector.classList.remove('open');
                countryTrigger?.setAttribute('aria-expanded', 'false');
            }
        });

        // Keyboard navigation
        countryTrigger?.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                countrySelector.classList.add('open');
                countryTrigger.setAttribute('aria-expanded', 'true');
                countryDropdown.querySelector('.country-option')?.focus();
            } else if (e.key === 'Escape') {
                countrySelector.classList.remove('open');
                countryTrigger.setAttribute('aria-expanded', 'false');
            }
        });

        // ===== Phone Input Formatting =====
        if (phoneInput) {
            phoneInput.addEventListener('input', function(e) {
                this.value = this.value.replace(/\D/g, '').slice(0, selectedCountry.length);
                phoneWrapper.classList.remove('error');
                this.removeAttribute('aria-invalid');
                if (phoneValidationError) phoneValidationError.hidden = true;
            });

            phoneInput.addEventListener('paste', function(e) {
                e.preventDefault();
                const paste = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, selectedCountry.length);
                this.value = paste;
            });
        }

        // ===== OTP Input Handling =====
        const otpInputs = document.querySelectorAll('.otp-input');
        const otpHidden = document.getElementById('otpHidden');
        const otpForm = document.getElementById('otpForm');
        const verifyOtpBtn = document.getElementById('verifyOtpBtn');

        async function verifyWidgetOtp(otp) {
            if (widgetVerificationPending) return;
            widgetVerificationPending = true;
            if (verifyOtpBtn) verifyOtpBtn.disabled = true;

            try {
                await initializeMsg91Widget();
                const result = await callMsg91(
                    (success, failure) => window.verifyOtp(otp, success, failure, msg91RequestId || undefined),
                    'OTP verification'
                );
                const accessToken = findWidgetAccessToken(result);
                if (!accessToken) {
                    throw new Error('MSG91 did not return a verification token. Please try again.');
                }
                document.getElementById('widgetAccessToken').value = accessToken;
                otpForm.submit();
            } catch (error) {
                widgetVerificationPending = false;
                if (verifyOtpBtn) verifyOtpBtn.disabled = false;
                showWidgetError(error);
            }
        }

        if (otpForm && otpMode === 'widget') {
            otpForm.addEventListener('submit', event => {
                event.preventDefault();
                const otp = Array.from(otpInputs).map(input => input.value).join('');
                if (/^\d{6}$/.test(otp)) verifyWidgetOtp(otp);
            });
        }

        otpInputs.forEach((input, index) => {
            input.addEventListener('input', function(e) {
                this.value = this.value.replace(/\D/g, '');
                this.classList.toggle('filled', !!this.value);
                this.classList.remove('error');
                
                if (this.value && index < otpInputs.length - 1) {
                    otpInputs[index + 1].focus();
                }
                updateHiddenOtp();
                checkOtpComplete();
            });

            input.addEventListener('keydown', function(e) {
                if (e.key === 'Backspace' && !this.value && index > 0) {
                    otpInputs[index - 1].focus();
                }
            });

            input.addEventListener('paste', function(e) {
                e.preventDefault();
                const paste = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, 6);
                paste.split('').forEach((digit, i) => {
                    if (otpInputs[i]) otpInputs[i].value = digit;
                });
                otpInputs.forEach((inp, i) => inp.classList.toggle('filled', !!inp.value));
                updateHiddenOtp();
                const lastFilled = paste.length > 0 ? Math.min(paste.length - 1, otpInputs.length - 1) : 0;
                otpInputs[lastFilled].focus();
                checkOtpComplete();
            });
        });

        function updateHiddenOtp() {
            if (otpHidden) {
                otpHidden.value = Array.from(otpInputs).map(i => i.value).join('');
            }
        }

        function checkOtpComplete() {
            const otp = Array.from(otpInputs).map(i => i.value).join('');
            if (otp.length === 6 && otpForm && verifyOtpBtn) {
                if (otpMode === 'widget') {
                    verifyWidgetOtp(otp);
                } else {
                    setTimeout(() => otpForm.submit(), 100);
                }
            }
        }

        // Focus first OTP input
        <?php if ($step === 'otp'): ?>
        setTimeout(() => otpInputs[0]?.focus(), 100);
        <?php endif; ?>

        // ===== Resend OTP Timer =====
        let resendCountdown = 30;
        let resendTimerInterval = null;
        const resendLink = document.getElementById('resendLink');

        function startResendTimer() {
            resendCountdown = 30;
            if (resendTimerInterval) clearInterval(resendTimerInterval);
            resendLink?.classList.add('disabled');
            resendLink?.setAttribute('aria-disabled', 'true');
            if (resendLink) resendLink.textContent = `Resend in ${resendCountdown}s`;
            
            resendTimerInterval = setInterval(() => {
                resendCountdown--;
                if (resendLink) resendLink.textContent = `Resend in ${resendCountdown}s`;
                if (resendCountdown <= 0) {
                    clearInterval(resendTimerInterval);
                    resendLink?.classList.remove('disabled');
                    resendLink?.setAttribute('aria-disabled', 'false');
                    if (resendLink) resendLink.textContent = 'Resend OTP';
                }
            }, 1000);
        }

        function enableResendLink() {
            resendLink?.classList.remove('disabled');
            resendLink?.setAttribute('aria-disabled', 'false');
            if (resendLink) resendLink.textContent = 'Resend OTP';
        }

        async function resendOtp(e) {
            e.preventDefault();
            if (resendLink?.classList.contains('disabled')) return;

            if (otpMode === 'widget') {
                try {
                    await initializeMsg91Widget();
                    const result = await callMsg91(
                        (success, failure) => msg91RequestId
                            ? window.retryOtp(null, success, failure, msg91RequestId)
                            : window.sendOtp(msg91Identifier, success, failure),
                        'OTP resend'
                    );
                    msg91RequestId = findWidgetRequestId(result) || msg91RequestId;
                    startResendTimer();
                } catch (error) {
                    showWidgetError(error);
                    enableResendLink();
                }
                return;
            }
            
            const form = document.createElement('form');
            form.method = 'POST';
            form.innerHTML = '<input type="hidden" name="action" value="resend_otp">';
            document.body.appendChild(form);
            form.submit();
        }

        <?php if ($step === 'otp'): ?>
        if (otpMode !== 'widget') startResendTimer();
        <?php endif; ?>

        // ===== Password Toggle =====
        function setupPasswordToggle(toggleId, inputId) {
            const toggle = document.getElementById(toggleId);
            const input = document.getElementById(inputId);
            if (!toggle || !input) return;

            toggle.addEventListener('click', () => {
                const isPassword = input.type === 'password';
                input.type = isPassword ? 'text' : 'password';
                toggle.setAttribute('aria-pressed', isPassword);
                toggle.querySelector('.icon-eye')?.style.setProperty('display', isPassword ? 'none' : 'block');
                toggle.querySelector('.icon-eye-off')?.style.setProperty('display', isPassword ? 'block' : 'none');
            });
        }

        setupPasswordToggle('togglePassword', 'password');
        setupPasswordToggle('toggleConfirmPassword', 'confirm_password');

        // ===== Password Strength =====
        const passwordInput = document.getElementById('password');
        const confirmInput = document.getElementById('confirm_password');
        const setupBtn = document.getElementById('setupPasswordBtn');
        const strengthBars = document.querySelectorAll('.strength-bar');
        const strengthText = document.getElementById('passwordStrengthText');

        function calculateStrength(password) {
            let score = 0;
            if (password.length >= 8) score++;
            if (password.length >= 12) score++;
            if (/[A-Z]/.test(password)) score++;
            if (/[a-z]/.test(password)) score++;
            if (/[0-9]/.test(password)) score++;
            if (/[^A-Za-z0-9]/.test(password)) score++;
            return Math.min(4, Math.floor(score / 1.5));
        }

        function updateStrengthUI(strength) {
            const labels = ['Very weak', 'Weak', 'Fair', 'Strong', 'Very strong'];
            const colors = ['var(--red)', 'var(--orange)', 'var(--orange)', 'var(--green)', 'var(--green)'];
            
            strengthBars.forEach((bar, i) => {
                bar.classList.toggle('active', i < strength);
                if (i < strength) bar.style.background = colors[strength - 1];
            });
            
            if (strengthText) strengthText.textContent = labels[strength] || 'At least 8 characters';
        }

        if (passwordInput) {
            passwordInput.addEventListener('input', function() {
                const strength = calculateStrength(this.value);
                updateStrengthUI(strength);
                checkPasswordsMatch();
            });
        }

        function checkPasswordsMatch() {
            const match = passwordInput?.value === confirmInput?.value && passwordInput?.value.length >= 8;
            if (setupBtn) setupBtn.disabled = !match;
            
            if (confirmInput && confirmInput.value) {
                confirmInput.classList.toggle('error', passwordInput?.value !== confirmInput.value);
                confirmInput.classList.toggle('filled', passwordInput?.value === confirmInput.value);
            }
        }

        if (confirmInput) {
            confirmInput.addEventListener('input', checkPasswordsMatch);
        }

        // ===== Form Loading States =====
        const forms = document.querySelectorAll('form');
        forms.forEach(form => {
            form.addEventListener('submit', function() {
                if ((this === otpForm && otpMode === 'widget')
                    || this === phoneForm
                    || (this.id === 'forgotPasswordForm' && this.querySelector('.g-recaptcha'))
                    || this.id === 'otpCaptchaForm') return;
                const btn = this.querySelector('.btn');
                if (btn) {
                    btn.classList.add('loading');
                    btn.disabled = true;
                }
            });
        });

        // ===== Navigation =====
        function goBackToPhone() {
            const form = document.createElement('form');
            form.method = 'POST';
            form.innerHTML = '<input type="hidden" name="action" value="switch_to_otp">';
            document.body.appendChild(form);
            form.submit();
        }

        function goBackToOtp() {
            const form = document.createElement('form');
            form.method = 'POST';
            form.innerHTML = '<input type="hidden" name="action" value="back_to_otp">';
            document.body.appendChild(form);
            form.submit();
        }

        function goBackToPasswordLogin() {
            const form = document.createElement('form');
            form.method = 'POST';
            form.innerHTML = '<input type="hidden" name="action" value="back_to_password_login">';
            document.body.appendChild(form);
            form.submit();
        }

        // ===== Phone Form Validation =====
        const phoneForm = document.getElementById('phoneForm');
        const sendOtpBtn = document.getElementById('sendOtpBtn');

        if (phoneForm && phoneInput) {
            phoneForm.addEventListener('submit', function(e) {
                const phone = phoneInput.value.replace(/\D/g, '');
                const isValid = new RegExp('^' + selectedCountry.pattern + '$').test(phone);
                
                if (!isValid) {
                    e.preventDefault();
                    phoneWrapper.classList.add('error');
                    phoneInput.setAttribute('aria-invalid', 'true');
                    if (phoneValidationError) phoneValidationError.hidden = false;
                    phoneInput.focus();
                    return;
                }

                phoneInput.removeAttribute('aria-invalid');
                if (phoneValidationError) phoneValidationError.hidden = true;
                if (sendOtpBtn && !document.getElementById('recaptchaToken')) {
                    sendOtpBtn.classList.add('loading');
                    sendOtpBtn.disabled = true;
                }
            });
        }

        <?php if ($sendWidgetOtpOnLoad && $step === 'otp' && $otpMode === 'widget'): ?>
        sendWidgetOtp();
        <?php endif; ?>
            </script>

            <?php if ($recaptchaSiteKey && $recaptchaSecretKey): ?>
            <script src="https://www.google.com/recaptcha/api.js" async defer></script>
            <script>
                function getRecaptchaResponseToken() {
                    const tokenInput = document.getElementById('recaptchaToken');
                    const widgetToken = window.grecaptcha && typeof window.grecaptcha.getResponse === 'function'
                        ? window.grecaptcha.getResponse()
                        : '';
                    return widgetToken || tokenInput?.value || '';
                }

                function onRecaptchaSuccess(token) {
                    const responseToken = typeof token === 'string' && token
                        ? token
                        : getRecaptchaResponseToken();
                    document.getElementById('recaptchaToken').value = responseToken;
                    document.getElementById('recaptchaError').hidden = true;
                    const sendOtpBtn = document.getElementById('sendOtpBtn');
                    if (sendOtpBtn) {
                        sendOtpBtn.disabled = false;
                    }
                }

                function onRecaptchaExpired() {
                    document.getElementById('recaptchaToken').value = '';
                    document.getElementById('recaptchaError').hidden = false;
                    document.getElementById('recaptchaError').textContent = 'reCAPTCHA expired. Please verify again.';
                    const sendOtpBtn = document.getElementById('sendOtpBtn');
                    if (sendOtpBtn) {
                        sendOtpBtn.disabled = false;
                    }
                }

                function onRecaptchaError() {
                    document.getElementById('recaptchaToken').value = '';
                    document.getElementById('recaptchaError').hidden = false;
                    document.getElementById('recaptchaError').textContent = 'reCAPTCHA error. Please try again.';
                    const sendOtpBtn = document.getElementById('sendOtpBtn');
                    if (sendOtpBtn) {
                        sendOtpBtn.disabled = false;
                    }
                }

                const otpCaptchaForm = document.getElementById('otpCaptchaForm');
                if (otpCaptchaForm) {
                    otpCaptchaForm.addEventListener('submit', function(e) {
                        const responseToken = getRecaptchaResponseToken();
                        if (!responseToken) {
                            e.preventDefault();
                            document.getElementById('recaptchaError').hidden = false;
                            document.getElementById('recaptchaError').textContent = 'Please complete the reCAPTCHA verification.';
                            return;
                        }
                        document.getElementById('recaptchaToken').value = responseToken;
                        const sendOtpButton = document.getElementById('sendOtpBtn');
                        if (sendOtpButton) {
                            sendOtpButton.classList.add('loading');
                            sendOtpButton.disabled = true;
                        }
                    });
                }

                const recaptchaResetForm = document.getElementById('forgotPasswordForm');
                if (recaptchaResetForm) {
                    recaptchaResetForm.addEventListener('submit', function(e) {
                        const responseToken = getRecaptchaResponseToken();
                        if (!responseToken) {
                            e.preventDefault();
                            document.getElementById('recaptchaError').hidden = false;
                            document.getElementById('recaptchaError').textContent = 'Please complete the reCAPTCHA verification.';
                            return;
                        }
                        document.getElementById('recaptchaToken').value = responseToken;
                    });
                }
    </script>
            <?php endif; ?>
</body>
</html>