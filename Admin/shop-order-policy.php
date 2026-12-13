<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/ShopOrderPolicy.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.shop_order_policy.view');
$canManagePolicy = $adminAuth->hasPermission('admin.shop_order_policy.manage');
$pdo = Database::getConnection();

$errorMessage = '';
$successMessage = '';
$settings = null;
$overdueOrders = [];
$overdueError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$canManagePolicy) {
    http_response_code(403);
    exit('You do not have permission to change shop order policy settings.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$adminAuth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This settings form expired. Reload the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'save_policy') {
                $settings = ShopOrderPolicy::save($pdo, [
                    'acceptance_deadline_minutes' => $_POST['acceptance_deadline_minutes'] ?? null,
                    'preparation_deadline_minutes' => $_POST['preparation_deadline_minutes'] ?? null,
                ]);
                $successMessage = 'Shop order deadlines saved.';
            } elseif ($action === 'resolve_followup') {
                $allocationId = filter_var($_POST['allocation_id'] ?? null, FILTER_VALIDATE_INT);
                $phase = $_POST['followup_phase'] ?? null;
                $reviewColumns = [
                    'acceptance' => 'shop_acceptance_reviewed_at',
                    'preparation' => 'shop_preparation_reviewed_at',
                ];
                if ($allocationId === false || $allocationId < 1
                    || !is_string($phase) || !isset($reviewColumns[$phase])) {
                    throw new InvalidArgumentException('Choose a valid overdue order.');
                }
                $reviewColumn = $reviewColumns[$phase];
                $statement = $pdo->prepare(
                    'UPDATE customer_order_shop_allocations
                     SET ' . $reviewColumn . ' = NOW()
                     WHERE id = ? AND ' . $reviewColumn . ' IS NULL
                     RETURNING id'
                );
                $statement->execute([(int)$allocationId]);
                if ($statement->fetchColumn() === false) {
                    throw new InvalidArgumentException('That order was already reviewed or is no longer available.');
                }
                $statement->closeCursor();
                $successMessage = 'Order follow-up marked as reviewed.';
            } else {
                throw new InvalidArgumentException('Choose a valid shop order policy action.');
            }
        } catch (InvalidArgumentException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Shop order policy could not be saved: ' . $exception->getMessage());
            $errorMessage = 'Could not save shop order policy. Check the application error log.';
        }
    }
}

if ($settings === null) {
    try {
        $settings = ShopOrderPolicy::get($pdo);
    } catch (Throwable $exception) {
        error_log('Shop order policy could not be loaded: ' . $exception->getMessage());
        $errorMessage = $errorMessage !== ''
            ? $errorMessage
            : 'Shop order policy is unavailable. Apply database/shop_order_policy.sql and try again.';
    }
}

