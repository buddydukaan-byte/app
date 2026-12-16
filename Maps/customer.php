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
    $feedbackStores = $tracking === null
        ? []
        : (new TrackingService())->feedbackStoresForCustomer($trackingId, $customerId);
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
$mapsCsrfToken = mapsCsrfToken();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17613a">
    <title>Track your delivery | BuddyDukaan</title>
    <link rel="stylesheet" href="/Maps/assets/tracking.css?v=3">
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <link rel="stylesheet" href="/Maps/assets/order-feedback.css?v=1">
    <script src="/cust/theme.js?v=4" defer></script>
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
        data-csrf="<?= mapsEscape($mapsCsrfToken) ?>"
        data-route-color="#111111"
        data-map-style="cart"
    >
        <?php if (!$isEmbed): ?>
        <header class="tracking-header">
            <a class="tracking-back-link" href="/cust/history.php" aria-label="Back to order history" title="Back to order history">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M19 12H5M12 19l-7-7 7-7"></path>
                </svg>
            </a>
            <a class="brand" href="/cust/dashboard.php"><span class="brand-mark">B</span><span>BuddyDukaan <small>Order tracking</small></span></a>
            <div class="header-actions">
                <?php if (!in_array($tracking['status'], ['delivered', 'cancelled'], true)): ?>
                <span class="live-pill"><i></i> Delivery updates</span>
                <?php endif; ?>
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
                    <div id="driver-card" class="driver-card" <?= $tracking['status'] === 'delivered' ? 'hidden' : '' ?>>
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
            <section class="map-stage" aria-label="Interactive delivery map"
                <?= !$isEmbed ? 'data-map-drawer data-map-drawer-content' : '' ?>>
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
                <?php if (!$isEmbed): ?>
                <button class="map-drawer-toggle" type="button" data-map-drawer-toggle
                    aria-controls="tracking-map" aria-expanded="false" aria-label="Expand map">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                        <path d="m6 9 6 6 6-6"></path>
                    </svg>
                    <span data-map-drawer-label>Show map</span>
                </button>
                <?php endif; ?>
            </section>
        </main>
        <?php if (!$isEmbed): ?>
        <section class="instruction-panel customer-instruction-panel" data-delivery-instructions
            data-api="/Maps/api/delivery-instructions.php?id=<?= (int)$tracking['id'] ?>"
            data-csrf="<?= mapsEscape($mapsCsrfToken) ?>">
            <div class="panel-heading">
                <p class="eyebrow">CUSTOMER NOTES</p>
                <h2>Delivery instructions</h2>
                <p class="muted">Send notes to the delivery partner and each pickup store.</p>
            </div>
            <form class="instruction-form" data-instruction-form data-recipient="delivery_partner">
                <label for="map-delivery-partner-instruction">For the delivery partner</label>
                <textarea id="map-delivery-partner-instruction" name="instruction" maxlength="500"
                    placeholder="Example: Keep the order at the main gate and do not ring the bell."
                    data-instruction-input required></textarea>
                <button type="submit">Send to delivery partner</button>
                <p class="instruction-status" data-instruction-status role="status" aria-live="polite"></p>
            </form>
            <?php foreach ($tracking['stops'] as $stop): ?>
                <?php if ($stop['shop_id'] !== null): ?>
                    <form class="instruction-form" data-instruction-form data-recipient="shopkeeper"
                        data-shop-id="<?= (int)$stop['shop_id'] ?>">
                        <label for="map-shop-instruction-<?= (int)$stop['shop_id'] ?>">For <?= mapsEscape($stop['store_name']) ?></label>
                        <textarea id="map-shop-instruction-<?= (int)$stop['shop_id'] ?>" name="instruction" maxlength="500"
                            placeholder="Example: The partner will collect this order and leave it at the main gate."
                            data-instruction-input required></textarea>
                        <button type="submit">Send to shopkeeper</button>
                        <p class="instruction-status" data-instruction-status role="status" aria-live="polite"></p>
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <?php if (!$isEmbed): ?>
        <section class="feedback-panel customer-feedback-panel" data-order-feedback aria-labelledby="order-feedback-title"
            data-api="/Maps/api/order-feedback.php?id=<?= (int)$tracking['id'] ?>"
            data-csrf="<?= mapsEscape($mapsCsrfToken) ?>"
            <?= $tracking['status'] !== 'delivered' ? 'hidden' : '' ?>>
            <div class="feedback-heading">
                <p class="feedback-eyebrow">ORDER FEEDBACK</p>
                <h2 id="order-feedback-title">How was your order?</h2>
                <p>Please share your genuine experience. Your feedback helps us to improve the store's and delivery experience.</p>
            </div>
            <div class="feedback-grid">
            <?php foreach ($feedbackStores as $store): ?>
                    <form class="feedback-recipient" data-feedback-form data-recipient="shopkeeper"
                        data-shop-id="<?= (int)$store['shop_id'] ?>">
                        <div>
                            <p class="feedback-recipient-type">Store experience</p>
                        <h3><?= mapsEscape($store['store_name']) ?></h3>
                        </div>
                        <fieldset class="feedback-rating">
                            <legend>Your rating <span class="feedback-required">Required</span></legend>
                            <div class="star-rating">
                            <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                                <input id="map-feedback-shop-<?= (int)$store['shop_id'] ?>-<?= $rating ?>" type="radio"
                                    name="rating" value="<?= $rating ?>" required>
                                <label for="map-feedback-shop-<?= (int)$store['shop_id'] ?>-<?= $rating ?>"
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
                        <input id="map-feedback-driver-<?= $rating ?>" type="radio" name="rating" value="<?= $rating ?>" required>
                        <label for="map-feedback-driver-<?= $rating ?>" data-star="<?= $rating ?>" aria-label="<?= $rating ?> stars">★</label>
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
            <a class="concern-link" href="/cust/order-concern.php?reference=<?= mapsEscape(rawurlencode($tracking['order_reference'])) ?>">Raise a concern or complaint</a>
        </section>
        <?php endif; ?>
    </div>
    <script id="tracking-initial" type="application/json"><?= $initialData ?></script>
    <script src="/Maps/assets/tracking.js?v=2" defer></script>
    <script src="/Maps/assets/delivery-instructions.js" defer></script>
    <script src="/Maps/assets/order-feedback.js?v=2" defer></script>
    <script src="/Maps/assets/map-drawer.js" defer></script>
<?php endif; ?>
</body>
</html>
