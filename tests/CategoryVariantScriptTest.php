<?php

$categoryPage = file_get_contents(__DIR__ . '/../category.php');
if ($categoryPage === false) {
    throw new RuntimeException('Category page could not be read.');
}

if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $categoryPage, $matches)) {
    throw new RuntimeException('Category scripts could not be found.');
}
$script = implode("\n", array_map(
    static function (string $source): string {
        return preg_replace(
            ['/<\?php[\s\S]*?\?>/', '/<\?=[\s\S]*?\?>/'],
            ['null', 'null'],
            $source
        ) ?? '';
    },
    $matches[1]
));
$scriptPath = __DIR__ . '/category-variant-script.js';
file_put_contents($scriptPath, $script);
$output = [];
$exitCode = 0;
exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
unlink($scriptPath);

if ($exitCode !== 0) {
    throw new RuntimeException(implode("\n", $output));
}
foreach ([
    'variantDialog',
    'productsByTypeAndCatalog',
    'variant_name',
    'productType',
    'openVariantDialog',
    'changeProductQuantity(selectedVariant',
    'productGroup',
] as $requiredFragment) {
    if (!str_contains($script, $requiredFragment)) {
        throw new RuntimeException('Category variant fragment is missing: ' . $requiredFragment);
    }
}

echo "Category variant script test passed.\n";
