<?php
session_start();

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/ShopPushNotifications.php';
require_once __DIR__ . '/../Maps/_common.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

function customerOrderConfirmationEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customerOrderConfirmationStatusLabel(?string $status): string
{
    $labels = [
        'pending_partner_acceptance' => 'Finding a delivery partner',
        'assigned' => 'Delivery partner assigned',
        'going_to_shop' => 'Partner is going to the shop',
        'arrived_at_shop' => 'Partner arrived at the shop',
        'collecting' => 'Partner is collecting your order',
        'picked_up' => 'Order collected',
        'in_transit' => 'On the way to you',
        'delivered' => 'Delivered',
        'cancelled' => 'Delivery cancelled',
    ];
    return $labels[$status ?? ''] ?? 'Finding a delivery partner';
}

$order = null;
$partnerImageUrl = '/images/delivery-partner-avatar.svg';
$shopRoute = [];
$feedbackStores = [];
$pageError = '';
$orderReference = isset($_GET['reference']) && is_string($_GET['reference'])
    ? trim($_GET['reference'])
    : '';

if ($orderReference !== '' && strlen($orderReference) <= 100) {
    try {
        $pdo = Database::getConnection();
        $statement = $pdo->prepare(
            'SELECT orders.order_reference, orders.delivery_address,
                    person.full_name AS delivery_person_name,
                    person.phone AS delivery_person_phone
             FROM customer_orders AS orders
             LEFT JOIN delivery_persons AS person ON person.id = orders.delivery_person_id
             WHERE orders.order_reference = ? AND orders.customer_id = ?'
        );
        $statement->execute([$orderReference, (int)$_SESSION['customer_id']]);
        $order = $statement->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($order) {
            try {
                $partnerImageStatement = $pdo->query(
                    'SELECT profile_image_url
                     FROM delivery_persons
                     WHERE id = (
                         SELECT delivery_person_id
                         FROM customer_orders
                         WHERE order_reference = ' . $pdo->quote($orderReference) . ')'
                );
                $partnerImageValue = $partnerImageStatement->fetchColumn();
                $partnerImageStatement->closeCursor();
                if (is_string($partnerImageValue)) {
                    if (filter_var($partnerImageValue, FILTER_VALIDATE_URL) !== false) {
                        $partnerImageUrl = $partnerImageValue;
                    }
                }
            } catch (Throwable $partnerImageException) {
                error_log('Delivery partner image could not be loaded: ' . $partnerImageException->getMessage());
            }

            $order['tracking_id'] = null;
            $order['tracking_status'] = null;
            try {
                $trackingStatement = $pdo->query(
                    'SELECT id, status
                     FROM delivery_tracking_sessions
                     WHERE order_reference = ' . $pdo->quote($orderReference)
                     . ' AND customer_id = ' . (int)$_SESSION['customer_id']
                );
                $tracking = $trackingStatement->fetch(PDO::FETCH_ASSOC) ?: null;
                $trackingStatement->closeCursor();
                if ($tracking) {
                    $order['tracking_id'] = (int)$tracking['id'];
                    $order['tracking_status'] = (string)$tracking['status'];
                }
            } catch (Throwable $trackingException) {
                error_log('Customer tracking status could not be loaded: ' . $trackingException->getMessage());
            }

            $routeStatement = $pdo->prepare(
                'SELECT allocation.shop_id, allocation.shop_name, allocation.pickup_order
                 FROM customer_order_shop_allocations AS allocation
                 WHERE allocation.order_id = (
                     SELECT id FROM customer_orders WHERE order_reference = ?
                 )
                   AND allocation.delivery_mode = \'buddydukaan\'
                 ORDER BY allocation.pickup_order'
            );
            $routeStatement->execute([$orderReference]);
            $shopRoute = $routeStatement->fetchAll(PDO::FETCH_ASSOC);

            $feedbackStoresStatement = $pdo->prepare(
                'SELECT allocation.shop_id, allocation.shop_name, allocation.pickup_order
                 FROM customer_order_shop_allocations AS allocation
                 WHERE allocation.order_id = (
                     SELECT id FROM customer_orders
                     WHERE order_reference = ? AND customer_id = ?
                 )
                 ORDER BY allocation.pickup_order'
            );
            $feedbackStoresStatement->execute([$orderReference, (int)$_SESSION['customer_id']]);
            $feedbackStores = $feedbackStoresStatement->fetchAll(PDO::FETCH_ASSOC);
        }

        if (empty($_SESSION['customer_push_csrf'])) {
            $_SESSION['customer_push_csrf'] = bin2hex(random_bytes(32));
        }
        $pushStatus = ShopPushNotifications::configurationStatus();
        $pushPublicKey = $pushStatus['configured'] ? ShopPushNotifications::publicKey() : '';
        $pushIssues = implode(' ', $pushStatus['issues']);
        $mapsCsrfToken = mapsCsrfToken();
    } catch (Throwable $exception) {
        error_log('Customer order confirmation could not be loaded: ' . $exception->getMessage());
        http_response_code(503);
        $pageError = 'Your order details could not be loaded right now. Please try again later.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <title>Live order tracking | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            --ink: #17211b;
            --muted: #647168;
            --line: #dce6de;
            --canvas: #f4f7f4;
            --surface: #fff;
            --green: #187a45;
            --green-dark: #105d34;
            --green-soft: #eaf5ed;
            --orange: #d97706;
        }
        * { box-sizing: border-box; }
        body { margin: 0; color: var(--ink); background: var(--canvas); }
        a { color: inherit; }
        .page-shell { width: min(1120px, calc(100% - 32px)); margin: 32px auto; }
        .page-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 20px; margin-bottom: 18px; }
        .header-actions { display: flex; align-items: center; gap: 10px; }
        .page-header h1 { margin: 0 0 7px; font-size: clamp(1.75rem, 4vw, 2.35rem); letter-spacing: -.04em; }
        .page-header h1 span { display: block; font-size: .72rem; color: var(--muted); letter-spacing: .08em; text-transform: uppercase; }
        .page-header h1 strong { display: block; margin-top: 5px; color: var(--green-dark); font-size: clamp(1.35rem, 3vw, 1.9rem); }
        .header-eta { display: flex; align-items: center; gap: 10px; }
        .header-eta .heartbeat { width: 34px; height: 34px; flex: 0 0 34px; }
        .header-eta-label { display: flex !important; align-items: center; gap: 9px; }
        .page-header p { margin: 0; color: var(--muted); line-height: 1.5; }
        .order-reference { display: inline-flex; padding: 7px 10px; border-radius: 999px; background: var(--green-soft); color: var(--green-dark); font-size: .78rem; font-weight: 800; white-space: nowrap; }
        .notice { margin: 0 0 18px; padding: 13px 15px; border: 1px solid #cfe5d5; border-radius: 12px; background: var(--green-soft); color: var(--green-dark); line-height: 1.5; }
        .notice.warning { border-color: #f1d9a7; background: #fff8e9; color: #75521b; }
        .tracking-card { overflow: hidden; border: 1px solid var(--line); border-radius: 20px; background: var(--surface); box-shadow: 0 16px 40px rgba(23, 53, 31, .08); }
        .tracking-card-heading { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 17px 19px; border-bottom: 1px solid var(--line); }
        .tracking-card-heading h2 { margin: 0 0 4px; font-size: 1.08rem; }
        .tracking-card-heading p { margin: 0; color: var(--muted); font-size: .84rem; }
        .live-pill { display: inline-flex; align-items: center; gap: 8px; color: var(--green-dark); font-size: .78rem; font-weight: 800; }
        .live-pill::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #29a55b; box-shadow: 0 0 0 5px rgba(41, 165, 91, .12); }
        .map-drawer { position: relative; overflow: hidden; }
        .tracking-frame { display: block; width: 100%; height: clamp(430px, 54vw, 620px); border: 0; background: #edf2ed; transition: height .25s ease; }
        .map-drawer-toggle { position: absolute; z-index: 5; bottom: 12px; left: 50%; display: inline-flex; align-items: center; gap: 6px; min-height: 38px; padding: 7px 13px; transform: translateX(-50%); border: 1px solid var(--line); border-radius: 999px; color: var(--green-dark); background: rgba(255, 255, 255, .96); box-shadow: 0 4px 14px rgba(23, 53, 31, .16); font: inherit; font-size: .78rem; font-weight: 800; cursor: pointer; }
        .map-drawer-toggle svg { width: 16px; height: 16px; transition: transform .2s ease; }
        .map-drawer.is-expanded .map-drawer-toggle svg { transform: rotate(180deg); }
        .map-recenter { position: absolute; z-index: 4; top: 14px; right: 14px; width: 42px; height: 42px; display: grid; place-items: center; padding: 0; border: 1px solid #dce6de; border-radius: 50%; background: rgba(255, 255, 255, .96); color: var(--green-dark); box-shadow: 0 6px 18px rgba(23, 53, 31, .12); cursor: pointer; }
        .map-recenter:hover { background: var(--green-soft); }
        .map-recenter svg { width: 20px; height: 20px; }
        .content-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(280px, 360px); gap: 18px; margin-top: 18px; }
        .panel { padding: 20px; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: 0 8px 24px rgba(23, 53, 31, .045); }
        .panel h2 { margin: 0 0 8px; font-size: 1.08rem; }
        .panel p { margin: 0; color: var(--muted); line-height: 1.55; }
        .status-panel { display: grid; grid-template-columns: 42px 1fr; gap: 13px; }
        .heartbeat { width: 42px; height: 42px; display: grid; place-items: center; border-radius: 50%; background: var(--green-soft); }
        .heartbeat::before { content: ""; width: 12px; height: 12px; border-radius: 50%; background: #29a55b; box-shadow: 0 0 0 0 rgba(41, 165, 91, .35); animation: heartbeat 1.8s infinite; }
        @keyframes heartbeat { 70% { box-shadow: 0 0 0 10px rgba(41, 165, 91, 0); } 100% { box-shadow: 0 0 0 0 rgba(41, 165, 91, 0); } }
        .status-panel strong { display: block; margin-bottom: 5px; color: var(--green-dark); font-size: 1rem; }
        .route-stops { display: grid; gap: 9px; margin: 16px 0 0; padding: 0; list-style: none; }
        .route-stops li { display: flex; align-items: center; gap: 10px; color: #35443a; font-size: .86rem; }
        .route-number { width: 27px; height: 27px; display: grid; place-items: center; flex: 0 0 27px; border-radius: 9px; background: #fff2df; color: #9a4f00; font-size: .76rem; font-weight: 850; }
        .route-number.destination { background: #eaf0ff; color: #315da8; }
        .partner-card[hidden] { display: none; }
        .partner-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
        .partner-profile { display: flex; align-items: center; gap: 12px; }
        .partner-photo { width: 58px; height: 58px; flex: 0 0 58px; border-radius: 50%; }
        .partner-photo { object-fit: cover; border: 2px solid #fff; box-shadow: 0 0 0 2px #dce8df, 0 5px 16px rgba(23, 53, 31, .12); }
        .partner-name { display: block; margin-bottom: 5px; font-size: 1.02rem; }
        .verified-badge { display: inline-flex; margin-top: 10px; padding: 5px 9px; border-radius: 999px; background: var(--green-soft); color: var(--green-dark); font-size: .72rem; font-weight: 800; }
        .call-button { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 10px 15px; border: 1px solid #b7d7c1; border-radius: 12px; background: #f1faf4; color: var(--green-dark); font-size: .82rem; font-weight: 850; text-decoration: none; box-shadow: 0 4px 12px rgba(23, 53, 31, .06); }
        .call-button::before { content: "☎"; font-size: 1rem; }
        .call-button:hover { border-color: var(--green); background: var(--green); color: #fff; }
        .address { margin-top: 12px !important; padding-top: 12px; border-top: 1px solid var(--line); }
        .push-control p { margin-bottom: 10px; }
        .push-control button { min-height: 40px; padding: 9px 13px; border: 0; border-radius: 9px; background: var(--green); color: #fff; font: inherit; font-weight: 800; cursor: pointer; }
        .push-control button[hidden] { display: none; }
        .continue-link { display: inline-flex; min-height: 44px; align-items: center; justify-content: center; gap: 8px; padding: 10px 16px; border: 1px solid rgba(24, 122, 69, .16); border-radius: 14px; background: linear-gradient(135deg, var(--green), var(--green-dark)); color: #fff; font-weight: 850; text-decoration: none; white-space: nowrap; box-shadow: 0 8px 22px rgba(24, 122, 69, .22); transition: transform .18s ease, box-shadow .18s ease, filter .18s ease; }
        .continue-link::after { content: "→"; font-size: 1.05rem; transition: transform .18s ease; }
        .continue-link:hover { filter: brightness(1.05); box-shadow: 0 11px 26px rgba(24, 122, 69, .28); transform: translateY(-1px); }
        .continue-link:hover::after { transform: translateX(2px); }
        .continue-link:focus-visible { outline: 3px solid rgba(24, 122, 69, .24); outline-offset: 3px; }
        .instruction-panel { margin-top: 18px; }
        .instruction-panel h2 { margin-bottom: 6px; }
        .instruction-panel > p { margin-bottom: 14px; }
        .instruction-form { display: grid; gap: 8px; margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--line); }
        .instruction-form:first-of-type { margin-top: 0; padding-top: 0; border-top: 0; }
        .instruction-form label { font-size: .84rem; font-weight: 800; }
        .instruction-form textarea { width: 100%; min-height: 82px; resize: vertical; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; color: var(--ink); background: #fff; font: inherit; line-height: 1.45; }
        .instruction-form textarea:focus { border-color: var(--green); outline: 3px solid rgba(24, 122, 69, .12); }
        .instruction-form button { width: fit-content; min-height: 40px; padding: 8px 13px; border: 0; border-radius: 10px; background: var(--green); color: #fff; font: inherit; font-weight: 800; cursor: pointer; }
        .instruction-form button:disabled { opacity: .65; cursor: wait; }
        .instruction-status { min-height: 20px; margin: 0; color: var(--muted); font-size: .76rem; }
        @media (max-width: 760px) {
            .page-shell { width: min(100% - 20px, 1120px); margin: 20px auto; }
            .page-header { display: grid; grid-template-columns: 1fr; gap: 10px; }
            .page-header > div:first-child { order: 3; }
            .header-actions { display: contents; }
            .continue-link { order: 1; width: 100%; }
            .order-reference { order: 2; justify-self: start; }
            .content-grid { grid-template-columns: 1fr; }
            .tracking-frame { height: 520px; }
        }
        @media (max-width: 420px) {
            .page-shell { width: calc(100% - 14px); margin-top: 14px; }
            .page-header { align-items: stretch; flex-direction: row; flex-wrap: nowrap; gap: 10px; }
            .page-header > div:first-child { min-width: 0; flex: 1 1 auto; }
            .page-header h1 { font-size: 1.35rem; }
            .page-header h1 strong { font-size: 1.12rem; }
            .header-actions { width: auto; flex: 0 0 auto; align-items: flex-end; flex-direction: column; gap: 7px; }
            .order-reference { font-size: .68rem; }
            .continue-link { width: 100%; min-height: 40px; padding: 8px 11px; font-size: .78rem; border-radius: 12px; }
            .tracking-card-heading { align-items: flex-start; flex-direction: column; }
            .tracking-frame { height: 470px; }
            .panel { padding: 16px; }
            .partner-top { flex-direction: column; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <link rel="stylesheet" href="/Maps/assets/order-feedback.css?v=1">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
<main class="page-shell">
    <?php if ($pageError !== ''): ?>
        <section class="notice warning" role="alert"><?= customerOrderConfirmationEscape($pageError) ?></section>
    <?php elseif (!$order): ?>
        <section class="notice warning" role="alert">We could not find that order for your account.</section>
    <?php else: ?>
        <header class="page-header">
            <div>
                <h1>
                    <span class="header-eta-label"><i class="heartbeat" aria-hidden="true"></i>Estimated arrival</span>
                    <span class="header-eta">
                        <strong id="header-estimated-arrival"><?= $order['tracking_id'] === null ? 'Waiting for partner assignment' : 'Calculating route…' ?></strong>
                    </span>
                </h1>
            </div>
            <div class="header-actions">
                <span class="order-reference">Order <?= customerOrderConfirmationEscape($order['order_reference']) ?></span>
                <a class="continue-link" href="/index.php">Continue shopping</a>
            </div>
        </header>

        <?php if ($order['tracking_id'] !== null): ?>
            <section class="tracking-card" aria-labelledby="liveMapHeading">
                <div class="tracking-card-heading">
                    <div>
                        <h2 id="liveMapHeading">Live pickup and delivery route</h2>
                        <p>The map updates automatically as your order moves.</p>
                    </div>
                    <span class="live-pill">Live updates</span>
                </div>
                <div class="map-drawer" data-map-drawer>
                    <iframe
                        id="tracking-frame"
                        class="tracking-frame"
                        data-map-drawer-content
                        title="Live pickup and delivery map"
                        src="/Maps/customer.php?id=<?= (int)$order['tracking_id'] ?>&amp;embed=1"
                        loading="eager"
                        allow="geolocation"
                    ></iframe>
                    <button id="order-recenter-map" class="map-recenter" type="button" aria-label="Recenter map" title="Recenter map">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <circle cx="12" cy="12" r="4"></circle>
                            <path d="M12 2v4M12 18v4M2 12h4M18 12h4"></path>
                        </svg>
                    </button>
                    <button class="map-drawer-toggle" type="button" data-map-drawer-toggle
                        aria-controls="tracking-frame" aria-expanded="false" aria-label="Expand map">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                            <path d="m6 9 6 6 6-6"></path>
                        </svg>
                        <span data-map-drawer-label>Show map</span>
                    </button>
                </div>
            </section>
        <?php else: ?>
            <section class="notice warning">The live map is temporarily unavailable. Your order details are still saved.</section>
        <?php endif; ?>

        <div class="content-grid">
            <section class="panel status-panel" aria-live="polite">
                <span class="heartbeat" aria-hidden="true"></span>
                <div>
                    <strong id="tracking-status-title"><?= customerOrderConfirmationEscape(customerOrderConfirmationStatusLabel($order['tracking_status'])) ?></strong>
                    <p id="tracking-status-copy">
                        <?= $order['tracking_id'] === null || $order['tracking_status'] === 'pending_partner_acceptance'
                            ? 'We are waiting for a delivery partner to accept this route.'
                            : 'Live partner location and route updates are available.' ?>
                    </p>
                    <?php if ($shopRoute !== []): ?>
                        <ol class="route-stops" aria-label="Pickup route">
                            <?php foreach ($shopRoute as $shop): ?>
                                <li><span class="route-number"><?= (int)$shop['pickup_order'] ?></span><?= customerOrderConfirmationEscape($shop['shop_name']) ?></li>
                            <?php endforeach; ?>
                            <li><span class="route-number destination">D</span>Your delivery address</li>
                        </ol>
                    <?php endif; ?>
                </div>
            </section>

            <aside>
                <section
                    id="partner-card"
                    class="panel partner-card"
                    <?= $order['tracking_id'] === null
                        || in_array($order['tracking_status'], ['pending_partner_acceptance', 'delivered'], true)
                        ? 'hidden'
                        : '' ?>
                    aria-label="Delivery partner details"
                >
                    <div class="partner-top">
                        <div class="partner-profile">
                            <img class="partner-photo" src="<?= customerOrderConfirmationEscape($partnerImageUrl) ?>" alt="Delivery partner profile">
                            <div>
                                <strong id="partner-name" class="partner-name"><?= customerOrderConfirmationEscape($order['delivery_person_name'] ?? 'Delivery partner') ?></strong>
                                <p id="partner-status"><?= customerOrderConfirmationEscape(customerOrderConfirmationStatusLabel($order['tracking_status'])) ?></p>
                                <span class="verified-badge">Identity verified</span>
                            </div>
                        </div>
                        <?php if ($order['delivery_person_phone'] !== null
                            && $order['tracking_status'] !== 'delivered'): ?>
                            <a id="partner-call" class="call-button" href="tel:<?= customerOrderConfirmationEscape(preg_replace('/[^0-9+]/', '', (string)$order['delivery_person_phone'])) ?>">Call partner</a>
                        <?php else: ?>
                            <a id="partner-call" class="call-button" href="#" hidden>Call partner</a>
                        <?php endif; ?>
                    </div>
                </section>

                <?php if ($order['tracking_id'] !== null): ?>
                    <section id="order-feedback-panel" class="panel feedback-panel" data-order-feedback
                        aria-labelledby="order-feedback-title"
                        data-api="/Maps/api/order-feedback.php?id=<?= (int)$order['tracking_id'] ?>"
                        data-csrf="<?= customerOrderConfirmationEscape($mapsCsrfToken) ?>"
                        <?= $order['tracking_status'] !== 'delivered' ? 'hidden' : '' ?>>
                        <div class="feedback-heading">
                            <p class="feedback-eyebrow">ORDER FEEDBACK</p>
                            <h2 id="order-feedback-title">How was your order?</h2>
                            <p>Please share your genuine experience. Your feedback helps us to improve the store's and delivery experience.</p>
                        </div>
                        <div class="feedback-grid">
                        <?php foreach ($feedbackStores as $shop): ?>
                            <form class="feedback-recipient" data-feedback-form data-recipient="shopkeeper"
                                data-shop-id="<?= (int)$shop['shop_id'] ?>">
                                <div>
                                    <p class="feedback-recipient-type">Store experience</p>
                                <h3><?= customerOrderConfirmationEscape($shop['shop_name']) ?></h3>
                                </div>
                                <fieldset class="feedback-rating">
                                    <legend>Your rating <span class="feedback-required">Required</span></legend>
                                    <div class="star-rating">
                                    <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                                        <input id="feedback-shop-<?= (int)$shop['shop_id'] ?>-<?= $rating ?>" type="radio"
                                            name="rating" value="<?= $rating ?>" required>
                                        <label for="feedback-shop-<?= (int)$shop['shop_id'] ?>-<?= $rating ?>"
                                            data-star="<?= $rating ?>" aria-label="<?= $rating ?> stars">★</label>
                                    <?php endfor; ?>
                                    </div>
                                    <p class="feedback-rating-caption">
                                        <span>1 = Not great</span>
                                        <span class="feedback-rating-value" data-rating-value aria-live="polite">Select a star</span>
                                        <span>5 = Excellent</span>
                                    </p>
                                </fieldset>
                                <label class="feedback-concern" data-feedback-concern>
                                    <span class="feedback-concern-title">What could we improve? <small>Required for ratings below 3</small></span>
                                    <textarea name="comment" maxlength="1000" placeholder="Tell us what happened so we can improve."></textarea>
                                </label>
                                <button type="submit">Send store feedback</button>
                                <p class="feedback-status" data-feedback-status role="status" aria-live="polite" aria-atomic="true"></p>
                            </form>
                        <?php endforeach; ?>
                        <form class="feedback-recipient" data-feedback-form data-recipient="delivery_partner">
                            <div>
                                <p class="feedback-recipient-type">Delivery partner experience</p>
                            <h3>Delivery partner</h3>
                            </div>
                            <fieldset class="feedback-rating">
                                <legend>Your rating <span class="feedback-required">Required</span></legend>
                                <div class="star-rating">
                                <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                                    <input id="feedback-driver-<?= $rating ?>" type="radio" name="rating" value="<?= $rating ?>" required>
                                    <label for="feedback-driver-<?= $rating ?>" data-star="<?= $rating ?>" aria-label="<?= $rating ?> stars">★</label>
                                <?php endfor; ?>
                                </div>
                                <p class="feedback-rating-caption">
                                    <span>1 = Not great</span>
                                    <span class="feedback-rating-value" data-rating-value aria-live="polite">Select a star</span>
                                    <span>5 = Excellent</span>
                                </p>
                            </fieldset>
                            <label class="feedback-concern" data-feedback-concern>
                                <span class="feedback-concern-title">What could we improve? <small>Required for ratings below 3</small></span>
                                <textarea name="comment" maxlength="1000" placeholder="Tell us what happened so we can improve."></textarea>
                            </label>
                            <button type="submit">Send delivery feedback</button>
                            <p class="feedback-status" data-feedback-status role="status" aria-live="polite" aria-atomic="true"></p>
                        </form>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if ($order['tracking_id'] !== null
                    && !in_array($order['tracking_status'], ['delivered', 'cancelled'], true)): ?>
                    <section id="delivery-instructions-panel" class="panel instruction-panel" data-delivery-instructions
                        data-api="/Maps/api/delivery-instructions.php?id=<?= (int)$order['tracking_id'] ?>"
                        data-csrf="<?= customerOrderConfirmationEscape($mapsCsrfToken) ?>">
                        <h2>Delivery instructions</h2>
                        <p>Send instructions to the delivery partner and each pickup store.</p>
                        <form class="instruction-form" data-instruction-form data-recipient="delivery_partner">
                            <label for="delivery-partner-instruction">For the delivery partner</label>
                            <textarea id="delivery-partner-instruction" name="instruction" maxlength="500"
                                placeholder="Example: Keep the order at the main gate and do not ring the bell."
                                data-instruction-input required></textarea>
                            <button type="submit">Send to delivery partner</button>
                            <p class="instruction-status" data-instruction-status role="status" aria-live="polite"></p>
                        </form>
                        <?php foreach ($shopRoute as $shop): ?>
                            <form class="instruction-form" data-instruction-form data-recipient="shopkeeper"
                                data-shop-id="<?= (int)$shop['shop_id'] ?>">
                                <label for="shop-instruction-<?= (int)$shop['shop_id'] ?>">For <?= customerOrderConfirmationEscape($shop['shop_name']) ?></label>
                                <textarea id="shop-instruction-<?= (int)$shop['shop_id'] ?>" name="instruction" maxlength="500"
                                    placeholder="Example: The partner will collect this order and leave it at the main gate."
                                    data-instruction-input required></textarea>
                                <button type="submit">Send to shopkeeper</button>
                                <p class="instruction-status" data-instruction-status role="status" aria-live="polite"></p>
                            </form>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>

                <section class="panel push-control" data-customer-push
                    data-csrf-token="<?= customerOrderConfirmationEscape($_SESSION['customer_push_csrf']) ?>"
                    data-vapid-public-key="<?= customerOrderConfirmationEscape($pushPublicKey) ?>"
                    data-push-config-issues="<?= customerOrderConfirmationEscape($pushIssues) ?>">
                    <h2>Delivery notifications</h2>
                    <p data-customer-push-status role="status" aria-live="polite">Checking delivery notifications…</p>
                    <button type="button" data-customer-push-enable hidden>Enable notifications</button>
                </section>

            </aside>
        </div>
    <?php endif; ?>
</main>
<?php if ($order && $order['tracking_id'] !== null): ?>
    <script>
        (function () {
            const trackingId = <?= (int)$order['tracking_id'] ?>;
            const apiUrl = '/Maps/api/customer-tracking.php?id=' + trackingId;
            const statusTitle = document.getElementById('tracking-status-title');
            const statusCopy = document.getElementById('tracking-status-copy');
            const partnerCard = document.getElementById('partner-card');
            const partnerName = document.getElementById('partner-name');
            const partnerStatus = document.getElementById('partner-status');
            const partnerCall = document.getElementById('partner-call');
            const trackingFrame = document.getElementById('tracking-frame');
            const recenterMap = document.getElementById('order-recenter-map');
            const headerEstimatedArrival = document.getElementById('header-estimated-arrival');
            const deliveryInstructionsPanel = document.getElementById('delivery-instructions-panel');
            const orderFeedbackPanel = document.getElementById('order-feedback-panel');
            const labels = {
                pending_partner_acceptance: 'Finding a delivery partner',
                assigned: 'Delivery partner assigned',
                going_to_shop: 'Partner is going to the shop',
                arrived_at_shop: 'Partner arrived at the shop',
                collecting: 'Partner is collecting your order',
                picked_up: 'Order collected',
                in_transit: 'On the way to you',
                delivered: 'Delivered',
                cancelled: 'Delivery cancelled'
            };

            function updateTracking(tracking) {
                if (!tracking) return;
                const status = String(tracking.status || 'pending_partner_acceptance');
                const pending = status === 'pending_partner_acceptance';
                statusTitle.textContent = labels[status] || labels.pending_partner_acceptance;
                statusCopy.textContent = pending
                    ? 'We are waiting for a delivery partner to accept this route.'
                    : 'Live partner location and route updates are available.';
                if (deliveryInstructionsPanel) {
                    deliveryInstructionsPanel.hidden = ['delivered', 'cancelled'].includes(status);
                }
                if (orderFeedbackPanel) {
                    orderFeedbackPanel.hidden = status !== 'delivered';
                    if (status === 'delivered') {
                        window.dispatchEvent(new Event('buddydukaan:feedback-available'));
                    }
                }
                partnerCard.hidden = pending || status === 'delivered';
                if (pending) return;
                partnerName.textContent = tracking.delivery_person_name || 'Delivery partner';
                partnerStatus.textContent = labels[status] || labels.assigned;
                const phone = String(tracking.delivery_person_phone || '').replace(/[^0-9+]/g, '');
                partnerCall.hidden = status === 'delivered' || phone === '';
                partnerCall.href = phone === '' ? '#' : 'tel:' + phone;
            }

            async function refreshTracking() {
                try {
                    const response = await fetch(apiUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    const result = await response.json();
                    if (response.ok && result.tracking) updateTracking(result.tracking);
                } catch (error) {
                    console.warn('Live order status could not be refreshed:', error);
                }

            }

            window.addEventListener('message', function (event) {
                if (event.origin !== window.location.origin
                    || event.source !== trackingFrame.contentWindow
                    || !event.data
                    || event.data.type !== 'buddydukaan:eta-update') {
                    return;
                }
                const eta = event.data.eta || 'ETA unavailable';
                headerEstimatedArrival.textContent = eta;
            });

            recenterMap?.addEventListener('click', function () {
                trackingFrame.contentWindow?.postMessage({
                    type: 'buddydukaan:recenter-map',
                }, window.location.origin);
            });

            refreshTracking();
            window.setInterval(refreshTracking, 5000);
        }());
    </script>
<?php endif; ?>
<script src="/Maps/assets/map-drawer.js" defer></script>
<script src="/cust/customer-push-notifications.js" defer></script>
<script src="/Maps/assets/delivery-instructions.js" defer></script>
<script src="/Maps/assets/order-feedback.js?v=2" defer></script>
</body>
</html>
