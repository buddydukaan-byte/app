<?php
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';
require_once __DIR__ . '/../src/ShopBusinessDocuments.php';
require_once __DIR__ . '/../src/ShopAvailability.php';

$auth = new Auth();
$pdo = $auth->getDbConnection();
ShopThemeSettings::ensureSchema($pdo);
ShopBusinessDocuments::ensureSchema($pdo);

// Get slug from URL
$slug = $_GET['slug'] ?? '';

// If no slug in GET, try to get from PATH_INFO
if (empty($slug)) {
    $pathInfo = $_SERVER['PATH_INFO'] ?? '';
    $slug = trim($pathInfo, '/');
}

// Remove any trailing slashes
$slug = trim($slug, '/');

if (empty($slug)) {
    header('HTTP/1.0 404 Not Found');
    include __DIR__ . '/404.php';
    exit;
}

// Get shop by slug
$stmt = $pdo->prepare(
    'SELECT s.id, s.name, s.slug, s.category, s.city, s.state,
            s.address, s.pincode, s.latitude, s.longitude, s.phone, s.store_theme,
            s.business_documents, s.is_active, s.is_online,
            ' . ShopAvailability::presenceSql('s') . ' AS inbox_present
     FROM shops AS s
     WHERE s.slug = ?'
);
$stmt->execute([$slug]);
$shop = $stmt->fetch();

if (!$shop) {
    header('HTTP/1.0 404 Not Found');
    include __DIR__ . '/404.php';
    exit;
}

