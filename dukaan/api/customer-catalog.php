<?php

header('Content-Type: application/json; charset=utf-8');

// Load environment variables explicitly
require_once __DIR__ . '/../../vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../../');
$dotenv->safeLoad();

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function isPrivateGeocoderUrl(string $url): bool
{
    $parts = parse_url($url);
    if (
        !is_array($parts)
        || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
    ) {
        return false;
    }

    $host = trim((string)$parts['host'], '[]');
    if (strtolower($host) === 'localhost') {
        return true;
    }

    $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);
    if (!is_array($addresses) || $addresses === []) {
        return false;
    }

    foreach ($addresses as $address) {
        if (!filter_var($address, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (strpos($address, '127.') === 0 || $address === '::1') {
            continue;
        }
        if (
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) !== false
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false
        ) {
            return false;
        }
    }

    return true;
}

function geocoderEndpointUrl(string $baseUrl, string $endpoint): string
{
    $parts = parse_url($baseUrl);
    $host = (string)$parts['host'];
    if (strpos($host, ':') !== false && strpos($host, '[') !== 0) {
        $host = '[' . $host . ']';
    }

    $path = rtrim((string)($parts['path'] ?? ''), '/');
    if (preg_match('~/(search|reverse)$~', $path)) {
        $path = preg_replace('~/(search|reverse)$~', '/' . $endpoint, $path);
    } else {
        $path .= '/' . $endpoint;
    }

    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    return $parts['scheme'] . '://' . $host . $port . $path;
}

function requestPrivateJson(string $requestUrl): ?array
{
    $curl = curl_init($requestUrl);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'BuddyDukaan location search'
    ]);
    $responseBody = curl_exec($curl);
    $responseStatus = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlFailed = $responseBody === false;
    curl_close($curl);
    if ($curlFailed || $responseStatus < 200 || $responseStatus >= 300 || !is_string($responseBody)) {
        error_log('Customer geocoder request failed.');
        return null;
    }

    try {
        $results = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        error_log('Customer geocoder returned invalid JSON.');
        return null;
    }
    if (!is_array($results)) {
        error_log('Customer geocoder returned an unexpected response.');
        return null;
    }

    return $results;
}

function requestPrivateGeocoder(string $baseUrl, string $endpoint, array $parameters): ?array
{
    $requestUrl = geocoderEndpointUrl($baseUrl, $endpoint) . '?' . http_build_query(
        $parameters + ['format' => 'jsonv2']
    );
    return requestPrivateJson($requestUrl);
}

function requestGoogleGeocoder(string $apiKey, string $endpoint, array $parameters): ?array
{
    $baseUrl = 'https://maps.googleapis.com/maps/api/geocode/json';
    if ($endpoint === 'reverse') {
        $googleParameters = [
            'latlng' => $parameters['lat'] . ',' . $parameters['lon'],
            'key' => $apiKey
        ];
    } else {
        $googleParameters = [
            'address' => $parameters['q'],
            'region' => 'in',
            'key' => $apiKey
        ];
    }
    $requestUrl = $baseUrl . '?' . http_build_query($googleParameters);
    return requestPrivateJson($requestUrl);
}

function googleAddressComponent(array $components, array $types): string
{
    foreach ($components as $component) {
        if (!is_array($component) || !is_array($component['types'] ?? null)) {
            continue;
        }
        if (array_intersect($types, $component['types']) !== []) {
            return (string)($component['long_name'] ?? '');
        }
    }

    return '';
}

require_once __DIR__ . '/../../src/Auth.php';
require_once __DIR__ . '/../../src/StoreUrl.php';
require_once __DIR__ . '/../../src/ShopAvailability.php';
require_once __DIR__ . '/../../src/CustomerAuth.php';
require_once __DIR__ . '/../../src/StoreSelectionCriteria.php';
require_once __DIR__ . '/../../src/CustomerCatalogSettings.php';

