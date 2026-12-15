<?php

require_once __DIR__ . '/../_common.php';
require_once __DIR__ . '/../TrackingService.php';
require_once __DIR__ . '/../../src/OrderFeedbackService.php';

try {
    $customerId = mapsCustomerId();
    if ($customerId === null) {
        mapsJsonResponse(['error' => 'Sign in to manage order feedback.'], 401);
    }

    $trackingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($trackingId === false || $trackingId < 1) {
        mapsJsonResponse(['error' => 'Tracking record not found.'], 404);
    }

    $tracking = (new TrackingService())->getForCustomer($trackingId, $customerId);
    if ($tracking === null) {
        mapsJsonResponse(['error' => 'Tracking record not found.'], 404);
    }

    $feedbackService = new OrderFeedbackService();
    $orderReference = (string)$tracking['order_reference'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        mapsJsonResponse([
            'available' => $tracking['status'] === 'delivered',
            'feedback' => $feedbackService->feedbackForCustomer($customerId, $orderReference),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: GET, POST');
        mapsJsonResponse(['error' => 'Method not allowed.'], 405);
    }

    $payload = mapsJsonBody();
    if (!mapsVerifyCsrf($payload['csrf'] ?? null)) {
        mapsJsonResponse(['error' => 'This feedback form expired. Reload the page and try again.'], 403);
    }
    if (($payload['action'] ?? null) !== 'save') {
        mapsJsonResponse(['error' => 'Unknown feedback action.'], 400);
    }

    $rating = filter_var($payload['rating'] ?? null, FILTER_VALIDATE_INT);
    if ($rating === false || $rating < 1 || $rating > 5) {
        mapsJsonResponse(['error' => 'Choose a rating from 1 to 5.'], 422);
    }
    if (!is_string($payload['comment'] ?? null)) {
        mapsJsonResponse(['error' => 'The feedback comment is invalid.'], 422);
    }
    $recipientType = $payload['recipient_type'] ?? null;
    if (!is_string($recipientType)) {
        mapsJsonResponse(['error' => 'Choose a valid feedback recipient.'], 422);
    }
    $shopId = $recipientType === 'shopkeeper'
        ? filter_var($payload['shop_id'] ?? null, FILTER_VALIDATE_INT)
        : null;
    if ($recipientType === 'shopkeeper' && ($shopId === false || $shopId < 1)) {
        mapsJsonResponse(['error' => 'A valid pickup store is required.'], 422);
    }

    $feedback = $feedbackService->saveFeedback(
        $customerId,
        $orderReference,
        $recipientType,
        $shopId === false ? null : $shopId,
        $rating,
        $payload['comment']
    );
    mapsJsonResponse([
        'success' => true,
        'feedback' => $feedback,
        'all_feedback' => $feedbackService->feedbackForCustomer($customerId, $orderReference),
    ]);
} catch (InvalidArgumentException $exception) {
    mapsJsonResponse(['error' => $exception->getMessage()], 422);
} catch (JsonException $exception) {
    mapsJsonResponse(['error' => 'The request body is not valid JSON.'], 400);
} catch (Throwable $exception) {
    error_log('Customer order feedback request failed: ' . $exception->getMessage());
    mapsJsonResponse(['error' => 'Could not save your feedback right now.'], 500);
}
