<?php

require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/IndiaTime.php';
require_once __DIR__ . '/../src/ReturnReplacementService.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);
$shopId = filter_var($_GET['shop_id'] ?? $_POST['shop_id'] ?? $_SESSION['current_shop_id'] ?? null, FILTER_VALIDATE_INT);
if ($userId === false || $userId < 1 || $shopId === false || $shopId < 1) {
    header('Location: Dashboard.php?tab=dashboard');
    exit;
}

$auth = new Auth();
$db = $auth->getDbConnection();
ShopThemeSettings::ensureSchema($db);
$shopStatement = $db->prepare(
    'SELECT id, name, logo_url, store_theme FROM shops WHERE id = ? AND user_id = ?'
);
$shopStatement->execute([(int)$shopId, (int)$userId]);
$shop = $shopStatement->fetch(PDO::FETCH_ASSOC);
$shopStatement->closeCursor();
if (!$shop) {
    http_response_code(404);
    exit('Store not found.');
}
$shopTheme = ShopThemeSettings::getOrDefault(
    isset($shop['store_theme']) ? (string)$shop['store_theme'] : null
);

if (empty($_SESSION['return_replacement_csrf'])) {
    $_SESSION['return_replacement_csrf'] = bin2hex(random_bytes(32));
}
$successMessage = '';
$pageError = '';
if (isset($_SESSION['return_replacement_flash']) && is_array($_SESSION['return_replacement_flash'])) {
    $successMessage = (string)($_SESSION['return_replacement_flash']['success'] ?? '');
    $pageError = (string)($_SESSION['return_replacement_flash']['error'] ?? '');
    unset($_SESSION['return_replacement_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !hash_equals($_SESSION['return_replacement_csrf'], $csrf)) {
        $pageError = 'This form expired. Reload the page and try again.';
    } else {
        $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        try {
            $service = new ReturnReplacementService($db);
            if ($requestId === false || $requestId < 1) {
                throw new InvalidArgumentException('Choose a valid customer request.');
            }
            if ($action === 'approve') {
                $service->approveForShop(
                    (int)$requestId,
                    (int)$shopId,
                    (int)$userId,
                    is_string($_POST['handoff_method'] ?? null) ? $_POST['handoff_method'] : ''
                );
                $successMessage = 'Request approved. The selected handoff method is now visible to the customer.';
            } elseif ($action === 'reject') {
                $service->rejectForShop(
                    (int)$requestId,
                    (int)$shopId,
                    (int)$userId,
                    is_string($_POST['shop_response'] ?? null) ? $_POST['shop_response'] : ''
                );
                $successMessage = 'Request declined and the customer has been notified on the tracking page.';
            } elseif ($action === 'handoff_complete') {
                $service->markHandoffCompleteForShop((int)$requestId, (int)$shopId, (int)$userId);
                $successMessage = 'Handoff recorded. The request is waiting for customer confirmation.';
            } else {
                throw new InvalidArgumentException('Choose a valid request action.');
            }
        } catch (InvalidArgumentException $exception) {
            $pageError = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Shop return/replacement action failed: ' . $exception->getMessage());
            $pageError = 'The request could not be updated right now. Please try again.';
        }
    }

    $_SESSION['return_replacement_flash'] = [
        'success' => $successMessage,
        'error' => $pageError,
    ];
    header('Location: return_replacement.php?shop_id=' . (int)$shopId);
    exit;
}

function shopReturnReplacementEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function shopReturnReplacementMapUrl(array $request): string
{
    $latitude = $request['destination_latitude'] ?? null;
    $longitude = $request['destination_longitude'] ?? null;
    if (is_numeric($latitude) && is_numeric($longitude)) {
        return 'https://www.google.com/maps/search/?api=1&query='
            . rawurlencode((string)$latitude . ',' . (string)$longitude);
    }

    $address = trim((string)($request['delivery_address'] ?? ''));
    return $address === ''
        ? ''
        : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
}

$requests = [];
$requestsLoadFailed = false;
try {
    $requests = (new ReturnReplacementService($db))->shopRequests((int)$shopId, (int)$userId);
} catch (Throwable $exception) {
    error_log('Shop return/replacement requests could not be loaded: ' . $exception->getMessage());
    $pageError = 'Requests are temporarily unavailable. Apply database/return_replacement.sql and reload this page.';
    $requestsLoadFailed = true;
}

$statusLabels = [
    'requested' => 'Waiting for your decision',
    'approved' => 'Approved · handoff pending',
    'rejected' => 'Declined',
    'awaiting_customer_confirmation' => 'Waiting for customer confirmation',
    'completed' => 'Completed',
];
$requestStats = [
    'total' => count($requests),
    'waiting_decision' => 0,
    'handoff' => 0,
    'completed' => 0,
];
foreach ($requests as $request) {
    if ($request['status'] === 'requested') {
        $requestStats['waiting_decision']++;
    }
    if ($request['status'] === 'approved' || $request['status'] === 'awaiting_customer_confirmation') {
        $requestStats['handoff']++;
    }
    if ($request['status'] === 'completed') {
        $requestStats['completed']++;
    }
}
$csrf = shopReturnReplacementEscape($_SESSION['return_replacement_csrf']);
$shopIdValue = (int)$shopId;
?>
<!doctype html>
<html lang="en" data-theme="<?= shopReturnReplacementEscape($shopTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <link rel="manifest" href="../site.webmanifest">
    <title>Return and replacement requests | <?= shopReturnReplacementEscape($shop['name']) ?></title>
    <style>
        :root {
            --accent: #15803d;
            --accent-dark: #116238;
            --accent-soft: #e9f5ed;
            --page-bg: #f4f7f4;
            --surface: #fff;
            --text: #17211b;
            --muted: #647168;
            --border: #e1e9e2;
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            color: var(--text);
            background: var(--page-bg);
        }
        [data-theme="ocean"] { --accent: #0284c7; --accent-dark: #0369a1; --accent-soft: #e0f2fe; }
        [data-theme="sunset"] { --accent: #ea580c; --accent-dark: #c2410c; --accent-soft: #ffedd5; }
        [data-theme="forest"] { --accent: #16a34a; --accent-dark: #15803d; --accent-soft: #dcfce7; }
        [data-theme="violet"] { --accent: #7c3aed; --accent-dark: #6d28d9; --accent-soft: #f5f3ff; }
        [data-theme="rose"] { --accent: #e11d48; --accent-dark: #be123c; --accent-soft: #fff1f2; }
        [data-theme="amber"] { --accent: #d97706; --accent-dark: #b45309; --accent-soft: #fffbeb; }
        [data-theme="cyan"] { --accent: #0891b2; --accent-dark: #0e7490; --accent-soft: #ecfeff; }
        [data-theme="indigo"] { --accent: #4f46e5; --accent-dark: #4338ca; --accent-soft: #eef2ff; }
        * { box-sizing: border-box; }
        body { min-width: 320px; min-height: 100vh; margin: 0; background: var(--page-bg); }
        a { color: var(--accent-dark); font-weight: 650; text-decoration: none; }
        a:hover { text-decoration: underline; text-underline-offset: 3px; }
        button, input, select, textarea { font: inherit; }
        .topbar { position: sticky; z-index: 10; top: 0; border-bottom: 1px solid var(--border); background: rgba(255,255,255,.96); backdrop-filter: blur(14px); }
        .topbar-inner { display: flex; align-items: center; justify-content: space-between; gap: 14px; width: min(1120px, calc(100% - 32px)); min-height: 68px; margin: 0 auto; }
        .brand { display: flex; min-width: 0; align-items: center; gap: 11px; color: var(--text); text-decoration: none; }
        .store-logo { display: inline-flex; width: 42px; height: 42px; flex: 0 0 42px; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 13px; background: var(--accent-soft); object-fit: cover; }
        .store-logo-fallback { color: var(--accent-dark); font-size: .78rem; font-weight: 900; }
        .brand-copy { display: grid; min-width: 0; gap: 3px; }
        .brand-name { overflow: hidden; color: #173c28; font-size: .9rem; font-weight: 850; text-overflow: ellipsis; white-space: nowrap; }
        .brand-context { color: var(--muted); font-size: .76rem; font-weight: 650; }
        .topbar-actions { display: flex; flex: 0 0 auto; align-items: center; gap: 10px; }
        .nav-menu { position: relative; }
        .nav-menu summary { list-style: none; }
        .nav-menu summary::-webkit-details-marker { display: none; }
        .nav-menu-toggle { display: inline-flex; min-height: 44px; align-items: center; justify-content: center; gap: 8px; padding: 9px 14px; border: 1px solid var(--border); border-radius: 12px; background: #f8fbf8; color: var(--accent-dark); font: inherit; font-weight: 750; cursor: pointer; }
        .nav-menu-toggle svg { width: 18px; height: 18px; }
        .nav-menu-toggle:hover { background: var(--accent-soft); }
        .nav-menu-toggle:focus-visible, .nav-menu-link:focus-visible, button:focus-visible, a:focus-visible, select:focus-visible, textarea:focus-visible { outline: 3px solid var(--accent-soft); outline-offset: 2px; }
        .nav-menu-panel { position: absolute; top: calc(100% + 9px); right: 0; z-index: 12; display: none; width: min(290px, calc(100vw - 28px)); padding: 9px; border: 1px solid var(--border); border-radius: 15px; background: var(--surface); box-shadow: 0 16px 40px rgba(22,50,31,.16); }
        .nav-menu[open] .nav-menu-panel { display: flex; flex-direction: column; gap: 3px; }
        .account-details { display: grid; gap: 4px; margin: 0 2px 5px; padding: 10px; border-bottom: 1px solid var(--border); line-height: 1.35; }
        .account-name { color: var(--text); font-size: .88rem; font-weight: 800; overflow-wrap: anywhere; }
        .account-email { color: var(--muted); font-size: .76rem; overflow-wrap: anywhere; }
        .nav-menu-link { display: block; padding: 11px 12px; border-radius: 9px; color: var(--text); font-size: .88rem; font-weight: 700; }
        .nav-menu-link:hover, .nav-menu-link[aria-current="page"] { background: var(--accent-soft); color: var(--accent-dark); text-decoration: none; }
        .page { width: min(1040px, calc(100% - 32px)); margin: 30px auto 60px; }
        .page-hero { position: relative; overflow: hidden; display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; margin-bottom: 18px; padding: clamp(24px, 4vw, 38px); border-radius: 24px; background: linear-gradient(125deg, var(--accent-dark), var(--accent)); color: #fff; box-shadow: 0 16px 36px rgba(25,65,38,.14); }
        .page-hero::after { position: absolute; top: -130px; right: -60px; width: 310px; height: 310px; border: 1px solid rgba(255,255,255,.2); border-radius: 50%; box-shadow: 0 0 0 35px rgba(255,255,255,.05), 0 0 0 75px rgba(255,255,255,.04); content: ""; pointer-events: none; }
        .hero-copy { position: relative; z-index: 1; max-width: 650px; }
        .eyebrow { display: inline-block; margin-bottom: 8px; color: rgba(255,255,255,.78); font-size: .73rem; font-weight: 850; letter-spacing: .13em; text-transform: uppercase; }
        h1 { margin: 0; font-size: clamp(1.7rem, 3.8vw, 2.45rem); letter-spacing: -.045em; line-height: 1.1; }
        .hero-copy p { margin: 11px 0 0; color: rgba(255,255,255,.88); font-size: .94rem; line-height: 1.6; }
        .hero-store { position: relative; z-index: 1; flex: 0 0 auto; max-width: 240px; padding: 10px 14px; border: 1px solid rgba(255,255,255,.28); border-radius: 13px; background: rgba(255,255,255,.12); color: #fff; font-size: .85rem; font-weight: 750; line-height: 1.4; overflow-wrap: anywhere; }
        .stats-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin: 0 0 20px; }
        .stat-card { display: flex; min-height: 94px; flex-direction: column; justify-content: center; gap: 4px; padding: 16px 18px; border: 1px solid var(--border); border-radius: 16px; background: var(--surface); box-shadow: 0 8px 24px rgba(22,50,31,.04); }
        .stat-value { color: var(--accent-dark); font-size: 1.55rem; font-weight: 850; letter-spacing: -.04em; }
        .stat-label { color: var(--muted); font-size: .78rem; font-weight: 700; }
        .notice { margin: 14px 0; padding: 13px 15px; border: 1px solid #cfe5d5; border-radius: 13px; background: #effaf1; color: #17613a; line-height: 1.5; }
        .notice.error { border-color: #f3c7c4; background: #fff2f1; color: #8d2923; }
        .request-list { display: grid; gap: 16px; }
        .request-card { overflow: hidden; border: 1px solid var(--border); border-radius: 19px; background: var(--surface); box-shadow: 0 10px 28px rgba(22,50,31,.055); }
        .request-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 20px 22px; border-bottom: 1px solid var(--border); }
        .request-title { min-width: 0; }
        .request-number { margin: 0 0 5px; color: var(--accent-dark); font-size: .75rem; font-weight: 850; letter-spacing: .08em; text-transform: uppercase; }
        .request-title h2 { margin: 0; font-size: 1.05rem; letter-spacing: -.015em; overflow-wrap: anywhere; }
        .request-date { margin: 6px 0 0; color: var(--muted); font-size: .8rem; }
        .status { display: inline-flex; flex: 0 0 auto; align-items: center; gap: 7px; padding: 7px 11px; border-radius: 999px; font-size: .76rem; font-weight: 800; line-height: 1.2; }
        .status::before { width: 7px; height: 7px; border-radius: 50%; background: currentColor; content: ""; }
        .status-requested { background: #fff7e6; color: #9a5b00; }
        .status-approved { background: #eaf1ff; color: #2456a6; }
        .status-awaiting { background: #f3efff; color: #6441a5; }
        .status-rejected { background: #fff0ef; color: #a42b24; }
        .status-completed { background: #eaf7ed; color: #17613a; }
        .request-content { display: grid; gap: 18px; padding: 20px 22px 22px; }
        .detail-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .detail-panel { min-width: 0; padding: 14px 15px; border: 1px solid var(--border); border-radius: 14px; background: #fbfcfb; }
        .detail-label { display: block; margin-bottom: 6px; color: var(--muted); font-size: .72rem; font-weight: 850; letter-spacing: .08em; text-transform: uppercase; }
        .detail-value { margin: 0; color: var(--text); font-size: .88rem; font-weight: 700; line-height: 1.5; overflow-wrap: anywhere; }
        .detail-links { display: flex; flex-wrap: wrap; gap: 9px 14px; margin-top: 8px; font-size: .81rem; }
        .reason-panel { padding: 15px 16px; border-left: 3px solid var(--accent); border-radius: 0 12px 12px 0; background: var(--accent-soft); }
        .reason-panel p { margin: 5px 0 0; color: #34443a; font-size: .88rem; line-height: 1.6; white-space: pre-wrap; overflow-wrap: anywhere; }
        .items-section h3, .decision-section h3 { margin: 0 0 10px; font-size: .89rem; }
        .item-list { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
        .item-row { display: flex; align-items: flex-start; gap: 10px; padding: 11px 12px; border: 1px solid var(--border); border-radius: 12px; background: #fff; }
        .item-type { flex: 0 0 auto; padding: 5px 8px; border-radius: 8px; background: var(--accent-soft); color: var(--accent-dark); font-size: .68rem; font-weight: 850; text-transform: uppercase; }
        .item-type-replacement { background: #eaf1ff; color: #2456a6; }
        .item-copy { min-width: 0; color: #34443a; font-size: .85rem; line-height: 1.5; overflow-wrap: anywhere; }
        .decision-section { padding-top: 17px; border-top: 1px solid var(--border); }
        .decision-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .action-form { display: grid; align-content: start; gap: 11px; padding: 15px; border: 1px solid var(--border); border-radius: 14px; background: #fbfcfb; }
        .action-form h4 { margin: 0; font-size: .87rem; }
        .action-form p { margin: -4px 0 0; color: var(--muted); font-size: .78rem; line-height: 1.45; }
        .field-label { display: grid; gap: 6px; color: #35443a; font-size: .79rem; font-weight: 750; }
        select, textarea { width: 100%; min-height: 42px; padding: 10px 11px; border: 1px solid #ccd8ce; border-radius: 10px; background: #fff; color: var(--text); font: inherit; font-size: .85rem; }
        textarea { min-height: 84px; resize: vertical; line-height: 1.5; }
        .action-button { display: inline-flex; min-height: 43px; align-items: center; justify-content: center; gap: 8px; padding: 10px 14px; border: 0; border-radius: 11px; background: var(--accent); color: #fff; font-size: .84rem; font-weight: 800; cursor: pointer; transition: background .16s ease, transform .16s ease; }
        .action-button:hover { background: var(--accent-dark); transform: translateY(-1px); }
        .action-button.danger { background: #a42b24; }
        .action-button.danger:hover { background: #84221d; }
        .handoff-panel { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 15px; border: 1px solid #cfe5d5; border-radius: 14px; background: #effaf1; }
        .handoff-copy { min-width: 0; }
        .handoff-copy strong { display: block; margin-bottom: 4px; color: #17613a; font-size: .86rem; }
        .handoff-copy p { margin: 0; color: #3d5745; font-size: .82rem; line-height: 1.5; }
        .status-note { margin: 0; padding: 13px 15px; border-radius: 12px; background: #f5f7f5; color: #526357; font-size: .84rem; line-height: 1.55; }
        .empty-state { padding: clamp(28px, 5vw, 52px) 20px; border: 1px dashed #cbd8cd; border-radius: 18px; background: rgba(255,255,255,.7); text-align: center; }
        .empty-icon { display: grid; width: 54px; height: 54px; place-items: center; margin: 0 auto 13px; border-radius: 17px; background: var(--accent-soft); color: var(--accent-dark); }
        .empty-icon svg { width: 26px; height: 26px; }
        .empty-state h2 { margin: 0 0 7px; font-size: 1.05rem; }
        .empty-state p { max-width: 420px; margin: 0 auto; color: var(--muted); font-size: .86rem; line-height: 1.55; }
        @media (max-width: 760px) {
            .topbar-inner { width: calc(100% - 24px); min-height: 62px; }
            .store-logo { width: 38px; height: 38px; flex-basis: 38px; }
            .page { width: calc(100% - 24px); margin-top: 20px; }
            .page-hero { align-items: flex-start; flex-direction: column; gap: 15px; border-radius: 20px; }
            .hero-store { max-width: none; }
            .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .request-header { padding: 17px; }
            .request-content { gap: 15px; padding: 17px; }
        }
        @media (max-width: 520px) {
            .topbar-inner { gap: 8px; }
            .brand { gap: 8px; }
            .brand-name { max-width: 45vw; font-size: .82rem; }
            .brand-context { font-size: .7rem; }
            .topbar-actions { gap: 6px; }
            .nav-menu-toggle { min-height: 40px; gap: 6px; padding: 8px 10px; }
            .page { width: calc(100% - 20px); margin-top: 14px; }
            .page-hero { padding: 22px 19px; }
            .stats-grid { gap: 8px; }
            .stat-card { min-height: 80px; padding: 12px; border-radius: 13px; }
            .stat-value { font-size: 1.3rem; }
            .stat-label { font-size: .7rem; }
            .request-header { flex-direction: column; gap: 10px; }
            .detail-grid, .decision-grid { grid-template-columns: 1fr; }
            .item-row { gap: 8px; padding: 10px; }
            .handoff-panel { align-items: stretch; flex-direction: column; }
            .action-button { width: 100%; }
        }
        @media (max-width: 360px) {
            .brand-name { max-width: 38vw; }
            .nav-menu-toggle { padding-right: 8px; padding-left: 8px; }
            .nav-menu-toggle span { display: none; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; }
        }
    </style>
</head>
<body>
<nav class="topbar" aria-label="Shop navigation">
    <div class="topbar-inner">
        <a class="brand" href="Dashboard.php?tab=store">
            <?php if (!empty($shop['logo_url'])): ?>
                <img class="store-logo" src="<?= shopReturnReplacementEscape($shop['logo_url']) ?>" alt="">
            <?php else: ?>
                <span class="store-logo store-logo-fallback" aria-hidden="true">BD</span>
            <?php endif; ?>
            <span class="brand-copy">
                <span class="brand-name"><?= shopReturnReplacementEscape($shop['name']) ?></span>
                <span class="brand-context">Returns &amp; replacements</span>
            </span>
        </a>
        <div class="topbar-actions">
            <details class="nav-menu">
                <summary class="nav-menu-toggle" aria-label="Toggle shop navigation">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M4 6h16M4 12h16M4 18h16"></path>
                    </svg>
                    <span>Menu</span>
                </summary>
                <nav class="nav-menu-panel" aria-label="Shop navigation links">
                    <div class="account-details" aria-label="Signed-in shopkeeper account">
                        <strong class="account-name"><?= shopReturnReplacementEscape($_SESSION['user_name'] ?? 'Shopkeeper') ?></strong>
                        <?php if (!empty($_SESSION['user_email'])): ?>
                            <span class="account-email"><?= shopReturnReplacementEscape($_SESSION['user_email']) ?></span>
                        <?php endif; ?>
                    </div>
                    <a class="nav-menu-link" href="get_orders.php?shop_id=<?= $shopIdValue ?>">Get the Orders</a>
                    <a class="nav-menu-link" href="orders_history.php?shop_id=<?= $shopIdValue ?>">Orders History</a>
                    <a class="nav-menu-link" href="return_replacement.php?shop_id=<?= $shopIdValue ?>" aria-current="page">Return &amp; replacement requests</a>
                    <a class="nav-menu-link" href="Dashboard.php?tab=store">Store management</a>
                    <a class="nav-menu-link" href="Dashboard.php?tab=dashboard">Dashboard</a>
                </nav>
            </details>
        </div>
    </div>
</nav>
<main class="page">
    <section class="page-hero">
        <div class="hero-copy">
            <span class="eyebrow">Customer care</span>
            <h1>Return &amp; replacement requests</h1>
            <p>Review the customer’s request, choose how to arrange the handoff, and keep each case moving.</p>
        </div>
        <div class="hero-store">Store · <?= shopReturnReplacementEscape($shop['name']) ?></div>
    </section>

    <section class="stats-grid" aria-label="Request summary">
        <article class="stat-card"><span class="stat-value"><?= $requestStats['total'] ?></span><span class="stat-label">Total requests</span></article>
        <article class="stat-card"><span class="stat-value"><?= $requestStats['waiting_decision'] ?></span><span class="stat-label">Awaiting decision</span></article>
        <article class="stat-card"><span class="stat-value"><?= $requestStats['handoff'] ?></span><span class="stat-label">Handoff in progress</span></article>
        <article class="stat-card"><span class="stat-value"><?= $requestStats['completed'] ?></span><span class="stat-label">Completed</span></article>
    </section>

    <?php if ($successMessage !== ''): ?>
        <p class="notice" role="status"><?= shopReturnReplacementEscape($successMessage) ?></p>
    <?php endif; ?>
    <?php if ($pageError !== ''): ?>
        <p class="notice error" role="alert"><?= shopReturnReplacementEscape($pageError) ?></p>
    <?php endif; ?>

    <?php if ($requestsLoadFailed): ?>
        <section class="empty-state" role="status">
            <h2>Requests could not be loaded</h2>
            <p>Check that the return and replacement database migration has been applied, then reload this page.</p>
        </section>
    <?php elseif ($requests === []): ?>
        <section class="empty-state">
            <span class="empty-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M5 7h14l1 13H4L5 7Z"></path>
                    <path d="M9 9V6a3 3 0 0 1 6 0v3"></path>
                    <path d="M9 13h6"></path>
                </svg>
            </span>
            <h2>No requests yet</h2>
            <p>Customer return and replacement requests for <?= shopReturnReplacementEscape($shop['name']) ?> will appear here.</p>
        </section>
    <?php else: ?>
        <section class="request-list" aria-label="Customer requests">
            <?php foreach ($requests as $request): ?>
                <?php
                $statusClass = [
                    'requested' => 'status-requested',
                    'approved' => 'status-approved',
                    'rejected' => 'status-rejected',
                    'awaiting_customer_confirmation' => 'status-awaiting',
                    'completed' => 'status-completed',
                ][$request['status']] ?? '';
                $customerMapUrl = shopReturnReplacementMapUrl($request);
                ?>
                <article class="request-card">
                    <header class="request-header">
                        <div class="request-title">
                            <p class="request-number">Request #<?= (int)$request['id'] ?></p>
                            <h2>Order <?= shopReturnReplacementEscape($request['order_reference']) ?></h2>
                            <p class="request-date">Received <?= shopReturnReplacementEscape(IndiaTime::format($request['created_at'])) ?></p>
                        </div>
                        <span class="status <?= shopReturnReplacementEscape($statusClass) ?>">
                            <?= shopReturnReplacementEscape($statusLabels[$request['status']] ?? $request['status']) ?>
                        </span>
                    </header>
                    <div class="request-content">
                        <div class="detail-grid">
                            <section class="detail-panel">
                                <span class="detail-label">Customer</span>
                                <p class="detail-value"><?= shopReturnReplacementEscape($request['customer_name']) ?></p>
                                <div class="detail-links">
                                    <?php if (trim((string)$request['customer_phone']) !== ''): ?>
                                        <a href="tel:<?= shopReturnReplacementEscape($request['customer_phone']) ?>">Call <?= shopReturnReplacementEscape($request['customer_phone']) ?></a>
                                    <?php else: ?>
                                        <span class="muted">Phone number unavailable</span>
                                    <?php endif; ?>
                                </div>
                            </section>
                            <section class="detail-panel">
                                <span class="detail-label">Delivery address</span>
                                <p class="detail-value"><?= shopReturnReplacementEscape($request['delivery_address']) ?></p>
                                <?php if ($customerMapUrl !== ''): ?>
                                    <div class="detail-links">
                                        <a href="<?= shopReturnReplacementEscape($customerMapUrl) ?>" target="_blank" rel="noopener noreferrer">Open location in Maps</a>
                                    </div>
                                <?php endif; ?>
                            </section>
                        </div>

                        <section class="reason-panel">
                            <span class="detail-label">Customer’s reason</span>
                            <p><?= nl2br(shopReturnReplacementEscape($request['details'])) ?></p>
                        </section>

                        <section class="items-section" aria-label="Requested items">
                            <h3>Items in this request</h3>
                            <ul class="item-list">
                                <?php foreach ($request['items'] as $item): ?>
                                    <li class="item-row">
                                        <span class="item-type<?= $item['request_type'] === 'replacement' ? ' item-type-replacement' : '' ?>">
                                            <?= shopReturnReplacementEscape($item['request_type']) ?>
                                        </span>
                                        <span class="item-copy">
                                            <?= shopReturnReplacementEscape($item['name']) ?>
                                            <?= $item['product_type'] !== '' ? ' · ' . shopReturnReplacementEscape($item['product_type']) : '' ?>
                                            · <?= (int)$item['quantity'] ?> <?= shopReturnReplacementEscape($item['unit']) ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </section>

                        <?php if ($request['status'] === 'requested'): ?>
                            <section class="decision-section" aria-label="Review this request">
                                <h3>Review request</h3>
                                <div class="decision-grid">
                                    <form method="post" class="action-form">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="shop_id" value="<?= $shopIdValue ?>">
                                        <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                                        <input type="hidden" name="action" value="approve">
                                        <h4>Approve and arrange handoff</h4>
                                        <p>Choose where you and the customer will meet to settle the request.</p>
                                        <label class="field-label">
                                            Handoff method
                                            <select name="handoff_method" required>
                                                <option value="customer_visits_shop">Customer visits the shop</option>
                                                <option value="shopkeeper_visits_customer">Shopkeeper visits the customer</option>
                                            </select>
                                        </label>
                                        <button class="action-button" type="submit">Approve request</button>
                                    </form>
                                    <form method="post" class="action-form">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="shop_id" value="<?= $shopIdValue ?>">
                                        <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                                        <input type="hidden" name="action" value="reject">
                                        <h4>Decline request</h4>
                                        <p>Let the customer know why you cannot approve this request.</p>
                                        <label class="field-label">
                                            Reason for declining
                                            <textarea name="shop_response" minlength="3" maxlength="1000" required></textarea>
                                        </label>
                                        <button class="action-button danger" type="submit">Decline request</button>
                                    </form>
                                </div>
                            </section>
                        <?php elseif ($request['status'] === 'approved'): ?>
                            <section class="handoff-panel">
                                <div class="handoff-copy">
                                    <strong>Handoff arranged</strong>
                                    <p><?= $request['handoff_method'] === 'customer_visits_shop'
                                        ? 'The customer will visit your shop.'
                                        : 'You will visit the customer’s delivery address.' ?>
                                        Mark it complete after you have settled the item with the customer.</p>
                                </div>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="shop_id" value="<?= $shopIdValue ?>">
                                    <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                                    <input type="hidden" name="action" value="handoff_complete">
                                    <button class="action-button" type="submit">Record handoff</button>
                                </form>
                            </section>
                        <?php elseif ($request['status'] === 'rejected' && $request['shop_response'] !== null): ?>
                            <p class="status-note"><strong>Your decline reason:</strong> <?= shopReturnReplacementEscape($request['shop_response']) ?></p>
                        <?php elseif ($request['status'] === 'awaiting_customer_confirmation'): ?>
                            <p class="status-note">You recorded the handoff. The request will be marked complete after the customer confirms it on their tracking page.</p>
                        <?php elseif ($request['status'] === 'completed'): ?>
                            <p class="status-note">The customer confirmed this return or replacement as completed.</p>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
