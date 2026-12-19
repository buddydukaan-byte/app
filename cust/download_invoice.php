<?php
session_start();

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/CustomerInvoicePdfRenderer.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
if ($orderId === false || $orderId === null || $orderId < 1) {
    http_response_code(404);
    exit('Invoice not found.');
}

try {
    $pdo = Database::getConnection();
    CustomerInvoiceSchema::ensureSchema($pdo);
    $orderStatement = $pdo->prepare(
        "SELECT orders.id, orders.order_reference, orders.currency
         FROM customer_orders AS orders
         WHERE orders.id = ?
           AND orders.customer_id = ?
           AND (
               orders.status = 'delivered'
               OR EXISTS (
                   SELECT 1
                   FROM delivery_tracking_sessions AS tracking
                   WHERE tracking.order_reference = orders.order_reference
                     AND tracking.customer_id = orders.customer_id
                     AND tracking.status = 'delivered'
               )
           )
         LIMIT 1"
    );
    $orderStatement->execute([(int)$orderId, (int)$_SESSION['customer_id']]);
    $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
    $orderStatement->closeCursor();
    if (!$order) {
        http_response_code(404);
        exit('Invoice not found.');
    }

    CustomerInvoiceService::issueForDeliveredOrder($pdo, (int)$order['id']);
    $invoiceStatement = $pdo->prepare(
        'SELECT *
         FROM customer_store_invoices
         WHERE order_id = ?
         ORDER BY shop_id'
    );
    $invoiceStatement->execute([(int)$order['id']]);
    $invoices = $invoiceStatement->fetchAll(PDO::FETCH_ASSOC);
    $invoiceStatement->closeCursor();
    if ($invoices === []) {
        throw new RuntimeException('No store invoices are available for this order.');
    }

    $itemsStatement = $pdo->prepare(
        'SELECT product_name, hsn_code, hsn_description, unit, quantity,
                unit_price, packaging_charge, gst_rate
         FROM customer_order_items
         WHERE order_id = ? AND shop_id = ?
         ORDER BY id'
    );
    $documents = [];
    foreach ($invoices as $invoice) {
        $itemsStatement->execute([(int)$order['id'], (int)$invoice['shop_id']]);
        $items = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);
        $itemsStatement->closeCursor();
        if ($items === []) {
            throw new RuntimeException('A store invoice has no order items.');
        }
        $invoice['order_reference'] = (string)$order['order_reference'];
        $documents[] = ['invoice' => $invoice, 'items' => $items];
    }

    $pdfContent = CustomerInvoicePdfRenderer::render(
        $documents,
        (string)($order['currency'] ?: 'INR')
    );
    $safeOrderReference = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$order['order_reference']);
    $fileName = 'invoices-order-' . trim((string)$safeOrderReference, '-') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('Content-Length: ' . strlen($pdfContent));
    header('Cache-Control: private, no-store');
    echo $pdfContent;
} catch (Throwable $exception) {
    error_log('Customer invoice PDF could not be generated: ' . $exception->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'This invoice is temporarily unavailable. Please try again later.';
}
