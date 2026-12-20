<?php
session_start();

require_once __DIR__ . '/../src/CustomerAuth.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$customerId = (int)$_SESSION['customer_id'];
$auth = null;
$customer = null;
$pageError = '';
$formError = '';
$successMessage = '';
$otpMode = 'msg91';
$widgetConfig = ['widget_id' => '', 'token_auth' => '', 'configured' => false];
$passwordOtpPending = false;
$postString = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
};

function customerProfileEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function customerProfileLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

if (empty($_SESSION['cust_profile_csrf'])) {
    $_SESSION['cust_profile_csrf'] = bin2hex(random_bytes(32));
}

try {
    $auth = new CustomerAuth();
    $auth->initializeTables();
    $otpMode = $auth->getOtpMode();
    $widgetConfig = $auth->getWidgetClientConfig();
    $customer = $auth->getCustomerById($customerId);

    if (!$customer) {
        session_destroy();
        header('Location: /cust/sign_in.php');
        exit;
    }

    $flashMessage = $_SESSION['cust_profile_flash'] ?? null;
    unset($_SESSION['cust_profile_flash']);
    if (is_string($flashMessage)) {
        $successMessage = $flashMessage;
    }
} catch (PDOException $exception) {
    error_log('Customer profile page database initialization failed: ' . $exception->getMessage());
    $pageError = 'Profile settings could not be loaded. Please try again later.';
} catch (Exception $exception) {
    error_log('Customer profile page initialization failed: ' . $exception->getMessage());
    $pageError = 'Profile settings could not be loaded. Please try again later.';
}

$formValues = [
    'full_name' => (string)($customer['full_name'] ?? ''),
    'email' => (string)($customer['email'] ?? ''),
];
$customerPhoneDigits = preg_replace('/\D/', '', (string)($customer['phone'] ?? ''));
$maskedCustomerPhone = str_repeat('*', max(0, strlen($customerPhoneDigits) - 4)) . substr($customerPhoneDigits, -4);

