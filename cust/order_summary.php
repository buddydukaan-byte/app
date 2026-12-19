<?php
session_start();

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/CustomerInvoiceService.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

function customerOrderSummaryEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customerOrderSummaryImage($images): string
{
    if (is_string($images)) {
        $decoded = json_decode($images, true);
        $images = json_last_error() === JSON_ERROR_NONE ? $decoded : [$images];
    }
    if (!is_array($images)) {
        return '';
    }

    foreach ($images as $image) {
        if (!is_string($image) || trim($image) === '') {
            continue;
        }
        $image = trim($image);
        $parts = parse_url($image);
        if (!is_array($parts)) {
            continue;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (($scheme !== '' && !in_array($scheme, ['http', 'https'], true))
            || ($scheme === '' && (!str_starts_with($image, '/') || str_starts_with($image, '//')))) {
            continue;
        }

        return $image;
    }

    return '';
}

function customerOrderSummaryStatus(string $status): string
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

$orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$order = null;
$items = [];
$hasInvoices = false;
$pageError = '';
$customerId = (int)$_SESSION['customer_id'];

if ($orderId === false || $orderId === null || $orderId < 1) {
    http_response_code(404);
} else {
    try {
        $pdo = Database::getConnection();
        CustomerInvoiceSchema::ensureSchema($pdo);
        $orderStatement = $pdo->prepare(
            'SELECT orders.id, orders.order_reference, orders.subtotal, orders.delivery_fee,
                    orders.platform_fee, orders.total, orders.currency, orders.status,
                    orders.payment_status, orders.created_at,
                    tracking.status AS tracking_status
             FROM customer_orders AS orders
             LEFT JOIN delivery_tracking_sessions AS tracking
               ON tracking.order_reference = orders.order_reference
              AND tracking.customer_id = orders.customer_id
             WHERE orders.id = ? AND orders.customer_id = ?
             LIMIT 1'
        );
        $orderStatement->execute([$orderId, $customerId]);
        $order = $orderStatement->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($order === null) {
            http_response_code(404);
        } else {
            $itemStatement = $pdo->prepare(
                'SELECT order_item.shop_id, order_item.product_name, order_item.shop_name,
                        order_item.product_type, order_item.unit, order_item.quantity,
                        order_item.unit_price, order_item.packaging_charge, order_item.line_total,
                        order_item.hsn_code, order_item.hsn_description, order_item.gst_rate,
                        product.images AS product_images
                 FROM customer_order_items AS order_item
                 LEFT JOIN products AS product
                   ON product.id = order_item.product_id AND product.shop_id = order_item.shop_id
                 WHERE order_item.order_id = ?
                 ORDER BY order_item.id'
            );
            $itemStatement->execute([(int)$order['id']]);
            $items = $itemStatement->fetchAll(PDO::FETCH_ASSOC);

            if ($order['tracking_status'] === 'delivered' || $order['status'] === 'delivered') {
                CustomerInvoiceService::issueForDeliveredOrder($pdo, (int)$order['id']);
                $invoiceStatement = $pdo->prepare(
                    'SELECT id
                     FROM customer_store_invoices
                     WHERE order_id = ?
                     LIMIT 1'
                );
                $invoiceStatement->execute([(int)$order['id']]);
                $hasInvoices = $invoiceStatement->fetchColumn() !== false;
                $invoiceStatement->closeCursor();
            }
        }
    } catch (Throwable $exception) {
        error_log('Customer order summary could not be loaded: ' . $exception->getMessage());
        http_response_code(503);
        $pageError = 'This order summary is temporarily unavailable. Please try again later.';
    }
}

$currency = $order !== null ? (string)($order['currency'] ?: 'INR') : 'INR';
$packagingChargesTotal = array_sum(array_map(
    static function (array $item): float {
        return (float)$item['packaging_charge'] * (int)$item['quantity'];
    },
    $items
));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="View the products and totals for your BuddyDukaan order.">
    <title>Order Summary | BuddyDukaan</title>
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
            --red-soft: #fff0ef;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--canvas); color: var(--ink); }
        a { color: var(--green-dark); font-weight: 650; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .site-header { position: sticky; top: 0; z-index: 2; background: rgba(255,255,255,.96); border-bottom: 1px solid var(--line); }
        .header-inner { max-width: 900px; min-height: 64px; margin: auto; padding: 12px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; color: var(--green-dark); font-size: 1.15rem; font-weight: 800; }
        .brand-mark { width: 36px; height: 36px; display: grid; place-items: center; border-radius: 12px; color: white; background: var(--green); }
        main { max-width: 900px; margin: 0 auto; padding: 32px 24px 64px; }
        .back-link { display: inline-flex; align-items: center; gap: 7px; font-size: .9rem; }
        .back-link svg { width: 18px; height: 18px; }
        .page-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; margin-bottom: 20px; }
        .page-heading h1 { margin: 0 0 8px; font-size: clamp(1.6rem, 4vw, 2rem); }
        .page-heading p { margin: 0; color: var(--muted); line-height: 1.5; }
        .status { flex: 0 0 auto; padding: 7px 11px; border-radius: 999px; background: var(--green-soft); color: var(--green-dark); font-size: .8rem; font-weight: 750; }
        .status.cancelled { background: var(--red-soft); color: #9c3932; }
        .summary-card, .notice { border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: 0 3px 12px rgba(22, 50, 31, .035); }
        .summary-card { overflow: hidden; }
        .summary-meta { display: flex; flex-wrap: wrap; gap: 8px 20px; padding: 18px 22px; border-bottom: 1px solid var(--line); color: var(--muted); font-size: .88rem; }
        .product-list { display: grid; }
        .product-row { display: grid; grid-template-columns: 88px minmax(0, 1fr) auto; align-items: center; gap: 16px; padding: 18px 22px; border-bottom: 1px solid var(--line); }
        .product-image { width: 88px; height: 88px; overflow: hidden; display: grid; place-items: center; border: 1px solid var(--line); border-radius: 12px; background: var(--canvas); color: var(--muted); }
        .product-image img { width: 100%; height: 100%; object-fit: cover; }
        .product-image svg { width: 34px; height: 34px; }
        .product-name { margin: 0; font-size: 1rem; font-weight: 750; }
        .product-meta { display: block; margin-top: 5px; color: var(--muted); font-size: .86rem; line-height: 1.5; }
        .product-total { font-weight: 750; white-space: nowrap; }
        .empty-items { margin: 0; padding: 22px; color: var(--muted); }
        .totals { display: grid; gap: 10px; padding: 20px 22px; }
        .total-row { display: flex; justify-content: space-between; gap: 16px; color: var(--muted); font-size: .9rem; }
        .grand-total { display: flex; justify-content: space-between; gap: 16px; margin-top: 4px; padding-top: 14px; border-top: 1px solid var(--line); font-size: 1.1rem; font-weight: 850; }
        .button { display: inline-flex; align-items: center; justify-content: center; min-height: 42px; padding: 10px 15px; border: 1px solid var(--line); border-radius: 9px; background: #fff; color: var(--ink); font-size: .9rem; font-weight: 700; }
        .button-primary { border-color: var(--green); background: var(--green); color: #fff; }
        .button-primary:hover { background: var(--green-dark); text-decoration: none; }
        .invoice-list { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 18px; }
        .notice { padding: 22px; color: var(--muted); line-height: 1.5; }
        @media (max-width: 600px) {
            .header-inner { padding: 10px 16px; }
            main { padding: 24px 14px 48px; }
            .page-heading { flex-direction: column; gap: 12px; }
            .summary-meta { padding: 15px 16px; }
            .product-row { grid-template-columns: 72px minmax(0, 1fr); gap: 12px; padding: 14px 16px; }
            .product-image { width: 72px; height: 72px; }
            .product-total { grid-column: 2; }
            .totals { padding: 18px 16px; }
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
            <a class="back-link" href="/cust/history.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="m15 18-6-6 6-6"></path>
                    <path d="M9 12h12"></path>
                </svg>
                Back to orders
            </a>
        </div>
    </header>
    <main>
        <?php if ($pageError !== ''): ?>
            <p class="notice" role="alert"><?= customerOrderSummaryEscape($pageError) ?></p>
        <?php elseif ($order === null): ?>
            <section class="notice" role="status">
                <h1>Order not found</h1>
                <p>This order may not exist or may not belong to your account.</p>
                <a class="button button-primary" href="/cust/history.php">Back to order history</a>
            </section>
        <?php else: ?>
            <?php
            $orderReference = (string)$order['order_reference'];
            $status = (string)($order['tracking_status'] ?: $order['status']);
            $orderDateTime = new DateTimeImmutable((string)$order['created_at'], new DateTimeZone('UTC'));
            $orderTimestampUtc = $orderDateTime
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
            $orderTimestampIndia = $orderDateTime
                ->setTimezone(new DateTimeZone('Asia/Kolkata'))
                ->format('M j, Y · g:i A') . ' IST';
            ?>
            <div class="page-heading">
                <div>
                    <h1>Order summary</h1>
                    <p>Order <?= customerOrderSummaryEscape($orderReference) ?></p>
                </div>
                <span class="status<?= $status === 'cancelled' ? ' cancelled' : '' ?>">
                    <?= customerOrderSummaryEscape(customerOrderSummaryStatus($status)) ?>
                </span>
            </div>
            <section class="summary-card" aria-label="Order summary details">
                <div class="summary-meta">
                    <span>Placed <time
                        datetime="<?= customerOrderSummaryEscape($orderTimestampUtc) ?>"
                        data-order-local-time
                    ><?= customerOrderSummaryEscape($orderTimestampIndia) ?></time></span>
                    <span>Payment: <?= customerOrderSummaryEscape(ucfirst(str_replace('_', ' ', (string)$order['payment_status']))) ?></span>
                </div>
                <div class="product-list">
                    <?php foreach ($items as $item): ?>
                        <?php $imageUrl = customerOrderSummaryImage($item['product_images'] ?? null); ?>
                        <article class="product-row">
                            <div class="product-image">
                                <?php if ($imageUrl !== ''): ?>
                                    <img
                                        src="<?= customerOrderSummaryEscape($imageUrl) ?>"
                                        alt="<?= customerOrderSummaryEscape((string)$item['product_name']) ?>"
                                        loading="lazy"
                                        onerror="retryOrderSummaryImage(this)"
                                    >
                                <?php else: ?>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                                        <rect x="3" y="3" width="18" height="18" rx="2"></rect>
                                        <circle cx="8.5" cy="8.5" r="1.5"></circle>
                                        <path d="m21 15-5-5L5 21"></path>
                                    </svg>
                                <?php endif; ?>
                            </div>
                            <div>
                                <h2 class="product-name"><?= customerOrderSummaryEscape((string)$item['product_name']) ?></h2>
                                <span class="product-meta">
                                    <?= customerOrderSummaryEscape((string)$item['shop_name']) ?>
                                    <?php if ((string)$item['product_type'] !== ''): ?>
                                        · <?= customerOrderSummaryEscape((string)$item['product_type']) ?>
                                    <?php endif; ?>
                                    <?php if ((string)$item['unit'] !== ''): ?>
                                        · <?= customerOrderSummaryEscape((string)$item['unit']) ?>
                                    <?php endif; ?>
                                    <br>
                                    <?= (int)$item['quantity'] ?> × <?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$item['unit_price'], 2) ?>
                                    <?php if ((float)$item['packaging_charge'] > 0): ?>
                                        · Packaging <?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$item['packaging_charge'], 2) ?>/unit
                                    <?php endif; ?>
                                </span>
                            </div>
                            <span class="product-total"><?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$item['line_total'], 2) ?></span>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($items === []): ?>
                        <p class="empty-items">Item details are unavailable for this order.</p>
                    <?php endif; ?>
                </div>
                <div class="totals">
                    <div class="total-row">
                        <span>Products</span>
                        <span><?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$order['subtotal'] - $packagingChargesTotal, 2) ?></span>
                    </div>
                    <?php if ($packagingChargesTotal > 0): ?>
                        <div class="total-row">
                            <span>Packaging</span>
                            <span><?= customerOrderSummaryEscape($currency) ?> <?= number_format($packagingChargesTotal, 2) ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="total-row">
                        <span>Delivery</span>
                        <span><?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$order['delivery_fee'], 2) ?></span>
                    </div>
                    <div class="total-row">
                        <span>Platform fee</span>
                        <span><?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$order['platform_fee'], 2) ?></span>
                    </div>
                    <div class="grand-total">
                        <span>Total paid</span>
                        <span><?= customerOrderSummaryEscape($currency) ?> <?= number_format((float)$order['total'], 2) ?></span>
                    </div>
                </div>
            </section>
            <?php if ($hasInvoices): ?>
                <section class="invoice-list" aria-label="Invoices and receipts">
                    <a
                        class="button button-primary"
                        href="/cust/download_invoice.php?order_id=<?= (int)$order['id'] ?>"
                        aria-label="Download consolidated invoice PDF"
                    >Download Invoice</a>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <script>
        if (window.Intl && Intl.DateTimeFormat) {
            document.querySelectorAll('[data-order-local-time]').forEach(time => {
                const orderDate = new Date(time.dateTime);
                if (!Number.isNaN(orderDate.getTime())) {
                    time.textContent = new Intl.DateTimeFormat(undefined, {
                        year: 'numeric',
                        month: 'short',
                        day: 'numeric',
                        hour: 'numeric',
                        minute: '2-digit',
                        timeZoneName: 'short'
                    }).format(orderDate);
                }
            });
        }

        function orderSummaryDriveImageCandidates(source) {
            try {
                const url = new URL(source, window.location.origin);
                if (url.protocol !== 'https:'
                    || !['drive.google.com', 'drive.usercontent.google.com'].includes(url.hostname.toLowerCase())) {
                    return [];
                }
                const pathMatch = url.pathname.match(/\/(?:file\/)?d\/([A-Za-z0-9_-]+)/);
                const fileId = pathMatch ? pathMatch[1] : url.searchParams.get('id');
                const resourceKey = url.searchParams.get('resourcekey') || '';
                if (!fileId || !/^[A-Za-z0-9_-]+$/.test(fileId)
                    || (resourceKey && !/^[A-Za-z0-9_-]+$/.test(resourceKey))) {
                    return [];
                }
                const params = new URLSearchParams({ id: fileId, sz: 'w1000' });
                if (resourceKey) params.set('resourcekey', resourceKey);
                const query = params.toString();
                return [
                    '/dukaan/api/drive-image-proxy.php?' + query,
                    'https://drive.google.com/thumbnail?' + query + '&sz=w1000',
                    'https://drive.google.com/uc?export=view&' + query,
                    'https://drive.google.com/uc?export=download&' + query,
                    'https://drive.usercontent.google.com/download?' + query + '&export=view'
                ];
            } catch (error) {
                return [];
            }
        }

        function retryOrderSummaryImage(image) {
            const source = image.dataset.driveSource || image.src;
            image.dataset.driveSource = source;
            const candidates = orderSummaryDriveImageCandidates(source);
            const attempt = Number(image.dataset.driveAttempt || 0);
            if (attempt >= candidates.length) {
                image.hidden = true;
                return;
            }
            image.dataset.driveAttempt = String(attempt + 1);
            image.src = candidates[attempt];
        }

    </script>
</body>
</html>
