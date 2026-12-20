<?php
require_once __DIR__ . '/../../src/ShopSession.php';
ShopSession::start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../src/GoogleDriveFileLink.php';
require_once __DIR__ . '/../../src/CustomerInvoiceSchema.php';

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function fetchShopProduct(PDO $pdo, int $productId, int $shopId, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT p.id, p.catalog_product_id, p.category_id, p.product_type_id,
                p.name, p.category, p.product_type, p.variant_attributes,
                pt.name AS base_product_type,
                p.price, p.packaging_charge_enabled, p.packaging_charge,
                p.purchase_price, p.compare_at_price,
                p.stock_quantity, p.unit, p.description, p.images,
                p.hsn_code, p.hsn_description, p.gst_rate,
                p.return_replacement_policy, p.return_replacement_window_days,
                p.is_featured, p.is_active
         FROM products p
         LEFT JOIN product_types pt ON pt.id = p.product_type_id
         WHERE p.id = ? AND p.shop_id = ? AND p.user_id = ?'
    );
    $stmt->execute([$productId, $shopId, $userId]);
    return $stmt->fetch() ?: null;
}

function importExcelBoolean(string $value): ?bool
{
    $normalized = strtolower(trim($value));
    if ($normalized === '') {
        return false;
    }
    if (in_array($normalized, ['1', 'true', 'yes', 'y'], true)) {
        return true;
    }
    if (in_array($normalized, ['0', 'false', 'no', 'n'], true)) {
        return false;
    }
    return null;
}

function importExcelValue(array $row, string $key): string
{
    return trim((string)($row[$key] ?? ''));
}

