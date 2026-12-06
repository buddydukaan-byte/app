<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
$message = '';
$isError = false;
$token = is_string($_POST['token'] ?? null)
    ? $_POST['token']
    : (is_string($_GET['token'] ?? null) ? $_GET['token'] : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $message = 'This verification form expired. Reload the page and try again.';
        $isError = true;
    } else {
        try {
            $message = $auth->verifyEmail($token);
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $isError = true;
        } catch (Throwable $exception) {
            error_log('Delivery email verification failed: ' . $exception->getMessage());
            $message = 'Could not verify the email right now. Please try again later.';
            $isError = true;
        }
    }
} elseif (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
    $message = 'This verification link is invalid or expired.';
    $isError = true;
} else {
    $message = 'Confirm below to verify your email address.';
}

deliveryPortalStart('Verify email', $auth);
?>
<main>
    <div class="auth-wrap">
        <section class="card">
            <h1>Email verification</h1>
            <div class="notice<?= $isError ? ' error' : '' ?>" role="<?= $isError ? 'alert' : 'status' ?>">
                <?= DeliveryAuth::escape($message) ?>
            </div>
            <?php if (!$isError && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= DeliveryAuth::escape($auth->csrfToken()) ?>">
                    <input type="hidden" name="token" value="<?= DeliveryAuth::escape($token) ?>">
                    <button type="submit">Verify email</button>
                </form>
            <?php endif; ?>
            <div class="links">
                <a href="index.php">Go to sign in</a>
                <?php if ($isError): ?><a href="resend-verification.php">Request a new verification link</a><?php endif; ?>
            </div>
        </section>
    </div>
</main>
<?php deliveryPortalEnd(); ?>
