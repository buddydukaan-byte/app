<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();

function shopOrderActionRespondJson(int $status, array $response): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    shopOrderActionRespondJson(405, [
        'success' => false,
        'message' => 'Use POST to update an order.',
    ]);
}

$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
error_log('Session Debug: user_id=' . ($userId ?? 'null') . ' session_id=' . session_id());
if ($userId === false || $userId < 1) {
    shopOrderActionRespondJson(401, [
        'success' => false,
        'message' => 'Your shopkeeper session expired. Sign in again and retry.',
        'debug' => 'No user_id in session',
    ]);
}

$shopId = filter_var($_POST['shop_id'] ?? null, FILTER_VALIDATE_INT);
$allocationId = filter_var($_POST['allocation_id'] ?? null, FILTER_VALIDATE_INT);
$action = $_POST['action'] ?? '';
error_log('Input Debug: shop_id=' . ($shopId ?? 'null') . ' allocation_id=' . ($allocationId ?? 'null') . ' action=' . $action);
if ($shopId === false || $shopId < 1 || $allocationId === false || $allocationId < 1) {
    shopOrderActionRespondJson(400, [
        'success' => false,
        'message' => 'The shop or order details are invalid. Refresh and try again.',
        'debug' => 'Invalid shop_id or allocation_id',
    ]);
}
if (!in_array($action, ['accept', 'ready'], true)) {
    shopOrderActionRespondJson(400, [
        'success' => false,
        'message' => 'Choose a valid order action.',
        'debug' => 'Invalid action: ' . $action,
    ]);
}

$postedToken = $_POST['csrf_token'] ?? null;
$sessionToken = $_SESSION['shop_orders_csrf'] ?? null;
error_log('CSRF Debug: posted=' . ($postedToken ? 'yes' : 'no') . ' session=' . ($sessionToken ? 'yes' : 'no') . ' match=' . (is_string($postedToken) && is_string($sessionToken) && hash_equals($sessionToken, $postedToken) ? 'yes' : 'no'));
if (!is_string($postedToken) || !is_string($sessionToken) || !hash_equals($sessionToken, $postedToken)) {
    shopOrderActionRespondJson(403, [
        'success' => false,
        'message' => 'This request expired. Refresh the orders page and try again.',
        'debug' => 'CSRF mismatch',
    ]);
}

require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/ShopOrderPolicy.php';

try {
    $auth = new Auth();
    $db = $auth->getDbConnection();

    $shopStatement = $db->prepare('SELECT id FROM shops WHERE id = ? AND user_id = ?');
    $shopStatement->execute([(int)$shopId, (int)$userId]);
    $shopExists = $shopStatement->fetchColumn();
    error_log('Shop Debug: shop_id=' . $shopId . ' user_id=' . $userId . ' exists=' . ($shopExists ? 'yes' : 'no'));
    if ($shopExists === false) {
        shopOrderActionRespondJson(404, [
            'success' => false,
            'message' => 'This store is no longer available to your account. Reload the orders page and try again.',
            'debug' => 'Shop not found for user',
        ]);
    }

    if ($action === 'accept') {
        $policy = ShopOrderPolicy::get($db);
        $statement = $db->prepare(
            "UPDATE customer_order_shop_allocations AS allocation
             SET shop_order_status = 'accepted',
                 shop_accepted_at = NOW(),
                 shop_prepare_by = NOW() + (? * INTERVAL '1 minute')
             WHERE allocation.id = ?
               AND allocation.shop_id = ?
               AND allocation.shop_order_status = 'pending'
               AND EXISTS (
                   SELECT 1
                   FROM customer_orders AS orders
                   WHERE orders.id = allocation.order_id
                     AND orders.status = 'placed'
               )
             RETURNING allocation.id"
        );
        $statement->execute([
            $policy['preparation_deadline_minutes'],
            (int)$allocationId,
            (int)$shopId,
        ]);
        $successMessage = 'Order accepted.';
    } else {
        $statement = $db->prepare(
            "UPDATE customer_order_shop_allocations AS allocation
             SET shop_order_status = 'ready', shop_prepared_at = NOW()
             WHERE allocation.id = ?
               AND allocation.shop_id = ?
               AND allocation.shop_order_status = 'accepted'
               AND EXISTS (
                   SELECT 1
                   FROM customer_orders AS orders
                   WHERE orders.id = allocation.order_id
                     AND orders.status = 'placed'
               )
             RETURNING allocation.id"
        );
        $statement->execute([(int)$allocationId, (int)$shopId]);
        $successMessage = 'Order marked ready for delivery.';
    }

    $updatedAllocationId = $statement->fetchColumn();
    $statement->closeCursor();
        error_log('Update Debug: allocation_id=' . $allocationId . ' updated=' . ($updatedAllocationId !== false ? $updatedAllocationId : 'false'));
    if ($updatedAllocationId === false) {
        shopOrderActionRespondJson(409, [
            'success' => false,
            'message' => 'This order was already updated or is no longer available.',
                'debug' => 'No rows updated - order may not be pending or already processed',
        ]);
    }

    shopOrderActionRespondJson(200, [
        'success' => true,
        'message' => $successMessage,
        'allocation_id' => (int)$updatedAllocationId,
    ]);
} catch (Throwable $exception) {
    error_log('Shop order action failed: ' . $exception->getMessage() . ' | Trace: ' . $exception->getTraceAsString());
    shopOrderActionRespondJson(500, [
        'success' => false,
        'message' => 'The order could not be updated right now. Please try again.',
        'debug' => $exception->getMessage(),
    ]);
}
