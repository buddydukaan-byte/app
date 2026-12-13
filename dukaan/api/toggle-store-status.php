<?php

require_once __DIR__ . '/../../src/ShopSession.php';
ShopSession::start();
header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (empty($_SESSION['user_id'])) {
    respond(401, ['success' => false, 'message' => 'Please sign in to manage your store page.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$shopId = filter_var($_POST['shop_id'] ?? null, FILTER_VALIDATE_INT);
$onlineInput = $_POST['is_online'] ?? null;
if (!$shopId || $shopId < 1 || !in_array($onlineInput, ['1', '0'], true)) {
    respond(422, ['success' => false, 'message' => 'Choose a valid store page status.']);
}

require_once __DIR__ . '/../../src/Auth.php';

try {
    $auth = new Auth();
    $pdo = $auth->getDbConnection();
    $statement = $pdo->prepare(
        'UPDATE shops
         SET is_online = CAST(? AS BOOLEAN), updated_at = NOW()
         WHERE id = ? AND user_id = ? AND is_active = TRUE
         RETURNING id, slug, is_online'
    );
    $statement->execute([
        $onlineInput === '1' ? 'true' : 'false',
        $shopId,
        (int)$_SESSION['user_id'],
    ]);
    $shop = $statement->fetch();
    if (!$shop) {
        respond(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }

    respond(200, ['success' => true, 'is_online' => $onlineInput === '1']);
} catch (Throwable $exception) {
    error_log('Store page status update failed: ' . $exception->getMessage());
    respond(500, ['success' => false, 'message' => 'Could not update the store page status. Please try again.']);
}
