<?php

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function customerPushRespond(int $status, array $response): void
{
    http_response_code($status);
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    customerPushRespond(405, ['success' => false, 'message' => 'Use POST to manage delivery notifications.']);
}

$customerId = filter_var($_SESSION['customer_id'] ?? null, FILTER_VALIDATE_INT);
if ($customerId === false || $customerId < 1) {
    customerPushRespond(401, ['success' => false, 'message' => 'Sign in again before enabling delivery notifications.']);
}

$sessionToken = $_SESSION['customer_push_csrf'] ?? null;
$requestToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!is_string($sessionToken) || !is_string($requestToken) || !hash_equals($sessionToken, $requestToken)) {
    customerPushRespond(403, ['success' => false, 'message' => 'This request expired. Reload the page and try again.']);
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 16384) {
    customerPushRespond(413, ['success' => false, 'message' => 'The notification request is too large.']);
}

try {
    $request = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    customerPushRespond(400, ['success' => false, 'message' => 'The notification request could not be read.']);
}
if (!is_array($request)) {
    customerPushRespond(400, ['success' => false, 'message' => 'The notification request could not be read.']);
}

$action = $request['action'] ?? null;
if (!in_array($action, ['subscribe', 'unsubscribe'], true)) {
    customerPushRespond(422, ['success' => false, 'message' => 'Choose a valid delivery notification action.']);
}

require_once __DIR__ . '/../../src/Database.php';
require_once __DIR__ . '/../../src/ShopPushNotifications.php';

try {
    $db = Database::getConnection();

    if ($action === 'subscribe') {
        if (!ShopPushNotifications::isConfigured()) {
            customerPushRespond(503, ['success' => false, 'message' => 'Delivery notifications are not configured on this server.']);
        }

        $subscription = $request['subscription'] ?? null;
        $endpoint = is_array($subscription) ? ($subscription['endpoint'] ?? null) : null;
        $keys = is_array($subscription) ? ($subscription['keys'] ?? null) : null;
        $p256dh = is_array($keys) ? ($keys['p256dh'] ?? null) : null;
        $authKey = is_array($keys) ? ($keys['auth'] ?? null) : null;
        if (!is_string($endpoint)
            || strlen($endpoint) > 4096
            || !ShopPushNotifications::supportsEndpoint($endpoint)
            || !is_string($p256dh)
            || !preg_match('/\A[A-Za-z0-9_-]{80,120}\z/', $p256dh)
            || !is_string($authKey)
            || !preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $authKey)) {
            customerPushRespond(422, ['success' => false, 'message' => 'The browser returned an invalid push subscription.']);
        }

        $statement = $db->prepare(
            'INSERT INTO customer_push_subscriptions (customer_id, endpoint, p256dh, auth)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (customer_id, endpoint)
             DO UPDATE SET p256dh = EXCLUDED.p256dh, auth = EXCLUDED.auth, updated_at = NOW()'
        );
        $statement->execute([(int)$customerId, $endpoint, $p256dh, $authKey]);
        customerPushRespond(200, ['success' => true]);
    }

    $endpoint = $request['endpoint'] ?? null;
    if (!is_string($endpoint) || strlen($endpoint) > 4096 || !ShopPushNotifications::supportsEndpoint($endpoint)) {
        customerPushRespond(422, ['success' => false, 'message' => 'The browser returned an invalid push endpoint.']);
    }
    $statement = $db->prepare(
        'DELETE FROM customer_push_subscriptions WHERE customer_id = ? AND endpoint = ?'
    );
    $statement->execute([(int)$customerId, $endpoint]);
    customerPushRespond(200, ['success' => true]);
} catch (Throwable $exception) {
    error_log('Customer push subscription update failed: ' . $exception->getMessage());
    customerPushRespond(500, [
        'success' => false,
        'message' => 'Could not update delivery notifications. Apply the customer push migration and try again.',
    ]);
}
