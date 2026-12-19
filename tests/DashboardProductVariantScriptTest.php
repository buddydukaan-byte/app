<?php

$dashboard = file_get_contents(__DIR__ . '/../dukaan/Dashboard.php');
if ($dashboard === false) {
    throw new RuntimeException('Dashboard could not be read.');
}

if (!preg_match_all('/<script(?:[^>]*)>([\s\S]*?)<\/script>/', $dashboard, $matches)) {
    throw new RuntimeException('Dashboard scripts could not be found.');
}

$script = implode("\n", array_map(
    static function (string $source): string {
        return preg_replace(
            ['/<\?php[\s\S]*?\?>/', '/<\?=[\s\S]*?\?>/'],
            ['null', '[]'],
            $source
        ) ?? '';
    },
    $matches[1]
));

$scriptPath = __DIR__ . '/dashboard-product-variant-script.js';
file_put_contents($scriptPath, $script);
$output = [];
$exitCode = 0;
exec('node --check ' . escapeshellarg($scriptPath), $output, $exitCode);
unlink($scriptPath);

if ($exitCode !== 0) {
    throw new RuntimeException(implode("\n", $output));
}
if (!str_contains($script, 'function buildCategoryProductType')) {
    throw new RuntimeException('The category product-type builder is missing.');
}
if (!str_contains(
    $script,
    'form.dataset.categoryName = categoryName;'
)) {
    throw new RuntimeException('The selected category is not established before variant collection.');
}
if (!str_contains($script, 'data.set(\'variants\', JSON.stringify(variants));')) {
    throw new RuntimeException('The complete variant payload is not submitted.');
}
if (!str_contains($script, 'id="product-type-trigger"')
    || !str_contains($script, 'id="product-type-search"')) {
    throw new RuntimeException('The searchable product type dropdown is missing.');
}
if (!str_contains($script, 'name="new_product_type_name"')) {
    throw new RuntimeException('The new product type input is not submitted by the form.');
}
if (!str_contains(
    $script,
    'selectedNewTypeName !== \'\' && !document.getElementById(\'product_type_id\').value'
)) {
    throw new RuntimeException('The save payload does not handle a new product type without an ID.');
}
if (!str_contains($script, 'Add a per-unit packaging charge')
    || !str_contains($script, 'packaging_charge_enabled: packagingChargeEnabled')
    || !str_contains($script, 'packaging_charge: packagingCharge')) {
    throw new RuntimeException('Packaging charge options are missing from product variant editing and save.');
}
if (!str_contains($script, "action: 'variant_defaults'")
    || !str_contains($script, 'attributes: variant.attributes')
    || !str_contains($script, 'renderProductVariantRows(categoryName, variants.length ? variants : null)')) {
    throw new RuntimeException('Cross-store variant attributes are not loaded into the add-product form.');
}
if (!str_contains($script, 'categoryId + \'|\' + productTypeId + \'|\' + query.toLocaleLowerCase()')) {
    throw new RuntimeException('Product catalog results are not cached per selected product type.');
}
foreach ([
    'id="hsn-search-mode"',
    'id="hsn-search-input"',
    'name="hsn_code"',
    'name="hsn_description"',
    'name="gst_rate"',
    'search_by: searchMode.value',
    'Selected HSN ',
] as $requiredFragment) {
    if (!str_contains($script, $requiredFragment)) {
        throw new RuntimeException('The product HSN lookup form is missing: ' . $requiredFragment);
    }
}

$hsnApi = file_get_contents(__DIR__ . '/../dukaan/api/hsn-suggestions.php');
if ($hsnApi === false
    || !str_contains($hsnApi, 'services.gst.gov.in/commonservices/hsn/search/qsearch')
    || !str_contains($hsnApi, "\$_GET['search_by']")) {
    throw new RuntimeException('The authenticated GST Portal HSN suggestion API is missing.');
}

$productsApi = file_get_contents(__DIR__ . '/../dukaan/api/products.php');
if ($productsApi === false) {
    throw new RuntimeException('The products API could not be read.');
}
foreach ([
    "if (\$action === 'variant_defaults')",
    'JOIN shops s ON s.id = p.shop_id',
    'AND s.is_active = TRUE',
    'AND s.is_online = TRUE',
    'SELECT p.variant_attributes',
    "\$variants[] = ['attributes' => \$attributes]",
] as $requiredFragment) {
    if (!str_contains($productsApi, $requiredFragment)) {
        throw new RuntimeException('Cross-store variant defaults are missing API behavior: ' . $requiredFragment);
    }
}

echo "Dashboard product variant script test passed.\n";
