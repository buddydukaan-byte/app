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
    respond(401, ['success' => false, 'message' => 'Please sign in to check a store URL.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$shopId = filter_var($_GET['shop_id'] ?? null, FILTER_VALIDATE_INT);
$slug = strtolower(trim((string)($_GET['slug'] ?? '')));
if (!$shopId || $shopId < 1 || !StoreSlug::isValid($slug)) {
    respond(422, ['success' => false, 'message' => 'Enter a valid store URL name.']);
}

require_once __DIR__ . '/../../src/Auth.php';

try {
    $auth = new Auth();
    $pdo = $auth->getDbConnection();
    $shopStatement = $pdo->prepare(
        'SELECT id, slug FROM shops WHERE id = ? AND user_id = ? AND is_active = TRUE'
    );
    $shopStatement->execute([$shopId, (int)$_SESSION['user_id']]);
    $shop = $shopStatement->fetch(PDO::FETCH_ASSOC);
    if (!$shop) {
        respond(404, ['success' => false, 'message' => 'That store is not available to your account.']);
    }

    $reserved = StoreSlug::conflictsWithApplicationPath($slug);
    $duplicateStatement = $pdo->prepare(
        'SELECT 1 FROM shops WHERE LOWER(slug) = LOWER(?) AND id <> ? LIMIT 1'
    );
    $duplicateStatement->execute([$slug, (int)$shop['id']]);
    $duplicate = $duplicateStatement->fetchColumn() !== false;
    $available = !$reserved && !$duplicate;

    respond(200, [
        'success' => true,
        'available' => $available,
        'is_current' => strtolower((string)$shop['slug']) === $slug,
        'message' => $reserved
            ? 'This name is reserved by the website.'
            : ($duplicate ? 'This name is already in use.' : 'This name is available.'),
    ]);
} catch (Throwable $exception) {
    error_log('Store URL availability check failed: ' . $exception->getMessage());
    respond(500, ['success' => false, 'message' => 'Could not check this store URL. Please try again.']);
}
