<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/GoogleDriveFileLink.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

function inventoryEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function inventoryRespondJson(int $status, array $response): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$wantsJsonResponse = isset($_SERVER['HTTP_ACCEPT'])
    && is_string($_SERVER['HTTP_ACCEPT'])
    && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;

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
if (empty($_SESSION['inventory_csrf'])) {
    $_SESSION['inventory_csrf'] = bin2hex(random_bytes(32));
}

$notice = '';
$noticeType = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken)
        || !hash_equals((string)$_SESSION['inventory_csrf'], $submittedToken)) {
        if ($wantsJsonResponse) {
            inventoryRespondJson(403, [
                'success' => false,
                'message' => 'Your session token has expired. Refresh this page and try again.',
            ]);
        }
        http_response_code(403);
        $notice = 'Your session token has expired. Refresh this page and try again.';
        $noticeType = 'error';
    } else {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $stock = filter_var($_POST['stock_quantity'] ?? null, FILTER_VALIDATE_INT);
        if ($productId === false || $productId < 1 || $stock === false || $stock < 0 || $stock > 2147483647) {
            if ($wantsJsonResponse) {
                inventoryRespondJson(422, [
                    'success' => false,
                    'message' => 'Enter a valid product and a stock quantity between 0 and 2,147,483,647.',
                ]);
            }
            http_response_code(422);
            $notice = 'Enter a valid product and a stock quantity between 0 and 2,147,483,647.';
            $noticeType = 'error';
        } else {
            try {
                $db->beginTransaction();
                $productStatement = $db->prepare(
                    'SELECT id
                     FROM products
                     WHERE id = ? AND shop_id = ? AND user_id = ? AND is_active = TRUE
                     FOR UPDATE'
                );
                $productStatement->execute([(int)$productId, (int)$shop['id'], (int)$userId]);
                if (!$productStatement->fetchColumn()) {
                    $db->rollBack();
                    if ($wantsJsonResponse) {
                        inventoryRespondJson(404, [
                            'success' => false,
                            'message' => 'That product is no longer available in this store.',
                        ]);
                    }
                    http_response_code(404);
                    $notice = 'That product is no longer available in this store.';
                    $noticeType = 'error';
                } else {
                    $updateStatement = $db->prepare(
                        'UPDATE products
                         SET stock_quantity = ?, updated_at = NOW()
                         WHERE id = ? AND shop_id = ? AND user_id = ? AND is_active = TRUE'
                    );
                    $updateStatement->execute([
                        (int)$stock,
                        (int)$productId,
                        (int)$shop['id'],
                        (int)$userId,
                    ]);
                    if (!$db->commit()) {
                        throw new RuntimeException('Inventory update transaction was not committed.');
                    }
                    if ($wantsJsonResponse) {
                        inventoryRespondJson(200, [
                            'success' => true,
                            'message' => 'Inventory updated.',
                            'product_id' => (int)$productId,
                            'stock_quantity' => (int)$stock,
                        ]);
                    }
                    header('Location: inventory.php?shop_id=' . (int)$shop['id'] . '&updated=1');
                    exit;
                }
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('Store inventory could not be updated: ' . $exception->getMessage());
                if ($wantsJsonResponse) {
                    inventoryRespondJson(500, [
                        'success' => false,
                        'message' => 'The inventory update failed. Please try again.',
                    ]);
                }
                http_response_code(500);
                $notice = 'The inventory update failed. Please try again.';
                $noticeType = 'error';
            }
        }
    }
}
if (isset($_GET['updated']) && $_GET['updated'] === '1') {
    $notice = 'Inventory updated.';
}

