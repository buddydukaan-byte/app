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

function orderHistoryEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function orderHistoryParseDate($value)
{
    if (!is_string($value)) {
        return false;
    }
    if ($value === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        return false;
    }

    return $value;
}

function orderHistoryShopStatusLabel(string $status): string
{
    if ($status === 'pending') {
        return 'Waiting for acceptance';
    }
    if ($status === 'ready') {
        return 'Ready for delivery';
    }

    return ucfirst($status);
}

$userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);
$shopId = filter_var($_GET['shop_id'] ?? $_SESSION['current_shop_id'] ?? null, FILTER_VALIDATE_INT);
if ($userId === false || $userId < 1 || $shopId === false || $shopId < 1) {
    header('Location: Dashboard.php?tab=dashboard');
    exit;
}

$auth = new Auth();
$db = $auth->getDbConnection();
ShopThemeSettings::ensureSchema($db);
$shopStatement = $db->prepare(
    'SELECT id, name, logo_url, store_theme
     FROM shops
     WHERE id = ? AND user_id = ?'
);
$shopStatement->execute([(int)$shopId, (int)$userId]);
$shop = $shopStatement->fetch(PDO::FETCH_ASSOC);
if (!$shop) {
    http_response_code(404);
    exit('Store not found.');
}
$shopTheme = ShopThemeSettings::getOrDefault(
    isset($shop['store_theme']) ? (string)$shop['store_theme'] : null
);
if (empty($_SESSION['shop_push_csrf'])) {
    $_SESSION['shop_push_csrf'] = bin2hex(random_bytes(32));
}
$pushConfigurationStatus = ShopPushNotifications::configurationStatus();
$pushVapidPublicKey = $pushConfigurationStatus['configured']
    ? ShopPushNotifications::publicKey()
    : '';
$pushConfigurationIssues = implode(' ', $pushConfigurationStatus['issues']);

$presenceError = '';
try {
    ShopAvailability::recordHeartbeat($db, (int)$shop['id']);
} catch (Throwable $exception) {
    error_log('Shop availability could not be refreshed from order history: ' . $exception->getMessage());
    $presenceError = 'Store availability could not be refreshed. Return to Get the Orders and try again.';
}

$fromInput = $_GET['from_date'] ?? '';
$toInput = $_GET['to_date'] ?? '';
$orderIdInput = $_GET['order_id'] ?? '';
$fromDate = orderHistoryParseDate($fromInput);
$toDate = orderHistoryParseDate($toInput);
$orderIdSearch = is_string($orderIdInput) ? trim($orderIdInput) : '';
$filterError = '';
if ($fromDate === false || $toDate === false) {
    $filterError = 'Enter dates in the valid YYYY-MM-DD format.';
} elseif ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
    $filterError = 'The From date must be on or before the To date.';
} elseif (!is_string($orderIdInput) || strlen($orderIdSearch) > 100) {
    $filterError = 'Enter an order ID or reference no longer than 100 characters.';
}

if (!isset($_GET['shop_id'])) {
    $queryParameters = ['shop_id' => (int)$shop['id']];
    if (is_string($fromInput) && $fromInput !== '') {
        $queryParameters['from_date'] = $fromInput;
    }
    if (is_string($toInput) && $toInput !== '') {
        $queryParameters['to_date'] = $toInput;
    }
    if ($orderIdSearch !== '') {
        $queryParameters['order_id'] = $orderIdSearch;
    }
    header('Location: orders_history.php?' . http_build_query($queryParameters));
    exit;
}

