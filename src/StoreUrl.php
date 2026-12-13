<?php

function getPublicStoreUrl(string $slug, string $path = ''): string
{
    $requestHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    $requestHostName = strtolower((string)parse_url('http://' . $requestHost, PHP_URL_HOST));
    $localHosts = ['localhost', '127.0.0.1', '::1'];

    if (in_array($requestHostName, $localHosts, true)) {
        $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
        $scriptDirectory = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        if (basename($scriptDirectory) === 'api') {
            $scriptDirectory = dirname($scriptDirectory);
        }
        $basePath = str_replace('\\', '/', dirname($scriptDirectory));
        $basePath = rtrim($basePath, '/.');
        $url = $scheme . '://' . $requestHost . $basePath . '/' . rawurlencode($slug);
        if ($path !== '') {
            $url .= '/' . rawurlencode(trim($path, '/'));
        }
        return $url;
    }

    $appUrl = trim((string)($_ENV['APP_URL'] ?? 'https://www.buddydukaan.com'));
    $appHost = strtolower((string)parse_url($appUrl, PHP_URL_HOST));
    $appScheme = strtolower((string)parse_url($appUrl, PHP_URL_SCHEME));
    if (!in_array($appScheme, ['http', 'https'], true) || in_array($appHost, $localHosts, true)) {
        $appUrl = 'https://www.buddydukaan.com';
    }

    $url = rtrim($appUrl, '/') . '/' . rawurlencode($slug);
    if ($path !== '') {
        $url .= '/' . rawurlencode(trim($path, '/'));
    }
    return $url;
}
