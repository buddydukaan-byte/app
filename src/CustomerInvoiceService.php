<?php

require_once __DIR__ . '/CustomerInvoiceSchema.php';

final class CustomerInvoiceService
{
    public static function isInterstate(
        string $sellerGstin,
        string $sellerState,
        string $buyerState
    ): ?bool {
        $sellerGstin = strtoupper(trim($sellerGstin));
        if (preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $sellerGstin) !== 1) {
            return null;
        }

        $sellerStateCode = self::indianStateCode($sellerState);
        $buyerStateCode = self::indianStateCode($buyerState);
        if ($sellerStateCode === null || $buyerStateCode === null
            || $sellerStateCode !== substr($sellerGstin, 0, 2)) {
            return null;
        }

        return $sellerStateCode !== $buyerStateCode;
    }

    public static function calculateLineAmounts(
        array $item,
        bool $isTaxInvoice,
        bool $isInterstate
    ): array {
        $gross = round(
            ((float)$item['unit_price'] + (float)$item['packaging_charge']) * (int)$item['quantity'],
            2
        );
        if (!is_finite($gross) || $gross < 0) {
            throw new InvalidArgumentException('An invoice line has an invalid inclusive price.');
        }
        if (!$isTaxInvoice) {
            return ['gross' => $gross, 'taxable' => $gross, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0];
        }

        $rate = filter_var($item['gst_rate'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($rate === false || $rate < 0 || $rate > 100) {
            throw new InvalidArgumentException('A tax invoice line has an invalid GST rate.');
        }
        $tax = round($gross * $rate / (100 + $rate), 2);
        $taxable = round($gross - $tax, 2);
        if ($isInterstate) {
            return ['gross' => $gross, 'taxable' => $taxable, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => $tax];
        }

        $cgst = round($tax / 2, 2);
        return [
            'gross' => $gross,
            'taxable' => $taxable,
            'cgst' => $cgst,
            'sgst' => round($tax - $cgst, 2),
            'igst' => 0.0,
        ];
    }

    public static function issueForDeliveredOrder(PDO $pdo, int $orderId): void
    {
        if ($orderId < 1) {
            throw new InvalidArgumentException('A valid order is required to issue store documents.');
        }

        CustomerInvoiceSchema::ensureSchema($pdo);
        $pdo->beginTransaction();
        try {
            $orderStatement = $pdo->prepare(
                'SELECT orders.id, orders.status AS order_status, orders.updated_at,
                        orders.delivery_address, orders.delivery_state,
                        orders.delivery_recipient_name, orders.delivery_phone,
                        tracking.status AS tracking_status, tracking.delivered_at
                 FROM customer_orders AS orders
                 LEFT JOIN delivery_tracking_sessions AS tracking
                   ON tracking.order_reference = orders.order_reference
                 WHERE orders.id = ?
                 FOR UPDATE OF orders'
            );
            $orderStatement->execute([$orderId]);
            $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
            $orderStatement->closeCursor();
            if (!$order
                || ($order['tracking_status'] !== 'delivered' && $order['order_status'] !== 'delivered')) {
                $pdo->commit();
                return;
            }

            $deliveredAt = new DateTimeImmutable(
                (string)($order['delivered_at'] ?: $order['updated_at'] ?: 'now'),
                new DateTimeZone('UTC')
            );
            $indiaDate = $deliveredAt->setTimezone(new DateTimeZone('Asia/Kolkata'));
            $financialYear = self::financialYear($indiaDate);
            $shopsStatement = $pdo->prepare(
                "SELECT DISTINCT shop.id, shop.name, shop.address, shop.city, shop.state,
                        shop.pincode, shop.gst_number, shop.gst_registration_type
                 FROM customer_order_items AS item
                 JOIN shops AS shop ON shop.id = item.shop_id
                 WHERE item.order_id = ?
                 ORDER BY shop.id"
            );
            $shopsStatement->execute([$orderId]);
            $shops = $shopsStatement->fetchAll(PDO::FETCH_ASSOC);
            $shopsStatement->closeCursor();

            $itemsStatement = $pdo->prepare(
                'SELECT hsn_code, gst_rate
                 FROM customer_order_items
                 WHERE order_id = ? AND shop_id = ?'
            );
            $existingStatement = $pdo->prepare(
                'SELECT id FROM customer_store_invoices WHERE order_id = ? AND shop_id = ?'
            );
            $sequenceStatement = $pdo->prepare(
                'INSERT INTO customer_store_invoice_sequences (seller_key, financial_year, next_number)
                 VALUES (?, ?, 2)
                 ON CONFLICT (seller_key, financial_year)
                 DO UPDATE SET next_number = customer_store_invoice_sequences.next_number + 1
                 RETURNING next_number - 1'
            );
            $insertStatement = $pdo->prepare(
                'INSERT INTO customer_store_invoices
                    (order_id, shop_id, seller_key, invoice_number, financial_year,
                     invoice_date, document_type, seller_name, seller_address, seller_city,
                     seller_state, seller_pincode, seller_gst_number, buyer_name, buyer_phone,
                     buyer_address, buyer_state)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (order_id, shop_id) DO NOTHING'
            );

            foreach ($shops as $shop) {
                $shopId = (int)$shop['id'];
                $existingStatement->execute([$orderId, $shopId]);
                $invoiceExists = $existingStatement->fetchColumn() !== false;
                $existingStatement->closeCursor();
                if ($invoiceExists) {
                    continue;
                }

                $documentType = self::documentType(
                    $itemsStatement,
                    $orderId,
                    $shopId,
                    $shop,
                    (string)($order['delivery_state'] ?? ''),
                    (string)($order['delivery_address'] ?? '')
                );
                $sellerKey = 'shop:' . $shopId;
                $sequenceStatement->execute([$sellerKey, $financialYear]);
                $invoiceNumber = 'BDK/' . $financialYear . '/'
                    . str_pad((string)$sequenceStatement->fetchColumn(), 5, '0', STR_PAD_LEFT);
                $sequenceStatement->closeCursor();
                $insertStatement->execute([
                    $orderId,
                    $shopId,
                    $sellerKey,
                    $invoiceNumber,
                    $financialYear,
                    $indiaDate->format('Y-m-d H:i:sP'),
                    $documentType,
                    (string)$shop['name'],
                    (string)($shop['address'] ?? ''),
                    (string)($shop['city'] ?? ''),
                    (string)($shop['state'] ?? ''),
                    (string)($shop['pincode'] ?? ''),
                    $shop['gst_number'] !== null ? (string)$shop['gst_number'] : null,
                    (string)($order['delivery_recipient_name'] ?? ''),
                    (string)($order['delivery_phone'] ?? ''),
                    (string)($order['delivery_address'] ?? ''),
                    (string)($order['delivery_state'] ?? ''),
                ]);
                $insertStatement->closeCursor();
            }

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function documentType(
        PDOStatement $itemsStatement,
        int $orderId,
        int $shopId,
        array $shop,
        string $buyerState,
        string $buyerAddress
    ): string {
        $registrationType = (string)($shop['gst_registration_type'] ?? 'unconfirmed');
        $gstNumber = strtoupper((string)($shop['gst_number'] ?? ''));
        $hasValidGstin = preg_match(
            '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/',
            $gstNumber
        ) === 1;
        $hasSellerAddress = trim((string)($shop['address'] ?? '')) !== ''
            && trim((string)($shop['city'] ?? '')) !== ''
            && trim((string)($shop['state'] ?? '')) !== ''
            && trim((string)($shop['pincode'] ?? '')) !== '';
        if ($registrationType === 'composition') {
            return $hasValidGstin && $hasSellerAddress ? 'bill_of_supply' : 'receipt';
        }
        if ($registrationType !== 'regular'
            || !$hasSellerAddress
            || !$hasValidGstin
            || trim($buyerState) === ''
            || trim($buyerAddress) === ''
            || self::isInterstate($gstNumber, (string)$shop['state'], $buyerState) === null) {
            return 'receipt';
        }

        $itemsStatement->execute([$orderId, $shopId]);
        $items = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);
        $itemsStatement->closeCursor();
        foreach ($items as $item) {
            if (!preg_match('/^[0-9]{4}([0-9]{2}){0,2}$/', (string)($item['hsn_code'] ?? ''))
                || $item['gst_rate'] === null
                || !is_numeric($item['gst_rate'])) {
                return 'receipt';
            }
        }

        return $items === [] ? 'receipt' : 'tax_invoice';
    }

    private static function financialYear(DateTimeImmutable $date): string
    {
        $year = (int)$date->format('Y');
        $month = (int)$date->format('n');
        $startYear = $month >= 4 ? $year : $year - 1;

        return sprintf('%d-%02d', $startYear, ($startYear + 1) % 100);
    }

    private static function indianStateCode(string $state): ?string
    {
        $normalized = strtolower(preg_replace('/[^a-z]/i', '', trim($state)) ?? '');
        $stateCodes = [
            'jammuandkashmir' => '01', 'jk' => '01',
            'himachalpradesh' => '02', 'hp' => '02',
            'punjab' => '03', 'pb' => '03',
            'chandigarh' => '04', 'ch' => '04',
            'uttarakhand' => '05', 'uk' => '05',
            'haryana' => '06', 'hr' => '06',
            'delhi' => '07', 'dl' => '07',
            'rajasthan' => '08', 'rj' => '08',
            'uttarpradesh' => '09', 'up' => '09',
            'bihar' => '10', 'br' => '10',
            'sikkim' => '11', 'sk' => '11',
            'arunachalpradesh' => '12', 'ar' => '12',
            'nagaland' => '13', 'nl' => '13',
            'manipur' => '14', 'mn' => '14',
            'mizoram' => '15', 'mz' => '15',
            'tripura' => '16', 'tr' => '16',
            'meghalaya' => '17', 'ml' => '17',
            'assam' => '18', 'as' => '18',
            'westbengal' => '19', 'wb' => '19',
            'jharkhand' => '20', 'jh' => '20',
            'odisha' => '21', 'orissa' => '21', 'or' => '21',
            'chhattisgarh' => '22', 'cg' => '22',
            'madhyapradesh' => '23', 'mp' => '23',
            'gujarat' => '24', 'gj' => '24',
            'damananddiu' => '25', 'dd' => '25',
            'dadranagarhaveli' => '26', 'dadranagarhavelianddamananddiu' => '26', 'dn' => '26',
            'maharashtra' => '27', 'mh' => '27',
            'karnataka' => '29', 'ka' => '29',
            'goa' => '30', 'ga' => '30',
            'lakshadweep' => '31', 'ld' => '31',
            'kerala' => '32', 'kl' => '32',
            'tamilnadu' => '33', 'tn' => '33',
            'puducherry' => '34', 'pondicherry' => '34', 'py' => '34',
            'andamanandnicobarislands' => '35', 'an' => '35',
            'telangana' => '36', 'ts' => '36',
            'andhrapradesh' => '37', 'ap' => '37',
            'ladakh' => '38', 'la' => '38',
        ];

        return $stateCodes[$normalized] ?? null;
    }
}