$orders = [];
$loadError = '';
if ($filterError === '') {
    try {
        $sql = "SELECT allocation.id AS allocation_id, orders.id AS order_id,
                       orders.order_reference, orders.created_at, orders.status AS order_status,
                       allocation.shop_order_status, allocation.shop_accepted_at,
                       allocation.shop_prepared_at,
                       item.product_name, item.product_type, item.unit, item.quantity,
                       item.unit_price, item.packaging_charge, item.line_total
                FROM customer_order_shop_allocations AS allocation
                JOIN customer_orders AS orders ON orders.id = allocation.order_id
                JOIN customer_order_items AS item
                  ON item.order_id = orders.id AND item.shop_id = allocation.shop_id
                WHERE allocation.shop_id = ?";
        $parameters = [(int)$shop['id']];
        if ($fromDate !== null) {
            $sql .= ' AND orders.created_at::date >= CAST(? AS DATE)';
            $parameters[] = $fromDate;
        }
        if ($toDate !== null) {
            $sql .= ' AND orders.created_at::date <= CAST(? AS DATE)';
            $parameters[] = $toDate;
        }
        if ($orderIdSearch !== '') {
            $numericOrderId = filter_var($orderIdSearch, FILTER_VALIDATE_INT);
            if ($numericOrderId !== false && $numericOrderId > 0) {
                $sql .= ' AND (orders.id = ? OR LOWER(orders.order_reference) = LOWER(?))';
                $parameters[] = $numericOrderId;
                $parameters[] = $orderIdSearch;
            } else {
                $sql .= ' AND LOWER(orders.order_reference) = LOWER(?)';
                $parameters[] = $orderIdSearch;
            }
        }
        $sql .= ' ORDER BY orders.created_at DESC, orders.id DESC, item.id';

        $statement = $db->prepare($sql);
        $statement->execute($parameters);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $allocationId = (int)$row['allocation_id'];
            if (!isset($orders[$allocationId])) {
                $orders[$allocationId] = [
                    'order_id' => (int)$row['order_id'],
                    'reference' => (string)$row['order_reference'],
                    'created_at' => (string)$row['created_at'],
                    'order_status' => (string)$row['order_status'],
                    'shop_status' => (string)$row['shop_order_status'],
                    'accepted_at' => $row['shop_accepted_at'] === null
                        ? null
                        : (string)$row['shop_accepted_at'],
                    'prepared_at' => $row['shop_prepared_at'] === null
                        ? null
                        : (string)$row['shop_prepared_at'],
                    'items' => [],
                ];
            }
            $orders[$allocationId]['items'][] = [
                'name' => (string)$row['product_name'],
                'product_type' => (string)$row['product_type'],
                'unit' => (string)$row['unit'],
                'quantity' => (int)$row['quantity'],
                'unit_price' => (float)$row['unit_price'],
                'packaging_charge' => (float)$row['packaging_charge'],
                'line_total' => (float)$row['line_total'],
            ];
        }
        $orders = array_values($orders);
    } catch (Throwable $exception) {
        error_log('Shop order history could not be loaded: ' . $exception->getMessage());
        $loadError = 'Order history is temporarily unavailable. Please try again.';
    }
}

