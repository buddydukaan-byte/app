<?php

ob_start();

function cartPreviewRespond(int $status, array $response): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
    }
    http_response_code($status);
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        if (in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
            error_log('Cart optimization preview PHP deprecation: ' . $message);
            return true;
        }
        if (!in_array(
            $severity,
            [E_WARNING, E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_RECOVERABLE_ERROR],
            true
        )) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);
register_shutdown_function(static function (): void {
    $error = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if ($error === null || !in_array($error['type'], $fatalTypes, true)) {
        return;
    }

    error_log(
        'Cart optimization preview fatal error at '
        . ($error['file'] ?? 'unknown file') . ':' . ($error['line'] ?? 'unknown line')
        . ': ' . $error['message']
    );
    if (ob_get_level() > 0) {
        ob_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'The delivery plan could not be calculated because of a server error. Check the Render application logs.',
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
});

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function cartPreviewValidCoordinate($value, float $minimum, float $maximum): bool
{
    if (!is_numeric($value)) {
        return false;
    }
    $coordinate = (float)$value;
    return is_finite($coordinate) && $coordinate >= $minimum && $coordinate <= $maximum;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    cartPreviewRespond(405, ['success' => false, 'message' => 'Use POST to refresh the delivery plan.']);
}

$customerId = filter_var($_SESSION['customer_id'] ?? null, FILTER_VALIDATE_INT);
if ($customerId === false || $customerId < 1) {
    cartPreviewRespond(401, ['success' => false, 'message' => 'Sign in again to optimize your cart.']);
}

try {
    $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    cartPreviewRespond(400, ['success' => false, 'message' => 'The cart refresh request is invalid.']);
}
if (!is_array($input)) {
    cartPreviewRespond(400, ['success' => false, 'message' => 'The cart refresh request is invalid.']);
}

try {
    require_once __DIR__ . '/../src/Database.php';
    require_once __DIR__ . '/../src/OrderOptimization.php';
    require_once __DIR__ . '/../src/StoreSelectionCriteria.php';
    require_once __DIR__ . '/../src/CartOrderQuote.php';
} catch (Throwable $exception) {
    error_log(
        'Cart optimization preview bootstrap failed at '
        . $exception->getFile() . ':' . $exception->getLine()
        . ': ' . $exception->getMessage()
    );
    cartPreviewRespond(503, [
        'success' => false,
        'message' => 'The delivery planner could not start. Check the Render application logs.',
    ]);
}

$sessionCsrf = $_SESSION['cust_order_csrf'] ?? null;
$requestCsrf = $input['csrf_token'] ?? null;
if (!is_string($sessionCsrf) || !is_string($requestCsrf)
    || !hash_equals($sessionCsrf, $requestCsrf)) {
    cartPreviewRespond(403, ['success' => false, 'message' => 'This cart session expired. Reload the page and try again.']);
}

$addressId = filter_var($input['address_id'] ?? null, FILTER_VALIDATE_INT);
if ($addressId === false || $addressId < 1) {
    cartPreviewRespond(422, ['success' => false, 'message' => 'Choose a saved address to calculate the route.']);
}

try {
    $pdo = Database::getConnection();
    $addressStatement = $pdo->prepare(
        'SELECT recipient_name, phone, address_line1, address_line2, landmark,
                city, state, pincode, country, latitude, longitude
         FROM cust_address
         WHERE id = ? AND customer_id = ?'
    );
    $addressStatement->execute([$addressId, $customerId]);
    $address = $addressStatement->fetch(PDO::FETCH_ASSOC);
    if (!$address
        || !cartPreviewValidCoordinate($address['latitude'] ?? null, -90, 90)
        || !cartPreviewValidCoordinate($address['longitude'] ?? null, -180, 180)) {
        cartPreviewRespond(422, ['success' => false, 'message' => 'Choose an address with a saved map location.']);
    }

    StoreSelectionCriteria::ensureCartSelectionColumn($pdo);
    $cartStatement = $pdo->prepare(
        'SELECT ci.id, ci.product_id, ci.shop_id, ci.selected_offer_product_id,
                ci.quantity,
                ci.customer_selected_shop_id, p.name, p.product_type, p.unit
         FROM cart_items ci
         LEFT JOIN products p ON p.id = ci.product_id AND p.shop_id = ci.shop_id
         WHERE ci.customer_id = ?
         ORDER BY ci.id'
    );
    $cartStatement->execute([$customerId]);
    $cartRows = $cartStatement->fetchAll(PDO::FETCH_ASSOC);
    if ($cartRows === []) {
        cartPreviewRespond(422, ['success' => false, 'message' => 'Your cart is empty.']);
    }

    $requestedItems = [];
    foreach ($cartRows as $cartRow) {
        if ($cartRow['name'] === null) {
            cartPreviewRespond(409, ['success' => false, 'message' => 'A cart product is no longer available. Remove it and refresh the cart.']);
        }
        $requestedItems[] = [
            'product_id' => (int)$cartRow['product_id'],
            'quantity' => (int)$cartRow['quantity'],
            'preferred_shop_id' => $cartRow['customer_selected_shop_id'] === null
                ? null
                : (int)$cartRow['customer_selected_shop_id'],
        ];
    }

    $optimizationSettings = OrderOptimization::settings($pdo);
    $selection = StoreSelectionCriteria::get($pdo);
    $simulation = OrderOptimization::simulate(
        $pdo,
        $requestedItems,
        (float)$address['latitude'],
        (float)$address['longitude']
    );

    $offersByIndex = [];
    foreach ($simulation['offers'] as $offer) {
        $index = (int)$offer['requested_item_index'];
        if (!isset($cartRows[$index]) || isset($offersByIndex[$index])) {
            throw new RuntimeException('The optimizer returned an invalid cart offer mapping.');
        }
        $cartRow = $cartRows[$index];
        $offer['cart_row_id'] = (int)$cartRow['id'];
        $offer['cart_product_id'] = (int)$cartRow['product_id'];
        $offer['cart_product_name'] = (string)$cartRow['name'];
        $offer['customer_selected'] = $cartRow['customer_selected_shop_id'] !== null
            && (int)$cartRow['customer_selected_shop_id'] === (int)$offer['shop_id'];
        $offersByIndex[$index] = $offer;
    }
    if (count($offersByIndex) !== count($cartRows)) {
        throw new RuntimeException('The optimizer did not return an offer for every cart item.');
    }
    ksort($offersByIndex);
    $offers = array_values($offersByIndex);

    $shopsById = [];
    foreach ($offers as $offer) {
        $shopId = (int)$offer['shop_id'];
        if (!isset($shopsById[$shopId])) {
            $feeDetails = $simulation['shop_delivery_fee_breakdown'][$shopId] ?? null;
            if (!is_array($feeDetails)) {
                throw new RuntimeException('The optimizer omitted a selected store delivery fee.');
            }
            $shopsById[$shopId] = [
                'shop_id' => $shopId,
                'shop_name' => (string)$offer['shop_name'],
                'latitude' => (float)$offer['latitude'],
                'longitude' => (float)$offer['longitude'],
                'shop_subtotal' => (float)$feeDetails['shop_subtotal'],
                'delivery_fee' => (float)$feeDetails['delivery_fee'],
                'free_delivery_above' => (float)$feeDetails['free_delivery_above'],
                'fee_charged' => (float)$feeDetails['fee_charged'],
                'customer_selected' => false,
                'items' => [],
            ];
        }
        $shopsById[$shopId]['customer_selected'] =
            $shopsById[$shopId]['customer_selected'] || $offer['customer_selected'];
        $shopsById[$shopId]['items'][] = [
            'product_id' => (int)$offer['cart_product_id'],
            'name' => (string)$offer['cart_product_name'],
            'product_type' => (string)($offer['product_type'] ?? ''),
            'unit' => (string)$offer['unit'],
            'quantity' => (int)$offer['quantity'],
            'unit_price' => (float)$offer['price'],
            'line_total' => (float)$offer['line_total'],
            'customer_selected' => $offer['customer_selected'],
        ];
    }

    $shopsInRouteOrder = [];
    foreach ($simulation['optimized_shop_order'] as $pickupOrder => $shopId) {
        if (!isset($shopsById[$shopId])) {
            throw new RuntimeException('The optimized route references an unknown pickup store.');
        }
        $shop = $shopsById[$shopId];
        $shop['pickup_order'] = $pickupOrder + 1;
        $shopsInRouteOrder[] = $shop;
    }

    $deliveryFee = (float)$simulation['customer_delivery_fee'];
    $handlingFee = (float)$simulation['handling_fee'];
    $platformFee = (float)$selection['settings']['platform_fee'];
    $storeSurcharge = (float)$simulation['customer_selected_store_surcharge'];
    $storeDeliveryFees = (float)$simulation['store_delivery_fees'];
    $subtotal = (float)$simulation['product_cost'];
    $total = round(
        $subtotal + $storeDeliveryFees + $deliveryFee + $handlingFee + $platformFee + $storeSurcharge,
        2
    );
    $fingerprint = CartOrderQuote::cartFingerprint($cartRows);
    $settingsFingerprint = CartOrderQuote::settingsFingerprint(
        $optimizationSettings,
        $selection['settings'],
        $selection['criteria_weights']
    );
    $quoteId = bin2hex(random_bytes(16));
    $quote = [
        'quote_id' => $quoteId,
        'customer_id' => (int)$customerId,
        'address_id' => (int)$addressId,
        'address_fingerprint' => hash(
            'sha256',
            json_encode($address, JSON_THROW_ON_ERROR)
        ),
        'cart_fingerprint' => $fingerprint,
        'settings_fingerprint' => $settingsFingerprint,
        'created_at' => time(),
        'expires_at' => time() + 600,
        'subtotal' => round($subtotal, 2),
        'store_delivery_fees' => round($storeDeliveryFees, 2),
        'shop_delivery_fee_breakdown' => $simulation['shop_delivery_fee_breakdown'],
        'delivery_fee' => round($deliveryFee, 2),
        'handling_fee' => round($handlingFee, 2),
        'platform_fee' => round($platformFee, 2),
        'selected_store_surcharge' => round($storeSurcharge, 2),
        'total' => $total,
        'driver_payout' => (float)$simulation['driver_payout'],
        'shopkeeper_delivery_contribution' => (float)$simulation['shopkeeper_delivery_contribution'],
        'platform_delivery_contribution' => (float)$simulation['platform_delivery_contribution'],
        'route_distance_km' => (float)$simulation['route_distance_km'],
        'route_source' => (string)$simulation['route_source'],
        'route_warning' => $simulation['route_warning'] ?? null,
        'route_polyline' => $simulation['route_polyline'],
        'route_points' => $simulation['route_points'],
        'optimized_shop_order' => array_map('intval', $simulation['optimized_shop_order']),
        'optimized_shop_sequence' => $simulation['optimized_shop_sequence'],
        'offers' => $offers,
        'shops' => $shopsInRouteOrder,
        'shop_gross_profits' => $simulation['shop_gross_profits'],
        'delivery_allocation' => $simulation['delivery_allocation'],
    ];

    $_SESSION['cart_optimization_quote'] = $quote;
    cartPreviewRespond(200, [
        'success' => true,
        'quote_id' => $quoteId,
        'expires_at' => $quote['expires_at'],
        'subtotal' => $quote['subtotal'],
        'store_delivery_fees' => $quote['store_delivery_fees'],
        'delivery_fee' => $quote['delivery_fee'],
        'handling_fee' => $quote['handling_fee'],
        'platform_fee' => $quote['platform_fee'],
        'selected_store_surcharge' => $quote['selected_store_surcharge'],
        'total' => $quote['total'],
        'driver_payout' => $quote['driver_payout'],
        'route_distance_km' => $quote['route_distance_km'],
        'route_source' => $quote['route_source'],
        'route_warning' => $quote['route_warning'],
        'route_polyline' => $quote['route_polyline'],
        'route_points' => $quote['route_points'],
        'offers' => $quote['offers'],
        'shops' => $quote['shops'],
        'delivery_allocation' => $quote['delivery_allocation'],
    ]);
} catch (InvalidArgumentException $exception) {
    cartPreviewRespond(422, ['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log(
        'Cart optimization preview failed at '
        . $exception->getFile() . ':' . $exception->getLine()
        . ': ' . $exception->getMessage()
    );
    $message = 'The delivery plan could not be calculated right now. Please try again.';
    $exceptionMessage = $exception->getMessage();
    $sqlState = $exception instanceof PDOException ? (string)$exception->getCode() : '';
    if (str_starts_with($exceptionMessage, 'An optimization setting is missing:')
        || str_starts_with($exceptionMessage, 'A required store selection setting is missing:')
        || in_array($sqlState, ['42P01', '42703'], true)) {
        $message = 'The Render database is missing order-optimization schema or settings. Apply the database migrations in README.md through delivery_optimization.sql, then retry.';
    }
    cartPreviewRespond(503, [
        'success' => false,
        'message' => $message,
    ]);
}
