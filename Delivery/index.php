<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
if ($auth->currentUser()) {
    header('Location: dashboard.php');
    exit;
}

$errorMessage = '';
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This sign-in form expired. Reload the page and try again.';
    } else {
        $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        try {
            $auth->login($email, $password);
            header('Location: dashboard.php');
            exit;
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Delivery sign-in failed: ' . $exception->getMessage());
            $errorMessage = 'Could not sign in right now. Please try again later.';
        }
    }
}

deliveryPortalStart('Sign in', $auth);
?>
<main>
    <div class="auth-wrap">
        <section class="card">
            <h1>Delivery partner sign in</h1>
            <p>Sign in to access your delivery partner account.</p>
            <?php if ($errorMessage !== ''): ?>
                <div class="notice error" role="alert"><?= DeliveryAuth::escape($errorMessage) ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= DeliveryAuth::escape($auth->csrfToken()) ?>">
                <label for="email">Email address
                    <input id="email" name="email" type="email" autocomplete="username" maxlength="255" required value="<?= DeliveryAuth::escape($email) ?>">
                </label>
                <label for="password">Password
                    <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
                </label>
                <button type="submit">Sign in</button>
            </form>
            <div class="links">
                <a href="signup.php">Create delivery partner account</a>
                <a href="forgot-password.php">Forgot password?</a>
                <a href="resend-verification.php">Resend verification email</a>
            </div>
        </section>
    </div>
</main>
<?php deliveryPortalEnd(); ?>