if ($customer !== null) {
    $pendingCustomerId = (int)($_SESSION['cust_profile_password_otp_pending_id'] ?? 0);
    $pendingAt = (int)($_SESSION['cust_profile_password_otp_pending_at'] ?? 0);
    if ($pendingCustomerId === $customerId && $pendingAt > 0 && time() - $pendingAt <= 600) {
        $passwordOtpPending = true;
    } elseif ($pendingCustomerId > 0) {
        unset($_SESSION['cust_profile_password_otp_pending_id'], $_SESSION['cust_profile_password_otp_pending_at']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $auth instanceof CustomerAuth && $pageError === '') {
    $postedToken = $postString('csrf_token');
    if (!is_string($postedToken) || !hash_equals($_SESSION['cust_profile_csrf'], $postedToken)) {
        http_response_code(403);
        $formError = 'This request expired. Reload the page and try again.';
    } else {
        $action = $postString('action');
        if ($action === 'update_profile') {
            $formValues['full_name'] = trim($postString('full_name'));
            $formValues['email'] = strtolower(trim($postString('email')));

            if ($formValues['full_name'] === '') {
                $formError = 'Full name is required.';
            } elseif (customerProfileLength($formValues['full_name']) > 255) {
                $formError = 'Full name must be 255 characters or fewer.';
            } elseif ($formValues['email'] !== '' && customerProfileLength($formValues['email']) > 255) {
                $formError = 'Email address must be 255 characters or fewer.';
            } elseif ($formValues['email'] !== '' && filter_var($formValues['email'], FILTER_VALIDATE_EMAIL) === false) {
                $formError = 'Enter a valid email address.';
            } else {
                try {
                    $result = $auth->updateProfile($customerId, [
                        'full_name' => $formValues['full_name'],
                        'email' => $formValues['email'] !== '' ? $formValues['email'] : null,
                    ]);

                    if (!$result['success']) {
                        $formError = $result['message'];
                    } else {
                        $_SESSION['cust_profile_flash'] = 'Profile settings saved.';
                        header('Location: /cust/profile.php');
                        exit;
                    }
                } catch (PDOException $exception) {
                    error_log('Customer profile update failed: ' . $exception->getMessage());
                    $formError = 'Profile settings could not be saved. Please try again.';
                }
            }
        } elseif ($action === 'send_profile_password_otp') {
            if (empty($customer['is_verified'])) {
                $formError = 'Verify your mobile number before changing your password.';
            } elseif ($otpMode === 'widget' && !$widgetConfig['configured']) {
                $formError = 'MSG91 widget is not configured. Please contact support.';
            } else {
                try {
                    if ($otpMode !== 'widget') {
                        $sendResult = $auth->sendOtp(
                            (string)$customer['phone'],
                            (string)($customer['country_code'] ?? '+91')
                        );
                        if (!$sendResult['success']) {
                            $formError = $sendResult['message'];
                        }
                    }

                    if ($formError === '') {
                        $_SESSION['cust_profile_password_otp_pending_id'] = $customerId;
                        $_SESSION['cust_profile_password_otp_pending_at'] = time();
                        $passwordOtpPending = true;
                        $_SESSION['cust_profile_flash'] = $otpMode === 'widget'
                            ? 'Start MSG91 verification to send a code to your verified mobile number.'
                            : ($sendResult['message'] ?? 'Verification code sent to your mobile number.');
                        header('Location: /cust/profile.php#password');
                        exit;
                    }
                } catch (PDOException $exception) {
                    error_log('Customer profile password OTP request failed: ' . $exception->getMessage());
                    $formError = 'Could not send a verification code. Please try again.';
                }
            }
        } elseif ($action === 'change_password') {
            $pendingId = (int)($_SESSION['cust_profile_password_otp_pending_id'] ?? 0);
            $pendingAt = (int)($_SESSION['cust_profile_password_otp_pending_at'] ?? 0);
            $currentPassword = $postString('current_password');
            $newPassword = $postString('new_password');
            $confirmPassword = $postString('confirm_new_password');

            if ($pendingId !== $customerId || $pendingAt <= 0 || time() - $pendingAt > 600) {
                $formError = 'Your verification request expired. Request a new code.';
                unset($_SESSION['cust_profile_password_otp_pending_id'], $_SESSION['cust_profile_password_otp_pending_at']);
                $passwordOtpPending = false;
            } elseif ($currentPassword === '') {
                $formError = 'Current password is required.';
            } elseif (strlen($newPassword) < 8) {
                $formError = 'New password must be at least 8 characters.';
            } elseif ($newPassword !== $confirmPassword) {
                $formError = 'New passwords do not match.';
            } else {
                try {
                    if ($otpMode === 'widget') {
                        $accessToken = $postString('access_token');
                        if ($accessToken === '') {
                            $formError = 'Verify the code sent to your mobile number.';
                        } else {
                            $verification = $auth->verifyWidgetAccessToken(
                                $accessToken,
                                (string)$customer['phone'],
                                (string)($customer['country_code'] ?? '+91')
                            );
                            if (!$verification['success']) {
                                $formError = $verification['message'];
                            } elseif ((int)$verification['customer']['id'] !== $customerId) {
                                $formError = 'The verified mobile number does not match your account.';
                            } else {
                                $result = $auth->changePasswordWithCurrentPassword(
                                    $customerId,
                                    $currentPassword,
                                    $newPassword
                                );
                                if (!$result['success']) {
                                    $formError = $result['message'];
                                }
                            }
                        }
                    } else {
                        $result = $auth->changePasswordWithOtpAndCurrentPassword(
                            $customerId,
                            $currentPassword,
                            $newPassword,
                            $postString('otp')
                        );
                        if (!$result['success']) {
                            $formError = $result['message'];
                        }
                    }

                    if ($formError === '') {
                        unset($_SESSION['cust_profile_password_otp_pending_id'], $_SESSION['cust_profile_password_otp_pending_at']);
                        $_SESSION['cust_profile_flash'] = 'Password changed successfully.';
                        header('Location: /cust/profile.php#password');
                        exit;
                    }
                } catch (PDOException $exception) {
                    error_log('Customer profile password change failed: ' . $exception->getMessage());
                    $formError = 'Password could not be changed. Please try again.';
                }
            }
        } elseif ($action === 'cancel_password_change') {
            unset($_SESSION['cust_profile_password_otp_pending_id'], $_SESSION['cust_profile_password_otp_pending_at']);
            header('Location: /cust/profile.php#password');
            exit;
        } else {
            $formError = 'Choose a valid profile action.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Update your BuddyDukaan customer profile settings.">
    <title>Profile Settings | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #fff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --red: #b42318;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--canvas); color: var(--ink); }
        button, input { font: inherit; }
        a { color: var(--green-dark); text-decoration: none; font-weight: 650; }
        .site-header { position: sticky; top: 0; z-index: 2; background: rgba(255,255,255,.96); border-bottom: 1px solid var(--line); }
        .header-inner { max-width: 960px; min-height: 64px; margin: auto; padding: 10px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        .header-brand-group { display: flex; align-items: center; gap: 14px; min-width: 0; }
        .back-link { width: 42px; height: 42px; display: inline-grid; place-items: center; flex: 0 0 auto; border: 1px solid var(--line); border-radius: 11px; color: var(--green-dark); background: #fff; }
        .back-link:hover { border-color: var(--green); background: var(--green-soft); text-decoration: none; }
        .back-link:focus-visible { outline: 3px solid rgba(24, 122, 69, .35); outline-offset: 2px; }
        .back-link svg { width: 19px; height: 19px; }
        .header-actions { display: flex; align-items: center; gap: 10px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; color: var(--green-dark); font-size: 1.15rem; font-weight: 800; }
        .brand-mark { width: 36px; height: 36px; display: grid; place-items: center; border-radius: 11px; color: #fff; background: var(--green); }
        main { max-width: 960px; margin: auto; padding: 30px 24px 60px; }
        .page-heading { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 22px; }
        h1 { margin: 0; font-size: 1.75rem; }
        .page-heading p { margin: 6px 0 0; color: var(--muted); }
        .panel { padding: 24px; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: 0 8px 26px rgba(22, 50, 31, .06); }
        .panel + .panel { margin-top: 18px; }
        .panel h2 { margin: 0 0 7px; font-size: 1.12rem; }
        .panel-copy { margin: 0 0 20px; color: var(--muted); font-size: .88rem; line-height: 1.5; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 15px; }
        .field { display: grid; gap: 6px; min-width: 0; }
        .field label { color: #35443a; font-size: .82rem; font-weight: 700; }
        .field input { width: 100%; min-width: 0; min-height: 44px; padding: 10px 12px; border: 1px solid #cfd9d1; border-radius: 8px; background: #fff; color: var(--ink); }
        .field input:focus { outline: 3px solid rgba(24,122,69,.17); border-color: var(--green); }
        .field input[readonly] { background: var(--canvas); color: var(--muted); }
        .field-hint { color: var(--muted); font-size: .75rem; line-height: 1.4; }
        .form-actions { display: flex; flex-wrap: wrap; gap: 9px; margin-top: 20px; }
        .form-actions form { margin: 0; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 42px; padding: 9px 15px; border: 1px solid transparent; border-radius: 9px; font-weight: 700; cursor: pointer; }
        .btn-primary { background: var(--green); color: #fff; }
        .btn-primary:hover { background: var(--green-dark); text-decoration: none; }
        .btn-secondary { background: #eef4ef; border-color: var(--line); color: var(--green-dark); }
        .btn:disabled { opacity: .6; cursor: not-allowed; }
        .notice { margin-bottom: 16px; padding: 12px 14px; border-radius: 9px; line-height: 1.45; }
        .notice.success { background: var(--green-soft); color: var(--green-dark); }
        .notice.error, .page-error { background: #fff0ef; color: var(--red); }
        .page-error { padding: 18px; border: 1px solid #f2c9c6; border-radius: 12px; }
        .account-details { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .account-item { display: grid; gap: 5px; }
        .account-item span:first-child { color: var(--muted); font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; }
        .verified { color: var(--green-dark); font-weight: 700; }
        .security-status { margin: 0 0 16px; color: var(--muted); font-size: .88rem; }
        @media (max-width: 600px) {
            .header-inner { padding: 9px 14px; }
            main { padding: 22px 14px 40px; }
            .page-heading { align-items: flex-start; }
            h1 { font-size: 1.5rem; }
            .panel { padding: 18px; }
            .form-grid, .account-details { grid-template-columns: 1fr; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=6">
    <script src="/cust/theme.js?v=5" defer></script>
    <script src="/cust/cart-nav.js?v=1" defer></script>
</head>
<body>
<header class="site-header">
    <div class="header-inner">
        <div class="header-brand-group">
            <a class="back-link" href="/cust/dashboard.php" aria-label="Back to dashboard" title="Back to dashboard">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M19 12H5M12 19l-7-7 7-7"></path>
                </svg>
            </a>
            <a class="brand" href="/cust/dashboard.php">
                <span class="brand-mark" aria-hidden="true">B</span>
                BuddyDukaan
            </a>
        </div>
        <nav class="header-actions" aria-label="Customer navigation">
            <a class="customer-cart-link" href="/cust/cart.php" aria-label="Shopping cart" title="Cart">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                <span class="customer-cart-count" data-customer-cart-count hidden>0</span>
            </a>
        </nav>
    </div>
</header>
<main>
    <div class="page-heading">
        <div>
            <h1>Profile Settings</h1>
            <p>Manage your personal account details.</p>
        </div>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="notice success" role="status"><?= customerProfileEscape($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($formError !== ''): ?>
        <div class="notice error" role="alert"><?= customerProfileEscape($formError) ?></div>
    <?php endif; ?>

    <?php if ($pageError !== ''): ?>
        <div class="page-error" role="alert"><?= customerProfileEscape($pageError) ?></div>
    <?php elseif ($customer !== null): ?>
        <section class="panel" aria-labelledby="profileInformationTitle">
            <h2 id="profileInformationTitle">Profile information</h2>
            <p class="panel-copy">Keep your name and email up to date. Your phone number is verified and cannot be changed here.</p>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= customerProfileEscape($_SESSION['cust_profile_csrf']) ?>">
                <input type="hidden" name="action" value="update_profile">
                <div class="form-grid">
                    <div class="field">
                        <label for="full_name">Full name</label>
                        <input id="full_name" name="full_name" type="text" maxlength="255" autocomplete="name" required value="<?= customerProfileEscape($formValues['full_name']) ?>">
                    </div>
                    <div class="field">
                        <label for="email">Email address <span class="field-hint">(optional)</span></label>
                        <input id="email" name="email" type="email" maxlength="255" autocomplete="email" value="<?= customerProfileEscape($formValues['email']) ?>">
                    </div>
                    <div class="field">
                        <label for="phone">Verified phone number</label>
                        <input id="phone" type="tel" value="<?= customerProfileEscape((string)($customer['phone'] ?? '')) ?>" readonly>
                        <span class="field-hint">Phone changes require verification and aren’t available in profile settings.</span>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Save changes</button>
                    <a class="btn btn-secondary" href="/cust/dashboard.php">Cancel</a>
                </div>
            </form>
        </section>

        <section class="panel" id="password" aria-labelledby="passwordSecurityTitle">
            <h2 id="passwordSecurityTitle">Password &amp; security</h2>
            <p class="panel-copy">Changing your password requires both your current password and a verification code sent to your verified mobile number (<?= customerProfileEscape($maskedCustomerPhone) ?>).</p>

            <?php if ($passwordOtpPending): ?>
                <p class="security-status" role="status">Enter your current password and verification code, then choose a new password.</p>
                <form method="post" id="profilePasswordChangeForm">
                    <input type="hidden" name="csrf_token" value="<?= customerProfileEscape($_SESSION['cust_profile_csrf']) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <?php if ($otpMode === 'widget'): ?>
                        <input type="hidden" name="access_token" id="profileWidgetAccessToken">
                    <?php endif; ?>
                    <div class="form-grid">
                        <div class="field">
                            <label for="current_password">Current password</label>
                            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                        </div>
                        <div class="field">
                            <label for="profileOtpCode">Verification code</label>
                            <input id="profileOtpCode" <?= $otpMode === 'widget' ? 'name="widget_otp"' : 'name="otp"' ?> type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                            <?php if ($otpMode === 'widget'): ?>
                                <span class="field-hint">Send the code first, then enter the 6 digits here.</span>
                            <?php endif; ?>
                        </div>
                        <div class="field">
                            <label for="new_password">New password</label>
                            <input id="new_password" name="new_password" type="password" minlength="8" autocomplete="new-password" required>
                        </div>
                        <div class="field">
                            <label for="confirm_new_password">Confirm new password</label>
                            <input id="confirm_new_password" name="confirm_new_password" type="password" minlength="8" autocomplete="new-password" required>
                        </div>
                    </div>
                    <?php if ($otpMode === 'widget'): ?>
                        <p id="profileWidgetStatus" class="security-status" role="status" aria-live="polite"></p>
                        <div id="profileWidgetError" class="notice error" role="alert" hidden></div>
                    <?php endif; ?>
                    <div class="form-actions">
                        <?php if ($otpMode === 'widget'): ?>
                            <button class="btn btn-secondary" type="button" id="profileSendOtpButton">Send verification code</button>
                        <?php endif; ?>
                        <button class="btn btn-primary" type="submit">Change password</button>
                    </div>
                </form>
                <?php if ($otpMode !== 'widget'): ?>
                    <div class="form-actions">
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= customerProfileEscape($_SESSION['cust_profile_csrf']) ?>">
                            <input type="hidden" name="action" value="send_profile_password_otp">
                            <button class="btn btn-secondary" type="submit">Resend verification code</button>
                        </form>
                    </div>
                <?php endif; ?>
                <div class="form-actions">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= customerProfileEscape($_SESSION['cust_profile_csrf']) ?>">
                        <input type="hidden" name="action" value="cancel_password_change">
                        <button class="btn btn-secondary" type="submit">Cancel</button>
                    </form>
                </div>
            <?php else: ?>
                <p class="security-status">We’ll send an OTP to your verified mobile number to confirm the change.</p>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= customerProfileEscape($_SESSION['cust_profile_csrf']) ?>">
                    <input type="hidden" name="action" value="send_profile_password_otp">
                    <button class="btn btn-primary" type="submit">Send verification code</button>
                </form>
            <?php endif; ?>
        </section>

        <section class="panel" aria-labelledby="accountStatusTitle">
            <h2 id="accountStatusTitle">Account</h2>
            <div class="account-details">
                <div class="account-item">
                    <span>Verification status</span>
                    <span class="<?= !empty($customer['is_verified']) ? 'verified' : '' ?>">
                        <?= !empty($customer['is_verified']) ? 'Verified' : 'Pending verification' ?>
                    </span>
                </div>
                <div class="account-item">
                    <span>Member since</span>
                    <span><?= customerProfileEscape(date('M d, Y', strtotime((string)$customer['created_at']))) ?></span>
                </div>
            </div>
        </section>
    <?php endif; ?>
</main>
<?php if ($passwordOtpPending && $otpMode === 'widget' && !empty($widgetConfig['configured'])): ?>
    <script>
        const profileMsg91Widget = <?= json_encode($widgetConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const profileMsg91Identifier = <?= json_encode($customerPhoneDigits) ?>;
        const profileOtpStatus = document.getElementById('profileWidgetStatus');
        const profileOtpError = document.getElementById('profileWidgetError');
        const profileOtpForm = document.getElementById('profilePasswordChangeForm');
        const profileOtpInput = document.getElementById('profileOtpCode');
        const profileAccessToken = document.getElementById('profileWidgetAccessToken');
        const profileSendButton = document.getElementById('profileSendOtpButton');
        let profileMsg91Ready;
        let profileMsg91RequestId = '';
        let profileMsg91Pending = false;
        let profileOtpSent = false;

        function profileShowOtpError(message) {
            profileOtpError.textContent = message;
            profileOtpError.hidden = false;
        }

        function profileFindRequestId(data) {
            if (!data || typeof data !== 'object') return '';
            for (const key of ['reqId', 'req_id', 'requestId', 'request_id']) {
                if (typeof data[key] === 'string' && data[key].length > 8) return data[key];
            }
            return profileFindRequestId(data.data);
        }

        function profileFindAccessToken(data) {
            if (typeof data === 'string' && data.length >= 20 && !/\s/.test(data)) return data;
            if (!data || typeof data !== 'object') return '';
            for (const key of ['access-token', 'accessToken', 'access_token', 'token', 'message']) {
                if (typeof data[key] === 'string' && data[key].length >= 20 && !/\s/.test(data[key])) return data[key];
            }
            return profileFindAccessToken(data.data);
        }

        function profileErrorMessage(error, fallback) {
            if (error instanceof Error && error.message) return error.message;
            if (typeof error === 'string' && error) return error;
            return fallback;
        }

        function profileCallMsg91(invoke) {
            return new Promise((resolve, reject) => {
                let settled = false;
                const timer = setTimeout(() => finish(false, new Error('MSG91 request timed out.')), 25000);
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

        async function profileInitMsg91() {
            if (profileMsg91Ready) return profileMsg91Ready;
            profileMsg91Ready = (async () => {
                try {
                    await profileLoadMsg91Script('https://verify.msg91.com/otp-provider.js');
                } catch (error) {
                    await profileLoadMsg91Script('https://verify.phone91.com/otp-provider.js');
                }
                if (typeof window.initSendOTP !== 'function') {
                    throw new Error('MSG91 OTP widget did not initialize.');
                }
                window.initSendOTP({
                    widgetId: profileMsg91Widget.widget_id,
                    tokenAuth: profileMsg91Widget.token_auth,
                    exposeMethods: true,
                    success: () => {},
                    failure: profileShowOtpError
                });
                const deadline = Date.now() + 8000;
                while (typeof window.sendOtp !== 'function' || typeof window.verifyOtp !== 'function') {
                    if (Date.now() >= deadline) throw new Error('MSG91 OTP methods are unavailable.');
                    await new Promise(resolve => setTimeout(resolve, 50));
                }
            })().catch(error => {
                profileMsg91Ready = null;
                throw error;
            });
            return profileMsg91Ready;
        }

        function profileLoadMsg91Script(source) {
            return new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = source;
                script.async = true;
                script.onload = resolve;
                script.onerror = () => reject(new Error('Could not load MSG91 OTP service.'));
                document.head.appendChild(script);
            });
        }

        profileSendButton.addEventListener('click', async () => {
            if (profileMsg91Pending) return;
            profileMsg91Pending = true;
            profileOtpError.hidden = true;
            profileSendButton.disabled = true;
            profileOtpStatus.textContent = 'Sending verification code…';
            try {
                await profileInitMsg91();
                const response = await profileCallMsg91((success, failure) => profileMsg91RequestId
                    ? window.retryOtp(null, success, failure, profileMsg91RequestId)
                    : window.sendOtp(profileMsg91Identifier, success, failure));
                profileMsg91RequestId = profileFindRequestId(response) || profileMsg91RequestId;
                profileOtpSent = true;
                profileOtpStatus.textContent = 'Enter the code sent to your verified mobile number.';
                profileSendButton.textContent = 'Resend code';
            } catch (error) {
                profileShowOtpError(profileErrorMessage(error, 'Could not send verification code.'));
                profileOtpStatus.textContent = '';
            } finally {
                profileMsg91Pending = false;
                profileSendButton.disabled = false;
            }
        });

        profileOtpForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (!profileOtpForm.checkValidity()) {
                profileOtpForm.reportValidity();
                return;
            }
            if (document.getElementById('new_password').value !== document.getElementById('confirm_new_password').value) {
                profileShowOtpError('New passwords do not match.');
                return;
            }
            if (!profileOtpSent) {
                profileShowOtpError('Send a verification code before continuing.');
                return;
            }
            profileMsg91Pending = true;
            profileOtpError.hidden = true;
            const submitButton = profileOtpForm.querySelector('button[type="submit"]');
            submitButton.disabled = true;
            try {
                await profileInitMsg91();
                const result = await profileCallMsg91((success, failure) =>
                    window.verifyOtp(profileOtpInput.value, success, failure, profileMsg91RequestId || undefined));
                const token = profileFindAccessToken(result);
                if (!token) throw new Error('MSG91 did not return a valid verification token.');
                profileAccessToken.value = token;
                profileOtpForm.submit();
            } catch (error) {
                profileShowOtpError(profileErrorMessage(error, 'Could not verify the code.'));
                submitButton.disabled = false;
                profileMsg91Pending = false;
            }
        });
    </script>
<?php endif; ?>
</body>
</html>
