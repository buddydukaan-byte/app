<?php
require_once __DIR__ . '/../src/AdminAuth.php';

AdminAuth::startSession();
$auth = new AdminAuth();
$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'login');
$message = '';
$error = '';
$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$name = (string)($_POST['name'] ?? '');
$email = (string)($_POST['email'] ?? '');

$user = $auth->currentUser();
if ($user && !in_array($action, ['forgot', 'reset', 'verify', 'resend'], true)) {
    $target = null;
    foreach ([
        'admin.dashboard.view' => 'dashboard.php',
        'admin.checkout_pricing.view' => 'store-selection.php',
        'admin.customer_catalog.view' => 'customer-catalog-settings.php',
        'admin.delivery_persons.view' => 'delivery-persons.php',
    ] as $permission => $page) {
        if ($auth->hasPermission($permission)) {
            $target = $page;
            break;
        }
    }
    if ($target !== null) {
        header('Location: ' . $target);
        exit;
    }
    $action = 'no_access';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $error = 'This form expired. Reload the page and try again.';
    } else {
        try {
            switch ($action) {
                case 'login':
                    $auth->login($email, (string)($_POST['password'] ?? ''));
                    $target = 'dashboard.php';
                    foreach ([
                        'admin.dashboard.view' => 'dashboard.php',
                        'admin.checkout_pricing.view' => 'store-selection.php',
                        'admin.customer_catalog.view' => 'customer-catalog-settings.php',
                        'admin.delivery_persons.view' => 'delivery-persons.php',
                    ] as $permission => $page) {
                        if ($auth->hasPermission($permission)) {
                            $target = $page;
                            break;
                        }
                    }
                    if ($auth->hasPermission('admin.dashboard.view')
                        || $auth->hasPermission('admin.checkout_pricing.view')
                        || $auth->hasPermission('admin.customer_catalog.view')
                        || $auth->hasPermission('admin.delivery_persons.view')) {
                        header('Location: ' . $target);
                    } else {
                        header('Location: index.php?action=no_access');
                    }
                    exit;
                case 'signup':
                    $auth->register($name, $email, (string)($_POST['password'] ?? ''));
                    $message = 'If the address can be registered, a verification link will be sent. Check your inbox and spam folder.';
                    break;
                case 'verify':
                    $message = $auth->verifyEmail($token);
                    break;
                case 'resend':
                    $auth->resendVerification($email);
                    $message = 'If the account is awaiting email verification, a link will be sent shortly.';
                    break;
                case 'forgot':
                    $auth->requestPasswordReset($email);
                    $message = 'If an active account uses that email, a password reset link will be sent shortly.';
                    break;
                case 'reset':
                    $auth->resetPassword($token, (string)($_POST['password'] ?? ''));
                    $message = 'Your password has been reset. You can now sign in.';
                    $action = 'login';
                    break;
                default:
                    throw new InvalidArgumentException('Choose a valid portal action.');
            }
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            $sqlState = preg_match('/^[0-9A-Z]{5}$/', (string)$exception->getCode())
                ? (string)$exception->getCode()
                : 'unknown';
            error_log('Admin portal database error; action=' . $action
                . '; SQLSTATE=' . $sqlState . '; ' . $exception->getMessage());
            $error = 'Database operation failed (SQLSTATE ' . AdminAuth::escape($sqlState) . '). Check the application error log.';
        } catch (RuntimeException $exception) {
            $safeMessages = [
                'Too many sign-in attempts. Please wait 15 minutes and try again.',
                'Could not verify the client address for sign-in.',
                'Could not establish a secure admin session.',
            ];
            if (in_array($exception->getMessage(), $safeMessages, true)) {
                $error = $exception->getMessage();
            } else {
                error_log('Admin portal request failed; action=' . $action
                    . '; exception=' . get_class($exception) . '; ' . $exception->getMessage());
                $error = 'The request could not be completed. Check the application error log.';
            }
        } catch (Throwable $exception) {
            error_log('Admin portal request failed; action=' . $action
                . '; exception=' . get_class($exception) . '; ' . $exception->getMessage());
            $error = 'The request could not be completed. Check the application error log.';
        }
    }
}

