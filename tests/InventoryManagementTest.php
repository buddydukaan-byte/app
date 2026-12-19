<?php

$ordersPage = file_get_contents(__DIR__ . '/../dukaan/get_orders.php');
$inventoryPage = file_get_contents(__DIR__ . '/../dukaan/inventory.php');
if ($ordersPage === false || $inventoryPage === false) {
    throw new RuntimeException('Inventory management pages could not be read.');
}

foreach ([
    'href="inventory.php?shop_id=<?= (int)$shop[\'id\'] ?>">Inventory Management</a>',
] as $requiredFragment) {
    if (!str_contains($ordersPage, $requiredFragment)) {
        throw new RuntimeException('Inventory navigation link is missing.');
    }
}

foreach ([
    'WHERE id = ? AND user_id = ?',
    'WHERE shop_id = ? AND user_id = ? AND is_active = TRUE',
    'AND is_active = TRUE',
    'FOR UPDATE',
    'SET stock_quantity = ?, updated_at = NOW()',
    'function inventoryRespondJson(int $status, array $response): void',
    'inventoryRespondJson(200, [',
    'hash_equals((string)$_SESSION[\'inventory_csrf\'], $submittedToken)',
    'GoogleDriveFileLink::imageProxyUrl(',
    'name="stock_quantity"',
    'aria-label="Store product inventory"',
    '@media (max-width: 760px)',
    '@media (max-width: 540px)',
    'grid-template-columns: repeat(auto-fit, minmax(min(100%, 390px), 1fr))',
    'data-stock-step="-1"',
    'data-stock-step="1"',
    'id="stock-filter"',
    'Quantity changed · saving automatically',
    'window.setTimeout(saveInventory, 700)',
    'Saving inventory…',
    'id="inventory-toast"',
    'position: fixed; right: max(20px',
    'window.fetch(form.action',
    'headers: { Accept: \'application/json\' }',
] as $requiredFragment) {
    if (!str_contains($inventoryPage, $requiredFragment)) {
        throw new RuntimeException('Inventory management fragment is missing: ' . $requiredFragment);
    }
}

if (str_contains($inventoryPage, 'Save changes')) {
    throw new RuntimeException('Inventory quantities should save automatically without a Save changes button.');
}

echo "Inventory management test passed.\n";
