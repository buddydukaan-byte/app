<?php

require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/TrackingService.php';

$loadFailed = false;
try {
    $customerId = mapsCustomerId();
    if ($customerId === null) {
        header('Location: /cust/sign_in.php');
        exit;
    }

    $trackingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $tracking = $trackingId === false || $trackingId < 1
        ? null
        : (new TrackingService())->getForCustomer($trackingId, $customerId);
} catch (Throwable $exception) {
    error_log('Customer tracking page failed to load: ' . $exception->getMessage());
    $tracking = null;
    $loadFailed = true;
    http_response_code(500);
}
if ($tracking === null && !$loadFailed) {
    http_response_code(404);
}

$initialData = mapsJsonForHtml(['tracking' => $tracking]);
$googleMapsApiKey = (string)($_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '');
$isEmbed = ($_GET['embed'] ?? '') === '1';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <title>Track your delivery | BuddyDukaan</title>
    <link rel="stylesheet" href="/Maps/assets/tracking.css">
</head>
<body>
<?php if ($tracking === null): ?>
    <main class="not-found">
        <div class="not-found-card">
            <span class="brand-mark">B</span>
            <p class="eyebrow">BUDDYDUKAAN DELIVERY</p>
            <h1><?= $loadFailed ? 'Tracking is temporarily unavailable' : 'Tracking link unavailable' ?></h1>
            <p><?= $loadFailed
                ? 'We could not load this delivery right now. Please try again later.'
                : 'This delivery could not be found for your account. Check the link or return to your customer dashboard.' ?></p>
            <a class="primary-link" href="/cust/dashboard.php">Go to dashboard</a>
        </div>
    </main>
<?php else: ?>
    <div
        id="tracking-app"
        class="tracking-app<?= $isEmbed ? ' tracking-app-embed' : '' ?>"
        data-mode="customer"
        data-api="/Maps/api/customer-tracking.php?id=<?= (int)$tracking['id'] ?>"
        data-route-api="/Maps/api/customer-tracking.php?id=<?= (int)$tracking['id'] ?>"
        data-google-key="<?= mapsEscape($googleMapsApiKey) ?>"
        data-route-color="#111111"
        data-map-style="cart"
    >
        <?php if (!$isEmbed): ?>
        <header class="tracking-header">
            <a class="brand" href="/cust/dashboard.php"><span class="brand-mark">B</span><span>BuddyDukaan <small>Order tracking</small></span></a>
            <div class="header-actions">
                <span class="live-pill"><i></i> Delivery updates</span>
                <a class="header-link" href="/cust/dashboard.php">Customer dashboard</a>
            </div>
        </header>
        <?php endif; ?>
        <main class="tracking-layout">
            <?php if (!$isEmbed): ?>
            <aside class="tracking-panel">
                <div class="panel-heading">
                    <p class="eyebrow">YOUR DELIVERY</p>
                    <h1>Track your order</h1>
                    <p class="muted">Live location is shared while your delivery is active.</p>
                </div>
                <section id="assignment-card" class="route-card">
                    <div class="order-line">
                        <span id="status-chip" class="status-chip">Assigned</span>
                        <span id="order-reference" class="order-reference"></span>
                    </div>
                    <div class="eta-card">
                        <span class="eta-icon">↗</span>
                        <div><span class="muted">Estimated arrival</span><strong id="eta-value">Calculating route…</strong></div>
                        <span id="distance-value" class="distance-value"></span>
                    </div>
                    <div class="driver-card">
                        <span class="driver-avatar">✦</span>
                        <span><small>Your delivery person</small><strong id="driver-name">Waiting for assignment</strong></span>
                        <span id="last-updated" class="last-updated">Waiting for location</span>
                    </div>
                    <div class="partner-actions">
                        <span class="verified-badge">Identity verified</span>
                        <a id="driver-call" class="call-button" href="#" hidden>Call partner</a>
                    </div>
                    <div id="stop-list" class="stop-list"></div>
                    <div class="map-actions">
                        <button id="traffic-toggle" class="map-action" type="button" aria-pressed="true"><span>◉</span> Traffic on</button>
                        <button id="recenter-map" class="map-action" type="button"><span>◎</span> Recenter</button>
                    </div>
                    <p id="location-state" class="field-status" role="status">Waiting for the delivery person to share a location.</p>
                </section>
                <section id="marker-details" class="marker-details" aria-live="polite">
                    <span class="details-dot"></span><span>Tap a map marker or stop to see its details.</span>
                </section>
            </aside>
            <?php endif; ?>
            <section class="map-stage" aria-label="Interactive delivery map">
                <div id="tracking-map" class="tracking-map"></div>
                <?php if ($isEmbed): ?>
                <?php endif; ?>
                <div id="map-message" class="map-message">Loading BuddyDukaan map…</div>
                <div class="map-legend"><span><img class="legend-driver" src="/images/delivery-scooter.png" alt="" aria-hidden="true"> Delivery person</span><span><i class="legend-store"></i> Store</span><span><i class="legend-destination"></i> Destination</span></div>
                <div class="map-zoom">
                    <button id="zoom-in" type="button" aria-label="Zoom in">+</button>
                    <button id="zoom-out" type="button" aria-label="Zoom out">−</button>
                    <button id="recenter-map" type="button" aria-label="Recenter map" title="Recenter map">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <circle cx="12" cy="12" r="4"></circle>
                            <path d="M12 2v4M12 18v4M2 12h4M18 12h4"></path>
                        </svg>
                    </button>
                </div>
            </section>
        </main>
    </div>
    <script id="tracking-initial" type="application/json"><?= $initialData ?></script>
    <script src="/Maps/assets/tracking.js" defer></script>
<?php endif; ?>
</body>
</html>
