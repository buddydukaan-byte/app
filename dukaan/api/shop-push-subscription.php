<?php

require_once __DIR__ . '/../../src/ShopSession.php';
ShopSession::start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function shopPushRespond(int $status, array $response): void
{
    http_response_code($status);
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (empty($_SESSION['user_id'])) {
    shopPushRespond(401, ['success' => false, 'message' => 'Sign in again before enabling order notifications.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    shopPushRespond(405, ['success' => false, 'message' => 'Use POST to manage push notifications.']);
}

$sessionToken = $_SESSION['shop_push_csrf'] ?? null;
$requestToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!is_string($sessionToken) || !is_string($requestToken) || !hash_equals($sessionToken, $requestToken)) {
    shopPushRespond(403, ['success' => false, 'message' => 'This request expired. Reload the page and try again.']);
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 16384) {
    shopPushRespond(413, ['success' => false, 'message' => 'The notification request is too large.']);
}
try {
    $request = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    shopPushRespond(400, ['success' => false, 'message' => 'The notification request could not be read.']);
}
if (!is_array($request)) {
    shopPushRespond(400, ['success' => false, 'message' => 'The notification request could not be read.']);
}

$shopId = filter_var($request['shop_id'] ?? null, FILTER_VALIDATE_INT);
$action = $request['action'] ?? null;
if ($shopId === false || $shopId < 1 || !in_array($action, ['subscribe', 'unsubscribe'], true)) {
    shopPushRespond(422, ['success' => false, 'message' => 'Choose a valid store notification action.']);
}

require_once __DIR__ . '/../../src/Auth.php';
require_once __DIR__ . '/../../src/ShopPushNotifications.php';

try {
    $auth = new Auth();
    $db = $auth->getDbConnection();
    $shopStatement = $db->prepare('SELECT id FROM shops WHERE id = ? AND user_id = ?');
    $shopStatement->execute([(int)$shopId, (int)$_SESSION['user_id']]);
    if (!$shopStatement->fetchColumn()) {
        shopPushRespond(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }

    if ($action === 'subscribe') {
        if (!ShopPushNotifications::isConfigured()) {
            shopPushRespond(503, ['success' => false, 'message' => 'Push notifications are not configured on this server.']);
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
            shopPushRespond(422, ['success' => false, 'message' => 'The browser returned an invalid push subscription.']);
        }

        $statement = $db->prepare(
            'INSERT INTO shop_push_subscriptions (shop_id, endpoint, p256dh, auth)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (shop_id, endpoint)
             DO UPDATE SET p256dh = EXCLUDED.p256dh, auth = EXCLUDED.auth, updated_at = NOW()'
        );
        $statement->execute([(int)$shopId, $endpoint, $p256dh, $authKey]);
        shopPushRespond(200, ['success' => true]);
    }

    $endpoint = $request['endpoint'] ?? null;
    if (!is_string($endpoint) || strlen($endpoint) > 4096 || !ShopPushNotifications::supportsEndpoint($endpoint)) {
        shopPushRespond(422, ['success' => false, 'message' => 'The browser returned an invalid push endpoint.']);
    }
    $statement = $db->prepare('DELETE FROM shop_push_subscriptions WHERE endpoint = ?');
    $statement->execute([$endpoint]);
    shopPushRespond(200, ['success' => true]);
} catch (Throwable $exception) {
    error_log('Shop push subscription update failed: ' . $exception->getMessage());
    shopPushRespond(500, ['success' => false, 'message' => 'Could not update notification settings. Apply the push subscription migration and try again.']);
}
