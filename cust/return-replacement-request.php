<?php

session_start();
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/IndiaTime.php';
require_once __DIR__ . '/../src/ReturnReplacementService.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$customerId = filter_var($_SESSION['customer_id'], FILTER_VALIDATE_INT);
$orderId = filter_var($_GET['order_id'] ?? $_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
if ($customerId === false || $customerId < 1 || $orderId === false || $orderId < 1) {
    http_response_code(400);
    exit('A valid order is required.');
}

if (empty($_SESSION['return_replacement_customer_csrf'])) {
    $_SESSION['return_replacement_customer_csrf'] = bin2hex(random_bytes(32));
}

function customerReturnReplacementEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customerReturnMapUrl(array $item): string
{
    $latitude = $item['shop_latitude'] ?? null;
    $longitude = $item['shop_longitude'] ?? null;
    if (is_numeric($latitude) && is_numeric($longitude)) {
        return 'https://www.google.com/maps/search/?api=1&query='
            . rawurlencode((string)$latitude . ',' . (string)$longitude);
    }

    $address = trim((string)($item['shop_address'] ?? ''));
    return $address === ''
        ? ''
        : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
}

$pageError = '';
$successMessage = '';
$createdRequestIds = [];
$order = null;
$requests = [];
try {
    $service = new ReturnReplacementService(Database::getConnection());
    $order = $service->customerOrder((int)$customerId, (int)$orderId);
    if ($order === null) {
        http_response_code(404);
    } else {
        $requests = $service->customerRequestsForOrder((int)$customerId, (int)$orderId);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['return_replacement_customer_csrf'], $csrf)) {
            $pageError = 'This form expired. Reload the page and try again.';
        } elseif ($order === null) {
            $pageError = 'Return or replacement requests are available only for your delivered orders.';
        } else {
            $submittedItems = $_POST['items'] ?? [];
            if (!is_array($submittedItems)) {
                throw new InvalidArgumentException('Choose valid order items.');
            }
            $createdRequestIds = $service->submitCustomerRequests(
                (int)$customerId,
                (int)$orderId,
                $submittedItems,
                is_string($_POST['details'] ?? null) ? $_POST['details'] : ''
            );
            $_SESSION['return_replacement_customer_flash'] = [
                'order_id' => (int)$orderId,
                'request_ids' => $createdRequestIds,
            ];
            header('Location: return-replacement-request.php?order_id=' . (int)$orderId);
            exit;
        }
    }
} catch (InvalidArgumentException $exception) {
    $pageError = $exception->getMessage();
} catch (ReturnReplacementDatabaseException $exception) {
    http_response_code(503);
    if (in_array($exception->sqlState, ['42P01', '42703', '3F000'], true)) {
        $pageError = 'Return/replacement database setup is incomplete. Run database/return_replacement.sql against the same PostgreSQL database used by this site.';
    } else {
        $pageError = 'Database error during ' . $exception->stage
            . ' (SQLSTATE ' . $exception->sqlState . ').';
    }
} catch (PDOException $exception) {
    http_response_code(503);
    $sqlState = (string)$exception->getCode();
    error_log('Customer return/replacement application failed (SQLSTATE ' . $sqlState . '): ' . $exception);
    if (in_array($sqlState, ['42P01', '42703', '3F000'], true)) {
        $pageError = 'Return/replacement database setup is incomplete. Run database/return_replacement.sql against the same PostgreSQL database used by this site.';
    } else {
        $pageError = 'A database error prevented this page from loading (SQLSTATE '
            . $sqlState . '). Check the server error log for the matching request.';
    }
} catch (Throwable $exception) {
    http_response_code(500);
    $errorReference = bin2hex(random_bytes(6));
    error_log(
        'Customer return/replacement application failed [' . $errorReference . ']: '
        . $exception
    );
    $pageError = 'The return or replacement page could not load (reference '
        . $errorReference . '). Check the server error log for details.';
}

if (isset($_SESSION['return_replacement_customer_flash'])
    && is_array($_SESSION['return_replacement_customer_flash'])
    && (int)($_SESSION['return_replacement_customer_flash']['order_id'] ?? 0) === (int)$orderId) {
    $createdRequestIds = array_map(
        'intval',
        $_SESSION['return_replacement_customer_flash']['request_ids'] ?? []
    );
    $successMessage = count($createdRequestIds) > 1
        ? 'Your requests were sent to ' . count($createdRequestIds) . ' shopkeepers. Please call the stores to discuss the next steps.'
        : 'Your request was sent to the shopkeeper. Please call the store to discuss the next steps.';
    unset($_SESSION['return_replacement_customer_flash']);
}

