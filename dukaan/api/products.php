<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function fetchShopProduct(PDO $pdo, int $productId, int $shopId, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, catalog_product_id, name, category, product_type, price, purchase_price, compare_at_price,
                stock_quantity, unit, description, images, is_featured, is_active
         FROM products WHERE id = ? AND shop_id = ? AND user_id = ?'
    );
    $stmt->execute([$productId, $shopId, $userId]);
    return $stmt->fetch() ?: null;
}

if (empty($_SESSION['user_id'])) {
    respond(401, ['success' => false, 'message' => 'Please sign in to manage products.']);
}

require_once __DIR__ . '/../../src/Auth.php';

try {
    $auth = new Auth();
    $pdo = $auth->getDbConnection();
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

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = $_GET['action'] ?? 'list';
        if ($action === 'options') {
            $categories = $pdo->query('SELECT id, name FROM product_categories ORDER BY LOWER(name)')->fetchAll();
            respond(200, ['success' => true, 'categories' => $categories]);
        }
        if ($action === 'types') {
            $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$categoryId || $categoryId < 1) {
                respond(422, ['success' => false, 'message' => 'Choose a valid category to load product types.']);
            }
            $typesStmt = $pdo->prepare(
                'SELECT name FROM (
                    SELECT DISTINCT BTRIM(product_type) AS name
                    FROM products
                    WHERE category_id = ?
                      AND NULLIF(BTRIM(product_type), \'\') IS NOT NULL
                 ) AS product_type_options
                 ORDER BY LOWER(name)'
            );
            $typesStmt->execute([$categoryId]);
            $types = $typesStmt->fetchAll();
            respond(200, ['success' => true, 'types' => $types]);
        }
        if ($action === 'products') {
            $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT);
            $searchInput = $_GET['search'] ?? '';
            if (!is_string($searchInput)) {
                respond(422, ['success' => false, 'message' => 'Choose a valid category and search term.']);
            }
            $search = trim($searchInput);
            if (!$categoryId || strlen($search) > 100) {
                respond(422, ['success' => false, 'message' => 'Choose a valid category and search term.']);
            }

            $catalogStmt = $pdo->prepare(
                'SELECT id, name, category_id
                 FROM product_catalog
                 WHERE category_id = ?
                   AND (? = \'\' OR STRPOS(LOWER(name), LOWER(?)) > 0)
                 ORDER BY LOWER(name)
                 LIMIT 101'
            );
            $catalogStmt->execute([$categoryId, $search, $search]);
            $catalog = $catalogStmt->fetchAll();
            $hasMore = count($catalog) > 100;
            if ($hasMore) {
                array_pop($catalog);
            }
            respond(200, ['success' => true, 'catalog' => $catalog, 'has_more' => $hasMore]);
        }
        if ($action !== 'list') {
            respond(400, ['success' => false, 'message' => 'Unsupported product request.']);
        }
        $productsStmt = $pdo->prepare(
            'SELECT id, catalog_product_id, name, category, product_type, price, purchase_price, compare_at_price,
                    stock_quantity, unit, description, images, is_featured, is_active
             FROM products WHERE shop_id = ? AND user_id = ? AND is_active = TRUE
             ORDER BY created_at DESC, id DESC'
        );
        $productsStmt->execute([(int)$shopId, $userId]);

        respond(200, ['success' => true, 'products' => $productsStmt->fetchAll()]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    $action = $_POST['action'] ?? 'save';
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
    if ($action !== 'save') {
        respond(400, ['success' => false, 'message' => 'Unsupported product action.']);
    }

    $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
    $categoryName = trim((string)($_POST['category_name'] ?? ''));
    $catalogProductId = filter_var($_POST['catalog_product_id'] ?? null, FILTER_VALIDATE_INT);
    $productName = trim((string)($_POST['product_name'] ?? ''));
    $productType = trim((string)($_POST['product_type'] ?? ''));
    $price = filter_var($_POST['product_price'] ?? null, FILTER_VALIDATE_FLOAT);
    $purchasePriceInput = trim((string)($_POST['purchase_price'] ?? ''));
    $purchasePrice = $purchasePriceInput === '' ? null : filter_var($purchasePriceInput, FILTER_VALIDATE_FLOAT);
    $mrpInput = trim((string)($_POST['product_mrp'] ?? ''));
    $mrp = $mrpInput === '' ? null : filter_var($mrpInput, FILTER_VALIDATE_FLOAT);
    $stock = filter_var($_POST['product_stock'] ?? null, FILTER_VALIDATE_INT);
    $unit = trim((string)($_POST['product_unit'] ?? 'pcs'));
    $description = trim((string)($_POST['product_description'] ?? ''));
    $imageUrls = $_POST['product_image_urls'] ?? (isset($_POST['product_image_url']) ? [$_POST['product_image_url']] : []);
    $productIdInput = trim((string)($_POST['product_id'] ?? ''));
    $productId = $productIdInput === '' ? null : filter_var($productIdInput, FILTER_VALIDATE_INT);
    $featuredInput = $_POST['is_featured'] ?? null;
    $isFeatured = $featuredInput === null
        ? null
        : filter_var($featuredInput, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

    if ($productIdInput !== '' && (!$productId || $productId < 1)) {
        respond(422, ['success' => false, 'message' => 'Invalid product selected for editing.']);
    }
    if ($featuredInput !== null && $isFeatured === null) {
        respond(422, ['success' => false, 'message' => 'Choose a valid featured product option.']);
    }
    if ($productId === null && $isFeatured !== true) {
        respond(422, ['success' => false, 'message' => 'Mark the new product as featured to save it.']);
    }

    if ($productId === null) {
        if ((!$categoryId && $categoryName === '') || ($categoryId && $categoryName !== '')) {
            respond(422, ['success' => false, 'message' => 'Select an existing category or enter a new category.']);
        }
        if ((!$catalogProductId && $productName === '') || ($catalogProductId && $productName !== '')) {
            respond(422, ['success' => false, 'message' => 'Select an existing product or enter a new product name.']);
        }
    }
    if ($price === false || $price < 0 || $stock === false || $stock < 0
        || ($mrpInput !== '' && ($mrp === false || $mrp < 0))
        || ($purchasePriceInput !== '' && ($purchasePrice === false || $purchasePrice < 0))) {
        respond(422, ['success' => false, 'message' => 'Enter valid selling price, purchase price, MRP, and stock values.']);
    }
    if ($unit === '' || strlen($unit) > 30 || $productType === '' || strlen($productType) > 255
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
        $parts = parse_url($imageUrl);
        $host = strtolower($parts['host'] ?? '');
        $validHosts = ['drive.google.com', 'drive.usercontent.google.com'];
        if (($parts['scheme'] ?? '') !== 'https' || !in_array($host, $validHosts, true)) {
            respond(422, ['success' => false, 'message' => 'Use public Google Drive file links for product images.']);
        }
        $driveFileId = null;
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        if (preg_match('~/(?:file/)?d/([A-Za-z0-9_-]+)~', $parts['path'] ?? '', $matches)) {
            $driveFileId = $matches[1];
        } else {
            if (isset($query['id']) && is_string($query['id']) && preg_match('/^[A-Za-z0-9_-]+$/', $query['id'])) {
                $driveFileId = $query['id'];
            }
        }
        if (!$driveFileId) {
            respond(422, ['success' => false, 'message' => 'Could not find a Google Drive file ID in one of the image links.']);
        }
        $resourceKey = $query['resourcekey'] ?? '';
        if (!is_string($resourceKey) || ($resourceKey !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $resourceKey))) {
            respond(422, ['success' => false, 'message' => 'The Google Drive resource key in an image link is invalid.']);
        }
        $imageParameters = ['id' => $driveFileId, 'sz' => 'w1000'];
        if ($resourceKey !== '') {
            $imageParameters['resourcekey'] = $resourceKey;
        }
        $driveImages[] = 'https://drive.google.com/thumbnail?' . http_build_query($imageParameters);
    }
    $driveImages = array_values(array_unique($driveImages));
    $images = json_encode($driveImages, JSON_THROW_ON_ERROR);

    $pdo->beginTransaction();

    if ($productId !== null) {
        $updateProduct = $pdo->prepare(
            'UPDATE products SET
                product_type = ?, description = ?, price = ?, purchase_price = ?, compare_at_price = ?, stock_quantity = ?,
                unit = ?, images = CAST(? AS JSONB),
                is_featured = COALESCE(CAST(? AS BOOLEAN), is_featured), updated_at = NOW()
             WHERE id = ? AND shop_id = ? AND user_id = ? AND is_active = TRUE'
        );
        $updateProduct->execute([
            $productType,
            $description,
            $price,
            $purchasePrice,
            $mrp,
            $stock,
            $unit,
            $images,
            $isFeatured === null ? null : ($isFeatured ? 'true' : 'false'),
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

    if ($catalogProductId) {
        $catalogStmt = $pdo->prepare(
            'SELECT p.id, p.name, p.category_id, c.name AS category
             FROM product_catalog p JOIN product_categories c ON c.id = p.category_id
             WHERE p.id = ?'
        );
        $catalogStmt->execute([$catalogProductId]);
        $catalogProduct = $catalogStmt->fetch();
        if (!$catalogProduct || (int)$catalogProduct['category_id'] !== (int)$category['id']) {
            $pdo->rollBack();
            respond(422, ['success' => false, 'message' => 'Select a product from the chosen category.']);
        }
    } else {
        $insertCatalog = $pdo->prepare(
            'INSERT INTO product_catalog (category_id, name) VALUES (?, ?) ON CONFLICT DO NOTHING'
        );
        $insertCatalog->execute([(int)$category['id'], $productName]);
        $catalogStmt = $pdo->prepare(
            'SELECT id, name, category_id FROM product_catalog WHERE category_id = ? AND LOWER(name) = LOWER(?)'
        );
        $catalogStmt->execute([(int)$category['id'], $productName]);
        $catalogProduct = $catalogStmt->fetch();
    }
    if (!$catalogProduct) {
        $pdo->rollBack();
        respond(500, ['success' => false, 'message' => 'The product could not be added to the catalog. Please try again.']);
    }

    $variantKey = implode(':', [
        (int)$shopId,
        (int)$catalogProduct['id'],
        strtolower($productType),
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
        $productType,
    ]);
    $existingProductId = $existingProductStmt->fetchColumn();

    if ($existingProductId !== false) {
        $saveProduct = $pdo->prepare(
            'UPDATE products SET
                category_id = ?, name = ?, category = ?, product_type = ?, description = ?,
                price = ?, purchase_price = ?, compare_at_price = ?, stock_quantity = ?, unit = ?,
                images = CASE WHEN CAST(? AS JSONB) = \'[]\'::jsonb THEN images ELSE CAST(? AS JSONB) END,
                is_featured = CAST(? AS BOOLEAN), is_active = TRUE, updated_at = NOW()
             WHERE id = ? AND shop_id = ? AND user_id = ?
             RETURNING id'
        );
        $saveProduct->execute([
            (int)$category['id'],
            $catalogProduct['name'],
            $category['name'],
            $productType,
            $description,
            $price,
            $purchasePrice,
            $mrp,
            $stock,
            $unit,
            $images,
            $images,
            $isFeatured ? 'true' : 'false',
            (int)$existingProductId,
            (int)$shopId,
            $userId,
        ]);
    } else {
        $saveProduct = $pdo->prepare(
            'INSERT INTO products (
                shop_id, user_id, catalog_product_id, category_id, name, category, product_type,
                description, price, purchase_price, compare_at_price, stock_quantity, unit, images, is_featured
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS JSONB), CAST(? AS BOOLEAN))
             RETURNING id'
        );
        $saveProduct->execute([
            (int)$shopId,
            $userId,
            (int)$catalogProduct['id'],
            (int)$category['id'],
            $catalogProduct['name'],
            $category['name'],
            $productType,
            $description,
            $price,
            $purchasePrice,
            $mrp,
            $stock,
            $unit,
            $images,
            $isFeatured ? 'true' : 'false',
        ]);
    }

    $savedProductId = $saveProduct->fetchColumn();
    if ($savedProductId === false || (int)$savedProductId < 1) {
        throw new RuntimeException('Product upsert did not return a product ID.');
    }
    if (!$pdo->commit()) {
        throw new RuntimeException('Product save transaction was not committed.');
    }
    $savedProduct = fetchShopProduct($pdo, (int)$savedProductId, (int)$shopId, $userId);
    if ($savedProduct === null) {
        throw new RuntimeException('Saved product could not be verified after commit.');
    }

    respond(200, ['success' => true, 'message' => 'Product saved to this store.', 'product' => $savedProduct]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Product API error: ' . $e->getMessage());
    respond(500, ['success' => false, 'message' => 'Unable to save or load products. Confirm the products SQL script has been run, then try again.']);
}
