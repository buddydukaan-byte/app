<?php

require_once __DIR__ . '/../_common.php';
require_once __DIR__ . '/../TrackingService.php';

try {
    $customerId = mapsCustomerId();
    if ($customerId === null) {
        mapsJsonResponse(['error' => 'Sign in to view this delivery.'], 401);
    }

    $trackingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($trackingId === false || $trackingId < 1) {
        mapsJsonResponse(['error' => 'Tracking record not found.'], 404);
    }

    $tracking = (new TrackingService())->getForCustomer($trackingId, $customerId);
    if ($tracking === null) {
        mapsJsonResponse(['error' => 'Tracking record not found.'], 404);
    }

    mapsJsonResponse(['tracking' => $tracking]);
} catch (Throwable $exception) {
    error_log('Customer delivery tracking request failed: ' . $exception->getMessage());
    mapsJsonResponse(['error' => 'Could not load delivery tracking right now.'], 500);
}
