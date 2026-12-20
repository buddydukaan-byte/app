<?php
session_start();

require_once __DIR__ . '/../src/Database.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

if (empty($_SESSION['customer_order_history_csrf'])) {
    $_SESSION['customer_order_history_csrf'] = bin2hex(random_bytes(32));
}
$orderHistoryCsrfToken = (string)$_SESSION['customer_order_history_csrf'];

function customerHistoryEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function customerHistoryProductImage($images): string
{
    if (is_string($images)) {
        $decoded = json_decode($images, true);
        $images = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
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
        'SELECT orders.id, orders.order_reference, orders.status,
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
            "SELECT order_item.order_id, order_item.product_id,
                    order_item.product_name, order_item.shop_name,
                    order_item.product_type, order_item.unit, order_item.quantity,
                    order_item.unit_price, order_item.packaging_charge, order_item.line_total,
                    product.images AS product_images
             FROM customer_order_items AS order_item
             LEFT JOIN products AS product
               ON product.id = order_item.product_id AND product.shop_id = order_item.shop_id
             WHERE order_item.order_id IN ({$placeholders})
             ORDER BY order_item.order_id, order_item.id"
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
        .header-brand-group { display: flex; align-items: center; gap: 14px; min-width: 0; }
        .brand { display: inline-flex; align-items: center; gap: 10px; color: var(--green-dark); font-size: 1.15rem; font-weight: 800; }
        .brand-mark { width: 36px; height: 36px; display: grid; place-items: center; border-radius: 12px; color: white; background: var(--green); }
        .back-link { width: 42px; height: 42px; display: inline-grid; place-items: center; flex: 0 0 auto; border: 1px solid var(--line); border-radius: 11px; color: var(--green-dark); background: #fff; }
        .back-link:hover { border-color: var(--green); background: var(--green-soft); text-decoration: none; }
        .back-link:focus-visible { outline: 3px solid rgba(24, 122, 69, .35); outline-offset: 2px; }
        .back-link svg { width: 19px; height: 19px; }
        .header-actions { display: flex; align-items: center; gap: 14px; }
        main { max-width: 1000px; margin: 0 auto; padding: 32px 24px 64px; }
        .page-heading { margin-bottom: 24px; }
        .page-heading h1 { margin: 0 0 8px; font-size: clamp(1.6rem, 4vw, 2rem); }
        .page-heading p { margin: 0; color: var(--muted); line-height: 1.5; }
        .notice, .empty-state { padding: 24px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); color: var(--muted); line-height: 1.5; }
        .notice { border-color: #f3d9bd; background: var(--orange-soft); color: #73521c; }
        .order-list { display: grid; gap: 16px; }
        .order-card { overflow: hidden; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: 0 3px 12px rgba(22, 50, 31, .035); }
        .order-header { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 18px 22px; border-bottom: 1px solid var(--line); }
        .order-heading-line { display: flex; align-items: center; gap: 8px; min-width: 0; }
        .order-reference { overflow: hidden; margin: 0; font-size: 1rem; text-overflow: ellipsis; white-space: nowrap; }
        .order-status-actions { display: flex; align-items: center; gap: 8px; flex: 0 0 auto; }
        .order-toggle { width: 36px; height: 36px; display: inline-grid; place-items: center; flex: 0 0 auto; border: 1px solid var(--line); border-radius: 9px; background: #fff; color: var(--green-dark); }
        .order-toggle:hover { background: var(--green-soft); }
        .order-toggle:focus-visible { outline: 3px solid rgba(24, 122, 69, .35); outline-offset: 2px; }
        .order-toggle svg { width: 18px; height: 18px; }
        .order-date { margin: 0; color: var(--muted); font-size: .86rem; }
        .status { flex: 0 0 auto; padding: 6px 10px; border-radius: 999px; background: var(--green-soft); color: var(--green-dark); font-size: .78rem; font-weight: 750; }
        .status.cancelled { background: var(--red-soft); color: #9c3932; }
        .order-products { display: flex; gap: 10px; overflow-x: auto; padding: 14px 22px; overscroll-behavior-x: contain; }
        .order-product { position: relative; flex: 0 0 68px; width: 68px; height: 68px; overflow: hidden; border: 1px solid var(--line); border-radius: 11px; background: var(--canvas); }
        .order-product img { width: 100%; height: 100%; display: block; object-fit: cover; }
        .order-product-placeholder { width: 100%; height: 100%; display: grid; place-items: center; color: var(--muted); }
        .order-product-placeholder svg { width: 28px; height: 28px; }
        .order-product-quantity { position: absolute; right: 3px; bottom: 3px; padding: 2px 5px; border-radius: 999px; background: rgba(23, 33, 27, .8); color: #fff; font-size: .68rem; font-weight: 700; }
        .order-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 0 22px 16px; }
        .button { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 9px 14px; border: 1px solid var(--line); border-radius: 9px; background: #fff; color: var(--ink); font-size: .88rem; font-weight: 700; }
        .button-primary { border-color: var(--green); background: var(--green); color: #fff; }
        .button-primary:hover { background: var(--green-dark); text-decoration: none; }
        .order-again-status { flex: 1 0 100%; margin: 0; color: var(--muted); font-size: .82rem; }
        .order-again-status[hidden] { display: none; }
        .order-again-cart[hidden] { display: none; }
        .pagination { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-top: 20px; color: var(--muted); font-size: .9rem; }
        @media (max-width: 600px) {
            .header-inner { padding: 10px 16px; }
            main { padding: 24px 14px 48px; }
            .order-header { padding: 14px 16px; }
            .order-products { padding: 12px 16px; }
            .order-actions { padding: 0 16px 14px; }
            .pagination { align-items: flex-start; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=6">
    <script src="/cust/theme.js?v=5" defer></script>
    <script src="/cust/cart-nav.js?v=1" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <div class="header-brand-group">
                <a class="back-link" href="/cust/dashboard.php" aria-label="Back to dashboard" title="Back to dashboard">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M19 12H5M12 19l-7-7 7-7"></path>
                    </svg>
                </a>
                <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                    <span class="brand-mark" aria-hidden="true">B</span>
                    BuddyDukaan
                </a>
            </div>
            <nav class="header-actions" aria-label="Customer navigation">
                <a class="customer-cart-link" href="/cust/cart.php" aria-label="Shopping cart" title="Cart">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                        <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                    </svg>
                    <span class="customer-cart-count" data-customer-cart-count hidden>0</span>
                </a>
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
                    $orderReference = (string)$order['order_reference'];
                    $status = (string)($order['tracking_status'] ?: $order['status']);
                    $items = $itemsByOrder[$orderId] ?? [];
                    ?>
                    <article class="order-card">
                        <header class="order-header">
                            <div class="order-heading-line">
                                <h2 class="order-reference">Order <?= customerHistoryEscape($orderReference) ?></h2>
                            </div>
                            <div class="order-status-actions">
                                <span class="status<?= $status === 'cancelled' ? ' cancelled' : '' ?>">
                                    <?= customerHistoryEscape(customerHistoryStatus($status)) ?>
                                </span>
                                <a
                                    class="order-toggle"
                                    href="/cust/order_summary.php?id=<?= $orderId ?>"
                                    aria-label="View summary for order <?= customerHistoryEscape($orderReference) ?>"
                                    title="View order summary"
                                >
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path d="m9 18 6-6-6-6"></path>
                                    </svg>
                                </a>
                            </div>
                        </header>
                        <div class="order-products" role="list" aria-label="Products in order <?= customerHistoryEscape($orderReference) ?>">
                            <?php foreach ($items as $item): ?>
                                <?php $imageUrl = customerHistoryProductImage($item['product_images'] ?? null); ?>
                                <div class="order-product" role="listitem" title="<?= customerHistoryEscape((string)$item['product_name']) ?>">
                                    <?php if ($imageUrl !== ''): ?>
                                        <img
                                            src="<?= customerHistoryEscape($imageUrl) ?>"
                                            alt="<?= customerHistoryEscape((string)$item['product_name']) ?>"
                                            loading="lazy"
                                            onerror="retryHistoryProductImage(this)"
                                        >
                                    <?php else: ?>
                                        <span class="order-product-placeholder" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                                                <rect x="3" y="3" width="18" height="18" rx="2"></rect>
                                                <circle cx="8.5" cy="8.5" r="1.5"></circle>
                                                <path d="m21 15-5-5L5 21"></path>
                                            </svg>
                                        </span>
                                    <?php endif; ?>
                                    <span class="order-product-quantity">×<?= (int)$item['quantity'] ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="order-actions">
                            <?php if ($order['tracking_id'] !== null): ?>
                                <a class="button button-primary" href="/Maps/customer.php?id=<?= (int)$order['tracking_id'] ?>">Track delivery</a>
                            <?php endif; ?>
                            <?php if ($items !== []): ?>
                                <button
                                    class="button"
                                    type="button"
                                    data-order-again
                                    data-order-id="<?= $orderId ?>"
                                    data-csrf-token="<?= customerHistoryEscape($orderHistoryCsrfToken) ?>"
                                >Order Again</button>
                            <?php endif; ?>
                            <p class="order-again-status" role="status" data-order-again-status hidden></p>
                            <a class="button button-primary order-again-cart" href="/cust/cart.php" data-order-again-cart hidden>View cart</a>
                        </div>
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
    <script>
        function historyDriveImageCandidates(source) {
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

        function retryHistoryProductImage(image) {
            const source = image.dataset.driveSource || image.src;
            image.dataset.driveSource = source;
            const candidates = historyDriveImageCandidates(source);
            const attempt = Number(image.dataset.driveAttempt || 0);
            if (attempt >= candidates.length) {
                image.hidden = true;
                return;
            }
            image.dataset.driveAttempt = String(attempt + 1);
            image.src = candidates[attempt];
        }

        document.querySelectorAll('[data-order-again]').forEach(button => {
            button.addEventListener('click', async () => {
                const orderCard = button.closest('.order-card');
                const status = orderCard.querySelector('[data-order-again-status]');
                const cartLink = orderCard.querySelector('[data-order-again-cart]');
                button.disabled = true;
                status.hidden = false;
                status.textContent = 'Adding this order to your cart…';

                try {
                    const response = await fetch('/dukaan/api/customer-catalog.php?action=add_order_to_cart', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            order_id: Number(button.dataset.orderId),
                            csrf_token: button.dataset.csrfToken
                        })
                    });
                    const result = await response.json();
                    const unavailable = Array.isArray(result.unavailable_products)
                        ? result.unavailable_products
                        : [];
                    const unavailableMessage = unavailable
                        .map(item => item.name + ': ' + item.reason)
                        .join('; ');
                    if (!response.ok || !result.success) {
                        if (Number(result.added_products) === 0 && unavailableMessage) {
                            status.textContent = 'No products were added. Unavailable products were not added: '
                                + unavailableMessage;
                            status.setAttribute('role', 'alert');
                            button.disabled = false;
                            return;
                        }
                        throw new Error([result.message, unavailableMessage].filter(Boolean).join(' '));
                    }

                    if (unavailableMessage) {
                        status.textContent = result.message + ' Unavailable products were not added: '
                            + unavailableMessage;
                        cartLink.hidden = false;
                        button.textContent = 'Added to cart';
                        return;
                    }

                    status.textContent = result.message;
                    status.textContent += ' Opening your cart…';
                    window.setTimeout(() => window.location.assign('/cust/cart.php'), 1200);
                } catch (error) {
                    console.error('Could not reorder customer order:', error);
                    status.textContent = error.message || 'Could not add this order to your cart. Please try again.';
                    button.disabled = false;
                }
            });
        });
    </script>
</body>
</html>
