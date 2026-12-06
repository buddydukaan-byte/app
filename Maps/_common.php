<?php

require_once __DIR__ . '/../src/CustomerAuth.php';

function mapsCustomerId(): ?int
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');

    $customerId = filter_var($_SESSION['customer_id'] ?? null, FILTER_VALIDATE_INT);
    if ($customerId === false || $customerId < 1) {
        return null;
    }

    $customerAuth = new CustomerAuth();
    if (!$customerAuth->getCustomerById($customerId)) {
        unset($_SESSION['customer_id']);
        return null;
    }

    return $customerId;
}

function mapsCsrfToken(): string
{
    if (empty($_SESSION['maps_csrf_token'])) {
        $_SESSION['maps_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['maps_csrf_token'];
}

function mapsVerifyCsrf($token): bool
{
    return is_string($token)
        && isset($_SESSION['maps_csrf_token'])
        && hash_equals($_SESSION['maps_csrf_token'], $token);
}

function mapsJsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function mapsJsonBody(): array
{
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || $rawBody === '') {
        throw new InvalidArgumentException('A JSON request body is required.');
    }

    $payload = json_decode($rawBody, false, 32, JSON_THROW_ON_ERROR);
    if (!$payload instanceof stdClass) {
        throw new InvalidArgumentException('The request body must be a JSON object.');
    }

    return get_object_vars($payload);
}

function mapsJsonForHtml(array $value): string
{
    return json_encode(
        $value,
        JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    );
}

function mapsEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