$fromValue = is_string($fromInput) ? $fromInput : '';
$toValue = is_string($toInput) ? $toInput : '';
$orderIdValue = is_string($orderIdInput) ? $orderIdInput : '';
?>
<!doctype html>
<html lang="en" data-theme="<?= orderHistoryEscape($shopTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <link rel="manifest" href="../site.webmanifest">
    <title>Orders History | BuddyDukaan</title>
    <style>
        :root { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; color-scheme: light; font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; color: #17211b; background: #f5f8f5; }
        [data-theme="ocean"] { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; }
        [data-theme="sunset"] { --primary: #ea580c; --primary-hover: #c2410c; --primary-light: #ffedd5; }
        [data-theme="forest"] { --primary: #16a34a; --primary-hover: #15803d; --primary-light: #dcfce7; }
        [data-theme="violet"] { --primary: #7c3aed; --primary-hover: #6d28d9; --primary-light: #f5f3ff; }
        [data-theme="rose"] { --primary: #e11d48; --primary-hover: #be123c; --primary-light: #fff1f2; }
        [data-theme="amber"] { --primary: #d97706; --primary-hover: #b45309; --primary-light: #fffbeb; }
        [data-theme="cyan"] { --primary: #0891b2; --primary-hover: #0e7490; --primary-light: #ecfeff; }
        [data-theme="indigo"] { --primary: #4f46e5; --primary-hover: #4338ca; --primary-light: #eef2ff; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; }
        a { color: var(--primary); font-weight: 650; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .topbar { position: sticky; top: 0; z-index: 3; background: #fff; border-bottom: 1px solid #e1e9e2; }
        .topbar-inner { display: flex; align-items: center; justify-content: space-between; gap: 12px; max-width: 1120px; min-height: 64px; margin: auto; padding: 10px 20px; }
        .brand { display: flex; min-width: 0; flex: 1 1 auto; align-items: center; gap: 9px; color: #173c28; font-weight: 800; }
        .store-logo { display: inline-flex; width: 40px; height: 40px; flex: 0 0 40px; align-items: center; justify-content: center; border: 1px solid #d6e2d8; border-radius: 9px; background: #f0f8f2; object-fit: cover; }
        .store-logo-fallback { color: #17613a; font-size: .76rem; font-weight: 850; }
        .brand-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .account-details { display: flex; min-width: 0; flex-direction: column; gap: 3px; line-height: 1.3; }
        .account-name { color: #263b2d; font-size: .86rem; font-weight: 750; overflow-wrap: anywhere; }
        .account-email { max-width: 100%; color: #647168; font-size: .78rem; overflow-wrap: anywhere; }
        .topbar-actions { display: flex; flex: 0 0 auto; align-items: center; gap: 10px; }
        .notification-toggle { position: relative; display: inline-flex; width: 44px; height: 44px; flex: 0 0 44px; align-items: center; justify-content: center; padding: 0; border: 1px solid #d6e2d8; border-radius: 50%; background: #f8fbf8; color: var(--primary); cursor: pointer; }
        .notification-toggle.is-muted { color: #647168; }
        .notification-toggle:focus-visible { outline: 3px solid var(--primary-light); outline-offset: 2px; }
        .notification-toggle svg { width: 22px; height: 22px; }
        .sound-off-line.is-hidden { display: none; }
        .notification-toggle.is-muted .sound-off-line { stroke: #dc2626; }
        .notification-toggle.is-ringing { border-color: #fca5a5; background: #fff1f0; color: #b42318; box-shadow: 0 0 0 4px rgba(220, 38, 38, .1); }
        .notification-toggle.is-ringing svg { transform-origin: 50% 10%; animation: notification-ring .9s ease-in-out infinite; }
        @keyframes notification-ring {
            0%, 100% { transform: rotate(0); }
            10%, 30%, 50%, 70% { transform: rotate(12deg); }
            20%, 40%, 60%, 80% { transform: rotate(-12deg); }
            90% { transform: rotate(0); }
        }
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
        main { max-width: 1120px; margin: 28px auto; padding: 0 18px 36px; }
        h1 { margin: 0 0 6px; font-size: 1.65rem; }
        .muted { color: #647168; }
        .card { margin-top: 18px; padding: 22px; background: #fff; border: 1px solid #e1e9e2; border-radius: 14px; box-shadow: 0 8px 26px rgba(22, 50, 31, .05); }
        .filter-form { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto auto; align-items: end; gap: 12px; }
        label { display: grid; gap: 6px; color: #35443a; font-size: .9rem; font-weight: 650; }
        input { width: 100%; min-height: 42px; padding: 9px 11px; border: 1px solid #ccd8ce; border-radius: 8px; font: inherit; }
        button, .button { display: inline-flex; align-items: center; justify-content: center; min-height: 42px; padding: 9px 14px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        button:hover, .button:hover { background: var(--primary-hover); }
        .notification-toggle:hover { background: var(--primary-light); }
        .button.secondary { border: 1px solid #d5e0d7; background: var(--primary-light); color: var(--primary); }
        .history-list { display: grid; gap: 14px; }
        .history-card { padding: 18px; border: 1px solid #e2eae3; border-radius: 12px; }
        .history-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
        .history-heading h2 { margin: 0 0 5px; font-size: 1.08rem; }
        .history-heading p { margin: 0; }
        .status-list { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 7px; }
        .status { display: inline-flex; padding: 5px 9px; border-radius: 999px; background: #f0f4f1; color: #35443a; font-size: .8rem; font-weight: 700; }
        .status-placed, .status-accepted { background: #e8f4eb; color: #17613a; }
        .status-cancelled { background: #fff0ef; color: #a42b24; }
        .status-delivered, .status-ready { background: #eaf1ff; color: #194d99; }
        .items { display: grid; gap: 8px; margin: 16px 0; padding: 0; list-style: none; }
        .item { display: flex; justify-content: space-between; gap: 14px; color: #35443a; }
        .item-detail { min-width: 0; overflow-wrap: anywhere; }
        .item-price { flex: 0 0 auto; text-align: right; }
        .history-footer { display: flex; justify-content: space-between; gap: 12px; padding-top: 12px; border-top: 1px solid #e8eee9; }
        .notice { margin: 16px 0 0; padding: 12px 14px; border-radius: 9px; background: #fff0ef; color: #a42b24; }
        .sound-help { margin: 0; color: #647168; font-size: .82rem; }
        .push-alert-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 16px 0; padding: 13px 15px; border: 1px solid #d6e2d8; border-radius: 10px; background: #fff; }
        .push-alert-controls p { flex: 1 1 240px; margin: 0; color: #526357; font-size: .86rem; }
        .push-alert-controls button { padding: 9px 13px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        .push-alert-controls button:hover { background: var(--primary-hover); }
        .push-alert-controls button:disabled { opacity: .65; cursor: wait; }
        .push-alert-controls [hidden] { display: none; }
        .empty { padding: 18px; border-radius: 10px; background: #f8fbf8; color: #647168; }
        @media (max-width: 700px) {
            .topbar-inner { gap: 8px; padding: 10px 12px; }
            .brand { gap: 7px; }
            .store-logo { width: 36px; height: 36px; flex-basis: 36px; }
            .brand-name { font-size: .9rem; }
            .topbar-actions { gap: 7px; }
            .notification-toggle { width: 40px; height: 40px; flex-basis: 40px; }
            .nav-menu-toggle { min-height: 40px; gap: 6px; padding: 8px 10px; }
            main { margin-top: 20px; padding: 0 12px 24px; }
            .card { padding: 16px; }
            .filter-form { grid-template-columns: 1fr 1fr; }
            .filter-form button, .filter-form .button { width: 100%; }
            .history-heading { flex-direction: column; }
            .status-list { justify-content: flex-start; }
        }
        @media (max-width: 380px) {
            .topbar-inner { gap: 6px; padding-right: 10px; padding-left: 10px; }
            .brand { gap: 6px; }
            .brand-name { font-size: .84rem; }
            .nav-menu-toggle { padding-right: 8px; padding-left: 8px; }
        }
        @media (max-width: 420px) {
            .filter-form { grid-template-columns: 1fr; }
            .item { align-items: flex-start; flex-direction: column; gap: 2px; }
            .item-price { text-align: left; }
            .history-footer { align-items: flex-start; flex-direction: column; }
        }
        @media (prefers-reduced-motion: reduce) {
            .notification-toggle.is-ringing svg { animation: none; }
        }
    </style>
</head>
<body>
<nav class="topbar" aria-label="Shop navigation">
    <div class="topbar-inner">
        <a class="brand" href="Dashboard.php">
            <?php if (!empty($shop['logo_url'])): ?>
                <img class="store-logo" src="<?= orderHistoryEscape($shop['logo_url']) ?>" alt="">
            <?php else: ?>
                <span class="store-logo store-logo-fallback" aria-hidden="true">BD</span>
            <?php endif; ?>
            <span class="brand-name"><?= orderHistoryEscape($shop['name']) ?> · Orders History</span>
        </a>
        <div class="topbar-actions">
            <button type="button" class="notification-toggle is-muted" id="history-sound-toggle" aria-label="Enable order sound" title="Enable order sound" aria-pressed="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                    <path d="M10 21h4"></path>
                    <path class="sound-off-line" d="M4 4 20 20"></path>
                </svg>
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
                        <strong class="account-name"><?= orderHistoryEscape($_SESSION['user_name'] ?? 'Shopkeeper') ?></strong>
                        <?php if (!empty($_SESSION['user_email'])): ?>
                            <span class="account-email"><?= orderHistoryEscape($_SESSION['user_email']) ?></span>
                        <?php endif; ?>
                    </div>
                    <a class="nav-menu-link" href="get_orders.php?shop_id=<?= (int)$shop['id'] ?>">Get the Orders</a>
                    <a class="nav-menu-link" href="orders_history.php?shop_id=<?= (int)$shop['id'] ?>" aria-current="page">Orders History</a>
                    <a class="nav-menu-link" href="Dashboard.php?tab=dashboard">Dashboard</a>
                </nav>
            </details>
        </div>
    </div>
</nav>
<main>
    <h1>Orders History</h1>
    <p class="muted">All orders for <?= orderHistoryEscape($shop['name']) ?>, filtered by order placement date.</p>
    <?php if ($presenceError !== ''): ?>
        <p class="notice" role="alert"><?= orderHistoryEscape($presenceError) ?></p>
    <?php endif; ?>
    <section
        class="push-alert-controls"
        data-shop-push
        data-shop-id="<?= (int)$shop['id'] ?>"
        data-csrf-token="<?= orderHistoryEscape($_SESSION['shop_push_csrf']) ?>"
        data-vapid-public-key="<?= orderHistoryEscape($pushVapidPublicKey) ?>"
        data-push-config-issues="<?= orderHistoryEscape($pushConfigurationIssues) ?>"
        aria-label="Push order notifications"
    >
        <p data-push-status role="status" aria-live="polite">Checking notification settings...</p>
        <button type="button" data-push-enable hidden>Enable order notifications</button>
        <button type="button" data-push-disable hidden>Disable on this device</button>
    </section>
    <p class="notice" id="history-sound-help" hidden role="status">The browser blocked automatic order sounds. Check this site's sound or autoplay settings.</p>

    <section class="card">
        <form class="filter-form" method="get" action="orders_history.php">
            <input type="hidden" name="shop_id" value="<?= (int)$shop['id'] ?>">
            <label>
                From date
                <input type="date" name="from_date" value="<?= orderHistoryEscape($fromValue) ?>">
            </label>
            <label>
                To date
                <input type="date" name="to_date" value="<?= orderHistoryEscape($toValue) ?>">
            </label>
            <label>
                Order ID or reference
                <input type="text" name="order_id" maxlength="100" value="<?= orderHistoryEscape($orderIdValue) ?>" placeholder="Enter order ID or reference">
            </label>
            <button type="submit">Filter orders</button>
            <a class="button secondary" href="orders_history.php?shop_id=<?= (int)$shop['id'] ?>">Clear filter</a>
        </form>
        <?php if ($filterError !== ''): ?>
            <p class="notice" role="alert"><?= orderHistoryEscape($filterError) ?></p>
        <?php elseif ($loadError !== ''): ?>
            <p class="notice" role="alert"><?= orderHistoryEscape($loadError) ?></p>
        <?php endif; ?>
    </section>

    <section class="card" aria-label="Order history">
        <?php if ($filterError !== '' || $loadError !== ''): ?>
            <p class="empty">Orders could not be displayed for this filter.</p>
        <?php elseif ($orders === []): ?>
            <p class="empty">No orders match the selected date range.</p>
        <?php else: ?>
            <div class="history-list">
                <?php foreach ($orders as $order): ?>
                    <?php
                    $orderTotal = array_sum(array_column($order['items'], 'line_total'));
                    $orderStatus = strtolower($order['order_status']);
                    $shopStatus = strtolower($order['shop_status']);
                    ?>
                    <article class="history-card">
                        <div class="history-heading">
                            <div>
                                <h2><?= orderHistoryEscape($order['reference']) ?></h2>
                                <p class="muted">Order ID: <?= (int)$order['order_id'] ?></p>
                                <p class="muted">Placed <?= orderHistoryEscape(date('M j, Y, g:i A', strtotime($order['created_at']))) ?></p>
                            </div>
                            <div class="status-list">
                                <span class="status status-<?= orderHistoryEscape($orderStatus) ?>">
                                    Order: <?= orderHistoryEscape(ucfirst($orderStatus)) ?>
                                </span>
                                <span class="status status-<?= orderHistoryEscape($shopStatus) ?>">
                                    Store: <?= orderHistoryEscape(orderHistoryShopStatusLabel($shopStatus)) ?>
                                </span>
                            </div>
                        </div>
                        <ul class="items">
                            <?php foreach ($order['items'] as $item): ?>
                                <?php
                                $productName = $item['name'];
                                if ($item['product_type'] !== '') {
                                    $productName .= ' · ' . $item['product_type'];
                                }
                                ?>
                                <li class="item">
                                    <span class="item-detail">
                                        <?= orderHistoryEscape($productName) ?>
                                        · <?= (int)$item['quantity'] ?> <?= orderHistoryEscape($item['unit']) ?>
                                    </span>
                                    <span class="item-price">₹<?= number_format($item['line_total'], 2) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <div class="history-footer">
                            <span class="muted">
                                <?php if ($order['accepted_at'] !== null): ?>
                                    Accepted <?= orderHistoryEscape(date('M j, Y, g:i A', strtotime($order['accepted_at']))) ?>
                                <?php else: ?>
                                    Not yet accepted
                                <?php endif; ?>
                                <?php if ($order['prepared_at'] !== null): ?>
                                    · Ready <?= orderHistoryEscape(date('M j, Y, g:i A', strtotime($order['prepared_at']))) ?>
                                <?php endif; ?>
                            </span>
                            <strong>Items total ₹<?= number_format($orderTotal, 2) ?></strong>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
<p class="sound-help" id="history-sound-help" hidden role="status">The browser blocked order sound playback.</p>
<script src="shop-push-notifications.js" defer></script>
<audio id="history-order-ringtone" src="../Ringtone/new_order.mp3" preload="auto" loop></audio>
    <script>
        (function () {
            const presenceUrl = 'get_orders.php?poll=1&shop_id=<?= (int)$shop['id'] ?>&known_ids=';
            const ringtone = document.getElementById('history-order-ringtone');
            const soundHelp = document.getElementById('history-sound-help');
            const soundToggle = document.getElementById('history-sound-toggle');
            const soundPreferenceKey = 'buddydukaan-order-sound-<?= (int)$shop['id'] ?>';
            let pendingIds = null;
            let soundPlaybackBlocked = false;
            let soundEnabled = false;
            try {
                soundEnabled = window.localStorage.getItem(soundPreferenceKey) === 'enabled';
            } catch (error) {
                console.warn('Order sound preference could not be loaded:', error);
            }

            function updateSoundToggle() {
                soundToggle.classList.toggle('is-muted', !soundEnabled);
                soundToggle.classList.toggle('is-ringing', soundEnabled && pendingIds !== null && pendingIds.length > 0);
                soundToggle.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
                soundToggle.setAttribute('aria-label', soundEnabled ? 'Mute order sound' : 'Enable order sound');
                soundToggle.title = soundEnabled ? 'Mute order sound' : 'Enable order sound';
                soundToggle.querySelector('.sound-off-line').classList.toggle('is-hidden', soundEnabled);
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

            soundToggle.addEventListener('click', function () {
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
                if (pendingIds === null || pendingIds.length === 0) {
                    window.setTimeout(function () {
                        if (soundEnabled && (pendingIds === null || pendingIds.length === 0)) {
                            ringtone.pause();
                            ringtone.currentTime = 0;
                        }
                    }, 1000);
                }
            });

            updateSoundToggle();

            async function refreshStorePresence() {
                try {
                    const knownIds = pendingIds === null ? '' : pendingIds.join(',');
                    const response = await fetch(presenceUrl + encodeURIComponent(knownIds), {
                        headers: { 'Accept': 'application/json' },
                        cache: 'no-store'
                    });
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    const data = await response.json();
                    if (!data.success) {
                        throw new Error(data.message || 'Store presence could not be refreshed');
                    }
                    if (!Array.isArray(data.pending_ids)) {
                        throw new Error('Pending order status could not be refreshed');
                    }
                    const updatedIds = data.pending_ids.map(String);
                    pendingIds = updatedIds;
                    updateSoundToggle();
                    if (pendingIds.length === 0) {
                        ringtone.pause();
                        ringtone.currentTime = 0;
                    } else if (soundEnabled && ringtone.paused) {
                        playRingtone();
                    }
                } catch (error) {
                    console.error('Store presence refresh from order history failed:', error);
                }
            }

            refreshStorePresence();
            window.setInterval(refreshStorePresence, 10000);
        }());
    </script>
</body>
</html>
