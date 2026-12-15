<?php

$dashboard = file_get_contents(__DIR__ . '/../Delivery/dashboard.php');
$trackingService = file_get_contents(__DIR__ . '/../Maps/TrackingService.php');
$trackingApi = file_get_contents(__DIR__ . '/../Delivery/tracking-api.php');
$confirmation = file_get_contents(__DIR__ . '/../cust/order-confirmation.php');

if ($dashboard === false || $trackingService === false || $trackingApi === false || $confirmation === false) {
    throw new RuntimeException('Delivery acceptance sources could not be read.');
}

foreach ([
    'data-accept-delivery',
    'Accept delivery request',
    "action: 'status'",
    "status: 'assigned'",
    'window.location.reload',
] as $fragment) {
    if (!str_contains($dashboard, $fragment)) {
        throw new RuntimeException('Dashboard acceptance fragment is missing: ' . $fragment);
    }
}

foreach ([
    "'pending_partner_acceptance' => 'assigned'",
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

foreach ([
    'window.setInterval(refreshTracking, 5000)',
    'partnerCard.hidden = pending',
] as $fragment) {
    if (!str_contains($confirmation, $fragment)) {
        throw new RuntimeException('Customer real-time status fragment is missing: ' . $fragment);
    }
}

echo "Delivery dashboard acceptance test passed.\n";
