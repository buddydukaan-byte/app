<?php

require_once __DIR__ . '/../src/CustomerInvoiceService.php';

function assertInvoiceLineAmounts(array $actual, array $expected, string $case): void
{
    foreach ($expected as $key => $value) {
        if (abs($actual[$key] - $value) > 0.001) {
            throw new RuntimeException(
                $case . ' expected ' . $key . ' ' . $value . ', received ' . $actual[$key]
            );
        }
    }
}

$localTaxInvoice = CustomerInvoiceService::calculateLineAmounts([
    'unit_price' => 118,
    'packaging_charge' => 0,
    'quantity' => 1,
    'gst_rate' => 18,
], true, false);
assertInvoiceLineAmounts($localTaxInvoice, [
    'gross' => 118,
    'taxable' => 100,
    'cgst' => 9,
    'sgst' => 9,
    'igst' => 0,
], 'Local inclusive GST');

$zeroRateTaxInvoice = CustomerInvoiceService::calculateLineAmounts([
    'unit_price' => 118,
    'packaging_charge' => 0,
    'quantity' => 1,
    'gst_rate' => 0,
], true, false);
assertInvoiceLineAmounts($zeroRateTaxInvoice, [
    'gross' => 118,
    'taxable' => 118,
    'cgst' => 0,
    'sgst' => 0,
    'igst' => 0,
], 'Zero-rate local invoice');

$interstateTaxInvoice = CustomerInvoiceService::calculateLineAmounts([
    'unit_price' => 50,
    'packaging_charge' => 2.5,
    'quantity' => 2,
    'gst_rate' => 5,
], true, true);
assertInvoiceLineAmounts($interstateTaxInvoice, [
    'gross' => 105,
    'taxable' => 100,
    'cgst' => 0,
    'sgst' => 0,
    'igst' => 5,
], 'Interstate inclusive GST');

$receipt = CustomerInvoiceService::calculateLineAmounts([
    'unit_price' => 12.5,
    'packaging_charge' => 1.5,
    'quantity' => 2,
], false, false);
assertInvoiceLineAmounts($receipt, [
    'gross' => 28,
    'taxable' => 28,
    'cgst' => 0,
    'sgst' => 0,
    'igst' => 0,
], 'Receipt total');

$invalidRateRejected = false;
try {
    CustomerInvoiceService::calculateLineAmounts([
        'unit_price' => 10,
        'packaging_charge' => 0,
        'quantity' => 1,
        'gst_rate' => 101,
    ], true, false);
} catch (InvalidArgumentException $exception) {
    $invalidRateRejected = true;
}
if (!$invalidRateRejected) {
    throw new RuntimeException('An invalid GST rate must not produce an invoice tax amount.');
}

if (CustomerInvoiceService::isInterstate('29ABCDE1234F1Z5', 'Karnataka', 'Tamil Nadu') !== true
    || CustomerInvoiceService::isInterstate('29ABCDE1234F1Z5', 'Karnataka', 'KA') !== false
    || CustomerInvoiceService::isInterstate('27ABCDE1234F1Z5', 'Karnataka', 'Tamil Nadu') !== null
    || CustomerInvoiceService::isInterstate('29ABCDE1234F1Z5', 'Unknown state', 'Tamil Nadu') !== null) {
    throw new RuntimeException('GST place-of-supply classification must validate the Indian state codes.');
}

echo "Customer invoice service test passed.\n";
