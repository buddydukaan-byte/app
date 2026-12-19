<?php

require_once __DIR__ . '/../src/CustomerInvoicePdfRenderer.php';

$invoice = [
    'document_type' => 'tax_invoice',
    'invoice_date' => '2025-04-01 10:00:00+05:30',
    'order_reference' => 'ORDER-TEST-1',
    'seller_address' => '1 Market Road',
    'seller_city' => 'Bengaluru',
    'seller_state' => 'Karnataka',
    'seller_pincode' => '560001',
    'seller_gst_number' => '29ABCDE1234F1Z5',
    'buyer_name' => 'Test Customer',
    'buyer_address' => '2 Customer Road',
    'buyer_state' => 'Karnataka',
    'buyer_phone' => '9000000000',
];
$item = [
    'product_name' => 'Test Product',
    'hsn_code' => '123456',
    'hsn_description' => 'Test HSN description',
    'unit' => 'piece',
    'quantity' => 1,
    'unit_price' => 118,
    'packaging_charge' => 0,
    'gst_rate' => 18,
];
$secondInvoice = $invoice;
$secondInvoice['invoice_number'] = 'BDK/2025-26/00002';
$secondInvoice['seller_name'] = 'Second Test Store';
$secondItem = $item;
$secondItem['product_name'] = 'Second Store Product';
$secondItem['gst_rate'] = 5;
$zeroInvoice = $invoice;
$zeroInvoice['invoice_number'] = 'BDK/2025-26/00003';
$zeroInvoice['seller_name'] = 'Zero Rate Test Store';
$zeroItem = $item;
$zeroItem['product_name'] = 'Zero Rate Product';
$zeroItem['gst_rate'] = 0;
$receiptInvoice = $invoice;
$receiptInvoice['document_type'] = 'receipt';
$receiptInvoice['invoice_number'] = 'BDK/2025-26/00004';
$receiptInvoice['seller_name'] = 'Receipt Test Store';
$receiptItem = $item;
$receiptItem['product_name'] = 'Receipt Product';
unset($receiptItem['gst_rate']);

$pdf = CustomerInvoicePdfRenderer::render([
    ['invoice' => $invoice + ['invoice_number' => 'BDK/2025-26/00001', 'seller_name' => 'Test Store'], 'items' => [$item]],
    ['invoice' => $secondInvoice, 'items' => [$secondItem]],
    ['invoice' => $zeroInvoice, 'items' => [$zeroItem]],
    ['invoice' => $receiptInvoice, 'items' => [$receiptItem]],
], 'INR');

if (substr($pdf, 0, 5) !== '%PDF-' || strlen($pdf) < 1000) {
    throw new RuntimeException('The customer invoice renderer must return a valid PDF document.');
}
$pageCount = preg_match_all('/\/Type\s*\/Page\b/', $pdf);
if ($pageCount < 4) {
    throw new RuntimeException('The consolidated PDF must include a separate page for each store invoice.');
}

$rendererSource = file_get_contents(__DIR__ . '/../src/CustomerInvoicePdfRenderer.php');
if ($rendererSource === false
    || !str_contains($rendererSource, 'CGST and SGST are omitted because this store document is a Receipt')
    || !str_contains($rendererSource, 'composition-registered seller issues a Bill of Supply')) {
    throw new RuntimeException('Non-tax store documents must explain why CGST and SGST are omitted.');
}

echo "Customer invoice PDF renderer test passed.\n";
