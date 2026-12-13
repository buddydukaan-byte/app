<?php

require_once __DIR__ . '/src/StoreSlug.php';

$requestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!is_string($requestPath)) {
    http_response_code(400);
    exit;
}

$requestPath = rawurldecode($requestPath);
$applicationRoot = realpath(__DIR__);
$requestedFile = realpath(
    $applicationRoot . DIRECTORY_SEPARATOR
    . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $requestPath), '\\/')
);
if ($requestedFile !== false
    && ($requestedFile === $applicationRoot
        || strpos($requestedFile, $applicationRoot . DIRECTORY_SEPARATOR) === 0)) {
    return false;
}

$storePath = $requestPath;
if (preg_match('/\A\/dukaan\/(.+)\z/i', $requestPath, $legacyPath) === 1) {
    $storePath = '/' . $legacyPath[1];
}

if (preg_match('/\A\/([a-zA-Z0-9][a-zA-Z0-9-]*)(?:\/(.*))?\/?\z/', $storePath, $matches) === 1) {
    $slug = strtolower($matches[1]);
    if (strlen($slug) <= StoreSlug::MAX_LENGTH && !StoreSlug::conflictsWithApplicationPath($slug)) {
        $_GET['slug'] = $slug;
        if (!empty($matches[2])) {
            $_GET['path'] = $matches[2];
        }
        require __DIR__ . '/dukaan/store.php';
        return true;
    }
}

return false;
