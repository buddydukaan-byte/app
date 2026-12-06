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
            $auth->resendVerification($email);
            $successMessage = 'If an account is awaiting email verification, a new link will be sent.';
        } catch (Throwable $exception) {
            error_log('Delivery verification resend request failed: ' . $exception->getMessage());
            $errorMessage = 'Could not process the request right now. Please try again later.';
        }
    }
}

deliveryPortalStart('Resend verification email', $auth);
?>
<main>
    <div class="auth-wrap">
        <section class="card">
            <h1>Resend verification email</h1>
            <p>Enter the email address used when creating your delivery partner account.</p>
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
                <button type="submit">Send verification link</button>
            </form>
            <div class="links"><a href="index.php">Back to sign in</a></div>
        </section>
    </div>
</main>
<?php deliveryPortalEnd(); ?>
