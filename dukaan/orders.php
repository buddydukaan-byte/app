<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/Database.php';

$auth = new Auth();
$shopId = filter_var($_SESSION['current_shop_id'] ?? null, FILTER_VALIDATE_INT);
$shop = $shopId !== false && $shopId > 0
    ? $auth->getShopById((int)$shopId, (int)$_SESSION['user_id'])
    : null;
if (!$shop) {
    header('Location: Dashboard.php?tab=store');
    exit;
}

$orders = [];
$errorMessage = '';
try {
    $statement = Database::getConnection()->prepare(
        "SELECT orders.id AS order_id, orders.order_reference, orders.status,
                orders.created_at, tracking.status AS tracking_status,
                COALESCE(allocation.delivery_contribution, 0) AS delivery_contribution,
                COALESCE(allocation.store_delivery_fee, 0) AS store_delivery_fee,
                allocation.customer_selected,
                allocation.delivery_mode,
                item.product_name, item.product_type, item.unit, item.quantity,
                item.unit_price, item.packaging_charge, item.line_total
         FROM customer_order_items AS item
         JOIN customer_orders AS orders ON orders.id = item.order_id
         LEFT JOIN customer_order_shop_allocations AS allocation
           ON allocation.order_id = orders.id AND allocation.shop_id = item.shop_id
         LEFT JOIN delivery_tracking_sessions AS tracking
           ON tracking.order_reference = orders.order_reference
         WHERE item.shop_id = ?
         ORDER BY orders.created_at DESC, orders.id DESC, item.id
         LIMIT 500"
    );
    $statement->execute([(int)$shop['id']]);
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $orderId = (int)$row['order_id'];
        if (!isset($orders[$orderId])) {
            $orders[$orderId] = [
                'reference' => (string)$row['order_reference'],
                'status' => (string)$row['status'],
                'tracking_status' => $row['tracking_status'] === null
                    ? null
                    : (string)$row['tracking_status'],
                'created_at' => (string)$row['created_at'],
                'delivery_contribution' => (float)$row['delivery_contribution'],
                'store_delivery_fee' => (float)$row['store_delivery_fee'],
                'customer_selected' => in_array(
                    $row['customer_selected'],
                    [true, 1, '1', 't', 'true'],
                    true
                ),
                'delivery_mode' => (string)($row['delivery_mode'] ?? 'buddydukaan'),
                'items' => [],
            ];
        }
        $orders[$orderId]['items'][] = [
            'name' => (string)$row['product_name'],
            'product_type' => (string)$row['product_type'],
            'unit' => (string)$row['unit'],
            'quantity' => (int)$row['quantity'],
            'unit_price' => (float)$row['unit_price'],
            'packaging_charge' => (float)$row['packaging_charge'],
            'line_total' => (float)$row['line_total'],
        ];
    }
} catch (Throwable $exception) {
    error_log('Shop order list could not be loaded: ' . $exception->getMessage());
    http_response_code(503);
    $errorMessage = 'Orders are temporarily unavailable. Please try again later.';
}

function shopOrderEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Shop Orders | BuddyDukaan</title>
    <style>
        :root { font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #17211b; background: #f3f7f4; }
        * { box-sizing: border-box; }
        body { margin: 0; }
        header { padding: 18px max(18px, calc((100% - 1040px) / 2)); background: #fff; border-bottom: 1px solid #e1e9e2; display: flex; justify-content: space-between; gap: 16px; }
        a { color: #17613a; font-weight: 650; }
        main { max-width: 1040px; margin: 32px auto; padding: 0 18px; }
        .card { margin-bottom: 16px; padding: 22px; background: #fff; border: 1px solid #e1e9e2; border-radius: 14px; }
        h1, h2, p { margin-top: 0; }
        h1 { margin-bottom: 5px; font-size: 1.55rem; }
        .muted, .help { color: #647168; line-height: 1.5; }
        .order-heading { display: flex; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
        .order-heading h2 { margin-bottom: 5px; font-size: 1.05rem; }
        .chip { display: inline-block; padding: 5px 9px; border-radius: 999px; background: #e8f4eb; color: #17613a; font-size: .78rem; font-weight: 700; }
        table { width: 100%; margin-top: 14px; border-collapse: collapse; }
        th, td { padding: 10px 8px; border-bottom: 1px solid #e8eee9; text-align: left; vertical-align: top; }
        th { color: #647168; font-size: .77rem; text-transform: uppercase; }
        .amount { text-align: right; white-space: nowrap; }
        .allocation { margin-top: 14px; padding-top: 12px; border-top: 1px solid #e8eee9; display: flex; justify-content: space-between; gap: 12px; }
        .empty, .error { padding: 16px; border-radius: 10px; background: #fff; color: #647168; }
        .error { background: #fff0ef; color: #a42b24; }
        @media (max-width: 600px) { header { flex-direction: column; } main { margin-top: 22px; } .card { padding: 16px; } }
    </style>
</head>
<body>
<header>
    <strong><?= shopOrderEscape($shop['name']) ?> · Shop orders</strong>
    <a href="Dashboard.php?tab=delivery">Back to dashboard</a>
</header>
<main>
    <section class="card">
        <h1>Orders for <?= shopOrderEscape($shop['name']) ?></h1>
        <p class="muted">Only products assigned to this store are shown. Delivery contributions are capped using recorded product purchase costs.</p>
        <?php if ($errorMessage !== ''): ?>
            <p class="error" role="alert"><?= shopOrderEscape($errorMessage) ?></p>
        <?php elseif ($orders === []): ?>
            <p class="empty">No orders have been assigned to this store yet.</p>
        <?php else: ?>
            <?php foreach ($orders as $order): ?>
                <article class="card">
                    <div class="order-heading">
                        <div>
                            <h2><?= shopOrderEscape($order['reference']) ?></h2>
                            <div class="muted"><?= shopOrderEscape(date('M j, Y, g:i A', strtotime($order['created_at']))) ?></div>
                        </div>
                        <span class="chip">
                            <?= shopOrderEscape($order['delivery_mode'] === 'self_delivery'
                                ? 'Shopkeeper delivery'
                                : ucwords(str_replace('_', ' ', $order['tracking_status'] ?? $order['status']))) ?>
                        </span>
                    </div>
                    <?php if ($order['customer_selected']): ?>
                        <p class="help">The customer requested this store for at least one product.</p>
                    <?php endif; ?>
                    <div style="overflow-x:auto;">
                        <table>
                            <thead><tr><th>Product</th><th>Quantity</th><th class="amount">Unit price</th><th class="amount">Packaging/unit</th><th class="amount">Line total</th></tr></thead>
                            <tbody>
                            <?php foreach ($order['items'] as $item): ?>
                                <tr>
                                    <td><?= shopOrderEscape($item['name']) ?><?= $item['product_type'] !== '' ? ' · ' . shopOrderEscape($item['product_type']) : '' ?></td>
                                    <td><?= (int)$item['quantity'] ?> <?= shopOrderEscape($item['unit']) ?></td>
                                    <td class="amount">₹<?= number_format($item['unit_price'], 2) ?></td>
                                    <td class="amount">₹<?= number_format($item['packaging_charge'], 2) ?></td>
                                    <td class="amount">₹<?= number_format($item['line_total'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="allocation"><strong>Recorded delivery contribution</strong><strong>₹<?= number_format($order['delivery_contribution'], 2) ?></strong></div>
                    <div class="allocation"><strong>Customer store-delivery fee</strong><strong>₹<?= number_format($order['store_delivery_fee'], 2) ?></strong></div>
                    <p class="help" style="margin:10px 0 0;">The driver payout is funded by customer charges, capped shop contributions, and any remaining platform contribution.</p>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