try {
    $overdueOrders = $pdo->query(
        "SELECT allocation.id AS allocation_id, orders.order_reference,
                allocation.shop_name, 'Acceptance' AS missed_deadline,
                allocation.shop_accept_by AS deadline_at
         FROM customer_order_shop_allocations AS allocation
         JOIN customer_orders AS orders ON orders.id = allocation.order_id
         WHERE allocation.shop_acceptance_reviewed_at IS NULL
           AND allocation.shop_accept_by IS NOT NULL
           AND (
               (orders.status = 'placed'
                AND allocation.shop_order_status = 'pending'
                AND allocation.shop_accept_by < NOW())
               OR allocation.shop_accepted_at > allocation.shop_accept_by
           )
         UNION ALL
         SELECT allocation.id AS allocation_id, orders.order_reference,
                allocation.shop_name, 'Preparation' AS missed_deadline,
                allocation.shop_prepare_by AS deadline_at
         FROM customer_order_shop_allocations AS allocation
         JOIN customer_orders AS orders ON orders.id = allocation.order_id
         WHERE allocation.shop_preparation_reviewed_at IS NULL
           AND allocation.shop_prepare_by IS NOT NULL
           AND (
               (orders.status = 'placed'
                AND allocation.shop_order_status = 'accepted'
                AND allocation.shop_prepared_at IS NULL
                AND allocation.shop_prepare_by < NOW())
               OR allocation.shop_prepared_at > allocation.shop_prepare_by
           )
         ORDER BY deadline_at, order_reference
         LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Overdue shop orders could not be loaded: ' . $exception->getMessage());
    $overdueError = 'Overdue orders are unavailable. Apply the shop order policy database update and try again.';
}

adminLayoutStart($adminAuth, 'Shop order policy');
?>
<section class="card">
    <h1>Shop order policy</h1>
    <p>Set the service-level deadlines every shop must follow. Orders that miss acceptance or preparation deadlines are flagged here for Admin follow-up.</p>

    <?php if ($errorMessage !== ''): ?>
        <div class="notice error" role="alert"><?= AdminAuth::escape($errorMessage) ?></div>
    <?php elseif ($successMessage !== ''): ?>
        <div class="notice" role="status"><?= AdminAuth::escape($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($settings === null): ?>
        <div class="notice error" role="alert">Policy settings are unavailable. Check the application error log.</div>
    <?php else: ?>
        <?php if (!$canManagePolicy): ?>
            <div class="notice">You have read-only access to these settings.</div>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($adminAuth->csrfToken()) ?>">
            <input type="hidden" name="action" value="save_policy">
            <div class="fields">
                <label for="acceptance_deadline_minutes">Accept a new order within (minutes)
                    <input
                        id="acceptance_deadline_minutes"
                        name="acceptance_deadline_minutes"
                        type="number"
                        min="<?= ShopOrderPolicy::MIN_MINUTES ?>"
                        max="<?= ShopOrderPolicy::MAX_ACCEPTANCE_MINUTES ?>"
                        step="1"
                        required
                        value="<?= (int)$settings['acceptance_deadline_minutes'] ?>"
                        <?= $canManagePolicy ? '' : 'disabled' ?>
                    >
                </label>
                <label for="preparation_deadline_minutes">Prepare accepted order within (minutes)
                    <input
                        id="preparation_deadline_minutes"
                        name="preparation_deadline_minutes"
                        type="number"
                        min="<?= ShopOrderPolicy::MIN_MINUTES ?>"
                        max="<?= ShopOrderPolicy::MAX_PREPARATION_MINUTES ?>"
                        step="1"
                        required
                        value="<?= (int)$settings['preparation_deadline_minutes'] ?>"
                        <?= $canManagePolicy ? '' : 'disabled' ?>
                    >
                </label>
            </div>
            <p class="muted">Allowed range: acceptance 1-<?= ShopOrderPolicy::MAX_ACCEPTANCE_MINUTES ?> minutes; preparation 1-<?= ShopOrderPolicy::MAX_PREPARATION_MINUTES ?> minutes. Changes apply to new orders and to the preparation timer when an order is accepted.</p>
            <?php if ($canManagePolicy): ?>
                <button type="submit">Save shop order rules</button>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Overdue orders for follow-up</h2>
    <p>Orders that miss a deadline remain flagged here even if the shop later completes them. Mark a follow-up reviewed to clear it from this list.</p>
    <?php if ($overdueError !== ''): ?>
        <div class="notice error" role="alert"><?= AdminAuth::escape($overdueError) ?></div>
    <?php elseif ($overdueOrders === []): ?>
        <p class="notice">No shop orders are currently overdue.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>Order</th><th>Shop</th><th>Missed deadline</th><th>Deadline</th><?php if ($canManagePolicy): ?><th>Action</th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php foreach ($overdueOrders as $order): ?>
                <tr>
                    <td><?= AdminAuth::escape((string)$order['order_reference']) ?></td>
                    <td><?= AdminAuth::escape((string)$order['shop_name']) ?></td>
                    <td><?= AdminAuth::escape((string)$order['missed_deadline']) ?></td>
                    <td><?= AdminAuth::escape(date('M j, Y, g:i A', strtotime((string)$order['deadline_at']))) ?></td>
                    <?php if ($canManagePolicy): ?>
                        <td>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($adminAuth->csrfToken()) ?>">
                                <input type="hidden" name="action" value="resolve_followup">
                                <input type="hidden" name="allocation_id" value="<?= (int)$order['allocation_id'] ?>">
                                <input type="hidden" name="followup_phase" value="<?= strtolower((string)$order['missed_deadline']) ?>">
                                <button type="submit" class="secondary">Mark reviewed</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php adminLayoutEnd(); ?>
