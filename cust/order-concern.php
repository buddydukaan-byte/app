<?php
session_start();

require_once __DIR__ . '/../src/CustomerAuth.php';
require_once __DIR__ . '/../src/OrderFeedbackService.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$customerId = filter_var($_SESSION['customer_id'], FILTER_VALIDATE_INT);
if ($customerId === false || $customerId < 1) {
    session_destroy();
    header('Location: /cust/sign_in.php');
    exit;
}

$customerAuth = new CustomerAuth();
if (!$customerAuth->getCustomerById($customerId)) {
    session_destroy();
    header('Location: /cust/sign_in.php');
    exit;
}

if (empty($_SESSION['order_concern_csrf'])) {
    $_SESSION['order_concern_csrf'] = bin2hex(random_bytes(32));
}

$orderReference = isset($_GET['reference']) && is_string($_GET['reference'])
    ? trim($_GET['reference'])
    : '';
$pageError = '';
$successMessage = '';
$formValues = [
    'request_type' => 'concern',
    'category' => 'delivery',
    'details' => '',
];

$feedbackService = null;
$orderIsDelivered = false;
try {
    $feedbackService = new OrderFeedbackService();
    $orderIsDelivered = $orderReference !== ''
        && strlen($orderReference) <= 100
        && $feedbackService->isDeliveredForCustomer($customerId, $orderReference);
} catch (Throwable $exception) {
    error_log('Customer order concern status could not be loaded: ' . $exception->getMessage());
    $pageError = 'Your order status could not be checked right now. Please try again later.';
}

if (!$orderIsDelivered && $pageError === '') {
    $pageError = 'This order is not completed yet, or it could not be found for your account.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $orderIsDelivered) {
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !hash_equals($_SESSION['order_concern_csrf'], $csrf)) {
        $pageError = 'This form expired. Reload the page and try again.';
    } else {
        $formValues = [
            'request_type' => is_string($_POST['request_type'] ?? null)
                ? $_POST['request_type']
                : 'concern',
            'category' => is_string($_POST['category'] ?? null)
                ? $_POST['category']
                : 'delivery',
            'details' => is_string($_POST['details'] ?? null)
                ? $_POST['details']
                : '',
        ];
        try {
            $feedbackService->saveConcern(
                $customerId,
                $orderReference,
                $formValues['request_type'],
                $formValues['category'],
                $formValues['details']
            );
            $successMessage = 'Your concern or complaint has been submitted.';
            $formValues['details'] = '';
        } catch (InvalidArgumentException $exception) {
            $pageError = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Customer order concern could not be saved: ' . $exception->getMessage());
            $pageError = 'Your concern could not be submitted right now. Please try again later.';
        }
    }
}

function orderConcernEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Raise an order concern | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            --ink: #17211b;
            --muted: #647168;
            --line: #dce6de;
            --canvas: #f4f7f4;
            --green: #187a45;
            --green-dark: #105d34;
        }
        * { box-sizing: border-box; }
        body { margin: 0; color: var(--ink); background: var(--canvas); }
        main { width: min(680px, calc(100% - 28px)); margin: 40px auto; }
        .card { padding: 24px; border: 1px solid var(--line); border-radius: 18px; background: #fff; box-shadow: 0 12px 34px rgba(23, 53, 31, .08); }
        h1 { margin: 0 0 8px; font-size: clamp(1.55rem, 4vw, 2rem); }
        .muted { margin: 0 0 20px; color: var(--muted); line-height: 1.55; }
        .form-grid { display: grid; gap: 16px; }
        label { display: grid; gap: 7px; font-size: .86rem; font-weight: 800; }
        select, textarea { width: 100%; padding: 11px 12px; border: 1px solid var(--line); border-radius: 10px; color: var(--ink); background: #fff; font: inherit; }
        textarea { min-height: 140px; resize: vertical; line-height: 1.5; }
        select:focus, textarea:focus { border-color: var(--green); outline: 3px solid rgba(24, 122, 69, .12); }
        button, .link-button { min-height: 44px; display: inline-flex; align-items: center; justify-content: center; padding: 10px 16px; border: 0; border-radius: 10px; background: var(--green); color: #fff; font: inherit; font-weight: 800; text-decoration: none; cursor: pointer; }
        .link-button { background: #eef5f0; color: var(--green-dark); }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; }
        .notice { margin: 0 0 16px; padding: 12px 14px; border-radius: 10px; line-height: 1.5; }
        .notice-error { background: #fff0ef; color: #9c3932; }
        .notice-success { background: #eaf5ed; color: #105d34; }
        @media (max-width: 420px) {
            main { width: calc(100% - 20px); margin: 20px auto; }
            .card { padding: 18px; }
        }
    </style>
</head>
<body>
<main>
    <section class="card">
        <h1>Raise an order concern</h1>
        <p class="muted">Use this form for an order concern or complaint after delivery is completed.</p>
        <?php if ($pageError !== ''): ?>
            <p class="notice notice-error" role="alert"><?= orderConcernEscape($pageError) ?></p>
        <?php endif; ?>
        <?php if ($successMessage !== ''): ?>
            <p class="notice notice-success" role="status"><?= orderConcernEscape($successMessage) ?></p>
        <?php endif; ?>
        <?php if ($orderIsDelivered && $successMessage === ''): ?>
            <form method="post" class="form-grid">
                <input type="hidden" name="csrf" value="<?= orderConcernEscape($_SESSION['order_concern_csrf']) ?>">
                <label>
                    Request type
                    <select name="request_type" required>
                        <option value="concern" <?= $formValues['request_type'] === 'concern' ? 'selected' : '' ?>>Concern</option>
                        <option value="complaint" <?= $formValues['request_type'] === 'complaint' ? 'selected' : '' ?>>Complaint</option>
                    </select>
                </label>
                <label>
                    Category
                    <select name="category" required>
                        <option value="delivery" <?= $formValues['category'] === 'delivery' ? 'selected' : '' ?>>Delivery</option>
                        <option value="product" <?= $formValues['category'] === 'product' ? 'selected' : '' ?>>Product</option>
                        <option value="billing" <?= $formValues['category'] === 'billing' ? 'selected' : '' ?>>Billing</option>
                        <option value="other" <?= $formValues['category'] === 'other' ? 'selected' : '' ?>>Other</option>
                    </select>
                </label>
                <label>
                    Describe the issue
                    <textarea name="details" minlength="10" maxlength="1000" required><?= orderConcernEscape($formValues['details']) ?></textarea>
                </label>
                <div class="actions">
                    <button type="submit">Submit request</button>
                    <a class="link-button" href="/cust/dashboard.php">Back to dashboard</a>
                </div>
            </form>
        <?php elseif (!$orderIsDelivered): ?>
            <div class="actions">
                <a class="link-button" href="/cust/dashboard.php">Back to dashboard</a>
            </div>
        <?php else: ?>
            <div class="actions">
                <a class="link-button" href="/cust/dashboard.php">Back to dashboard</a>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
