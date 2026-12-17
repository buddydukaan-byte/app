<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

session_start();
$customerId = $_SESSION['customer_id'] ?? null;
if (!$customerId) {
    respond(401, ['success' => false, 'message' => 'Please sign in to load your delivery address.']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $request = json_decode(file_get_contents('php://input'), true);
    if (!is_array($request)) {
        respond(400, ['success' => false, 'message' => 'The address selection could not be read.']);
    }

    $sessionToken = $_SESSION['cust_order_csrf'] ?? null;
    $postedToken = $request['csrf_token'] ?? null;
    if (!is_string($sessionToken) || !is_string($postedToken)
        || !hash_equals($sessionToken, $postedToken)) {
        respond(403, ['success' => false, 'message' => 'This request expired. Reload the cart and try again.']);
    }

    $addressId = filter_var($request['address_id'] ?? null, FILTER_VALIDATE_INT);
    if ($addressId === false || $addressId < 1) {
        respond(422, ['success' => false, 'message' => 'Choose a valid saved address.']);
    }
}
session_write_close();

require_once __DIR__ . '/../../src/Database.php';

try {
    $pdo = Database::getConnection();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $pdo->beginTransaction();

        $lockCustomer = $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE');
        $lockCustomer->execute([(int)$customerId]);
        if ($lockCustomer->fetchColumn() === false) {
            $pdo->rollBack();
            respond(401, ['success' => false, 'message' => 'Please sign in again to change your delivery address.']);
        }

        $addressStatement = $pdo->prepare(
            'SELECT id FROM cust_address WHERE id = ? AND customer_id = ? FOR UPDATE'
        );
        $addressStatement->execute([(int)$addressId, (int)$customerId]);
        if ($addressStatement->fetchColumn() === false) {
            $pdo->rollBack();
            respond(404, ['success' => false, 'message' => 'That saved address was not found.']);
        }

        $clearDefaults = $pdo->prepare(
            'UPDATE cust_address SET is_default = FALSE
             WHERE customer_id = ? AND id <> ? AND is_default = TRUE'
        );
        $clearDefaults->execute([(int)$customerId, (int)$addressId]);

        $setDefault = $pdo->prepare(
            'UPDATE cust_address SET is_default = TRUE WHERE id = ? AND customer_id = ?'
        );
        $setDefault->execute([(int)$addressId, (int)$customerId]);

        $verifyDefault = $pdo->prepare(
            'SELECT id FROM cust_address
             WHERE id = ? AND customer_id = ? AND is_default = TRUE'
        );
        $verifyDefault->execute([(int)$addressId, (int)$customerId]);
        if ($verifyDefault->fetchColumn() === false) {
            $pdo->rollBack();
            respond(500, ['success' => false, 'message' => 'The default address could not be confirmed. Try again.']);
        }

        $pdo->commit();
        respond(200, ['success' => true]);
    }

    $statement = $pdo->prepare(
        'SELECT address_label, address_line1, address_line2, landmark,
                city, state, pincode, country, latitude, longitude
         FROM cust_address
         WHERE customer_id = ? AND is_default = TRUE
         LIMIT 1'
    );
    $statement->execute([(int)$customerId]);
    $address = $statement->fetch();

    if (!$address) {
        respond(200, [
            'success' => true,
            'address_label' => '',
            'location' => null,
            'completion_required' => true
        ]);
    }

    $addressParts = array_filter(
        [
            trim((string)($address['address_line1'] ?? '')),
            trim((string)($address['address_line2'] ?? '')),
            trim((string)($address['landmark'] ?? '')),
            trim((string)($address['city'] ?? '')),
            trim((string)($address['state'] ?? '')),
            trim((string)($address['pincode'] ?? '')),
            trim((string)($address['country'] ?? '')),
        ],
        static function (string $part): bool {
            return $part !== '';
        }
    );
    $addressLabel = trim((string)($address['address_label'] ?? 'Saved address'));
    if ($addressParts !== []) {
        $addressLabel .= ' · ' . implode(', ', $addressParts);
    }

    $location = null;
    if ($address['latitude'] !== null && $address['longitude'] !== null) {
        $latitude = (float)$address['latitude'];
        $longitude = (float)$address['longitude'];
        if (is_finite($latitude) && is_finite($longitude)
            && $latitude >= -90 && $latitude <= 90
            && $longitude >= -180 && $longitude <= 180) {
            $location = [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'label' => $addressLabel,
            ];
        }
    }

    respond(200, [
        'success' => true,
        'address_label' => $addressLabel,
        'location' => $location,
        'completion_required' => $location === null
    ]);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Customer address request failed: ' . $exception->getMessage());
    respond(500, [
        'success' => false,
        'message' => $_SERVER['REQUEST_METHOD'] === 'POST'
            ? 'Your default delivery address could not be updated. Please try again.'
            : 'Your saved delivery address could not be loaded. Choose a location to find nearby shops.'
    ]);
}
