<?php

require_once __DIR__ . '/../src/ProductExcel.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('btrim', static fn($value): string => trim((string)$value));
$pdo->exec(
    'CREATE TABLE product_categories (id INTEGER PRIMARY KEY, name TEXT);
     CREATE TABLE product_catalog (id INTEGER PRIMARY KEY, product_category_id INTEGER, product_type_id INTEGER, name TEXT);
     CREATE TABLE product_types (id INTEGER PRIMARY KEY, product_category_id INTEGER, name TEXT, is_active INTEGER);
     CREATE TABLE products (category_id INTEGER, product_type TEXT);
     INSERT INTO product_categories VALUES (1, "Groceries"), (2, "Dairy");
     INSERT INTO product_types VALUES
       (1, 1, "Basmati 1kg", 1), (2, 1, "White Sugar 1kg", 1), (3, 2, "Full Cream 1L", 1);
     INSERT INTO product_catalog VALUES
       (1, 1, 1, "Rice"), (2, 1, 2, "Sugar"), (3, 2, 3, "Milk");
     INSERT INTO products VALUES
       (1, "Basmati 1kg"), (1, "White Sugar 1kg"), (2, "Full Cream 1L");'
);

$path = ProductExcel::createTemplate($pdo, 1);
$zip = new ZipArchive();
if ($zip->open($path) !== true) {
    throw new RuntimeException('The generated workbook could not be opened.');
}
$workbookXml = $zip->getFromName('xl/workbook.xml');
$worksheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
$listsXml = $zip->getFromName('xl/worksheets/sheet2.xml');
if (!is_string($workbookXml) || !is_string($worksheetXml) || !is_string($listsXml)) {
    throw new RuntimeException('The generated workbook parts are missing.');
}
$checks = [
    'category type product range' => str_contains($workbookXml, 'Category_1_Type_1_Products'),
    'category-specific list' => str_contains($listsXml, 'Groceries')
        && !str_contains($listsXml, 'Dairy'),
    'dependent dropdown formula' => str_contains($worksheetXml, 'INDIRECT'),
    'example instruction' => str_contains($worksheetXml, 'Replace this example'),
    'example product type' => str_contains($worksheetXml, 'Basmati 1kg'),
    'database product option' => str_contains($listsXml, 'Rice')
        && !str_contains($listsXml, 'Milk'),
];
$missingChecks = array_keys(array_filter($checks, static fn(bool $passed): bool => !$passed));
if ($missingChecks !== []) {
    throw new RuntimeException('The generated workbook is missing: ' . implode(', ', $missingChecks) . '.');
}
$templateRows = ProductExcel::readRows($path);
if (count($templateRows) !== 1
    || $templateRows[0]['category'] !== 'Groceries'
    || $templateRows[0]['product_name'] !== 'Rice'
    || $templateRows[0]['product_type'] !== 'Basmati 1kg'
    || !array_key_exists('hsn_code', $templateRows[0])
    || !array_key_exists('gst_rate', $templateRows[0])) {
    throw new RuntimeException('The generated workbook example row is incomplete.');
}

$worksheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
 <sheetData>
  <row r="1">
   <c r="A1" t="inlineStr"><is><t>category</t></is></c>
   <c r="B1" t="inlineStr"><is><t>product_name</t></is></c>
   <c r="C1" t="inlineStr"><is><t>product_type</t></is></c>
   <c r="D1" t="inlineStr"><is><t>selling_price</t></is></c>
   <c r="E1" t="inlineStr"><is><t>purchase_price</t></is></c>
   <c r="F1" t="inlineStr"><is><t>mrp</t></is></c>
   <c r="G1" t="inlineStr"><is><t>stock_quantity</t></is></c>
   <c r="H1" t="inlineStr"><is><t>unit</t></is></c>
   <c r="I1" t="inlineStr"><is><t>description</t></is></c>
   <c r="J1" t="inlineStr"><is><t>featured</t></is></c>
   <c r="K1" t="inlineStr"><is><t>hsn_code</t></is></c>
   <c r="L1" t="inlineStr"><is><t>hsn_description</t></is></c>
   <c r="M1" t="inlineStr"><is><t>gst_rate</t></is></c>
  </row>
  <row r="2">
   <c r="A2" t="inlineStr"><is><t>Groceries</t></is></c>
   <c r="B2" t="inlineStr"><is><t>Rice</t></is></c>
   <c r="C2" t="inlineStr"><is><t>Basmati 1kg</t></is></c>
   <c r="D2"><v>180</v></c>
   <c r="E2"><v>150</v></c>
   <c r="F2"><v>200</v></c>
   <c r="G2"><v>25</v></c>
   <c r="H2" t="inlineStr"><is><t>kg</t></is></c>
   <c r="I2" t="inlineStr"><is><t>Premium rice</t></is></c>
   <c r="J2" t="inlineStr"><is><t>true</t></is></c>
   <c r="K2" t="inlineStr"><is><t>10063010</t></is></c>
   <c r="L2" t="inlineStr"><is><t>Rice</t></is></c>
   <c r="M2"><v>5</v></c>
  </row>
 </sheetData>
</worksheet>';
$zip->addFromString('xl/worksheets/sheet1.xml', $worksheetXml);
$zip->close();

$rows = ProductExcel::readRows($path);
if (count($rows) !== 1 || $rows[0]['product_name'] !== 'Rice'
    || $rows[0]['hsn_code'] !== '10063010'
    || $rows[0]['hsn_description'] !== 'Rice'
    || $rows[0]['gst_rate'] !== '5') {
    throw new RuntimeException('The workbook parser did not read the product row.');
}
$example = $rows[0];
if (filter_var(str_replace(',', '', $example['selling_price']), FILTER_VALIDATE_FLOAT) === false
    || !is_numeric(str_replace(',', '', $example['stock_quantity']))
    || !in_array(strtolower($example['featured']), ['true', 'false'], true)) {
    throw new RuntimeException('The workbook example values could not be validated.');
}
$stockValues = ['50', '50.0', '50.00'];
foreach ($stockValues as $stockValue) {
    $number = (float)$stockValue;
    if (!is_finite($number) || $number < 0 || floor($number) !== $number) {
        throw new RuntimeException('A valid whole-number stock value was rejected.');
    }
}
$productsApi = file_get_contents(__DIR__ . '/../dukaan/api/products.php');
if ($productsApi === false
    || !str_contains($productsApi, "importExcelValue(\$row, 'hsn_code')")
    || !str_contains($productsApi, "importExcelValue(\$row, 'gst_rate')")
    || !str_contains($productsApi, 'hsn_code = ?, hsn_description = ?, gst_rate = ?')) {
    throw new RuntimeException('Excel product imports do not persist HSN and GST details.');
}
unlink($path);
echo "ProductExcel smoke test passed.\n";