$productsStatement = $db->prepare(
    'SELECT id, name, category, product_type, stock_quantity, unit, images
     FROM products
     WHERE shop_id = ? AND user_id = ? AND is_active = TRUE
     ORDER BY LOWER(name), LOWER(product_type), id'
);
$productsStatement->execute([(int)$shop['id'], (int)$userId]);
$products = $productsStatement->fetchAll(PDO::FETCH_ASSOC);
$inStockCount = 0;
$outOfStockCount = 0;
foreach ($products as $product) {
    if ((int)$product['stock_quantity'] > 0) {
        $inStockCount++;
    } else {
        $outOfStockCount++;
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= inventoryEscape($shopTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0284c7">
    <title>Inventory Management | <?= inventoryEscape($shop['name']) ?></title>
    <style>
        :root { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; --text: #17211b; --muted: #647168; --border: #e1e9e2; font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--text); background: #f4f7f6; }
        [data-theme="ocean"] { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; }
        [data-theme="sunset"] { --primary: #ea580c; --primary-hover: #c2410c; --primary-light: #ffedd5; }
        [data-theme="forest"] { --primary: #16a34a; --primary-hover: #15803d; --primary-light: #dcfce7; }
        [data-theme="violet"] { --primary: #7c3aed; --primary-hover: #6d28d9; --primary-light: #f5f3ff; }
        [data-theme="rose"] { --primary: #e11d48; --primary-hover: #be123c; --primary-light: #fff1f2; }
        [data-theme="amber"] { --primary: #d97706; --primary-hover: #b45309; --primary-light: #fffbeb; }
        [data-theme="cyan"] { --primary: #0891b2; --primary-hover: #0e7490; --primary-light: #ecfeff; }
        [data-theme="indigo"] { --primary: #4f46e5; --primary-hover: #4338ca; --primary-light: #eef2ff; }
        * { box-sizing: border-box; }
        body { min-width: 320px; min-height: 100vh; margin: 0; }
        button, input, select { font: inherit; }
        .topbar { position: sticky; top: 0; z-index: 2; padding: 12px max(18px, calc((100% - 1120px) / 2)); border-bottom: 1px solid var(--border); background: rgba(255,255,255,.96); backdrop-filter: blur(12px); }
        .topbar-inner { max-width: 1120px; min-height: 44px; margin: auto; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .brand { display: flex; min-width: 0; align-items: center; gap: 10px; color: var(--text); font-weight: 750; text-decoration: none; }
        .store-logo { display: inline-flex; width: 42px; height: 42px; flex: 0 0 42px; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 12px; background: #f0f8f2; object-fit: cover; }
        .brand-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .nav-menu { position: relative; }
        .nav-menu summary { list-style: none; }
        .nav-menu summary::-webkit-details-marker { display: none; }
        .nav-menu-toggle { display: inline-flex; min-height: 44px; align-items: center; gap: 8px; padding: 9px 13px; border: 1px solid var(--border); border-radius: 11px; background: #fff; color: var(--primary); font-weight: 700; cursor: pointer; }
        .nav-menu-toggle svg { width: 18px; height: 18px; }
        .nav-menu-panel { position: absolute; top: calc(100% + 9px); right: 0; z-index: 5; display: none; width: min(250px, calc(100vw - 28px)); padding: 9px; border: 1px solid var(--border); border-radius: 13px; background: #fff; box-shadow: 0 12px 32px rgba(22, 50, 31, .14); }
        .nav-menu[open] .nav-menu-panel { display: flex; flex-direction: column; gap: 3px; }
        .nav-menu-link { display: block; padding: 11px; border-radius: 9px; color: var(--primary); font-weight: 650; text-decoration: none; }
        .nav-menu-link:hover, .nav-menu-link:focus-visible, .nav-menu-link[aria-current="page"] { background: var(--primary-light); }
        main { max-width: 1120px; margin: 34px auto 56px; padding: 0 20px; }
        h1, p { margin-top: 0; }
        .page-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 18px; margin-bottom: 24px; }
        .eyebrow { margin-bottom: 7px; color: var(--primary); font-size: .76rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
        h1 { margin-bottom: 7px; font-size: clamp(1.7rem, 3vw, 2.15rem); letter-spacing: -.035em; }
        .page-description { max-width: 650px; margin-bottom: 0; color: var(--muted); line-height: 1.55; }
        .store-context { flex: 0 0 auto; padding: 9px 12px; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: #425247; font-size: .83rem; font-weight: 700; }
        .summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 13px; margin: 0 0 22px; }
        .summary-card { display: flex; min-width: 0; align-items: center; gap: 13px; padding: 17px 18px; border: 1px solid var(--border); border-radius: 15px; background: #fff; box-shadow: 0 3px 12px rgba(25, 50, 32, .035); }
        .summary-icon { display: grid; width: 42px; height: 42px; flex: 0 0 42px; place-items: center; border-radius: 12px; background: var(--primary-light); color: var(--primary); font-size: 1.08rem; font-weight: 850; }
        .summary-card:nth-child(2) .summary-icon { background: #e8f4eb; color: #17613a; }
        .summary-card:nth-child(3) .summary-icon { background: #fff1df; color: #9a4f00; }
        .summary-copy { display: grid; min-width: 0; gap: 2px; }
        .summary-label { color: var(--muted); font-size: .78rem; font-weight: 650; }
        .summary-value { color: var(--text); font-size: 1.3rem; font-weight: 850; font-variant-numeric: tabular-nums; }
        .notice { margin: 0 0 18px; padding: 14px 16px; border: 1px solid #b7dfc0; border-radius: 12px; background: #effaf1; color: #17613a; font-weight: 650; }
        .notice-error { border-color: #f2c5c2; background: #fff3f2; color: #9f2822; }
        .toast-region { position: fixed; right: max(20px, env(safe-area-inset-right)); bottom: max(20px, env(safe-area-inset-bottom)); z-index: 20; display: flex; width: min(390px, calc(100vw - 32px)); align-items: center; gap: 12px; padding: 14px 15px; border: 1px solid #b7dfc0; border-radius: 14px; background: #fff; box-shadow: 0 14px 40px rgba(20, 42, 27, .2); color: #17613a; animation: toast-enter .2s ease-out; }
        .toast-region[data-type="error"] { border-color: #f2c5c2; color: #9f2822; }
        .toast-icon { display: grid; width: 30px; height: 30px; flex: 0 0 30px; place-items: center; border-radius: 50%; background: #e8f4eb; font-weight: 850; }
        .toast-region[data-type="error"] .toast-icon { background: #fff0ef; }
        .toast-message { flex: 1; margin: 0; font-size: .9rem; font-weight: 700; line-height: 1.4; }
        .toast-dismiss { display: grid; width: 32px; height: 32px; flex: 0 0 32px; place-items: center; border: 0; border-radius: 8px; background: transparent; color: inherit; font-size: 1.25rem; cursor: pointer; }
        .toast-dismiss:hover { background: rgba(100, 113, 104, .1); }
        @keyframes toast-enter { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
        .inventory-panel { padding: 18px; border: 1px solid var(--border); border-radius: 17px; background: #fff; box-shadow: 0 5px 22px rgba(25, 50, 32, .045); }
        .toolbar { display: grid; grid-template-columns: minmax(0, 1fr) 190px auto; align-items: end; gap: 12px; margin-bottom: 17px; }
        .field-label { display: block; margin-bottom: 6px; color: #415047; font-size: .77rem; font-weight: 750; }
        .search-field, .filter-field { width: 100%; min-height: 46px; padding: 10px 13px; border: 1px solid #d8e2da; border-radius: 11px; outline: none; background: #fff; color: var(--text); transition: border-color .16s ease, box-shadow .16s ease; }
        .search-field:focus, .filter-field:focus, .stock-input:focus { border-color: var(--primary); box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary) 16%, transparent); }
        .result-count { padding: 0 2px 12px; color: var(--muted); font-size: .8rem; text-align: right; white-space: nowrap; }
        .product-list { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 390px), 1fr)); align-items: stretch; gap: 13px; }
        .product-card { display: flex; min-width: 0; flex-direction: column; gap: 17px; padding: 16px; border: 1px solid var(--border); border-radius: 15px; background: linear-gradient(145deg, #fff, #fcfdfc); transition: border-color .18s ease, box-shadow .18s ease, transform .18s ease; }
        .product-card:hover { transform: translateY(-1px); border-color: #cbd9ce; box-shadow: 0 8px 22px rgba(25, 50, 32, .07); }
        .product-overview { display: grid; grid-template-columns: 70px minmax(0, 1fr); align-items: center; gap: 13px; min-width: 0; }
        .product-image, .image-placeholder { width: 70px; height: 70px; border: 1px solid #edf1ed; border-radius: 13px; object-fit: cover; background: #f3f6f3; }
        .image-placeholder { display: grid; place-items: center; padding: 5px; color: #849187; font-size: .7rem; text-align: center; }
        .product-info { min-width: 0; }
        .product-category { display: inline-block; max-width: 100%; margin-bottom: 5px; overflow: hidden; color: var(--primary); font-size: .7rem; font-weight: 800; letter-spacing: .06em; text-overflow: ellipsis; text-transform: uppercase; white-space: nowrap; }
        .product-name { margin: 0 0 3px; font-size: 1rem; font-weight: 780; line-height: 1.35; overflow-wrap: anywhere; }
        .product-meta { margin: 0; color: var(--muted); font-size: .81rem; line-height: 1.4; overflow-wrap: anywhere; }
        .stock-state { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 4px 9px; border-radius: 999px; background: #e8f4eb; color: #17613a; font-size: .72rem; font-weight: 750; }
        .stock-state::before { width: 7px; height: 7px; border-radius: 50%; background: currentColor; content: ""; }
        .stock-state-out { background: #fff0ef; color: #a42b24; }
        .stock-form { display: grid; grid-template-columns: minmax(0, 1fr); gap: 8px; margin-top: auto; padding-top: 13px; border-top: 1px solid #edf1ed; }
        .stock-heading { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; color: #425047; font-size: .78rem; font-weight: 750; }
        .stock-unit { color: var(--muted); font-size: .75rem; font-weight: 550; }
        .stock-controls { display: grid; grid-template-columns: 42px minmax(70px, 1fr) 42px; gap: 8px; }
        .stock-step { min-height: 44px; border: 1px solid #d8e2da; border-radius: 10px; background: #fff; color: #314238; font-size: 1.08rem; font-weight: 750; cursor: pointer; transition: background .15s ease, border-color .15s ease, transform .15s ease; }
        .stock-step:hover:not(:disabled) { border-color: #b7c9ba; background: #f5f8f5; }
        .stock-step:active:not(:disabled) { transform: scale(.98); }
        .stock-step:disabled { opacity: .42; cursor: not-allowed; }
        .stock-input { width: 100%; min-width: 0; min-height: 44px; padding: 8px 10px; border: 1px solid #d8e2da; border-radius: 10px; outline: none; background: #fff; color: var(--text); font-size: 1rem; font-weight: 750; text-align: center; font-variant-numeric: tabular-nums; }
        .save-hint { min-height: 16px; margin: 0; color: var(--muted); font-size: .72rem; }
        .empty { grid-column: 1 / -1; padding: 28px 18px; border: 1px dashed #cbd9ce; border-radius: 13px; background: #f9fbf9; color: var(--muted); text-align: center; }
        [hidden] { display: none !important; }
        button:focus-visible, a:focus-visible { outline: 3px solid color-mix(in srgb, var(--primary) 35%, transparent); outline-offset: 2px; }
        @media (max-width: 760px) {
            main { margin-top: 24px; padding-right: 16px; padding-left: 16px; }
            .page-heading { align-items: flex-start; flex-direction: column; gap: 10px; }
            .store-context { padding: 7px 10px; }
            .toolbar { grid-template-columns: minmax(0, 1fr) 175px; }
            .result-count { grid-column: 1 / -1; padding: 0; text-align: left; }
            .product-list { grid-template-columns: repeat(auto-fit, minmax(min(100%, 330px), 1fr)); }
        }
        @media (max-width: 540px) {
            .topbar { padding-right: 12px; padding-left: 12px; }
            .brand { gap: 8px; }
            .store-logo { width: 38px; height: 38px; flex-basis: 38px; }
            .brand-name { font-size: .9rem; }
            .nav-menu-toggle { min-height: 42px; padding: 8px 10px; }
            main { margin-top: 20px; padding-right: 12px; padding-left: 12px; }
            .summary { gap: 8px; margin-bottom: 16px; }
            .summary-card { align-items: flex-start; flex-direction: column; gap: 8px; padding: 12px 10px; border-radius: 13px; }
            .summary-icon { width: 34px; height: 34px; flex-basis: 34px; border-radius: 10px; font-size: .95rem; }
            .summary-label { font-size: .68rem; line-height: 1.25; }
            .summary-value { font-size: 1.15rem; }
            .inventory-panel { padding: 12px; border-radius: 15px; }
            .toolbar { grid-template-columns: minmax(0, 1fr); gap: 10px; margin-bottom: 13px; }
            .result-count { grid-column: auto; }
            .product-list { grid-template-columns: minmax(0, 1fr); gap: 10px; }
            .product-card { gap: 13px; padding: 13px; border-radius: 13px; }
            .product-overview { grid-template-columns: 60px minmax(0, 1fr); gap: 11px; }
            .product-image, .image-placeholder { width: 60px; height: 60px; border-radius: 11px; }
            .stock-controls { grid-template-columns: 40px minmax(60px, 1fr) 40px; gap: 7px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .toast-region { animation: none; }
        }
    </style>
</head>
<body>
<nav class="topbar" aria-label="Shop navigation">
    <div class="topbar-inner">
        <a class="brand" href="get_orders.php?shop_id=<?= (int)$shop['id'] ?>">
            <?php if (!empty($shop['logo_url'])): ?>
                <img class="store-logo" src="<?= inventoryEscape($shop['logo_url']) ?>" alt="">
            <?php else: ?>
                <span class="store-logo" aria-hidden="true">BD</span>
            <?php endif; ?>
            <span class="brand-name"><?= inventoryEscape($shop['name']) ?> · Inventory</span>
        </a>
        <details class="nav-menu">
            <summary class="nav-menu-toggle" aria-label="Toggle shop navigation">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"></path></svg>
                <span>Menu</span>
            </summary>
            <nav class="nav-menu-panel" aria-label="Shop navigation links">
                <a class="nav-menu-link" href="get_orders.php?shop_id=<?= (int)$shop['id'] ?>">Get the Orders</a>
                <a class="nav-menu-link" href="orders_history.php?shop_id=<?= (int)$shop['id'] ?>">Orders History</a>
                <a class="nav-menu-link" href="inventory.php?shop_id=<?= (int)$shop['id'] ?>" aria-current="page">Inventory Management</a>
                <a class="nav-menu-link" href="Dashboard.php?tab=dashboard">Dashboard</a>
            </nav>
        </details>
    </div>
</nav>
<main>
    <header class="page-heading">
        <div>
            <p class="eyebrow">Store operations</p>
            <h1>Inventory Management</h1>
            <p class="page-description">Keep product availability up to date. Search your products and adjust stock in just a few taps.</p>
        </div>
        <span class="store-context"><?= inventoryEscape($shop['name']) ?></span>
    </header>
    <?php if ($notice !== ''): ?>
        <div class="notice<?= $noticeType === 'error' ? ' notice-error' : '' ?>" role="status"><?= inventoryEscape($notice) ?></div>
    <?php endif; ?>
    <div class="summary" aria-label="Inventory summary">
        <div class="summary-card">
            <span class="summary-icon" aria-hidden="true">▦</span>
            <span class="summary-copy"><span class="summary-label">Active products</span><strong class="summary-value" id="active-product-count"><?= count($products) ?></strong></span>
        </div>
        <div class="summary-card">
            <span class="summary-icon" aria-hidden="true">✓</span>
            <span class="summary-copy"><span class="summary-label">In stock</span><strong class="summary-value" id="in-stock-count"><?= $inStockCount ?></strong></span>
        </div>
        <div class="summary-card">
            <span class="summary-icon" aria-hidden="true">!</span>
            <span class="summary-copy"><span class="summary-label">Out of stock</span><strong class="summary-value" id="out-of-stock-count"><?= $outOfStockCount ?></strong></span>
        </div>
    </div>
    <?php if ($products !== []): ?>
        <section class="inventory-panel" aria-label="Store product inventory">
            <div class="toolbar">
                <div>
                    <label class="field-label" for="product-search">Search products</label>
                    <input class="search-field" id="product-search" type="search" placeholder="Search by name, category, or type">
                </div>
                <div>
                    <label class="field-label" for="stock-filter">Availability</label>
                    <select class="filter-field" id="stock-filter">
                        <option value="all">All products</option>
                        <option value="available">In stock</option>
                        <option value="out">Out of stock</option>
                    </select>
                </div>
                <p class="result-count" id="result-count" role="status" aria-live="polite"></p>
            </div>
            <div class="product-list" id="product-list">
                <?php foreach ($products as $product): ?>
                <?php
                $imageUrl = '';
                try {
                    $storedImages = is_string($product['images'])
                        ? json_decode($product['images'], true, 512, JSON_THROW_ON_ERROR)
                        : $product['images'];
                    if (is_array($storedImages) && isset($storedImages[0]) && is_string($storedImages[0])) {
                        $driveFile = GoogleDriveFileLink::parse($storedImages[0], 'product_image');
                        $imageUrl = GoogleDriveFileLink::imageProxyUrl(
                            $driveFile['file_id'],
                            $driveFile['resource_key'],
                            'w300'
                        );
                    }
                } catch (InvalidArgumentException $exception) {
                    $imageUrl = '';
                } catch (JsonException $exception) {
                    $imageUrl = '';
                }
                $searchText = strtolower(
                    (string)$product['name'] . ' ' . (string)$product['category'] . ' ' . (string)$product['product_type']
                );
                $stockQuantity = (int)$product['stock_quantity'];
                $stockState = $stockQuantity > 0 ? 'available' : 'out';
                ?>
                <article class="product-card" data-search="<?= inventoryEscape($searchText) ?>" data-stock-state="<?= $stockState ?>">
                    <div class="product-overview">
                    <?php if ($imageUrl !== ''): ?>
                        <img class="product-image" src="<?= inventoryEscape($imageUrl) ?>" alt="<?= inventoryEscape($product['name']) ?>" loading="lazy"
                             onerror="this.hidden=true;this.nextElementSibling.hidden=false">
                        <div class="image-placeholder" hidden aria-hidden="true">Image unavailable</div>
                    <?php else: ?>
                        <div class="image-placeholder" aria-hidden="true">No image</div>
                    <?php endif; ?>
                    <div class="product-info">
                        <span class="product-category"><?= inventoryEscape($product['category']) ?></span>
                        <h2 class="product-name"><?= inventoryEscape($product['name']) ?></h2>
                        <?php if ($product['product_type'] !== ''): ?>
                            <p class="product-meta"><?= inventoryEscape($product['product_type']) ?></p>
                        <?php endif; ?>
                        <span class="stock-state<?= $stockState === 'out' ? ' stock-state-out' : '' ?>">
                            <?= $stockState === 'out' ? 'Out of stock' : 'In stock' ?>
                        </span>
                    </div>
                    </div>
                    <form class="stock-form" method="post" action="inventory.php?shop_id=<?= (int)$shop['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= inventoryEscape($_SESSION['inventory_csrf']) ?>">
                        <input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
                        <label class="stock-heading" for="stock-<?= (int)$product['id'] ?>">
                            <span>Available quantity</span>
                            <span class="stock-unit"><?= inventoryEscape($product['unit']) ?> · saves automatically</span>
                        </label>
                        <div class="stock-controls">
                            <button class="stock-step" type="button" data-stock-step="-1" aria-label="Decrease stock for <?= inventoryEscape($product['name']) ?>">−</button>
                            <input class="stock-input" id="stock-<?= (int)$product['id'] ?>" type="number" name="stock_quantity"
                                   min="0" max="2147483647" step="1" value="<?= $stockQuantity ?>" required
                                   aria-label="Available quantity for <?= inventoryEscape($product['name']) ?>">
                            <button class="stock-step" type="button" data-stock-step="1" aria-label="Increase stock for <?= inventoryEscape($product['name']) ?>">+</button>
                        </div>
                        <p class="save-hint" aria-live="polite">No unsaved changes</p>
                    </form>
                </article>
                <?php endforeach; ?>
                <p class="empty" id="no-search-results" hidden>No products match your search or availability filter.</p>
            </div>
        </section>
    <?php else: ?>
        <p class="empty">There are no active products in this store yet. Add or activate products from the Dashboard to manage their inventory here.</p>
    <?php endif; ?>
</main>
<div class="toast-region" id="inventory-toast" role="status" aria-live="polite" aria-atomic="true" hidden>
    <span class="toast-icon" id="inventory-toast-icon" aria-hidden="true">✓</span>
    <p class="toast-message" id="inventory-toast-message"></p>
    <button class="toast-dismiss" id="inventory-toast-dismiss" type="button" aria-label="Dismiss notification">×</button>
</div>
<script>
    const productSearch = document.getElementById('product-search');
    const stockFilter = document.getElementById('stock-filter');
    const productCards = Array.from(document.querySelectorAll('.product-card'));
    const resultCount = document.getElementById('result-count');
    const noSearchResults = document.getElementById('no-search-results');
    const inventoryToast = document.getElementById('inventory-toast');
    const inventoryToastIcon = document.getElementById('inventory-toast-icon');
    const inventoryToastMessage = document.getElementById('inventory-toast-message');
    let toastTimeout;

    function showInventoryToast(message, type) {
        window.clearTimeout(toastTimeout);
        inventoryToast.dataset.type = type;
        inventoryToastIcon.textContent = type === 'success' ? '✓' : '!';
        inventoryToastMessage.textContent = message;
        inventoryToast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        inventoryToast.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');
        inventoryToast.hidden = false;
        toastTimeout = window.setTimeout(() => {
            inventoryToast.hidden = true;
        }, 4500);
    }

    document.getElementById('inventory-toast-dismiss').addEventListener('click', () => {
        window.clearTimeout(toastTimeout);
        inventoryToast.hidden = true;
    });

    function filterProducts() {
        const query = productSearch.value.trim().toLowerCase();
        const selectedState = stockFilter.value;
        let visibleCount = 0;
        productCards.forEach(card => {
            const matches = card.dataset.search.includes(query)
                && (selectedState === 'all' || card.dataset.stockState === selectedState);
            card.hidden = !matches;
            if (matches) visibleCount++;
        });
        resultCount.textContent = `Showing ${visibleCount} of ${productCards.length} products`;
        noSearchResults.hidden = visibleCount !== 0;
    }

    if (productSearch && stockFilter) {
        productSearch.addEventListener('input', filterProducts);
        stockFilter.addEventListener('change', filterProducts);
        filterProducts();
    }

    productCards.forEach(card => {
        const form = card.querySelector('.stock-form');
        const input = form.querySelector('.stock-input');
        const hint = form.querySelector('.save-hint');
        const stepButtons = form.querySelectorAll('[data-stock-step]');
        let originalValue = input.value;
        let saveTimer;
        let saveFailed = false;

        function updateStockControls() {
            const quantity = Number(input.value);
            const valid = input.value !== '' && input.checkValidity() && Number.isInteger(quantity);
            const changed = input.value !== originalValue;
            hint.textContent = !valid
                ? 'Enter a whole number from 0 to 2,147,483,647'
                : (saveFailed
                    ? 'Save failed · edit quantity to retry'
                    : (changed ? 'Quantity changed · saving automatically' : 'No unsaved changes'));
            stepButtons.forEach(button => {
                const step = Number(button.dataset.stockStep);
                button.disabled = !valid || (step < 0 && quantity <= 0) || (step > 0 && quantity >= 2147483647);
            });
        }

        async function saveInventory() {
            window.clearTimeout(saveTimer);
            if (typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
                form.submit();
                return;
            }
            if (form.dataset.saving === 'true'
                || input.value === originalValue
                || input.value === ''
                || !input.checkValidity()
                || !Number.isInteger(Number(input.value))) {
                return;
            }

            const formData = new FormData(form);
            form.dataset.saving = 'true';
            form.setAttribute('aria-busy', 'true');
            form.querySelectorAll('button, input').forEach(control => {
                control.disabled = true;
            });
            hint.textContent = 'Saving inventory…';

            try {
                const response = await window.fetch(form.action, {
                    method: 'POST',
                    body: formData,
                    headers: { Accept: 'application/json' }
                });
                let result = null;
                try {
                    result = await response.json();
                } catch (parseError) {
                    result = null;
                }
                if (!response.ok || !result || result.success !== true) {
                    throw new Error(result && result.message
                        ? result.message
                        : 'Could not save this inventory change. Please try again.');
                }

                const savedQuantity = Number(result.stock_quantity);
                if (!Number.isInteger(savedQuantity) || savedQuantity < 0 || savedQuantity > 2147483647) {
                    throw new Error('The saved quantity could not be verified. Please refresh and check the product.');
                }

                const previousState = card.dataset.stockState;
                const nextState = savedQuantity > 0 ? 'available' : 'out';
                saveFailed = false;
                input.value = String(savedQuantity);
                originalValue = input.value;
                card.dataset.stockState = nextState;
                const stockState = card.querySelector('.stock-state');
                stockState.textContent = nextState === 'out' ? 'Out of stock' : 'In stock';
                stockState.classList.toggle('stock-state-out', nextState === 'out');

                if (previousState !== nextState) {
                    const inStockCount = document.getElementById('in-stock-count');
                    const outOfStockCount = document.getElementById('out-of-stock-count');
                    const inStockDelta = nextState === 'available' ? 1 : -1;
                    inStockCount.textContent = String(Number(inStockCount.textContent) + inStockDelta);
                    outOfStockCount.textContent = String(Number(outOfStockCount.textContent) - inStockDelta);
                }
                filterProducts();
                showInventoryToast(result.message || 'Inventory updated.', 'success');
            } catch (error) {
                saveFailed = true;
                showInventoryToast(
                    error instanceof Error ? error.message : 'Could not save this inventory change. Please try again.',
                    'error'
                );
            } finally {
                delete form.dataset.saving;
                form.removeAttribute('aria-busy');
                form.querySelectorAll('button, input').forEach(control => {
                    control.disabled = false;
                });
                updateStockControls();
            }
        }

        stepButtons.forEach(button => {
            button.addEventListener('click', () => {
                input.value = String(Number(input.value) + Number(button.dataset.stockStep));
                input.dispatchEvent(new Event('input', { bubbles: true }));
                saveInventory();
            });
        });
        input.addEventListener('input', () => {
            saveFailed = false;
            updateStockControls();
            window.clearTimeout(saveTimer);
            if (input.value !== originalValue && input.value !== '' && input.checkValidity()) {
                saveTimer = window.setTimeout(saveInventory, 700);
            }
        });
        input.addEventListener('change', saveInventory);
        form.addEventListener('submit', event => {
            if (typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
                return;
            }
            event.preventDefault();
            saveInventory();
        });
        updateStockControls();
    });
</script>
</body>
</html>
