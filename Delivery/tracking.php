<?php

require_once __DIR__ . '/../src/DeliveryAuth.php';

try {
    DeliveryAuth::startSession();
    $deliveryAuth = new DeliveryAuth();
    $deliveryPerson = $deliveryAuth->currentUser();
} catch (Throwable $exception) {
    error_log('Delivery tracking page authentication failed: ' . $exception->getMessage());
    http_response_code(503);
    echo 'Delivery tracking is temporarily unavailable.';
    exit;
}
if (!$deliveryPerson) {
    header('Location: index.php');
    exit;
}

header('Referrer-Policy: strict-origin-when-cross-origin');
require __DIR__ . '/../Maps/driver.php';
