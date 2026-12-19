<?php
require_once __DIR__ . '/../../src/ShopSession.php';
ShopSession::start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function hsnSuggestionsRespond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (empty($_SESSION['user_id'])) {
    hsnSuggestionsRespond(401, ['success' => false, 'message' => 'Sign in to search HSN codes.']);
}

$query = trim((string)($_GET['q'] ?? ''));
$searchBy = (string)($_GET['search_by'] ?? 'description');
if (strlen($query) < 3 || strlen($query) > 80
    || !in_array($searchBy, ['code', 'description'], true)
    || ($searchBy === 'code' && preg_match('/\A[0-9]{3,8}\z/', $query) !== 1)) {
    hsnSuggestionsRespond(422, ['success' => false, 'message' => 'Enter at least 3 valid characters to search HSN codes.']);
}

$requestUrl = 'https://services.gst.gov.in/commonservices/hsn/search/qsearch?'
    . http_build_query([
        'inputText' => $query,
        'selectedType' => $searchBy === 'code' ? 'byCode' : 'byDesc',
        'category' => $searchBy === 'code' ? 'null' : 'P',
    ], '', '&', PHP_QUERY_RFC3986);
$request = curl_init($requestUrl);
if ($request === false) {
    error_log('Official HSN lookup could not initialize an HTTP request.');
    hsnSuggestionsRespond(502, ['success' => false, 'message' => 'Official HSN suggestions are temporarily unavailable.']);
}

curl_setopt_array($request, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 6,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_HTTPHEADER => ['Accept: application/json'],
]);
$responseBody = curl_exec($request);
$responseStatus = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE);
$requestError = curl_error($request);
curl_close($request);

if (!is_string($responseBody) || $responseStatus !== 200) {
    error_log('Official HSN lookup failed with HTTP status ' . $responseStatus . ': ' . $requestError);
    hsnSuggestionsRespond(502, ['success' => false, 'message' => 'Official HSN suggestions are temporarily unavailable.']);
}

try {
    $response = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    error_log('Official HSN lookup returned invalid JSON: ' . $exception->getMessage());
    hsnSuggestionsRespond(502, ['success' => false, 'message' => 'Official HSN suggestions are temporarily unavailable.']);
}

$suggestions = [];
foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $result) {
    if (!is_array($result)) {
        continue;
    }
    $code = trim((string)($result['c'] ?? ''));
    $description = trim((string)($result['n'] ?? ''));
    if (preg_match('/\A[0-9]{4}(?:[0-9]{2}){0,2}\z/', $code) !== 1 || $description === '') {
        continue;
    }
    $suggestions[] = ['code' => $code, 'description' => $description];
    if (count($suggestions) === 10) {
        break;
    }
}

hsnSuggestionsRespond(200, ['success' => true, 'suggestions' => $suggestions]);
