<?php
require_once __DIR__ . '/../src/ShopSession.php';
require_once __DIR__ . '/../src/IndiaTime.php';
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
                       item.unit_price, item.packaging_charge, item.line_total,
                       feedback.rating AS feedback_rating,
                       feedback.comment AS feedback_comment
                FROM customer_order_shop_allocations AS allocation
                JOIN customer_orders AS orders ON orders.id = allocation.order_id
                JOIN customer_order_items AS item
                  ON item.order_id = orders.id AND item.shop_id = allocation.shop_id
                LEFT JOIN customer_order_feedback AS feedback
                  ON feedback.order_reference = orders.order_reference
                 AND feedback.recipient_type = 'shopkeeper'
                 AND feedback.shop_id = allocation.shop_id
                WHERE allocation.shop_id = ?";
        $parameters = [(int)$shop['id']];
        if ($fromDate !== null) {
            $sql .= " AND (orders.created_at AT TIME ZONE 'Asia/Kolkata')::date >= CAST(? AS DATE)";
            $parameters[] = $fromDate;
        }
        if ($toDate !== null) {
            $sql .= " AND (orders.created_at AT TIME ZONE 'Asia/Kolkata')::date <= CAST(? AS DATE)";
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
                    'feedback_rating' => $row['feedback_rating'] === null
                        ? null
                        : (int)$row['feedback_rating'],
                    'feedback_comment' => $row['feedback_comment'] === null
                        ? null
                        : (string)$row['feedback_comment'],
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
        @keyframes notification-ring {
            0%, 100% { transform: rotate(0); }
            10%, 30%, 50%, 70% { transform: rotate(12deg); }
            20%, 40%, 60%, 80% { transform: rotate(-12deg); }
            90% { transform: rotate(0); }
        }
        .notification-mode-picker { position: relative; flex: 0 0 auto; }
        .notification-button { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; border: 1px solid #d6e2d8; border-radius: 50%; background: #f8fbf8; color: var(--primary); cursor: pointer; }
        .notification-button.is-muted { color: #647168; }
        .notification-button:focus-visible { outline: 3px solid var(--primary-light); outline-offset: 2px; }
        .notification-button svg { width: 22px; height: 22px; }
        .notification-mode-options { position: absolute; top: calc(100% + 9px); right: 0; z-index: 6; width: min(290px, calc(100vw - 24px)); max-height: min(70vh, 520px); overflow-y: auto; overscroll-behavior: contain; padding: 12px; border: 1px solid #e1e9e2; border-radius: 12px; background: #fff; box-shadow: 0 10px 28px rgba(22, 50, 31, .15); }
        .notification-mode-options[hidden] { display: none; }
        .notification-mode-options h2 { margin: 0 0 8px; font-size: .95rem; }
        .notification-mode-list { display: grid; gap: 5px; }
        .notification-mode-option { display: flex; min-height: 44px; align-items: center; gap: 10px; padding: 8px; border: 1px solid transparent; border-radius: 8px; color: #263b2d; cursor: pointer; font-size: .88rem; font-weight: 650; }
        .notification-mode-option:hover, .notification-mode-option.is-selected { border-color: #b7dfc0; background: #effaf1; }
        .notification-mode-option:focus-within { outline: 3px solid var(--primary-light); outline-offset: 1px; }
        .notification-mode-option input { width: auto; min-height: 0; margin: 0; padding: 0; border: 0; border-radius: 0; accent-color: var(--primary); }
        .notification-mode-option svg { width: 22px; height: 22px; flex: 0 0 22px; color: var(--primary); }
        .notification-mode-note { margin: 9px 2px 0; color: #647168; font-size: .75rem; line-height: 1.45; }
        .sound-off-line.is-hidden { display: none; }
        .notification-button.is-muted .sound-off-line { stroke: #dc2626; }
        .notification-button.is-ringing { border-color: #fca5a5; background: #fff1f0; color: #b42318; box-shadow: 0 0 0 4px rgba(220, 38, 38, .1); }
        .notification-button.is-ringing svg { transform-origin: 50% 10%; animation: notification-ring .9s ease-in-out infinite; }
        .notification-count { position: absolute; top: -4px; right: -5px; min-width: 21px; padding: 3px 5px; border-radius: 999px; background: #dc2626; color: #fff; font-size: 11px; font-weight: 800; line-height: 1; }
        .notification-count[hidden] { display: none; }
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
        button:not(.notification-button), .button { display: inline-flex; align-items: center; justify-content: center; min-height: 42px; padding: 9px 14px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        button:not(.notification-button):hover, .button:hover { background: var(--primary-hover); }
        .notification-button:hover { background: var(--primary-light); }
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
        .customer-feedback { margin-top: 14px; padding: 12px 14px; border: 1px solid #cfe5d5; border-radius: 10px; background: #effaf1; }
        .customer-feedback strong { display: block; color: #17613a; font-size: .86rem; }
        .customer-feedback p { margin: 6px 0 0; color: #35443a; line-height: 1.45; white-space: pre-wrap; }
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
            .notification-button { width: 40px; height: 40px; }
            .notification-mode-options { position: fixed; top: calc(74px + env(safe-area-inset-top)); right: 12px; left: 12px; width: auto; max-height: calc(100dvh - 86px - env(safe-area-inset-top)); }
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
            .notification-button.is-ringing svg { animation: none; }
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
            <div class="notification-mode-picker" id="history-notification-mode-picker">
                <button type="button" class="notification-button" id="history-notification-button" aria-label="Choose order alert mode" title="Choose order alert mode" aria-haspopup="true" aria-expanded="false" aria-controls="history-notification-mode-options">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                        <path d="M10 21h4"></path>
                        <path class="sound-off-line" d="M4 4 20 20"></path>
                    </svg>
                    <span class="notification-count" id="history-notification-count" hidden>0</span>
                </button>
                <div class="notification-mode-options" id="history-notification-mode-options" hidden>
                    <h2>Order alert mode</h2>
                    <div class="notification-mode-list" role="radiogroup" aria-label="Choose sound and vibration">
                        <label class="notification-mode-option">
                            <input type="radio" name="history-order-alert-mode" value="sound-vibrate">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                                <path d="M10 21h4M2 7 0.8 5.8M22 7l1.2-1.2M2 13l-1.5-.5M22 13l1.5-.5"></path>
                            </svg>
                            <span>Sound + vibration</span>
                        </label>
                        <label class="notification-mode-option">
                            <input type="radio" name="history-order-alert-mode" value="sound">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                                <path d="M10 21h4M21 8a9 9 0 0 1 0 8"></path>
                            </svg>
                            <span>Sound only</span>
                        </label>
                        <label class="notification-mode-option">
                            <input type="radio" name="history-order-alert-mode" value="vibrate">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <rect x="7" y="3" width="10" height="18" rx="2"></rect>
                                <path d="M10 17h4M4 8v8M20 8v8M2 10v4M22 10v4"></path>
                            </svg>
                            <span>Vibration only</span>
                        </label>
                        <label class="notification-mode-option">
                            <input type="radio" name="history-order-alert-mode" value="silent">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9M10 21h4"></path>
                                <path d="m4 4 16 16"></path>
                            </svg>
                            <span>No sound or vibration</span>
                        </label>
                    </div>
                    <p class="notification-mode-note">When this page is closed, push uses the device notification sound rather than the custom ringtone. Vibration options depend on browser and device support.</p>
                </div>
            </div>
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
    <p class="sound-help" id="history-sound-help" hidden role="status">The browser blocked automatic order sounds. Check this site's sound or autoplay settings.</p>
    <p class="sound-help" id="history-vibration-help" hidden role="status">Vibration is not available in this browser or device.</p>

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
                                <p class="muted">Placed <?= orderHistoryEscape(IndiaTime::format($order['created_at'])) ?></p>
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
                        <?php if ($order['feedback_rating'] !== null): ?>
                            <aside class="customer-feedback" aria-label="Customer feedback">
                                <strong>Customer feedback · <?= (int)$order['feedback_rating'] ?>/5 ★</strong>
                                <?php if ($order['feedback_comment'] !== ''): ?>
                                    <p><?= orderHistoryEscape($order['feedback_comment']) ?></p>
                                <?php endif; ?>
                            </aside>
                        <?php endif; ?>
                        <div class="history-footer">
                            <span class="muted">
                                <?php if ($order['accepted_at'] !== null): ?>
                                    Accepted <?= orderHistoryEscape(IndiaTime::format($order['accepted_at'])) ?>
                                <?php else: ?>
                                    Not yet accepted
                                <?php endif; ?>
                                <?php if ($order['prepared_at'] !== null): ?>
                                    · Ready <?= orderHistoryEscape(IndiaTime::format($order['prepared_at'])) ?>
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
<script src="shop-push-notifications.js" defer></script>
<audio id="history-order-ringtone" src="../Ringtone/new_order.mp3" preload="auto" loop></audio>
    <script>
        (function () {
            const presenceUrl = 'get_orders.php?poll=1&shop_id=<?= (int)$shop['id'] ?>&known_ids=';
            const notificationButton = document.getElementById('history-notification-button');
            const notificationCount = document.getElementById('history-notification-count');
            const notificationModePicker = document.getElementById('history-notification-mode-picker');
            const notificationModeOptions = document.getElementById('history-notification-mode-options');
            const alertModeInputs = notificationModeOptions.querySelectorAll('input[name="history-order-alert-mode"]');
            const ringtone = document.getElementById('history-order-ringtone');
            const soundHelp = document.getElementById('history-sound-help');
            const vibrationHelp = document.getElementById('history-vibration-help');
            const shopId = <?= (int)$shop['id'] ?>;
            const soundPreferenceKey = 'buddydukaan-order-sound-' + shopId;
            const alertModePreferenceKey = 'buddydukaan-order-alert-mode-' + shopId;
            const alertModes = {
                'sound-vibrate': { label: 'Sound + vibration', sound: true, vibrate: true },
                sound: { label: 'Sound only', sound: true, vibrate: false },
                vibrate: { label: 'Vibration only', sound: false, vibrate: true },
                silent: { label: 'No sound or vibration', sound: false, vibrate: false }
            };
            let pendingIds = null;
            let alertMode = 'sound-vibrate';
            try {
                const savedAlertMode = window.localStorage.getItem(alertModePreferenceKey);
                if (Object.prototype.hasOwnProperty.call(alertModes, savedAlertMode)) {
                    alertMode = savedAlertMode;
                } else if (window.localStorage.getItem(soundPreferenceKey) === 'disabled') {
                    alertMode = 'silent';
                }
            } catch (error) {
                console.warn('Order alert preference could not be loaded:', error);
            }

            function stopRingtone() {
                ringtone.pause();
                ringtone.currentTime = 0;
                if (!alertModes[alertMode].sound) soundHelp.hidden = true;
            }

            function playRingtone() {
                ringtone.play().then(function () {
                    soundHelp.hidden = true;
                }).catch(function (error) {
                    console.warn('Order ringtone playback was blocked:', error);
                    soundHelp.hidden = false;
                });
            }

            function vibrateForOrder() {
                if (!alertModes[alertMode].vibrate) return;
                if (typeof navigator.vibrate !== 'function') {
                    vibrationHelp.hidden = false;
                    return;
                }
                vibrationHelp.hidden = navigator.vibrate([250, 100, 250]) !== false;
            }

            function updatePendingState(ids, shouldVibrate) {
                notificationCount.textContent = String(ids.length);
                notificationCount.hidden = ids.length === 0;
                notificationButton.classList.toggle('is-ringing', alertModes[alertMode].sound && ids.length > 0);
                if (ids.length === 0 || !alertModes[alertMode].sound) {
                    stopRingtone();
                } else if (ringtone.paused) {
                    playRingtone();
                }
                if (shouldVibrate && ids.length > 0) {
                    vibrateForOrder();
                }
            }

            function updateAlertModeUI() {
                const mode = alertModes[alertMode];
                notificationButton.classList.toggle('is-muted', !mode.sound);
                notificationButton.classList.toggle('is-ringing', mode.sound && pendingIds !== null && pendingIds.length > 0);
                notificationButton.setAttribute('aria-label', 'Order alert mode: ' + mode.label + '. Choose alert mode.');
                notificationButton.title = 'Order alert mode: ' + mode.label;
                notificationButton.querySelector('.sound-off-line').classList.toggle('is-hidden', mode.sound);
                vibrationHelp.hidden = !mode.vibrate || typeof navigator.vibrate === 'function';
                alertModeInputs.forEach(function (input) {
                    input.checked = input.value === alertMode;
                    input.closest('.notification-mode-option').classList.toggle('is-selected', input.checked);
                });
            }

            function setModeMenuOpen(open) {
                notificationModeOptions.hidden = !open;
                notificationButton.setAttribute('aria-expanded', open ? 'true' : 'false');
            }

            function persistAlertMode() {
                try {
                    window.localStorage.setItem(alertModePreferenceKey, alertMode);
                } catch (error) {
                    console.warn('Order alert preference could not be saved:', error);
                }
                window.dispatchEvent(new CustomEvent('buddydukaan:order-alert-mode-change', {
                    detail: { shopId: shopId, mode: alertMode }
                }));
            }

            function selectAlertMode(mode) {
                if (!Object.prototype.hasOwnProperty.call(alertModes, mode)) return;
                alertMode = mode;
                if (!alertModes[alertMode].vibrate && typeof navigator.vibrate === 'function') {
                    navigator.vibrate(0);
                }
                persistAlertMode();
                updateAlertModeUI();
                setModeMenuOpen(false);

                if (!alertModes[alertMode].sound) {
                    stopRingtone();
                } else if (pendingIds !== null && pendingIds.length > 0) {
                    playRingtone();
                }
                if (pendingIds !== null && pendingIds.length > 0 && alertModes[alertMode].vibrate) {
                    vibrateForOrder();
                }
            }

            notificationButton.addEventListener('click', function () {
                const willOpen = notificationModeOptions.hidden;
                setModeMenuOpen(willOpen);
                if (!willOpen) return;

                if (alertModes[alertMode].sound) {
                    playRingtone();
                    if (pendingIds === null || pendingIds.length === 0) {
                        window.setTimeout(function () {
                            if (alertModes[alertMode].sound && (pendingIds === null || pendingIds.length === 0)) {
                                stopRingtone();
                            }
                        }, 1000);
                    }
                }
            });

            notificationModeOptions.addEventListener('change', function (event) {
                const input = event.target.closest('input[name="history-order-alert-mode"]');
                if (input && input.checked) selectAlertMode(input.value);
            });
            document.addEventListener('click', function (event) {
                if (!notificationModePicker.contains(event.target)) setModeMenuOpen(false);
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !notificationModeOptions.hidden) {
                    setModeMenuOpen(false);
                    notificationButton.focus();
                }
            });

            updateAlertModeUI();
            persistAlertMode();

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
                    const previousIds = pendingIds === null ? [] : pendingIds;
                    const hasNewPendingOrder = updatedIds.some(function (id) {
                        return !previousIds.includes(id);
                    });
                    pendingIds = updatedIds;
                    updateAlertModeUI();
                    updatePendingState(updatedIds, hasNewPendingOrder);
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
