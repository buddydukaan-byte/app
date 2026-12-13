<?php

require_once __DIR__ . '/../../src/ShopSession.php';
ShopSession::start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function deliverySettingsRespond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (empty($_SESSION['user_id'])) {
    deliverySettingsRespond(401, ['success' => false, 'message' => 'Please sign in to manage delivery settings.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    deliverySettingsRespond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$shopId = filter_var($_POST['shop_id'] ?? null, FILTER_VALIDATE_INT);
$deliveryMode = $_POST['delivery_mode'] ?? '';
$deliveryRadius = filter_var($_POST['delivery_radius_km'] ?? null, FILTER_VALIDATE_INT);
$minimumOrder = filter_var($_POST['min_order_amount'] ?? null, FILTER_VALIDATE_FLOAT);
$deliveryFee = filter_var($_POST['delivery_fee'] ?? null, FILTER_VALIDATE_FLOAT);
$freeDeliveryAbove = filter_var($_POST['free_delivery_above'] ?? null, FILTER_VALIDATE_FLOAT);

if ($shopId === false || $shopId < 1
    || !in_array($deliveryMode, ['buddydukaan', 'self_delivery'], true)) {
    deliverySettingsRespond(422, ['success' => false, 'message' => 'Choose a valid delivery method.']);
}

if ($deliveryMode === 'self_delivery'
    && ($deliveryRadius === false || $deliveryRadius < 1 || $deliveryRadius > 50
        || $minimumOrder === false || $minimumOrder < 0
        || $deliveryFee === false || $deliveryFee < 0
        || $freeDeliveryAbove === false || $freeDeliveryAbove < 0)) {
    deliverySettingsRespond(422, ['success' => false, 'message' => 'Enter valid self-delivery radius, order minimum, and fees.']);
}

require_once __DIR__ . '/../../src/Auth.php';
require_once __DIR__ . '/../../src/ShopDeliverySettings.php';

try {
    $auth = new Auth();
    $pdo = $auth->getDbConnection();
    ShopDeliverySettings::ensureSchema($pdo);

    $shop = $auth->getShopById((int)$shopId, (int)$_SESSION['user_id']);
    if (!$shop) {
        deliverySettingsRespond(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }

    if ($deliveryMode === 'buddydukaan') {
        $statement = $pdo->prepare(
            'UPDATE shops
             SET delivery_mode = ?, updated_at = NOW()
             WHERE id = ? AND user_id = ? AND is_active = TRUE
             RETURNING delivery_mode'
        );
        $statement->execute([$deliveryMode, (int)$shopId, (int)$_SESSION['user_id']]);
    } else {
        $statement = $pdo->prepare(
            'UPDATE shops
             SET delivery_mode = ?, delivery_radius_km = ?, min_order_amount = ?,
                 delivery_fee = ?, free_delivery_above = ?, updated_at = NOW()
             WHERE id = ? AND user_id = ? AND is_active = TRUE
             RETURNING delivery_mode'
        );
        $statement->execute([
            $deliveryMode,
            $deliveryRadius,
            round((float)$minimumOrder, 2),
            round((float)$deliveryFee, 2),
            round((float)$freeDeliveryAbove, 2),
            (int)$shopId,
            (int)$_SESSION['user_id'],
        ]);
    }

    $savedMode = $statement->fetchColumn();
    if ($savedMode === false) {
        deliverySettingsRespond(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }

    deliverySettingsRespond(200, [
        'success' => true,
        'message' => $deliveryMode === 'buddydukaan'
            ? 'BuddyDukaan delivery is now active for this store.'
            : 'Self-delivery is now active for this store.',
        'delivery_mode' => (string)$savedMode,
    ]);
} catch (Throwable $exception) {
    error_log('Store delivery settings update failed: ' . $exception->getMessage());
    deliverySettingsRespond(500, ['success' => false, 'message' => 'Could not save delivery settings. Please try again.']);
}
