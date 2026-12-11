<?php
session_start();

require_once __DIR__ . '/../src/Database.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

function customerOrderConfirmationEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$order = null;
$items = [];
$packagingChargesTotal = 0.0;
$shopFees = [];
$pageError = '';
$orderReference = isset($_GET['reference']) && is_string($_GET['reference'])
    ? trim($_GET['reference'])
    : '';

if ($orderReference !== '' && strlen($orderReference) <= 100) {
    try {
        $pdo = Database::getConnection();
        $statement = $pdo->prepare(
            'SELECT orders.order_reference, orders.delivery_address, orders.subtotal,
                    orders.delivery_fee, orders.handling_fee,
                    orders.store_delivery_fees, orders.selected_store_surcharge,
                    orders.platform_fee, orders.total,
                    orders.payment_status, orders.created_at,
                    person.full_name AS delivery_person_name
             FROM customer_orders AS orders
             LEFT JOIN delivery_persons AS person ON person.id = orders.delivery_person_id
             WHERE orders.order_reference = ? AND orders.customer_id = ?'
        );
        $statement->execute([$orderReference, (int)$_SESSION['customer_id']]);
        $order = $statement->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($order) {
            $itemStatement = $pdo->prepare(
                'SELECT product_name, shop_name, product_type, unit,
                        quantity, unit_price, packaging_charge, line_total
                 FROM customer_order_items
                 WHERE order_id = (
                     SELECT id FROM customer_orders WHERE order_reference = ?
                 )
                 ORDER BY id'
            );
            $itemStatement->execute([$orderReference]);
            $items = $itemStatement->fetchAll(PDO::FETCH_ASSOC);
            foreach ($items as $item) {
                $packagingChargesTotal += (float)$item['packaging_charge'] * (int)$item['quantity'];
            }

            $feeStatement = $pdo->prepare(
                'SELECT shop_name, store_delivery_fee, delivery_mode
                 FROM customer_order_shop_allocations
                 WHERE order_id = (
                     SELECT id FROM customer_orders WHERE order_reference = ?
                 )
                 ORDER BY pickup_order'
            );
            $feeStatement->execute([$orderReference]);
            $shopFees = $feeStatement->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $exception) {
        error_log('Customer order confirmation could not be loaded: ' . $exception->getMessage());
        http_response_code(503);
        $pageError = 'Your order details could not be loaded right now. Please try again later.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order status | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            --ink: #17211b;
            --muted: #647168;
            --line: #e8eee9;
            --surface: #fff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --orange: #e98135;
            color: var(--ink);
            background: var(--canvas);
        }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px; }
        main { max-width: 720px; margin: 0 auto; padding: 28px; background: var(--surface); border: 1px solid var(--line); border-radius: 16px; box-shadow: 0 8px 26px rgba(22, 50, 31, .06); }
        h1 { margin-top: 0; }
        .notice { padding: 14px; border-radius: 10px; background: var(--green-soft); color: var(--green-dark); line-height: 1.5; }
        .warning { background: #fff6e8; color: #73521c; }
        .muted { color: var(--muted); line-height: 1.5; }
        .items { border-top: 1px solid var(--line); margin: 20px 0; }
        .item { display: flex; justify-content: space-between; gap: 16px; padding: 13px 0; border-bottom: 1px solid var(--line); }
        .item span { display: block; margin-top: 4px; color: var(--muted); font-size: .9rem; }
        .totals { display: grid; gap: 8px; margin: 20px 0; }
        .total { display: flex; justify-content: space-between; gap: 16px; }
        .total.grand { padding-top: 10px; border-top: 1px solid var(--line); font-size: 1.1rem; font-weight: 750; }
        .button { display: inline-flex; margin-top: 8px; padding: 11px 16px; border-radius: 9px; background: var(--green); color: #fff; font-weight: 700; text-decoration: none; }
        @media (max-width: 520px) { main { padding: 20px; } .item { flex-direction: column; gap: 6px; } }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
<main>
    <?php if ($pageError !== ''): ?>
        <h1>Order status</h1>
        <p class="notice warning"><?= customerOrderConfirmationEscape($pageError) ?></p>
    <?php elseif (!$order): ?>
        <h1>Order not found</h1>
        <p class="muted">We couldn’t find that order for your account.</p>
    <?php else: ?>
        <h1>Order placed</h1>
        <p class="notice">
            Order <strong><?= customerOrderConfirmationEscape($order['order_reference']) ?></strong>
            has been placed.
        </p>
        <p class="notice warning">
            No payment was collected. Payment is marked as not started and can be connected later.
        </p>
        <h2>Delivery destination</h2>
        <p class="muted"><?= customerOrderConfirmationEscape($order['delivery_address']) ?></p>
        <?php if ($order['delivery_person_name'] !== null): ?>
            <p class="muted">Delivery partner: <?= customerOrderConfirmationEscape($order['delivery_person_name']) ?></p>
        <?php else: ?>
            <p class="muted">All products in this order are handled by their shopkeepers.</p>
        <?php endif; ?>

        <div class="items">
            <?php foreach ($items as $item): ?>
                <div class="item">
                    <div>
                        <strong><?= customerOrderConfirmationEscape($item['product_name']) ?></strong>
                        <span><?= customerOrderConfirmationEscape($item['shop_name']) ?> · <?= (int)$item['quantity'] ?> × ₹<?= number_format((float)$item['unit_price'], 2) ?>
                            <?php if ((float)$item['packaging_charge'] > 0): ?>
                                · Packaging ₹<?= number_format((float)$item['packaging_charge'], 2) ?> per unit
                            <?php endif; ?>
                        </span>
                    </div>
                    <strong>₹<?= number_format((float)$item['line_total'], 2) ?></strong>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="totals">
            <div class="total"><span>Products</span><span>₹<?= number_format((float)$order['subtotal'] - $packagingChargesTotal, 2) ?></span></div>
            <?php if ($packagingChargesTotal > 0): ?>
                <div class="total"><span>Packaging charges</span><span>₹<?= number_format($packagingChargesTotal, 2) ?></span></div>
            <?php endif; ?>
            <?php if ((float)$order['store_delivery_fees'] > 0): ?>
                <div class="total"><span>Store delivery fees</span><span>₹<?= number_format((float)$order['store_delivery_fees'], 2) ?></span></div>
                <?php foreach ($shopFees as $shopFee): ?>
                    <?php if ((float)$shopFee['store_delivery_fee'] > 0): ?>
                        <div class="total"><span><?= customerOrderConfirmationEscape($shopFee['shop_name']) ?>
                            <?= $shopFee['delivery_mode'] === 'self_delivery' ? 'shop delivery' : 'delivery' ?></span>
                            <span>₹<?= number_format((float)$shopFee['store_delivery_fee'], 2) ?></span>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
            <div class="total"><span>Delivery</span><span>₹<?= number_format((float)$order['delivery_fee'], 2) ?></span></div>
            <div class="total"><span>Handling</span><span>₹<?= number_format((float)$order['handling_fee'], 2) ?></span></div>
            <?php if ((float)$order['selected_store_surcharge'] > 0): ?>
                <div class="total"><span>Requested-store distance surcharge</span><span>₹<?= number_format((float)$order['selected_store_surcharge'], 2) ?></span></div>
            <?php endif; ?>
            <?php if ((float)$order['platform_fee'] > 0): ?>
                <div class="total"><span>Other platform fee</span><span>₹<?= number_format((float)$order['platform_fee'], 2) ?></span></div>
            <?php endif; ?>
            <div class="total grand"><span>Order total</span><span>₹<?= number_format((float)$order['total'], 2) ?></span></div>
        </div>
    <?php endif; ?>
    <a class="button" href="/category.php">Continue shopping</a>
</main>
</body>
</html>
