<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/ShopAvailability.php';
require_once __DIR__ . '/../src/ShopPushNotifications.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';

function getOrdersRespondJson(int $status, array $response): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);
$shopIdInput = $_GET['shop_id'] ?? null;
if (!isset($_GET['shop_id'])) {
    if (isset($_GET['poll'])) {
        $shopIdInput = null;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $shopIdInput = $_POST['shop_id'] ?? null;
    } else {
        $shopIdInput = $_SESSION['current_shop_id'] ?? null;
    }
}
$shopId = filter_var($shopIdInput, FILTER_VALIDATE_INT);
if ($userId === false || $userId < 1 || $shopId === false || $shopId < 1) {
    if (isset($_GET['poll'])) {
        getOrdersRespondJson(400, ['success' => false, 'message' => 'A valid shop_id is required.']);
    }
    header('Location: Dashboard.php?tab=dashboard');
    exit;
}

$auth = new Auth();
$db = $auth->getDbConnection();
if (!isset($_GET['poll'])) {
    ShopThemeSettings::ensureSchema($db);
}
$shopStatement = $db->prepare(
    'SELECT id, name, logo_url, store_theme, is_active, is_online
     FROM shops
     WHERE id = ? AND user_id = ?'
);
$shopStatement->execute([(int)$shopId, (int)$userId]);
$shop = $shopStatement->fetch(PDO::FETCH_ASSOC);
if (!$shop) {
    if (isset($_GET['poll'])) {
        getOrdersRespondJson(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }
    header('Location: Dashboard.php?tab=dashboard');
    exit;
}
$shopTheme = ShopThemeSettings::getOrDefault(
    isset($shop['store_theme']) ? (string)$shop['store_theme'] : null
);

if (
    $_SERVER['REQUEST_METHOD'] === 'GET'
    && !isset($_GET['poll'])
    && !isset($_GET['shop_id'])
) {
    header('Location: get_orders.php?shop_id=' . (int)$shop['id']);
    exit;
}

if (empty($_SESSION['shop_orders_csrf'])) {
    $_SESSION['shop_orders_csrf'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['shop_push_csrf'])) {
    $_SESSION['shop_push_csrf'] = bin2hex(random_bytes(32));
}
$pushConfigurationStatus = ShopPushNotifications::configurationStatus();
$pushVapidPublicKey = $pushConfigurationStatus['configured']
    ? ShopPushNotifications::publicKey()
    : '';
$pushConfigurationIssues = implode(' ', $pushConfigurationStatus['issues']);

function getOrderStoreStatus(PDO $db, int $shopId): array
{
    $statement = $db->prepare(
        'SELECT is_active, is_online, '
        . ShopAvailability::presenceSql('shops')
        . ' AS inbox_present FROM shops WHERE id = ?'
    );
    $statement->execute([$shopId]);
    $status = $statement->fetch(PDO::FETCH_ASSOC);
    if (!$status) {
        throw new RuntimeException('The shop status could not be found.');
    }

    return $status;
}

$availabilityError = '';
try {
    ShopAvailability::recordHeartbeat($db, (int)$shop['id']);
    $shopStatus = getOrderStoreStatus($db, (int)$shop['id']);
} catch (Throwable $exception) {
    error_log('Shop availability could not be updated: ' . $exception->getMessage());
    $availabilityError = 'Store availability could not be verified. Apply database/shopkeeper_store_presence.sql and try again.';
    $shopStatus = [
        'is_active' => $shop['is_active'],
        'is_online' => $shop['is_online'],
        'inbox_present' => false,
    ];
}
$shopAvailable = $availabilityError === '' && ShopAvailability::isAvailable($shopStatus);
$shopAvailabilityMessage = $availabilityError !== ''
    ? $availabilityError
    : ShopAvailability::statusMessage($shopStatus);

function getOrdersEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function getOrdersCountdown(int $seconds): string
{
    $seconds = max(0, $seconds);
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $remainingSeconds = $seconds % 60;

    return $hours > 0
        ? sprintf('%02d:%02d:%02d', $hours, $minutes, $remainingSeconds)
        : sprintf('%02d:%02d', $minutes, $remainingSeconds);
}

function getShopOrderRows(PDO $db, int $shopId): array
{
    $statement = $db->prepare(
        "SELECT allocation.id AS allocation_id, orders.id AS order_id,
                orders.order_reference, orders.created_at, orders.created_at::date AS placed_on,
                allocation.shop_order_status, allocation.shop_accepted_at,
                allocation.shop_accept_by, allocation.shop_prepare_by,
                allocation.shop_prepared_at,
                item.product_name, item.product_type, item.unit, item.quantity,
                item.unit_price, item.packaging_charge, item.line_total
         FROM customer_order_shop_allocations AS allocation
         JOIN customer_orders AS orders ON orders.id = allocation.order_id
         JOIN customer_order_items AS item
           ON item.order_id = orders.id AND item.shop_id = allocation.shop_id
         WHERE allocation.shop_id = ?
           AND orders.status = 'placed'
           AND allocation.shop_order_status IN ('pending', 'accepted', 'ready')
         ORDER BY orders.created_at DESC, orders.id DESC, item.id
         LIMIT 1000"
    );
    $statement->execute([$shopId]);
    $orders = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $orderId = (int)$row['order_id'];
        if (!isset($orders[$orderId])) {
            $orders[$orderId] = [
                'allocation_id' => (int)$row['allocation_id'],
                'order_id' => $orderId,
                'reference' => (string)$row['order_reference'],
                'created_at' => (string)$row['created_at'],
                'placed_on' => (string)$row['placed_on'],
                'status' => (string)$row['shop_order_status'],
                'accepted_at' => $row['shop_accepted_at'] === null
                    ? null
                    : (string)$row['shop_accepted_at'],
                'accept_by' => $row['shop_accept_by'] === null
                    ? null
                    : (string)$row['shop_accept_by'],
                'prepare_by' => $row['shop_prepare_by'] === null
                    ? null
                    : (string)$row['shop_prepare_by'],
                'prepared_at' => $row['shop_prepared_at'] === null
                    ? null
                    : (string)$row['shop_prepared_at'],
                'items' => [],
            ];
        }
        $orders[$orderId]['items'][] = [
            'name' => (string)$row['product_name'],
            'product_type' => (string)$row['product_type'],
            'unit' => (string)$row['unit'],
            'quantity' => (int)$row['quantity'],
            'unit_price' => (float)$row['unit_price'],
            'packaging_charge' => (float)$row['packaging_charge'],
            'line_total' => (float)$row['line_total'],
        ];
    }

    return array_values($orders);
}

