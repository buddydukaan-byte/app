<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);
$placeOrderOutputBufferLevel = ob_get_level();
ob_start();

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function placeOrderRespond(int $status, array $response): void
{
    global $placeOrderOutputBufferLevel;
    while (ob_get_level() > $placeOrderOutputBufferLevel) {
        ob_end_clean();
    }
    http_response_code($status);
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function placeOrderIsLocalRequest(): bool
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $remoteAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $localHosts = ['localhost', 'localhost:8000', '127.0.0.1', '127.0.0.1:8000', '[::1]', '[::1]:8000'];

    return in_array($host, $localHosts, true)
        && in_array($remoteAddress, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    placeOrderRespond(405, ['success' => false, 'message' => 'Use POST to place an order.']);
}

$customerId = filter_var($_SESSION['customer_id'] ?? null, FILTER_VALIDATE_INT);
if ($customerId === false || $customerId < 1) {
    placeOrderRespond(401, ['success' => false, 'message' => 'Sign in again before placing your order.']);
}

$request = json_decode(file_get_contents('php://input'), true);
if (!is_array($request)) {
    placeOrderRespond(400, ['success' => false, 'message' => 'The order request could not be read. Reload the cart and try again.']);
}

$sessionToken = $_SESSION['cust_order_csrf'] ?? null;
$postedToken = $request['csrf_token'] ?? null;
if (!is_string($sessionToken) || !is_string($postedToken) || !hash_equals($sessionToken, $postedToken)) {
    placeOrderRespond(403, ['success' => false, 'message' => 'This request expired. Reload the cart and try again.']);
}

$addressId = filter_var($request['address_id'] ?? null, FILTER_VALIDATE_INT);
$checkoutToken = $request['checkout_token'] ?? null;
if ($addressId === false || $addressId < 1
    || !is_string($checkoutToken) || !preg_match('/^[a-f0-9]{64}$/', $checkoutToken)) {
    placeOrderRespond(400, ['success' => false, 'message' => 'Choose a saved address and try again.']);
}
$deliveryQuote = $_SESSION['cart_optimization_quote'] ?? null;
$quoteId = $request['quote_id'] ?? null;
if (!is_array($deliveryQuote)
    || !is_string($quoteId)
    || !isset($deliveryQuote['quote_id'])
    || !hash_equals((string)$deliveryQuote['quote_id'], $quoteId)) {
    placeOrderRespond(422, ['success' => false, 'message' => 'Refresh your delivery plan before placing the order.']);
}
if ((float)($deliveryQuote['selected_store_surcharge'] ?? 0) > 0
    && ($request['surcharge_accepted'] ?? false) !== true) {
    placeOrderRespond(422, ['success' => false, 'message' => 'Confirm the selected-store distance surcharge before placing the order.']);
}

try {
    require_once __DIR__ . '/../src/CustomerOrderService.php';
    $orderReference = (new CustomerOrderService())->placeFromCart(
        (int)$customerId,
        (int)$addressId,
        $checkoutToken,
        $deliveryQuote
    );
    placeOrderRespond(200, [
        'success' => true,
        'order_reference' => $orderReference,
    ]);
} catch (InvalidArgumentException $exception) {
    placeOrderRespond(422, ['success' => false, 'message' => $exception->getMessage()]);
} catch (DomainException $exception) {
    placeOrderRespond(409, ['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Customer order could not be placed: ' . $exception->getMessage());
    $response = [
        'success' => false,
        'message' => 'Your order could not be placed right now. Please try again later.',
    ];
    if (str_contains($exception->getMessage(), 'Composer detected issues in your platform')) {
        $response['message'] = 'The order service needs PHP 8.2 or newer. Update the Render service runtime and redeploy.';
    }
    if (placeOrderIsLocalRequest()) {
        $response['diagnostic'] = get_class($exception) . ': ' . $exception->getMessage();
    }
    placeOrderRespond(503, $response);
}
