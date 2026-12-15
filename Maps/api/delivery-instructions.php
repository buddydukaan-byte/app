<?php

require_once __DIR__ . '/../_common.php';
require_once __DIR__ . '/../TrackingService.php';
require_once __DIR__ . '/../../src/DeliveryInstructionsService.php';

try {
    $customerId = mapsCustomerId();
    if ($customerId === null) {
        mapsJsonResponse(['error' => 'Sign in to manage delivery instructions.'], 401);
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

    $instructionsService = new DeliveryInstructionsService();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        mapsJsonResponse([
            'instructions' => $instructionsService->forCustomer(
                $customerId,
                (string)$tracking['order_reference']
            ),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: GET, POST');
        mapsJsonResponse(['error' => 'Method not allowed.'], 405);
    }

    $payload = mapsJsonBody();
    if (!mapsVerifyCsrf($payload['csrf'] ?? null)) {
        mapsJsonResponse(['error' => 'This instruction form expired. Reload the page and try again.'], 403);
    }
    if (($payload['action'] ?? null) !== 'save') {
        mapsJsonResponse(['error' => 'Unknown instruction action.'], 400);
    }

    $recipientType = $payload['recipient_type'] ?? null;
    if (!is_string($recipientType)) {
        mapsJsonResponse(['error' => 'Choose a valid instruction recipient.'], 422);
    }
    $shopId = $recipientType === 'shopkeeper'
        ? filter_var($payload['shop_id'] ?? null, FILTER_VALIDATE_INT)
        : null;
    if ($recipientType === 'shopkeeper' && ($shopId === false || $shopId < 1)) {
        mapsJsonResponse(['error' => 'A valid pickup store is required.'], 422);
    }
    if (!is_string($payload['instruction'] ?? null)) {
        mapsJsonResponse(['error' => 'Enter delivery instructions.'], 422);
    }

    $saved = $instructionsService->saveForCustomer(
        $customerId,
        (string)$tracking['order_reference'],
        $recipientType,
        $shopId === false ? null : $shopId,
        $payload['instruction']
    );
    mapsJsonResponse([
        'success' => true,
        'saved' => $saved,
        'instructions' => $instructionsService->forCustomer(
            $customerId,
            (string)$tracking['order_reference']
        ),
    ]);
} catch (InvalidArgumentException $exception) {
    mapsJsonResponse(['error' => $exception->getMessage()], 422);
} catch (JsonException $exception) {
    mapsJsonResponse(['error' => 'The request body is not valid JSON.'], 400);
} catch (Throwable $exception) {
    error_log('Customer delivery instruction request failed: ' . $exception->getMessage());
    mapsJsonResponse(['error' => 'Could not save delivery instructions right now.'], 500);
}
