<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
$errorMessage = '';
$successMessage = '';
$token = is_string($_POST['token'] ?? null)
    ? $_POST['token']
    : (is_string($_GET['token'] ?? null) ? $_GET['token'] : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This request expired. Reload the page and try again.';
    } else {
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirmation = is_string($_POST['password_confirmation'] ?? null)
            ? $_POST['password_confirmation']
            : '';
        if ($password !== $confirmation) {
            $errorMessage = 'The passwords do not match.';
        } else {
            try {
                $auth->resetPassword($token, $password);
                $successMessage = 'Your password has been updated. You can now sign in.';
                $token = '';
            } catch (InvalidArgumentException $exception) {
                $errorMessage = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('Delivery password reset failed: ' . $exception->getMessage());
                $errorMessage = 'Could not reset the password right now. Please try again later.';
            }
        }
    }
}

deliveryPortalStart('Choose a new password', $auth);
?>
<main>
    <div class="auth-wrap">
        <section class="card">
            <h1>Choose a new password</h1>
            <?php if ($errorMessage !== ''): ?>
                <div class="notice error" role="alert"><?= DeliveryAuth::escape($errorMessage) ?></div>
            <?php elseif ($successMessage !== ''): ?>
                <div class="notice" role="status"><?= DeliveryAuth::escape($successMessage) ?></div>
            <?php endif; ?>
            <?php if ($successMessage === ''): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= DeliveryAuth::escape($auth->csrfToken()) ?>">
                    <input type="hidden" name="token" value="<?= DeliveryAuth::escape($token) ?>">
                    <label for="password">New password
                        <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="1024" required>
                    </label>
                    <label for="password_confirmation">Confirm new password
                        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="1024" required>
                    </label>
                    <button type="submit">Update password</button>
                </form>
            <?php endif; ?>
            <div class="links"><a href="index.php">Back to sign in</a></div>
        </section>
    </div>
</main>
<?php deliveryPortalEnd(); ?>