try {
    $auth = new Auth();
    $customerAuth = new CustomerAuth();
    $pdo = $auth->getDbConnection();

    // Check authentication status
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'check_auth') {
        session_start();
        $customerId = $_SESSION['customer_id'] ?? null;
        if ($customerId) {
            $customer = $customerAuth->getCustomerById($customerId);
            if ($customer) {
                respond(200, ['success' => true, 'authenticated' => true, 'customer' => $customer]);
            }
        }
        respond(200, ['success' => true, 'authenticated' => false]);
    }

    // Get cart count
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'cart_count') {
        session_start();
        $customerId = $_SESSION['customer_id'] ?? null;
        if (!$customerId) {
            respond(200, ['success' => true, 'count' => 0, 'items' => []]);
        }
        $statement = $pdo->prepare('SELECT product_id, quantity FROM cart_items WHERE customer_id = ?');
        $statement->execute([$customerId]);
        $items = $statement->fetchAll();
        $count = array_sum(array_map(static function (array $item): int {
            return (int)$item['quantity'];
        }, $items));
        respond(200, ['success' => true, 'count' => $count, 'items' => $items]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'add_order_to_cart') {
        session_start();
        $customerId = filter_var($_SESSION['customer_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$customerId || $customerId < 1) {
            respond(401, ['success' => false, 'message' => 'Please sign in to reorder this purchase.']);
        }

        try {
            $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            respond(400, ['success' => false, 'message' => 'Invalid request.']);
        }
        if (!is_array($input)) {
            respond(400, ['success' => false, 'message' => 'Invalid request.']);
        }

        $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT);
        $sessionToken = $_SESSION['customer_order_history_csrf'] ?? null;
        $requestToken = $input['csrf_token'] ?? null;
        if (!$orderId || $orderId < 1) {
            respond(422, ['success' => false, 'message' => 'Invalid order.']);
        }
        if (!is_string($sessionToken) || !is_string($requestToken)
            || !hash_equals($sessionToken, $requestToken)) {
            respond(403, ['success' => false, 'message' => 'This request expired. Reload order history and try again.']);
        }
        session_write_close();

        $orderStatement = $pdo->prepare(
            'SELECT id FROM customer_orders WHERE id = ? AND customer_id = ? LIMIT 1'
        );
        $orderStatement->execute([$orderId, $customerId]);
        if ($orderStatement->fetchColumn() === false) {
            respond(404, ['success' => false, 'message' => 'Order not found.']);
        }

        $orderItemsStatement = $pdo->prepare(
            'SELECT product_id, shop_id, product_name, quantity
             FROM customer_order_items
             WHERE order_id = ?
             ORDER BY id'
        );
        $orderItemsStatement->execute([$orderId]);
        $orderItems = $orderItemsStatement->fetchAll(PDO::FETCH_ASSOC);
        if ($orderItems === []) {
            respond(422, ['success' => false, 'message' => 'This order has no products to add.']);
        }

        $availableProductStatement = $pdo->prepare(
            'SELECT p.id, p.shop_id, p.stock_quantity,
                    s.is_active, s.is_online,
                    ' . ShopAvailability::presenceSql('s') . ' AS inbox_present
             FROM products p
             JOIN shops s ON s.id = p.shop_id
             WHERE p.id = ? AND p.shop_id = ? AND p.is_active = TRUE
             LIMIT 1'
        );
        $addItemStatement = $pdo->prepare(
            'INSERT INTO cart_items (customer_id, product_id, shop_id, quantity)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (customer_id, product_id) DO UPDATE SET
                 quantity = cart_items.quantity + EXCLUDED.quantity,
                 updated_at = NOW()
             WHERE cart_items.quantity + EXCLUDED.quantity <= (
                 SELECT stock_quantity
                 FROM products
                 WHERE id = EXCLUDED.product_id AND is_active = TRUE
             )
             RETURNING quantity'
        );
        $addedProducts = 0;
        $unavailableProducts = [];

        try {
            $pdo->beginTransaction();
            foreach ($orderItems as $item) {
                $productId = (int)$item['product_id'];
                $shopId = (int)$item['shop_id'];
                $quantity = (int)$item['quantity'];
                $productName = (string)$item['product_name'];

                $availableProductStatement->execute([$productId, $shopId]);
                $product = $availableProductStatement->fetch(PDO::FETCH_ASSOC);
                $availableProductStatement->closeCursor();
                if (!$product || !ShopAvailability::isAvailable($product)) {
                    $unavailableProducts[] = [
                        'name' => $productName,
                        'reason' => 'The original store or product is no longer available.',
                    ];
                    continue;
                }
                if ((int)$product['stock_quantity'] < $quantity) {
                    $unavailableProducts[] = [
                        'name' => $productName,
                        'reason' => 'There is not enough stock for the original quantity.',
                    ];
                    continue;
                }

                $addItemStatement->execute([$customerId, $productId, $shopId, $quantity]);
                $addedQuantity = $addItemStatement->fetchColumn();
                $addItemStatement->closeCursor();
                if ($addedQuantity === false) {
                    $unavailableProducts[] = [
                        'name' => $productName,
                        'reason' => 'Adding this quantity would exceed the available stock in your cart.',
                    ];
                    continue;
                }
                $addedProducts++;
            }

            $countStatement = $pdo->prepare(
                'SELECT COALESCE(SUM(quantity), 0) FROM cart_items WHERE customer_id = ?'
            );
            $countStatement->execute([$customerId]);
            $cartCount = (int)$countStatement->fetchColumn();
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Customer order could not be added to cart: ' . $exception->getMessage());
            respond(500, ['success' => false, 'message' => 'Could not add this order to your cart. Please try again.']);
        }

        respond($addedProducts > 0 ? 200 : 409, [
            'success' => $addedProducts > 0,
            'message' => $addedProducts > 0
                ? 'Added ' . $addedProducts . ' product' . ($addedProducts === 1 ? '' : 's') . ' to your cart.'
                : 'No products from this order could be added.',
            'added_products' => $addedProducts,
            'unavailable_products' => $unavailableProducts,
            'cart_count' => $cartCount,
        ]);
    }

        // Add to cart
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'add_to_cart') {
            session_start();
            $customerId = $_SESSION['customer_id'] ?? null;
            if (!$customerId) {
                respond(401, ['success' => false, 'message' => 'Please sign in to add items to cart']);
            }

            try {
                $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }

            $productId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($input['quantity'] ?? 1, FILTER_VALIDATE_INT);

            if (!$productId || $quantity === false || $quantity < 1) {
                respond(422, ['success' => false, 'message' => 'Invalid product or quantity']);
            }

            // Verify product exists and is active
            $stmt = $pdo->prepare(
                'SELECT p.id, p.shop_id, p.stock_quantity,
                        s.is_active, s.is_online,
                        ' . ShopAvailability::presenceSql('s') . ' AS inbox_present
                 FROM products p
                 JOIN shops s ON s.id = p.shop_id
                 WHERE p.id = ? AND p.is_active = TRUE'
            );
            $stmt->execute([$productId]);
            $product = $stmt->fetch();

            if (!$product) {
                respond(404, ['success' => false, 'message' => 'Product not found']);
            }

            if (!ShopAvailability::isAvailable($product)) {
                respond(409, ['success' => false, 'message' => 'This store is currently inactive and cannot accept orders.']);
            }

            if ($product['stock_quantity'] < $quantity) {
                respond(422, ['success' => false, 'message' => 'Not enough stock available']);
            }

            // Add or update cart item
            $stmt = $pdo->prepare("
                INSERT INTO cart_items (customer_id, product_id, shop_id, quantity)
                VALUES (?, ?, ?, ?)
                ON CONFLICT (customer_id, product_id) DO UPDATE SET
                    quantity = cart_items.quantity + EXCLUDED.quantity,
                    updated_at = NOW()
                WHERE cart_items.quantity + EXCLUDED.quantity <= (
                    SELECT stock_quantity FROM products WHERE id = EXCLUDED.product_id AND is_active = TRUE
                )
                RETURNING id, quantity
            ");
            $stmt->execute([$customerId, $productId, $product['shop_id'], $quantity]);
            $result = $stmt->fetch();
            if (!$result) {
                respond(422, ['success' => false, 'message' => 'Not enough stock available']);
            }

            // Get updated cart count
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) as count FROM cart_items WHERE customer_id = ?');
            $stmt->execute([$customerId]);
            $countResult = $stmt->fetch();

            respond(200, [
                'success' => true,
                'message' => 'Added to cart',
                'cart_count' => (int)$countResult['count'],
                'quantity' => (int)$result['quantity']
            ]);
        }

        // Persist the selected store offer for a cart line.
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'set_cart_offer') {
            session_start();
            $customerId = $_SESSION['customer_id'] ?? null;
            if (!$customerId) {
                respond(401, ['success' => false, 'message' => 'Please sign in']);
            }

            try {
                $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }
            if (!is_array($input)) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }
            $sessionCsrf = $_SESSION['cust_order_csrf'] ?? null;
            $requestCsrf = $input['csrf_token'] ?? null;
            if (!is_string($sessionCsrf) || !is_string($requestCsrf)
                || !hash_equals($sessionCsrf, $requestCsrf)) {
                respond(403, ['success' => false, 'message' => 'This request expired. Reload the cart and try again.']);
            }

            $cartProductId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);
            $offerProductId = filter_var($input['offer_product_id'] ?? null, FILTER_VALIDATE_INT);
            $customerSelected = filter_var(
                $input['customer_selected'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );
            if (!$cartProductId || !$offerProductId) {
                respond(422, ['success' => false, 'message' => 'Select a valid store offer.']);
            }
            if ($customerSelected === null) {
                respond(422, ['success' => false, 'message' => 'The store preference is invalid.']);
            }

            StoreSelectionCriteria::ensureCartSelectionColumn($pdo);
            $cartStatement = $pdo->prepare(
                'SELECT ci.quantity, p.catalog_product_id,
                        p.variant_attributes::text AS variant_attributes,
                        LOWER(TRIM(COALESCE(p.product_type, \'\'))) AS product_type,
                        LOWER(TRIM(p.unit)) AS unit
                 FROM cart_items ci
                 JOIN products p ON p.id = ci.product_id AND p.shop_id = ci.shop_id
                 WHERE ci.customer_id = ? AND ci.product_id = ?
                 LIMIT 1'
            );
            $cartStatement->execute([$customerId, $cartProductId]);
            $cartItem = $cartStatement->fetch();
            if (!$cartItem) {
                respond(404, ['success' => false, 'message' => 'Cart item not found.']);
            }

            $offerStatement = $pdo->prepare(
                'SELECT p.id, p.shop_id
                 FROM products p
                 JOIN shops s ON s.id = p.shop_id
                 WHERE p.id = ?
                   AND p.catalog_product_id = ?
                   AND LOWER(TRIM(COALESCE(p.product_type, \'\'))) = ?
                   AND LOWER(TRIM(p.unit)) = ?
                   AND p.variant_attributes = CAST(? AS JSONB)
                   AND p.is_active = TRUE
                   AND p.stock_quantity >= ?
                   AND s.is_active = TRUE AND s.is_online = TRUE
                   AND ' . ShopAvailability::presenceSql('s') . '
                 LIMIT 1'
            );
            $offerStatement->execute([
                $offerProductId,
                $cartItem['catalog_product_id'],
                $cartItem['product_type'],
                $cartItem['unit'],
                $cartItem['variant_attributes'],
                $cartItem['quantity'],
            ]);
            $offer = $offerStatement->fetch();
            if (!$offer) {
                respond(409, ['success' => false, 'message' => 'That store offer is no longer available for this cart quantity.']);
            }

            $updateStatement = $pdo->prepare(
                'UPDATE cart_items
                 SET selected_offer_product_id = ?,
                     customer_selected_shop_id = CASE WHEN ? THEN ? ELSE customer_selected_shop_id END,
                     updated_at = NOW()
                 WHERE customer_id = ? AND product_id = ?'
            );
            $updateStatement->execute([
                $offerProductId,
                $customerSelected,
                $customerSelected ? (int)$offer['shop_id'] : null,
                $customerId,
                $cartProductId,
            ]);
            if ($updateStatement->rowCount() === 0) {
                respond(404, ['success' => false, 'message' => 'Cart item not found.']);
            }

            respond(200, [
                'success' => true,
                'selected_offer_product_id' => (int)$offer['id'],
                'shop_id' => (int)$offer['shop_id'],
                'customer_selected_shop_id' => $customerSelected ? (int)$offer['shop_id'] : null,
            ]);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'clear_cart_offer_preference') {
            session_start();
            $customerId = $_SESSION['customer_id'] ?? null;
            if (!$customerId) {
                respond(401, ['success' => false, 'message' => 'Please sign in']);
            }

            try {
                $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }
            if (!is_array($input)) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }
            $sessionCsrf = $_SESSION['cust_order_csrf'] ?? null;
            $requestCsrf = $input['csrf_token'] ?? null;
            if (!is_string($sessionCsrf) || !is_string($requestCsrf)
                || !hash_equals($sessionCsrf, $requestCsrf)) {
                respond(403, ['success' => false, 'message' => 'This request expired. Reload the cart and try again.']);
            }
            $cartProductId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$cartProductId || $cartProductId < 1) {
                respond(422, ['success' => false, 'message' => 'Select a valid cart product.']);
            }

            StoreSelectionCriteria::ensureCartSelectionColumn($pdo);
            $clearPreference = $pdo->prepare(
                'UPDATE cart_items
                 SET customer_selected_shop_id = NULL,
                     selected_offer_product_id = NULL,
                     updated_at = NOW()
                 WHERE customer_id = ? AND product_id = ?'
            );
            $clearPreference->execute([$customerId, $cartProductId]);
            if ($clearPreference->rowCount() === 0) {
                respond(404, ['success' => false, 'message' => 'Cart item not found.']);
            }

            respond(200, ['success' => true]);
        }

        // Update cart quantity
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'update_cart') {
            session_start();
            $customerId = $_SESSION['customer_id'] ?? null;
            if (!$customerId) {
                respond(401, ['success' => false, 'message' => 'Please sign in']);
            }

            try {
                $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }

            $productId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT);

            if (!$productId || $quantity === false || $quantity < 1) {
                respond(422, ['success' => false, 'message' => 'Invalid product or quantity']);
            }

            $cartItemStatement = $pdo->prepare(
                'SELECT p.catalog_product_id,
                        LOWER(TRIM(COALESCE(p.product_type, \'\'))) AS product_type,
                        LOWER(TRIM(p.unit)) AS unit
                 FROM cart_items ci
                 JOIN products p ON p.id = ci.product_id AND p.shop_id = ci.shop_id
                 WHERE ci.customer_id = ? AND ci.product_id = ?
                 LIMIT 1'
            );
            $cartItemStatement->execute([$customerId, $productId]);
            $cartItem = $cartItemStatement->fetch();
            if (!$cartItem) {
                respond(404, ['success' => false, 'message' => 'Cart item not found']);
            }

            $stockStatement = $pdo->prepare(
                'SELECT 1
                 FROM products p
                 JOIN shops s ON s.id = p.shop_id
                 WHERE p.catalog_product_id = ?
                   AND LOWER(TRIM(COALESCE(p.product_type, \'\'))) = ?
                   AND LOWER(TRIM(p.unit)) = ?
                   AND p.is_active = TRUE
                   AND p.stock_quantity >= ?
                   AND s.is_active = TRUE AND s.is_online = TRUE
                   AND ' . ShopAvailability::presenceSql('s') . '
                 LIMIT 1'
            );
            $stockStatement->execute([
                $cartItem['catalog_product_id'],
                $cartItem['product_type'],
                $cartItem['unit'],
                $quantity,
            ]);
            if (!$stockStatement->fetchColumn()) {
                respond(422, ['success' => false, 'message' => 'No matching online store has enough stock for this quantity']);
            }

            $stmt = $pdo->prepare('UPDATE cart_items SET quantity = ?, updated_at = NOW() WHERE customer_id = ? AND product_id = ?');
            $stmt->execute([$quantity, $customerId, $productId]);

            if ($stmt->rowCount() === 0) {
                respond(404, ['success' => false, 'message' => 'Item not in cart']);
            }

            // Get updated cart count
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) as count FROM cart_items WHERE customer_id = ?');
            $stmt->execute([$customerId]);
            $countResult = $stmt->fetch();

            respond(200, ['success' => true, 'message' => 'Cart updated', 'cart_count' => (int)$countResult['count']]);
        }

        // Remove from cart
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'remove_from_cart') {
            session_start();
            $customerId = $_SESSION['customer_id'] ?? null;
            if (!$customerId) {
                respond(401, ['success' => false, 'message' => 'Please sign in']);
            }

            try {
                $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                respond(400, ['success' => false, 'message' => 'Invalid request']);
            }

            $productId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);

            if (!$productId) {
                respond(422, ['success' => false, 'message' => 'Invalid product']);
            }

            $stmt = $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ? AND product_id = ?');
            $stmt->execute([$customerId, $productId]);

            if ($stmt->rowCount() === 0) {
                respond(404, ['success' => false, 'message' => 'Item not in cart']);
            }

            // Get updated cart count
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) as count FROM cart_items WHERE customer_id = ?');
            $stmt->execute([$customerId]);
            $countResult = $stmt->fetch();

            respond(200, ['success' => true, 'message' => 'Item removed', 'cart_count' => (int)$countResult['count']]);
        }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'categories') {
        $statement = $pdo->query(
            'SELECT id, name
             FROM product_categories
             ORDER BY LOWER(name)'
        );
        respond(200, ['success' => true, 'categories' => $statement->fetchAll()]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'shops') {
        $searchInput = $_GET['search'] ?? '';
        if (!is_string($searchInput) || strlen($searchInput) > 80) {
            respond(422, ['success' => false, 'message' => 'Enter a valid shop search term.']);
        }
        $search = trim($searchInput);
        $latitude = filter_var($_GET['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($_GET['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $distance = $_GET['distance'] ?? '10';
        $distanceOptions = ['1', '2', '5', '10', '20', '50', '100', 'beyond_100'];
        if (
            $latitude === false || $latitude < -90 || $latitude > 90
            || $longitude === false || $longitude < -180 || $longitude > 180
            || !is_string($distance) || !in_array($distance, $distanceOptions, true)
        ) {
            respond(422, ['success' => false, 'message' => 'Choose a valid location and shop distance.']);
        }

        $sql = 'WITH shops_with_distance AS (
                    SELECT id, name, slug, city, logo_url,
                        6371.0 * ACOS(GREATEST(-1.0, LEAST(1.0,
                            SIN(RADIANS(CAST(? AS DOUBLE PRECISION))) * SIN(RADIANS(latitude::DOUBLE PRECISION))
                            + COS(RADIANS(CAST(? AS DOUBLE PRECISION))) * COS(RADIANS(latitude::DOUBLE PRECISION))
                            * COS(RADIANS(longitude::DOUBLE PRECISION) - RADIANS(CAST(? AS DOUBLE PRECISION)))
                        ))) AS distance_km
                    FROM shops
                    WHERE latitude BETWEEN -90 AND 90
                      AND longitude BETWEEN -180 AND 180
                )
                SELECT id, name, slug, city, logo_url, ROUND(distance_km::numeric, 1) AS distance_km
                FROM shops_with_distance
                WHERE ';
        $parameters = [$latitude, $latitude, $longitude];
        if ($distance === 'beyond_100') {
            $sql .= 'distance_km > 100';
        } else {
            $sql .= 'distance_km <= ?';
            $parameters[] = (float)$distance;
        }
        if ($search !== '') {
            $sql .= ' AND (
                STRPOS(LOWER(name), LOWER(?)) > 0
                OR STRPOS(LOWER(COALESCE(city, \'\')), LOWER(?)) > 0
            )';
            array_push($parameters, $search, $search);
        }
        $sql .= ' ORDER BY distance_km, LOWER(name), id LIMIT 49';
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        $shops = $statement->fetchAll();
        $hasMore = count($shops) > 48;
        if ($hasMore) {
            array_pop($shops);
        }
        foreach ($shops as &$shop) {
            $shop['store_url'] = getPublicStoreUrl((string)$shop['slug']);
        }
        unset($shop);
        respond(200, [
            'success' => true,
            'shops' => $shops,
            'has_more' => $hasMore,
            'radius_km' => $distance === 'beyond_100' ? $distance : (float)$distance
        ]);
    }

    if (
        $_SERVER['REQUEST_METHOD'] === 'GET'
        && in_array($_GET['action'] ?? '', ['locations', 'reverse-location'], true)
    ) {
        $action = $_GET['action'];
        $parameters = [];
        if ($action === 'locations') {
            $query = $_GET['q'] ?? '';
            if (!is_string($query) || strlen(trim($query)) < 2 || strlen($query) > 120) {
                respond(422, ['success' => false, 'message' => 'Enter at least 2 characters to search.']);
            }
            $endpoint = 'search';
            $parameters = ['q' => trim($query), 'limit' => 8];
        } elseif ($action === 'reverse-location') {
            $latitude = filter_var($_GET['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
            $longitude = filter_var($_GET['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
            if (
                $latitude === false || $latitude < -90 || $latitude > 90
                || $longitude === false || $longitude < -180 || $longitude > 180
            ) {
                respond(422, ['success' => false, 'message' => 'A valid current location is required.']);
            }
            $endpoint = 'reverse';
            $parameters = [
                'lat' => $latitude,
                'lon' => $longitude,
                'zoom' => 18,
                'addressdetails' => 0
            ];
        }

        $geocoderBaseUrl = trim((string)($_ENV['CUSTOMER_GEOCODER_URL'] ?? ''));
                $googleApiKey = trim((string)($_ENV['GOOGLE_MAPS_API_KEY'] ?? ''));
        
                // Use Google Maps API if available, otherwise fall back to private geocoder
                $useGoogle = $googleApiKey !== '';
        
                if (!$useGoogle) {
                    if ($geocoderBaseUrl === '') {
                        respond(503, ['success' => false, 'message' => 'Address lookup is not configured yet.']);
                    }
                    if (!isPrivateGeocoderUrl($geocoderBaseUrl)) {
                        error_log('Customer geocoder URL must resolve to a private network address.');
                        respond(503, ['success' => false, 'message' => 'Address lookup is temporarily unavailable.']);
                    }
        }
        if (!function_exists('curl_init')) {
            error_log('Customer geocoder unavailable: PHP cURL extension is missing.');
            respond(503, ['success' => false, 'message' => 'Address lookup is temporarily unavailable.']);
        }

                if ($useGoogle) {
                    $geocoderResults = requestGoogleGeocoder($googleApiKey, $endpoint, $parameters);
                } else {
                    $geocoderResults = requestPrivateGeocoder($geocoderBaseUrl, $endpoint, $parameters);
                }
        
        if ($geocoderResults === null) {
            respond(502, ['success' => false, 'message' => 'Could not resolve that location. Please try again.']);
        }

        if ($action === 'reverse-location') {
                    if ($useGoogle) {
                        // Google Maps API response format
                        if (isset($geocoderResults['results'][0]['formatted_address'])) {
                            $addressLabel = $geocoderResults['results'][0]['formatted_address'];
                            respond(200, ['success' => true, 'address_label' => $addressLabel]);
                        } else {
                            respond(404, ['success' => false, 'message' => 'Could not find a readable address for your location.']);
                        }
                    } else {
                        // Private geocoder (Nominatim) response format
                        $addressLabel = $geocoderResults['display_name'] ?? null;
                        if (!is_string($addressLabel) || trim($addressLabel) === '') {
                            respond(404, ['success' => false, 'message' => 'Could not find a readable address for your location.']);
                        }
                        respond(200, ['success' => true, 'address_label' => $addressLabel]);
            }
        }

                if ($useGoogle) {
                    // Google Maps API response format for search
                    if (!isset($geocoderResults['results']) || !is_array($geocoderResults['results'])) {
                        error_log('Customer geocoder returned an unexpected search response.');
                        respond(502, ['success' => false, 'message' => 'Could not resolve that location. Please try again.']);
                    }
            
                    $locations = [];
                    foreach (array_slice($geocoderResults['results'], 0, 8) as $result) {
                        if (!is_array($result) || !isset($result['formatted_address'])) {
                            continue;
                        }
                        $geometry = $result['geometry']['location'] ?? null;
                        if (!$geometry) continue;
                
                        $resultLatitude = filter_var($geometry['lat'] ?? null, FILTER_VALIDATE_FLOAT);
                        $resultLongitude = filter_var($geometry['lng'] ?? null, FILTER_VALIDATE_FLOAT);
                        if (
                            $resultLatitude === false || $resultLatitude < -90 || $resultLatitude > 90
                            || $resultLongitude === false || $resultLongitude < -180 || $resultLongitude > 180
                        ) {
                            continue;
                        }
                        $locations[] = [
                            'address_label' => $result['formatted_address'],
                            'latitude' => (float)$resultLatitude,
                            'longitude' => (float)$resultLongitude,
                            'city' => googleAddressComponent(
                                $result['address_components'] ?? [],
                                ['locality', 'postal_town', 'administrative_area_level_2']
                            ),
                            'state' => googleAddressComponent(
                                $result['address_components'] ?? [],
                                ['administrative_area_level_1']
                            ),
                            'country' => googleAddressComponent(
                                $result['address_components'] ?? [],
                                ['country']
                            )
                        ];
            }
                    respond(200, ['success' => true, 'locations' => $locations]);
                } else {
                    // Private geocoder (Nominatim) response format
                    if ($geocoderResults !== [] && !isset($geocoderResults[0])) {
                        error_log('Customer geocoder returned an unexpected search response.');
                        respond(502, ['success' => false, 'message' => 'Could not resolve that location. Please try again.']);
                    }

                    $locations = [];
                    foreach (array_slice($geocoderResults, 0, 8) as $result) {
                        if (!is_array($result) || !is_string($result['display_name'] ?? null)) {
                            continue;
                        }
                        $resultLatitude = filter_var($result['lat'] ?? null, FILTER_VALIDATE_FLOAT);
                        $resultLongitude = filter_var($result['lon'] ?? null, FILTER_VALIDATE_FLOAT);
                        if (
                            $resultLatitude === false || $resultLatitude < -90 || $resultLatitude > 90
                            || $resultLongitude === false || $resultLongitude < -180 || $resultLongitude > 180
                        ) {
                            continue;
                        }
                        $locations[] = [
                            'address_label' => $result['display_name'],
                            'latitude' => (float)$resultLatitude,
                            'longitude' => (float)$resultLongitude
                        ];
            }
                    respond(200, ['success' => true, 'locations' => $locations]);
        }
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    try {
        $input = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        respond(400, ['success' => false, 'message' => 'Invalid search request.']);
    }
    if (!is_array($input)) {
        respond(400, ['success' => false, 'message' => 'Invalid search request.']);
    }

    $hasLatitude = array_key_exists('latitude', $input);
    $hasLongitude = array_key_exists('longitude', $input);
    $hasLocation = $hasLatitude && $hasLongitude;
    $latitude = $hasLocation ? filter_var($input['latitude'], FILTER_VALIDATE_FLOAT) : null;
    $longitude = $hasLocation ? filter_var($input['longitude'], FILTER_VALIDATE_FLOAT) : null;
    $offset = filter_var($input['offset'] ?? 0, FILTER_VALIDATE_INT);
    $limit = filter_var($input['limit'] ?? 48, FILTER_VALIDATE_INT);
    $recommended = $input['recommended'] ?? false;
    $searchType = $input['search_type'] ?? 'all';
    $categoryId = null;
    if (isset($input['category_id']) && $input['category_id'] !== '') {
        $categoryId = filter_var($input['category_id'], FILTER_VALIDATE_INT);
    }
    $categoryName = $input['category'] ?? null;
    $searchInput = $input['search'] ?? '';

    if (
        $hasLatitude !== $hasLongitude
        || ($hasLocation && (
            $latitude === false || $latitude < -90 || $latitude > 90
            || $longitude === false || $longitude < -180 || $longitude > 180
        ))
        || $offset === false || $offset < 0 || $offset > 10000
        || $limit === false || $limit < 1 || $limit > 48
        || !is_bool($recommended)
        || !is_string($searchType)
        || !in_array($searchType, ['all', 'product'], true)
        || ($categoryId !== null && (!$categoryId || $categoryId < 1))
        || ($categoryName !== null && (
            !is_string($categoryName) || trim($categoryName) === '' || strlen($categoryName) > 80
        ))
        || ($categoryId !== null && $categoryName !== null)
        || !is_string($searchInput) || strlen($searchInput) > 80
    ) {
        respond(422, ['success' => false, 'message' => 'Choose valid product filters and a search term.']);
    }

    if (!$hasLocation) {
        respond(422, [
            'success' => false,
            'message' => 'Choose a delivery location to see nearby products.'
        ]);
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $customerId = filter_var($_SESSION['customer_id'] ?? null, FILTER_VALIDATE_INT);
    session_write_close();

    $deliveryAddress = null;
    if ($customerId !== false && $customerId !== null && $customerId > 0) {
        $addressStatement = $pdo->prepare(
            'SELECT city, state, country
             FROM cust_address
             WHERE customer_id = ? AND is_default = TRUE
             LIMIT 1'
        );
        $addressStatement->execute([$customerId]);
        $deliveryAddress = $addressStatement->fetch();
    }

    $cityRadius = $deliveryAddress
        ? CustomerCatalogSettings::getCityRadiusKm(
            $pdo,
            (string)($deliveryAddress['city'] ?? ''),
            (string)($deliveryAddress['state'] ?? ''),
            (string)($deliveryAddress['country'] ?? '')
        )
        : null;
    $radius = $cityRadius ?? CustomerCatalogSettings::getStoreRadiusKm($pdo);
    $search = trim($searchInput);
    $sql = '
            WITH nearby_shops AS (
            SELECT s.id, s.name, s.slug, s.city,
                   6371.0 * ACOS(GREATEST(-1.0, LEAST(1.0,
                       SIN(RADIANS(CAST(? AS DOUBLE PRECISION))) * SIN(RADIANS(s.latitude::DOUBLE PRECISION))
                       + COS(RADIANS(CAST(? AS DOUBLE PRECISION))) * COS(RADIANS(s.latitude::DOUBLE PRECISION))
                       * COS(RADIANS(s.longitude::DOUBLE PRECISION) - RADIANS(CAST(? AS DOUBLE PRECISION)))
                   ))) AS distance_km
            FROM shops s
            WHERE s.is_active = TRUE
              AND s.is_online = TRUE
              AND ' . ShopAvailability::presenceSql('s') . '
              AND s.latitude IS NOT NULL
              AND s.longitude IS NOT NULL
              AND s.latitude BETWEEN -90 AND 90
              AND s.longitude BETWEEN -180 AND 180
            ),
            eligible_products AS (
                SELECT p.id, p.catalog_product_id, p.name, p.product_type_id,
                       p.product_type AS variant_name,
                       COALESCE(NULLIF(BTRIM(pt.name), \'\'), NULLIF(BTRIM(p.product_type), \'\')) AS product_type,
                       p.variant_attributes, p.description,
                       p.price, p.packaging_charge_enabled, p.packaging_charge,
                       p.compare_at_price, p.stock_quantity, p.unit, p.images,
                       c.id AS category_id, c.name AS category,
                       s.id AS shop_id, s.name AS shop_name, s.slug AS shop_slug,
                       ROUND(s.distance_km::numeric, 1) AS distance_km,
                       p.is_featured, p.created_at
                FROM nearby_shops s
                JOIN products p ON p.shop_id = s.id
                JOIN product_categories c ON c.id = p.category_id
                LEFT JOIN product_types pt ON pt.id = p.product_type_id
                WHERE s.distance_km <= CAST(? AS DOUBLE PRECISION)
                  AND p.is_active = TRUE
                  AND p.stock_quantity > 0
        ';
    $parameters = [$latitude, $latitude, $longitude, $radius];

    if ($categoryId !== null) {
        $sql .= ' AND p.category_id = ?';
        $parameters[] = $categoryId;
    } elseif ($categoryName !== null) {
        $sql .= ' AND LOWER(c.name) = LOWER(?)';
        $parameters[] = trim($categoryName);
    }
    if ($search !== '') {
        if ($searchType === 'product') {
            $sql .= ' AND STRPOS(LOWER(p.name), LOWER(?)) > 0';
            $parameters[] = $search;
        } else {
            $sql .= ' AND (
                STRPOS(LOWER(p.name), LOWER(?)) > 0
                OR STRPOS(LOWER(c.name), LOWER(?)) > 0
                OR STRPOS(LOWER(s.name), LOWER(?)) > 0
            )';
            array_push($parameters, $search, $search, $search);
        }
    }

    $sql .= '
            ),
            ranked_products AS (
                SELECT eligible_products.*,
                       MIN(price) OVER (
                           PARTITION BY catalog_product_id,
                               LOWER(COALESCE(NULLIF(BTRIM(variant_name), \'\'), \'\')),
                               LOWER(BTRIM(COALESCE(unit, \'\')))
                       ) AS min_price,
                       MAX(price) OVER (
                           PARTITION BY catalog_product_id,
                               LOWER(COALESCE(NULLIF(BTRIM(variant_name), \'\'), \'\')),
                               LOWER(BTRIM(COALESCE(unit, \'\')))
                       ) AS max_price,
                       COUNT(*) OVER (
                           PARTITION BY catalog_product_id,
                               LOWER(COALESCE(NULLIF(BTRIM(variant_name), \'\'), \'\')),
                               LOWER(BTRIM(COALESCE(unit, \'\')))
                       ) AS offer_count,
                       ROW_NUMBER() OVER (
                           PARTITION BY catalog_product_id,
                               LOWER(COALESCE(NULLIF(BTRIM(variant_name), \'\'), \'\')),
                               LOWER(BTRIM(COALESCE(unit, \'\')))
                           ORDER BY (price
                                        + CASE WHEN packaging_charge_enabled THEN packaging_charge ELSE 0 END) ASC,
                                    distance_km ASC NULLS LAST,
                                    stock_quantity DESC, shop_id, id
                       ) AS offer_rank
                FROM eligible_products
            )
            SELECT id, catalog_product_id, name, product_type_id, variant_name, product_type, variant_attributes, description,
                   price, packaging_charge_enabled, packaging_charge,
                   min_price, max_price, offer_count, compare_at_price, stock_quantity,
                   unit, images, category_id, category, shop_slug, distance_km,
                   is_featured, created_at
            FROM ranked_products
            WHERE offer_rank = 1
        ';

    $sql .= ' ORDER BY distance_km, LOWER(category), LOWER(name), id LIMIT ? OFFSET ?';
    $parameters[] = $limit + 1;
    $parameters[] = $offset;
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    $products = $statement->fetchAll();
    $hasMore = count($products) > $limit;
    if ($hasMore) {
        array_pop($products);
    }

    foreach ($products as &$product) {
        $product['packaging_charge_enabled'] = in_array(
            $product['packaging_charge_enabled'],
            [true, 1, '1', 't', 'true'],
            true
        );
        $product['packaging_charge'] = $product['packaging_charge_enabled']
            ? (float)$product['packaging_charge']
            : 0.0;
        $images = json_decode((string)$product['images'], true, 512, JSON_THROW_ON_ERROR);
        $product['images'] = is_array($images) ? $images : [];
        $variantAttributes = json_decode(
            (string)($product['variant_attributes'] ?? '{}'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $product['variant_attributes'] = is_array($variantAttributes) ? $variantAttributes : [];
        $product['store_url'] = getPublicStoreUrl((string)$product['shop_slug']);
    }
    unset($product);

    respond(200, [
        'success' => true,
        'products' => $products,
        'has_more' => $hasMore,
        'radius_km' => $radius,
        'radius_city' => $cityRadius !== null && $deliveryAddress
            ? trim($deliveryAddress['city'] . ', ' . $deliveryAddress['state'])
            : null
    ]);
} catch (Throwable $exception) {
    error_log('Customer catalog request failed: ' . $exception->getMessage());
    respond(500, ['success' => false, 'message' => 'Could not load products. Please try again.']);
}
