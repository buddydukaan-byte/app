<?php

$dashboard = file_get_contents(__DIR__ . '/../Delivery/dashboard.php');
$trackingService = file_get_contents(__DIR__ . '/../Maps/TrackingService.php');
$trackingApi = file_get_contents(__DIR__ . '/../Delivery/tracking-api.php');
$confirmation = file_get_contents(__DIR__ . '/../cust/order-confirmation.php');
$trackingPage = file_get_contents(__DIR__ . '/../Maps/driver.php');
$trackingScript = file_get_contents(__DIR__ . '/../Maps/assets/tracking.js');

if ($dashboard === false || $trackingService === false || $trackingApi === false
    || $confirmation === false || $trackingPage === false || $trackingScript === false) {
    throw new RuntimeException('Delivery acceptance sources could not be read.');
}

foreach ([
    'data-accept-delivery',
    'Accept delivery request',
    "new URL('.', window.location.href)",
    "new URL('tracking-api.php', deliveryPortalUrl)",
    'fetch(trackingApiUrl.href',
    "action: 'status'",
    "status: 'assigned'",
    'async function assignmentWasAccepted(trackingId)',
    "new URL('tracking-api.php?action=assignments', deliveryPortalUrl)",
    "assignment.status !== 'pending_partner_acceptance'",
    "window.location.assign(",
    "new URL('tracking.php', deliveryPortalUrl)",
    "trackingUrl.searchParams.set('tracking_id', String(trackingId))",
] as $fragment) {
    if (!str_contains($dashboard, $fragment)) {
        throw new RuntimeException('Dashboard acceptance fragment is missing: ' . $fragment);
    }
}

if (!str_contains($trackingPage, "'selected_tracking_id' => \$selectedTrackingId")
    || !str_contains($trackingScript, 'data.selected_tracking_id')
    || !str_contains($trackingScript, 'selectedAssignmentId = String(selected.id)')) {
    throw new RuntimeException('An accepted assignment must open the corresponding tracking route.');
}

foreach ([
    "'pending_partner_acceptance' => 'assigned'",
    'if ($currentStatus === $nextStatus)',
    "accepted_at = CASE WHEN ? = \\'assigned\\' THEN NOW()",
    'CustomerPushNotifications::sendTrackingUpdate',
] as $fragment) {
    if (!str_contains($trackingService, $fragment)) {
        throw new RuntimeException('Acceptance service fragment is missing: ' . $fragment);
    }
}

foreach ([
    "payload['action'] === 'status'",
    "payload['action'] === 'route'",
    'RouteService::compute',
    '$trackingService->updateStatus',
] as $fragment) {
    if (!str_contains($trackingApi, $fragment)) {
        throw new RuntimeException('Acceptance API fragment is missing: ' . $fragment);
    }
}
if (strpos($trackingApi, "ini_set('display_errors', '0');") === false
    || strpos($trackingApi, "ini_set('display_errors', '0');") > strpos($trackingApi, "require_once __DIR__ . '/../src/DeliveryAuth.php';")) {
    throw new RuntimeException('The tracking API must not leak PHP warning markup into JSON responses.');
}

foreach ([
    'window.setInterval(refreshTracking, 5000)',
    'partnerCard.hidden = pending',
] as $fragment) {
    if (!str_contains($confirmation, $fragment)) {
        throw new RuntimeException('Customer real-time status fragment is missing: ' . $fragment);
    }
}

echo "Delivery dashboard acceptance test passed.\n";