$statusLabels = [
    'requested' => 'Waiting for shopkeeper approval',
    'approved' => 'Approved · handoff pending',
    'rejected' => 'Declined',
    'awaiting_customer_confirmation' => 'Confirm the handoff',
    'completed' => 'Completed',
];
$csrf = customerReturnReplacementEscape($_SESSION['return_replacement_customer_csrf']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <title>Return or Replacement | BuddyDukaan</title>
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
    <a class="rr-back-link" href="order_summary.php?id=<?= (int)$orderId ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path d="m15 18-6-6 6-6"></path>
        </svg>
        Back to order summary
    </a>

    <section class="rr-hero">
        <div class="rr-hero-copy">
            <span class="rr-eyebrow">Order care</span>
            <h1>Returns, made clearer.</h1>
            <p>Select eligible items, contact the shopkeeper, and follow your request through the handoff. BuddyDukaan does not arrange pickup.</p>
        </div>
        <?php if ($order !== null): ?>
            <div class="rr-order-chip">
                Order <?= customerReturnReplacementEscape($order['order_reference']) ?><br>
                Delivered <?= customerReturnReplacementEscape(IndiaTime::format((string)$order['delivered_at'])) ?>
            </div>
        <?php else: ?>
            <div class="rr-order-chip">Order #<?= (int)$orderId ?></div>
        <?php endif; ?>
    </section>

    <?php if ($successMessage !== ''): ?>
        <div class="rr-notice" role="status">
            <p><?= customerReturnReplacementEscape($successMessage) ?></p>
        </div>
    <?php endif; ?>
    <?php if ($pageError !== ''): ?>
        <div class="rr-notice error" role="alert">
            <p><?= customerReturnReplacementEscape($pageError) ?></p>
        </div>
    <?php endif; ?>

    <?php if ($order === null): ?>
        <section class="rr-card">
            <h2>This delivered order could not be found</h2>
            <p class="rr-card-intro">Return or replacement requests can only be started for a delivered order linked to your account.</p>
            <a class="rr-button-secondary" href="history.php">View my orders</a>
        </section>
    <?php else: ?>
        <section class="rr-steps" aria-label="How the process works">
            <div class="rr-step">
                <span class="rr-step-number">1</span>
                <div><strong>Choose items</strong><span>Select the eligible item and quantity.</span></div>
            </div>
            <div class="rr-step">
                <span class="rr-step-number">2</span>
                <div><strong>Agree with the shop</strong><span>Call the shopkeeper to discuss next steps.</span></div>
            </div>
            <div class="rr-step">
                <span class="rr-step-number">3</span>
                <div><strong>Confirm completion</strong><span>Track the handoff and confirm when it is done.</span></div>
            </div>
        </section>

        <?php if ($requests !== []): ?>
            <section class="rr-card" aria-labelledby="existingRequestsHeading">
                <h2 id="existingRequestsHeading">Your requests</h2>
                <p class="rr-card-intro">Follow each request here after you have contacted the store.</p>
                <?php foreach ($requests as $request): ?>
                    <div class="rr-request-row">
                        <div>
                            <strong>Request #<?= (int)$request['id'] ?></strong>
                            <span class="rr-request-status"><?= customerReturnReplacementEscape($statusLabels[$request['status']] ?? $request['status']) ?></span>
                        </div>
                        <a class="rr-button-secondary" href="Return_Replacement.php?request_id=<?= (int)$request['id'] ?>">Track request</a>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php $hasAvailableItems = false; ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="order_id" value="<?= (int)$orderId ?>">
            <section class="rr-card" aria-labelledby="itemsHeading">
                <h2 id="itemsHeading">Choose items for your request</h2>
                <p class="rr-card-intro">The policy and remaining quantity are shown for each item. If both options are allowed, choose return or replacement.</p>
                <div class="rr-items">
                    <?php foreach ($order['items'] as $item): ?>
                        <?php
                        $eligible = ReturnReplacementService::isWithinWindow(
                            (string)$item['return_replacement_policy_snapshot'],
                            $item['return_replacement_window_days_snapshot'],
                            (string)$order['delivered_at']
                        );
                        $availableQuantity = max(0, (int)$item['quantity'] - (int)$item['reserved_quantity']);
                        $canRequest = $eligible && $availableQuantity > 0;
                        $hasAvailableItems = $hasAvailableItems || $canRequest;
                        $policy = (string)$item['return_replacement_policy_snapshot'];
                        $mapUrl = customerReturnMapUrl($item);
                        ?>
                        <article class="rr-item-card">
                            <div>
                                <h3><?= customerReturnReplacementEscape($item['product_name']) ?><?= $item['product_type'] !== '' ? ' · ' . customerReturnReplacementEscape($item['product_type']) : '' ?></h3>
                                <p class="rr-item-meta">
                                    <?= (int)$item['quantity'] ?> <?= customerReturnReplacementEscape($item['unit']) ?> ordered
                                    <span aria-hidden="true">·</span>
                                    <?= customerReturnReplacementEscape($item['shop_name']) ?>
                                </p>
                                <span class="rr-policy-pill<?= $canRequest ? '' : ' is-unavailable' ?>">
                                    <?php if ($policy === 'none'): ?>
                                        No return or replacement
                                    <?php elseif ($eligible): ?>
                                        <?= $policy === 'both' ? 'Return or replacement eligible' : ($policy === 'return' ? 'Return eligible' : 'Replacement eligible') ?>
                                        · <?= (int)$item['return_replacement_window_days_snapshot'] ?> days after delivery
                                    <?php else: ?>
                                        <?= $policy === 'both' ? 'Return/replacement' : ($policy === 'return' ? 'Return' : 'Replacement') ?> window expired
                                    <?php endif; ?>
                                </span>
                                <?php if ($availableQuantity < (int)$item['quantity'] && $availableQuantity > 0): ?>
                                    <p class="rr-muted"><?= $availableQuantity ?> quantity still available for a request.</p>
                                <?php elseif ($availableQuantity === 0 && $policy !== 'none'): ?>
                                    <p class="rr-muted">All quantity from this item is already in a request.</p>
                                <?php endif; ?>
                                <div class="rr-contact-links">
                                    <?php if (trim((string)$item['shop_phone']) !== ''): ?>
                                        <a class="rr-contact-link" href="tel:<?= customerReturnReplacementEscape($item['shop_phone']) ?>" aria-label="Call <?= customerReturnReplacementEscape($item['shop_name']) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2A19.8 19.8 0 0 1 11.2 19a19.4 19.4 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.2-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.8 2.1z"></path></svg>
                                            Call store · <?= customerReturnReplacementEscape($item['shop_phone']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="rr-muted">Store phone number unavailable</span>
                                    <?php endif; ?>
                                    <?php if ($mapUrl !== ''): ?>
                                        <a class="rr-contact-link" href="<?= customerReturnReplacementEscape($mapUrl) ?>" target="_blank" rel="noopener noreferrer">View store address on map</a>
                                    <?php elseif (trim((string)$item['shop_address']) !== ''): ?>
                                        <span class="rr-muted"><?= customerReturnReplacementEscape($item['shop_address']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($canRequest): ?>
                                <div class="rr-item-controls">
                                    <label class="rr-select-control">
                                        <input type="checkbox" name="items[<?= (int)$item['id'] ?>][selected]" value="1">
                                        <span>Request <?= $policy === 'both' ? 'a return or replacement' : ($policy === 'return' ? 'a return' : 'a replacement') ?></span>
                                    </label>
                                    <?php if ($policy === 'both'): ?>
                                        <label class="rr-request-type-control">
                                            Request type
                                            <select name="items[<?= (int)$item['id'] ?>][request_type]">
                                                <option value="return">Return</option>
                                                <option value="replacement">Replacement</option>
                                            </select>
                                        </label>
                                    <?php else: ?>
                                        <input type="hidden" name="items[<?= (int)$item['id'] ?>][request_type]" value="<?= customerReturnReplacementEscape($policy) ?>">
                                    <?php endif; ?>
                                    <label class="rr-quantity-control">
                                        Quantity
                                        <input type="number" name="items[<?= (int)$item['id'] ?>][quantity]" min="1" max="<?= $availableQuantity ?>" value="1" inputmode="numeric">
                                    </label>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php if ($hasAvailableItems): ?>
                <section class="rr-card">
                    <h2>Tell the shopkeeper what happened</h2>
                    <p class="rr-card-intro">Include the issue and any useful details. The shopkeeper will review your request and contact you to agree on the handoff.</p>
                    <label class="rr-details-label" for="request-details">
                        Issue details
                        <textarea id="request-details" name="details" minlength="10" maxlength="1000" required placeholder="Describe the issue with the selected item(s)…"></textarea>
                    </label>
                    <div class="rr-submit-row">
                        <p class="rr-muted">BuddyDukaan does not arrange pickup. You and the shopkeeper handle the item directly.</p>
                        <button class="rr-button" type="submit">Send request to shopkeeper</button>
                    </div>
                </section>
            <?php else: ?>
                <section class="rr-card">
                    <div class="rr-empty-state">There are no eligible quantities available to request for this order. Check the policy and delivery window shown on each item.</div>
                </section>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
