<?php

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

session_start();
$customerId = $_SESSION['customer_id'] ?? null;
session_write_close();

if (!$customerId) {
    respond(401, ['success' => false, 'message' => 'Please sign in to load your delivery address.']);
}

require_once __DIR__ . '/../../src/Database.php';

try {
    $statement = Database::getConnection()->prepare(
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
    error_log('Could not load the customer default address: ' . $exception->getMessage());
    respond(500, [
        'success' => false,
        'message' => 'Your saved delivery address could not be loaded. Choose a location to find nearby shops.'
    ]);
}
