<?php

require_once __DIR__ . '/../src/StoreSlug.php';
require_once __DIR__ . '/../src/StoreUrl.php';

$validSlugs = ['abcd', 'theobroma', 'fresh-food-24'];
foreach ($validSlugs as $slug) {
    if (!StoreSlug::isValid($slug)) {
        throw new RuntimeException("Expected slug to be valid: {$slug}");
    }
}

$invalidSlugs = ['', 'abc', '-theobroma', 'theobroma-', 'two words', 'store_name', str_repeat('a', 81)];
foreach ($invalidSlugs as $slug) {
    if (StoreSlug::isValid($slug)) {
        throw new RuntimeException('An invalid store URL name was accepted.');
    }
}

if (StoreSlug::normalize(' Theobroma & Cafe ') !== 'theobroma-cafe'
    || !StoreSlug::conflictsWithApplicationPath('dukaan')
    || !StoreSlug::conflictsWithApplicationPath('dashboard')
    || !StoreSlug::conflictsWithApplicationPath('store')) {
    throw new RuntimeException('Store URL normalization or reserved path detection failed.');
}

$_ENV['APP_URL'] = 'https://www.buddydukaan.com';
$_SERVER['HTTP_HOST'] = 'www.buddydukaan.com';
if (getPublicStoreUrl('theobroma') !== 'https://www.buddydukaan.com/theobroma') {
    throw new RuntimeException('Public store URLs should use the root-level store route.');
}

$_SERVER['HTTP_HOST'] = 'localhost:8000';
$_SERVER['SCRIPT_NAME'] = '/dukaan/Dashboard.php';
$_SERVER['HTTPS'] = 'off';
if (getPublicStoreUrl('theobroma') !== 'http://localhost:8000/theobroma') {
    throw new RuntimeException('Local store URLs should use the root-level store route.');
}

$_SERVER['SCRIPT_NAME'] = '/dukaan/api/customer-catalog.php';
if (getPublicStoreUrl('theobroma', 'products') !== 'http://localhost:8000/theobroma/products') {
    throw new RuntimeException('Local store URLs should retain nested public paths.');
}

echo "StoreSlug test passed.\n";
