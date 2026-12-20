<?php

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/../Maps/_common.php';
require_once __DIR__ . '/../Maps/TrackingService.php';
require_once __DIR__ . '/../Maps/RouteService.php';

try {
    DeliveryAuth::startSession();
    $deliveryAuth = new DeliveryAuth();
    $deliveryPerson = $deliveryAuth->currentUser();
} catch (Throwable $exception) {
    error_log('Delivery tracking authentication failed: ' . $exception->getMessage());
    mapsJsonResponse(['error' => 'Could not authenticate delivery tracking right now.'], 500);
}
if (!$deliveryPerson) {
    mapsJsonResponse(['error' => 'Sign in to access delivery tracking.'], 401);
}

try {
    $trackingService = new TrackingService();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (($_GET['action'] ?? '') !== 'assignments') {
            mapsJsonResponse(['error' => 'Unknown tracking action.'], 400);
        }
        mapsJsonResponse([
            'assignments' => $trackingService->activeForDriver((int)$deliveryPerson['id']),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: GET, POST');
        mapsJsonResponse(['error' => 'Method not allowed.'], 405);
    }

    $payload = mapsJsonBody();
    if (!mapsVerifyCsrf($payload['csrf'] ?? null)) {
        mapsJsonResponse(['error' => 'This tracking form expired. Reload the page and try again.'], 403);
    }

    $trackingId = filter_var($payload['tracking_id'] ?? null, FILTER_VALIDATE_INT);
    if ($trackingId === false || $trackingId < 1 || !is_string($payload['action'] ?? null)) {
        mapsJsonResponse(['error' => 'Invalid tracking request.'], 400);
    }

    if ($payload['action'] === 'route') {
        $assignments = $trackingService->activeForDriver((int)$deliveryPerson['id']);
        $belongsToDriver = false;
        foreach ($assignments as $assignment) {
            if ((int)$assignment['id'] === $trackingId) {
                $belongsToDriver = true;
                break;
            }
        }
        if (!$belongsToDriver) {
            mapsJsonResponse(['error' => 'That delivery request is not available to your account.'], 404);
        }
        mapsJsonResponse(['route' => RouteService::compute($payload)]);
    }

    if ($payload['action'] === 'location') {
        $number = static function (array $source, string $key): ?float {
            if (!array_key_exists($key, $source) || $source[$key] === null) {
                return null;
            }

            if (!is_numeric($source[$key])) {
                throw new InvalidArgumentException('A location value is invalid.');
            }
            $value = (float)$source[$key];
            if (!is_finite($value)) {
                throw new InvalidArgumentException('A location value is invalid.');
            }
            return $value;
        };
        $latitude = $number($payload, 'latitude');
        $longitude = $number($payload, 'longitude');
        if ($latitude === null || $longitude === null) {
            mapsJsonResponse(['error' => 'A valid GPS location is required.'], 422);
        }

        $trackingService->updateDriverLocation(
            $trackingId,
            (int)$deliveryPerson['id'],
            $latitude,
            $longitude,
            $number($payload, 'accuracy'),
            $number($payload, 'heading'),
            $number($payload, 'speed')
        );
        mapsJsonResponse(['success' => true]);
    }

    if ($payload['action'] === 'pickup') {
        $trackingService->completeNextPickup(
            $trackingId,
            (int)$deliveryPerson['id']
        );
        mapsJsonResponse(['success' => true]);
    }

    if ($payload['action'] === 'status' && is_string($payload['status'] ?? null)) {
        $trackingService->updateStatus(
            $trackingId,
            (int)$deliveryPerson['id'],
            $payload['status']
        );
        mapsJsonResponse(['success' => true]);
    }

    mapsJsonResponse(['error' => 'Unknown tracking action.'], 400);
} catch (InvalidArgumentException $exception) {
    mapsJsonResponse(['error' => $exception->getMessage()], 422);
} catch (JsonException $exception) {
    mapsJsonResponse(['error' => 'The request body is not valid JSON.'], 400);
} catch (Throwable $exception) {
    error_log('Delivery tracking API failed: ' . $exception->getMessage());
    mapsJsonResponse(['error' => 'Could not update delivery tracking right now.'], 500);
}