if (isset($_GET['poll'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        getOrdersRespondJson(405, ['success' => false, 'message' => 'Use GET to check for new orders.']);
    }
    try {
        ShopAvailability::recordHeartbeat($db, (int)$shop['id']);
        $storeStatus = getOrderStoreStatus($db, (int)$shop['id']);
        $statement = $db->prepare(
            "SELECT orders.id
             FROM customer_order_shop_allocations AS allocation
             JOIN customer_orders AS orders ON orders.id = allocation.order_id
             WHERE allocation.shop_id = ?
               AND allocation.shop_order_status = 'pending'
               AND orders.status = 'placed'
             ORDER BY orders.created_at DESC, orders.id DESC"
        );
        $statement->execute([(int)$shop['id']]);
        $pendingIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $knownIdsRaw = $_GET['known_ids'] ?? null;
        $knownIds = null;
        if (is_string($knownIdsRaw) && preg_match('/^(?:[0-9]+(?:,[0-9]+)*)?$/D', $knownIdsRaw)) {
            $knownIds = $knownIdsRaw === '' ? [] : array_map('intval', explode(',', $knownIdsRaw));
        }
        $response = [
            'success' => true,
            'pending_ids' => $pendingIds,
            'shop_availability' => [
                'active' => ShopAvailability::isAvailable($storeStatus),
                'message' => ShopAvailability::statusMessage($storeStatus),
            ],
        ];
        if (
            ($_GET['include_orders_html'] ?? '') === '1'
            && $knownIds !== null
            && $knownIds !== $pendingIds
        ) {
            $pollOrders = getShopOrderRows($db, (int)$shop['id']);
            $today = (string)$db->query('SELECT CURRENT_DATE::text')->fetchColumn();
            ob_start();
            renderShopOrderSections($pollOrders, (string)$_SESSION['shop_orders_csrf'], (int)$shop['id'], $today);
            $response['orders_html'] = ob_get_clean();
        }
        getOrdersRespondJson(200, $response);
    } catch (Throwable $exception) {
        error_log('Shop order notifications could not be refreshed: ' . $exception->getMessage());
        getOrdersRespondJson(503, [
            'success' => false,
            'message' => 'Live order updates are temporarily unavailable.',
        ]);
    }
}

$actionMessage = '';
$actionSucceeded = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;
    $sessionToken = $_SESSION['shop_orders_csrf'] ?? null;
    $allocationId = filter_var($_POST['allocation_id'] ?? null, FILTER_VALIDATE_INT);
    if (!is_string($postedToken) || !is_string($sessionToken) || !hash_equals($sessionToken, $postedToken)) {
        $actionMessage = 'This request expired. Refresh the page and try again.';
    } elseif ($allocationId === false || $allocationId < 1) {
        $actionMessage = 'That order could not be found. Refresh the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'accept') {
                require_once __DIR__ . '/../src/ShopOrderPolicy.php';
                $policy = ShopOrderPolicy::get($db);
                $statement = $db->prepare(
                    "UPDATE customer_order_shop_allocations AS allocation
                     SET shop_order_status = 'accepted',
                         shop_accepted_at = NOW(),
                         shop_prepare_by = NOW() + (? * INTERVAL '1 minute')
                     WHERE allocation.id = ?
                       AND allocation.shop_id = ?
                       AND allocation.shop_order_status = 'pending'
                       AND EXISTS (
                           SELECT 1
                           FROM customer_orders AS orders
                           WHERE orders.id = allocation.order_id
                             AND orders.status = 'placed'
                       )
                     RETURNING allocation.id"
                );
                $statement->execute([
                    $policy['preparation_deadline_minutes'],
                    (int)$allocationId,
                    (int)$shop['id'],
                ]);
                $successText = 'Order accepted.';
            } elseif ($action === 'ready') {
                $statement = $db->prepare(
                    "UPDATE customer_order_shop_allocations AS allocation
                     SET shop_order_status = 'ready', shop_prepared_at = NOW()
                     WHERE allocation.id = ?
                       AND allocation.shop_id = ?
                       AND allocation.shop_order_status = 'accepted'
                       AND EXISTS (
                           SELECT 1
                           FROM customer_orders AS orders
                           WHERE orders.id = allocation.order_id
                             AND orders.status = 'placed'
                       )
                     RETURNING allocation.id"
                );
                $statement->execute([(int)$allocationId, (int)$shop['id']]);
                $successText = 'Order marked ready for delivery.';
            } else {
                throw new InvalidArgumentException('Choose a valid order action.');
            }
            $accepted = $statement->fetchColumn();
            $statement->closeCursor();
            $actionMessage = $accepted === false
                ? 'This order was already updated or is no longer available.'
                : $successText;
            $actionSucceeded = $accepted !== false;
        } catch (Throwable $exception) {
            error_log('Shop order could not be accepted: ' . $exception->getMessage());
            $actionMessage = 'The order could not be accepted right now. Please try again.';
        }
    }
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
        getOrdersRespondJson($actionSucceeded ? 200 : 409, [
            'success' => $actionSucceeded,
            'message' => $actionMessage,
        ]);
    }
}

