<?php

require_once __DIR__ . '/../_common.php';
require_once __DIR__ . '/../TrackingService.php';
require_once __DIR__ . '/../RouteService.php';

try {
    $customerId = mapsCustomerId();
    if ($customerId === null) {
        mapsJsonResponse(['error' => 'Sign in to view this delivery.'], 401);
    }

    $trackingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($trackingId === false || $trackingId < 1) {
        mapsJsonResponse(['error' => 'Tracking record not found.'], 404);
    }

    $trackingService = new TrackingService();
    $tracking = $trackingService->getForCustomer($trackingId, $customerId);
    if ($tracking === null) {
        mapsJsonResponse(['error' => 'Tracking record not found.'], 404);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $payload = mapsJsonBody();
        if (($payload['action'] ?? null) !== 'route') {
            mapsJsonResponse(['error' => 'Unknown tracking action.'], 400);
        }
        mapsJsonResponse(['route' => RouteService::compute($payload)]);
    }

    mapsJsonResponse(['tracking' => $tracking]);
} catch (Throwable $exception) {
    error_log('Customer delivery tracking request failed: ' . $exception->getMessage());
    mapsJsonResponse(['error' => 'Could not load delivery tracking right now.'], 500);
}
