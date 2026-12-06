<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
$errorMessage = '';
$successMessage = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This request expired. Reload the page and try again.';
    } else {
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        try {
            $auth->requestPasswordReset($email);
            $successMessage = 'If an active account uses that email, a password reset link will be sent.';
        } catch (Throwable $exception) {
            error_log('Delivery password reset request failed: ' . $exception->getMessage());
            $errorMessage = 'Could not process the request right now. Please try again later.';
        }
    }
}

deliveryPortalStart('Forgot password', $auth);
?>
<main>
    <div class="auth-wrap">
        <section class="card">
            <h1>Reset your password</h1>
            <p>We’ll email a secure reset link if the address belongs to an active delivery partner account.</p>
            <?php if ($errorMessage !== ''): ?>
                <div class="notice error" role="alert"><?= DeliveryAuth::escape($errorMessage) ?></div>
            <?php elseif ($successMessage !== ''): ?>
                <div class="notice" role="status"><?= DeliveryAuth::escape($successMessage) ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= DeliveryAuth::escape($auth->csrfToken()) ?>">
                <label for="email">Email address
                    <input id="email" name="email" type="email" autocomplete="email" maxlength="255" required value="<?= DeliveryAuth::escape($email) ?>">
                </label>
                <button type="submit">Send reset link</button>
            </form>
            <div class="links"><a href="index.php">Back to sign in</a></div>
        </section>
    </div>
</main>
<?php deliveryPortalEnd(); ?>