$orders = [];
$loadError = '';
try {
    $orders = getShopOrderRows($db, (int)$shop['id']);
} catch (Throwable $exception) {
    error_log('Shop order inbox could not be loaded: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = 'Orders are temporarily unavailable. Apply the shop order acceptance and policy database updates, then try again.';
}

$pendingOrders = array_values(array_filter(
    $orders,
    static function (array $order): bool {
        return $order['status'] === 'pending';
    }
));
$today = (string)$db->query('SELECT CURRENT_DATE::text')->fetchColumn();
$acceptedOrders = array_values(array_filter(
    $orders,
    static function (array $order) use ($today): bool {
        return ($order['status'] === 'accepted' || $order['status'] === 'ready')
            && $order['placed_on'] === $today;
    }
));
$needsPreparationOrders = array_values(array_filter(
    $orders,
    static function (array $order) use ($today): bool {
        return $order['status'] === 'accepted'
            && $order['placed_on'] !== $today;
    }
));
$pendingIdsJson = json_encode(
    array_column($pendingOrders, 'order_id'),
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
);
$csrfToken = (string)$_SESSION['shop_orders_csrf'];
$successMessage = in_array($actionMessage, [
    'Order accepted.',
    'Order marked ready for delivery.',
], true) ? $actionMessage : '';
$errorMessage = $actionMessage !== '' && $successMessage === '' ? $actionMessage : '';

function renderShopOrder(array $order, string $csrfToken, int $shopId, bool $isPending): void
{
    $orderTotal = array_sum(array_column($order['items'], 'line_total'));
    $isReady = $order['status'] === 'ready';
    $deadlineAt = $isPending
        ? $order['accept_by']
        : ($order['status'] === 'accepted' ? $order['prepare_by'] : null);
    $deadlineTimestamp = $deadlineAt === null ? null : strtotime($deadlineAt);
    $deadlineOverdue = $deadlineTimestamp !== null && $deadlineTimestamp <= time();
    $deadlineActiveLabel = $isPending ? 'Accept within' : 'Prepare within';
    $deadlineOverdueLabel = $isPending
        ? 'Acceptance deadline missed'
        : 'Preparation deadline missed';
    ?>
    <article class="order-card">
        <div class="order-heading">
            <div class="order-identity">
                <h3><?= getOrdersEscape($order['reference']) ?></h3>
                <p class="muted"><?= getOrdersEscape(date('M j, Y, g:i A', strtotime($order['created_at']))) ?></p>
            </div>
            <?php if ($deadlineTimestamp !== null): ?>
                <?php $remainingSeconds = $deadlineTimestamp - time(); ?>
                <div
                    class="order-status countdown-status <?= $deadlineOverdue ? 'deadline-overdue' : '' ?>"
                    data-deadline-ts="<?= (int)$deadlineTimestamp ?>"
                    data-active-label="<?= getOrdersEscape($deadlineActiveLabel) ?>"
                    data-overdue-label="<?= getOrdersEscape($deadlineOverdueLabel) ?>"
                >
                    <span class="deadline-label"><?= $deadlineOverdue ? getOrdersEscape($deadlineOverdueLabel) : getOrdersEscape($deadlineActiveLabel) ?></span>
                    <strong class="deadline-countdown"><?= $deadlineOverdue ? 'Overdue by ' : '' ?><?= getOrdersCountdown(abs($remainingSeconds)) ?></strong>
                    <span class="deadline-at">
                        <?= $isPending ? 'Accept by' : 'Ready by' ?>
                        <?= getOrdersEscape(date('M j, Y, g:i A', $deadlineTimestamp)) ?>
                    </span>
                </div>
            <?php elseif ($isReady): ?>
                <span class="order-status status-chip status-ready">Ready for delivery</span>
            <?php elseif ($isPending): ?>
                <span class="order-status status-chip status-pending">Waiting for you</span>
            <?php else: ?>
                <span class="order-status status-chip status-accepted">Accepted</span>
            <?php endif; ?>
        </div>
        <div class="items-wrap">
            <table>
                <thead>
                    <tr><th>Product</th><th>Quantity</th><th class="amount">Price</th><th class="amount">Total</th></tr>
                </thead>
                <tbody>
                <?php foreach ($order['items'] as $item): ?>
                    <tr>
                        <td data-label="Product"><?= getOrdersEscape($item['name']) ?><?= $item['product_type'] !== '' ? ' · ' . getOrdersEscape($item['product_type']) : '' ?></td>
                        <td data-label="Quantity"><?= (int)$item['quantity'] ?> <?= getOrdersEscape($item['unit']) ?></td>
                        <td class="amount" data-label="Price">₹<?= number_format($item['unit_price'] + $item['packaging_charge'], 2) ?></td>
                        <td class="amount" data-label="Total">₹<?= number_format($item['line_total'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="order-total"><strong>Items total</strong><strong>₹<?= number_format($orderTotal, 2) ?></strong></div>
        <?php if ($isPending): ?>
            <form method="post" class="accept-form">
                <input type="hidden" name="csrf_token" value="<?= getOrdersEscape($csrfToken) ?>">
                <input type="hidden" name="shop_id" value="<?= $shopId ?>">
                <input type="hidden" name="allocation_id" value="<?= (int)$order['allocation_id'] ?>">
                <input type="hidden" name="action" value="accept">
                <button type="submit" class="accept-button">Accept order</button>
                <span class="action-status" role="status" aria-live="polite"></span>
            </form>
        <?php elseif ($order['status'] === 'accepted'): ?>
            <form method="post" class="accept-form">
                <input type="hidden" name="csrf_token" value="<?= getOrdersEscape($csrfToken) ?>">
                <input type="hidden" name="shop_id" value="<?= $shopId ?>">
                <input type="hidden" name="allocation_id" value="<?= (int)$order['allocation_id'] ?>">
                <input type="hidden" name="action" value="ready">
                <button type="submit" class="accept-button">Mark ready for delivery</button>
                <span class="action-status" role="status" aria-live="polite"></span>
            </form>
        <?php elseif ($order['accepted_at'] !== null): ?>
            <p class="muted accepted-time">Accepted <?= getOrdersEscape(date('M j, Y, g:i A', strtotime($order['accepted_at']))) ?></p>
        <?php endif; ?>
    </article>
    <?php
}

function renderShopOrderSections(array $orders, string $csrfToken, int $shopId, string $today): void
{
    $pendingOrders = array_values(array_filter(
        $orders,
        static function (array $order): bool {
            return $order['status'] === 'pending';
        }
    ));
    $acceptedOrders = array_values(array_filter(
        $orders,
        static function (array $order) use ($today): bool {
            return ($order['status'] === 'accepted' || $order['status'] === 'ready')
                && $order['placed_on'] === $today;
        }
    ));
    $needsPreparationOrders = array_values(array_filter(
        $orders,
        static function (array $order) use ($today): bool {
            return $order['status'] === 'accepted'
                && $order['placed_on'] !== $today;
        }
    ));
    ?>
    <section class="card" aria-labelledby="pending-heading">
        <h2 id="pending-heading">Waiting for your acceptance</h2>
        <div id="pending-orders-list">
            <?php if ($pendingOrders === []): ?>
                <p class="empty">You're all caught up. New orders will show here automatically.</p>
            <?php else: ?>
                <?php foreach ($pendingOrders as $order): ?>
                    <?php renderShopOrder($order, $csrfToken, $shopId, true); ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($acceptedOrders !== []): ?>
        <section class="card" style="margin-top: 18px;" aria-labelledby="accepted-heading">
            <h2 id="accepted-heading">Accepted orders</h2>
            <?php foreach ($acceptedOrders as $order): ?>
                <?php renderShopOrder($order, $csrfToken, $shopId, false); ?>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php if ($needsPreparationOrders !== []): ?>
        <section class="card" style="margin-top: 18px;" aria-labelledby="needs-preparation-heading">
            <h2 id="needs-preparation-heading">Needs preparation</h2>
            <p class="muted">These earlier accepted orders are still waiting to be marked ready.</p>
            <?php foreach ($needsPreparationOrders as $order): ?>
                <?php renderShopOrder($order, $csrfToken, $shopId, false); ?>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php
}
?>
<!doctype html>
<html lang="en" data-theme="<?= getOrdersEscape($shopTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <link rel="manifest" href="../site.webmanifest">
    <title>Get the Orders | BuddyDukaan</title>
    <style>
        :root { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #17211b; background: #f3f7f4; }
        [data-theme="ocean"] { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; }
        [data-theme="sunset"] { --primary: #ea580c; --primary-hover: #c2410c; --primary-light: #ffedd5; }
        [data-theme="forest"] { --primary: #16a34a; --primary-hover: #15803d; --primary-light: #dcfce7; }
        [data-theme="violet"] { --primary: #7c3aed; --primary-hover: #6d28d9; --primary-light: #f5f3ff; }
        [data-theme="rose"] { --primary: #e11d48; --primary-hover: #be123c; --primary-light: #fff1f2; }
        [data-theme="amber"] { --primary: #d97706; --primary-hover: #b45309; --primary-light: #fffbeb; }
        [data-theme="cyan"] { --primary: #0891b2; --primary-hover: #0e7490; --primary-light: #ecfeff; }
        [data-theme="indigo"] { --primary: #4f46e5; --primary-hover: #4338ca; --primary-light: #eef2ff; }
        * { box-sizing: border-box; }
        body { margin: 0; }
        .topbar { position: sticky; top: 0; z-index: 2; padding: 13px max(18px, calc((100% - 1040px) / 2)); background: #fff; border-bottom: 1px solid #e1e9e2; }
        .topbar-inner { max-width: 1040px; margin: auto; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .brand { display: flex; min-width: 0; flex: 1 1 auto; align-items: center; gap: 9px; color: #17211b; font-weight: 750; text-decoration: none; }
        .store-logo { display: inline-flex; width: 40px; height: 40px; flex: 0 0 40px; align-items: center; justify-content: center; border: 1px solid #d6e2d8; border-radius: 9px; background: #f0f8f2; object-fit: cover; }
        .store-logo-fallback { color: #17613a; font-size: .76rem; font-weight: 850; }
        .brand-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .account-details { display: flex; min-width: 0; flex-direction: column; gap: 3px; line-height: 1.3; }
        .account-name { color: #263b2d; font-size: .86rem; font-weight: 750; overflow-wrap: anywhere; }
        .account-email { max-width: 100%; color: #647168; font-size: .78rem; overflow-wrap: anywhere; }
        .topbar-actions { display: flex; flex: 0 0 auto; align-items: center; justify-content: flex-end; gap: 10px; }
        .nav-menu { position: relative; }
        .nav-menu summary { list-style: none; }
        .nav-menu summary::-webkit-details-marker { display: none; }
        .nav-menu-toggle { display: inline-flex; min-height: 44px; align-items: center; justify-content: center; gap: 8px; padding: 9px 13px; border: 1px solid #d6e2d8; border-radius: 9px; background: #f8fbf8; color: var(--primary); font: inherit; font-weight: 700; cursor: pointer; }
        .nav-menu-toggle svg { width: 18px; height: 18px; }
        .nav-menu-toggle:focus-visible { outline: 3px solid var(--primary-light); outline-offset: 2px; }
        .nav-menu-panel { position: absolute; top: calc(100% + 9px); right: 0; z-index: 5; display: none; width: min(280px, calc(100vw - 28px)); padding: 9px; border: 1px solid #e1e9e2; border-radius: 11px; background: #fff; box-shadow: 0 10px 28px rgba(22, 50, 31, .15); }
        .nav-menu[open] .nav-menu-panel { display: flex; flex-direction: column; gap: 3px; }
        .nav-menu-account { margin: 0 2px 4px; padding: 9px; border-bottom: 1px solid #e8eee9; }
        .nav-menu-link { display: block; padding: 10px 11px; border-radius: 7px; color: var(--primary); font-weight: 650; text-decoration: none; }
        .nav-menu-link:hover, .nav-menu-link[aria-current="page"] { background: var(--primary-light); text-decoration: none; }
        .notification-button { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; border: 1px solid #d6e2d8; border-radius: 50%; background: #f8fbf8; color: var(--primary); cursor: pointer; }
        .notification-button.is-muted { color: #647168; }
        .notification-button:focus-visible { outline: 3px solid var(--primary-light); outline-offset: 2px; }
        .notification-button svg { width: 22px; height: 22px; }
        .sound-off-line.is-hidden { display: none; }
        .notification-button.is-muted .sound-off-line { stroke: #dc2626; }
        .notification-button.is-ringing { border-color: #fca5a5; background: #fff1f0; color: #b42318; box-shadow: 0 0 0 4px rgba(220, 38, 38, .1); }
        .notification-button.is-ringing svg { transform-origin: 50% 10%; animation: notification-ring .9s ease-in-out infinite; }
        @keyframes notification-ring {
            0%, 100% { transform: rotate(0); }
            10%, 30%, 50%, 70% { transform: rotate(12deg); }
            20%, 40%, 60%, 80% { transform: rotate(-12deg); }
            90% { transform: rotate(0); }
        }
        .notification-count { position: absolute; top: -4px; right: -5px; min-width: 21px; padding: 3px 5px; border-radius: 999px; background: #dc2626; color: #fff; font-size: 11px; font-weight: 800; line-height: 1; }
        .notification-count[hidden] { display: none; }
        main { max-width: 1040px; margin: 30px auto; padding: 0 18px; }
        h1, h2, h3, p { margin-top: 0; }
        h1 { margin-bottom: 6px; font-size: 1.65rem; }
        h2 { margin-bottom: 15px; font-size: 1.2rem; }
        .muted { color: #647168; line-height: 1.5; }
        .card, .order-card { padding: 22px; background: #fff; border: 1px solid #e1e9e2; border-radius: 14px; }
        .order-card { margin-bottom: 14px; }
        .order-heading { display: grid; grid-template-columns: minmax(0, 1fr) minmax(210px, auto); justify-content: space-between; align-items: start; gap: 18px; }
        .order-identity { min-width: 0; }
        .order-heading h3 { margin-bottom: 4px; font-size: 1.05rem; }
        .order-heading p { margin-bottom: 0; font-size: .9rem; }
        .order-status { justify-self: end; }
        .status-chip { display: inline-flex; align-items: center; padding: 8px 12px; border-radius: 999px; font-size: .84rem; font-weight: 750; text-align: center; }
        .status-pending { background: #fff1df; color: #9a4f00; }
        .status-accepted { background: #e8f4eb; color: #17613a; }
        .status-ready { background: #e8f0ff; color: #194d99; }
        .availability-banner { display: flex; align-items: flex-start; gap: 12px; margin: 0 0 20px; padding: 16px 18px; border: 1px solid; border-radius: 12px; }
        .availability-active { border-color: #b7dfc0; background: #effaf1; color: #17613a; }
        .availability-inactive { border-color: #f2c5c2; background: #fff3f2; color: #9f2822; }
        .availability-indicator { width: 11px; height: 11px; flex: 0 0 11px; margin-top: 5px; border-radius: 50%; background: currentColor; }
        .availability-banner strong { display: block; margin-bottom: 3px; font-size: 1rem; }
        .availability-banner p { margin: 0; color: inherit; line-height: 1.45; }
        .countdown-status { display: flex; min-width: 210px; flex-direction: column; align-items: flex-end; gap: 4px; padding: 10px 14px; border: 1px solid #cfe7d4; border-radius: 12px; background: #f0fdf4; color: #17613a; text-align: right; }
        .deadline-label { font-size: .78rem; font-weight: 750; }
        .deadline-countdown { font-size: clamp(1.65rem, 3vw, 2.25rem); font-variant-numeric: tabular-nums; font-weight: 850; letter-spacing: .03em; line-height: 1.05; }
        .deadline-at { color: #647168; font-size: .76rem; }
        .deadline-overdue { border-color: #fecaca; background: #fff1f0; color: #a42b24; }
        .deadline-overdue .deadline-countdown { color: #a42b24; }
        .items-wrap { overflow-x: auto; margin-top: 13px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 10px 8px; border-bottom: 1px solid #e8eee9; text-align: left; vertical-align: top; }
        th { color: #647168; font-size: .76rem; text-transform: uppercase; }
        .amount { text-align: right; white-space: nowrap; }
        .order-total { display: flex; justify-content: space-between; gap: 12px; padding: 13px 8px 0; }
        .accept-form { display: flex; justify-content: flex-end; margin-top: 16px; }
        .accept-button { padding: 11px 18px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; font: inherit; font-weight: 750; cursor: pointer; }
        .accept-button:hover { background: var(--primary-hover); }
        .accept-button:disabled { opacity: .7; cursor: wait; }
        .action-status { color: #b42318; font-size: .82rem; }
        .accepted-time { margin: 12px 0 0; font-size: .86rem; }
        .notice { margin-bottom: 16px; padding: 13px 15px; border-radius: 10px; }
        .notice-success { background: #e8f4eb; color: #17613a; }
        .notice-error { background: #fff0ef; color: #a42b24; }
        .empty { padding: 18px; border-radius: 10px; background: #f8fbf8; color: #647168; }
        .sound-help { margin: 0; color: #647168; font-size: .82rem; }
        .push-alert-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 0 0 18px; padding: 13px 15px; border: 1px solid #d6e2d8; border-radius: 10px; background: #fff; }
        .push-alert-controls p { flex: 1 1 240px; margin: 0; color: #526357; font-size: .86rem; }
        .push-alert-controls button { padding: 9px 13px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        .push-alert-controls button:hover { background: var(--primary-hover); }
        .push-alert-controls button:disabled { opacity: .65; cursor: wait; }
        .push-alert-controls [hidden] { display: none; }
        @media (max-width: 760px) {
            main { max-width: 720px; margin-top: 24px; }
            .order-heading { grid-template-columns: minmax(0, 1fr) minmax(190px, auto); gap: 14px; }
            .countdown-status { min-width: 190px; }
        }
        @media (max-width: 600px) {
            .topbar { padding-right: 14px; padding-left: 14px; }
            .topbar-inner { gap: 8px; }
            .brand { gap: 7px; }
            .store-logo { width: 36px; height: 36px; flex-basis: 36px; }
            .brand-name { font-size: .9rem; }
            .topbar-actions { gap: 7px; }
            .notification-button { width: 40px; height: 40px; }
            .nav-menu-toggle { min-height: 40px; gap: 6px; padding: 8px 10px; }
            main { margin-top: 22px; }
            .card, .order-card { padding: 16px; }
            .order-heading { grid-template-columns: minmax(0, 1fr); gap: 12px; }
            .order-status { justify-self: stretch; }
            .countdown-status { min-width: 0; align-items: flex-start; text-align: left; }
            .accept-form { justify-content: stretch; }
            .accept-button { width: 100%; }
        }
        @media (max-width: 380px) {
            .topbar { padding-right: 10px; padding-left: 10px; }
            .topbar-inner { gap: 6px; }
            .brand { gap: 6px; }
            .brand-name { font-size: .84rem; }
            .nav-menu-toggle { padding-right: 8px; padding-left: 8px; }
        }
        @media (max-width: 480px) {
            main { padding-right: 12px; padding-left: 12px; }
            .card, .order-card { padding: 14px; border-radius: 12px; }
            .items-wrap { overflow: visible; }
            .items-wrap table, .items-wrap tbody { display: block; width: 100%; }
            .items-wrap thead { display: none; }
            .items-wrap tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 2px 12px; margin-bottom: 10px; padding: 8px; border: 1px solid #e8eee9; border-radius: 9px; }
            .items-wrap td { display: flex; min-width: 0; flex-direction: column; gap: 2px; padding: 6px 4px; border: 0; overflow-wrap: anywhere; text-align: left; }
            .items-wrap td:first-child { grid-column: 1 / -1; }
            .items-wrap td::before { content: attr(data-label); color: #647168; font-size: .68rem; font-weight: 700; text-transform: uppercase; }
            .items-wrap td.amount { text-align: left; }
            .order-total { padding-right: 4px; padding-left: 4px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .notification-button.is-ringing svg { animation: none; }
        }
    </style>
</head>
<body>
<nav class="topbar" aria-label="Shop navigation">
    <div class="topbar-inner">
        <a class="brand" href="Dashboard.php">
            <?php if (!empty($shop['logo_url'])): ?>
                <img class="store-logo" src="<?= getOrdersEscape($shop['logo_url']) ?>" alt="">
            <?php else: ?>
                <span class="store-logo store-logo-fallback" aria-hidden="true">BD</span>
            <?php endif; ?>
            <span class="brand-name"><?= getOrdersEscape($shop['name']) ?> · Orders</span>
        </a>
        <div class="topbar-actions">
            <button type="button" class="notification-button is-muted" id="notification-button" aria-label="Enable order sound" title="Enable order sound" aria-pressed="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                    <path d="M10 21h4"></path>
                    <path class="sound-off-line" d="M4 4 20 20"></path>
                </svg>
                <span class="notification-count" id="notification-count" hidden>0</span>
            </button>
            <details class="nav-menu">
                <summary class="nav-menu-toggle" aria-label="Toggle shop navigation">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M4 6h16M4 12h16M4 18h16"></path>
                    </svg>
                    <span>Menu</span>
                </summary>
                <nav class="nav-menu-panel" aria-label="Shop navigation links">
                    <div class="account-details nav-menu-account" aria-label="Signed-in shopkeeper account">
                        <strong class="account-name"><?= getOrdersEscape($_SESSION['user_name'] ?? 'Shopkeeper') ?></strong>
                        <?php if (!empty($_SESSION['user_email'])): ?>
                            <span class="account-email"><?= getOrdersEscape($_SESSION['user_email']) ?></span>
                        <?php endif; ?>
                    </div>
                    <a class="nav-menu-link" href="get_orders.php?shop_id=<?= (int)$shop['id'] ?>" aria-current="page">Get the Orders</a>
                    <a class="nav-menu-link" href="orders_history.php?shop_id=<?= (int)$shop['id'] ?>">Orders History</a>
                    <a class="nav-menu-link" href="Dashboard.php?tab=dashboard">Dashboard</a>
                </nav>
            </details>
        </div>
    </div>
</nav>
<main>
    <p class="sound-help" id="sound-help" hidden role="status">The browser blocked automatic order sounds. Check this site's sound or autoplay settings.</p>
    <section
        class="push-alert-controls"
        data-shop-push
        data-shop-id="<?= (int)$shop['id'] ?>"
        data-csrf-token="<?= getOrdersEscape($_SESSION['shop_push_csrf']) ?>"
        data-vapid-public-key="<?= getOrdersEscape($pushVapidPublicKey) ?>"
        data-push-config-issues="<?= getOrdersEscape($pushConfigurationIssues) ?>"
        aria-label="Push order notifications"
    >
        <p data-push-status role="status" aria-live="polite">Checking notification settings...</p>
        <button type="button" data-push-enable hidden>Enable order notifications</button>
        <button type="button" data-push-disable hidden>Disable on this device</button>
    </section>
    <section
        class="availability-banner <?= $shopAvailable ? 'availability-active' : 'availability-inactive' ?>"
        id="shop-availability"
        aria-live="polite"
    >
        <span class="availability-indicator" aria-hidden="true"></span>
        <div>
            <strong id="shop-availability-label"><?= $shopAvailable ? 'Active' : 'Inactive' ?></strong>
            <p id="shop-availability-message"><?= getOrdersEscape($shopAvailabilityMessage) ?></p>
        </div>
    </section>
    <?php if ($successMessage !== ''): ?>
        <p class="notice notice-success" role="status"><?= getOrdersEscape($successMessage) ?></p>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
        <p class="notice notice-error" role="alert"><?= getOrdersEscape($errorMessage) ?></p>
    <?php endif; ?>
    <div id="orders-container">
        <?php if ($loadError !== ''): ?>
            <p class="notice notice-error" role="alert"><?= getOrdersEscape($loadError) ?></p>
        <?php else: ?>
            <?php renderShopOrderSections($orders, $csrfToken, (int)$shop['id'], $today); ?>
        <?php endif; ?>
    </div>
</main>
<script src="shop-push-notifications.js" defer></script>
<audio id="new-order-ringtone" src="../Ringtone/new_order.mp3" preload="auto" loop></audio>
<script>
    (function () {
        let pendingIds = <?= $pendingIdsJson ?>.map(String);
        const notificationButton = document.getElementById('notification-button');
        const notificationCount = document.getElementById('notification-count');
        const soundHelp = document.getElementById('sound-help');
        const ringtone = document.getElementById('new-order-ringtone');
        const ordersContainer = document.getElementById('orders-container');
        const shopAvailability = document.getElementById('shop-availability');
        const shopAvailabilityLabel = document.getElementById('shop-availability-label');
        const shopAvailabilityMessage = document.getElementById('shop-availability-message');
        const soundPreferenceKey = 'buddydukaan-order-sound-<?= (int)$shop['id'] ?>';
        let soundPlaybackBlocked = false;
        let soundEnabled = false;
        try {
            soundEnabled = window.localStorage.getItem(soundPreferenceKey) === 'enabled';
        } catch (error) {
            console.warn('Order sound preference could not be loaded:', error);
        }

        function formatCountdown(totalSeconds) {
            const hours = Math.floor(totalSeconds / 3600);
            const minutes = Math.floor((totalSeconds % 3600) / 60);
            const seconds = totalSeconds % 60;
            const twoDigits = function (value) {
                return String(value).padStart(2, '0');
            };
            return hours > 0
                ? twoDigits(hours) + ':' + twoDigits(minutes) + ':' + twoDigits(seconds)
                : twoDigits(minutes) + ':' + twoDigits(seconds);
        }

        function updateDeadlineTimers() {
            const now = Math.floor(Date.now() / 1000);
            document.querySelectorAll('[data-deadline-ts]').forEach(function (timer) {
                const remaining = Number(timer.dataset.deadlineTs) - now;
                const label = timer.querySelector('.deadline-label');
                const countdown = timer.querySelector('.deadline-countdown');
                if (remaining <= 0) {
                    timer.classList.add('deadline-overdue');
                    label.textContent = timer.dataset.overdueLabel;
                    countdown.textContent = 'Overdue by ' + formatCountdown(Math.abs(remaining));
                } else {
                    timer.classList.remove('deadline-overdue');
                    label.textContent = timer.dataset.activeLabel;
                    countdown.textContent = formatCountdown(remaining);
                }
            });
        }

        function updateShopAvailability(status) {
            const active = status && status.active === true;
            shopAvailability.classList.toggle('availability-active', active);
            shopAvailability.classList.toggle('availability-inactive', !active);
            shopAvailabilityLabel.textContent = active ? 'Active' : 'Inactive';
            shopAvailabilityMessage.textContent = status && typeof status.message === 'string'
                ? status.message
                : 'Store availability could not be verified. Products will not be listed until the connection is restored.';
        }

        function updatePendingState(ids) {
            notificationCount.textContent = String(ids.length);
            notificationCount.hidden = ids.length === 0;
            notificationButton.classList.toggle('is-ringing', soundEnabled && ids.length > 0);
            if (ids.length === 0) {
                ringtone.pause();
                ringtone.currentTime = 0;
                return;
            }
            if (soundEnabled && ringtone.paused) {
                playRingtone();
            }
        }

        function updateSoundToggle() {
            notificationButton.classList.toggle('is-muted', !soundEnabled);
            notificationButton.classList.toggle('is-ringing', soundEnabled && pendingIds.length > 0);
            notificationButton.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
            notificationButton.setAttribute(
                'aria-label',
                soundEnabled ? 'Mute order sound' : 'Enable order sound'
            );
            notificationButton.title = soundEnabled ? 'Mute order sound' : 'Enable order sound';
            notificationButton.querySelector('.sound-off-line').classList.toggle('is-hidden', soundEnabled);
        }

        function playRingtone() {
            ringtone.play().then(function () {
                soundPlaybackBlocked = false;
                soundHelp.hidden = true;
            }).catch(function (error) {
                console.warn('Order ringtone playback was blocked:', error);
                soundPlaybackBlocked = true;
                soundHelp.hidden = false;
            });
        }

        notificationButton.addEventListener('click', function () {
            if (!(soundEnabled && soundPlaybackBlocked)) {
                soundEnabled = !soundEnabled;
                try {
                    window.localStorage.setItem(soundPreferenceKey, soundEnabled ? 'enabled' : 'disabled');
                } catch (error) {
                    console.warn('Order sound preference could not be saved:', error);
                }
            }
            updateSoundToggle();
            if (!soundEnabled) {
                ringtone.pause();
                ringtone.currentTime = 0;
                soundHelp.hidden = true;
                return;
            }
            playRingtone();
            if (pendingIds.length === 0) {
                window.setTimeout(function () {
                    if (soundEnabled && pendingIds.length === 0) {
                        ringtone.pause();
                        ringtone.currentTime = 0;
                    }
                }, 1000);
            }
        });

        updateSoundToggle();
        updatePendingState(pendingIds);
        updateDeadlineTimers();
        window.setInterval(updateDeadlineTimers, 1000);
        async function refreshOrders() {
            try {
                const response = await fetch(
                    'get_orders.php?poll=1&shop_id=<?= (int)$shop['id'] ?>&include_orders_html=1&known_ids=' + encodeURIComponent(pendingIds.join(',')),
                    {
                        headers: { 'Accept': 'application/json' },
                        cache: 'no-store'
                    }
                );
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const data = await response.json();
                if (!data.success || !Array.isArray(data.pending_ids)) {
                    throw new Error(data.message || 'Invalid order update response');
                }
                updateShopAvailability(data.shop_availability);
                const updatedIds = data.pending_ids.map(String);
                if (updatedIds.join(',') !== pendingIds.join(',')) {
                    if (typeof data.orders_html !== 'string') {
                        window.location.reload();
                        return;
                    }
                    ordersContainer.innerHTML = data.orders_html;
                    pendingIds = updatedIds;
                    updatePendingState(updatedIds);
                } else {
                    updatePendingState(updatedIds);
                }
            } catch (error) {
                console.error('Live shop order refresh failed:', error);
                updateShopAvailability(null);
            }
        }

        ordersContainer.addEventListener('submit', async function (event) {
            const form = event.target.closest('.accept-form');
            if (!form) return;
            event.preventDefault();

            const button = form.querySelector('button[type="submit"]');
            const status = form.querySelector('.action-status');
            const originalLabel = button.textContent;
            button.disabled = true;
            button.textContent = 'Updating…';
            status.textContent = '';

            try {
                const response = await fetch(form.action || window.location.href, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new FormData(form),
                    cache: 'no-store'
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'The order could not be updated. Please try again.');
                }
                await refreshOrders();
            } catch (error) {
                status.textContent = error.message || 'The order could not be updated. Please try again.';
                button.disabled = false;
                button.textContent = originalLabel;
            }
        });

        window.setInterval(refreshOrders, 10000);
    }());
</script>
</body>
</html>
