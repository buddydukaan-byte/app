<?php

require_once __DIR__ . '/../src/CustomerReturnPath.php';

$validPaths = [
    '/category.php?category=produce',
    '/theobroma?search=cake#products',
];
foreach ($validPaths as $path) {
    if (CustomerReturnPath::validate($path) !== $path) {
        throw new RuntimeException("Expected a local return path to be accepted: {$path}");
    }
}

$invalidPaths = [
    '',
    'https://example.com/',
    '//example.com/',
    '/\\example.com/',
    "/category.php\r\nLocation: https://example.com/",
];
foreach ($invalidPaths as $path) {
    if (CustomerReturnPath::validate($path) !== null) {
        throw new RuntimeException('An unsafe customer return path was accepted.');
    }
}

echo "CustomerReturnPath test passed.\n";
