<?php

require_once __DIR__ . '/../src/ProductCategoryConfig.php';

$fashion = ProductCategoryConfig::validate('Fashion & Accessories', [
    'size' => 'M',
    'color' => 'Blue',
]);
$fashionType = ProductCategoryConfig::productType('Fashion & Accessories', $fashion);
if ($fashionType !== 'Size: M · Color: Blue') {
    throw new RuntimeException('Fashion variant label is incorrect.');
}

try {
    ProductCategoryConfig::validate('Fashion & Accessories', ['color' => 'Blue']);
    throw new RuntimeException('A missing required variant field was accepted.');
} catch (InvalidArgumentException $exception) {
    if (!str_contains($exception->getMessage(), 'Size')) {
        throw $exception;
    }
}

if (ProductCategoryConfig::hasVariantFields('Atta, Rice & Dal') !== true
    || ProductCategoryConfig::hasVariantFields('Baby Care') !== true
    || ProductCategoryConfig::hasVariantFields('Unknown Category') !== false) {
    throw new RuntimeException('Category variant configuration is incomplete.');
}

$weight = ProductCategoryConfig::validate('Atta, Rice & Dal', [
    'weight' => '0.50',
    'variety' => 'Basmati',
]);
if (ProductCategoryConfig::productType('Atta, Rice & Dal', $weight)
    !== 'Weight (kg): 0.50 kg · Variety: Basmati') {
    throw new RuntimeException('Weight units were not included in the variant label.');
}

try {
    ProductCategoryConfig::validate('Atta, Rice & Dal', [
        'weight' => '0.005',
        'variety' => 'Basmati',
    ]);
    throw new RuntimeException('A weight below the minimum was accepted.');
} catch (InvalidArgumentException $exception) {
    if (!str_contains($exception->getMessage(), 'at least 0.01 kg')) {
        throw $exception;
    }
}

echo "ProductCategoryConfig test passed.\n";
