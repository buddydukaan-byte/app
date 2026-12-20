<?php

session_start();
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/ReturnReplacementService.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: sign_in.php');
    exit;
}

$customerId = filter_var($_SESSION['customer_id'], FILTER_VALIDATE_INT);
$requestId = filter_var($_GET['request_id'] ?? $_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
if ($customerId === false || $customerId < 1 || $requestId === false || $requestId < 1) {
    http_response_code(400);
    exit('A valid return or replacement request is required.');
}

if (empty($_SESSION['return_replacement_customer_csrf'])) {
    $_SESSION['return_replacement_customer_csrf'] = bin2hex(random_bytes(32));
}

function returnReplacementTrackingEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function returnReplacementTrackingMapUrl($latitude, $longitude, string $address): string
{
    if (is_numeric($latitude) && is_numeric($longitude)) {
        return 'https://www.google.com/maps/search/?api=1&query='
            . rawurlencode((string)$latitude . ',' . (string)$longitude);
    }

    return trim($address) === ''
        ? ''
        : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
}

$service = new ReturnReplacementService(Database::getConnection());
$pageError = '';
$successMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !hash_equals($_SESSION['return_replacement_customer_csrf'], $csrf)) {
        $pageError = 'This form expired. Reload the page and try again.';
    } elseif (($_POST['action'] ?? '') !== 'confirm') {
        $pageError = 'Choose a valid tracking action.';
    } else {
        try {
            $service->confirmCompletionByCustomer((int)$requestId, (int)$customerId);
            $_SESSION['return_replacement_tracking_flash'] = 'You confirmed that the handoff is complete.';
            header('Location: Return_Replacement.php?request_id=' . (int)$requestId);
            exit;
        } catch (InvalidArgumentException $exception) {
            $pageError = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Customer return/replacement confirmation failed: ' . $exception->getMessage());
            $pageError = 'The request could not be confirmed right now. Please try again.';
        }
    }
}

if (isset($_SESSION['return_replacement_tracking_flash'])
    && is_string($_SESSION['return_replacement_tracking_flash'])) {
    $successMessage = $_SESSION['return_replacement_tracking_flash'];
    unset($_SESSION['return_replacement_tracking_flash']);
}