$csrf = $auth->csrfToken();
$titles = [
    'login' => 'Sign in to the admin portal',
    'signup' => 'Request an admin account',
    'verify' => 'Verify your email address',
    'resend' => 'Resend verification email',
    'forgot' => 'Reset your password',
    'reset' => 'Choose a new password',
    'no_access' => 'No portal permissions assigned',
];
$title = $titles[$action] ?? $titles['login'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= AdminAuth::escape($title) ?> | BuddyDukaan</title>
    <style>
        :root { font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #17211b; background: #f5f8f5; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px; }
        main { width: 100%; max-width: 450px; padding: 28px; background: #fff; border: 1px solid #e1e9e2; border-radius: 16px; box-shadow: 0 12px 34px rgba(22, 50, 31, .07); }
        h1 { margin: 0 0 8px; font-size: 1.55rem; }
        p { color: #647168; line-height: 1.55; }
        label { display: grid; gap: 6px; margin: 16px 0; font-size: .92rem; font-weight: 650; }
        input { width: 100%; padding: 11px; border: 1px solid #ccd8ce; border-radius: 8px; font: inherit; }
        button { width: 100%; min-height: 44px; border: 0; border-radius: 9px; background: var(--primary); color: white; font: inherit; font-weight: 700; cursor: pointer; }
        a { color: var(--primary-hover); font-weight: 650; }
        .links { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 18px; }
        .notice { padding: 12px 14px; border-radius: 9px; margin: 14px 0; background: var(--primary-light); color: var(--primary-hover); }
        .notice.error { background: #fff0ef; color: #a42b24; }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
<main>
    <h1><?= AdminAuth::escape($title) ?></h1>
    <p>Email is your username. Verify your email to access the portal. Role groups and member access are managed by the protected administrator.</p>
    <?php if ($message !== ''): ?><div class="notice" role="status"><?= AdminAuth::escape($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= AdminAuth::escape($error) ?></div><?php endif; ?>

    <?php if ($action === 'verify' && $_SERVER['REQUEST_METHOD'] !== 'POST' && $token !== ''): ?>
        <form method="post">
            <input type="hidden" name="action" value="verify">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($csrf) ?>">
            <input type="hidden" name="token" value="<?= AdminAuth::escape($token) ?>">
            <button type="submit">Verify email address</button>
        </form>
    <?php elseif ($action === 'reset' && $_SERVER['REQUEST_METHOD'] !== 'POST' && $token !== ''): ?>
        <form method="post">
            <input type="hidden" name="action" value="reset">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($csrf) ?>">
            <input type="hidden" name="token" value="<?= AdminAuth::escape($token) ?>">
            <label>New password <input type="password" name="password" minlength="12" maxlength="1024" autocomplete="new-password" required></label>
            <button type="submit">Reset password</button>
        </form>
    <?php elseif ($action === 'login'): ?>
        <form method="post">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($csrf) ?>">
            <label>Email address <input type="email" name="email" autocomplete="username" maxlength="255" value="<?= AdminAuth::escape($email) ?>" required></label>
            <label>Password <input type="password" name="password" autocomplete="current-password" maxlength="1024" required></label>
            <button type="submit">Sign in</button>
        </form>
    <?php elseif ($action === 'signup'): ?>
        <form method="post">
            <input type="hidden" name="action" value="signup">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($csrf) ?>">
            <label>Full name <input name="name" autocomplete="name" maxlength="255" value="<?= AdminAuth::escape($name) ?>" required></label>
            <label>Email address <input type="email" name="email" autocomplete="email" maxlength="255" value="<?= AdminAuth::escape($email) ?>" required></label>
            <label>Password <input type="password" name="password" minlength="12" maxlength="1024" autocomplete="new-password" required></label>
            <button type="submit">Request account</button>
        </form>
    <?php elseif ($action === 'resend' || $action === 'forgot'): ?>
        <form method="post">
            <input type="hidden" name="action" value="<?= AdminAuth::escape($action) ?>">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($csrf) ?>">
            <label>Email address <input type="email" name="email" autocomplete="email" maxlength="255" value="<?= AdminAuth::escape($email) ?>" required></label>
            <button type="submit"><?= $action === 'resend' ? 'Send verification link' : 'Send reset link' ?></button>
        </form>
    <?php elseif (($action === 'verify' || $action === 'reset') && $message === '' && $error === ''): ?>
        <p>The link is missing or expired. Request a fresh link below.</p>
    <?php elseif ($action === 'no_access'): ?>
        <p>Your account is active, but no portal permissions are currently assigned. Contact an administrator.</p>
    <?php endif; ?>

    <nav class="links" aria-label="Account options">
        <?php if ($action !== 'login'): ?><a href="index.php?action=login">Sign in</a><?php endif; ?>
        <?php if ($action !== 'signup'): ?><a href="index.php?action=signup">Request access</a><?php endif; ?>
        <?php if ($action !== 'forgot'): ?><a href="index.php?action=forgot">Forgot password</a><?php endif; ?>
        <?php if ($action !== 'resend'): ?><a href="index.php?action=resend">Resend verification</a><?php endif; ?>
    </nav>
</main>
</body>
</html>