function normalizeSubmittedVariants(
    ?string $variantsJson,
    array $legacyValues,
    string $categoryName,
    string $baseProductType
): array {
    if ($variantsJson !== null && trim($variantsJson) !== '') {
        try {
            $variants = json_decode($variantsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The product variants are invalid.');
        }
        if (!is_array($variants) || $variants === []) {
            throw new InvalidArgumentException('Add at least one product variant.');
        }
    } else {
        $variants = [$legacyValues];
    }
    if (count($variants) > 50) {
        throw new InvalidArgumentException('Add no more than 50 variants for one product.');
    }

    $normalized = [];
    $variantLabels = [];
    foreach ($variants as $index => $variant) {
        if (!is_array($variant)) {
            throw new InvalidArgumentException('Variant ' . ($index + 1) . ' is invalid.');
        }
        $attributes = $variant['attributes'] ?? [];
        if (!is_array($attributes)) {
            throw new InvalidArgumentException('Variant ' . ($index + 1) . ' has invalid attributes.');
        }
        if (ProductCategoryConfig::hasVariantFields($categoryName)) {
            $attributes = ProductCategoryConfig::validate($categoryName, $attributes);
            $variantLabel = ProductCategoryConfig::productType($categoryName, $attributes);
            $productType = trim($baseProductType . ($variantLabel !== '' ? ' · ' . $variantLabel : ''));
        } else {
            $productType = trim($baseProductType !== '' ? $baseProductType : (string)($variant['product_type'] ?? ''));
        }
        if ($productType === '' || strlen($productType) > 255) {
            throw new InvalidArgumentException('Enter a valid product type for variant ' . ($index + 1) . '.');
        }
        $price = filter_var($variant['price'] ?? null, FILTER_VALIDATE_FLOAT);
        $purchasePriceInput = trim((string)($variant['purchase_price'] ?? ''));
        $purchasePrice = $purchasePriceInput === ''
            ? null
            : filter_var($purchasePriceInput, FILTER_VALIDATE_FLOAT);
        $mrpInput = trim((string)($variant['compare_at_price'] ?? ''));
        $mrp = $mrpInput === '' ? null : filter_var($mrpInput, FILTER_VALIDATE_FLOAT);
        $packagingEnabled = filter_var(
            $variant['packaging_charge_enabled'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
        $packagingChargeInput = trim((string)($variant['packaging_charge'] ?? ''));
        $packagingCharge = $packagingEnabled
            ? filter_var($packagingChargeInput, FILTER_VALIDATE_FLOAT)
            : 0.0;
        $stock = filter_var($variant['stock_quantity'] ?? null, FILTER_VALIDATE_INT);
        $unit = trim((string)($variant['unit'] ?? 'pcs'));
        if ($price === false || $price < 0
            || ($purchasePriceInput !== '' && ($purchasePrice === false || $purchasePrice < 0))
            || ($mrpInput !== '' && ($mrp === false || $mrp < 0))
            || $packagingEnabled === null
            || ($packagingEnabled && (
                $packagingCharge === false
                || !is_finite((float)$packagingCharge)
                || $packagingCharge < 0.01
                || $packagingCharge > 99999999.99
            ))
            || $stock === false || $stock < 0
            || $unit === '' || strlen($unit) > 30) {
            throw new InvalidArgumentException('Enter valid price, stock, and unit values for variant ' . ($index + 1) . '.');
        }
        $label = strtolower(trim($productType));
        if (isset($variantLabels[$label])) {
            throw new InvalidArgumentException('Each variant must have a unique combination of attributes.');
        }
        $variantLabels[$label] = true;
        $normalized[] = [
            'attributes' => $attributes,
            'product_type' => $productType,
            'price' => (float)$price,
            'packaging_charge_enabled' => $packagingEnabled,
            'packaging_charge' => $packagingCharge === false ? 0.0 : (float)$packagingCharge,
            'purchase_price' => $purchasePrice === false ? null : (float)$purchasePrice,
            'compare_at_price' => $mrp === false ? null : (float)$mrp,
            'stock_quantity' => (int)$stock,
            'unit' => $unit,
        ];
    }
    return $normalized;
}

function importExcelNumber(string $value): float|false
{
    if ($value === '') {
        return false;
    }
    $normalized = str_replace(',', '', $value);
    return filter_var($normalized, FILTER_VALIDATE_FLOAT);
}

function importExcelInteger(string $value): int|false
{
    if ($value === '') {
        return false;
    }
    $normalized = str_replace(',', '', $value);
    if (!is_numeric($normalized)) {
        return false;
    }
    $number = (float)$normalized;
    if (!is_finite($number) || $number < 0 || floor($number) !== $number) {
        return false;
    }
    if ($number > PHP_INT_MAX) {
        return false;
    }
    return (int)$number;
}

if (empty($_SESSION['user_id'])) {
    respond(401, ['success' => false, 'message' => 'Please sign in to manage products.']);
}

require_once __DIR__ . '/../../src/Auth.php';
require_once __DIR__ . '/../../src/ProductExcel.php';
require_once __DIR__ . '/../../src/ProductCategoryConfig.php';

try {
    $auth = new Auth();
    $pdo = $auth->getDbConnection();
    CustomerInvoiceSchema::ensureSellerProductSchema($pdo);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $productTypeColumnStmt = $pdo->prepare(
        'SELECT EXISTS (
            SELECT 1
            FROM information_schema.columns
            WHERE table_schema = current_schema()
              AND table_name = \'products\'
              AND column_name = \'product_type\'
        )'
    );
    $productTypeColumnStmt->execute();
    if (!$productTypeColumnStmt->fetchColumn()) {
        respond(503, [
            'success' => false,
            'message' => 'The products.product_type column is missing. Run database/add_product_type_to_products.sql, then retry.',
        ]);
    }
    $packagingColumnsStmt = $pdo->query(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = current_schema()
           AND table_name = \'products\'
           AND column_name IN (\'packaging_charge_enabled\', \'packaging_charge\')'
    );
    if ((int)$packagingColumnsStmt->fetchColumn() !== 2) {
        respond(503, [
            'success' => false,
            'message' => 'Product packaging charge columns are missing. Run database/product_packaging_charges.sql, then retry.',
        ]);
    }

    $userId = (int)$_SESSION['user_id'];
    $shopId = filter_var($_SESSION['current_shop_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$shopId) {
        $shopStmt = $pdo->prepare('SELECT id FROM shops WHERE user_id = ? AND is_active = TRUE ORDER BY created_at ASC LIMIT 1');
        $shopStmt->execute([$userId]);
        $shopId = $shopStmt->fetchColumn();
        if ($shopId) {
            $_SESSION['current_shop_id'] = (int)$shopId;
        }
    }

    if (!$shopId) {
        respond(400, ['success' => false, 'message' => 'Create or select a store before managing products.']);
    }

    $shopStmt = $pdo->prepare('SELECT id FROM shops WHERE id = ? AND user_id = ? AND is_active = TRUE');
    $shopStmt->execute([(int)$shopId, $userId]);
    if (!$shopStmt->fetchColumn()) {
        respond(403, ['success' => false, 'message' => 'The selected store is not available to your account.']);
    }
    $shopTaxStatement = $pdo->prepare(
        'SELECT gst_registration_type FROM shops WHERE id = ? AND user_id = ?'
    );
    $shopTaxStatement->execute([(int)$shopId, $userId]);
    $shopGstRegistrationType = (string)$shopTaxStatement->fetchColumn();

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = $_GET['action'] ?? 'list';
        if ($action === 'template') {
            $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$categoryId || $categoryId < 1) {
                respond(422, ['success' => false, 'message' => 'Choose a category before downloading the Excel template.']);
            }
            $templatePath = ProductExcel::createTemplate($pdo, (int)$categoryId);
            $categoryStatement = $pdo->prepare('SELECT name FROM product_categories WHERE id = ?');
            $categoryStatement->execute([(int)$categoryId]);
            $categoryName = (string)$categoryStatement->fetchColumn();
            $safeCategoryName = preg_replace('/[^A-Za-z0-9_-]+/', '-', $categoryName) ?: 'category';
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="buddydukaan-' . strtolower($safeCategoryName) . '-product-template.xlsx"');
            header('Content-Length: ' . filesize($templatePath));
            header('Cache-Control: private, no-store');
            readfile($templatePath);
            unlink($templatePath);
            exit;
        }
        if ($action === 'options') {
            $categories = $pdo->query(
                'SELECT id, name FROM product_categories ORDER BY LOWER(name)'
            )->fetchAll();
            foreach ($categories as &$category) {
                $category['variant_fields'] = ProductCategoryConfig::fields((string)$category['name']);
            }
            unset($category);
            respond(200, ['success' => true, 'categories' => $categories]);
        }
        if ($action === 'types') {
            $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$categoryId || $categoryId < 1) {
                respond(422, ['success' => false, 'message' => 'Choose a valid category to load product types.']);
            }
            $typesStmt = $pdo->prepare(
                'SELECT id, name
                 FROM product_types
                 WHERE product_category_id = ? AND is_active = TRUE
                 ORDER BY LOWER(name), id'
            );
            $typesStmt->execute([$categoryId]);
            $types = $typesStmt->fetchAll();
            respond(200, ['success' => true, 'types' => $types]);
        }
        if ($action === 'products') {
            $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
            $productTypeIdInput = trim((string)($_GET['product_type_id'] ?? ''));
            $productTypeId = $productTypeIdInput === ''
                ? null
                : filter_var($productTypeIdInput, FILTER_VALIDATE_INT);
            if ($productTypeId === false || ($productTypeId !== null && $productTypeId < 1)) {
                respond(422, ['success' => false, 'message' => 'Choose a valid product type.']);
            }
            $searchInput = $_GET['search'] ?? '';
            if (!is_string($searchInput)) {
                respond(422, ['success' => false, 'message' => 'Choose a valid category and search term.']);
            }
            $search = trim($searchInput);
            if (!$categoryId || strlen($search) > 100) {
                respond(422, ['success' => false, 'message' => 'Choose a valid category and search term.']);
            }

            $catalogStmt = $pdo->prepare(
                'SELECT id, name, product_category_id, product_type_id
                 FROM product_catalog
                 WHERE product_category_id = ?
                   AND (? IS NULL OR product_type_id = ?)
                   AND (? = \'\' OR STRPOS(LOWER(name), LOWER(?)) > 0)
                 ORDER BY LOWER(name)
                 LIMIT 101'
            );
            $catalogStmt->execute([
                $categoryId,
                $productTypeId,
                $productTypeId,
                $search,
                $search,
            ]);
            $catalog = $catalogStmt->fetchAll();
            $hasMore = count($catalog) > 100;
            if ($hasMore) {
                array_pop($catalog);
            }
            respond(200, ['success' => true, 'catalog' => $catalog, 'has_more' => $hasMore]);
        }
        if ($action === 'variant_defaults') {
            $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
            $productTypeId = filter_var($_GET['product_type_id'] ?? null, FILTER_VALIDATE_INT);
            $catalogProductId = filter_var($_GET['catalog_product_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$categoryId || $categoryId < 1
                || !$productTypeId || $productTypeId < 1
                || !$catalogProductId || $catalogProductId < 1) {
                respond(422, ['success' => false, 'message' => 'Choose a category, product type, and product.']);
            }

            $catalogStmt = $pdo->prepare(
                'SELECT category.name
                 FROM product_catalog catalog
                 JOIN product_categories category ON category.id = catalog.product_category_id
                 WHERE catalog.id = ?
                   AND catalog.product_category_id = ?
                   AND catalog.product_type_id = ?'
            );
            $catalogStmt->execute([$catalogProductId, $categoryId, $productTypeId]);
            $categoryName = $catalogStmt->fetchColumn();
            if (!is_string($categoryName) || $categoryName === '') {
                respond(422, ['success' => false, 'message' => 'The selected product does not match this category and product type.']);
            }

            $fields = ProductCategoryConfig::fields($categoryName);
            if ($fields === []) {
                respond(200, ['success' => true, 'variants' => []]);
            }

            $variantStmt = $pdo->prepare(
                'SELECT p.variant_attributes
                 FROM products p
                 JOIN shops s ON s.id = p.shop_id
                 WHERE p.catalog_product_id = ?
                   AND p.category_id = ?
                   AND p.product_type_id = ?
                   AND p.is_active = TRUE
                   AND s.is_active = TRUE
                   AND s.is_online = TRUE
                 ORDER BY p.updated_at DESC, p.id DESC'
            );
            $variantStmt->execute([$catalogProductId, $categoryId, $productTypeId]);
            $variants = [];
            $seenAttributes = [];
            foreach ($variantStmt->fetchAll(PDO::FETCH_COLUMN) as $variantAttributesJson) {
                $storedAttributes = json_decode((string)$variantAttributesJson, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($storedAttributes)) {
                    continue;
                }

                $attributes = [];
                $hasRequiredAttributes = true;
                foreach ($fields as $field) {
                    $value = $storedAttributes[$field['key']] ?? '';
                    $value = is_scalar($value) ? trim((string)$value) : '';
                    if ($field['required'] && $value === '') {
                        $hasRequiredAttributes = false;
                    }
                    if ($value !== '') {
                        $attributes[$field['key']] = $value;
                    }
                }
                if (!$hasRequiredAttributes || $attributes === []) {
                    continue;
                }

                $attributesKey = json_encode(
                    $attributes,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                );
                if (isset($seenAttributes[$attributesKey])) {
                    continue;
                }
                $seenAttributes[$attributesKey] = true;
                $variants[] = ['attributes' => $attributes];
            }

            respond(200, ['success' => true, 'variants' => $variants]);
        }
        if ($action !== 'list') {
            respond(400, ['success' => false, 'message' => 'Unsupported product request.']);
        }
        $productsStmt = $pdo->prepare(
            'SELECT p.id, p.catalog_product_id, p.category_id, p.product_type_id,
                    p.name, p.category, p.product_type, p.variant_attributes,
                    pt.name AS base_product_type,
                    p.price, p.packaging_charge_enabled, p.packaging_charge,
                    p.purchase_price, p.compare_at_price,
                    p.stock_quantity, p.unit, p.description, p.images,
                    p.hsn_code, p.hsn_description, p.gst_rate,
                    p.return_replacement_policy, p.return_replacement_window_days,
                    p.is_featured, p.is_active
             FROM products p
             LEFT JOIN product_types pt ON pt.id = p.product_type_id
             WHERE p.shop_id = ? AND p.user_id = ? AND p.is_active = TRUE
             ORDER BY p.created_at DESC, p.id DESC'
        );
        $productsStmt->execute([(int)$shopId, $userId]);

        respond(200, ['success' => true, 'products' => $productsStmt->fetchAll()]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    $action = $_POST['action'] ?? 'save';
    if ($action === 'save_type') {
        $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
        $typeName = trim((string)($_POST['name'] ?? ''));
        if (!$categoryId || $categoryId < 1 || $typeName === '' || strlen($typeName) > 255) {
            respond(422, ['success' => false, 'message' => 'Choose a category and enter a valid product type.']);
        }

        $categoryStatement = $pdo->prepare(
            'SELECT id FROM product_categories WHERE id = ?'
        );
        $categoryStatement->execute([$categoryId]);
        if (!$categoryStatement->fetchColumn()) {
            respond(422, ['success' => false, 'message' => 'The selected category is no longer available.']);
        }

        $insertType = $pdo->prepare(
            'INSERT INTO product_types (product_category_id, name)
             SELECT ?, ?
             WHERE NOT EXISTS (
                 SELECT 1 FROM product_types
                 WHERE product_category_id = ? AND LOWER(name) = LOWER(?)
             )'
        );
        $insertType->execute([$categoryId, $typeName, $categoryId, $typeName]);
        $typeStatement = $pdo->prepare(
            'SELECT id, name FROM product_types
             WHERE product_category_id = ? AND LOWER(name) = LOWER(?)
             LIMIT 1'
        );
        $typeStatement->execute([$categoryId, $typeName]);
        $productType = $typeStatement->fetch();
        if (!$productType) {
            respond(500, ['success' => false, 'message' => 'The product type could not be saved.']);
        }

        respond(200, [
            'success' => true,
            'message' => 'Product type saved.',
            'product_type' => [
                'id' => (int)$productType['id'],
                'name' => (string)$productType['name'],
            ],
        ]);
    }
    if ($action === 'delete') {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$productId || $productId < 1) {
            respond(422, ['success' => false, 'message' => 'Select a valid product to delete.']);
        }

        $deleteProduct = $pdo->prepare(
            'UPDATE products SET is_active = FALSE, updated_at = NOW()
             WHERE id = ? AND shop_id = ? AND user_id = ? AND is_active = TRUE'
        );
        $deleteProduct->execute([$productId, (int)$shopId, $userId]);
        if ($deleteProduct->rowCount() === 0) {
            respond(404, ['success' => false, 'message' => 'This product is no longer available in the selected store.']);
        }
        respond(200, ['success' => true, 'message' => 'Product deleted from this store.']);
    }
    if ($action === 'import') {
        $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$categoryId || $categoryId < 1) {
            respond(422, ['success' => false, 'message' => 'Choose a category before importing the Excel file.']);
        }
        $categoryStatement = $pdo->prepare('SELECT id, name FROM product_categories WHERE id = ?');
        $categoryStatement->execute([(int)$categoryId]);
        $selectedCategory = $categoryStatement->fetch();
        if (!$selectedCategory) {
            respond(422, ['success' => false, 'message' => 'The selected category is no longer available.']);
        }
        $upload = $_FILES['xlsx_file'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            respond(422, ['success' => false, 'message' => 'Choose a valid Excel file to import.']);
        }
        $fileName = (string)($upload['name'] ?? '');
        $temporaryPath = (string)($upload['tmp_name'] ?? '');
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'xlsx'
            || !is_uploaded_file($temporaryPath)) {
            respond(422, ['success' => false, 'message' => 'Upload a .xlsx Excel file.']);
        }
        $fileSize = filesize($temporaryPath);
        if ($fileSize === false || $fileSize < 1 || $fileSize > 5 * 1024 * 1024) {
            respond(422, ['success' => false, 'message' => 'The Excel file must be between 1 byte and 5 MB.']);
        }
        $rows = ProductExcel::readRows($temporaryPath);

        $pdo->beginTransaction();
        $importedIds = [];
        foreach ($rows as $index => $row) {
            $lineNumber = $index + 2;
            $categoryName = importExcelValue($row, 'category');
            $productName = importExcelValue($row, 'product_name');
            $productType = importExcelValue($row, 'product_type');
            $unit = importExcelValue($row, 'unit');
            $sellingPrice = importExcelNumber(importExcelValue($row, 'selling_price'));
            $purchasePriceInput = importExcelValue($row, 'purchase_price');
            $purchasePrice = $purchasePriceInput === ''
                ? null
                : importExcelNumber($purchasePriceInput);
            $mrpInput = importExcelValue($row, 'mrp');
            $mrp = $mrpInput === '' ? null : importExcelNumber($mrpInput);
            $stock = importExcelInteger(importExcelValue($row, 'stock_quantity'));
            $featured = importExcelBoolean(importExcelValue($row, 'featured'));
            $hsnCode = importExcelValue($row, 'hsn_code');
            $hsnDescription = importExcelValue($row, 'hsn_description');
            $gstRateInput = importExcelValue($row, 'gst_rate');
            $gstRate = $gstRateInput === '' ? null : importExcelNumber($gstRateInput);

            $invalidField = null;
            if (strcasecmp($categoryName, (string)$selectedCategory['name']) !== 0) {
                $invalidField = 'category (must match the selected category)';
            } elseif (strlen($categoryName) > 100) {
                $invalidField = 'category';
            } elseif ($productName === '' || strlen($productName) > 255) {
                $invalidField = 'product_name';
            } elseif ($productType === '' || strlen($productType) > 255) {
                $invalidField = 'product_type';
            } elseif ($unit === '' || strlen($unit) > 30) {
                $invalidField = 'unit';
            } elseif ($sellingPrice === false || $sellingPrice < 0) {
                $invalidField = 'selling_price';
            } elseif ($purchasePriceInput !== '' && ($purchasePrice === false || $purchasePrice < 0)) {
                $invalidField = 'purchase_price';
            } elseif ($mrpInput !== '' && ($mrp === false || $mrp < 0)) {
                $invalidField = 'mrp';
            } elseif ($stock === false || $stock < 0) {
                $invalidField = 'stock_quantity';
            } elseif ($featured === null) {
                $invalidField = 'featured';
            } elseif (preg_match('/\A[0-9]{4}(?:[0-9]{2}){0,2}\z/', $hsnCode) !== 1) {
                $invalidField = 'hsn_code (enter a 4, 6, or 8 digit code)';
            } elseif (strlen($hsnDescription) > 255) {
                $invalidField = 'hsn_description';
            } elseif ($gstRateInput !== '' && ($gstRate === false || $gstRate < 0 || $gstRate > 100)) {
                $invalidField = 'gst_rate';
            } elseif ($shopGstRegistrationType === 'regular' && $gstRate === null) {
                $invalidField = 'gst_rate (required for regular GST stores)';
            }
            if ($invalidField !== null) {
                throw new InvalidArgumentException(
                    'Excel row ' . $lineNumber . ' has an invalid "' . $invalidField . '" value.'
                );
            }

            $category = $selectedCategory;
            $insertType = $pdo->prepare(
                'INSERT INTO product_types (product_category_id, name)
                 SELECT ?, ?
                 WHERE NOT EXISTS (
                     SELECT 1 FROM product_types
                     WHERE product_category_id = ? AND LOWER(name) = LOWER(?)
                 )'
            );
            $insertType->execute([
                (int)$category['id'],
                $productType,
                (int)$category['id'],
                $productType,
            ]);
            $typeStatement = $pdo->prepare(
                'SELECT id FROM product_types
                 WHERE product_category_id = ? AND LOWER(name) = LOWER(?)'
            );
            $typeStatement->execute([(int)$category['id'], $productType]);
            $productTypeId = $typeStatement->fetchColumn();
            if ($productTypeId === false) {
                throw new RuntimeException('An Excel product type could not be saved.');
            }

            $catalogStatement = $pdo->prepare(
                'INSERT INTO product_catalog (product_category_id, product_type_id, name)
                 SELECT ?, ?, ?
                 WHERE NOT EXISTS (
                     SELECT 1 FROM product_catalog
                     WHERE product_category_id = ? AND product_type_id = ? AND LOWER(name) = LOWER(?)
                 )'
            );
            $catalogStatement->execute([
                (int)$category['id'],
                (int)$productTypeId,
                $productName,
                (int)$category['id'],
                (int)$productTypeId,
                $productName,
            ]);
            $catalogStatement = $pdo->prepare(
                'SELECT id FROM product_catalog
                 WHERE product_category_id = ? AND product_type_id = ? AND LOWER(name) = LOWER(?)'
            );
            $catalogStatement->execute([
                (int)$category['id'],
                (int)$productTypeId,
                $productName,
            ]);
            $catalogProductId = $catalogStatement->fetchColumn();
            if ($catalogProductId === false) {
                throw new RuntimeException('An Excel product could not be added to the catalog.');
            }

            $variantKey = implode(':', [(int)$shopId, (int)$catalogProductId, strtolower($productType)]);
            $variantLock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $variantLock->execute([$variantKey]);
            $existingStatement = $pdo->prepare(
                'SELECT id FROM products
                 WHERE shop_id = ? AND user_id = ? AND catalog_product_id = ?
                   AND LOWER(product_type) = LOWER(?) AND is_active = TRUE
                 ORDER BY id ASC LIMIT 1'
            );
            $existingStatement->execute([
                (int)$shopId,
                $userId,
                (int)$catalogProductId,
                $productType,
            ]);
            $existingProductId = $existingStatement->fetchColumn();

            $description = importExcelValue($row, 'description');
            if ($existingProductId !== false) {
                $saveStatement = $pdo->prepare(
                    'UPDATE products SET
                        category_id = ?, product_type_id = ?, name = ?, category = ?, product_type = ?, description = ?,
                        price = ?, purchase_price = ?, compare_at_price = ?, stock_quantity = ?, unit = ?,
                        hsn_code = ?, hsn_description = ?, gst_rate = ?,
                        is_featured = ?, is_active = TRUE, updated_at = NOW()
                     WHERE id = ? AND shop_id = ? AND user_id = ?
                     RETURNING id'
                );
                $saveStatement->execute([
                    (int)$category['id'],
                    (int)$productTypeId,
                    $productName,
                    $category['name'],
                    $productType,
                    $description,
                    $sellingPrice,
                    $purchasePrice,
                    $mrp,
                    $stock,
                    $unit,
                    $hsnCode,
                    $hsnDescription !== '' ? $hsnDescription : null,
                    $gstRate === null ? null : (float)$gstRate,
                    $featured ? 'true' : 'false',
                    (int)$existingProductId,
                    (int)$shopId,
                    $userId,
                ]);
            } else {
                $saveStatement = $pdo->prepare(
                    'INSERT INTO products (
                        shop_id, user_id, catalog_product_id, category_id, product_type_id, name, category,
                        product_type, description, price, purchase_price, compare_at_price,
                        stock_quantity, unit, hsn_code, hsn_description, gst_rate, images, is_featured
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'[]\'::jsonb, ?)
                     RETURNING id'
                );
                $saveStatement->execute([
                    (int)$shopId,
                    $userId,
                    (int)$catalogProductId,
                    (int)$category['id'],
                    (int)$productTypeId,
                    $productName,
                    $category['name'],
                    $productType,
                    $description,
                    $sellingPrice,
                    $purchasePrice,
                    $mrp,
                    $stock,
                    $unit,
                    $hsnCode,
                    $hsnDescription !== '' ? $hsnDescription : null,
                    $gstRate === null ? null : (float)$gstRate,
                    $featured ? 'true' : 'false',
                ]);
            }
            $savedProductId = $saveStatement->fetchColumn();
            if ($savedProductId === false) {
                throw new RuntimeException('An Excel product could not be saved.');
            }
            $importedIds[] = (int)$savedProductId;
        }

        if (!$pdo->commit()) {
            throw new RuntimeException('Excel import transaction was not committed.');
        }
        respond(200, [
            'success' => true,
            'message' => count($importedIds) . ' product' . (count($importedIds) === 1 ? '' : 's') . ' imported from Excel.',
            'imported_count' => count($importedIds),
        ]);
    }
    if ($action !== 'save') {
        respond(400, ['success' => false, 'message' => 'Unsupported product action.']);
    }

    $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
    $categoryName = trim((string)($_POST['category_name'] ?? ''));
    $catalogProductId = filter_var($_POST['catalog_product_id'] ?? null, FILTER_VALIDATE_INT);
    $productTypeIdInput = trim((string)($_POST['product_type_id'] ?? ''));
    $productTypeId = $productTypeIdInput === ''
        ? null
        : filter_var($productTypeIdInput, FILTER_VALIDATE_INT);
    $newProductTypeName = trim((string)($_POST['new_product_type_name'] ?? $_POST['product_type'] ?? ''));
    $productName = trim((string)($_POST['product_name'] ?? ''));
    $productType = trim((string)($_POST['product_type'] ?? ''));
    $variantAttributesInput = trim((string)($_POST['variant_attributes'] ?? '{}'));
    $variantsInput = $_POST['variants'] ?? null;
    $legacyVariantMode = !is_string($variantsInput) || trim($variantsInput) === '';
    $price = filter_var($_POST['product_price'] ?? null, FILTER_VALIDATE_FLOAT);
    $purchasePriceInput = trim((string)($_POST['purchase_price'] ?? ''));
    $purchasePrice = $purchasePriceInput === '' ? null : filter_var($purchasePriceInput, FILTER_VALIDATE_FLOAT);
    $mrpInput = trim((string)($_POST['product_mrp'] ?? ''));
    $mrp = $mrpInput === '' ? null : filter_var($mrpInput, FILTER_VALIDATE_FLOAT);
    $stock = filter_var($_POST['product_stock'] ?? null, FILTER_VALIDATE_INT);
    $unit = trim((string)($_POST['product_unit'] ?? 'pcs'));
    $description = trim((string)($_POST['product_description'] ?? ''));
    $hsnCode = trim((string)($_POST['hsn_code'] ?? ''));
    $hsnDescription = trim((string)($_POST['hsn_description'] ?? ''));
    $gstRateInput = trim((string)($_POST['gst_rate'] ?? ''));
    $gstRate = $gstRateInput === '' ? null : filter_var($gstRateInput, FILTER_VALIDATE_FLOAT);
    $imageUrls = $_POST['product_image_urls'] ?? (isset($_POST['product_image_url']) ? [$_POST['product_image_url']] : []);
    $productIdInput = trim((string)($_POST['product_id'] ?? ''));
    $productId = $productIdInput === '' ? null : filter_var($productIdInput, FILTER_VALIDATE_INT);
    $featuredInput = $_POST['is_featured'] ?? null;
    $isFeatured = $featuredInput === null
        ? null
        : filter_var($featuredInput, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    $returnOptions = $_POST['return_replacement_options'] ?? null;
    if ($returnOptions !== null) {
        if (!is_array($returnOptions)) {
            respond(422, ['success' => false, 'message' => 'Choose valid return or replacement options.']);
        }
        foreach ($returnOptions as $returnOption) {
            if (!is_string($returnOption) || !in_array($returnOption, ['return', 'replacement'], true)) {
                respond(422, ['success' => false, 'message' => 'Choose valid return or replacement options.']);
            }
        }
        $returnOptions = array_values(array_unique($returnOptions));
        if (count($returnOptions) > 2) {
            respond(422, ['success' => false, 'message' => 'Choose valid return or replacement options.']);
        }
        sort($returnOptions);
        $returnPolicy = count($returnOptions) === 2
            ? 'both'
            : ($returnOptions[0] ?? 'none');
    } else {
        $returnPolicyInput = $_POST['return_replacement_policy'] ?? 'none';
        if (!is_string($returnPolicyInput)) {
            respond(422, ['success' => false, 'message' => 'Choose a valid return or replacement policy.']);
        }
        $returnPolicy = $returnPolicyInput;
    }
    $returnWindowInput = trim((string)($_POST['return_replacement_window_days'] ?? ''));
    $returnWindowDays = $returnWindowInput === ''
        ? null
        : filter_var($returnWindowInput, FILTER_VALIDATE_INT);

    if (!in_array($returnPolicy, ['return', 'replacement', 'both', 'none'], true)) {
        respond(422, ['success' => false, 'message' => 'Choose a valid return or replacement policy.']);
    }
    if ($returnPolicy === 'none') {
        $returnWindowDays = null;
    } elseif ($returnWindowDays === false || $returnWindowDays < 1 || $returnWindowDays > 2147483647) {
        respond(422, ['success' => false, 'message' => 'Enter a positive number of days for the return or replacement window.']);
    }

    if ($productTypeId === null && $newProductTypeName === '' && is_string($variantsInput)) {
        try {
            $submittedVariants = json_decode($variantsInput, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($submittedVariants) && isset($submittedVariants[0]['product_type'])) {
                $newProductTypeName = trim((string)$submittedVariants[0]['product_type']);
            }
        } catch (JsonException $exception) {
            respond(422, ['success' => false, 'message' => 'The product variants are invalid.']);
        }
    }

    if ($productIdInput !== '' && (!$productId || $productId < 1)) {
        respond(422, ['success' => false, 'message' => 'Invalid product selected for editing.']);
    }
    if ($productTypeId === false || ($productTypeId !== null && $productTypeId < 1)
        || ($productTypeId === null && $newProductTypeName === '')) {
        respond(422, ['success' => false, 'message' => 'Choose a valid product type.']);
    }
    if ($featuredInput !== null && $isFeatured === null) {
        respond(422, ['success' => false, 'message' => 'Choose a valid featured product option.']);
    }
    if (preg_match('/\A[0-9]{4}(?:[0-9]{2}){0,2}\z/', $hsnCode) !== 1
        || strlen($hsnDescription) > 255
        || ($gstRateInput !== '' && ($gstRate === false || $gstRate < 0 || $gstRate > 100))
        || ($shopGstRegistrationType === 'regular' && $gstRate === null)) {
        respond(422, [
            'success' => false,
            'message' => $shopGstRegistrationType === 'regular' && $gstRate === null
                ? 'Enter the applicable GST rate for this GST-registered store.'
                : 'Choose a valid 4, 6, or 8 digit HSN code and GST rate.',
        ]);
    }
    $gstRate = $gstRate === null ? null : (float)$gstRate;

    $variantAttributes = [];
    if ($variantAttributesInput !== '') {
        try {
            $decodedAttributes = json_decode($variantAttributesInput, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            respond(422, ['success' => false, 'message' => 'The product variant details are invalid.']);
        }
        if (!is_array($decodedAttributes)) {
            respond(422, ['success' => false, 'message' => 'The product variant details are invalid.']);
        }
        $variantAttributes = $decodedAttributes;
    }
    if ($productId === null && $isFeatured !== true) {
        respond(422, ['success' => false, 'message' => 'Mark the new product as featured to save it.']);
    }

    $categoryNameForVariants = $productId === null
        ? ($categoryId ? null : $categoryName)
        : null;
    $editingCategoryId = null;
    if ($productId !== null) {
        $productCategoryStatement = $pdo->prepare(
            'SELECT category, category_id FROM products
             WHERE id = ? AND shop_id = ? AND user_id = ?'
        );
        $productCategoryStatement->execute([$productId, (int)$shopId, $userId]);
        $productCategory = $productCategoryStatement->fetch();
        if (!$productCategory) {
            respond(404, ['success' => false, 'message' => 'This product is no longer available.']);
        }
        $categoryNameForVariants = (string)$productCategory['category'];
        $editingCategoryId = (int)$productCategory['category_id'];
    }
    if ($categoryId) {
        $categoryLookup = $pdo->prepare('SELECT name FROM product_categories WHERE id = ?');
        $categoryLookup->execute([$categoryId]);
        $categoryNameForVariants = (string)$categoryLookup->fetchColumn();
    }
    if ($legacyVariantMode
        && ProductCategoryConfig::hasVariantFields($categoryNameForVariants ?? '')) {
        $variantAttributes = ProductCategoryConfig::validate(
            $categoryNameForVariants,
            $variantAttributes
        );
        $configuredProductType = ProductCategoryConfig::productType(
            $categoryNameForVariants,
            $variantAttributes
        );
        if ($configuredProductType === '') {
            respond(422, ['success' => false, 'message' => 'Add the required variant details for this category.']);
        }
        $productType = $configuredProductType;
    } elseif ($legacyVariantMode) {
        $variantAttributes = [];
    }

    if ($productId === null) {
        if ((!$categoryId && $categoryName === '') || ($categoryId && $categoryName !== '')) {
            respond(422, ['success' => false, 'message' => 'Select an existing category or enter a new category.']);
        }
        if ((!$catalogProductId && $productName === '') || ($catalogProductId && $productName !== '')) {
            respond(422, ['success' => false, 'message' => 'Select an existing product or enter a new product name.']);
        }
    }
    if ($legacyVariantMode
        && ($price === false || $price < 0 || $stock === false || $stock < 0
            || ($mrpInput !== '' && ($mrp === false || $mrp < 0))
            || ($purchasePriceInput !== '' && ($purchasePrice === false || $purchasePrice < 0)))) {
        respond(422, ['success' => false, 'message' => 'Enter valid selling price, purchase price, MRP, and stock values.']);
    }
    if (($legacyVariantMode
            && ($unit === '' || strlen($unit) > 30 || $productType === '' || strlen($productType) > 255))
        || ($productId === null && (strlen($productName) > 255 || strlen($categoryName) > 100))) {
        respond(422, ['success' => false, 'message' => 'Enter a valid product type, product name, category, and unit.']);
    }

    if (!is_array($imageUrls) || count($imageUrls) > 10) {
        respond(422, ['success' => false, 'message' => 'Add no more than 10 product images.']);
    }

    $driveImages = [];
    foreach ($imageUrls as $imageUrl) {
        if (!is_string($imageUrl)) {
            respond(422, ['success' => false, 'message' => 'Each product image must be a Google Drive link.']);
        }
        $imageUrl = trim($imageUrl);
        if ($imageUrl === '') {
            continue;
        }
        try {
            $driveFile = GoogleDriveFileLink::parse($imageUrl, 'product_image');
        } catch (InvalidArgumentException $exception) {
            respond(422, ['success' => false, 'message' => $exception->getMessage()]);
        }
        $driveImages[] = GoogleDriveFileLink::thumbnailUrl(
            $driveFile['file_id'],
            $driveFile['resource_key']
        );
    }
    $driveImages = array_values(array_unique($driveImages));
    $images = json_encode($driveImages, JSON_THROW_ON_ERROR);

    $variants = normalizeSubmittedVariants(
        is_string($variantsInput) ? $variantsInput : null,
        [
            'attributes' => $variantAttributes,
            'product_type' => $productType,
            'price' => $_POST['product_price'] ?? null,
            'purchase_price' => $_POST['purchase_price'] ?? null,
            'compare_at_price' => $_POST['product_mrp'] ?? null,
            'stock_quantity' => $_POST['product_stock'] ?? null,
            'unit' => $_POST['product_unit'] ?? 'pcs',
        ],
        (string)$categoryNameForVariants,
        $productType
    );

    $pdo->beginTransaction();

    if ($productId !== null) {
        if (count($variants) !== 1) {
            $pdo->rollBack();
            respond(422, ['success' => false, 'message' => 'Edit one product variant at a time.']);
        }
        $variant = $variants[0];
        $existingCatalogStatement = $pdo->prepare(
            'SELECT catalog_product_id, name FROM products
             WHERE id = ? AND shop_id = ? AND user_id = ?'
        );
        $existingCatalogStatement->execute([$productId, (int)$shopId, $userId]);
        $existingCatalog = $existingCatalogStatement->fetch();
        if (!$existingCatalog) {
            $pdo->rollBack();
            respond(404, ['success' => false, 'message' => 'This product is no longer available.']);
        }
        $catalogLookup = $pdo->prepare(
            'SELECT id FROM product_catalog
             WHERE product_category_id = ? AND product_type_id = ? AND LOWER(name) = LOWER(?)'
        );
        $catalogLookup->execute([
            (int)$editingCategoryId,
            $productTypeId,
            (string)$existingCatalog['name'],
        ]);
        $targetCatalogProductId = $catalogLookup->fetchColumn();
        if ($targetCatalogProductId === false) {
            $insertCatalog = $pdo->prepare(
                'INSERT INTO product_catalog (product_category_id, product_type_id, name)
                 VALUES (?, ?, ?) RETURNING id'
            );
            $insertCatalog->execute([
                (int)$editingCategoryId,
                $productTypeId,
                (string)$existingCatalog['name'],
            ]);
            $targetCatalogProductId = $insertCatalog->fetchColumn();
        }
        if ($targetCatalogProductId === false) {
            $pdo->rollBack();
            respond(500, ['success' => false, 'message' => 'The product catalog entry could not be updated.']);
        }
        $updateProduct = $pdo->prepare(
            'UPDATE products SET
                catalog_product_id = ?, product_type_id = ?, product_type = ?, description = ?, price = ?, packaging_charge_enabled = ?, packaging_charge = ?, purchase_price = ?, compare_at_price = ?, stock_quantity = ?,
                unit = ?, hsn_code = ?, hsn_description = ?, gst_rate = ?,
                images = CAST(? AS JSONB), variant_attributes = CAST(? AS JSONB),
                is_featured = COALESCE(CAST(? AS BOOLEAN), is_featured),
                return_replacement_policy = ?, return_replacement_window_days = ?, updated_at = NOW()
             WHERE id = ? AND shop_id = ? AND user_id = ? AND is_active = TRUE'
        );
        $updateProduct->execute([
            (int)$targetCatalogProductId,
            $productTypeId,
            $variant['product_type'],
            $description,
            $variant['price'],
            $variant['packaging_charge_enabled'] ? 'true' : 'false',
            $variant['packaging_charge'],
            $variant['purchase_price'],
            $variant['compare_at_price'],
            $variant['stock_quantity'],
            $variant['unit'],
            $hsnCode,
            $hsnDescription !== '' ? $hsnDescription : null,
            $gstRate,
            $images,
            json_encode($variant['attributes'], JSON_THROW_ON_ERROR),
            $isFeatured === null ? null : ($isFeatured ? 'true' : 'false'),
            $returnPolicy,
            $returnWindowDays,
            $productId,
            (int)$shopId,
            $userId,
        ]);
        if ($updateProduct->rowCount() === 0) {
            $pdo->rollBack();
            respond(404, ['success' => false, 'message' => 'This product is no longer available in the selected store.']);
        }
        if (!$pdo->commit()) {
            throw new RuntimeException('Product update transaction was not committed.');
        }
        $updatedProduct = fetchShopProduct($pdo, (int)$productId, (int)$shopId, $userId);
        if ($updatedProduct === null) {
            throw new RuntimeException('Updated product could not be verified after commit.');
        }
        respond(200, ['success' => true, 'message' => 'Product updated.', 'product' => $updatedProduct]);
    }

    if ($categoryId) {
        $categoryStmt = $pdo->prepare('SELECT id, name FROM product_categories WHERE id = ?');
        $categoryStmt->execute([$categoryId]);
        $category = $categoryStmt->fetch();
        if (!$category) {
            $pdo->rollBack();
            respond(422, ['success' => false, 'message' => 'The selected category is no longer available.']);
        }
    } else {
        $insertCategory = $pdo->prepare('INSERT INTO product_categories (name) VALUES (?) ON CONFLICT DO NOTHING');
        $insertCategory->execute([$categoryName]);
        $categoryStmt = $pdo->prepare('SELECT id, name FROM product_categories WHERE LOWER(name) = LOWER(?)');
        $categoryStmt->execute([$categoryName]);
        $category = $categoryStmt->fetch();
    }
    if (!$category) {
        $pdo->rollBack();
        respond(500, ['success' => false, 'message' => 'The category could not be created. Please try again.']);
    }

    if ($productTypeId !== null) {
        $productTypeStatement = $pdo->prepare(
            'SELECT id, name FROM product_types
             WHERE id = ? AND product_category_id = ? AND is_active = TRUE'
        );
        $productTypeStatement->execute([$productTypeId, (int)$category['id']]);
        $selectedProductType = $productTypeStatement->fetch();
        if (!$selectedProductType) {
            $pdo->rollBack();
            respond(422, ['success' => false, 'message' => 'Select a product type from the chosen category.']);
        }
        $productType = (string)$selectedProductType['name'];
    } else {
        if (strlen($newProductTypeName) > 255) {
            $pdo->rollBack();
            respond(422, ['success' => false, 'message' => 'The product type is too long.']);
        }
        $insertType = $pdo->prepare(
            'INSERT INTO product_types (product_category_id, name)
             SELECT ?, ?
             WHERE NOT EXISTS (
                 SELECT 1 FROM product_types
                 WHERE product_category_id = ? AND LOWER(name) = LOWER(?)
             )'
        );
        $insertType->execute([
            (int)$category['id'],
            $newProductTypeName,
            (int)$category['id'],
            $newProductTypeName,
        ]);
        $typeStatement = $pdo->prepare(
            'SELECT id, name FROM product_types
             WHERE product_category_id = ? AND LOWER(name) = LOWER(?)'
        );
        $typeStatement->execute([(int)$category['id'], $newProductTypeName]);
        $selectedProductType = $typeStatement->fetch();
        if (!$selectedProductType) {
            $pdo->rollBack();
            respond(500, ['success' => false, 'message' => 'The product type could not be created.']);
        }
        $productTypeId = (int)$selectedProductType['id'];
        $productType = (string)$selectedProductType['name'];
    }

    if ($catalogProductId) {
        $catalogStmt = $pdo->prepare(
            'SELECT p.id, p.name, p.product_category_id, p.product_type_id, c.name AS category
             FROM product_catalog p JOIN product_categories c ON c.id = p.product_category_id
             WHERE p.id = ?'
        );
        $catalogStmt->execute([$catalogProductId]);
        $catalogProduct = $catalogStmt->fetch();
        if (!$catalogProduct
            || (int)$catalogProduct['product_category_id'] !== (int)$category['id']
            || ($productTypeId !== null
                && (int)$catalogProduct['product_type_id'] !== $productTypeId)) {
            $pdo->rollBack();
            respond(422, ['success' => false, 'message' => 'Select a product from the chosen category.']);
        }
    } else {
        $insertCatalog = $pdo->prepare(
            'INSERT INTO product_catalog (product_category_id, product_type_id, name)
             SELECT ?, ?, ?
             WHERE NOT EXISTS (
                 SELECT 1 FROM product_catalog
                 WHERE product_category_id = ? AND product_type_id = ? AND LOWER(name) = LOWER(?)
             )'
        );
        $insertCatalog->execute([
            (int)$category['id'],
            $productTypeId,
            $productName,
            (int)$category['id'],
            $productTypeId,
            $productName,
        ]);
        $catalogStmt = $pdo->prepare(
            'SELECT id, name, product_category_id, product_type_id
             FROM product_catalog
             WHERE product_category_id = ?
               AND product_type_id = ?
               AND LOWER(name) = LOWER(?)'
        );
        $catalogStmt->execute([(int)$category['id'], $productTypeId, $productName]);
        $catalogProduct = $catalogStmt->fetch();
    }
    if (!$catalogProduct) {
        $pdo->rollBack();
        respond(500, ['success' => false, 'message' => 'The product could not be added to the catalog. Please try again.']);
    }

    $savedProducts = [];
    foreach ($variants as $variant) {
        $variantKey = implode(':', [
            (int)$shopId,
            (int)$catalogProduct['id'],
            strtolower($variant['product_type']),
        ]);
        $variantLock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
        $variantLock->execute([$variantKey]);

        $existingProductStmt = $pdo->prepare(
            'SELECT id FROM products
             WHERE shop_id = ? AND user_id = ? AND catalog_product_id = ?
               AND LOWER(product_type) = LOWER(?) AND is_active = TRUE
             ORDER BY id ASC LIMIT 1'
        );
        $existingProductStmt->execute([
            (int)$shopId,
            $userId,
            (int)$catalogProduct['id'],
            $variant['product_type'],
        ]);
        $existingProductId = $existingProductStmt->fetchColumn();

        if ($existingProductId !== false) {
            $saveProduct = $pdo->prepare(
                'UPDATE products SET
                        category_id = ?, product_type_id = ?, name = ?, category = ?, product_type = ?, description = ?,
                    price = ?, packaging_charge_enabled = ?, packaging_charge = ?, purchase_price = ?, compare_at_price = ?, stock_quantity = ?, unit = ?,
                    hsn_code = ?, hsn_description = ?, gst_rate = ?,
                    images = CASE WHEN CAST(? AS JSONB) = \'[]\'::jsonb THEN images ELSE CAST(? AS JSONB) END,
                    variant_attributes = CAST(? AS JSONB),
                    is_featured = CAST(? AS BOOLEAN),
                    return_replacement_policy = ?, return_replacement_window_days = ?,
                    is_active = TRUE, updated_at = NOW()
                 WHERE id = ? AND shop_id = ? AND user_id = ?
                 RETURNING id'
            );
            $saveProduct->execute([
                (int)$category['id'],
                $productTypeId,
                $catalogProduct['name'],
                $category['name'],
                $variant['product_type'],
                $description,
                $variant['price'],
                $variant['packaging_charge_enabled'] ? 'true' : 'false',
                $variant['packaging_charge'],
                $variant['purchase_price'],
                $variant['compare_at_price'],
                $variant['stock_quantity'],
                $variant['unit'],
                $hsnCode,
                $hsnDescription !== '' ? $hsnDescription : null,
                $gstRate,
                $images,
                $images,
                json_encode($variant['attributes'], JSON_THROW_ON_ERROR),
                $isFeatured ? 'true' : 'false',
                $returnPolicy,
                $returnWindowDays,
                (int)$existingProductId,
                (int)$shopId,
                $userId,
            ]);
        } else {
            $saveProduct = $pdo->prepare(
                'INSERT INTO products (
                    shop_id, user_id, catalog_product_id, category_id, product_type_id, name, category, product_type,
                    description, price, packaging_charge_enabled, packaging_charge,
                    purchase_price, compare_at_price, stock_quantity, unit, hsn_code, hsn_description, gst_rate,
                        images, variant_attributes, is_featured,
                        return_replacement_policy, return_replacement_window_days
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                               CAST(? AS JSONB), CAST(? AS JSONB), CAST(? AS BOOLEAN), ?, ?)
                 RETURNING id'
            );
            $saveProduct->execute([
                (int)$shopId,
                $userId,
                (int)$catalogProduct['id'],
                (int)$category['id'],
                $productTypeId,
                $catalogProduct['name'],
                $category['name'],
                $variant['product_type'],
                $description,
                $variant['price'],
                $variant['packaging_charge_enabled'] ? 'true' : 'false',
                $variant['packaging_charge'],
                $variant['purchase_price'],
                $variant['compare_at_price'],
                $variant['stock_quantity'],
                $variant['unit'],
                $hsnCode,
                $hsnDescription !== '' ? $hsnDescription : null,
                $gstRate,
                $images,
                json_encode($variant['attributes'], JSON_THROW_ON_ERROR),
                $isFeatured ? 'true' : 'false',
                $returnPolicy,
                $returnWindowDays,
            ]);
        }
        $savedProductId = $saveProduct->fetchColumn();
        if ($savedProductId === false || (int)$savedProductId < 1) {
            throw new RuntimeException('A product variant could not be saved.');
        }
        $savedProducts[] = fetchShopProduct($pdo, (int)$savedProductId, (int)$shopId, $userId);
    }
    if (!$pdo->commit()) {
        throw new RuntimeException('Product save transaction was not committed.');
    }
    if (in_array(null, $savedProducts, true)) {
        throw new RuntimeException('Saved product variants could not be verified after commit.');
    }

    respond(200, [
        'success' => true,
        'message' => count($savedProducts) . ' variant' . (count($savedProducts) === 1 ? '' : 's') . ' saved to this store.',
        'product' => $savedProducts[0],
        'products' => $savedProducts,
    ]);
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(422, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Product API error: ' . $e->getMessage());
    respond(500, [
        'success' => false,
        'message' => 'Unable to save or load products: ' . $e->getMessage(),
    ]);
}
