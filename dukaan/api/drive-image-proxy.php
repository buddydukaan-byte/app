<?php
/**
 * Google Drive Image Proxy
 * Fetches images from Google Drive and serves them with proper CORS headers
 * to bypass browser ORB blocking when embedding Drive images from localhost.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

header('Content-Type: image/jpeg');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: public, max-age=3600');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$fileId = $_GET['id'] ?? '';
$resourceKey = $_GET['resourcekey'] ?? '';
$size = $_GET['sz'] ?? 'w1000';

if (!preg_match('/^[A-Za-z0-9_-]+$/', $fileId)) {
    http_response_code(400);
    exit('Invalid file ID');
}

if ($resourceKey !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $resourceKey)) {
    http_response_code(400);
    exit('Invalid resource key');
}

$client = new Client([
    'timeout' => 10,
    'connect_timeout' => 5,
    'http_errors' => false,
]);

$endpoints = [
    "https://drive.google.com/thumbnail?id={$fileId}&sz={$size}" . ($resourceKey ? "&resourcekey={$resourceKey}" : ''),
    "https://drive.google.com/uc?export=view&id={$fileId}" . ($resourceKey ? "&resourcekey={$resourceKey}" : ''),
    "https://drive.google.com/uc?export=download&id={$fileId}" . ($resourceKey ? "&resourcekey={$resourceKey}" : ''),
    "https://drive.usercontent.google.com/download?id={$fileId}&export=view" . ($resourceKey ? "&resourcekey={$resourceKey}" : ''),
    "https://lh3.googleusercontent.com/d/{$fileId}" . ($resourceKey ? "={$resourceKey}" : ''),
];

foreach ($endpoints as $url) {
    try {
        $response = $client->get($url, [
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                'Referer' => 'https://drive.google.com/',
            ],
        ]);

        if ($response->getStatusCode() === 200 || $response->getStatusCode() === 206) {
            $contentType = $response->getHeaderLine('Content-Type');
            if (str_starts_with($contentType, 'image/')) {
                header('Content-Type: ' . $contentType);
                echo $response->getBody();
                exit;
            }
        }
    } catch (RequestException $e) {
        continue;
    }
}

http_response_code(404);
exit('Image not found or access denied');