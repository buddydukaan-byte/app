<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/ShopAvailability.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.store_management.view');
$canManageStores = $adminAuth->hasPermission('admin.store_management.manage');
$pdo = Database::getConnection();

$errorMessage = '';
$successMessage = '';
$shops = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$canManageStores) {
    http_response_code(403);
    exit('You do not have permission to change store status.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$adminAuth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errorMessage = 'This request expired. Reload the page and try again.';
    } else {
        $shopId = filter_var($_POST['shop_id'] ?? null, FILTER_VALIDATE_INT);
        $activeInput = $_POST['is_active'] ?? null;
        if ($shopId === false || $shopId < 1 || !in_array($activeInput, ['1', '0'], true)) {
            $errorMessage = 'Choose a valid store and status.';
        } else {
            try {
                $statement = $pdo->prepare(
                    'UPDATE shops
                     SET is_active = CAST(? AS BOOLEAN), updated_at = NOW()
                     WHERE id = ?
                     RETURNING name, is_active'
                );
                $statement->execute([$activeInput === '1' ? 'true' : 'false', (int)$shopId]);
                $updatedShop = $statement->fetch(PDO::FETCH_ASSOC);
                $statement->closeCursor();
                if (!$updatedShop) {
                    $errorMessage = 'That store could not be found.';
                } else {
                    $successMessage = $activeInput === '1'
                        ? 'Store enabled. It will be visible when the shopkeeper opens the inbox and store page.'
                        : 'Store disabled. Its products are now hidden from customers.';
                }
            } catch (Throwable $exception) {
                error_log('Admin store status update failed: ' . $exception->getMessage());
                $errorMessage = 'Could not update store status. Check the application error log.';
            }
        }
    }
}

try {
    $shops = $pdo->query(
        'SELECT shops.id, shops.name, shops.slug, shops.is_active, shops.is_online,
                shops.order_inbox_last_seen_at, users.full_name AS owner_name,
                ' . ShopAvailability::presenceSql('shops') . ' AS inbox_present
         FROM shops
         JOIN users ON users.id = shops.user_id
         ORDER BY shops.is_active DESC, LOWER(shops.name), shops.id'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Admin store list could not be loaded: ' . $exception->getMessage());
    $errorMessage = $errorMessage !== ''
        ? $errorMessage
        : 'Store status is unavailable. Apply database/shopkeeper_store_presence.sql and try again.';
}

adminLayoutStart($adminAuth, 'Store management');
?>
<section class="card">
    <h1>Store management</h1>
    <p>Enable or disable stores. A customer can see products only while the store is enabled by Admin, marked Open by the shopkeeper, and the shopkeeper has a live Get the Orders page open.</p>

    <?php if ($errorMessage !== ''): ?>
        <div class="notice error" role="alert"><?= AdminAuth::escape($errorMessage) ?></div>
    <?php elseif ($successMessage !== ''): ?>
        <div class="notice" role="status"><?= AdminAuth::escape($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($shops === []): ?>
        <p class="muted">No stores are available to manage.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Store</th><th>Shopkeeper</th><th>Shopkeeper status</th>
                        <th>Inbox presence</th><th>Admin status</th>
                        <?php if ($canManageStores): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($shops as $shop): ?>
                    <?php
                    $adminActive = ShopAvailability::isDatabaseTrue($shop['is_active']);
                    $storeOpen = ShopAvailability::isDatabaseTrue($shop['is_online']);
                    $inboxPresent = ShopAvailability::isDatabaseTrue($shop['inbox_present']);
                    ?>
                    <tr>
                        <td><?= AdminAuth::escape((string)$shop['name']) ?></td>
                        <td><?= AdminAuth::escape((string)$shop['owner_name']) ?></td>
                        <td><?= $storeOpen ? 'Open' : 'Closed' ?></td>
                        <td><?= $inboxPresent ? 'Connected' : 'Not connected' ?></td>
                        <td><?= $adminActive ? 'Enabled' : 'Disabled' ?></td>
                        <?php if ($canManageStores): ?>
                            <td>
                                <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;">
                                    <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($adminAuth->csrfToken()) ?>">
                                    <input type="hidden" name="shop_id" value="<?= (int)$shop['id'] ?>">
                                    <input type="hidden" name="is_active" value="<?= $adminActive ? '0' : '1' ?>">
                                    <button
                                        type="submit"
                                        class="<?= $adminActive ? 'danger' : 'secondary' ?>"
                                        <?= $adminActive ? 'onclick="return confirm(\'Disable this store and hide its products from customers?\')"' : '' ?>
                                    ><?= $adminActive ? 'Disable store' : 'Enable store' ?></button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php adminLayoutEnd(); ?>
