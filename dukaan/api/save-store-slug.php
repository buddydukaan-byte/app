<?php

require_once __DIR__ . '/../../src/ShopSession.php';
ShopSession::start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../src/StoreSlug.php';

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (empty($_SESSION['user_id'])) {
    respond(401, ['success' => false, 'message' => 'Please sign in to update your store URL.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$sessionToken = $_SESSION['store_slug_csrf_token'] ?? '';
$requestToken = (string)($_POST['csrf_token'] ?? '');
if (!is_string($sessionToken) || $sessionToken === '' || !hash_equals($sessionToken, $requestToken)) {
    respond(403, ['success' => false, 'message' => 'Your session expired. Refresh the dashboard and try again.']);
}

$shopId = filter_var($_POST['shop_id'] ?? null, FILTER_VALIDATE_INT);
$slug = strtolower(trim((string)($_POST['slug'] ?? '')));
if (!$shopId || $shopId < 1 || !StoreSlug::isValid($slug)) {
    respond(422, ['success' => false, 'message' => 'Enter a valid store URL name.']);
}

require_once __DIR__ . '/../../src/Auth.php';
require_once __DIR__ . '/../../src/StoreUrl.php';

try {
    $auth = new Auth();
    $pdo = $auth->getDbConnection();
    $pdo->beginTransaction();

    $shopStatement = $pdo->prepare(
        'SELECT id FROM shops WHERE id = ? AND user_id = ? AND is_active = TRUE FOR UPDATE'
    );
    $shopStatement->execute([$shopId, (int)$_SESSION['user_id']]);
    $shop = $shopStatement->fetch(PDO::FETCH_ASSOC);
    if (!$shop) {
        $pdo->rollBack();
        respond(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }

    if (StoreSlug::conflictsWithApplicationPath($slug)) {
        $pdo->rollBack();
        respond(409, ['success' => false, 'message' => 'This name is reserved by the website. Choose another.']);
    }

    $duplicateStatement = $pdo->prepare(
        'SELECT 1 FROM shops WHERE LOWER(slug) = LOWER(?) AND id <> ? LIMIT 1'
    );
    $duplicateStatement->execute([$slug, (int)$shop['id']]);
    if ($duplicateStatement->fetchColumn() !== false) {
        $pdo->rollBack();
        respond(409, ['success' => false, 'message' => 'This name is already in use. Choose another.']);
    }

    $updateStatement = $pdo->prepare(
        'UPDATE shops SET slug = ?, updated_at = NOW() WHERE id = ? AND user_id = ?'
    );
    $updateStatement->execute([$slug, $shopId, (int)$_SESSION['user_id']]);
    $pdo->commit();

    $_SESSION['shop_slug'] = $slug;
    respond(200, [
        'success' => true,
        'slug' => $slug,
        'url' => getPublicStoreUrl($slug),
    ]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception->getCode() === '23505') {
        respond(409, ['success' => false, 'message' => 'This name is already in use. Choose another.']);
    }
    error_log('Store URL update failed: ' . $exception->getMessage());
    respond(500, ['success' => false, 'message' => 'Could not update your store URL. Please try again.']);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Store URL update failed: ' . $exception->getMessage());
    respond(500, ['success' => false, 'message' => 'Could not update your store URL. Please try again.']);
}
