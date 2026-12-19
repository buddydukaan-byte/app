<?php

require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/TrackingService.php';

DeliveryAuth::startSession();
$deliveryAuth = new DeliveryAuth();
$deliveryPerson = $deliveryAuth->currentUser();
if (!$deliveryPerson) {
    header('Location: /Delivery/');
    exit;
}

try {
    $assignments = (new TrackingService())->activeForDriver((int)$deliveryPerson['id']);
} catch (Throwable $exception) {
    error_log('Delivery map assignments could not be loaded: ' . $exception->getMessage());
    http_response_code(503);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="stylesheet" href="/Maps/assets/tracking.css">
        <link rel="stylesheet" href="/cust/theme.css?v=4">
        <script src="/cust/theme.js?v=4" defer></script>
        <title>Tracking setup required | BuddyDukaan</title>
    </head>
    <body>
        <main class="not-found">
            <section class="not-found-card">
                <span class="brand-mark">B</span>
                <h1>Tracking setup required</h1>
                <p>Delivery tracking storage is unavailable. Apply <code>database/delivery_tracking.sql</code>, then reload this page.</p>
                <a class="primary-link" href="/Delivery/dashboard.php">Back to dashboard</a>
            </section>
        </main>
    </body>
    </html>
    <?php
    exit;
}
$requestedTrackingId = filter_var($_GET['tracking_id'] ?? null, FILTER_VALIDATE_INT);
$selectedTrackingId = null;
if ($requestedTrackingId !== false && $requestedTrackingId !== null && $requestedTrackingId > 0) {
    foreach ($assignments as $assignment) {
        if ((int)$assignment['id'] === $requestedTrackingId) {
            $selectedTrackingId = $requestedTrackingId;
            break;
        }
    }
}
$initialData = mapsJsonForHtml([
    'assignments' => $assignments,
    'selected_tracking_id' => $selectedTrackingId,
]);
$googleMapsApiKey = (string)($_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '');
$csrfToken = mapsCsrfToken();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <title>Live delivery map | BuddyDukaan</title>
    <link rel="stylesheet" href="/Maps/assets/tracking.css">
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
<div
    id="tracking-app"
    class="tracking-app"
    data-mode="driver"
    data-api="/Delivery/tracking-api.php"
    data-route-api="/Delivery/tracking-api.php"
    data-google-key="<?= mapsEscape($googleMapsApiKey) ?>"
    data-csrf="<?= mapsEscape($csrfToken) ?>"
>
    <header class="tracking-header">
        <a class="brand" href="/Delivery/dashboard.php"><span class="brand-mark">B</span><span>BuddyDukaan <small>Delivery</small></span></a>
        <div class="header-actions">
            <span class="live-pill"><i></i> Live delivery map</span>
            <a class="header-link" href="/Delivery/dashboard.php">Dashboard</a>
        </div>
    </header>
    <main class="tracking-layout">
        <aside class="tracking-panel">
            <div class="panel-heading">
                <p class="eyebrow">YOUR ROUTE</p>
                <h1>Delivery tracking</h1>
                <p class="muted">Share your location while an assigned delivery is active.</p>
            </div>
            <section id="no-assignment" class="empty-card" hidden>
                <div class="empty-icon">⌖</div>
                <h2>No active deliveries</h2>
                <p>Your assigned deliveries will appear here. Location sharing starts only after you choose to enable it.</p>
            </section>
            <section id="assignment-card" class="route-card" hidden>
                <label class="assignment-label" for="assignment-select">Active assignment</label>
                <select id="assignment-select" class="assignment-select"></select>
                <div class="order-line">
                    <span id="status-chip" class="status-chip">Assigned</span>
                    <span id="order-reference" class="order-reference"></span>
                </div>
                <div class="eta-card">
                    <span class="eta-icon">↗</span>
                    <div><span class="muted">Estimated arrival</span><strong id="eta-value">Calculating route…</strong></div>
                    <span id="distance-value" class="distance-value"></span>
                </div>
                <div id="stop-list" class="stop-list"></div>
                <section id="delivery-instructions-card" class="delivery-instructions-card" hidden>
                    <h2>Customer delivery instructions</h2>
                    <p id="delivery-partner-instruction" class="delivery-instruction-text"></p>
                    <div id="shop-instructions-list" class="shop-instructions-list"></div>
                </section>
                <div class="map-actions">
                    <button id="traffic-toggle" class="map-action" type="button" aria-pressed="true"><span>◉</span> Traffic on</button>
                    <button id="recenter-map" class="map-action" type="button"><span>◎</span> Recenter</button>
                </div>
                <div class="driver-tools">
                    <button id="share-location" class="primary-button" type="button">Start location sharing</button>
                    <p id="location-state" class="field-status" role="status">Location sharing is off.</p>
                    <div class="status-actions">
                        <button id="advance-status" class="secondary-button" type="button" hidden></button>
                    </div>
                </div>
            </section>
            <section id="marker-details" class="marker-details" aria-live="polite">
                <span class="details-dot"></span><span>Tap a map marker or stop to see its details.</span>
            </section>
        </aside>
        <section class="map-stage" aria-label="Interactive delivery map">
            <div id="tracking-map" class="tracking-map"></div>
            <div id="map-message" class="map-message">Loading BuddyDukaan map…</div>
            <div class="map-legend"><span><i class="legend-driver"></i> Delivery person</span><span><i class="legend-store"></i> Store</span><span><i class="legend-destination"></i> Destination</span></div>
            <div class="map-zoom">
                <button id="zoom-in" type="button" aria-label="Zoom in">+</button>
                <button id="zoom-out" type="button" aria-label="Zoom out">−</button>
            </div>
        </section>
    </main>
</div>
<script id="tracking-initial" type="application/json"><?= $initialData ?></script>
<script src="/Maps/assets/tracking.js" defer></script>
</body>
</html>