$storeActive = ShopAvailability::isAvailable($shop);
$storeStatusMessage = ShopAvailability::statusMessage($shop);
$storeAddressParts = array_filter(
    [
        trim((string)($shop['address'] ?? '')),
        trim((string)($shop['city'] ?? '')),
        trim((string)($shop['state'] ?? '')),
        trim((string)($shop['pincode'] ?? '')),
    ],
    static fn(string $part): bool => $part !== ''
);
$storeMapAddress = implode(', ', $storeAddressParts);
$storeLocationParts = array_filter(
    [
        trim((string)($shop['city'] ?? '')),
        trim((string)($shop['state'] ?? '')),
    ],
    static fn(string $part): bool => $part !== ''
);
$storeLocationLabel = implode(', ', $storeLocationParts);
$latitude = filter_var($shop['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
$longitude = filter_var($shop['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
$hasStoreCoordinates = $latitude !== false && $longitude !== false
    && $latitude >= -90 && $latitude <= 90
    && $longitude >= -180 && $longitude <= 180;
$storeMapQuery = $hasStoreCoordinates
    ? $latitude . ',' . $longitude
    : $storeMapAddress;
$storeMapUrl = $storeMapQuery !== ''
    ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($storeMapQuery)
    : null;
if ($storeLocationLabel === '' && $storeMapUrl !== null) {
    $storeLocationLabel = 'Store location';
} elseif ($storeLocationLabel === '') {
    $storeLocationLabel = 'Location unavailable';
}
$storePhone = trim((string)($shop['phone'] ?? ''));
$storePhoneDigits = preg_replace('/\D/', '', $storePhone) ?? '';
$storePhoneLink = str_starts_with($storePhone, '+')
    ? '+' . $storePhoneDigits
    : $storePhoneDigits;

// Get products for this shop
$stmt = $pdo->prepare(
    'SELECT p.*,
            COALESCE(NULLIF(BTRIM(pt.name), \'\'), NULLIF(BTRIM(p.product_type), \'\')) AS display_product_type
     FROM products AS p
     LEFT JOIN product_types AS pt ON pt.id = p.product_type_id
     WHERE p.shop_id = ? AND p.is_active = TRUE
     ORDER BY p.is_featured DESC, p.created_at DESC'
);
$stmt->execute([$shop['id']]);
$products = $stmt->fetchAll();

$productTypes = [];
$productTypeIndexes = [];
$productTypeProductIndexes = [];
foreach ($products as $product) {
    $productType = trim((string)($product['display_product_type'] ?? ''));
    if ($productType === '') {
        $productType = 'Other products';
    }
    $typeKey = strtolower($productType);
    if (!isset($productTypeIndexes[$typeKey])) {
        $productTypeIndexes[$typeKey] = count($productTypes);
        $productTypes[] = [
            'name' => $productType,
            'products' => [],
            'thumbnail' => '',
        ];
        $productTypeProductIndexes[] = [];
    }

    $typeIndex = $productTypeIndexes[$typeKey];
    $catalogProductId = (int)($product['catalog_product_id'] ?? 0);
    $catalogProductKey = $catalogProductId > 0
        ? 'catalog:' . $catalogProductId
        : 'product:' . (int)$product['id'];
    if (!isset($productTypeProductIndexes[$typeIndex][$catalogProductKey])) {
        $productTypeProductIndexes[$typeIndex][$catalogProductKey] = count($productTypes[$typeIndex]['products']);
        $productTypes[$typeIndex]['products'][] = ['variants' => []];
    }
    $productIndex = $productTypeProductIndexes[$typeIndex][$catalogProductKey];
    $productTypes[$typeIndex]['products'][$productIndex]['variants'][] = $product;

    if ($productTypes[$typeIndex]['thumbnail'] === '') {
        $images = json_decode((string)($product['images'] ?? '[]'), true);
        if (is_array($images)) {
            foreach ($images as $image) {
                if (is_string($image) && trim($image) !== '') {
                    $productTypes[$typeIndex]['thumbnail'] = trim($image);
                    break;
                }
            }
        }
    }
}

$storeTheme = ShopThemeSettings::getOrDefault(
    isset($shop['store_theme']) ? (string)$shop['store_theme'] : null
);
$publicBusinessDocuments = ShopBusinessDocuments::forPublicDisplay(
    (string)($shop['category'] ?? ''),
    $shop['business_documents'] ?? []
);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($storeTheme, ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= htmlspecialchars($shop['name']) ?> - Order online from your local store">
    <title><?= htmlspecialchars($shop['name']) ?> - BuddyDukaan</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #fafafa;
            --card: #ffffff;
            --text: #111827;
            --text-secondary: #475569;
            --text-muted: #94a3b8;
            --border: #e2e8f0;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-light: #eff6ff;
            --success: #16a34a;
            --success-bg: #f0fdf4;
            --warning: #d97706;
            --warning-bg: #fffbeb;
            --error: #dc2626;
            --error-bg: #fef2f2;
            --shadow: 0 1px 3px rgba(0,0,0,0.08), 0 1px 2px rgba(0,0,0,0.06);
            --shadow-lg: 0 10px 25px rgba(0,0,0,0.1), 0 4px 6px rgba(0,0,0,0.05);
            --radius: 12px;
            --radius-sm: 8px;
            --transition: 150ms ease;
        }

        [data-theme="ocean"] { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; }
        [data-theme="sunset"] { --primary: #ea580c; --primary-hover: #c2410c; --primary-light: #ffedd5; }
        [data-theme="forest"] { --primary: #16a34a; --primary-hover: #15803d; --primary-light: #dcfce7; }
        [data-theme="violet"] { --primary: #7c3aed; --primary-hover: #6d28d9; --primary-light: #f5f3ff; }
        [data-theme="rose"] { --primary: #e11d48; --primary-hover: #be123c; --primary-light: #fff1f2; }
        [data-theme="amber"] { --primary: #d97706; --primary-hover: #b45309; --primary-light: #fffbeb; }
        [data-theme="cyan"] { --primary: #0891b2; --primary-hover: #0e7490; --primary-light: #ecfeff; }
        [data-theme="indigo"] { --primary: #4f46e5; --primary-hover: #4338ca; --primary-light: #eef2ff; }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        html { -webkit-font-smoothing: antialiased; }
        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
            min-height: 100vh;
        }

        .skip-link {
            position: absolute; top: -100%; left: 50%; transform: translateX(-50%);
            background: var(--primary); color: white; padding: 12px 24px;
            border-radius: var(--radius-sm); z-index: 10000; text-decoration: none; font-weight: 600;
        }
        .skip-link:focus { top: 16px; }

        /* Header */
        .store-header {
            background: var(--card);
            border-bottom: 1px solid var(--border);
            padding: 16px 24px;
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .header-inner {
            max-width: 1200px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }

        .store-logo {
            display: flex;
            min-width: 0;
            flex: 1 1 auto;
            align-items: center;
            gap: 12px;
            text-decoration: none;
            color: var(--text);
        }

        .store-logo-mark {
            width: 44px; height: 44px; flex: 0 0 44px; border-radius: 12px;
            background: linear-gradient(135deg, var(--primary), var(--primary-hover));
            display: flex; align-items: center; justify-content: center; color: white; font-size: 1.25rem;
        }

        .store-logo-info { min-width: 0; }

        .store-logo-info h1 {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--text);
            line-height: 1.2;
        }

        .header-actions {
            display: flex;
            flex: 0 0 auto;
            align-items: center;
            gap: 12px;
        }

        .store-location-link {
            max-width: 190px;
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 7px;
            padding: 6px 8px;
            border-radius: 10px;
            color: var(--text-secondary);
            text-decoration: none;
        }
        .store-location-link:hover { background: var(--primary-light); color: var(--primary); }
        .store-location-link svg { width: 19px; height: 19px; flex: 0 0 auto; }
        .store-location-copy { min-width: 0; }
        .store-location-label { display: block; color: var(--text-muted); font-size: .65rem; }
        .store-location-value {
            display: block;
            overflow: hidden;
            font-size: .76rem;
            font-weight: 650;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .store-back-link {
            min-width: 44px;
            height: 44px;
            padding: 0 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            border-radius: 12px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: .82rem;
            font-weight: 650;
            white-space: nowrap;
            transition: background var(--transition), color var(--transition);
        }

        .store-back-link:hover { color: var(--primary); background: var(--primary-light); }
        .store-back-link svg { width: 20px; height: 20px; flex: 0 0 auto; }

        .store-account-link {
            min-width: 44px;
            width: 44px;
            height: 44px;
            padding: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            border-radius: 50%;
            color: var(--primary);
            background: var(--primary-light);
            text-decoration: none;
            transition: background var(--transition), color var(--transition);
        }

        .store-account-link:hover { color: #fff; background: var(--primary); }
        .store-account-link svg { width: 20px; height: 20px; flex: 0 0 auto; }
        .store-account-avatar {
            width: 100%;
            height: 100%;
            display: grid;
            place-items: center;
            font-size: 1rem;
            font-weight: 750;
        }

        .store-cart-link {
            position: relative;
            width: 44px;
            height: 44px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            color: var(--primary);
            background: var(--primary-light);
            text-decoration: none;
            transition: background var(--transition), color var(--transition);
        }

        .store-cart-link:hover {
            background: var(--primary);
            color: #fff;
        }

        .store-cart-link svg { width: 22px; height: 22px; }
        .store-cart-link[hidden] { display: none; }

        .store-cart-count {
            position: absolute;
            top: -4px;
            right: -4px;
            min-width: 20px;
            height: 18px;
            padding: 0 5px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            color: #fff;
            background: var(--warning);
            font-size: 0.7rem;
            font-weight: 700;
            line-height: 1;
        }

        .store-cart-count[hidden] { display: none; }

        /* Main Content */
        .main-content {
            max-width: 1200px;
            margin: 0 auto;
            padding: 24px;
        }

        /* Store Info Bar */
        .store-info-bar {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 20px 24px;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
        }

        .store-status {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .store-status-copy {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .status-indicator {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: var(--success);
        }

        .status-indicator.offline {
            background: var(--text-muted);
        }

        .store-meta {
            display: flex;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .meta-item {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.875rem;
            color: var(--text-secondary);
        }

        .meta-item svg {
            width: 18px;
            height: 18px;
            color: var(--text-muted);
        }

        .meta-item a { color: inherit; text-decoration: none; }
        .meta-item a:hover { color: var(--primary); text-decoration: underline; }

        .business-documents-section {
            padding: 20px;
            margin-bottom: 24px;
            border: 1px solid var(--border);
            border-radius: var(--radius);
            background: var(--card);
        }

        .business-documents-section h2 {
            margin-bottom: 16px;
            font-size: 1.125rem;
        }

        .business-documents-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
            gap: 14px;
        }

        .business-document-card {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            color: var(--text);
            text-decoration: none;
            transition: border-color var(--transition), box-shadow var(--transition);
        }

        .business-document-card:hover {
            border-color: var(--primary);
            box-shadow: var(--shadow);
        }

        .business-document-card img {
            width: 100%;
            height: 160px;
            object-fit: contain;
            border-radius: 6px;
            background: var(--bg);
        }

        .business-document-preview-unavailable {
            display: grid;
            height: 160px;
            place-items: center;
            border-radius: 6px;
            background: var(--bg);
            color: var(--text-muted);
            font-size: 0.875rem;
        }

        .business-document-card strong { font-size: 0.875rem; }
        .business-document-card span { color: var(--primary); font-size: 0.8125rem; }

        .catalog-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 22px; align-items: start; }
        .catalog-layout.has-types { grid-template-columns: 190px minmax(0, 1fr); }
        .type-sidebar {
            position: sticky;
            top: 84px;
            max-height: calc(100vh - 104px);
            padding: 12px;
            overflow-y: auto;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: var(--card);
        }
        .type-sidebar h2 { margin: 0 0 10px; font-size: .95rem; }
        .type-navigation { display: flex; flex-direction: column; gap: 6px; }
        .type-link {
            width: 100%;
            min-width: 0;
            padding: 7px;
            display: grid;
            grid-template-columns: 48px minmax(0, 1fr);
            align-items: center;
            gap: 9px;
            border: 1px solid transparent;
            border-radius: 10px;
            color: var(--text);
            text-align: left;
            background: transparent;
            cursor: pointer;
        }
        .type-link:hover, .type-link.active { border-color: var(--primary-light); background: var(--primary-light); }
        .type-thumbnail {
            position: relative;
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            overflow: hidden;
            border-radius: 9px;
            background: var(--bg);
        }
        .type-thumbnail img { position: relative; z-index: 1; width: 86%; height: 86%; object-fit: contain; }
        .type-thumbnail .image-placeholder { position: absolute; font-size: 1.5rem; }
        .type-label {
            min-width: 0;
            display: -webkit-box;
            overflow: hidden;
            font-size: .8rem;
            font-weight: 650;
            line-height: 1.25;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
        }
        .catalog-content { min-width: 0; }
        .product-group { margin-top: 24px; scroll-margin-top: 86px; }
        .product-group:first-child { margin-top: 0; }
        .product-group h2 { margin: 0 0 12px; font-size: 1.15rem; }

        /* Products Grid */
        .product-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
        }

        .product-card {
            min-width: 0;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: var(--card);
            box-shadow: 0 3px 12px rgba(22, 50, 31, .04);
        }

        .product-card:hover {
            box-shadow: var(--shadow-lg);
        }

        .product-image {
            width: 100%;
            height: 180px;
            min-height: 180px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            overflow: hidden;
            position: relative;
            background: var(--bg);
        }

        .product-image svg {
            width: 60px;
            height: 60px;
            color: var(--text-muted);
        }

        .image-placeholder { color: var(--text-muted); font-size: 2rem; }

        .product-image .product-slide {
            position: absolute;
            top: 50%;
            left: 50%;
            width: 86%;
            height: 86%;
            transform: translate(-50%, -50%);
            object-fit: contain;
        }
        .product-details-image-link {
            position: absolute;
            inset: 0;
            z-index: 1;
            display: block;
        }
        .product-details-image-link:focus-visible { outline: 3px solid var(--primary); outline-offset: -3px; }

        .product-slider-control {
            position: absolute;
            z-index: 2;
            top: 50%;
            transform: translateY(-50%);
            width: 32px;
            height: 32px;
            border: 0;
            border-radius: 50%;
            background: rgba(15, 23, 42, 0.68);
            color: #fff;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
        }

        .product-slider-control:hover { background: rgba(15, 23, 42, 0.9); }
        .product-slider-prev { left: 8px; }
        .product-slider-next { right: 8px; }

        .product-slider-counter {
            position: absolute;
            z-index: 2;
            bottom: 8px;
            left: 50%;
            transform: translateX(-50%);
            padding: 2px 8px;
            border-radius: 100px;
            background: rgba(15, 23, 42, 0.68);
            color: #fff;
            font-size: 0.6875rem;
        }

        .product-badge {
            position: absolute;
            z-index: 2;
            top: 8px;
            right: 8px;
            background: var(--primary);
            color: white;
            font-size: 0.6875rem;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 100px;
        }

        .product-info {
            display: flex;
            min-width: 0;
            flex: 1;
            flex-direction: column;
            padding: 12px;
        }

        .product-name {
            width: 100%;
            min-height: 2.6em;
            margin: 0;
            display: -webkit-box;
            overflow: hidden;
            font-size: 0.95rem;
            font-weight: 600;
            line-height: 1.3;
            color: var(--text);
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
        }

        .product-category {
            margin: 5px 0 8px;
            color: var(--text-muted);
            font-size: 0.77rem;
        }

        .product-price-row {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-wrap: wrap;
        }

        .product-price {
            font-size: 1rem;
            font-weight: 800;
            color: var(--text);
        }

        .product-original-price {
            font-size: 0.75rem;
            color: var(--text-muted);
            text-decoration: line-through;
            margin-left: 8px;
        }

        .product-packaging-fee {
            display: block;
            margin-top: 3px;
            color: var(--text-muted);
            font-size: 0.72rem;
        }

        .store-product-cart-control {
            width: 100%;
            margin-top: auto;
        }

        .add-to-cart-btn {
            width: 100%;
            min-height: 38px;
            padding: 8px 10px;
            background: var(--card);
            color: var(--primary);
            border: 1px solid var(--primary);
            border-radius: var(--radius-sm);
            font-weight: 700;
            font-size: 0.82rem;
            cursor: pointer;
            transition: all var(--transition);
        }

        .add-to-cart-btn:hover {
            background: var(--primary);
            color: #fff;
        }

        .add-to-cart-btn:disabled {
            border-color: var(--border);
            background: var(--bg);
            color: var(--text-muted);
            cursor: not-allowed;
        }

        .store-cart-status {
            min-height: 1em;
            margin: 5px 0 0;
            color: var(--error);
            font-size: 0.72rem;
            line-height: 1.35;
        }

        .store-cart-status.is-success { color: var(--success); }

        .quantity-control {
            min-height: 38px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            overflow: hidden;
            border: 1px solid var(--primary);
            border-radius: var(--radius-sm);
            color: #fff;
            background: var(--primary);
        }

        .quantity-button {
            width: 40px;
            height: 36px;
            border: 0;
            color: #fff;
            background: transparent;
            font-size: 1.1rem;
            font-weight: 750;
            cursor: pointer;
        }

        .quantity-button:disabled { opacity: .6; cursor: wait; }
        .quantity-value { min-width: 24px; text-align: center; font-weight: 750; }

        .store-variant-dialog {
            width: min(460px, calc(100vw - 32px));
            max-height: calc(100vh - 32px);
            padding: 0;
            overflow: auto;
            border: 1px solid var(--border);
            border-radius: 14px;
            color: var(--text);
            background: var(--card);
            box-shadow: 0 25px 80px rgba(15, 35, 22, .25);
        }

        .store-variant-dialog::backdrop { background: rgba(12, 24, 16, .48); backdrop-filter: blur(3px); }
        .store-variant-dialog-content { padding: 22px; }
        .store-variant-dialog-content h2 { margin: 0 0 6px; font-size: 1.15rem; }
        .store-variant-dialog-content > p { margin: 0 0 14px; color: var(--text-muted); font-size: .86rem; }
        .store-variant-options { display: grid; gap: 8px; }
        .store-variant-option {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 10px;
            padding: 10px;
            border: 1px solid var(--border);
            border-radius: 10px;
        }
        .store-variant-option-details { min-width: 0; display: grid; gap: 4px; }
        .store-variant-option-name { min-width: 0; font-size: .86rem; font-weight: 700; }
        .store-variant-option-price { font-size: .82rem; font-weight: 700; white-space: nowrap; }
        .store-variant-quantity-control { display: flex; align-items: center; gap: 4px; }
        .store-variant-quantity-control button {
            min-width: 34px;
            min-height: 34px;
            padding: 0 8px;
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--primary);
            background: var(--card);
            font-weight: 750;
            cursor: pointer;
        }
        .store-variant-quantity-control button:disabled { opacity: .55; cursor: not-allowed; }
        .store-variant-quantity-value { min-width: 22px; text-align: center; font-weight: 700; }
        .store-variant-dialog-actions { display: flex; gap: 10px; margin-top: 16px; }
        .store-variant-dialog-actions button {
            flex: 1;
            min-height: 42px;
            border: 0;
            border-radius: 9px;
            font-weight: 700;
            cursor: pointer;
        }
        .store-variant-dialog-cancel { border: 1px solid var(--border) !important; color: var(--text); background: var(--card); }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 60px 24px;
            color: var(--text-muted);
        }

        .empty-state svg {
            width: 80px;
            height: 80px;
            margin-bottom: 16px;
            opacity: 0.5;
        }

        .empty-state h3 {
            font-size: 1.125rem;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 8px;
        }

        /* Footer */
        .store-footer {
            background: var(--card);
            border-top: 1px solid var(--border);
            padding: 24px;
            margin-top: 48px;
        }

        .footer-inner {
            max-width: 1200px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
        }

        .footer-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 700;
            font-size: 1rem;
            color: var(--text);
        }

        .footer-links {
            display: flex;
            gap: 24px;
        }

        .footer-links a {
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.875rem;
            transition: color var(--transition);
        }

        .footer-links a:hover {
            color: var(--primary);
        }

        [hidden] { display: none !important; }

        /* Responsive */
        @media (max-width: 1100px) {
            .product-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        }

        @media (max-width: 960px) {
            .product-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        }

        @media (max-width: 768px) {
            .store-header {
                padding: 12px 16px;
            }

            .header-inner { flex-wrap: nowrap; }
            .header-actions { gap: 6px; }
            .store-location-link { max-width: 140px; padding: 5px 4px; }
            .store-back-link { width: 40px; min-width: 40px; height: 40px; padding: 0; }
            .store-back-label { display: none; }

            .store-logo-info h1 {
                font-size: 1.125rem;
            }

            .main-content {
                padding: 16px;
            }

            .store-info-bar {
                flex-direction: row;
                flex-wrap: nowrap;
                align-items: center;
                gap: 8px;
                padding: 10px 8px;
            }

            .store-meta {
                flex: 1 1 0;
                min-width: 0;
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px;
            }

            .store-status { flex: 0 0 auto; gap: 6px; }
            .store-status-copy { gap: 0; }
            .store-status-copy strong { font-size: .78rem; }
            .status-indicator { width: 8px; height: 8px; }
            .meta-item { min-width: 0; gap: 4px; font-size: .72rem; }
            .meta-item svg { width: 16px; height: 16px; flex: 0 0 16px; }
            .meta-item a, .meta-item span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

            .product-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 12px;
            }

            .product-image { height: 104px; min-height: 104px; }
            .product-info { padding: 9px; }
            .product-name { font-size: 0.84rem; }
            .product-category { font-size: 0.7rem; }
            .product-price { font-size: 0.88rem; }
            .add-to-cart-btn { min-height: 34px; padding: 6px; font-size: 0.76rem; }

            .footer-inner {
                flex-direction: column;
                text-align: center;
            }
        }

        @media (max-width: 760px) {
            .catalog-layout.has-types { grid-template-columns: 96px minmax(0, 1fr); gap: 10px; }
            .type-sidebar { top: 70px; max-height: calc(100vh - 84px); padding: 6px; border-radius: 11px; }
            .type-sidebar h2 { margin-bottom: 6px; font-size: .76rem; text-align: center; }
            .type-navigation { gap: 4px; }
            .type-link { grid-template-columns: 1fr; gap: 4px; padding: 5px 3px; text-align: center; }
            .type-thumbnail { width: 42px; height: 42px; justify-self: center; }
            .type-label { font-size: .68rem; }
            .product-grid { gap: 8px; }
            .product-image { height: 104px; min-height: 104px; }
            .product-info { padding: 8px; }
            .product-name { font-size: .84rem; }
            .product-category { font-size: .7rem; }
            .product-price { font-size: .88rem; }
            .add-to-cart-btn { min-height: 34px; padding: 6px; font-size: .76rem; }
        }

        @media (max-width: 380px) {
            .catalog-layout.has-types { grid-template-columns: 82px minmax(0, 1fr); gap: 8px; }
            .store-logo { gap: 8px; }
            .store-logo-mark { width: 38px; height: 38px; flex-basis: 38px; }
            .header-actions { gap: 4px; }
            .store-location-link { max-width: 90px; gap: 4px; padding: 4px 2px; }
            .store-location-label { display: none; }
            .store-location-link svg { width: 17px; height: 17px; }
            .store-account-link svg { width: 18px; height: 18px; }
            .store-account-link { width: 40px; min-width: 40px; height: 40px; }
            .store-cart-link { width: 40px; height: 40px; }
            .store-back-link { width: 38px; min-width: 38px; height: 40px; }
            .store-info-bar { gap: 6px; padding: 8px 6px; }
            .store-meta { gap: 5px; }
            .meta-item { gap: 3px; font-size: .66rem; }
            .meta-item svg { width: 14px; height: 14px; flex-basis: 14px; }
            .store-status { gap: 5px; }
            .store-status-copy strong { font-size: .72rem; }
            .type-thumbnail { width: 36px; height: 36px; }
            .type-label { font-size: .64rem; }
            .product-grid { gap: 7px; }
            .product-image { height: 92px; min-height: 92px; }
            .product-info { padding: 6px; }
            .product-name { font-size: 0.78rem; }
            .product-category { font-size: 0.66rem; }
            .product-price { font-size: 0.82rem; }
            .add-to-cart-btn { min-height: 32px; font-size: 0.72rem; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; transition-duration: 0.01ms !important; }
        }
        :focus:not(:focus-visible) { outline: none; }
        :focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to main content</a>

    <!-- Header -->
    <header class="store-header" role="banner">
        <div class="header-inner">
            <a class="store-back-link" href="/index.php" aria-label="Back to BuddyDukaan home" title="Back to BuddyDukaan">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m15 18-6-6 6-6"></path>
                    <path d="M9 12h12"></path>
                </svg>
                <span class="store-back-label">BuddyDukaan</span>
            </a>
            <div class="store-logo">
                <span class="store-logo-mark" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path>
                        <path d="M3 20V8"></path>
                        <path d="M21 20V8"></path>
                    </svg>
                </span>
                <div class="store-logo-info">
                    <h1><?= htmlspecialchars($shop['name'], ENT_QUOTES, 'UTF-8') ?></h1>
                </div>
            </div>

            <div class="header-actions">
                <a class="store-location-link" data-location-link href="/index.php?openLocation=1" aria-label="Change delivery location">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                        <circle cx="12" cy="10" r="2.5"></circle>
                    </svg>
                    <span class="store-location-copy">
                        <span class="store-location-label">Deliver to</span>
                        <span class="store-location-value" data-customer-location>Getting your location…</span>
                    </span>
                </a>
                <a href="/cust/sign_in.php" class="store-account-link" id="storeAccountLink" aria-label="Sign in or open your account">
                    <svg id="storeAccountIcon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="8" r="4"></circle>
                        <path d="M4 21a8 8 0 0 1 16 0"></path>
                    </svg>
                    <span class="store-account-avatar" id="storeAccountAvatar" aria-hidden="true" hidden></span>
                </a>
                <a href="/cust/cart.php" class="store-cart-link" id="storeCartLink" hidden aria-label="Shopping cart">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                        <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                    </svg>
                    <span class="store-cart-count" id="storeCartCount">0</span>
                </a>
            </div>
        </div>
    </header>

    <main id="main" class="main-content" role="main">
        <!-- Store Info Bar -->
        <div class="store-info-bar">
            <div class="store-status">
                <span class="status-indicator <?= $storeActive ? '' : 'offline' ?>" aria-hidden="true"></span>
                <div class="store-status-copy">
                    <strong style="color: var(--text);"><?= $storeActive ? 'Active' : 'Inactive' ?></strong>
                </div>
            </div>

            <div class="store-meta">
                <div class="meta-item">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                    <?php if ($storeMapUrl !== null): ?>
                        <a href="<?= htmlspecialchars($storeMapUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" aria-label="View store location in Google Maps">
                            <?= htmlspecialchars($storeLocationLabel, ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    <?php else: ?>
                        <span><?= htmlspecialchars($storeLocationLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </div>
                <div class="meta-item">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
                    <?php if ($storePhoneLink !== ''): ?>
                        <a href="tel:<?= htmlspecialchars($storePhoneLink, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($storePhone, ENT_QUOTES, 'UTF-8') ?></a>
                    <?php else: ?>
                        <span>Phone unavailable</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($publicBusinessDocuments)): ?>
            <section class="business-documents-section" aria-labelledby="business-documents-title">
                <h2 id="business-documents-title">Business Documents</h2>
                <div class="business-documents-grid">
                    <?php foreach ($publicBusinessDocuments as $document): ?>
                        <a class="business-document-card" href="<?= htmlspecialchars($document['drive_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">
                            <img
                                src="<?= htmlspecialchars($document['preview_url'], ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars($document['label'], ENT_QUOTES, 'UTF-8') ?>"
                                loading="lazy"
                                onerror="this.hidden=true; this.nextElementSibling.hidden=false;">
                            <span class="business-document-preview-unavailable" hidden>Preview unavailable</span>
                            <strong><?= htmlspecialchars($document['label'], ENT_QUOTES, 'UTF-8') ?></strong>
                            <span>View document</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (empty($products)): ?>
            <div class="empty-state">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path><path d="M3 20V8"></path><path d="M21 20V8"></path></svg>
                <h3><?= $storeActive ? 'No products yet' : 'Products unavailable' ?></h3>
                <p><?= htmlspecialchars(
                    $storeActive ? "This store hasn't added any products yet" : $storeStatusMessage,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?></p>
            </div>
        <?php else: ?>
            <div class="catalog-layout has-types">
                <aside class="type-sidebar" aria-label="Product types">
                    <h2>Product types</h2>
                    <nav class="type-navigation" aria-label="Browse this store's product types">
                        <?php foreach ($productTypes as $typeIndex => $productType): ?>
                            <button
                                type="button"
                                class="type-link<?= $typeIndex === 0 ? ' active' : '' ?>"
                                aria-controls="store-product-type-<?= $typeIndex ?>"
                                aria-pressed="<?= $typeIndex === 0 ? 'true' : 'false' ?>"
                            >
                                <span class="type-thumbnail" aria-hidden="true">
                                    <span class="image-placeholder">▧</span>
                                    <?php if ($productType['thumbnail'] !== ''): ?>
                                        <img src="<?= htmlspecialchars($productType['thumbnail'], ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy" onerror="retryDriveImage(this)">
                                    <?php endif; ?>
                                </span>
                                <span class="type-label"><?= htmlspecialchars($productType['name'], ENT_QUOTES, 'UTF-8') ?></span>
                            </button>
                        <?php endforeach; ?>
                    </nav>
                </aside>

                <div class="catalog-content" id="storeProductGroups">
                    <?php foreach ($productTypes as $typeIndex => $productType): ?>
                        <section
                            class="product-group"
                            id="store-product-type-<?= $typeIndex ?>"
                            <?= $typeIndex === 0 ? '' : 'hidden' ?>
                        >
                            <div class="product-grid">
                                <?php foreach ($productType['products'] as $catalogProduct): ?>
                                    <?php
                                    $variants = $catalogProduct['variants'];
                                    $product = $variants[0];
                                    $productImages = json_decode($product['images'] ?? '[]', true);
                                    $productImages = is_array($productImages) ? array_values(array_filter($productImages, 'is_string')) : [];
                                    $variantPrices = array_map(
                                        static fn(array $variant): float => (float)$variant['price'],
                                        $variants
                                    );
                                    $minimumPrice = min($variantPrices);
                                    $maximumPrice = max($variantPrices);
                                    $hasPackagingCharges = false;
                                    $variantCartData = array_map(
                                        static function (array $variant): array {
                                            return [
                                                'id' => (int)$variant['id'],
                                                'name' => (string)$variant['name'],
                                                'variant_name' => (string)($variant['product_type'] ?? ''),
                                                'unit' => (string)($variant['unit'] ?? ''),
                                                'price' => (float)$variant['price'],
                                                'packaging_charge_enabled' => in_array(
                                                    $variant['packaging_charge_enabled'] ?? false,
                                                    [true, 1, '1', 't', 'true'],
                                                    true
                                                ),
                                                'packaging_charge' => (float)($variant['packaging_charge'] ?? 0),
                                                'stock_quantity' => (int)$variant['stock_quantity'],
                                            ];
                                        },
                                        $variants
                                    );
                                    foreach ($variants as $variant) {
                                        if (in_array($variant['packaging_charge_enabled'] ?? false, [true, 1, '1', 't', 'true'], true)
                                            && (float)($variant['packaging_charge'] ?? 0) > 0) {
                                            $hasPackagingCharges = true;
                                            break;
                                        }
                                    }
                                    $variantCartJson = json_encode(
                                        $variantCartData,
                                        JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                                    );
                                    ?>
                                    <article class="product-card store-product-card" data-product-variants="<?= htmlspecialchars($variantCartJson, ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="product-image">
                                            <a
                                                class="product-details-image-link"
                                                href="/product_details.php?product_id=<?= (int)$product['id'] ?>&amp;return_to=<?= rawurlencode('/dukaan/store.php?slug=' . (string)$shop['slug']) ?>"
                                                aria-label="View details for <?= htmlspecialchars((string)$product['name'], ENT_QUOTES, 'UTF-8') ?>"
                                            >
                                            <?php if (!empty($productImages)): ?>
                                                <?php foreach ($productImages as $imageIndex => $imageUrl): ?>
                                                    <img class="product-slide" src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?> image <?= $imageIndex + 1 ?>" style="display: <?= $imageIndex === 0 ? 'block' : 'none' ?>;" onerror="retryDriveImage(this)">
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><path d="M21 15l-5-5L5 21"></path></svg>
                                            <?php endif; ?>
                                            </a>
                                            <?php if (count($productImages) > 1): ?>
                                                <button type="button" class="product-slider-control product-slider-prev" aria-label="Previous product image" onclick="changeProductSlide(this, -1)">&#8249;</button>
                                                <button type="button" class="product-slider-control product-slider-next" aria-label="Next product image" onclick="changeProductSlide(this, 1)">&#8250;</button>
                                                <span class="product-slider-counter" aria-live="polite">1 / <?= count($productImages) ?></span>
                                            <?php endif; ?>
                                            <?php if ($product['is_featured']): ?>
                                                <span class="product-badge">Featured</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="product-info">
                                            <h3 class="product-name"><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                            <p class="product-category">
                                                <?= htmlspecialchars((string)$product['category'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php if (count($variants) > 1): ?>
                                                    · <?= count($variants) ?> variants available
                                                <?php elseif (!empty($product['unit'])): ?>
                                                    · <?= htmlspecialchars((string)$product['unit'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php endif; ?>
                                            </p>
                                            <div class="product-price-row">
                                                <div>
                                                    <span class="product-price">
                                                        <?php if ($minimumPrice !== $maximumPrice): ?>
                                                            ₹<?= number_format($minimumPrice, 2) ?> – ₹<?= number_format($maximumPrice, 2) ?>
                                                        <?php else: ?>
                                                            ₹<?= number_format($minimumPrice, 2) ?>
                                                        <?php endif; ?>
                                                    </span>
                                                    <?php if (count($variants) === 1 && $hasPackagingCharges): ?>
                                                        <small class="product-packaging-fee">+ ₹<?= number_format((float)$product['packaging_charge'], 2) ?> packaging per unit</small>
                                                    <?php elseif ($hasPackagingCharges): ?>
                                                        <small class="product-packaging-fee">Packaging charges may vary by variant</small>
                                                    <?php endif; ?>
                                                    <?php if (count($variants) === 1 && !empty($product['compare_at_price']) && (float)$product['compare_at_price'] > (float)$product['price']): ?>
                                                        <span class="product-original-price">₹<?= number_format((float)$product['compare_at_price'], 2) ?></span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <?php if ($storeActive): ?>
                                                <div class="store-product-cart-control" data-store-cart-control></div>
                                                <p class="store-cart-status" data-store-cart-status role="status" aria-live="polite"></p>
                                            <?php endif; ?>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </main>

    <?php if ($storeActive): ?>
        <dialog id="storeVariantDialog" class="store-variant-dialog" aria-labelledby="storeVariantDialogTitle">
            <div class="store-variant-dialog-content">
                <h2 id="storeVariantDialogTitle">Choose variants</h2>
                <p id="storeVariantProductName"></p>
                <div class="store-variant-options" id="storeVariantOptions"></div>
                <div class="store-variant-dialog-actions">
                    <button type="button" class="store-variant-dialog-cancel" id="storeVariantDialogCancel">Close</button>
                </div>
            </div>
        </dialog>
    <?php endif; ?>

    <footer class="store-footer" role="contentinfo">
        <div class="footer-inner">
            <div class="footer-brand">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path><path d="M3 20V8"></path><path d="M21 20V8"></path></svg>
                Powered by BuddyDukaan
            </div>
            <nav class="footer-links" aria-label="Footer">
                <a href="/dukaan.html">BuddyDukaan Home</a>
                <a href="mailto:support@buddydukaan.com?subject=Privacy%20Policy">Privacy</a>
                <a href="mailto:support@buddydukaan.com?subject=Terms%20of%20Service">Terms</a>
                <a href="https://wa.me/<?= rawurlencode((string)$shop['phone']) ?>" target="_blank" rel="noopener noreferrer">Order on WhatsApp</a>
            </nav>
        </div>
    </footer>

    <script src="/cust/pending-cart.js"></script>
    <script src="/cust/customer-location.js"></script>
    <script>
        function retryDriveImage(image) {
            const source = image.dataset.driveSource || image.src;
            image.dataset.driveSource = source;
            const candidates = getDriveImageCandidates(source);
            let attempt;
            if (image.dataset.driveAttempt) {
                attempt = Number(image.dataset.driveAttempt);
            } else {
                try {
                    attempt = new URL(source).pathname === '/thumbnail' ? 1 : 0;
                } catch (error) {
                    attempt = 0;
                }
            }
            if (attempt >= candidates.length) {
                image.style.display = 'none';
                return;
            }
            image.dataset.driveAttempt = String(attempt + 1);
            image.src = candidates[attempt];
        }

        function getDriveImageCandidates(value) {
            try {
                const url = new URL(value);
                if (url.protocol !== 'https:' || !['drive.google.com', 'drive.usercontent.google.com'].includes(url.hostname.toLowerCase())) return [];
                const pathMatch = url.pathname.match(/\/(?:file\/)?d\/([A-Za-z0-9_-]+)/);
                const fileId = pathMatch ? pathMatch[1] : url.searchParams.get('id');
                const resourceKey = url.searchParams.get('resourcekey') || '';
                if (!fileId || !/^[A-Za-z0-9_-]+$/.test(fileId) || (resourceKey && !/^[A-Za-z0-9_-]+$/.test(resourceKey))) return [];
                const params = new URLSearchParams({ id: fileId, sz: 'w1000' });
                if (resourceKey) params.set('resourcekey', resourceKey);
                const query = params.toString();
                                const proxyBase = '/dukaan/api/drive-image-proxy.php?';
                return [
                                    proxyBase + query,
                    'https://drive.google.com/thumbnail?' + query + '&sz=w1000',
                    'https://drive.google.com/uc?export=view&' + query,
                    'https://drive.google.com/uc?export=download&' + query,
                    'https://drive.usercontent.google.com/download?' + query + '&export=view'
                ];
            } catch (error) {
                return [];
            }
        }

        function changeProductSlide(button, direction) {
            const container = button.closest('.product-image');
            const slides = Array.from(container.querySelectorAll('.product-slide'));
            if (slides.length < 2) return;
            const currentIndex = slides.findIndex(slide => slide.style.display !== 'none');
            const nextIndex = (currentIndex + direction + slides.length) % slides.length;
            slides.forEach((slide, index) => {
                slide.style.display = index === nextIndex ? 'block' : 'none';
            });
            container.querySelector('.product-slider-counter').textContent = (nextIndex + 1) + ' / ' + slides.length;
        }

        const productTypeLinks = document.querySelectorAll('.type-link');
        const productTypeSections = document.querySelectorAll('.product-group');

        productTypeLinks.forEach(link => {
            link.addEventListener('click', function () {
                const selectedSectionId = this.getAttribute('aria-controls');
                productTypeLinks.forEach(typeLink => {
                    const active = typeLink === this;
                    typeLink.classList.toggle('active', active);
                    typeLink.setAttribute('aria-pressed', String(active));
                });
                productTypeSections.forEach(section => {
                    section.hidden = section.id !== selectedSectionId;
                });
            });
        });

        const storeAccountLink = document.getElementById('storeAccountLink');
        const storeAccountIcon = document.getElementById('storeAccountIcon');
        const storeAccountAvatar = document.getElementById('storeAccountAvatar');
        const storeCartLink = document.getElementById('storeCartLink');
        const storeCartCount = document.getElementById('storeCartCount');
        const storeIsActive = <?= json_encode($storeActive, JSON_THROW_ON_ERROR) ?>;
        const customerCatalogEndpoint = '/dukaan/api/customer-catalog.php';
        const storeCartQuantities = new Map();
        const serverStoreCartQuantities = new Map();
        const preInitializationStoreCartDeltas = new Map();
        const storeProductGroups = [];
        const busyStoreProducts = new Set();
        const touchedStoreProducts = new Set();
        const storeVariantDialog = document.getElementById('storeVariantDialog');
        const storeVariantDialogTitle = document.getElementById('storeVariantDialogTitle');
        const storeVariantProductName = document.getElementById('storeVariantProductName');
        const storeVariantOptions = document.getElementById('storeVariantOptions');
        const storeVariantDialogCancel = document.getElementById('storeVariantDialogCancel');
        let serverStoreCartCount = 0;
        let storeCartStateHydrated = false;
        let storeCartStateReady = false;

        function formatStorePrice(value) {
            return new Intl.NumberFormat('en-IN', {
                style: 'currency',
                currency: 'INR',
                maximumFractionDigits: 2
            }).format(Number(value));
        }

        function renderStoreCartCount() {
            let count = serverStoreCartCount;
            for (const [productId, quantity] of storeCartQuantities) {
                count += quantity - (serverStoreCartQuantities.get(productId) || 0);
            }
            storeCartCount.textContent = String(count);
        }

        function renderStoreProductCartControl(group) {
            if (!storeIsActive) return;
            group.control.replaceChildren();
            if (group.variants.length > 1) {
                const selectedCount = group.variants.filter(variant =>
                    (storeCartQuantities.get(Number(variant.id)) || 0) > 0
                ).length;
                const hasAvailableVariant = group.variants.some(variant => Number(variant.stock_quantity) > 0);
                const variantButton = document.createElement('button');
                variantButton.type = 'button';
                variantButton.className = 'add-to-cart-btn';
                variantButton.textContent = selectedCount > 0
                    ? `Edit variants (${selectedCount} selected)`
                    : 'Choose variants';
                variantButton.disabled = !hasAvailableVariant && selectedCount === 0;
                variantButton.addEventListener('click', () => openStoreVariantDialog(group));
                group.control.appendChild(variantButton);
                return;
            }
            const selectedVariant = group.selectedVariant;
            const productId = selectedVariant ? Number(selectedVariant.id) : 0;
            const quantity = productId ? storeCartQuantities.get(productId) || 0 : 0;
            const allOutOfStock = group.variants.every(variant => Number(variant.stock_quantity) <= 0);

            if (!selectedVariant || quantity === 0) {
                const addButton = document.createElement('button');
                addButton.type = 'button';
                addButton.className = 'add-to-cart-btn';
                addButton.textContent = allOutOfStock
                    ? 'Out of Stock'
                    : 'ADD';
                addButton.disabled = allOutOfStock;
                addButton.addEventListener('click', () => {
                    if (group.variants.length > 1) {
                        openStoreVariantDialog(group);
                    } else {
                        changeStoreProductQuantity(group, group.variants[0], 1);
                    }
                });
                group.control.appendChild(addButton);
                return;
            }

            const stepper = document.createElement('div');
            stepper.className = 'quantity-control';

            const decreaseButton = document.createElement('button');
            decreaseButton.type = 'button';
            decreaseButton.className = 'quantity-button';
            decreaseButton.textContent = '−';
            decreaseButton.setAttribute('aria-label', `Decrease ${selectedVariant.name} quantity`);
            decreaseButton.addEventListener('click', () => {
                changeStoreProductQuantity(group, selectedVariant, quantity - 1);
            });

            const value = document.createElement('span');
            value.className = 'quantity-value';
            value.textContent = String(quantity);
            value.setAttribute('aria-live', 'polite');

            const increaseButton = document.createElement('button');
            increaseButton.type = 'button';
            increaseButton.className = 'quantity-button';
            increaseButton.textContent = '+';
            increaseButton.setAttribute('aria-label', `Increase ${selectedVariant.name} quantity`);
            increaseButton.disabled = quantity >= Number(selectedVariant.stock_quantity);
            increaseButton.addEventListener('click', () => {
                changeStoreProductQuantity(group, selectedVariant, quantity + 1);
            });

            stepper.append(decreaseButton, value, increaseButton);
            group.control.appendChild(stepper);
        }

        function openStoreVariantDialog(group) {
            if (group.variants.length === 1) {
                changeStoreProductQuantity(group, group.variants[0], 1);
                return;
            }

            storeVariantDialogTitle.textContent = 'Choose variants';
            storeVariantProductName.textContent = group.variants[0].name
                + ': Add each variant, then use + or − to manage quantities. Your cart updates as you make changes.';
            storeVariantOptions.replaceChildren();

            group.variants.forEach((variant, index) => {
                const row = document.createElement('div');
                row.className = 'store-variant-option';
                const productId = Number(variant.id);
                const stockQuantity = Number(variant.stock_quantity);
                const isAvailable = Number.isFinite(stockQuantity) && stockQuantity > 0;
                const details = document.createElement('div');
                details.className = 'store-variant-option-details';

                const name = document.createElement('span');
                name.className = 'store-variant-option-name';
                name.textContent = variant.variant_name
                    || variant.unit
                    || `Variant ${index + 1}`;
                if (!isAvailable) name.textContent += ' (Out of stock)';

                const price = document.createElement('span');
                price.className = 'store-variant-option-price';
                price.textContent = formatStorePrice(variant.price);
                if (variant.packaging_charge_enabled && Number(variant.packaging_charge) > 0) {
                    price.textContent += ' + ' + formatStorePrice(variant.packaging_charge) + ' packaging/unit';
                }

                details.append(name, price);
                const quantityControl = document.createElement('div');
                quantityControl.className = 'store-variant-quantity-control';
                const renderQuantityControl = () => {
                    const currentQuantity = storeCartQuantities.get(productId) || 0;
                    quantityControl.replaceChildren();
                    if (currentQuantity === 0) {
                        const addButton = document.createElement('button');
                        addButton.type = 'button';
                        addButton.textContent = 'Add';
                        addButton.disabled = !isAvailable;
                        addButton.setAttribute('aria-label', `Add ${name.textContent} to cart`);
                        addButton.addEventListener('click', async () => {
                            const update = changeStoreProductQuantity(group, variant, 1);
                            renderQuantityControl();
                            await update;
                            renderQuantityControl();
                        });
                        quantityControl.appendChild(addButton);
                        return;
                    }

                    const decreaseButton = document.createElement('button');
                    decreaseButton.type = 'button';
                    decreaseButton.textContent = '−';
                    decreaseButton.setAttribute('aria-label', `Decrease ${name.textContent} quantity`);
                    decreaseButton.addEventListener('click', async () => {
                        const update = changeStoreProductQuantity(group, variant, currentQuantity - 1);
                        renderQuantityControl();
                        await update;
                        renderQuantityControl();
                    });
                    const quantity = document.createElement('span');
                    quantity.className = 'store-variant-quantity-value';
                    quantity.textContent = String(currentQuantity);
                    quantity.setAttribute('aria-live', 'polite');
                    const increaseButton = document.createElement('button');
                    increaseButton.type = 'button';
                    increaseButton.textContent = '+';
                    increaseButton.disabled = !isAvailable || currentQuantity >= stockQuantity;
                    increaseButton.setAttribute('aria-label', `Increase ${name.textContent} quantity`);
                    increaseButton.addEventListener('click', async () => {
                        const update = changeStoreProductQuantity(group, variant, currentQuantity + 1);
                        renderQuantityControl();
                        await update;
                        renderQuantityControl();
                    });
                    quantityControl.append(decreaseButton, quantity, increaseButton);
                };
                renderQuantityControl();
                row.append(details, quantityControl);
                storeVariantOptions.appendChild(row);
            });
            storeVariantDialog.showModal();
        }

        if (storeIsActive) {
            storeVariantDialogCancel.addEventListener('click', () => {
                storeVariantDialog.close();
            });
        }

        function changeStoreProductQuantity(group, variant, targetQuantity) {
            const productId = Number(variant.id);
            if (!Number.isInteger(productId) || productId < 1) return;
            const currentQuantity = storeCartQuantities.get(productId) || 0;
            const stockQuantity = Number(variant.stock_quantity);
            const quantity = Math.max(0, Math.min(
                Number.isFinite(stockQuantity) ? stockQuantity : 0,
                Math.trunc(Number(targetQuantity) || 0)
            ));
            if (quantity === currentQuantity) return;

            if (!storeCartStateHydrated) {
                const previousDelta = preInitializationStoreCartDeltas.get(productId) || 0;
                preInitializationStoreCartDeltas.set(
                    productId,
                    previousDelta + quantity - currentQuantity
                );
            }
            group.selectedVariant = variant;
            touchedStoreProducts.add(productId);
            if (quantity === 0) {
                storeCartQuantities.delete(productId);
            } else {
                storeCartQuantities.set(productId, quantity);
            }
            renderStoreCartCount();
            group.status.textContent = '';
            group.status.classList.remove('is-success');
            renderStoreProductCartControl(group);

            if (storeCartStateReady) return synchronizeStoreProductQuantity(group, variant);
        }

        async function synchronizeStoreProductQuantity(group, variant) {
            const productId = Number(variant.id);
            if (busyStoreProducts.has(productId)) return;

            busyStoreProducts.add(productId);
            let redirectingForLogin = false;
            try {
                while (true) {
                    const serverQuantity = serverStoreCartQuantities.get(productId) || 0;
                    const targetQuantity = storeCartQuantities.get(productId) || 0;
                    if (targetQuantity === serverQuantity) break;

                    const action = targetQuantity === 0
                        ? 'remove_from_cart'
                        : serverQuantity === 0 ? 'add_to_cart' : 'update_cart';
                    const body = {
                        product_id: productId,
                        ...(action === 'remove_from_cart' ? {} : { quantity: targetQuantity })
                    };
                    const response = await fetch(customerCatalogEndpoint + '?action=' + action, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify(body)
                    });
                    const result = await response.json();
                    if (response.status === 401) {
                        const latestTarget = storeCartQuantities.get(productId) || 0;
                        if (latestTarget > 0 || serverQuantity > 0) {
                            const pendingAction = latestTarget === 0
                                ? 'remove_from_cart'
                                : serverQuantity === 0 ? 'add_to_cart' : 'update_cart';
                            if (!window.CustomerPendingCart.begin(
                                pendingAction,
                                productId,
                                pendingAction === 'remove_from_cart' ? 0 : latestTarget
                            )) {
                                throw new Error('Could not save this cart action. Please try again.');
                            }
                            redirectingForLogin = true;
                        }
                        return;
                    }
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'Could not update your cart.');
                    }

                    const savedQuantity = action === 'remove_from_cart'
                        ? 0
                        : action === 'add_to_cart'
                            ? Number(result.quantity) || targetQuantity
                            : targetQuantity;
                    serverStoreCartCount += savedQuantity - serverQuantity;
                    if (savedQuantity === 0) {
                        serverStoreCartQuantities.delete(productId);
                    } else {
                        serverStoreCartQuantities.set(productId, savedQuantity);
                    }
                    renderStoreCartCount();
                }
            } catch (error) {
                console.error('Could not update store product quantity:', error);
                const serverQuantity = serverStoreCartQuantities.get(productId) || 0;
                if (serverQuantity === 0) {
                    storeCartQuantities.delete(productId);
                } else {
                    storeCartQuantities.set(productId, serverQuantity);
                }
                renderStoreCartCount();
                group.status.textContent = error.message || 'Could not update your cart.';
            } finally {
                busyStoreProducts.delete(productId);
                if (!redirectingForLogin && group.selectedVariant
                    && Number(group.selectedVariant.id) === productId
                    && (storeCartQuantities.get(productId) || 0) === 0
                    && (serverStoreCartQuantities.get(productId) || 0) === 0) {
                    group.selectedVariant = null;
                }
                renderStoreProductCartControl(group);
                if (!redirectingForLogin
                    && (storeCartQuantities.get(productId) || 0)
                    !== (serverStoreCartQuantities.get(productId) || 0)) {
                    synchronizeStoreProductQuantity(group, variant);
                }
            }
        }

        async function initializeStoreCart() {
            try {
                const authResponse = await fetch(customerCatalogEndpoint + '?action=check_auth', {
                    headers: { 'Accept': 'application/json' }
                });
                const authResult = await authResponse.json();
                if (!authResponse.ok || !authResult.success) {
                    throw new Error(authResult.message || 'Could not check customer sign-in status.');
                }
                if (!authResult.authenticated) return;

                const customer = authResult.customer && typeof authResult.customer === 'object'
                    ? authResult.customer
                    : {};
                const customerName = typeof customer.full_name === 'string'
                    ? customer.full_name.trim()
                    : '';
                storeAccountLink.href = '/cust/dashboard.php';
                storeAccountLink.setAttribute('aria-label', 'Open your customer account');
                storeAccountLink.title = 'Open your customer account';
                if (customerName !== '') {
                    storeAccountAvatar.textContent = Array.from(customerName)[0].toLocaleUpperCase();
                    storeAccountAvatar.hidden = false;
                    storeAccountIcon.hidden = true;
                }
                storeCartLink.hidden = false;
                const cartResponse = await fetch(customerCatalogEndpoint + '?action=cart_count', {
                    headers: { 'Accept': 'application/json' }
                });
                const cartResult = await cartResponse.json();
                if (!cartResponse.ok || !cartResult.success) {
                    throw new Error(cartResult.message || 'Could not load the customer cart.');
                }
                storeCartQuantities.clear();
                serverStoreCartQuantities.clear();
                if (Array.isArray(cartResult.items)) {
                    cartResult.items.forEach(function (item) {
                        const productId = Number(item.product_id);
                        const quantity = Number(item.quantity);
                        if (Number.isInteger(productId) && productId > 0 && Number.isInteger(quantity) && quantity > 0) {
                            storeCartQuantities.set(productId, quantity);
                            serverStoreCartQuantities.set(productId, quantity);
                        }
                    });
                }
                serverStoreCartCount = Number(cartResult.count) || 0;
                for (const [productId, optimisticDelta] of preInitializationStoreCartDeltas) {
                    const quantity = Math.max(
                        0,
                        (serverStoreCartQuantities.get(productId) || 0) + optimisticDelta
                    );
                    if (quantity === 0) {
                        storeCartQuantities.delete(productId);
                    } else {
                        storeCartQuantities.set(productId, quantity);
                    }
                }
                storeCartStateHydrated = true;
                renderStoreCartCount();
                storeProductGroups.forEach(group => {
                    const selectedVariant = group.variants.find(variant => {
                        return touchedStoreProducts.has(Number(variant.id));
                    }) || group.variants.find(variant => {
                        return (storeCartQuantities.get(Number(variant.id)) || 0) > 0;
                    });
                    if (selectedVariant) group.selectedVariant = selectedVariant;
                    renderStoreProductCartControl(group);
                });
                await window.CustomerPendingCart.resume();
            } catch (error) {
                console.error('Store cart indicator could not be initialized:', error);
            } finally {
                storeCartStateReady = true;
                renderStoreCartCount();
                for (const productId of touchedStoreProducts) {
                    const group = storeProductGroups.find(candidate => {
                        return candidate.variants.some(variant => Number(variant.id) === productId);
                    });
                    const variant = group && group.variants.find(candidate => Number(candidate.id) === productId);
                    if (group && variant
                        && (storeCartQuantities.get(productId) || 0)
                        !== (serverStoreCartQuantities.get(productId) || 0)) {
                        synchronizeStoreProductQuantity(group, variant);
                    }
                }
            }
        }

        if (storeIsActive) {
            document.querySelectorAll('.store-product-card').forEach(card => {
                const variants = JSON.parse(card.dataset.productVariants);
                const group = {
                    variants,
                    selectedVariant: variants.length === 1 ? variants[0] : null,
                    control: card.querySelector('[data-store-cart-control]'),
                    status: card.querySelector('[data-store-cart-status]')
                };
                storeProductGroups.push(group);
                renderStoreProductCartControl(group);
            });
        }

        initializeStoreCart();
    </script>
</body>
</html>