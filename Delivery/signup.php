<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
$person = $auth->currentUser();
if ($person) {
    header('Location: dashboard.php');
    exit;
}

$errorMessage = '';
$successMessage = '';
$emailDeliveryFailed = false;
$formData = ['full_name' => '', 'email' => '', 'phone' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This sign-up form expired. Reload the page and try again.';
    } else {
        foreach (array_keys($formData) as $field) {
            $formData[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
        }
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        try {
            $result = $auth->register(
                $formData['full_name'],
                $formData['email'],
                $formData['phone'],
                $password
            );
            $successMessage = $result['message'];
            $emailDeliveryFailed = !$result['email_sent'];
            if ($result['email_sent']) {
                $formData = ['full_name' => '', 'email' => '', 'phone' => ''];
            }
        } catch (InvalidArgumentException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Delivery account registration failed: ' . $exception->getMessage());
            $errorMessage = 'Could not create your account right now. Please try again later.';
        }
    }
}

deliveryPortalStart('Create an account', $auth);
?>
<main>
    <div class="auth-wrap">
        <section class="card">
            <h1>Create a delivery partner account</h1>
            <p>Start with your basic contact details. Email verification and administrator approval are required before delivery access is enabled.</p>
            <?php if ($errorMessage !== ''): ?>
                <div class="notice error" role="alert"><?= DeliveryAuth::escape($errorMessage) ?></div>
            <?php elseif ($successMessage !== ''): ?>
                <div class="notice<?= $emailDeliveryFailed ? ' error' : '' ?>" role="<?= $emailDeliveryFailed ? 'alert' : 'status' ?>">
                    <?= DeliveryAuth::escape($successMessage) ?>
                    <?php if ($emailDeliveryFailed): ?> <a href="resend-verification.php">Try resending the verification email.</a><?php endif; ?>
                </div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= DeliveryAuth::escape($auth->csrfToken()) ?>">
                <label for="full_name">Full name
                    <input id="full_name" name="full_name" type="text" autocomplete="name" maxlength="255" required value="<?= DeliveryAuth::escape($formData['full_name']) ?>">
                </label>
                <label for="email">Email address
                    <input id="email" name="email" type="email" autocomplete="email" maxlength="255" required value="<?= DeliveryAuth::escape($formData['email']) ?>">
                </label>
                <label for="phone">Phone number
                    <input id="phone" name="phone" type="tel" autocomplete="tel" maxlength="20" required value="<?= DeliveryAuth::escape($formData['phone']) ?>">
                </label>
                <label for="password">Create password
                    <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="1024" required>
                    <span class="field-help">Use at least 12 characters.</span>
                </label>
                <button type="submit">Create account</button>
            </form>
            <div class="links"><a href="index.php">Already registered? Sign in</a></div>
        </section>
    </div>
</main>
<?php deliveryPortalEnd(); ?>
