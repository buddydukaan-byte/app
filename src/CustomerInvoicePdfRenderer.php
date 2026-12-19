<?php
use Dompdf\Dompdf;
use Dompdf\Options;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/CustomerInvoiceService.php';

final class CustomerInvoicePdfRenderer
{
    public static function render(array $documents, string $currency): string
    {
        if ($documents === []) {
            throw new InvalidArgumentException('At least one store invoice is required.');
        }

        $sections = [];
        foreach ($documents as $index => $document) {
            if (!isset($document['invoice'], $document['items']) || $document['items'] === []) {
                throw new InvalidArgumentException('Each store invoice must include its order items.');
            }
            $sectionClass = $index === 0 ? 'store-invoice' : 'store-invoice page-break';
            $sections[] = '<section class="' . $sectionClass . '">'
                . self::renderDocument($document['invoice'], $document['items'], $currency)
                . '</section>';
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="UTF-8"><style>
            @page { margin: 28px 30px; }
            body { font-family: "DejaVu Sans", sans-serif; color: #17211b; font-size: 9px; }
            h1 { margin: 0 0 5px; font-size: 19px; }
            h2 { margin: 0 0 8px; font-size: 11px; }
            .muted { color: #68756c; }
            .top { width: 100%; margin-bottom: 16px; }
            .top td { vertical-align: top; }
            .top .right { text-align: right; }
            .meta { width: 100%; margin-bottom: 16px; border-collapse: collapse; }
            .meta td { width: 50%; padding: 9px; border: 1px solid #dfe7e1; vertical-align: top; line-height: 1.55; }
            .meta strong { display: block; margin-bottom: 4px; }
            table.lines { width: 100%; border-collapse: collapse; table-layout: fixed; }
            .lines th, .lines td { padding: 6px 4px; border: 1px solid #dfe7e1; vertical-align: top; overflow-wrap: break-word; }
            .lines th { background: #f1f6f2; text-align: left; }
            .tax-lines th:nth-child(1) { width: 20%; }
            .tax-lines th:nth-child(2) { width: 9%; }
            .tax-lines th:nth-child(3) { width: 7%; }
            .tax-lines th:nth-child(4) { width: 15%; }
            .tax-lines th:nth-child(5) { width: 17%; }
            .tax-lines th:nth-child(6) { width: 17%; }
            .tax-lines th:nth-child(7) { width: 15%; }
            .basic-lines th:nth-child(1) { width: 42%; }
            .basic-lines th:nth-child(2) { width: 15%; }
            .basic-lines th:nth-child(3) { width: 12%; }
            .basic-lines th:nth-child(4) { width: 31%; }
            .lines .number { text-align: right; }
            .tax-rate { display: block; color: #68756c; font-size: 7px; }
            small { color: #68756c; font-size: 7.5px; }
            .totals { width: 260px; margin: 14px 0 0 auto; padding: 9px; border: 1px solid #dfe7e1; }
            .totals div { display: table; width: 100%; padding: 4px 0; }
            .totals span { display: table-cell; color: #68756c; }
            .totals strong { display: table-cell; text-align: right; }
            .totals .grand-total { margin-top: 5px; padding-top: 8px; border-top: 1px solid #b8c5bb; color: #17211b; }
            .totals .grand-total span { color: #17211b; font-weight: bold; }
            .note { margin-top: 16px; color: #68756c; font-size: 8px; line-height: 1.5; }
            .page-break { page-break-before: always; }
        </style></head><body>' . implode('', $sections) . '</body></html>';

        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return $pdf->output();
    }

    private static function renderDocument(array $invoice, array $items, string $currency): string
    {
        $isTaxInvoice = $invoice['document_type'] === 'tax_invoice';
        $title = $isTaxInvoice
            ? 'Tax Invoice'
            : ($invoice['document_type'] === 'bill_of_supply' ? 'Bill of Supply' : 'Receipt');
        $rows = '';
        $grossTotal = 0.0;
        $taxableTotal = 0.0;
        $cgstTotal = 0.0;
        $sgstTotal = 0.0;

        foreach ($items as $item) {
            $amounts = CustomerInvoiceService::calculateLineAmounts($item, $isTaxInvoice, false);
            $grossTotal += $amounts['gross'];
            $taxableTotal += $amounts['taxable'];
            $cgstTotal += $amounts['cgst'];
            $sgstTotal += $amounts['sgst'];
            $productName = self::escape((string)$item['product_name']);
            $hsnCode = self::escape((string)($item['hsn_code'] ?? ''));
            $hsnDescription = trim((string)($item['hsn_description'] ?? ''));
            $hsn = $hsnCode . ($hsnDescription !== ''
                ? '<br><small>' . self::escape($hsnDescription) . '</small>'
                : '');
            $quantity = (int)$item['quantity'] . ' ' . self::escape((string)$item['unit']);

            if ($isTaxInvoice) {
                $halfRate = number_format((float)$item['gst_rate'] / 2, 2);
                $amountCell = '<td class="number">' . self::money($currency, $amounts['taxable']) . '</td>'
                    . '<td class="number"><span class="tax-rate">' . $halfRate . '%</span>'
                    . self::money($currency, $amounts['cgst']) . '</td>'
                    . '<td class="number"><span class="tax-rate">' . $halfRate . '%</span>'
                    . self::money($currency, $amounts['sgst']) . '</td>'
                    . '<td class="number">' . self::money($currency, $amounts['gross']) . '</td>';
            } else {
                $amountCell = '<td class="number">' . self::money($currency, $amounts['gross']) . '</td>';
            }

            $rows .= '<tr><td>' . $productName
                . ((float)$item['packaging_charge'] > 0 ? '<br><small>Includes packaging charge</small>' : '')
                . '</td><td>' . $hsn . '</td><td>' . $quantity . '</td>' . $amountCell . '</tr>';
        }

        $sellerAddress = implode(', ', array_filter([
            trim((string)$invoice['seller_address']),
            trim((string)$invoice['seller_city']),
            trim((string)$invoice['seller_state']),
            trim((string)$invoice['seller_pincode']),
        ], static function (string $part): bool { return $part !== ''; }));
        $date = (new DateTimeImmutable((string)$invoice['invoice_date']))
            ->setTimezone(new DateTimeZone('Asia/Kolkata'))
            ->format('d M Y');
        $gstin = trim((string)($invoice['seller_gst_number'] ?? ''));
        $sellerBlock = self::escape((string)$invoice['seller_name'])
            . '<br>' . self::escape($sellerAddress);
        if ($gstin !== '') {
            $sellerBlock .= '<br>GSTIN: ' . self::escape($gstin);
        }
        $buyerBlock = self::escape((string)$invoice['buyer_name'])
            . '<br>' . self::escape((string)$invoice['buyer_address']);
        if ((string)$invoice['buyer_state'] !== '') {
            $buyerBlock .= '<br>Place of supply: ' . self::escape((string)$invoice['buyer_state']);
        }
        if ((string)$invoice['buyer_phone'] !== '') {
            $buyerBlock .= '<br>Phone: ' . self::escape((string)$invoice['buyer_phone']);
        }

        if ($isTaxInvoice) {
            $lineHeadings = '<th class="number">Taxable value</th>'
                . '<th class="number">CGST rate / amount</th>'
                . '<th class="number">SGST rate / amount</th>'
                . '<th class="number">Line total</th>';
            $totals = '<h2>GST breakdown (intra-state)</h2>'
                . '<div><span>Taxable value</span><strong>' . self::money($currency, $taxableTotal) . '</strong></div>'
                . '<div><span>CGST</span><strong>' . self::money($currency, $cgstTotal) . '</strong></div>'
                . '<div><span>SGST</span><strong>' . self::money($currency, $sgstTotal) . '</strong></div>';
            $tableClass = 'lines tax-lines';
        } else {
            $lineHeadings = '<th class="number">Amount</th>';
            $totals = '';
            $tableClass = 'lines basic-lines';
        }

        $totals .= '<div class="grand-total"><span>Store total</span><strong>'
            . self::money($currency, $grossTotal) . '</strong></div>';
        $note = $isTaxInvoice
            ? 'Product prices include GST. The taxable values and CGST/SGST amounts are split out from the inclusive prices.'
            : ($invoice['document_type'] === 'bill_of_supply'
                ? 'This composition-registered seller issues a Bill of Supply and does not charge GST separately; CGST and SGST are therefore not listed.'
                : 'CGST and SGST are omitted because this store document is a Receipt, not a GST Tax Invoice. A Tax Invoice requires regular GST registration, a valid GSTIN, complete seller and customer address/state details, and HSN/GST rates for every item. Correcting details does not rewrite documents already issued.');

        return '<table class="top"><tr><td><h1>' . self::escape($title) . '</h1>'
                . '<strong>' . self::escape((string)$invoice['seller_name']) . '</strong></td>'
                . '<td class="right"><strong>Invoice No.</strong> ' . self::escape((string)$invoice['invoice_number'])
                . '<br><strong>Date</strong> ' . self::escape($date)
                . '<br><strong>Order</strong> ' . self::escape((string)$invoice['order_reference'])
                . '</td></tr></table>
            <table class="meta"><tr><td><strong>Seller</strong>' . $sellerBlock
                . '</td><td><strong>Customer</strong>' . $buyerBlock . '</td></tr></table>
            <table class="' . $tableClass . '"><thead><tr><th>Product</th><th>HSN</th><th>Qty</th>'
                . $lineHeadings . '</tr></thead><tbody>' . $rows . '</tbody></table>
            <div class="totals">' . $totals . '</div>
            <p class="note">' . self::escape($note) . '</p>';
    }

    private static function money(string $currency, float $amount): string
    {
        return self::escape($currency) . ' ' . number_format($amount, 2);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