$request = $service->customerRequest((int)$requestId, (int)$customerId);
if ($request === null) {
    http_response_code(404);
}
$statusLabels = [
    'requested' => 'Waiting for shopkeeper approval',
    'approved' => 'Approved · handoff pending',
    'rejected' => 'Declined',
    'awaiting_customer_confirmation' => 'Please confirm the handoff',
    'completed' => 'Completed',
];
$hasReturn = $request !== null && count(array_filter(
    $request['items'],
    static function (array $item): bool {
        return $item['request_type'] === 'return';
    }
)) > 0;
$hasReplacement = $request !== null && count(array_filter(
    $request['items'],
    static function (array $item): bool {
        return $item['request_type'] === 'replacement';
    }
)) > 0;
$progressLabels = ['Request sent', 'Shop approved', 'Handoff arranged', 'Completed'];
$progressIndex = [
    'requested' => 0,
    'approved' => 1,
    'awaiting_customer_confirmation' => 2,
    'completed' => 3,
][$request['status'] ?? ''] ?? -1;
$csrf = returnReplacementTrackingEscape($_SESSION['return_replacement_customer_csrf']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <title>Return or Replacement Tracking | BuddyDukaan</title>
    <link rel="stylesheet" href="theme.css?v=6">
    <link rel="stylesheet" href="return-replacement.css?v=1">
    <script src="theme.js?v=5" defer></script>
    <script src="cart-nav.js?v=1" defer></script>
</head>
<body class="customer-app">
<?php
$customerNavActive = 'orders';
require __DIR__ . '/customer-nav.php';
?>
<main class="rr-page">
    <?php if ($request === null): ?>
        <a class="rr-back-link" href="history.php">Back to my orders</a>
        <section class="rr-card">
            <h1>We couldn't find that request</h1>
            <p class="rr-card-intro">This request may not exist or may not belong to your account.</p>
            <a class="rr-button-secondary" href="history.php">View my orders</a>
        </section>
    <?php else: ?>
        <?php
        $shopHandoff = $request['handoff_method'] === 'customer_visits_shop';
        $handoffAddress = $shopHandoff
            ? (string)$request['shop_address']
            : (string)$request['delivery_address'];
        $handoffMapUrl = $shopHandoff
            ? returnReplacementTrackingMapUrl(
                $request['shop_latitude'],
                $request['shop_longitude'],
                (string)$request['shop_address']
            )
            : returnReplacementTrackingMapUrl(
                $request['destination_latitude'],
                $request['destination_longitude'],
                (string)$request['delivery_address']
            );
        ?>
        <a class="rr-back-link" href="order_summary.php?id=<?= (int)$request['order_id'] ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="m15 18-6-6 6-6"></path>
            </svg>
            Back to order summary
        </a>

        <section class="rr-hero">
            <div class="rr-hero-copy">
                <span class="rr-eyebrow">Request tracking</span>
                <h1>Your request, step by step.</h1>
                <p>Keep in touch with the shopkeeper and confirm the handoff only after it is complete.</p>
            </div>
            <div class="rr-order-chip">
                Order <?= returnReplacementTrackingEscape($request['order_reference']) ?><br>
                Request #<?= (int)$request['id'] ?>
            </div>
        </section>

        <section class="rr-card" aria-labelledby="trackingStatusHeading">
            <div class="rr-request-row rr-status-header">
                <div>
                    <h2 id="trackingStatusHeading">Current status</h2>
                    <p class="rr-card-intro"><?= returnReplacementTrackingEscape($statusLabels[$request['status']] ?? $request['status']) ?></p>
                </div>
                <span class="rr-status-pill"><?= returnReplacementTrackingEscape(ucfirst(str_replace('_', ' ', $request['status']))) ?></span>
            </div>

            <?php if ($successMessage !== ''): ?>
                <div class="rr-notice" role="status"><p><?= returnReplacementTrackingEscape($successMessage) ?></p></div>
            <?php endif; ?>
            <?php if ($pageError !== ''): ?>
                <div class="rr-notice error" role="alert"><p><?= returnReplacementTrackingEscape($pageError) ?></p></div>
            <?php endif; ?>

            <?php if ($progressIndex >= 0): ?>
                <div class="rr-progress" aria-label="Request progress">
                    <?php foreach ($progressLabels as $index => $label): ?>
                        <?php
                        $progressClass = $index < $progressIndex
                            ? 'is-complete'
                            : ($index === $progressIndex ? 'is-current' : '');
                        ?>
                        <div class="rr-progress-step <?= $progressClass ?>">
                            <span class="rr-progress-dot"><?= $index < $progressIndex ? '✓' : $index + 1 ?></span>
                            <span><?= returnReplacementTrackingEscape($label) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($request['status'] === 'rejected'): ?>
                <div class="rr-notice error" role="status">
                    <p>The shopkeeper declined this request. Review their response below or contact the store to discuss it.</p>
                </div>
            <?php endif; ?>
        </section>

        <div class="rr-tracking-grid">
            <section class="rr-card" aria-labelledby="itemsHeading">
                <h2 id="itemsHeading">Items in this request</h2>
                <ul class="rr-list">
                    <?php foreach ($request['items'] as $item): ?>
                        <li>
                            <span class="rr-policy-pill"><?= returnReplacementTrackingEscape(ucfirst($item['request_type'])) ?></span>
                            <span>
                                <?= returnReplacementTrackingEscape($item['product_name']) ?>
                                <?= $item['product_type'] !== '' ? ' · ' . returnReplacementTrackingEscape($item['product_type']) : '' ?>
                                · <?= (int)$item['quantity'] ?> <?= returnReplacementTrackingEscape($item['unit']) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <hr class="rr-divider">
                <p class="rr-card-intro"><strong>Your reason</strong><br><?= nl2br(returnReplacementTrackingEscape($request['details'])) ?></p>
                <?php if ($request['status'] === 'rejected' && $request['shop_response'] !== null): ?>
                    <div class="rr-notice error" role="status">
                        <p><strong>Shopkeeper's response:</strong> <?= returnReplacementTrackingEscape($request['shop_response']) ?></p>
                    </div>
                <?php endif; ?>
            </section>

            <section class="rr-card" aria-labelledby="shopHeading">
                <h2 id="shopHeading">Your shopkeeper</h2>
                <p class="rr-card-intro"><strong><?= returnReplacementTrackingEscape($request['shop_name']) ?></strong></p>
                <?php if (trim((string)$request['shop_phone']) !== ''): ?>
                    <a class="rr-contact-link" href="tel:<?= returnReplacementTrackingEscape($request['shop_phone']) ?>">
                        Call shop · <?= returnReplacementTrackingEscape($request['shop_phone']) ?>
                    </a>
                <?php endif; ?>
                <?php if ($request['handoff_method'] !== null): ?>
                    <hr class="rr-divider">
                    <h2>Agreed handoff</h2>
                    <p class="rr-card-intro"><?= $shopHandoff ? 'You will visit the shop.' : 'The shopkeeper will visit your delivery address.' ?></p>
                    <?php if ($handoffAddress !== ''): ?>
                        <p class="rr-muted"><?= returnReplacementTrackingEscape($handoffAddress) ?></p>
                    <?php endif; ?>
                    <?php if ($handoffMapUrl !== ''): ?>
                        <a class="rr-contact-link" href="<?= returnReplacementTrackingEscape($handoffMapUrl) ?>" target="_blank" rel="noopener noreferrer">Open handoff location in Maps</a>
                    <?php endif; ?>
                <?php elseif ($request['status'] === 'requested'): ?>
                    <p class="rr-muted">The shopkeeper is reviewing your request. Call the store to discuss the next steps.</p>
                <?php endif; ?>
            </section>
        </div>

        <?php if ($request['status'] === 'awaiting_customer_confirmation'): ?>
            <section class="rr-card">
                <h2>Is the handoff complete?</h2>
                <p class="rr-card-intro">Confirm only after you have received the replacement or handed the return to the shopkeeper.</p>
                <form method="post" class="rr-actions">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                    <input type="hidden" name="action" value="confirm">
                    <button class="rr-button" type="submit">Confirm handoff completed</button>
                </form>
            </section>
        <?php elseif ($request['status'] === 'completed' && $hasReturn): ?>
            <div class="rr-notice" role="status">
                <p><strong><?= $hasReplacement ? 'Return and replacement completed.' : 'Return completed.' ?></strong> Refund for returned items initiated. It will be processed soon.</p>
            </div>
        <?php elseif ($request['status'] === 'completed'): ?>
            <div class="rr-notice" role="status">
                <p><strong>Replacement completed.</strong> Thank you for confirming the handoff.</p>
            </div>
        <?php endif; ?>

        <div class="rr-actions">
            <a class="rr-button-secondary" href="order_summary.php?id=<?= (int)$request['order_id'] ?>">Back to order summary</a>
            <a class="rr-button-secondary" href="return-replacement-request.php?order_id=<?= (int)$request['order_id'] ?>">View all requests</a>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
