<?php
session_start();

require_once __DIR__ . '/../src/Database.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

function customerHistoryEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customerHistoryStatus(string $status): string
{
    $labels = [
        'placed' => 'Order placed',
        'assigned' => 'Delivery partner assigned',
        'picked_up' => 'Picked up',
        'in_transit' => 'On the way',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ];

    return $labels[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

$orders = [];
$itemsByOrder = [];
$pageError = '';
$pageSize = 20;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page === false ? 1 : max(1, $page);
$customerId = (int)$_SESSION['customer_id'];
$totalOrders = 0;
$totalPages = 1;

try {
    $pdo = Database::getConnection();

    $countStatement = $pdo->prepare(
        'SELECT COUNT(*) FROM customer_orders WHERE customer_id = ?'
    );
    $countStatement->execute([$customerId]);
    $totalOrders = (int)$countStatement->fetchColumn();
    $totalPages = max(1, (int)ceil($totalOrders / $pageSize));
    $page = min($page, $totalPages);

    $orderStatement = $pdo->prepare(
        'SELECT orders.id, orders.order_reference, orders.subtotal, orders.delivery_fee,
                orders.platform_fee, orders.total, orders.currency, orders.status,
                orders.payment_status, orders.created_at,
                tracking.id AS tracking_id, tracking.status AS tracking_status
         FROM customer_orders AS orders
         LEFT JOIN delivery_tracking_sessions AS tracking
           ON tracking.order_reference = orders.order_reference
          AND tracking.customer_id = orders.customer_id
         WHERE orders.customer_id = ?
         ORDER BY orders.created_at DESC, orders.id DESC
         LIMIT ? OFFSET ?'
    );
    $orderStatement->bindValue(1, $customerId, PDO::PARAM_INT);
    $orderStatement->bindValue(2, $pageSize, PDO::PARAM_INT);
    $orderStatement->bindValue(3, ($page - 1) * $pageSize, PDO::PARAM_INT);
    $orderStatement->execute();
    $orders = $orderStatement->fetchAll(PDO::FETCH_ASSOC);

    if ($orders !== []) {
        $orderIds = array_map(static function (array $order): int {
            return (int)$order['id'];
        }, $orders);
        $placeholders = implode(', ', array_fill(0, count($orderIds), '?'));
        $itemStatement = $pdo->prepare(
            "SELECT order_id, product_name, shop_name, product_type, unit,
                    quantity, unit_price, packaging_charge, line_total
             FROM customer_order_items
             WHERE order_id IN ({$placeholders})
             ORDER BY order_id, id"
        );
        $itemStatement->execute($orderIds);
        foreach ($itemStatement->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $itemsByOrder[(int)$item['order_id']][] = $item;
        }
    }
} catch (Throwable $exception) {
    error_log('Customer order history could not be loaded: ' . $exception->getMessage());
    http_response_code(503);
    $pageError = 'Your order history is temporarily unavailable. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="View your BuddyDukaan order history and delivery status.">
    <title>Order History | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #fff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --orange-soft: #fff4ed;
            --red-soft: #fff0ef;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--canvas); color: var(--ink); }
        a { color: var(--green-dark); font-weight: 650; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .site-header { position: sticky; top: 0; z-index: 2; background: rgba(255,255,255,.96); border-bottom: 1px solid var(--line); }
        .header-inner { max-width: 1000px; min-height: 64px; margin: auto; padding: 12px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; color: var(--green-dark); font-size: 1.15rem; font-weight: 800; }
        .brand-mark { width: 36px; height: 36px; display: grid; place-items: center; border-radius: 12px; color: white; background: var(--green); }
        .back-link { font-size: .9rem; }
        .header-actions { display: flex; align-items: center; gap: 14px; }
        main { max-width: 1000px; margin: 0 auto; padding: 32px 24px 64px; }
        .page-heading { margin-bottom: 24px; }
        .page-heading h1 { margin: 0 0 8px; font-size: clamp(1.6rem, 4vw, 2rem); }
        .page-heading p { margin: 0; color: var(--muted); line-height: 1.5; }
        .notice, .empty-state { padding: 24px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); color: var(--muted); line-height: 1.5; }
        .notice { border-color: #f3d9bd; background: var(--orange-soft); color: #73521c; }
        .order-list { display: grid; gap: 16px; }
        .order-card { overflow: hidden; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: 0 3px 12px rgba(22, 50, 31, .035); }
        .order-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; padding: 20px 22px; border-bottom: 1px solid var(--line); }
        .order-reference { margin: 0 0 5px; font-size: 1rem; }
        .order-date { margin: 0; color: var(--muted); font-size: .86rem; }
        .status { flex: 0 0 auto; padding: 6px 10px; border-radius: 999px; background: var(--green-soft); color: var(--green-dark); font-size: .78rem; font-weight: 750; }
        .status.cancelled { background: var(--red-soft); color: #9c3932; }
        .order-items { padding: 4px 22px; }
        .order-item { display: flex; justify-content: space-between; gap: 16px; padding: 13px 0; border-bottom: 1px solid var(--line); }
        .order-item:last-child { border-bottom: 0; }
        .item-name { font-weight: 650; }
        .item-meta { display: block; margin-top: 4px; color: var(--muted); font-size: .84rem; }
        .item-total { flex: 0 0 auto; font-weight: 650; white-space: nowrap; }
        .order-footer { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 16px 22px 20px; border-top: 1px solid var(--line); background: #fcfdfc; }
        .totals { display: grid; gap: 4px; color: var(--muted); font-size: .84rem; }
        .grand-total { color: var(--ink); font-size: 1rem; font-weight: 800; }
        .order-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 10px; }
        .button { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 9px 14px; border: 1px solid var(--line); border-radius: 9px; background: #fff; color: var(--ink); font-size: .88rem; font-weight: 700; }
        .button-primary { border-color: var(--green); background: var(--green); color: #fff; }
        .button-primary:hover { background: var(--green-dark); text-decoration: none; }
        .pagination { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-top: 20px; color: var(--muted); font-size: .9rem; }
        @media (max-width: 600px) {
            .header-inner { padding: 10px 16px; }
            main { padding: 24px 14px 48px; }
            .order-header { padding: 16px; }
            .order-items { padding: 4px 16px; }
            .order-footer { align-items: stretch; flex-direction: column; padding: 14px 16px 16px; }
            .order-actions { justify-content: flex-start; }
            .order-item { gap: 8px; }
            .pagination { align-items: flex-start; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=5">
    <script src="/cust/theme.js?v=4" defer></script>
    <script src="/cust/cart-nav.js?v=1" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                <span class="brand-mark" aria-hidden="true">B</span>
                BuddyDukaan
            </a>
            <nav class="header-actions" aria-label="Customer navigation">
                <a class="customer-cart-link" href="/cust/cart.php" aria-label="Shopping cart" title="Cart">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                        <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                    </svg>
                    <span class="customer-cart-count" data-customer-cart-count hidden>0</span>
                </a>
                <a class="back-link" href="/cust/dashboard.php">Back to dashboard</a>
            </nav>
        </div>
    </header>
    <main>
        <div class="page-heading">
            <h1>Order History</h1>
            <p>Review your purchases and check the latest delivery status.</p>
        </div>

        <?php if ($pageError !== ''): ?>
            <p class="notice" role="alert"><?= customerHistoryEscape($pageError) ?></p>
        <?php elseif ($orders === []): ?>
            <section class="empty-state">
                <h2>No orders yet</h2>
                <p>Your completed and current orders will appear here after you place an order.</p>
                <a class="button button-primary" href="/index.php">Start shopping</a>
            </section>
        <?php else: ?>
            <div class="order-list">
                <?php foreach ($orders as $order): ?>
                    <?php
                    $orderId = (int)$order['id'];
                    $status = (string)($order['tracking_status'] ?: $order['status']);
                    $currency = (string)($order['currency'] ?: 'INR');
                    $items = $itemsByOrder[$orderId] ?? [];
                    $packagingChargesTotal = array_sum(array_map(
                        static function (array $item): float {
                            return (float)$item['packaging_charge'] * (int)$item['quantity'];
                        },
                        $items
                    ));
                    ?>
                    <article class="order-card">
                        <header class="order-header">
                            <div>
                                <h2 class="order-reference">Order <?= customerHistoryEscape((string)$order['order_reference']) ?></h2>
                                <p class="order-date"><?= customerHistoryEscape(date('M j, Y · g:i A', strtotime((string)$order['created_at']))) ?></p>
                            </div>
                            <span class="status<?= $status === 'cancelled' ? ' cancelled' : '' ?>">
                                <?= customerHistoryEscape(customerHistoryStatus($status)) ?>
                            </span>
                        </header>
                        <div class="order-items">
                            <?php foreach ($items as $item): ?>
                                <div class="order-item">
                                    <div>
                                        <span class="item-name"><?= customerHistoryEscape((string)$item['product_name']) ?></span>
                                        <span class="item-meta">
                                            <?= customerHistoryEscape((string)$item['shop_name']) ?>
                                            <?php if ((string)$item['product_type'] !== ''): ?>
                                                · <?= customerHistoryEscape((string)$item['product_type']) ?>
                                            <?php endif; ?>
                                            · <?= (int)$item['quantity'] ?> × <?= customerHistoryEscape($currency) ?> <?= number_format((float)$item['unit_price'], 2) ?>
                                            <?php if ((float)$item['packaging_charge'] > 0): ?>
                                                · Packaging <?= customerHistoryEscape($currency) ?> <?= number_format((float)$item['packaging_charge'], 2) ?>/unit
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                    <span class="item-total"><?= customerHistoryEscape($currency) ?> <?= number_format((float)$item['line_total'], 2) ?></span>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($items === []): ?>
                                <p class="order-date">Item details are unavailable for this order.</p>
                            <?php endif; ?>
                        </div>
                        <footer class="order-footer">
                            <div class="totals">
                                <span>Products: <?= customerHistoryEscape($currency) ?> <?= number_format((float)$order['subtotal'] - $packagingChargesTotal, 2) ?></span>
                                <?php if ($packagingChargesTotal > 0): ?>
                                    <span>Packaging: <?= customerHistoryEscape($currency) ?> <?= number_format($packagingChargesTotal, 2) ?></span>
                                <?php endif; ?>
                                <span>Delivery: <?= customerHistoryEscape($currency) ?> <?= number_format((float)$order['delivery_fee'], 2) ?></span>
                                <span>Platform fee: <?= customerHistoryEscape($currency) ?> <?= number_format((float)$order['platform_fee'], 2) ?></span>
                                <strong class="grand-total">Total: <?= customerHistoryEscape($currency) ?> <?= number_format((float)$order['total'], 2) ?></strong>
                                <span>Payment: <?= customerHistoryEscape(ucfirst(str_replace('_', ' ', (string)$order['payment_status']))) ?></span>
                            </div>
                            <div class="order-actions">
                                <a class="button" href="/cust/order-confirmation.php?reference=<?= rawurlencode((string)$order['order_reference']) ?>">Order details</a>
                                <?php if ($order['tracking_id'] !== null): ?>
                                    <a class="button button-primary" href="/Maps/customer.php?id=<?= (int)$order['tracking_id'] ?>">Track delivery</a>
                                <?php endif; ?>
                            </div>
                        </footer>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="Order history pages">
                    <?php if ($page > 1): ?>
                        <a class="button" href="?page=<?= $page - 1 ?>">Newer orders</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                    <span>Page <?= $page ?> of <?= $totalPages ?></span>
                    <?php if ($page < $totalPages): ?>
                        <a class="button" href="?page=<?= $page + 1 ?>">Older orders</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
