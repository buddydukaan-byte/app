<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();

// Redirect to login if user is not authenticated
if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/ShopDeliverySettings.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';
require_once __DIR__ . '/../src/ShopBusinessDocuments.php';
require_once __DIR__ . '/../src/CustomerInvoiceSchema.php';
require_once __DIR__ . '/../src/ProductCategoryConfig.php';
$auth = new Auth();
$dashboardPdo = $auth->getDbConnection();
CustomerInvoiceSchema::ensureSellerProductSchema($dashboardPdo);
ShopDeliverySettings::ensureSchema($dashboardPdo);
ShopThemeSettings::ensureSchema($dashboardPdo);
ShopBusinessDocuments::ensureSchema($dashboardPdo);

// Handle store switching
if (isset($_GET['switch_store']) && is_numeric($_GET['switch_store'])) {
    $shop = $auth->getShopById((int)$_GET['switch_store'], $_SESSION['user_id']);
    if ($shop) {
        $_SESSION['current_shop_id'] = $shop['id'];
        $_SESSION['shop_name'] = $shop['name'];
        $_SESSION['shop_address'] = $shop['address'];
        $_SESSION['shop_city'] = $shop['city'];
        $_SESSION['shop_state'] = $shop['state'];
        $_SESSION['shop_pincode'] = $shop['pincode'];
        $_SESSION['shop_gst'] = $shop['gst_number'];
        $_SESSION['shop_category'] = $shop['category'];
        $_SESSION['shop_slug'] = $shop['slug'];
        header('Location: Dashboard.php?tab=dashboard');
        exit;
    }
}

// Handle new store creation
if (isset($_POST['create_store']) && !empty($_POST['new_store_name'])) {
    $shopData = [
        'name' => $_POST['new_store_name'],
        'category' => $_POST['new_store_category'] ?? 'grocery',
            'address' => '',
            'city' => '',
            'state' => '',
            'pincode' => '',
        'phone' => $_SESSION['user_phone'] ?? '',
        'email' => $_SESSION['user_email'] ?? '',
    ];
    $result = $auth->createShop($_SESSION['user_id'], $shopData);
    if ($result['success']) {
        $_SESSION['current_shop_id'] = $result['shop_id'];
        // Return JSON for AJAX requests
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Store created successfully!']);
            exit;
        }
        header('Location: Dashboard.php?tab=store');
        exit;
    } else {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Failed to create store']);
            exit;
        }
    }
}

// Fetch all shops for the user
require_once __DIR__ . '/../src/StoreUrl.php';
$allShops = $auth->getShopsByUserId($_SESSION['user_id']);

// Get the current shop from the session, or fall back to the user's first shop.
$currentShopId = isset($_SESSION['current_shop_id']) ? (int)$_SESSION['current_shop_id'] : null;
$shopData = null;
if ($currentShopId !== null && $currentShopId > 0) {
    $shopData = $auth->getShopById($currentShopId, (int)$_SESSION['user_id'], true);
}
if (!$shopData && !empty($allShops)) {
    $shopData = $allShops[0];
}
if ($shopData) {
    $currentShopId = (int)$shopData['id'];
    $_SESSION['current_shop_id'] = $currentShopId;
} else {
    $currentShopId = null;
    unset($_SESSION['current_shop_id']);
}

// Merge database data with session data (database takes priority)
$shopName = $shopData['name'] ?? $_SESSION['shop_name'] ?? '';
$shopAddress = $shopData['address'] ?? $_SESSION['shop_address'] ?? '';
$shopCity = $shopData['city'] ?? $_SESSION['shop_city'] ?? '';
$shopState = $shopData['state'] ?? $_SESSION['shop_state'] ?? '';
$shopPincode = $shopData['pincode'] ?? $_SESSION['shop_pincode'] ?? '';
$shopGst = $shopData['gst_number'] ?? $_SESSION['shop_gst'] ?? '';
$shopGstRegistrationType = 'unconfirmed';
if ($shopData) {
    $gstRegistrationStatement = $dashboardPdo->prepare(
        'SELECT gst_registration_type FROM shops WHERE id = ? AND user_id = ?'
    );
    $gstRegistrationStatement->execute([(int)$shopData['id'], (int)$_SESSION['user_id']]);
    $savedRegistrationType = $gstRegistrationStatement->fetchColumn();
    if (is_string($savedRegistrationType)) {
        $shopGstRegistrationType = $savedRegistrationType;
    }
}
$shopLogoUrl = $shopData['logo_url'] ?? '';
$shopTheme = ShopThemeSettings::getOrDefault(
    isset($shopData['store_theme']) ? (string)$shopData['store_theme'] : null
);
$shopBusinessDocuments = ShopBusinessDocuments::decode($shopData['business_documents'] ?? []);
$shopCategory = $shopData['category'] ?? $_SESSION['shop_category'] ?? '';
$shopEstablishedYear = $shopData['established_year'] ?? $_SESSION['shop_established_year'] ?? '';
$shopSlug = $shopData['slug'] ?? $_SESSION['shop_slug'] ?? '';
$storeIsOnline = in_array($shopData['is_online'] ?? false, [true, 1, '1', 't', 'true'], true);
$storePublicUrl = $shopData && $shopSlug ? getPublicStoreUrl($shopSlug) : '';
if (empty($_SESSION['store_slug_csrf_token'])) {
    $_SESSION['store_slug_csrf_token'] = bin2hex(random_bytes(32));
}
$storeSlugCsrfToken = (string)$_SESSION['store_slug_csrf_token'];
$deliveryMode = ($shopData['delivery_mode'] ?? 'buddydukaan') === 'self_delivery'
    ? 'self_delivery'
    : 'buddydukaan';
$deliveryRadiusKm = (int)($shopData['delivery_radius_km'] ?? 5);
$minimumOrderAmount = (float)($shopData['min_order_amount'] ?? 0);
$storeDeliveryFee = (float)($shopData['delivery_fee'] ?? 0);
$freeDeliveryAbove = (float)($shopData['free_delivery_above'] ?? 0);
$productCategories = $auth->getDbConnection()->query(
    'SELECT id, name FROM product_categories ORDER BY LOWER(name), id'
)->fetchAll(PDO::FETCH_ASSOC);
foreach ($productCategories as &$productCategory) {
    $productCategory['variant_fields'] = ProductCategoryConfig::fields(
        (string)$productCategory['name']
    );
}
unset($productCategory);
$productCategoriesJson = json_encode(
    $productCategories,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
);

// Operating hours from database
$operatingHours = [];
if (!empty($shopData['working_days'])) {
    $workingDays = $shopData['working_days'];
    if (is_string($workingDays)) {
        // Parse PostgreSQL array format: {1,2,3,4,5,6,7}
        $workingDays = str_replace(['{', '}'], '', $workingDays);
        $workingDays = array_map('intval', explode(',', $workingDays));
    }
    $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    foreach ($days as $index => $day) {
        $isOpen = in_array($index + 1, $workingDays);
        $operatingHours[$day] = [
            'open' => $isOpen ? 1 : 0,
            'open_time' => $shopData['opening_time'] ?? '09:00',
            'close_time' => $shopData['closing_time'] ?? '21:00',
        ];
    }
} else {
    // Default operating hours
    $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    foreach ($days as $day) {
        $operatingHours[$day] = [
            'open' => 1,
            'open_time' => '09:00',
            'close_time' => '21:00',
        ];
    }
}

// Determine active tab
$allowedTabs = ['dashboard', 'store', 'delivery', 'payments', 'analytics', 'settings'];
$activeTab = isset($_GET['tab']) && in_array($_GET['tab'], $allowedTabs, true) ? $_GET['tab'] : 'dashboard';

$tabLabels = [
    'dashboard' => 'Dashboard',
    'store' => 'Store',
    'delivery' => 'Delivery',
    'payments' => 'Payments',
    'analytics' => 'Analytics',
    'settings' => 'Settings',
];
$googleMapsApiKeyJson = json_encode(
    $_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Dashboard - BuddyDukaan">
    <title><?php echo htmlspecialchars($tabLabels[$activeTab]); ?> - BuddyDukaan</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #fafafa;
            --card: #ffffff;
            --text: #111827;
            --text-secondary: #475569;
            --text-muted: #6b7280;
            --border: #e5e7eb;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-light: #eff6ff;
            --success: #16a34a;
            --success-bg: #f0fdf4;
            --warning: #d97706;
            --warning-bg: #fffbeb;
            --error: #dc2626;
            --error-bg: #fef2f2;
            --sidebar-bg: #ffffff;
            --sidebar-text: #334155;
            --sidebar-hover: #f1f5f9;
            --sidebar-active: #dbeafe;
            --sidebar-active-text: #2563eb;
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
            border-radius: 6px; z-index: 10000; text-decoration: none; font-weight: 600;
        }
        .skip-link:focus { top: 16px; }

        /* Top navigation */
        .topbar {
            background: var(--card);
            border-bottom: 1px solid var(--border);
            position: sticky; top: 0; z-index: 100;
        }
        .topbar-inner {
            max-width: 100%; margin: 0 auto; padding: 0 24px;
            display: flex; align-items: center; justify-content: space-between; height: 64px;
        }
        .brand {
            display: flex; align-items: center; gap: 10px;
            font-size: 18px; font-weight: 700; color: var(--text);
            text-decoration: none;
        }
        .brand .dot { width: 8px; height: 8px; background: var(--primary); border-radius: 50%; }
        .topbar-right { display: flex; align-items: center; gap: 16px; }
        .user-info { display: flex; align-items: center; gap: 10px; font-size: 14px; color: var(--text-muted); }
        .user-name { color: var(--text); font-weight: 500; }
        .btn-logout {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 8px 16px; font-size: 14px; font-weight: 500;
            color: var(--text); background: transparent; border: 1px solid var(--border);
            border-radius: 6px; cursor: pointer; text-decoration: none; transition: var(--transition);
        }
        .btn-logout:hover { background: var(--sidebar-hover); border-color: var(--border); }

        /* Main layout with sidebar */
        .app-layout {
            display: flex;
            max-width: 100vw;
        }

        /* Sidebar */
        .sidebar {
            width: 260px;
            background: var(--sidebar-bg);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            height: calc(100vh - 64px);
            position: sticky; top: 64px;
        }
        .sidebar-header {
            display:none;
            padding: 24px;
            border-bottom: 1px solid var(--border);
        }
        .sidebar-brand {
            font-size: 18px; font-weight: 700; color: var(--text);
            text-decoration: none;
        }
        .sidebar-brand .dot { width: 8px; height: 8px; background: var(--primary); border-radius: 50%; }
        .nav-list {
            list-style: none;
            padding: 0; margin: 0;
            overflow-y: auto;
        }
        .nav-item {
            display: flex; align-items: center; gap: 12px;
            padding: 14px 24px;
            color: var(--sidebar-text);
            text-decoration: none;
            font-size: 14px; font-weight: 500;
            border-left: 3px solid transparent;
            transition: var(--transition);
            cursor: pointer;
        }
        .nav-item:hover {
            background: var(--sidebar-hover);
            color: var(--text);
        }
        .nav-item.active {
            background: var(--sidebar-active);
            color: var(--sidebar-active-text);
            border-left-color: var(--primary);
        }
        .nav-item .icon {
            width: 20px; height: 20px; display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }

        /* Store selector in sidebar */
        .store-selector {
            padding: 16px 24px;
            border-bottom: 1px solid var(--border);
        }
        .store-selector-label {
            font-size: 12px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 8px;
        }
        .store-dropdown {
            position: relative;
        }
        .store-dropdown-btn {
            width: 100%;
            display: flex; align-items: center; justify-content: space-between; gap: 8px;
            padding: 10px 12px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            color: var(--text);
            font-size: 14px;
            font-weight: 500;
            cursor: pointer;
            transition: var(--transition);
        }
        .store-dropdown-btn:hover {
            border-color: var(--primary);
        }
        .store-dropdown-btn .store-name {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .store-dropdown-menu {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            box-shadow: var(--shadow-lg);
            margin-top: 4px;
            z-index: 100;
            display: none;
            max-height: 200px;
            overflow-y: auto;
        }
        .store-dropdown-menu.show {
            display: block;
        }
        .store-dropdown-item {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 12px;
            color: var(--text);
            text-decoration: none;
            font-size: 13px;
            transition: var(--transition);
        }
        .store-dropdown-item:hover {
            background: var(--sidebar-hover);
        }
        .store-dropdown-item.active {
            background: var(--sidebar-active);
            color: var(--sidebar-active-text);
        }
        .store-dropdown-item .store-indicator {
            width: 8px; height: 8px; border-radius: 50%; background: var(--success); flex-shrink: 0;
        }
        .store-dropdown-divider {
            height: 1px; background: var(--border); margin: 4px 8px;
        }
        .store-dropdown-add {
            display: flex; align-items: center; gap: 8px;
            padding: 10px 12px;
            color: var(--primary);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: var(--transition);
        }
        .store-dropdown-add:hover {
            background: var(--primary-light);
        }

        /* Main content */
        .main-content {
            flex: 1;
            padding: 32px 24px;
            overflow-y: auto;
        }
        .page-header { margin-bottom: 32px; }
        .page-heading-row { display: flex; align-items: center; justify-content: space-between; gap: 20px; }
        .page-heading-copy { min-width: 0; }
        .page-title { font-size: 28px; font-weight: 700; color: var(--text); margin-bottom: 8px; }
        .page-subtitle { font-size: 15px; color: var(--text-muted); }
        .orders-cta {
            display: inline-flex; align-items: center; gap: 9px; flex-shrink: 0;
            padding: 12px 18px; border: 1px solid #15803d; border-radius: 999px;
            background: linear-gradient(135deg, #22c55e, #15803d); color: #fff;
            font-size: 15px; font-weight: 750; text-decoration: none;
            box-shadow: 0 0 0 4px rgba(34, 197, 94, .13), 0 8px 20px rgba(21, 128, 61, .24);
            transition: transform .18s ease, box-shadow .18s ease;
        }
        .orders-cta:hover { transform: translateY(-2px); box-shadow: 0 0 0 6px rgba(34, 197, 94, .18), 0 10px 24px rgba(21, 128, 61, .3); }
        .orders-cta-dot { width: 9px; height: 9px; border-radius: 50%; background: #fff; box-shadow: 0 0 0 4px rgba(255,255,255,.2); }
        @media (max-width: 640px) {
            .page-heading-row { align-items: flex-start; flex-direction: column; }
            .orders-cta { padding: 10px 15px; }
        }

        /* Tab content panels */
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        /* Sub-tabs */
        .sub-tabs { margin-bottom: 24px; border-bottom: 1px solid var(--border); }
        .sub-tab-list { display: flex; list-style: none; padding: 0; margin: 0; gap: 0; }
        .sub-tab-item { display: flex; align-items: center; gap: 8px; padding: 12px 20px; color: var(--text-muted); text-decoration: none; font-size: 14px; font-weight: 500; border-bottom: 2px solid transparent; transition: var(--transition); cursor: pointer; white-space: nowrap; }
        .sub-tab-item:hover { color: var(--text); background: var(--sidebar-hover); }
        .sub-tab-item.active { color: var(--primary); border-bottom-color: var(--primary); background: var(--primary-light); }
        .sub-tab-panel { display: none; }
        .sub-tab-panel.active { display: block; }
        .delivery-mode-options { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .delivery-mode-option { display: block; padding: 16px; border: 1px solid var(--border); border-radius: var(--radius-sm); cursor: pointer; }
        .delivery-mode-option:has(input:checked) { border-color: var(--primary); background: var(--primary-light); }
        .delivery-mode-option input { margin-right: 8px; }
        .delivery-mode-option strong { display: inline; }
        .delivery-mode-option p { margin: 6px 0 0 24px; color: var(--text-muted); font-size: 13px; line-height: 1.5; }
        .delivery-settings-actions { display: flex; align-items: center; gap: 12px; margin-top: 20px; }
        .delivery-settings-status { color: var(--text-muted); font-size: 13px; }
        #self-delivery-fields[hidden] { display: none; }
        @media (max-width: 640px) {
            .delivery-mode-options { grid-template-columns: 1fr; }
            .delivery-settings-actions { align-items: stretch; flex-direction: column; }
        }

        /* Stats cards */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 32px; }
        .stat-card {
            background: var(--card); border: 1px solid var(--border); border-radius: var(--radius);
            padding: 24px; box-shadow: var(--shadow);
        }
        .stat-label { font-size: 13px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 8px; }
        .stat-value { font-size: 32px; font-weight: 700; color: var(--text); }

        /* Welcome card */
        .welcome-card {
            background: var(--card); border: 1px solid var(--border); border-radius: var(--radius);
            padding: 32px; box-shadow: var(--shadow); margin-bottom: 32px;
        }
        .welcome-title { font-size: 20px; font-weight: 600; color: var(--text); margin-bottom: 8px; }
        .welcome-text { font-size: 15px; color: var(--text-muted); }

        .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 24px; }
        .card {
            background: var(--card); border: 1px solid var(--border); border-radius: var(--radius);
            padding: 24px; box-shadow: var(--shadow);
        }
        .card-title { font-size: 16px; font-weight: 600; color: var(--text); margin-bottom: 16px; }
        .detail-row { display: flex; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid var(--border); font-size: 14px; }
        .detail-row:last-child { border-bottom: none; }
        .detail-key { color: var(--text-muted); }
        .detail-value { color: var(--text); font-weight: 500; }

        .btn-primary {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 10px 20px; font-size: 14px; font-weight: 500;
            color: white; background: var(--primary); border: none; border-radius: 6px;
            cursor: pointer; text-decoration: none; transition: var(--transition);
        }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-primary:disabled { opacity: .55; cursor: not-allowed; }
        .store-url-editor { width: min(100%, 560px); margin-top: 20px; }
        .store-url-editor label { display: block; margin-bottom: 6px; font-size: 13px; font-weight: 600; }
        .store-url-input-wrap {
            display: flex; align-items: stretch; min-width: 0;
            border: 1px solid var(--border); border-radius: var(--radius-sm); overflow: hidden;
            background: var(--card);
        }
        .store-url-prefix {
            display: flex; align-items: center; padding: 0 10px;
            color: var(--text-muted); background: var(--bg); font-size: 13px; white-space: nowrap;
            border-right: 1px solid var(--border);
        }
        .store-url-input-wrap input {
            width: 100%; min-width: 0; padding: 11px 12px; border: 0;
            color: var(--text); background: transparent; font: inherit; outline: none;
        }
        .store-url-input-wrap:focus-within { border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); }
        .store-url-status { min-height: 20px; margin: 6px 0 10px; font-size: 13px; color: var(--text-muted); }
        .store-url-status[data-state="available"] { color: var(--success); }
        .store-url-status[data-state="unavailable"],
        .store-url-status[data-state="error"] { color: var(--error); }
        @media (max-width: 480px) {
            .store-url-prefix { padding: 0 7px; font-size: 11px; }
        }

        .placeholder {
            padding: 48px 24px; text-align: center; color: var(--text-muted);
        }
        .placeholder h3 { color: var(--text); margin-bottom: 8px; font-size: 18px; }

        /* Form styles */
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; }
        .form-group { display: flex; flex-direction: column; gap: 6px; }
        .form-group-full { grid-column: 1 / -1; }
        .form-group label { font-size: 13px; font-weight: 500; color: var(--text); }
        .form-group label.featured-product-toggle { display: flex; align-items: center; gap: 8px; cursor: pointer; }
        .form-group label.featured-product-toggle input[type="checkbox"] { width: 16px; height: 16px; flex: 0 0 16px; margin: 0; padding: 0; accent-color: var(--primary); }
        .form-group label.packaging-charge-toggle { display: flex; align-items: center; gap: 8px; cursor: pointer; }
        .form-group label.packaging-charge-toggle input[type="checkbox"] { width: 16px; height: 16px; flex: 0 0 16px; margin: 0; padding: 0; accent-color: var(--primary); }
        .form-group label .required { color: var(--error); }
        .category-variant-fields { grid-column: 1 / -1; padding: 16px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg); }
        .category-variant-fields h4 { margin: 0 0 12px; font-size: 14px; }
        .category-variant-fields .form-grid { margin: 0; }
        .product-type-control-row { display: flex; align-items: stretch; gap: 8px; }
        .product-type-control-row .searchable-dropdown { flex: 1; min-width: 0; }
        .save-product-type-btn { flex: 0 0 auto; align-self: flex-start; min-height: 42px; }
        .product-type-help { margin: 6px 0 0; color: var(--text-muted); font-size: 12px; line-height: 1.4; }
        .product-variants-section { grid-column: 1 / -1; }
        .product-variants-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
        .product-variants-heading h4 { margin: 0; font-size: 14px; }
        .product-variant-list { display: grid; gap: 12px; }
        .product-variant-row { padding: 16px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg); }
        .product-variant-row-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
        .product-variant-row-heading strong { font-size: 13px; }
        .product-variant-row .form-grid { margin: 0; }
        .product-variant-remove { padding: 6px 10px; color: var(--error); border-color: var(--error); }
        .form-group input, .form-group select {
            width: 100%; padding: 12px 14px; font-size: 14px; font-family: inherit;
            border: 1px solid var(--border); border-radius: var(--radius-sm);
            background: var(--card); color: var(--text);
            transition: border-color var(--transition), box-shadow var(--transition);
        }
        .form-group input:focus, .form-group select:focus {
            outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light);
        }
        .form-group input:read-only { background: var(--bg); color: var(--text-muted); }
        .store-theme-label { font-size: 13px; font-weight: 500; color: var(--text); }
        .form-group input::placeholder { color: var(--text-muted); opacity: 0.7; }
        .store-theme-options { display: grid; grid-template-columns: repeat(8, minmax(0, 1fr)); gap: 8px; }
        .store-theme-option {
            position: relative; display: flex; flex-direction: column; align-items: stretch; gap: 6px;
            min-width: 0; padding: 5px 3px; border: 1px solid var(--border); border-radius: 10px;
            background: var(--card); color: var(--text-secondary); font-size: 11px;
            text-align: center; cursor: pointer;
            transition: border-color var(--transition), background var(--transition), box-shadow var(--transition);
        }
        .store-theme-option:hover { border-color: var(--theme-color); }
        .store-theme-option:has(input:checked) {
            border-color: var(--theme-color); background: var(--card);
            box-shadow: 0 0 0 1px var(--theme-color);
        }
        .store-theme-option:focus-within { outline: 2px solid var(--primary); outline-offset: 2px; }
        .store-theme-option input {
            position: absolute; width: 1px; height: 1px; margin: -1px;
            padding: 0; border: 0; opacity: 0; overflow: hidden;
            clip: rect(0, 0, 0, 0); white-space: nowrap;
        }
        .store-theme-swatch {
            position: relative; display: block; width: 100%; height: 30px;
            border-radius: 6px; background: var(--theme-color);
            background: linear-gradient(135deg, var(--theme-color), color-mix(in srgb, var(--theme-color), #111827 25%));
        }
        @media (max-width: 640px) {
            .store-theme-options { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        }
        @media (min-width: 1024px) {
            .store-identity-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .store-theme-field { grid-column: span 2; }
        }
        .store-theme-option input:checked + .store-theme-swatch::after {
            content: "✓"; position: absolute; top: 50%; left: 50%;
            transform: translate(-50%, -50%); color: #fff; font-size: 16px;
            font-weight: 700; text-shadow: 0 1px 3px rgba(0, 0, 0, 0.45);
        }
        .form-hint { font-size: 12px; color: var(--text-muted); margin: 4px 0 0; }
        .shop-logo-upload { display: flex; align-items: center; flex-wrap: wrap; gap: 16px; }
        .shop-logo-preview {
            width: 112px; height: 112px; display: grid; place-items: center;
            overflow: hidden; border: 1px solid var(--border); border-radius: var(--radius-sm);
            color: var(--text-muted); background: var(--bg); font-size: 13px;
        }
        .shop-logo-preview img { width: 100%; height: 100%; object-fit: cover; }
        .shop-logo-upload-control { flex: 1; min-width: 220px; }
        .shop-logo-upload-control input[type="file"] { padding: 8px; }
        .store-address-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 8px; }
        .store-location-status { min-height: 18px; }
        .business-documents-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px; margin-top: 12px; }
        .business-document-field { min-width: 0; padding: 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg); }
        .business-document-field label { display: block; margin-bottom: 8px; font-size: 13px; font-weight: 600; color: var(--text); }
        .business-document-required { color: var(--error); }
        .business-document-field input { width: 100%; }
        .business-document-preview { display: flex; align-items: flex-start; gap: 10px; margin-top: 10px; }
        .business-document-preview img { width: 88px; height: 88px; object-fit: contain; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); }
        .business-document-preview-hint { color: var(--text-muted); font-size: 12px; line-height: 1.4; }
        .store-location-dialog {
            width: min(680px, calc(100vw - 32px));
            max-width: none;
            max-height: 90vh;
            padding: 0;
            overflow: auto;
            border: 1px solid var(--border);
            border-radius: var(--radius);
            background: var(--card);
            color: var(--text);
            box-shadow: var(--shadow-lg);
        }
        .store-location-dialog::backdrop { background: rgba(15, 23, 42, .55); }
        .store-location-dialog-inner { padding: 24px; }
        .store-location-dialog-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 20px; }
        .store-location-dialog-header h3 { margin: 0 0 5px; font-size: 19px; }
        .store-location-dialog-header p { color: var(--text-muted); font-size: 13px; }
        .store-location-search-row { display: flex; gap: 8px; }
        .store-location-search-row input {
            flex: 1; min-width: 0; padding: 12px 14px; border: 1px solid var(--border);
            border-radius: var(--radius-sm); background: var(--card); color: var(--text); font: inherit;
        }
        .store-location-search-row input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); }
        .store-location-search-row button { flex-shrink: 0; }
        .store-location-suggestions {
            max-height: 220px; margin-top: 6px; overflow-y: auto;
            border: 1px solid var(--border); border-radius: var(--radius-sm);
            background: var(--card); box-shadow: var(--shadow);
        }
        .store-location-suggestions[hidden], .store-location-branding[hidden],
        .store-location-preview[hidden], .store-location-map[hidden] { display: none; }
        .store-location-suggestion {
            display: block; width: 100%; padding: 11px 12px; border: 0;
            color: var(--text); text-align: left; background: var(--card); cursor: pointer;
        }
        .store-location-suggestion + .store-location-suggestion { border-top: 1px solid var(--border); }
        .store-location-suggestion:hover, .store-location-suggestion:focus { outline: 0; background: var(--primary-light); }
        .store-location-branding { display: flex; justify-content: flex-end; padding: 7px 3px 0; }
        .store-location-branding img { width: 120px; height: 14px; object-fit: contain; }
        .store-location-note { margin: 9px 0 0; color: var(--text-muted); font-size: 12px; }
        .store-location-error { min-height: 20px; margin: 10px 0 0; color: var(--error); font-size: 13px; }
        .store-location-preview { margin-top: 16px; }
        .store-location-preview-label { margin: 0 0 10px; font-size: 14px; font-weight: 600; }
        .store-location-map { width: 100%; height: 280px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg); }
        .store-location-confirm { margin-top: 14px; }
        .searchable-dropdown { position: relative; }
        .searchable-dropdown-trigger {
            width: 100%; display: flex; align-items: center; justify-content: space-between;
            padding: 12px 14px; font-size: 14px; font-family: inherit; text-align: left;
            border: 1px solid var(--border); border-radius: var(--radius-sm);
            background: var(--card); color: var(--text); cursor: pointer;
        }
        .searchable-dropdown-trigger:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); }
        .searchable-dropdown-trigger:disabled { opacity: 0.6; cursor: not-allowed; }
        .searchable-dropdown-menu {
            position: absolute; top: calc(100% + 4px); left: 0; right: 0; z-index: 20;
            padding: 8px; border: 1px solid var(--border); border-radius: var(--radius-sm);
            background: var(--card); box-shadow: var(--shadow-lg);
        }
        .searchable-dropdown-menu[hidden] { display: none; }
        .searchable-dropdown-search { margin-bottom: 6px; }
        .searchable-dropdown-options { max-height: 200px; overflow-y: auto; }
        .searchable-dropdown-option {
            width: 100%; display: block; padding: 9px 10px; border: 0; border-radius: 4px;
            background: transparent; color: var(--text); text-align: left; font: inherit; cursor: pointer;
        }
        .searchable-dropdown-option:hover, .searchable-dropdown-option:focus { outline: none; background: var(--sidebar-hover); }
        .searchable-dropdown-empty { padding: 9px 10px; color: var(--text-muted); font-size: 13px; }

        .btn-secondary {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 10px 20px; font-size: 14px; font-weight: 500;
            color: var(--text); background: var(--bg); border: 1px solid var(--border); border-radius: 6px;
            cursor: pointer; text-decoration: none; transition: var(--transition);
        }
        .btn-secondary:hover { background: var(--sidebar-hover); border-color: var(--border); }

        /* Table styles */
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 16px; text-align: left; }
        th { font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid var(--border); }
        td { font-size: 14px; color: var(--text); border-bottom: 1px solid var(--border); }
        tr:last-child td { border-bottom: none; }
        tr:hover td { background: var(--sidebar-hover); }

        /* Status badges */
        .badge { display: inline-flex; align-items: center; padding: 4px 10px; font-size: 12px; font-weight: 500; border-radius: 100px; }
        .badge-active { background: var(--success-bg); color: var(--success); }
        .badge-inactive { background: var(--bg); color: var(--text-muted); }
        .badge-out-of-stock { background: var(--error-bg); color: var(--error); }
        .badge-low-stock { background: var(--warning-bg); color: var(--warning); }

        /* Action buttons */
        .action-btn { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text-muted); cursor: pointer; transition: var(--transition); }
        .action-btn:hover { background: var(--sidebar-hover); color: var(--text); border-color: var(--border); }
        .action-btn.delete:hover { background: var(--error-bg); color: var(--error); border-color: var(--error); }

        /* Modal styles */
        .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.5); display: none; align-items: center; justify-content: center; z-index: 1000; padding: 24px; }
        .modal-overlay.active { display: flex; }
        .modal { background: var(--card); border-radius: var(--radius); box-shadow: var(--shadow-lg); width: 100%; max-width: 560px; max-height: 90vh; overflow-y: auto; }
        .modal-header { display: flex; align-items: center; justify-content: space-between; padding: 20px 24px; border-bottom: 1px solid var(--border); }
        .modal-title { font-size: 18px; font-weight: 600; color: var(--text); }
        .modal-close { width: 36px; height: 36px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text-muted); cursor: pointer; display: flex; align-items: center; justify-content: center; transition: var(--transition); }
        .modal-close:hover { background: var(--sidebar-hover); color: var(--text); }
        .modal-body { padding: 24px; }
        .modal-footer { display: flex; justify-content: flex-end; gap: 12px; padding: 16px 24px; border-top: 1px solid var(--border); }
        .product-loading { display: inline-flex; align-items: center; justify-content: center; gap: 10px; }
        .product-loading-spinner { width: 18px; height: 18px; border: 2px solid var(--border); border-top-color: var(--primary); border-radius: 50%; animation: product-spin 0.8s linear infinite; }
        @keyframes product-spin { to { transform: rotate(360deg); } }

        @media (max-width: 768px) {
            .app-layout { flex-direction: column; }
            .sidebar {
                width: 100%;
                height: auto;
                position: static;
                border-right: none;
                border-bottom: 1px solid var(--border);
            }
            .sidebar-header { display: none; }
            .nav-list { display: flex; overflow-x: auto; padding-bottom: 8px; }
            .nav-item {
                padding: 12px 16px;
                white-space: nowrap;
                border-left: none;
                border-bottom: 3px solid transparent;
            }
            .nav-item.active { border-bottom-color: var(--primary); border-left: none; }
            .main-content { padding: 20px 16px; }
            .topbar-inner { padding: 0 16px; }
            .page-title { font-size: 22px; }
            .topbar-right { gap: 8px; }
            .user-info span { display: none; }
            .store-location-dialog-inner { padding: 18px; }
            .store-location-search-row { flex-direction: column; }
        }
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to main content</a>

    <nav class="topbar" aria-label="Top navigation">
        <div class="topbar-inner">
            <a href="Dashboard.php" class="brand" aria-label="BuddyDukaan home">
                <span class="dot" aria-hidden="true"></span>
                BuddyDukaan
            </a>
            <div class="topbar-right">
                <div class="user-info" aria-label="Signed in as">
                    <span class="user-name"><?php echo htmlspecialchars($_SESSION['user_name'] ?? 'User'); ?></span>
                    <span aria-hidden="true">•</span>
                    <span><?php echo htmlspecialchars($_SESSION['user_email'] ?? ''); ?></span>
                </div>
                <a href="logout.php" class="btn-logout" aria-label="Sign out">Sign out</a>
            </div>
        </div>
    </nav>

    <div class="app-layout">
        <aside class="sidebar" aria-label="Main navigation">
            <div class="sidebar-header">
                <a href="Dashboard.php" class="sidebar-brand">
                    <span class="dot" aria-hidden="true"></span>
                    BuddyDukaan
                </a>
            </div>
            
            <!-- Store Selector -->
            <div class="store-selector">
                <div class="store-selector-label">Current Store</div>
                <div class="store-dropdown" id="store-dropdown">
                    <button type="button" class="store-dropdown-btn" onclick="toggleStoreDropdown()">
                        <span class="store-name"><?php echo htmlspecialchars($shopName ?: 'Select a store'); ?></span>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0; color: var(--text-muted);">
                            <path d="M6 9l6 6 6-6"></path>
                        </svg>
                    </button>
                    <div class="store-dropdown-menu" id="store-dropdown-menu">
                        <?php if (!empty($allShops)): ?>
                            <?php foreach ($allShops as $shop): ?>
                                <a href="Dashboard.php?switch_store=<?php echo $shop['id']; ?>" class="store-dropdown-item <?php echo ($currentShopId == $shop['id']) ? 'active' : ''; ?>">
                                    <span class="store-indicator" style="background: <?php echo ($currentShopId == $shop['id']) ? 'var(--success)' : 'transparent'; ?>; border: <?php echo ($currentShopId == $shop['id']) ? 'none' : '1px solid var(--border)'; ?>;"></span>
                                    <span><?php echo htmlspecialchars($shop['name']); ?></span>
                                    <?php if ($currentShopId == $shop['id']): ?>
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-left: auto; color: var(--success);"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                    <?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="store-dropdown-item" style="color: var(--text-muted); justify-content: center; padding: 20px;">
                                No stores yet
                            </div>
                        <?php endif; ?>
                        <div class="store-dropdown-divider"></div>
                        <button type="button" class="store-dropdown-add" onclick="openCreateStoreModal()">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                            Create New Store
                        </button>
                    </div>
                </div>
            </div>
            
            <ul class="nav-list">
                <?php foreach ($allowedTabs as $tab): ?>
                    <li>
                        <a href="Dashboard.php?tab=<?php echo $tab; ?>" class="nav-item <?php echo $activeTab === $tab ? 'active' : ''; ?>" aria-current="<?php echo $activeTab === $tab ? 'true' : 'false'; ?>">
                            <span class="icon" aria-hidden="true">●</span>
                            <?php echo htmlspecialchars($tabLabels[$tab]); ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </aside>

        <main class="main-content" id="main">
            <header class="page-header">
                <div class="page-heading-row">
                    <div class="page-heading-copy">
                        <h1 class="page-title"><?php echo htmlspecialchars($tabLabels[$activeTab]); ?></h1>
                        <p class="page-subtitle">Welcome back, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'there'); ?>.</p>
                    </div>
                    <?php if ($activeTab === 'dashboard' && $currentShopId !== null): ?>
                        <a class="orders-cta" href="get_orders.php?shop_id=<?= (int)$currentShopId ?>">
                            <span class="orders-cta-dot" aria-hidden="true"></span>
                            Get the Orders
                        </a>
                    <?php endif; ?>
                </div>
            </header>

            <?php if ($activeTab === 'dashboard'): ?>
                <section class="tab-panel active" id="panel-dashboard">
                    <div class="stats-grid">
                        <div class="stat-card">
                            <div class="stat-label">Shop Name</div>
                            <div class="stat-value"><?php echo htmlspecialchars($_SESSION['shop_name'] ?? '—'); ?></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-label">Registered Email</div>
                            <div class="stat-value" style="font-size: 20px; word-break: break-all;"><?php echo htmlspecialchars($_SESSION['user_email'] ?? '—'); ?></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-label">User ID</div>
                            <div class="stat-value">#<?php echo htmlspecialchars($_SESSION['user_id'] ?? '—'); ?></div>
                        </div>
                    </div>

                    <div class="welcome-card">
                        <h2 class="welcome-title">Welcome to your dashboard</h2>
                        <p class="welcome-text">You're logged in to BuddyDukaan. Manage your shop, track orders, and grow your business from here.</p>
                    </div>

                    <div class="card" style="margin-top: 24px;">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap;">
                            <div>
                                <h3 class="card-title">Public Store Page</h3>
                                <?php if ($shopData): ?>
                                    <?php if ($shopSlug): ?>
                                        <p style="font-size:14px;color:var(--text-muted);margin-bottom:8px;">
                                            Share this link with customers:
                                        </p>
                                        <a id="public-store-url" href="<?php echo htmlspecialchars($storePublicUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                                            <?php echo htmlspecialchars($storePublicUrl, ENT_QUOTES, 'UTF-8'); ?>
                                        </a>
                                        <p style="margin-top:12px;">
                                            Page status:
                                            <span id="public-store-status" class="badge <?php echo $storeIsOnline ? 'badge-active' : 'badge-inactive'; ?>">
                                                <?php echo $storeIsOnline ? 'Active' : 'Deactivated'; ?>
                                            </span>
                                        </p>
                                    <?php endif; ?>
                                    <div class="store-url-editor" id="store-url-editor">
                                        <label for="store-url-slug">Choose your store URL</label>
                                        <div class="store-url-input-wrap">
                                            <span class="store-url-prefix">www.buddydukaan.com/</span>
                                            <input
                                                id="store-url-slug"
                                                type="text"
                                                value="<?php echo htmlspecialchars((string)$shopSlug, ENT_QUOTES, 'UTF-8'); ?>"
                                                placeholder="store-name"
                                                minlength="4"
                                                maxlength="80"
                                                autocomplete="off"
                                                autocapitalize="off"
                                                spellcheck="false"
                                                aria-describedby="store-url-help store-url-status"
                                            >
                                        </div>
                                        <p class="form-hint" id="store-url-help">Use at least 4 lowercase letters, numbers, and hyphens. We’ll check availability as you type. Changing this URL may break links you’ve already shared.</p>
                                        <p class="store-url-status" id="store-url-status" role="status" aria-live="polite">Enter a URL name to check availability.</p>
                                        <button
                                            type="button"
                                            class="btn-primary"
                                            id="save-store-url"
                                            data-shop-id="<?php echo (int)$shopData['id']; ?>"
                                            data-csrf-token="<?php echo htmlspecialchars($storeSlugCsrfToken, ENT_QUOTES, 'UTF-8'); ?>"
                                            disabled>
                                            Save URL
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <p style="font-size:14px;color:var(--text-muted);">
                                        Create a store in the Store tab to get its public page link.
                                    </p>
                                <?php endif; ?>
                            </div>
                            <?php if ($shopData && $shopSlug): ?>
                                <button
                                    type="button"
                                    id="store-status-toggle"
                                    class="<?php echo $storeIsOnline ? 'btn-secondary' : 'btn-primary'; ?>"
                                    data-shop-id="<?php echo (int)$shopData['id']; ?>"
                                    data-is-online="<?php echo $storeIsOnline ? '1' : '0'; ?>"
                                    onclick="togglePublicStorePage(this)">
                                    <?php echo $storeIsOnline ? 'Deactivate page' : 'Activate page'; ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="grid-2">
                        <div class="card">
                            <h3 class="card-title">Account Information</h3>
                            <div class="detail-row">
                                <span class="detail-key">Full Name</span>
                                <span class="detail-value"><?php echo htmlspecialchars($_SESSION['user_name'] ?? '—'); ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-key">Email</span>
                                <span class="detail-value"><?php echo htmlspecialchars($_SESSION['user_email'] ?? '—'); ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-key">Shop Name</span>
                                <span class="detail-value"><?php echo htmlspecialchars($_SESSION['shop_name'] ?? '—'); ?></span>
                            </div>
                        </div>

                        <div class="card">
                            <h3 class="card-title">Quick Actions</h3>
                            <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 16px;">Coming soon: manage products, orders, and shop settings.</p>
                            <a href="logout.php" class="btn-primary">Sign Out</a>
                        </div>
                    </div>
                </section>

            <?php elseif ($activeTab === 'store'): ?>
                <section class="tab-panel active" id="panel-store">
                    <?php
                    $allowedSubTabs = ['basic-info', 'products', 'delivery-settings', 'payments-settings'];
                    $activeSubTab = isset($_GET['subtab']) && in_array($_GET['subtab'], $allowedSubTabs, true) ? $_GET['subtab'] : 'basic-info';
                    $subTabLabels = [
                        'basic-info' => 'Basic Store Information',
                        'products' => 'Products',
                        'delivery-settings' => 'Delivery Settings',
                        'payments-settings' => 'Payments Settings',
                    ];
                    ?>
                    <div class="sub-tabs">
                        <ul class="sub-tab-list">
                            <?php foreach ($allowedSubTabs as $subTab): ?>
                                <li>
                                    <a href="Dashboard.php?tab=store&subtab=<?php echo $subTab; ?>" class="sub-tab-item <?php echo $activeSubTab === $subTab ? 'active' : ''; ?>">
                                        <?php echo htmlspecialchars($subTabLabels[$subTab]); ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>

                    <?php if ($activeSubTab === 'basic-info'): ?>
                        <div class="sub-tab-panel active" id="sub-basic-info">
                                                                                <form id="profile-form" class="profile-form">
                                            <input type="hidden" name="action" value="update_profile">
                                            <input type="hidden" name="shop_id" value="<?php echo $currentShopId !== null ? (int)$currentShopId : ''; ?>">
                                
                                            <!-- Store Identity -->
                                <div class="card">
                                                <h3 class="card-title">Store Identity</h3>
                                                <div class="form-grid store-identity-grid">
                                                    <div class="form-group">
                                                        <label for="shop_name">Shop Name <span class="required">*</span></label>
                                                                            <input type="text" id="shop_name" name="shop_name" value="<?php echo htmlspecialchars($shopName); ?>" required placeholder="e.g. Sharma Kirana Store">
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="owner_name">Owner Name <span class="required">*</span></label>
                                                        <input type="text" id="owner_name" name="owner_name" value="<?php echo htmlspecialchars($_SESSION['user_name'] ?? ''); ?>" required placeholder="e.g. Rajesh Sharma">
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="email">Email <span class="required">*</span></label>
                                                        <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($_SESSION['user_email'] ?? ''); ?>" required placeholder="rajesh@sharmakirana.com">
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="phone">Phone <span class="required">*</span></label>
                                                        <input type="tel" id="phone" name="phone" pattern="[6-9]\d{9}" value="<?php echo htmlspecialchars($shopData['phone'] ?? ''); ?>" placeholder="9876543210" required>
                                                    </div>
                                                    <div class="form-group form-group-full store-theme-field">
                                                        <span class="store-theme-label" id="store-theme-label">Store Page Color Theme</span>
                                                        <div class="store-theme-options" role="radiogroup" aria-labelledby="store-theme-label">
                                                            <?php foreach (ShopThemeSettings::THEMES as $themeValue => $themeLabel): ?>
                                                                <label class="store-theme-option" for="store_theme_<?php echo htmlspecialchars($themeValue, ENT_QUOTES, 'UTF-8'); ?>" style="--theme-color: <?php echo htmlspecialchars(ShopThemeSettings::COLORS[$themeValue], ENT_QUOTES, 'UTF-8'); ?>;">
                                                                    <input type="radio" id="store_theme_<?php echo htmlspecialchars($themeValue, ENT_QUOTES, 'UTF-8'); ?>" name="store_theme" value="<?php echo htmlspecialchars($themeValue, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $shopTheme === $themeValue ? 'checked' : ''; ?>>
                                                                    <span class="store-theme-swatch" aria-hidden="true"></span>
                                                                    <span><?php echo htmlspecialchars($themeLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                                                </label>
                                                            <?php endforeach; ?>
                                                        </div>
                                                        <p class="form-hint">Choose the accent color customers see on your public store page.</p>
                                                    </div>
                                                    <div class="form-group form-group-full">
                                                        <label for="shop-logo-upload">Shop Logo</label>
                                                        <div class="shop-logo-upload">
                                                            <div class="shop-logo-preview" id="shop-logo-preview-container">
                                                                <img id="shop-logo-preview" alt="Shop logo" data-saved-logo-url="<?php echo htmlspecialchars($shopLogoUrl, ENT_QUOTES, 'UTF-8'); ?>" <?php if ($shopLogoUrl !== ''): ?>src="<?php echo htmlspecialchars($shopLogoUrl, ENT_QUOTES, 'UTF-8'); ?>"<?php else: ?>hidden<?php endif; ?>>
                                                                <span id="shop-logo-placeholder" <?php echo $shopLogoUrl !== '' ? 'hidden' : ''; ?>>No logo uploaded</span>
                                                            </div>
                                                            <div class="shop-logo-upload-control">
                                                                <input type="file" id="shop-logo-upload" name="shop_logo" accept=".jpg,.png,image/jpeg,image/png">
                                                                <p class="form-hint">Upload a JPG or PNG image under 200 KB. Save the profile to publish your logo.</p>
                                                            </div>
                                                        </div>
                                                    </div>
                                    </div>
                                            </div>

                                            <!-- Store Address -->
                                            <div class="card" style="margin-top: 24px;">
                                                <h3 class="card-title">Store Address</h3>
                                                <div class="form-grid">
                                                    <div class="form-group form-group-full">
                                                        <label for="shop-address">Address <span class="required">*</span></label>
                                                        <div class="store-address-actions">
                                                            <button type="button" class="btn-primary" id="btn-open-location-picker">Choose location</button>
                                                        </div>
                                                        <input type="text" id="shop-address" name="shop_address" value="<?php echo htmlspecialchars($shopAddress); ?>" placeholder="Choose a location to set the store address" required readonly>
                                                        <input type="hidden" id="shop-latitude" name="shop_latitude" value="<?php echo htmlspecialchars((string)($shopData['latitude'] ?? '')); ?>">
                                                        <input type="hidden" id="shop-longitude" name="shop_longitude" value="<?php echo htmlspecialchars((string)($shopData['longitude'] ?? '')); ?>">
                                                        <input type="hidden" id="city" name="city" value="<?php echo htmlspecialchars($shopCity); ?>">
                                                        <input type="hidden" id="state" name="state" value="<?php echo htmlspecialchars($shopState); ?>">
                                                        <input type="hidden" id="pincode" name="pincode" value="<?php echo htmlspecialchars($shopPincode); ?>">
                                                        <p class="form-hint store-location-status" id="shop-location-status" role="status" aria-live="polite">
                                                            <?php if (!empty($shopData['latitude']) && !empty($shopData['longitude'])): ?>
                                                                Saved map pin: <?php echo htmlspecialchars($shopAddress); ?>
                                                            <?php else: ?>
                                                                Choose a map location to set the store address.
                                                            <?php endif; ?>
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Business Details -->
                                            <div class="card" style="margin-top: 24px;">
                                                <h3 class="card-title">Business Details</h3>
                                                <div class="form-grid">
                                                    <div class="form-group">
                                                        <label for="gst_number">GST Number</label>
                                                        <input type="text" id="gst_number" name="gst_number" value="<?php echo htmlspecialchars($shopGst); ?>" placeholder="e.g. 19ABCDE1234F1Z5" style="text-transform: uppercase;">
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="gst_registration_type">GST Registration Type</label>
                                                        <select id="gst_registration_type" name="gst_registration_type" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                            <option value="unconfirmed" <?php echo $shopGstRegistrationType === 'unconfirmed' ? 'selected' : ''; ?>>Not confirmed</option>
                                                            <option value="regular" <?php echo $shopGstRegistrationType === 'regular' ? 'selected' : ''; ?>>Regular GST registered</option>
                                                            <option value="composition" <?php echo $shopGstRegistrationType === 'composition' ? 'selected' : ''; ?>>Composition scheme</option>
                                                            <option value="unregistered" <?php echo $shopGstRegistrationType === 'unregistered' ? 'selected' : ''; ?>>Not GST registered</option>
                                                        </select>
                                                        <small>Choose the correct status. Tax invoices require complete seller details and HSN/GST data for every ordered product; otherwise the customer receives a receipt.</small>
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="shop_category">Store Category</label>
                                                        <select id="shop_category" name="shop_category" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                            <option value="">Select category</option>
                                                            <option value="grocery" <?php echo ($shopCategory === 'grocery') ? 'selected' : ''; ?>>Grocery / Kirana</option>
                                                            <option value="supermarket" <?php echo ($shopCategory === 'supermarket') ? 'selected' : ''; ?>>Supermarket</option>
                                                            <option value="pharmacy" <?php echo ($shopCategory === 'pharmacy') ? 'selected' : ''; ?>>Pharmacy / Medical</option>
                                                            <option value="bakery" <?php echo ($shopCategory === 'bakery') ? 'selected' : ''; ?>>Bakery</option>
                                                            <option value="dairy" <?php echo ($shopCategory === 'dairy') ? 'selected' : ''; ?>>Dairy / Milk Booth</option>
                                                            <option value="fruits_vegetables" <?php echo ($shopCategory === 'fruits_vegetables') ? 'selected' : ''; ?>>Fruits & Vegetables</option>
                                                            <option value="electronics" <?php echo ($shopCategory === 'electronics') ? 'selected' : ''; ?>>Electronics</option>
                                                            <option value="clothing" <?php echo ($shopCategory === 'clothing') ? 'selected' : ''; ?>>Clothing / Textiles</option>
                                                            <option value="hardware" <?php echo ($shopCategory === 'hardware') ? 'selected' : ''; ?>>Hardware</option>
                                                            <option value="stationery" <?php echo ($shopCategory === 'stationery') ? 'selected' : ''; ?>>Stationery / Books</option>
                                                            <option value="other" <?php echo ($shopCategory === 'other') ? 'selected' : ''; ?>>Other</option>
                                                        </select>
                                                    </div>
                                                    <div class="form-group form-group-full">
                                                        <label>Business Documents</label>
                                                        <p class="form-hint">Upload a clear document image to Google Drive, set access to “Anyone with the link”, then paste its link below. Required documents depend on your store category.</p>
                                                        <div id="business-documents-fields" class="business-documents-fields"></div>
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="established_year">Established Year</label>
                                                        <input type="number" id="established_year" name="established_year" value="<?php echo htmlspecialchars($shopEstablishedYear); ?>" min="1900" max="<?php echo date('Y'); ?>" placeholder="2020" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                    </div>
                                    </div>
                                            </div>

                                            <!-- Operating Hours -->
                                            <div class="card" style="margin-top: 24px;">
                                                <h3 class="card-title">Operating Hours</h3>
                                                                                            <p class="form-hint" style="margin-bottom: 16px;">Set opening and closing times for each day. Leave both empty for closed days.</p>
                                                                                            <div class="form-grid" id="operating-hours-grid">
                                                                                                <!-- Days will be populated by JavaScript -->
                                                                                            </div>
                                                                                        </div>
                                </div>

                                        </form>
                        <dialog id="storeLocationDialog" class="store-location-dialog" aria-labelledby="storeLocationTitle">
                           <div class="store-location-dialog-inner">
                               <div class="store-location-dialog-header">
                                   <div>
                                       <h3 id="storeLocationTitle">Choose store location</h3>
                                       <p>Use your current location or search for the store address. Confirm the pin to fill the store address fields.</p>
                                   </div>
                                   <button type="button" class="modal-close" id="closeStoreLocationDialog" aria-label="Close location picker">✕</button>
                               </div>
                               <button type="button" class="btn-primary" id="storeUseCurrentLocation">Use my current location</button>
                               <p class="store-location-note">Or search for an address, area, or landmark.</p>
                               <form id="storeLocationSearchForm" autocomplete="off">
                                   <div class="store-location-search-row" style="margin-top: 9px;">
                                       <input id="storeLocationSearch" type="search" maxlength="160" placeholder="Enter an address, area or landmark" aria-label="Search for a store location">
                                       <button type="submit" class="btn-primary" id="storeLocationSearchButton">Search</button>
                                   </div>
                               </form>
                               <div class="store-location-suggestions" id="storeLocationSuggestions" role="listbox" aria-label="Address suggestions" hidden></div>
                               <div class="store-location-branding" id="storeLocationBranding" hidden>
                                   <img src="https://maps.gstatic.com/mapfiles/api-3/images/powered-by-google-on-white3.png" alt="Powered by Google">
                               </div>
                               <p class="store-location-note">Suggestions appear as you type. Select one to preview it on the map, then confirm the pin.</p>
                               <p class="store-location-error" id="storeLocationError" role="status" aria-live="polite"></p>
                               <div class="store-location-preview" id="storeLocationPreview" hidden>
                                   <p class="store-location-preview-label" id="storeLocationPreviewLabel"></p>
                                   <div class="store-location-map" id="storeLocationMap" role="application" aria-label="Map showing the selected store location"></div>
                                   <button type="button" class="btn-primary store-location-confirm" id="storeUseSelectedLocation" disabled>Use this location</button>
                               </div>
                           </div>
                        </dialog>
                        </div>

                    <?php elseif ($activeSubTab === 'products'): ?>
                        <div class="sub-tab-panel active" id="sub-products">
                                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 16px;">
                                <h3 class="card-title">Products</h3>
                                            <div style="display: flex; gap: 12px;">
                                                <button class="btn-primary" onclick="openAddProductModal()">Add Product</button>
                                                <button class="btn-secondary" style="background: var(--bg); color: var(--text); border: 1px solid var(--border);" onclick="importProducts()">Import Excel</button>
                                            </div>
                            </div>
                            
                                        <!-- Product Stats -->
                                        <div class="stats-grid" style="margin-bottom: 24px;">
                                            <div class="stat-card">
                                                <div class="stat-label">Total Products</div>
                                                <div class="stat-value" id="product-stat-total">0</div>
                                            </div>
                                            <div class="stat-card">
                                                <div class="stat-label">Active</div>
                                                <div class="stat-value" id="product-stat-active">0</div>
                                            </div>
                                            <div class="stat-card">
                                                <div class="stat-label">Out of Stock</div>
                                                <div class="stat-value" id="product-stat-out">0</div>
                                            </div>
                                            <div class="stat-card">
                                                <div class="stat-label">Low Stock</div>
                                                <div class="stat-value" id="product-stat-low">0</div>
                                            </div>
                                        </div>

                                        <!-- Product Table -->
                            <div class="card">
                                            <div style="overflow-x: auto;">
                                                <table style="width: 100%; border-collapse: collapse;">
                                                    <thead>
                                                        <tr style="border-bottom: 1px solid var(--border); text-align: left;">
                                                            <th style="padding: 12px 16px; font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase;">Product</th>
                                                            <th style="padding: 12px 16px; font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase;">Category</th>
                                                            <th style="padding: 12px 16px; font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase;">Price</th>
                                                            <th style="padding: 12px 16px; font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase;">Stock</th>
                                                            <th style="padding: 12px 16px; font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase;">Status</th>
                                                            <th style="padding: 12px 16px; font-weight: 600; color: var(--text-muted); font-size: 12px; text-transform: uppercase;">Actions</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="products-table-body">
                                                        <tr>
                                                            <td colspan="6" style="padding: 48px; text-align: center; color: var(--text-muted);">
                                                                <span class="product-loading" role="status"><span class="product-loading-spinner" aria-hidden="true"></span>Loading your products...</span>
                                                            </td>
                                                        </tr>
                                                    </tbody>
                                                </table>
                                            </div>
                            </div>
                        </div>

                    <?php elseif ($activeSubTab === 'delivery-settings'): ?>
                        <div class="sub-tab-panel active" id="sub-delivery-settings">
                            <div class="card">
                                <h3 class="card-title">Who delivers your products?</h3>
                                <p style="color: var(--text-muted); margin-bottom: 20px;">
                                    Choose whether BuddyDukaan manages delivery or your store handles it directly.
                                </p>
                                <form id="delivery-settings-form">
                                    <input type="hidden" name="shop_id" value="<?= $currentShopId !== null ? (int)$currentShopId : '' ?>">
                                    <div class="delivery-mode-options">
                                        <label class="delivery-mode-option">
                                            <input type="radio" name="delivery_mode" value="buddydukaan" <?= $deliveryMode === 'buddydukaan' ? 'checked' : '' ?>>
                                            <strong>BuddyDukaan delivery</strong>
                                            <p>Use the delivery rules configured by the Admin portal, including routing and delivery partner assignment.</p>
                                        </label>
                                        <label class="delivery-mode-option">
                                            <input type="radio" name="delivery_mode" value="self_delivery" <?= $deliveryMode === 'self_delivery' ? 'checked' : '' ?>>
                                            <strong>Deliver by my store</strong>
                                            <p>Customers can choose this store explicitly. Your store is responsible for fulfilment and customer support.</p>
                                        </label>
                                    </div>

                                    <div id="self-delivery-fields" class="form-grid" style="margin-top: 24px;" <?= $deliveryMode === 'buddydukaan' ? 'hidden' : '' ?>>
                                        <div class="form-group">
                                            <label for="delivery_radius_km">Delivery Radius (km)</label>
                                            <input type="number" id="delivery_radius_km" name="delivery_radius_km" min="1" max="50" value="<?= (int)$deliveryRadiusKm ?>" step="1">
                                        </div>
                                        <div class="form-group">
                                            <label for="min_order_amount">Minimum Order Value (₹)</label>
                                            <input type="number" id="min_order_amount" name="min_order_amount" min="0" value="<?= number_format($minimumOrderAmount, 2, '.', '') ?>" step="0.01">
                                        </div>
                                        <div class="form-group">
                                            <label for="delivery_fee">Delivery Fee (₹)</label>
                                            <input type="number" id="delivery_fee" name="delivery_fee" min="0" value="<?= number_format($storeDeliveryFee, 2, '.', '') ?>" step="0.01">
                                        </div>
                                        <div class="form-group">
                                            <label for="free_delivery_above">Free Delivery Above (₹)</label>
                                            <input type="number" id="free_delivery_above" name="free_delivery_above" min="0" value="<?= number_format($freeDeliveryAbove, 2, '.', '') ?>" step="0.01">
                                        </div>
                                    </div>

                                    <div class="delivery-settings-actions">
                                        <button type="submit" class="btn-primary" id="delivery-settings-save">Save delivery settings</button>
                                        <span id="delivery-settings-status" class="delivery-settings-status" role="status" aria-live="polite"></span>
                                    </div>
                                </form>
                            </div>
                        </div>

                    <?php elseif ($activeSubTab === 'payments-settings'): ?>
                        <div class="sub-tab-panel active" id="sub-payments-settings">
                            <div class="card">
                                            <h3 class="card-title">Payment Methods</h3>
                                            <div class="form-grid">
                                                <div class="form-group form-group-full">
                                                    <label>
                                                        <input type="checkbox" name="cod_enabled" value="1" checked style="margin-right: 8px;"> Cash on Delivery (COD)
                                                    </label>
                                                </div>
                                                <div class="form-group form-group-full">
                                                    <label>
                                                        <input type="checkbox" name="upi_enabled" value="1" style="margin-right: 8px;"> UPI (QR Code)
                                                    </label>
                                                </div>
                                                <div class="form-group form-group-full">
                                                    <label>
                                                        <input type="checkbox" name="card_enabled" value="1" style="margin-right: 8px;"> Credit/Debit Cards
                                                    </label>
                                                </div>
                                                <div class="form-group form-group-full">
                                                    <label>
                                                        <input type="checkbox" name="wallet_enabled" value="1" style="margin-right: 8px;"> Digital Wallets (Paytm, PhonePe, etc.)
                                                    </label>
                                                </div>
                                                <div class="form-group form-group-full">
                                                    <label>
                                                        <input type="checkbox" name="netbanking_enabled" value="1" style="margin-right: 8px;"> Net Banking
                                                    </label>
                                                </div>
                                </div>
                                        </div>

                                        <div class="card" style="margin-top: 24px;">
                                            <h3 class="card-title">Payment Gateway Configuration</h3>
                                            <div class="form-grid">
                                                <div class="form-group">
                                                    <label for="gateway_provider">Gateway Provider</label>
                                                    <select id="gateway_provider" name="gateway_provider" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                        <option value="">Select provider</option>
                                                        <option value="razorpay">Razorpay</option>
                                                        <option value="payu">PayU</option>
                                                        <option value="cashfree">Cashfree</option>
                                                        <option value="phonepe">PhonePe</option>
                                                        <option value="stripe">Stripe</option>
                                                        <option value="other">Other</option>
                                                    </select>
                                                </div>
                                                <div class="form-group">
                                                    <label for="merchant_id">Merchant ID</label>
                                                    <input type="text" id="merchant_id" name="merchant_id" placeholder="Enter Merchant ID" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                </div>
                                                <div class="form-group">
                                                    <label for="api_key">API Key</label>
                                                    <input type="password" id="api_key" name="api_key" placeholder="Enter API Key" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                </div>
                                                <div class="form-group">
                                                    <label for="api_secret">API Secret</label>
                                                    <input type="password" id="api_secret" name="api_secret" placeholder="Enter API Secret" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                </div>
                                                <div class="form-group form-group-full">
                                                    <label>
                                                        <input type="checkbox" name="test_mode" value="1" checked style="margin-right: 8px;"> Test Mode
                                                    </label>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="card" style="margin-top: 24px;">
                                            <h3 class="card-title">Settlement Settings</h3>
                                            <div class="form-grid">
                                                <div class="form-group">
                                                    <label for="settlement_cycle">Settlement Cycle</label>
                                                    <select id="settlement_cycle" name="settlement_cycle" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                        <option value="daily">Daily (T+1)</option>
                                                        <option value="weekly">Weekly</option>
                                                        <option value="monthly">Monthly</option>
                                                    </select>
                                                </div>
                                                <div class="form-group">
                                                    <label for="bank_account">Bank Account Number</label>
                                                    <input type="text" id="bank_account" name="bank_account" placeholder="Enter account number" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                </div>
                                                <div class="form-group">
                                                    <label for="ifsc_code">IFSC Code</label>
                                                    <input type="text" id="ifsc_code" name="ifsc_code" placeholder="e.g. SBIN0001234" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px; text-transform: uppercase;">
                                                </div>
                                                <div class="form-group">
                                                    <label for="account_holder">Account Holder Name</label>
                                                    <input type="text" id="account_holder" name="account_holder" placeholder="As per bank records" style="width: 100%; padding: 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 14px;">
                                                </div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

            <?php elseif ($activeTab === 'delivery'): ?>
                <section class="tab-panel active" id="panel-delivery">
                    <div class="card">
                        <h3 class="card-title">Orders assigned to this store</h3>
                        <p>Review the products this store needs to fulfill and its recorded, profit-capped delivery contribution.</p>
                        <?php if ($currentShopId !== null): ?>
                            <a class="btn-primary" href="orders.php">View shop orders</a>
                        <?php else: ?>
                            <p>Create or select a store to view its orders.</p>
                        <?php endif; ?>
                    </div>
                </section>

            <?php elseif ($activeTab === 'payments'): ?>
                <section class="tab-panel active" id="panel-payments">
                    <div class="placeholder">
                        <h3>Payments</h3>
                        <p>View and manage your payments here.</p>
                    </div>
                </section>

            <?php elseif ($activeTab === 'analytics'): ?>
                <section class="tab-panel active" id="panel-analytics">
                    <div class="placeholder">
                        <h3>Analytics</h3>
                        <p>View your shop analytics and reports here.</p>
                    </div>
                </section>

            <?php elseif ($activeTab === 'settings'): ?>
                <section class="tab-panel active" id="panel-settings">
                    <div class="placeholder">
                        <h3>Settings</h3>
                        <p>Configure your account and shop settings here.</p>
                    </div>
                </section>
            <?php endif; ?>
        </main>
    </div>

                <!-- Theme System - matches login.php and store.php -->
                <script>
                    (function() {
                        const themes = ['ocean', 'sunset', 'forest', 'violet', 'rose', 'amber', 'cyan', 'indigo'];
                        const savedTheme = sessionStorage.getItem('buddydukaan-theme');
                        let theme;
                        if (savedTheme) {
                            const availableThemes = themes.filter(t => t !== savedTheme);
                            theme = availableThemes[Math.floor(Math.random() * availableThemes.length)];
                        } else {
                            theme = themes[Math.floor(Math.random() * themes.length)];
                        }
                        document.documentElement.setAttribute('data-theme', theme);
                        sessionStorage.setItem('buddydukaan-theme', theme);
                    })();
                </script>

                <script>

                                        const STORE_GOOGLE_MAPS_API_KEY = <?php echo $googleMapsApiKeyJson; ?>;
                                        const storeLocationDialog = document.getElementById('storeLocationDialog');

                                        if (storeLocationDialog) {
                                            const storeAddressInput = document.getElementById('shop-address');
                                            const storeCityInput = document.getElementById('city');
                                            const storeStateInput = document.getElementById('state');
                                            const storePincodeInput = document.getElementById('pincode');
                                            const storeLatitudeInput = document.getElementById('shop-latitude');
                                            const storeLongitudeInput = document.getElementById('shop-longitude');
                                            const storeLocationStatus = document.getElementById('shop-location-status');
                                            const storeLocationSearch = document.getElementById('storeLocationSearch');
                                            const storeLocationSearchForm = document.getElementById('storeLocationSearchForm');
                                            const storeLocationSuggestions = document.getElementById('storeLocationSuggestions');
                                            const storeLocationBranding = document.getElementById('storeLocationBranding');
                                            const storeLocationPreview = document.getElementById('storeLocationPreview');
                                            const storeLocationPreviewLabel = document.getElementById('storeLocationPreviewLabel');
                                            const storeLocationMap = document.getElementById('storeLocationMap');
                                            const storeLocationError = document.getElementById('storeLocationError');
                                            const storeUseCurrentLocationButton = document.getElementById('storeUseCurrentLocation');
                                            const storeLocationSearchButton = document.getElementById('storeLocationSearchButton');
                                            const storeUseSelectedLocationButton = document.getElementById('storeUseSelectedLocation');
                                            let storeMapsLoader = null;
                                            let storePlacesPromise = null;
                                            let storeAutocompleteSessionToken = null;
                                            let storeSuggestionTimer = null;
                                            let storeSuggestionRequestId = 0;
                                            let storeMapInstance = null;
                                            let storeMapMarker = null;
                                            let pendingStoreLocation = null;

                                            function loadStoreGoogleMaps() {
                                                if (window.google && window.google.maps && window.google.maps.Geocoder) {
                                                    return Promise.resolve(new window.google.maps.Geocoder());
                                                }
                                                if (!STORE_GOOGLE_MAPS_API_KEY) {
                                                    return Promise.reject(new Error('Google location services are not configured. You can still enter the address manually.'));
                                                }
                                                if (!storeMapsLoader) {
                                                    storeMapsLoader = new Promise((resolve, reject) => {
                                                        const callbackName = 'buddyDukaanDashboardMapsReady';
                                                        window[callbackName] = () => {
                                                            delete window[callbackName];
                                                            if (window.google && window.google.maps && window.google.maps.Geocoder) {
                                                                resolve(new window.google.maps.Geocoder());
                                                            } else {
                                                                reject(new Error('Google location services could not start.'));
                                                            }
                                                        };
                                                        const script = document.createElement('script');
                                                        script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(STORE_GOOGLE_MAPS_API_KEY)}&callback=${callbackName}&loading=async`;
                                                        script.async = true;
                                                        script.onerror = () => {
                                                            delete window[callbackName];
                                                            reject(new Error('Google location services could not be loaded.'));
                                                        };
                                                        document.head.appendChild(script);
                                                    }).catch(error => {
                                                        storeMapsLoader = null;
                                                        throw error;
                                                    });
                                                }
                                                return storeMapsLoader;
                                            }

                                            function loadStorePlacesLibrary() {
                                                if (!storePlacesPromise) {
                                                    storePlacesPromise = loadStoreGoogleMaps()
                                                        .then(() => window.google.maps.importLibrary('places'))
                                                        .catch(error => {
                                                            storePlacesPromise = null;
                                                            throw error;
                                                        });
                                                }
                                                return storePlacesPromise;
                                            }

                                            function formatStoreCoordinates(latitude, longitude) {
                                                return `${Number(latitude).toFixed(4)}, ${Number(longitude).toFixed(4)}`;
                                            }

                                            function hideStoreLocationSuggestions() {
                                                storeLocationSuggestions.replaceChildren();
                                                storeLocationSuggestions.hidden = true;
                                                storeLocationBranding.hidden = true;
                                            }

                                            function renderStoreLocationPreview(location, notice = '') {
                                                hideStoreLocationSuggestions();
                                                pendingStoreLocation = location;
                                                storeLocationPreview.hidden = false;
                                                storeLocationPreviewLabel.textContent = location.label || formatStoreCoordinates(location.latitude, location.longitude);
                                                storeUseSelectedLocationButton.disabled = false;
                                                storeLocationError.textContent = notice;

                                                const maps = window.google && window.google.maps;
                                                if (!maps || !maps.Map || !maps.Marker) {
                                                    storeLocationMap.hidden = true;
                                                    storeLocationError.textContent = notice
                                                        ? `${notice} The map preview is unavailable; coordinates can still be selected.`
                                                        : 'The map preview is unavailable. You can still use this location.';
                                                    return;
                                                }

                                                storeLocationMap.hidden = false;
                                                const position = { lat: Number(location.latitude), lng: Number(location.longitude) };
                                                try {
                                                    if (!storeMapInstance) {
                                                        storeMapInstance = new maps.Map(storeLocationMap, {
                                                            center: position,
                                                            zoom: 16,
                                                            mapTypeControl: false,
                                                            streetViewControl: false,
                                                            fullscreenControl: false
                                                        });
                                                        storeMapMarker = new maps.Marker({
                                                            map: storeMapInstance,
                                                            position,
                                                            title: storeLocationPreviewLabel.textContent
                                                        });
                                                    } else {
                                                        storeMapInstance.setCenter(position);
                                                        storeMapInstance.setZoom(16);
                                                        storeMapMarker.setPosition(position);
                                                        storeMapMarker.setTitle(storeLocationPreviewLabel.textContent);
                                                    }
                                                    requestAnimationFrame(() => {
                                                        maps.event.trigger(storeMapInstance, 'resize');
                                                        storeMapInstance.setCenter(position);
                                                    });
                                                } catch (error) {
                                                    storeLocationMap.hidden = true;
                                                    storeLocationError.textContent = notice || 'The map preview could not be displayed.';
                                                    console.error('Could not display the store location map:', error);
                                                }
                                            }

                                            function findStoreAddressComponent(components, types) {
                                                const component = (components || []).find(item =>
                                                    item.types && types.some(type => item.types.includes(type))
                                                );
                                                return component ? (component.longText || component.long_name || '') : '';
                                            }

                                            function fetchStoreLocationSuggestions(query, requestId) {
                                                loadStorePlacesLibrary().then(places => {
                                                    if (requestId !== storeSuggestionRequestId || query !== storeLocationSearch.value.trim()) return;
                                                    if (!storeAutocompleteSessionToken) {
                                                        storeAutocompleteSessionToken = new places.AutocompleteSessionToken();
                                                    }
                                                    return places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                                                        input: query,
                                                        language: 'en-IN',
                                                        region: 'in',
                                                        sessionToken: storeAutocompleteSessionToken
                                                    });
                                                }).then(response => {
                                                    if (!response || requestId !== storeSuggestionRequestId || query !== storeLocationSearch.value.trim()) return;
                                                    const predictions = response.suggestions
                                                        .map(suggestion => suggestion.placePrediction)
                                                        .filter(Boolean);
                                                    if (predictions.length === 0) {
                                                        hideStoreLocationSuggestions();
                                                        storeLocationError.textContent = 'No suggestions found. Try a nearby area or landmark.';
                                                        return;
                                                    }
                                                    const fragment = document.createDocumentFragment();
                                                    predictions.forEach(prediction => {
                                                        const option = document.createElement('button');
                                                        option.type = 'button';
                                                        option.className = 'store-location-suggestion';
                                                        option.setAttribute('role', 'option');
                                                        option.textContent = prediction.text.toString();
                                                        option.addEventListener('click', async () => {
                                                            const activeRequestId = ++storeSuggestionRequestId;
                                                            hideStoreLocationSuggestions();
                                                            storeLocationError.textContent = 'Loading the selected address…';
                                                            storeUseSelectedLocationButton.disabled = true;
                                                            try {
                                                                const place = prediction.toPlace();
                                                                await place.fetchFields({ fields: ['location', 'formattedAddress', 'displayName', 'addressComponents'] });
                                                                if (activeRequestId !== storeSuggestionRequestId) return;
                                                                if (!place.location) throw new Error('Could not find a map point for that address.');
                                                                const label = place.formattedAddress
                                                                    || (place.displayName && place.displayName.text)
                                                                    || prediction.text.toString();
                                                                storeLocationSearch.value = label;
                                                                storeAutocompleteSessionToken = null;
                                                                renderStoreLocationPreview({
                                                                    latitude: place.location.lat(),
                                                                    longitude: place.location.lng(),
                                                                    label,
                                                                    addressComponents: place.addressComponents || []
                                                                });
                                                            } catch (error) {
                                                                storeLocationError.textContent = error.message || 'Could not load that address.';
                                                                storeUseSelectedLocationButton.disabled = !pendingStoreLocation;
                                                            }
                                                        });
                                                        fragment.appendChild(option);
                                                    });
                                                    storeLocationSuggestions.replaceChildren(fragment);
                                                    storeLocationSuggestions.hidden = false;
                                                    storeLocationBranding.hidden = false;
                                                    storeLocationError.textContent = '';
                                                }).catch(error => {
                                                    if (requestId !== storeSuggestionRequestId) return;
                                                    hideStoreLocationSuggestions();
                                                    storeLocationError.textContent = 'Live suggestions are unavailable. You can still search the full address.';
                                                    console.error('Could not fetch store address suggestions:', error);
                                                });
                                            }

                                            async function previewStoreCurrentLocation(latitude, longitude) {
                                                const location = {
                                                    latitude,
                                                    longitude,
                                                    label: formatStoreCoordinates(latitude, longitude),
                                                    addressComponents: []
                                                };
                                                let notice = '';
                                                try {
                                                    const geocoder = await loadStoreGoogleMaps();
                                                    const response = await geocoder.geocode({ location: { lat: latitude, lng: longitude } });
                                                    const result = response.results && response.results.length ? response.results[0] : null;
                                                    if (!result || !result.formatted_address) {
                                                        throw new Error('Google could not find a readable address for this location.');
                                                    }
                                                    location.label = result.formatted_address;
                                                    location.addressComponents = result.address_components || [];
                                                } catch (error) {
                                                    notice = error.message || 'Address lookup is unavailable.';
                                                    console.error('Could not resolve the store location address:', error);
                                                }
                                                renderStoreLocationPreview(location, notice);
                                            }

                                            document.getElementById('btn-open-location-picker').addEventListener('click', () => {
                                                storeLocationError.textContent = '';
                                                storeLocationDialog.showModal();
                                                const latitude = parseFloat(storeLatitudeInput.value);
                                                const longitude = parseFloat(storeLongitudeInput.value);
                                                if (Number.isFinite(latitude) && Number.isFinite(longitude)) {
                                                    const savedLocation = {
                                                        latitude,
                                                        longitude,
                                                        label: storeAddressInput.value.trim() || formatStoreCoordinates(latitude, longitude),
                                                        addressComponents: [],
                                                        preserveAddressFields: true
                                                    };
                                                    storeLocationSearch.value = savedLocation.label;
                                                    loadStoreGoogleMaps()
                                                        .then(() => renderStoreLocationPreview(savedLocation))
                                                        .catch(error => renderStoreLocationPreview(savedLocation, error.message));
                                                } else {
                                                    pendingStoreLocation = null;
                                                    storeLocationPreview.hidden = true;
                                                    storeUseSelectedLocationButton.disabled = true;
                                                    storeLocationSearch.value = '';
                                                    hideStoreLocationSuggestions();
                                                }
                                            });

                                            document.getElementById('closeStoreLocationDialog').addEventListener('click', () => {
                                                storeLocationDialog.close();
                                            });
                                            storeLocationDialog.addEventListener('click', event => {
                                                if (event.target === storeLocationDialog) storeLocationDialog.close();
                                            });

                                            storeUseCurrentLocationButton.addEventListener('click', () => {
                                                if (!navigator.geolocation) {
                                                    storeLocationError.textContent = 'Location access is not supported by this browser.';
                                                    return;
                                                }
                                                storeUseCurrentLocationButton.disabled = true;
                                                storeLocationSearchButton.disabled = true;
                                                storeUseSelectedLocationButton.disabled = true;
                                                storeLocationError.textContent = 'Allow location access in your browser when prompted.';
                                                navigator.geolocation.getCurrentPosition(
                                                    position => {
                                                        storeLocationError.textContent = 'Finding the address and map point…';
                                                        previewStoreCurrentLocation(position.coords.latitude, position.coords.longitude)
                                                            .finally(() => {
                                                                storeUseCurrentLocationButton.disabled = false;
                                                                storeLocationSearchButton.disabled = false;
                                                            });
                                                    },
                                                    error => {
                                                        const messages = {
                                                            1: 'Permission denied. Allow location access in your browser settings, then try again.',
                                                            2: 'Your location is unavailable. Check your device location settings and try again.',
                                                            3: 'The location request timed out. Please try again.'
                                                        };
                                                        storeLocationError.textContent = messages[error.code] || 'Could not get your location. Please try again.';
                                                        storeUseCurrentLocationButton.disabled = false;
                                                        storeLocationSearchButton.disabled = false;
                                                        storeUseSelectedLocationButton.disabled = !pendingStoreLocation;
                                                    },
                                                    { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
                                                );
                                            });

                                            storeLocationSearch.addEventListener('input', () => {
                                                storeLocationError.textContent = '';
                                                clearTimeout(storeSuggestionTimer);
                                                const query = storeLocationSearch.value.trim();
                                                const requestId = ++storeSuggestionRequestId;
                                                hideStoreLocationSuggestions();
                                                if (pendingStoreLocation) {
                                                    pendingStoreLocation = null;
                                                    storeLocationPreview.hidden = true;
                                                    storeUseSelectedLocationButton.disabled = true;
                                                }
                                                if (!query) {
                                                    storeAutocompleteSessionToken = null;
                                                    return;
                                                }
                                                if (query.length < 2) return;
                                                storeSuggestionTimer = setTimeout(() => {
                                                    fetchStoreLocationSuggestions(query, requestId);
                                                }, 250);
                                            });

                                            storeLocationSearchForm.addEventListener('submit', async event => {
                                                event.preventDefault();
                                                const query = storeLocationSearch.value.trim();
                                                clearTimeout(storeSuggestionTimer);
                                                storeSuggestionRequestId++;
                                                hideStoreLocationSuggestions();
                                                storeAutocompleteSessionToken = null;
                                                if (query.length < 2) {
                                                    storeLocationError.textContent = 'Enter at least 2 characters to search.';
                                                    return;
                                                }
                                                storeLocationSearchButton.disabled = true;
                                                storeUseCurrentLocationButton.disabled = true;
                                                storeUseSelectedLocationButton.disabled = true;
                                                storeLocationError.textContent = 'Searching for that address…';
                                                try {
                                                    const geocoder = await loadStoreGoogleMaps();
                                                    const response = await geocoder.geocode({ address: query, region: 'IN' });
                                                    const result = response.results && response.results.length ? response.results[0] : null;
                                                    if (!result || !result.geometry || !result.geometry.location || !result.formatted_address) {
                                                        throw new Error('No matching address found. Try a nearby area or landmark.');
                                                    }
                                                    renderStoreLocationPreview({
                                                        latitude: result.geometry.location.lat(),
                                                        longitude: result.geometry.location.lng(),
                                                        label: result.formatted_address,
                                                        addressComponents: result.address_components || []
                                                    });
                                                } catch (error) {
                                                    storeLocationError.textContent = error.message || 'Could not search that location. Please try again.';
                                                } finally {
                                                    storeLocationSearchButton.disabled = false;
                                                    storeUseCurrentLocationButton.disabled = false;
                                                    storeUseSelectedLocationButton.disabled = !pendingStoreLocation;
                                                }
                                            });

                                            storeUseSelectedLocationButton.addEventListener('click', () => {
                                                if (!pendingStoreLocation) return;
                                                const location = pendingStoreLocation;
                                                storeAddressInput.value = location.label;
                                                storeLatitudeInput.value = location.latitude;
                                                storeLongitudeInput.value = location.longitude;
                                                if (!location.preserveAddressFields && location.addressComponents.length > 0) {
                                                    storeCityInput.value = findStoreAddressComponent(location.addressComponents, ['locality', 'postal_town', 'administrative_area_level_2', 'sublocality']);
                                                    storeStateInput.value = findStoreAddressComponent(location.addressComponents, ['administrative_area_level_1']);
                                                    storePincodeInput.value = findStoreAddressComponent(location.addressComponents, ['postal_code']);
                                                }
                                                storeLocationStatus.textContent = `Map pin selected: ${location.label}`;
                                                storeLocationDialog.close();
                                                scheduleProfileAutoSave();
                                            });

                                        }

                                        function legacyOpenAddProductModal() {
                                            const modal = document.createElement('div');
                                        modal.className = 'modal-overlay active';
                                        modal.innerHTML = `
                                            <div class="modal">
                                                <div class="modal-header">
                                                    <h3 class="modal-title">Add New Product</h3>
                                                    <button class="modal-close" onclick="closeModal(this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
                                                </div>
                                                <div class="modal-body">
                                                    <form id="add-product-form">
                                                        <div class="form-grid">
                                                            <div class="form-group form-group-full">
                                                                <label for="product_name">Product Name <span class="required">*</span></label>
                                                                <input type="text" id="product_name" name="product_name" required placeholder="e.g. Amul Butter 100g">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="product_category">Category <span class="required">*</span></label>
                                                                <select id="product_category" name="product_category" required style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                                    <option value="">Select category</option>
                                                                    <option value="dairy">Dairy</option>
                                                                    <option value="bakery">Bakery</option>
                                                                    <option value="beverages">Beverages</option>
                                                                    <option value="snacks">Snacks</option>
                                                                    <option value="personal_care">Personal Care</option>
                                                                    <option value="household">Household</option>
                                                                    <option value="fruits_vegetables">Fruits & Vegetables</option>
                                                                    <option value="staples">Staples</option>
                                                                    <option value="other">Other</option>
                                                                </select>
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="product_price">Price (₹) <span class="required">*</span></label>
                                                                <input type="number" id="product_price" name="product_price" min="0" step="0.5" required placeholder="50.00" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="product_purchase_price">Purchase price (₹)</label>
                                                                <input type="number" id="product_purchase_price" name="purchase_price" min="0" step="0.01" placeholder="Optional; used for margin reports" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="product_mrp">MRP (₹)</label>
                                                                <input type="number" id="product_mrp" name="product_mrp" min="0" step="0.5" placeholder="55.00" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="product_stock">Stock Quantity <span class="required">*</span></label>
                                                                <input type="number" id="product_stock" name="product_stock" min="0" required placeholder="100" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="product_unit">Unit</label>
                                                                <select id="product_unit" name="product_unit" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                                    <option value="pcs">Pieces</option>
                                                                    <option value="kg">Kilogram</option>
                                                                    <option value="g">Gram</option>
                                                                    <option value="l">Liter</option>
                                                                    <option value="ml">Milliliter</option>
                                                                    <option value="pack">Pack</option>
                                                                </select>
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label for="product_description">Description</label>
                                                                <textarea id="product_description" name="product_description" rows="3" placeholder="Product description..." style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-family: inherit; resize: vertical;"></textarea>
                                                            </div>
                                                        </div>
                                                    </form>
                                                </div>
                                                <div class="modal-footer">
                                                    <button class="btn-secondary" onclick="closeModal(this)">Cancel</button>
                                                    <button class="btn-primary" onclick="saveProduct(this)">Save Product</button>
                                                </div>
                                            </div>
                                        `;
                                        document.body.appendChild(modal);
                                    }

                                    function closeModal(btn) {
                                        const modal = btn.closest('.modal-overlay');
                                        if (modal) {
                                            if (modal.querySelector('#product-category-dropdown')) {
                                                clearTimeout(productCatalogSearchTimer);
                                                productCatalogRequestId++;
                                                productTypeRequestId++;
                                            }
                                            modal.remove();
                                        }
                                    }

                                    function legacySaveProduct(btn) {
                                        const form = document.getElementById('add-product-form');
                                        const formData = new FormData(form);
                                        const product = Object.fromEntries(formData);
                                        
                                        // Add to table
                                        const tbody = document.getElementById('products-table-body');
                                        const emptyRow = tbody.querySelector('td[colspan="6"]');
                                        if (emptyRow) emptyRow.parentElement.remove();
                                        
                                        const row = document.createElement('tr');
                                        row.innerHTML = `
                                            <td>
                                                <div style="display: flex; align-items: center; gap: 12px;">
                                                    <div style="width: 40px; height: 40px; border-radius: var(--radius-sm); background: var(--bg); display: flex; align-items: center; justify-content: center;">
                                                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color: var(--text-muted);"><path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path><path d="M3 20V8"></path><path d="M21 20V8"></path></svg>
                                                    </div>
                                                    <div>
                                                        <div style="font-weight: 500;">${product.product_name}</div>
                                                        <div style="font-size: 12px; color: var(--text-muted);">${product.product_category}</div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>${product.product_category}</td>
                                            <td>₹${parseFloat(product.product_price).toFixed(2)}${product.product_mrp ? ' <span style="color: var(--text-muted); text-decoration: line-through; font-size: 12px;">₹' + parseFloat(product.product_mrp).toFixed(2) + '</span>' : ''}</td>
                                            <td>${product.product_stock} ${product.product_unit}</td>
                                            <td><span class="badge badge-active">Active</span></td>
                                            <td>
                                                <button class="action-btn" title="Edit"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg></button>
                                                <button class="action-btn delete" title="Delete"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg></button>
                                            </td>
                                        `;
                                        tbody.appendChild(row);
                                        
                                        // Update stats
                                        updateProductStats();
                                        closeModal(btn);
                                    }

                                    function legacyUpdateProductStats() {
                                        const rows = document.querySelectorAll('#products-table-body tr');
                                        let total = rows.length;
                                        let active = 0, outOfStock = 0, lowStock = 0;
                                        rows.forEach(row => {
                                            const stockCell = row.cells[3];
                                            if (stockCell) {
                                                const stock = parseInt(stockCell.textContent);
                                                if (stock === 0) outOfStock++;
                                                else if (stock < 10) lowStock++;
                                                else active++;
                                            }
                                        });
                                        document.querySelectorAll('.stat-card .stat-value')[0].textContent = total;
                                        document.querySelectorAll('.stat-card .stat-value')[1].textContent = active;
                                        document.querySelectorAll('.stat-card .stat-value')[2].textContent = outOfStock;
                                        document.querySelectorAll('.stat-card .stat-value')[3].textContent = lowStock;
                                    }

                                    function importProducts() {
                                        const modal = document.createElement('div');
                                        modal.className = 'modal-overlay active';
                                        modal.innerHTML = `
                                            <div class="modal">
                                                <div class="modal-header">
                                                    <h3 class="modal-title">Import Products from Excel</h3>
                                                    <button class="modal-close" type="button" onclick="closeModal(this)" aria-label="Close">×</button>
                                                </div>
                                                <div class="modal-body">
                                                    <p style="color: var(--text-muted); line-height: 1.6;">
                                                        Upload an Excel workbook with up to 500 products. Existing product variants in this store will be updated.
                                                    </p>
                                                    <form id="import-products-form">
                                                        <div class="form-group">
                                                            <label for="product_import_category">Category <span class="required">*</span></label>
                                                            <select id="product_import_category" name="category_id" required>
                                                                <option value="">Select a category</option>
                                                            </select>
                                                        </div>
                                                        <p style="margin: 12px 0 18px;">
                                                            <a id="product-import-template-link" href="#" download aria-disabled="true">Select a category to download its Excel template</a>
                                                        </p>
                                                        <div class="form-group">
                                                            <label for="product_xlsx_file">Excel file <span class="required">*</span></label>
                                                            <input type="file" id="product_xlsx_file" name="xlsx_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                                                        </div>
                                                        <p id="import-products-status" role="status" aria-live="polite" style="color: var(--text-muted); font-size: 13px;"></p>
                                                    </form>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn-secondary" onclick="closeModal(this)">Cancel</button>
                                                    <button type="button" class="btn-primary" id="import-products-submit">Import Products</button>
                                                </div>
                                            </div>
                                        `;
                                        document.body.appendChild(modal);

                                        const submitButton = modal.querySelector('#import-products-submit');
                                        const categorySelect = modal.querySelector('#product_import_category');
                                        const templateLink = modal.querySelector('#product-import-template-link');
                                        fetch('api/products.php?action=options', {
                                            headers: { 'Accept': 'application/json' }
                                        })
                                            .then(response => response.json())
                                            .then(result => {
                                                if (!result.success) throw new Error(result.message || 'Could not load categories.');
                                                result.categories.forEach(category => {
                                                    const option = document.createElement('option');
                                                    option.value = String(category.id);
                                                    option.textContent = category.name;
                                                    categorySelect.appendChild(option);
                                                });
                                            })
                                            .catch(error => {
                                                modal.querySelector('#import-products-status').textContent = error.message;
                                                modal.querySelector('#import-products-status').style.color = 'var(--error)';
                                            });
                                        categorySelect.addEventListener('change', () => {
                                            if (!categorySelect.value) {
                                                templateLink.href = '#';
                                                templateLink.setAttribute('aria-disabled', 'true');
                                                templateLink.textContent = 'Select a category to download its Excel template';
                                                return;
                                            }
                                            templateLink.href = 'api/products.php?action=template&category_id=' + encodeURIComponent(categorySelect.value);
                                            templateLink.removeAttribute('aria-disabled');
                                            templateLink.textContent = 'Download the ' + categorySelect.options[categorySelect.selectedIndex].text + ' Excel template';
                                        });
                                        submitButton.addEventListener('click', async () => {
                                            const form = modal.querySelector('#import-products-form');
                                            const status = modal.querySelector('#import-products-status');
                                            if (!form.reportValidity()) return;

                                            submitButton.disabled = true;
                                            submitButton.textContent = 'Importing…';
                                            status.textContent = 'Uploading and saving products…';
                                            try {
                                                const data = new FormData(form);
                                                data.set('action', 'import');
                                                const response = await fetch('api/products.php', {
                                                    method: 'POST',
                                                    body: data,
                                                    headers: { 'Accept': 'application/json' }
                                                });
                                                const result = await response.json();
                                                if (!response.ok || !result.success) {
                                                    throw new Error(result.message || 'Unable to import products.');
                                                }
                                                if (productListPromise) await productListPromise;
                                                const refreshed = await fetch('api/products.php', {
                                                    headers: { 'Accept': 'application/json' }
                                                });
                                                const refreshedResult = await refreshed.json();
                                                if (!refreshed.ok || !refreshedResult.success) {
                                                    throw new Error('Products were imported, but the list could not be refreshed.');
                                                }
                                                currentProducts = refreshedResult.products;
                                                renderProducts(currentProducts);
                                                closeModal(submitButton);
                                                showToast(result.message, 'success');
                                            } catch (error) {
                                                status.textContent = error.message;
                                                status.style.color = 'var(--error)';
                                                submitButton.disabled = false;
                                                submitButton.textContent = 'Import Products';
                                            }
                                        });
                                    }

                                    let productCatalog = [];
                                    let productCategories = <?= $productCategoriesJson ?>;
                                    let productTypes = [];
                                    let productTypeSelection = '';
                                    let productOptionsLoaded = true;
                                    let currentProducts = [];
                                    let productListPromise = null;
                                    let productCatalogCache = new Map();
                                    let productCatalogCategoryId = '';
                                    let productCatalogHasMore = false;
                                    let productCatalogLoading = false;
                                    let productCatalogSearchTimer = null;
                                    let productCatalogRequestId = 0;
                                    let productTypeRequestId = 0;

                                    function syncProductReturnPolicy(modal) {
                                        const selectedOptions = modal.querySelectorAll('input[name="return_replacement_options[]"]:checked');
                                        const windowInput = modal.querySelector('#product_return_replacement_window_days');
                                        const needsWindow = selectedOptions.length > 0;
                                        windowInput.disabled = !needsWindow;
                                        windowInput.required = Boolean(needsWindow);
                                        modal.querySelector('#product-return-window-group').hidden = !needsWindow;
                                    }

                                    function openAddProductModal(product = null) {
                                        productTypeSelection = '';
                                        productTypes = [];
                                        const modal = document.createElement('div');
                                        modal.className = 'modal-overlay active';
                                        modal.innerHTML = `
                                            <div class="modal">
                                                <div class="modal-header">
                                                    <h3 class="modal-title" id="product-modal-title">Add Product to Store</h3>
                                                    <button class="modal-close" type="button" onclick="closeModal(this)" aria-label="Close">×</button>
                                                </div>
                                                <div class="modal-body">
                                                    <form id="add-product-form">
                                                        <div class="form-grid">
                                                            <div class="form-group" id="product-category-selection-group">
                                                                <label for="product-category-trigger">Category <span class="required">*</span></label>
                                                                <div class="searchable-dropdown" id="product-category-dropdown">
                                                                    <input type="hidden" id="product_category" name="category_choice">
                                                                    <button type="button" class="searchable-dropdown-trigger" id="product-category-trigger" aria-haspopup="listbox" aria-expanded="false" aria-controls="product-category-options">
                                                                        <span id="product-category-label">Select category</span><span aria-hidden="true">▾</span>
                                                                    </button>
                                                                    <div class="searchable-dropdown-menu" id="product-category-menu" hidden>
                                                                        <input type="search" class="searchable-dropdown-search" id="product-category-search" placeholder="Search categories..." aria-label="Search categories" autocomplete="off">
                                                                        <div class="searchable-dropdown-options" id="product-category-options" role="listbox" aria-label="Categories"></div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="form-group" id="new-category-group" style="display:none;">
                                                                <label for="new_product_category">New category name <span class="required">*</span></label>
                                                                <input type="text" id="new_product_category" name="category_name" maxlength="100">
                                                            </div>
                                                            <div class="form-group form-group-full" id="product-type-group">
                                                                <label for="product-type-trigger">Product Type <span class="required">*</span></label>
                                                                <div class="product-type-control-row">
                                                                    <div class="searchable-dropdown" id="product-type-dropdown">
                                                                        <input type="hidden" id="product_type" name="product_type">
                                                                        <input type="hidden" id="product_type_id" name="product_type_id">
                                                                        <button type="button" class="searchable-dropdown-trigger" id="product-type-trigger" aria-haspopup="listbox" aria-expanded="false" aria-controls="product-type-options" disabled>
                                                                            <span id="product-type-label">Choose category first</span><span aria-hidden="true">▾</span>
                                                                        </button>
                                                                        <div class="searchable-dropdown-menu" id="product-type-menu" hidden>
                                                                            <input type="search" class="searchable-dropdown-search" id="product-type-search" placeholder="Search product types..." aria-label="Search product types" autocomplete="off">
                                                                            <div class="searchable-dropdown-options" id="product-type-options" role="listbox" aria-label="Product types"></div>
                                                                        </div>
                                                                    </div>
                                                                    <button type="button" class="btn-secondary save-product-type-btn" id="save-product-type" disabled>Save type</button>
                                                                </div>
                                                                <p class="product-type-help">Choose “+ Add a product type”, enter its name, then click <strong>Save type</strong> before adding variants.</p>
                                                            </div>
                                                            <div class="form-group form-group-full" id="new-product-type-group" style="display:none;">
                                                                <label for="new_product_type_name">New product type <span class="required">*</span></label>
                                                                <input type="text" id="new_product_type_name" name="new_product_type_name" maxlength="255" placeholder="e.g. Amul Cow Milk">
                                                            </div>
                                                            <div class="form-group form-group-full" id="product-selection-group">
                                                                <label for="product-trigger">Product <span class="required">*</span></label>
                                                                <div class="searchable-dropdown" id="product-dropdown">
                                                                    <input type="hidden" id="catalog_product_id" name="catalog_product_choice">
                                                                    <button type="button" class="searchable-dropdown-trigger" id="product-trigger" aria-haspopup="listbox" aria-expanded="false" aria-controls="product-options" disabled>
                                                                        <span id="product-label">Choose category first</span><span aria-hidden="true">▾</span>
                                                                    </button>
                                                                    <div class="searchable-dropdown-menu" id="product-menu" hidden>
                                                                        <input type="search" class="searchable-dropdown-search" id="product-search" placeholder="Search products..." aria-label="Search products" maxlength="100" autocomplete="off">
                                                                        <div class="searchable-dropdown-options" id="product-options" role="listbox" aria-label="Products"></div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="form-group form-group-full" id="editing-product-identity" style="display:none;">
                                                                <label>Product in this store</label>
                                                                <div id="editing-product-name" style="font-weight:600;color:var(--text);"></div>
                                                                <small>Product name and category are shared catalog details; edit the store-specific listing below.</small>
                                                            </div>
                                                            <div class="form-group form-group-full" id="new-product-group" style="display:none;">
                                                                <label for="new_product_name">New product name <span class="required">*</span></label>
                                                                <input type="text" id="new_product_name" name="product_name" maxlength="255">
                                                            </div>
                                                            <div class="product-variants-section" id="product-variants-section">
                                                                <div class="product-variants-heading">
                                                                    <h4>Product variants</h4>
                                                                    <button type="button" class="btn-secondary" id="add-product-variant">+ Add another variant</button>
                                                                </div>
                                                                <div class="product-variant-list" id="product-variant-list"></div>
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label for="product_hsn_code">HSN code <span class="required">*</span></label>
                                                                <div class="form-grid">
                                                                    <div class="form-group">
                                                                        <label for="hsn-search-mode">Find official HSN suggestions</label>
                                                                        <select id="hsn-search-mode">
                                                                            <option value="description">Search by goods description</option>
                                                                            <option value="code">Search by HSN code</option>
                                                                        </select>
                                                                    </div>
                                                                    <div class="form-group">
                                                                        <label for="hsn-search-input">Search</label>
                                                                        <div class="searchable-dropdown">
                                                                            <input type="search" class="searchable-dropdown-search" id="hsn-search-input" maxlength="80" autocomplete="off" placeholder="Enter at least 3 characters">
                                                                            <div class="searchable-dropdown-menu" id="hsn-suggestions" role="listbox" aria-label="Official HSN suggestions" hidden>
                                                                                <div class="searchable-dropdown-options"></div>
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                                <input type="text" id="product_hsn_code" name="hsn_code" required inputmode="numeric" pattern="([0-9]{4}|[0-9]{6}|[0-9]{8})" maxlength="8" placeholder="Select a suggestion or enter 4, 6, or 8 digits">
                                                                <input type="hidden" id="product_hsn_description" name="hsn_description">
                                                                <p class="form-hint" id="hsn-selection-status" role="status">No HSN code selected.</p>
                                                                <small>Suggestions come from the GST Portal. Confirm the classification for your product with your tax adviser.</small>
                                                                <a href="https://services.gst.gov.in/services/searchhsnsac" target="_blank" rel="noopener noreferrer">Open the GST Portal HSN search</a>
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label for="product_gst_rate">GST rate (%)</label>
                                                                <input type="number" id="product_gst_rate" name="gst_rate" min="0" max="100" step="0.01" placeholder="For example, enter the rate confirmed for this product">
                                                                <small>Listed prices include GST. For regular GST-registered stores, enter the applicable rate so the invoice can show the tax split.</small>
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label for="is_featured" class="featured-product-toggle">
                                                                    <input type="checkbox" id="is_featured" name="is_featured" value="1" required>
                                                                    <span>Featured product <span class="required">*</span></span>
                                                                </label>
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label>Product images</label>
                                                                <div id="product-image-inputs">
                                                                    <div class="product-image-entry" style="padding:12px;border:1px solid var(--border);border-radius:var(--radius-sm);margin-top:8px;">
                                                                        <div style="display:flex;gap:8px;align-items:center;">
                                                                            <input type="url" class="product-image-url" name="product_image_urls[]" placeholder="https://drive.google.com/file/d/FILE_ID/view" style="flex:1;">
                                                                            <button type="button" class="btn-secondary remove-product-image" aria-label="Remove image" disabled>Remove</button>
                                                                        </div>
                                                                        <div style="display:flex;align-items:center;gap:12px;margin-top:12px;">
                                                                            <div style="width:88px;height:88px;flex:0 0 88px;display:flex;align-items:center;justify-content:center;overflow:hidden;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);">
                                                                                <span class="product-image-preview-placeholder" style="padding:6px;color:var(--text-muted);font-size:11px;text-align:center;">Image preview</span>
                                                                                <img class="product-image-preview" alt="Product image preview" style="display:none;width:100%;height:100%;object-fit:contain;">
                                                                            </div>
                                                                            <span class="product-image-preview-hint" role="status" style="font-size:12px;color:var(--text-muted);">Paste a Drive link to preview this image.</span>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                                <button type="button" id="add-product-image" class="btn-secondary" style="margin-top:10px;">+ Add another image</button>
                                                                <small>Set sharing to “Anyone with the link can view”.</small>
                                                                <small>Up to 10 images. Each image will be shown in the public product slider.</small>
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label for="product_description">Description</label>
                                                                <textarea id="product_description" name="product_description" rows="3"></textarea>
                                                            </div>
                                                            <fieldset class="form-group form-group-full" style="border:0;padding:0;margin:0;">
                                                                <legend style="font-weight:600;margin-bottom:8px;">Return or replacement policy</legend>
                                                                <label style="display:flex;align-items:center;gap:8px;"><input type="checkbox" name="return_replacement_options[]" value="return" style="width:auto;margin:0;padding:0;"> Allow Return</label>
                                                                <label style="display:flex;align-items:center;gap:8px;"><input type="checkbox" name="return_replacement_options[]" value="replacement" style="width:auto;margin:0;padding:0;"> Allow Replacement</label>
                                                                <small>Select either or both. Leave both unchecked for no return or replacement. Eligible days are counted from delivery and apply to all variants.</small>
                                                            </fieldset>
                                                            <div class="form-group form-group-full" id="product-return-window-group" hidden>
                                                                <label for="product_return_replacement_window_days">Eligible for (days after delivery) <span class="required">*</span></label>
                                                                <input type="number" id="product_return_replacement_window_days" name="return_replacement_window_days" min="1" max="2147483647" step="1" disabled>
                                                            </div>
                                                        </div>
                                                    </form>
                                                </div>
                                                <div class="modal-footer">
                                                    <button class="btn-secondary" type="button" onclick="closeModal(this)">Cancel</button>
                                                    <button class="btn-primary" type="button" onclick="saveProduct(this)">Save Product</button>
                                                </div>
                                            </div>
                                        `;
                                        document.body.appendChild(modal);
                                        modal.querySelectorAll('input[name="return_replacement_options[]"]').forEach(input => {
                                            input.addEventListener('change', () => syncProductReturnPolicy(modal));
                                        });
                                        syncProductReturnPolicy(modal);
                                        initializeProductHsnLookup(modal, product);
                                        populateProductCategories();
                                        populateProductTypes();
                                        updateCatalogOptions();
                                        modal.querySelector('#product-category-trigger').addEventListener('click', () => {
                                            toggleSearchableDropdown(modal, 'product-category-dropdown');
                                        });
                                        modal.querySelector('#product-type-trigger').addEventListener('click', () => {
                                            toggleSearchableDropdown(modal, 'product-type-dropdown');
                                        });
                                        modal.querySelector('#product-trigger').addEventListener('click', () => {
                                            toggleSearchableDropdown(modal, 'product-dropdown');
                                        });
                                        modal.querySelector('#product-category-search').addEventListener('input', populateProductCategories);
                                        modal.querySelector('#product-type-search').addEventListener('input', populateProductTypes);
                                        modal.querySelector('#product-search').addEventListener('input', scheduleProductCatalogSearch);
                                        modal.querySelector('#new_product_category').addEventListener('input', () => updateCatalogOptions(true));
                                        modal.querySelector('#new_product_type_name').addEventListener('input', () => updateCatalogOptions(true));
                                        modal.querySelector('#save-product-type').addEventListener('click', saveNewProductType);
                                        modal.addEventListener('click', event => {
                                            if (!event.target.closest('.searchable-dropdown')) closeSearchableDropdowns(modal);
                                        });
                                        modal.addEventListener('keydown', event => {
                                            if (event.key === 'Escape') closeSearchableDropdowns(modal);
                                        });
                                        const imageInputs = modal.querySelector('#product-image-inputs');
                                        imageInputs.addEventListener('input', event => {
                                            if (event.target.matches('.product-image-url')) previewProductImage(event.target);
                                        });
                                        imageInputs.addEventListener('click', event => {
                                            if (event.target.matches('.remove-product-image')) {
                                                event.target.closest('.product-image-entry').remove();
                                                updateRemoveProductImageButtons();
                                            }
                                        });
                                        modal.querySelector('#add-product-image').addEventListener('click', addProductImageInput);
                                        modal.querySelector('#add-product-variant').addEventListener('click', () => {
                                            if (document.querySelectorAll('#product-variant-list .product-variant-row').length >= 50) {
                                                showToast('A product can have up to 50 variants.', 'error');
                                                return;
                                            }
                                            addProductVariantRow();
                                            updateCatalogOptions(true);
                                        });
                                        if (product) {
                                            populateProductEditModal(modal, product);
                                        } else {
                                            renderProductVariantRows('');
                                            loadProductOptions(modal);
                                        }
                                    }

                                    function initializeProductHsnLookup(modal, product) {
                                        const searchInput = modal.querySelector('#hsn-search-input');
                                        const searchMode = modal.querySelector('#hsn-search-mode');
                                        const suggestions = modal.querySelector('#hsn-suggestions');
                                        const options = suggestions.querySelector('.searchable-dropdown-options');
                                        const codeInput = modal.querySelector('#product_hsn_code');
                                        const descriptionInput = modal.querySelector('#product_hsn_description');
                                        const rateInput = modal.querySelector('#product_gst_rate');
                                        const status = modal.querySelector('#hsn-selection-status');
                                        const registrationType = document.getElementById('gst_registration_type');
                                        let requestController = null;
                                        let debounceTimer = null;

                                        codeInput.value = product ? String(product.hsn_code || '') : '';
                                        descriptionInput.value = product ? String(product.hsn_description || '') : '';
                                        rateInput.value = product && product.gst_rate !== null && product.gst_rate !== undefined
                                            ? String(product.gst_rate)
                                            : '';
                                        rateInput.required = Boolean(registrationType && registrationType.value === 'regular');
                                        codeInput.dataset.selectedHsn = codeInput.value;
                                        status.textContent = codeInput.value
                                            ? 'Saved HSN ' + codeInput.value + (descriptionInput.value ? ' - ' + descriptionInput.value : '')
                                            : 'No HSN code selected.';

                                        function closeSuggestions() {
                                            suggestions.hidden = true;
                                            options.replaceChildren();
                                        }

                                        function showMessage(message) {
                                            options.replaceChildren();
                                            const item = document.createElement('div');
                                            item.className = 'searchable-dropdown-empty';
                                            item.textContent = message;
                                            options.appendChild(item);
                                            suggestions.hidden = false;
                                        }

                                        function renderSuggestions(items) {
                                            options.replaceChildren();
                                            if (!items.length) {
                                                showMessage('No official matches found. Try another term or enter the code manually.');
                                                return;
                                            }

                                            items.forEach(item => {
                                                const button = document.createElement('button');
                                                button.type = 'button';
                                                button.className = 'searchable-dropdown-option';
                                                button.setAttribute('role', 'option');
                                                button.textContent = item.code + ' - ' + item.description;
                                                button.addEventListener('click', () => {
                                                    codeInput.value = item.code;
                                                    codeInput.dataset.selectedHsn = item.code;
                                                    descriptionInput.value = item.description;
                                                    status.textContent = 'Selected HSN ' + item.code + ' - ' + item.description;
                                                    searchInput.value = '';
                                                    closeSuggestions();
                                                });
                                                options.appendChild(button);
                                            });
                                            suggestions.hidden = false;
                                        }

                                        async function searchHsn() {
                                            const query = searchInput.value.trim();
                                            if (query.length < 3) {
                                                if (requestController) requestController.abort();
                                                closeSuggestions();
                                                return;
                                            }

                                            if (requestController) requestController.abort();
                                            requestController = new AbortController();
                                            const params = new URLSearchParams({
                                                q: query,
                                                search_by: searchMode.value
                                            });

                                            try {
                                                const response = await fetch('api/hsn-suggestions.php?' + params.toString(), {
                                                    headers: { 'Accept': 'application/json' },
                                                    signal: requestController.signal
                                                });
                                                const result = await response.json();
                                                if (!response.ok || !result.success) {
                                                    throw new Error(result.message || 'Unable to load HSN suggestions.');
                                                }
                                                if (modal.isConnected && searchInput.value.trim() === query) {
                                                    renderSuggestions(Array.isArray(result.suggestions) ? result.suggestions : []);
                                                }
                                            } catch (error) {
                                                if (error.name === 'AbortError') return;
                                                if (modal.isConnected) showMessage(error.message || 'Unable to load HSN suggestions. Try again.');
                                            }
                                        }

                                        searchInput.addEventListener('input', () => {
                                            clearTimeout(debounceTimer);
                                            debounceTimer = setTimeout(searchHsn, 300);
                                        });
                                        searchMode.addEventListener('change', () => {
                                            clearTimeout(debounceTimer);
                                            searchHsn();
                                        });
                                        searchInput.addEventListener('keydown', event => {
                                            if (event.key === 'Escape') closeSuggestions();
                                        });
                                        codeInput.addEventListener('input', () => {
                                            if (codeInput.value.trim() !== codeInput.dataset.selectedHsn) {
                                                descriptionInput.value = '';
                                                codeInput.dataset.selectedHsn = '';
                                                status.textContent = 'Manually entered HSN code; no official description is selected.';
                                            }
                                        });
                                    }

                                    async function loadProductOptions(modal) {
                                        const categoryTrigger = modal.querySelector('#product-category-trigger');
                                        const productTrigger = modal.querySelector('#product-trigger');
                                        if (productOptionsLoaded) {
                                            populateProductCategories();
                                            updateCatalogOptions();
                                            return;
                                        }
                                        categoryTrigger.disabled = true;
                                        productTrigger.disabled = true;
                                        try {
                                            const response = await fetch('api/products.php?action=options', { headers: { 'Accept': 'application/json' } });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) throw new Error(result.message || 'Unable to load product options.');
                                            if (!modal.isConnected) return;
                                            productCategories = result.categories;
                                            productOptionsLoaded = true;
                                            populateProductCategories();
                                        } catch (error) {
                                            if (modal.isConnected) showToast(error.message, 'error');
                                        } finally {
                                            if (modal.isConnected) {
                                                categoryTrigger.disabled = false;
                                                updateCatalogOptions();
                                            }
                                        }
                                    }

                                    async function populateProductEditModal(modal, product) {
                                        await loadProductOptions(modal);
                                        const form = modal.querySelector('#add-product-form');
                                        form.dataset.productId = product.id;
                                        modal.querySelector('#product-modal-title').textContent = 'Edit Product Listing';
                                        modal.querySelector('.modal-footer .btn-primary').textContent = 'Save Changes';
                                        modal.querySelector('#product-category-selection-group').style.display = 'none';
                                        modal.querySelector('#new-category-group').style.display = 'none';
                                        modal.querySelector('#product-selection-group').style.display = 'none';
                                        modal.querySelector('#new-product-group').style.display = 'none';
                                        modal.querySelector('#editing-product-identity').style.display = '';
                                        form.dataset.categoryName = product.category;
                                        document.getElementById('product_category').value = product.category_id;
                                        document.getElementById('product-category-label').textContent = product.category;
                                        const baseProductType = product.base_product_type || product.product_type || '';
                                        document.getElementById('product_type').value = baseProductType;
                                        document.getElementById('product-type-label').textContent = baseProductType || 'Select product type';
                                        document.getElementById('product_type_id').value = product.product_type_id ?? '';
                                        productTypeSelection = 'existing';
                                        productTypes = product.product_type
                                            ? [{ id: product.product_type_id, name: product.base_product_type || product.product_type }]
                                            : [];
                                        populateProductTypes();
                                        loadProductTypes(String(product.category_id));
                                        const attributes = typeof product.variant_attributes === 'string'
                                            ? JSON.parse(product.variant_attributes || '{}')
                                            : (product.variant_attributes || {});
                                        renderProductVariantRows(product.category, [{
                                            attributes,
                                            product_type: product.product_type ?? '',
                                            price: product.price,
                                            packaging_charge_enabled: product.packaging_charge_enabled,
                                            packaging_charge: product.packaging_charge ?? '',
                                            purchase_price: product.purchase_price ?? '',
                                            compare_at_price: product.compare_at_price ?? '',
                                            stock_quantity: product.stock_quantity,
                                            unit: product.unit
                                        }]);
                                        modal.querySelector('#add-product-variant').hidden = true;
                                        modal.querySelector('#editing-product-name').textContent = product.name + ' · ' + product.category;
                                        form.elements.product_description.value = product.description ?? '';
                                        const returnPolicy = ['return', 'replacement', 'both'].includes(product.return_replacement_policy)
                                            ? product.return_replacement_policy
                                            : 'none';
                                        const allowedReturnOptions = returnPolicy === 'both'
                                            ? ['return', 'replacement']
                                            : (returnPolicy === 'none' ? [] : [returnPolicy]);
                                        form.querySelectorAll('input[name="return_replacement_options[]"]').forEach(input => {
                                            input.checked = allowedReturnOptions.includes(input.value);
                                        });
                                        form.elements.return_replacement_window_days.value =
                                            product.return_replacement_window_days ?? '';
                                        syncProductReturnPolicy(modal);
                                        const featuredInput = form.elements.is_featured;
                                        const featuredValue = product.is_featured;
                                        featuredInput.checked = featuredValue === true || featuredValue === 1
                                            || featuredValue === '1' || featuredValue === 't' || featuredValue === 'true';
                                        featuredInput.required = false;

                                        let imageUrls = [];
                                        try {
                                            imageUrls = typeof product.images === 'string' ? JSON.parse(product.images) : product.images;
                                            if (!Array.isArray(imageUrls)) imageUrls = [];
                                        } catch (error) {
                                            imageUrls = [];
                                        }
                                        imageUrls.slice(0, 10).forEach((imageUrl, index) => {
                                            if (index > 0) addProductImageInput();
                                            const imageInput = modal.querySelectorAll('.product-image-url')[index];
                                            imageInput.value = imageUrl;
                                            previewProductImage(imageInput);
                                        });
                                    }

                                    function addProductImageInput() {
                                        const container = document.getElementById('product-image-inputs');
                                        if (container.querySelectorAll('.product-image-entry').length >= 10) {
                                            showToast('A product can have up to 10 images.', 'error');
                                            return;
                                        }
                                        const entry = document.createElement('div');
                                        entry.className = 'product-image-entry';
                                        entry.style.cssText = 'padding:12px;border:1px solid var(--border);border-radius:var(--radius-sm);margin-top:8px;';
                                        entry.innerHTML = `
                                            <div style="display:flex;gap:8px;align-items:center;">
                                                <input type="url" class="product-image-url" name="product_image_urls[]" placeholder="https://drive.google.com/file/d/FILE_ID/view" style="flex:1;">
                                                <button type="button" class="btn-secondary remove-product-image" aria-label="Remove image">Remove</button>
                                            </div>
                                            <div style="display:flex;align-items:center;gap:12px;margin-top:12px;">
                                                <div style="width:88px;height:88px;flex:0 0 88px;display:flex;align-items:center;justify-content:center;overflow:hidden;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);">
                                                    <span class="product-image-preview-placeholder" style="padding:6px;color:var(--text-muted);font-size:11px;text-align:center;">Image preview</span>
                                                    <img class="product-image-preview" alt="Product image preview" style="display:none;width:100%;height:100%;object-fit:contain;">
                                                </div>
                                                <span class="product-image-preview-hint" role="status" style="font-size:12px;color:var(--text-muted);">Paste a Drive link to preview this image.</span>
                                            </div>
                                        `;
                                        container.appendChild(entry);
                                        updateRemoveProductImageButtons();
                                        entry.querySelector('.product-image-url').focus();
                                    }

                                    function updateRemoveProductImageButtons() {
                                        const entries = document.querySelectorAll('#product-image-inputs .product-image-entry');
                                        entries.forEach(entry => {
                                            entry.querySelector('.remove-product-image').disabled = entries.length === 1;
                                        });
                                    }

                                    function previewProductImage(input) {
                                        const entry = input.closest('.product-image-entry');
                                        const image = entry.querySelector('.product-image-preview');
                                        const placeholder = entry.querySelector('.product-image-preview-placeholder');
                                        const hint = entry.querySelector('.product-image-preview-hint');
                                        const value = input.value.trim();
                                        image.style.display = 'none';
                                        placeholder.style.display = 'block';
                                        placeholder.textContent = 'Image preview';
                                        image.onerror = null;
                                        image.onload = null;
                                        image.removeAttribute('src');

                                        if (!value) {
                                            hint.textContent = 'Paste a Drive link to preview this image.';
                                            return;
                                        }

                                        let fileId = '';
                                        let resourceKey = '';
                                        try {
                                            const url = new URL(value);
                                            if (url.protocol !== 'https:' || !['drive.google.com', 'drive.usercontent.google.com'].includes(url.hostname.toLowerCase())) {
                                                throw new Error('Unsupported host');
                                            }
                                            const pathMatch = url.pathname.match(/\/(?:file\/)?d\/([A-Za-z0-9_-]+)/);
                                            fileId = pathMatch ? pathMatch[1] : (url.searchParams.get('id') || '');
                                            resourceKey = url.searchParams.get('resourcekey') || '';
                                        } catch (error) {
                                            fileId = '';
                                        }

                                        if (!/^[A-Za-z0-9_-]+$/.test(fileId)) {
                                            hint.textContent = 'Enter a supported Google Drive file link.';
                                            return;
                                        }

                                        image.dataset.driveId = fileId;
                                        image.dataset.driveResourceKey = resourceKey;
                                        image.dataset.driveAttempt = '1';
                                        placeholder.style.display = 'none';
                                        image.style.display = 'block';
                                        hint.textContent = 'Loading image preview…';
                                        image.onload = () => {
                                            hint.textContent = 'Preview loaded. Confirm this is the correct product image.';
                                        };
                                        image.onerror = () => retryDriveImage(image);
                                        image.src = driveImageCandidates(fileId, resourceKey)[0];
                                    }

                                    function populateProductCategories() {
                                        const categoryChoice = document.getElementById('product_category');
                                        const categoryLabel = document.getElementById('product-category-label');
                                        const search = document.getElementById('product-category-search').value.trim().toLocaleLowerCase();
                                        const categories = productCategories
                                            .filter(category => category.name.toLocaleLowerCase().includes(search))
                                            .map(category => ({ value: String(category.id), label: category.name }));
                                        categories.push({ value: 'new', label: '+ Add a category' });

                                        const selectedCategory = productCategories.find(category => String(category.id) === categoryChoice.value);
                                        categoryLabel.textContent = categoryChoice.value === 'new'
                                            ? '+ Add a category'
                                            : selectedCategory ? selectedCategory.name : 'Select category';
                                        renderSearchableDropdownOptions(
                                            document.getElementById('product-category-options'),
                                            categories,
                                            categoryChoice.value,
                                            'No matching categories.',
                                            option => selectProductCategory(option)
                                        );
                                    }

                                    function selectProductCategory(option) {
                                        document.getElementById('product_category').value = option.value;
                                        document.getElementById('product-category-label').textContent = option.label;
                                        document.getElementById('product_type').value = '';
                                        document.getElementById('product_type_id').value = '';
                                        document.getElementById('new_product_type_name').value = '';
                                        document.getElementById('new_product_type_name').required = false;
                                        document.getElementById('new-product-type-group').style.display = 'none';
                                        document.getElementById('add-product-form').dataset.categoryName = option.label;
                                        productTypeSelection = '';
                                        productTypes = [];
                                        document.getElementById('product-type-search').value = '';
                                        productTypeRequestId++;
                                        populateProductTypes();
                                        document.getElementById('product-search').value = '';
                                        clearTimeout(productCatalogSearchTimer);
                                        productCatalogRequestId++;
                                        productCatalog = [];
                                        productCatalogCategoryId = option.value === 'new' ? '' : option.value;
                                        productCatalogHasMore = false;
                                        productCatalogLoading = false;
                                        closeSearchableDropdowns(document.getElementById('product-category-dropdown').closest('.modal-overlay'));
                                        renderProductVariantRows(option.label);
                                        updateCatalogOptions();
                                        if (option.value !== 'new') {
                                            loadProductCatalog(option.value, '');
                                            loadProductTypes(option.value);
                                        }
                                    }

                                    function categoryVariantFields(categoryName) {
                                            const category = productCategories.find(item => item.name === categoryName);
                                            return category && Array.isArray(category.variant_fields)
                                                ? category.variant_fields
                                                : [];
                                    }

                                    function buildCategoryProductType(categoryName, attributes) {
                                        const variantLabel = categoryVariantFields(categoryName)
                                            .map(field => attributes[field.key]
                                                ? field.label + ': ' + attributes[field.key]
                                                : '')
                                            .filter(Boolean)
                                            .join(' · ');
                                        const baseType = document.getElementById('product_type').value.trim();
                                        return [baseType, variantLabel].filter(Boolean).join(' · ');
                                    }

                                    function renderProductVariantRows(categoryName, variants = null) {
                                        const list = document.getElementById('product-variant-list');
                                        list.replaceChildren();
                                        const rows = variants && variants.length ? variants : [null];
                                        rows.forEach((variant, index) => addProductVariantRow(categoryName, variant, index));
                                        updateVariantRemoveButtons();
                                    }

                                    function addProductVariantRow(categoryName = null, variant = null, index = null) {
                                        const activeCategoryName = categoryName
                                            || document.getElementById('add-product-form').dataset.categoryName
                                            || '';
                                        const fields = categoryVariantFields(activeCategoryName);
                                        const list = document.getElementById('product-variant-list');
                                        const rowIndex = index === null ? list.children.length : index;
                                        const row = document.createElement('div');
                                        row.className = 'product-variant-row';
                                        row.dataset.variantIndex = String(rowIndex);
                                        const heading = document.createElement('div');
                                        heading.className = 'product-variant-row-heading';
                                        const title = document.createElement('strong');
                                        title.textContent = 'Variant ' + (rowIndex + 1);
                                        const remove = document.createElement('button');
                                        remove.type = 'button';
                                        remove.className = 'btn-secondary product-variant-remove';
                                        remove.textContent = 'Remove';
                                        remove.addEventListener('click', () => {
                                            row.remove();
                                            renumberVariantRows();
                                            updateCatalogOptions(true);
                                        });
                                        heading.append(title, remove);
                                        const grid = document.createElement('div');
                                        grid.className = 'form-grid';

                                        fields.forEach(field => {
                                            grid.appendChild(createVariantField(
                                                field.key,
                                                field.label,
                                                Boolean(field.required),
                                                variant?.attributes?.[field.key] || '',
                                                field.type || 'text',
                                                field.minimum ?? null,
                                                field.type === 'number' ? '0.01' : null,
                                                field.unit || ''
                                            ));
                                        });
                                        grid.appendChild(createVariantField('price', 'Price (₹)', true, variant?.price ?? '', 'number', '0', '0.01'));
                                        const packagingGroup = document.createElement('div');
                                        packagingGroup.className = 'form-group form-group-full';
                                        const packagingLabel = document.createElement('label');
                                        packagingLabel.className = 'packaging-charge-toggle';
                                        const packagingCheckbox = document.createElement('input');
                                        packagingCheckbox.type = 'checkbox';
                                        packagingCheckbox.dataset.variantField = 'packaging_charge_enabled';
                                        packagingCheckbox.checked = [true, 1, '1', 't', 'true'].includes(
                                            variant?.packaging_charge_enabled
                                        );
                                        const packagingText = document.createElement('span');
                                        packagingText.textContent = 'Add a per-unit packaging charge';
                                        packagingLabel.append(packagingCheckbox, packagingText);
                                        packagingGroup.appendChild(packagingLabel);
                                        grid.appendChild(packagingGroup);
                                        const packagingAmountGroup = createVariantField(
                                            'packaging_charge',
                                            'Packaging charge per unit (₹)',
                                            false,
                                            variant?.packaging_charge ?? '',
                                            'number',
                                            '0.01',
                                            '0.01'
                                        );
                                        const packagingAmount = packagingAmountGroup.querySelector('input');
                                        packagingAmount.max = '99999999.99';
                                        const updatePackagingAmount = () => {
                                            packagingAmount.disabled = !packagingCheckbox.checked;
                                            packagingAmount.required = packagingCheckbox.checked;
                                            if (!packagingCheckbox.checked) packagingAmount.value = '';
                                        };
                                        packagingCheckbox.addEventListener('change', updatePackagingAmount);
                                        updatePackagingAmount();
                                        grid.appendChild(packagingAmountGroup);
                                        grid.appendChild(createVariantField('purchase_price', 'Purchase price (₹)', false, variant?.purchase_price ?? '', 'number', '0', '0.01'));
                                        grid.appendChild(createVariantField('compare_at_price', 'MRP (₹)', false, variant?.compare_at_price ?? '', 'number', '0', '0.01'));
                                        grid.appendChild(createVariantField('stock_quantity', 'Stock quantity', true, variant?.stock_quantity ?? '', 'number', '0', '1'));

                                        const unitGroup = document.createElement('div');
                                        unitGroup.className = 'form-group';
                                        const unitLabel = document.createElement('label');
                                        unitLabel.textContent = 'Unit';
                                        const unitSelect = document.createElement('select');
                                        unitSelect.dataset.variantField = 'unit';
                                        unitSelect.required = true;
                                        ['pcs', 'kg', 'g', 'l', 'ml', 'pack'].forEach(value => {
                                            const option = document.createElement('option');
                                            option.value = value;
                                            option.textContent = {
                                                pcs: 'Pieces',
                                                kg: 'Kilogram',
                                                g: 'Gram',
                                                l: 'Liter',
                                                ml: 'Milliliter',
                                                pack: 'Pack'
                                            }[value];
                                            unitSelect.appendChild(option);
                                        });
                                        unitSelect.value = variant?.unit || 'pcs';
                                        unitGroup.append(unitLabel, unitSelect);
                                        grid.appendChild(unitGroup);
                                        row.append(heading, grid);
                                        list.appendChild(row);
                                        updateVariantRemoveButtons();
                                        return row;
                                    }

                                    function createVariantField(key, labelText, required, value, type = 'text', min = null, step = null, unit = '') {
                                        const group = document.createElement('div');
                                        group.className = 'form-group';
                                        const label = document.createElement('label');
                                        label.textContent = labelText;
                                        if (required) {
                                            const requiredMark = document.createElement('span');
                                            requiredMark.className = 'required';
                                            requiredMark.textContent = ' *';
                                            label.appendChild(requiredMark);
                                        }
                                        const input = document.createElement('input');
                                        input.type = type;
                                        input.dataset.variantField = key;
                                        input.required = required;
                                        input.value = value;
                                        if (type === 'text') input.maxLength = 100;
                                        if (min !== null) input.min = min;
                                        if (step !== null) input.step = step;
                                        group.append(label, input);
                                        if (unit) {
                                            const hint = document.createElement('small');
                                            hint.style.cssText = 'color:var(--text-muted);font-size:12px;';
                                            hint.textContent = 'Minimum ' + Number(min).toFixed(2) + ' ' + unit;
                                            group.appendChild(hint);
                                        }
                                        return group;
                                    }

                                    function renumberVariantRows() {
                                        document.querySelectorAll('#product-variant-list .product-variant-row').forEach((row, index) => {
                                            row.dataset.variantIndex = String(index);
                                            row.querySelector('.product-variant-row-heading strong').textContent = 'Variant ' + (index + 1);
                                        });
                                        updateVariantRemoveButtons();
                                    }

                                    function updateVariantRemoveButtons() {
                                        const rows = document.querySelectorAll('#product-variant-list .product-variant-row');
                                        rows.forEach(row => {
                                            row.querySelector('.product-variant-remove').disabled = rows.length === 1;
                                        });
                                    }

                                    function collectProductVariants() {
                                        const categoryName = document.getElementById('add-product-form').dataset.categoryName || '';
                                        const fields = categoryVariantFields(categoryName);
                                        const baseProductType = document.getElementById('product_type').value.trim();
                                        const variants = [];
                                        document.querySelectorAll('#product-variant-list .product-variant-row').forEach(row => {
                                            const attributes = {};
                                            if (!baseProductType) throw new Error('Choose a product type.');
                                            fields.forEach(field => {
                                                const value = row.querySelector('[data-variant-field="' + field.key + '"]').value.trim();
                                                if (field.required && !value) {
                                                    throw new Error('Enter ' + field.label + ' for every variant.');
                                                }
                                                if (value) attributes[field.key] = value;
                                            });
                                            const price = Number(row.querySelector('[data-variant-field="price"]').value);
                                            const stock = Number(row.querySelector('[data-variant-field="stock_quantity"]').value);
                                            if (!Number.isFinite(price) || price < 0 || !Number.isInteger(stock) || stock < 0) {
                                                throw new Error('Enter valid price and stock for every variant.');
                                            }
                                            const packagingChargeEnabled =
                                                row.querySelector('[data-variant-field="packaging_charge_enabled"]').checked;
                                            const packagingChargeValue =
                                                row.querySelector('[data-variant-field="packaging_charge"]').value;
                                            const packagingCharge = packagingChargeEnabled
                                                ? Number(packagingChargeValue)
                                                : 0;
                                            if (packagingChargeEnabled
                                                && (!Number.isFinite(packagingCharge) || packagingCharge <= 0)) {
                                                throw new Error('Enter a packaging charge greater than zero for every enabled variant.');
                                            }
                                            variants.push({
                                                attributes,
                                                product_type: buildCategoryProductType(categoryName, attributes),
                                                price,
                                                packaging_charge_enabled: packagingChargeEnabled,
                                                packaging_charge: packagingCharge,
                                                purchase_price: row.querySelector('[data-variant-field="purchase_price"]').value
                                                    ? Number(row.querySelector('[data-variant-field="purchase_price"]').value)
                                                    : null,
                                                compare_at_price: row.querySelector('[data-variant-field="compare_at_price"]').value
                                                    ? Number(row.querySelector('[data-variant-field="compare_at_price"]').value)
                                                    : null,
                                                stock_quantity: stock,
                                                unit: row.querySelector('[data-variant-field="unit"]').value
                                            });
                                        });
                                        if (variants.length === 0) throw new Error('Add at least one product variant.');
                                        const labels = variants.map(variant => variant.product_type);
                                        if (new Set(labels).size !== labels.length) {
                                            throw new Error('Each variant must have a unique combination of attributes.');
                                        }
                                        return variants;
                                    }

                                    function productVariantRowsReady() {
                                        const rows = document.querySelectorAll('#product-variant-list .product-variant-row');
                                        if (rows.length === 0) return false;
                                        return [...rows].every(row => {
                                            const requiredInputs = row.querySelectorAll('[data-variant-field][required]');
                                            return [...requiredInputs].every(input => input.value.trim() !== '');
                                        });
                                    }

                                    function populateProductTypes() {
                                        const categoryChoice = document.getElementById('product_category').value;
                                        const search = document.getElementById('product-type-search').value.trim().toLocaleLowerCase();
                                        const typeOptions = productTypes
                                            .filter(type => type.name.toLocaleLowerCase().includes(search))
                                            .map(type => ({ value: 'type:' + type.name, label: type.name, typeId: type.id }));
                                        typeOptions.push({ value: '__add_new_product_type__', label: '+ Add a product type' });

                                        const selectedValue = productTypeSelection === 'new'
                                            ? '__add_new_product_type__'
                                            : productTypeSelection === 'existing'
                                                ? 'type:' + document.getElementById('product_type').value
                                                : '';
                                        const typeLabel = document.getElementById('product-type-label');
                                        if (productTypeSelection === 'new') {
                                            typeLabel.textContent = '+ Add a product type';
                                        } else if (productTypeSelection === 'existing') {
                                            typeLabel.textContent = document.getElementById('product_type').value;
                                        } else {
                                            typeLabel.textContent = categoryChoice ? 'Select product type' : 'Choose category first';
                                        }
                                        renderSearchableDropdownOptions(
                                            document.getElementById('product-type-options'),
                                            typeOptions,
                                            selectedValue,
                                            'No matching product types.',
                                            option => selectProductType(option),
                                            categoryChoice && categoryChoice !== 'new' && productTypes.length === 0
                                                ? 'No product types yet. Add one below.'
                                                : ''
                                        );
                                    }

                                    async function loadProductTypes(categoryId) {
                                        const requestId = ++productTypeRequestId;
                                        try {
                                            const params = new URLSearchParams({ action: 'types', category_id: categoryId });
                                            const response = await fetch('api/products.php?' + params.toString(), {
                                                headers: { 'Accept': 'application/json' }
                                            });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) {
                                                throw new Error(result.message || 'Unable to load product types.');
                                            }
                                            if (requestId !== productTypeRequestId
                                                || document.getElementById('product_category').value !== categoryId) return;
                                            productTypes = result.types;
                                            populateProductTypes();
                                        } catch (error) {
                                            if (requestId !== productTypeRequestId) return;
                                            productTypes = [];
                                            populateProductTypes();
                                            showToast(error.message, 'error');
                                        }
                                    }

                                    function selectProductType(option) {
                                        const newTypeGroup = document.getElementById('new-product-type-group');
                                        const newTypeInput = document.getElementById('new_product_type_name');
                                        const typeValue = document.getElementById('product_type');
                                        const typeIdValue = document.getElementById('product_type_id');
                                        if (option.value === '__add_new_product_type__') {
                                            productTypeSelection = 'new';
                                            typeValue.value = '';
                                            typeIdValue.value = '';
                                            newTypeInput.value = '';
                                            newTypeInput.required = true;
                                            newTypeGroup.style.display = '';
                                            document.getElementById('product-type-label').textContent = option.label;
                                        } else {
                                            productTypeSelection = 'existing';
                                            typeValue.value = option.value.substring('type:'.length);
                                            typeIdValue.value = option.typeId || '';
                                            newTypeInput.value = '';
                                            newTypeInput.required = false;
                                            newTypeGroup.style.display = 'none';
                                            document.getElementById('product-type-label').textContent = option.label;
                                        }
                                        const productChoice = document.getElementById('catalog_product_id');
                                        productChoice.value = '';
                                        document.getElementById('product-label').textContent = 'Select a product';
                                        renderProductVariantRows(
                                            document.getElementById('add-product-form').dataset.categoryName || ''
                                        );
                                        closeSearchableDropdowns(document.getElementById('product-type-dropdown').closest('.modal-overlay'));
                                        updateCatalogOptions(true);
                                        const categoryId = document.getElementById('product_category').value;
                                        if (categoryId && categoryId !== 'new') {
                                            loadProductCatalog(categoryId, document.getElementById('product-search').value.trim());
                                        }
                                    }

                                    async function saveNewProductType() {
                                        const categoryChoice = document.getElementById('product_category').value;
                                        const typeName = document.getElementById('new_product_type_name').value.trim();
                                        const button = document.getElementById('save-product-type');
                                        if (!categoryChoice || categoryChoice === 'new') {
                                            showToast('Choose a category before saving a product type.', 'error');
                                            return;
                                        }
                                        if (!typeName) {
                                            showToast('Enter the new product type name.', 'error');
                                            return;
                                        }

                                        button.disabled = true;
                                        const originalLabel = button.textContent;
                                        button.textContent = 'Saving…';
                                        try {
                                            const response = await fetch('api/products.php', {
                                                method: 'POST',
                                                headers: { 'Accept': 'application/json' },
                                                body: new URLSearchParams({
                                                    action: 'save_type',
                                                    category_id: categoryChoice,
                                                    name: typeName
                                                })
                                            });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) {
                                                throw new Error(result.message || 'Could not save the product type.');
                                            }
                                            productTypes = productTypes.filter(type => String(type.id) !== String(result.product_type.id));
                                            productTypes.push(result.product_type);
                                            productTypes.sort((left, right) => left.name.localeCompare(right.name));
                                            productTypeSelection = 'existing';
                                            document.getElementById('product_type').value = result.product_type.name;
                                            document.getElementById('product_type_id').value = String(result.product_type.id);
                                            document.getElementById('new_product_type_name').value = '';
                                            document.getElementById('new_product_type_name').required = false;
                                            document.getElementById('new-product-type-group').style.display = 'none';
                                            document.getElementById('product-type-label').textContent = result.product_type.name;
                                            populateProductTypes();
                                            updateCatalogOptions(true);
                                            const categoryId = document.getElementById('product_category').value;
                                            if (categoryId && categoryId !== 'new') {
                                                loadProductCatalog(categoryId, document.getElementById('product-search').value.trim());
                                            }
                                            showToast(result.message, 'success');
                                        } catch (error) {
                                            showToast(error.message, 'error');
                                        } finally {
                                            button.disabled = false;
                                            button.textContent = originalLabel;
                                        }
                                    }

                                    function renderSearchableDropdownOptions(container, options, selectedValue, emptyMessage, onSelect, statusMessage = '') {
                                        container.replaceChildren();
                                        if (statusMessage) {
                                            const status = document.createElement('div');
                                            status.className = 'searchable-dropdown-empty';
                                            status.textContent = statusMessage;
                                            container.appendChild(status);
                                        }
                                        if (!options.length) {
                                            const empty = document.createElement('div');
                                            empty.className = 'searchable-dropdown-empty';
                                            empty.textContent = emptyMessage;
                                            container.appendChild(empty);
                                            return;
                                        }
                                        options.forEach(option => {
                                            const button = document.createElement('button');
                                            button.type = 'button';
                                            button.className = 'searchable-dropdown-option';
                                            button.setAttribute('role', 'option');
                                            button.setAttribute('aria-selected', option.value === selectedValue ? 'true' : 'false');
                                            button.textContent = option.label;
                                            button.addEventListener('click', () => onSelect(option));
                                            container.appendChild(button);
                                        });
                                    }

                                    function toggleSearchableDropdown(modal, dropdownId) {
                                        const dropdown = modal.querySelector('#' + dropdownId);
                                        const menu = dropdown.querySelector('.searchable-dropdown-menu');
                                        const trigger = dropdown.querySelector('.searchable-dropdown-trigger');
                                        if (trigger.disabled) return;

                                        const shouldOpen = menu.hidden;
                                        closeSearchableDropdowns(modal);
                                        if (shouldOpen) {
                                            menu.hidden = false;
                                            trigger.setAttribute('aria-expanded', 'true');
                                            dropdown.querySelector('.searchable-dropdown-search').focus();
                                        }
                                    }

                                    function scheduleProductCatalogSearch() {
                                        const categoryId = document.getElementById('product_category').value;
                                        if (!categoryId || categoryId === 'new') return;
                                        const query = document.getElementById('product-search').value.trim();
                                        clearTimeout(productCatalogSearchTimer);
                                        productCatalogRequestId++;
                                        productCatalogCategoryId = categoryId;
                                        productCatalog = [];
                                        productCatalogHasMore = false;
                                        productCatalogLoading = true;
                                        updateCatalogOptions(true, query ? 'Searching products...' : 'Loading products...');
                                        productCatalogSearchTimer = setTimeout(() => loadProductCatalog(categoryId, query), 250);
                                    }

                                    async function loadProductCatalog(categoryId, query) {
                                        const requestId = ++productCatalogRequestId;
                                        const productTypeId = document.getElementById('product_type_id').value;
                                        const cacheKey = categoryId + '|' + productTypeId + '|' + query.toLocaleLowerCase();
                                        const cached = productCatalogCache.get(cacheKey);
                                        if (cached) {
                                            productCatalogCategoryId = categoryId;
                                            productCatalog = cached.catalog;
                                            productCatalogHasMore = cached.hasMore;
                                            productCatalogLoading = false;
                                            updateCatalogOptions(true);
                                            return;
                                        }

                                        productCatalogCategoryId = categoryId;
                                        productCatalogLoading = true;
                                        updateCatalogOptions(true, query ? 'Searching products...' : 'Loading products...');
                                        try {
                                            const params = new URLSearchParams({
                                                action: 'products',
                                                category_id: categoryId,
                                                product_type_id: productTypeId,
                                                search: query
                                            });
                                            const response = await fetch('api/products.php?' + params.toString(), {
                                                headers: { 'Accept': 'application/json' }
                                            });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) {
                                                throw new Error(result.message || 'Unable to load products for this category.');
                                            }
                                            if (requestId !== productCatalogRequestId
                                                || document.getElementById('product_category').value !== categoryId
                                                || document.getElementById('product_type_id').value !== productTypeId
                                                || document.getElementById('product-search').value.trim() !== query) return;

                                            productCatalog = result.catalog;
                                            productCatalogHasMore = result.has_more;
                                            if (productCatalogCache.size >= 30) {
                                                productCatalogCache.delete(productCatalogCache.keys().next().value);
                                            }
                                            productCatalogCache.set(cacheKey, {
                                                catalog: result.catalog,
                                                hasMore: result.has_more
                                            });
                                        } catch (error) {
                                            if (requestId !== productCatalogRequestId) return;
                                            productCatalog = [];
                                            productCatalogHasMore = false;
                                            showToast(error.message, 'error');
                                        } finally {
                                            if (requestId === productCatalogRequestId) {
                                                productCatalogLoading = false;
                                                updateCatalogOptions(true);
                                            }
                                        }
                                    }

                                    function closeSearchableDropdowns(modal) {
                                        modal.querySelectorAll('.searchable-dropdown').forEach(dropdown => {
                                            dropdown.querySelector('.searchable-dropdown-menu').hidden = true;
                                            dropdown.querySelector('.searchable-dropdown-trigger').setAttribute('aria-expanded', 'false');
                                        });
                                    }

                                    function updateCatalogOptions(preserveSelection = false) {
                                        const categoryChoice = document.getElementById('product_category').value;
                                        const categoryName = categoryChoice === 'new'
                                            ? ''
                                            : productCategories.find(category => String(category.id) === categoryChoice)?.name || '';
                                        const variantFields = categoryVariantFields(categoryName);
                                        const productTypeValue = document.getElementById('product_type').value.trim();
                                        const newProductTypeInput = document.getElementById('new_product_type_name');
                                        const productTypeTrigger = document.getElementById('product-type-trigger');
                                        const productTypeSearch = document.getElementById('product-type-search');
                                        const productChoice = document.getElementById('catalog_product_id');
                                        const productLabel = document.getElementById('product-label');
                                        const productTrigger = document.getElementById('product-trigger');
                                        const productSearch = document.getElementById('product-search');
                                        const isNewCategory = categoryChoice === 'new';
                                        const newCategoryName = document.getElementById('new_product_category').value.trim();
                                        const previousProductChoice = productChoice.value;
                                        const previousProductLabel = productLabel.textContent;
                                        const search = productSearch.value.trim().toLocaleLowerCase();
                                        document.getElementById('new-category-group').style.display = isNewCategory ? '' : 'none';
                                        document.getElementById('new_product_category').required = isNewCategory;
                                        const categoryReady = Boolean(categoryChoice) && (!isNewCategory || Boolean(newCategoryName));
                                        const hasProductType = productTypeSelection === 'new'
                                            ? Boolean(newProductTypeInput.value.trim())
                                            : Boolean(document.getElementById('product_type_id').value);
                                        const saveTypeButton = document.getElementById('save-product-type');
                                        saveTypeButton.disabled = productTypeSelection !== 'new'
                                            || !categoryReady
                                            || !newProductTypeInput.value.trim();
                                        productTypeTrigger.disabled = !categoryReady;
                                        productTypeSearch.disabled = !categoryReady;
                                        productTrigger.disabled = isNewCategory || !categoryReady;
                                        productSearch.disabled = productTrigger.disabled;

                                        if (isNewCategory) {
                                            productChoice.value = 'new';
                                            productLabel.textContent = '+ Add a new product';
                                            renderSearchableDropdownOptions(
                                                document.getElementById('product-options'),
                                                [],
                                                '',
                                                'Add a category and product type before creating a product.',
                                                () => {},
                                                'Add a category and product type before creating a product.'
                                            );
                                            toggleNewProduct();
                                            return;
                                        }

                                        const products = productCatalogCategoryId === categoryChoice ? productCatalog : [];
                                        productChoice.value = preserveSelection ? previousProductChoice : '';
                                        const selectedProduct = products.find(product => String(product.id) === productChoice.value);
                                        productLabel.textContent = productChoice.value === 'new'
                                            ? '+ Add a new product'
                                            : selectedProduct ? selectedProduct.name
                                                : preserveSelection && previousProductChoice ? previousProductLabel
                                                    : categoryChoice ? 'Select a product' : 'Choose category first';
                                        const options = products.map(product => ({ value: String(product.id), label: product.name }));
                                        options.push({ value: 'new', label: '+ Add a new product' });
                                        const statusMessage = productCatalogLoading
                                            ? (search ? 'Searching products...' : 'Loading products...')
                                            : productCatalogHasMore
                                                ? 'Showing the first 100 matches. Type to narrow the list.'
                                                : products.length === 0
                                                    ? search ? 'No matching products. Add a new product below.' : 'No products in this category yet.'
                                                    : '';
                                        renderSearchableDropdownOptions(
                                            document.getElementById('product-options'),
                                            options,
                                            productChoice.value,
                                            'No matching products.',
                                            async option => {
                                                productChoice.value = option.value;
                                                productLabel.textContent = option.label;
                                                closeSearchableDropdowns(document.getElementById('product-dropdown').closest('.modal-overlay'));
                                                if (option.value === 'new') {
                                                    renderProductVariantRows(categoryName);
                                                    toggleNewProduct();
                                                    return;
                                                }
                                                const selectedCategoryId = categoryChoice;
                                                const selectedProductTypeId = document.getElementById('product_type_id').value;
                                                const form = productChoice.closest('form');
                                                const isCurrentSelection = () => form.isConnected
                                                    && productChoice.value === option.value
                                                    && form.elements.category_choice.value === selectedCategoryId
                                                    && form.elements.product_type_id.value === selectedProductTypeId;
                                                if (!selectedProductTypeId) {
                                                    renderProductVariantRows(categoryName);
                                                    toggleNewProduct();
                                                    return;
                                                }
                                                const params = new URLSearchParams({
                                                    action: 'variant_defaults',
                                                    category_id: selectedCategoryId,
                                                    product_type_id: selectedProductTypeId,
                                                    catalog_product_id: option.value
                                                });
                                                try {
                                                    const response = await fetch('api/products.php?' + params.toString(), {
                                                        headers: { 'Accept': 'application/json' }
                                                    });
                                                    const result = await response.json();
                                                    if (!response.ok || !result.success) {
                                                        throw new Error(result.message || 'Unable to load product variant defaults.');
                                                    }
                                                    if (!isCurrentSelection()) return;
                                                    const variants = result.variants.map(variant => ({
                                                        attributes: variant.attributes
                                                    }));
                                                    renderProductVariantRows(categoryName, variants.length ? variants : null);
                                                    toggleNewProduct();
                                                } catch (error) {
                                                    if (!isCurrentSelection()) return;
                                                    renderProductVariantRows(categoryName);
                                                    toggleNewProduct();
                                                    showToast(error.message, 'error');
                                                }
                                            },
                                            statusMessage
                                        );
                                        toggleNewProduct();
                                    }

                                    function toggleNewProduct() {
                                        const productSelect = document.getElementById('catalog_product_id');
                                        const isNew = productSelect && productSelect.value === 'new';
                                        const group = document.getElementById('new-product-group');
                                        const name = document.getElementById('new_product_name');
                                        const categoryChoice = document.getElementById('product_category').value;
                                        const hasCategory = categoryChoice && (
                                            categoryChoice !== 'new'
                                            || document.getElementById('new_product_category').value.trim() !== ''
                                        );
                                        const hasProductType = productTypeSelection === 'new'
                                            ? document.getElementById('new_product_type_name').value.trim() !== ''
                                            : document.getElementById('product_type_id').value !== '';
                                        if (group && name) {
                                            const showNewProductName = isNew && hasCategory && hasProductType;
                                            group.style.display = showNewProductName ? '' : 'none';
                                            name.required = showNewProductName;
                                        }
                                    }

                                    async function loadProducts() {
                                        const tbody = document.getElementById('products-table-body');
                                        if (!tbody) return;
                                        tbody.replaceChildren();
                                        const loadingRow = tbody.insertRow();
                                        const loadingCell = loadingRow.insertCell();
                                        loadingCell.colSpan = 6;
                                        loadingCell.style.cssText = 'padding:48px;text-align:center;color:var(--text-muted);';
                                        loadingCell.innerHTML = '<span class="product-loading" role="status"><span class="product-loading-spinner" aria-hidden="true"></span>Loading your products...</span>';
                                        try {
                                            const response = await fetch('api/products.php?action=list', { headers: { 'Accept': 'application/json' } });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) throw new Error(result.message || 'Unable to load products.');
                                            renderProducts(result.products);
                                        } catch (error) {
                                            tbody.replaceChildren();
                                            const row = tbody.insertRow();
                                            const cell = row.insertCell();
                                            cell.colSpan = 6;
                                            cell.style.cssText = 'padding:32px;text-align:center;color:var(--error);';
                                            cell.textContent = error.message;
                                            showToast(error.message, 'error');
                                        }
                                    }

                                    function getDriveImageInfo(value) {
                                        try {
                                            const url = new URL(value);
                                            if (url.protocol !== 'https:' || !['drive.google.com', 'drive.usercontent.google.com'].includes(url.hostname.toLowerCase())) {
                                                return null;
                                            }
                                            const pathMatch = url.pathname.match(/\/(?:file\/)?d\/([A-Za-z0-9_-]+)/);
                                            const fileId = pathMatch ? pathMatch[1] : (url.searchParams.get('id') || '');
                                            const resourceKey = url.searchParams.get('resourcekey') || '';
                                            if (!/^[A-Za-z0-9_-]+$/.test(fileId) || (resourceKey && !/^[A-Za-z0-9_-]+$/.test(resourceKey))) {
                                                return null;
                                            }
                                            return { fileId, resourceKey };
                                        } catch (error) {
                                            return null;
                                        }
                                    }

                                    function retryDriveImage(image) {
                                        const fileId = image.dataset.driveId || '';
                                        const resourceKey = image.dataset.driveResourceKey || '';
                                        const alternatives = driveImageCandidates(fileId, resourceKey);
                                        const attempt = Number(image.dataset.driveAttempt || 0);
                                        if (attempt >= alternatives.length) {
                                            image.style.display = 'none';
                                            const entry = image.closest('.product-image-entry');
                                            if (entry) {
                                                const hint = entry.querySelector('.product-image-preview-hint');
                                                const placeholder = entry.querySelector('.product-image-preview-placeholder');
                                                placeholder.style.display = 'block';
                                                placeholder.textContent = 'No preview';
                                                hint.textContent = 'Could not load it. Check that the file is shared with anyone who has the link.';
                                            }
                                            return;
                                        }
                                        image.dataset.driveAttempt = String(attempt + 1);
                                        image.src = alternatives[attempt];
                                    }

                                    function driveImageCandidates(fileId, resourceKey) {
                                        if (!/^[A-Za-z0-9_-]+$/.test(fileId)) return [];
                                                                            const params = new URLSearchParams({ id: fileId, sz: 'w1000' });
                                        if (resourceKey) params.set('resourcekey', resourceKey);
                                        const query = params.toString();
                                                                            const proxyBase = '/dukaan/api/drive-image-proxy.php?';
                                        return [
                                                                                proxyBase + query,
                                            'https://drive.google.com/thumbnail?' + query + '&sz=w1000',
                                            'https://drive.google.com/uc?export=view&' + query,
                                            'https://drive.google.com/uc?export=download&' + query,
                                            'https://drive.usercontent.google.com/download?' + query + '&export=view',
                                            'https://lh3.googleusercontent.com/d/' + encodeURIComponent(fileId)
                                        ];
                                    }

                                    function renderProducts(products) {
                                        const tbody = document.getElementById('products-table-body');
                                        if (!tbody) return;
                                        currentProducts = products;
                                        tbody.replaceChildren();
                                        if (!products.length) {
                                            const row = tbody.insertRow();
                                            const cell = row.insertCell();
                                            cell.colSpan = 6;
                                            cell.style.cssText = 'padding:48px;text-align:center;color:var(--text-muted);';
                                            cell.textContent = 'No products in this store yet. Add a product to get started.';
                                        }
                                        let active = 0;
                                        let outOfStock = 0;
                                        let lowStock = 0;
                                        products.forEach(product => {
                                            const row = tbody.insertRow();
                                            const productCell = row.insertCell();
                                            productCell.style.padding = '12px 16px';
                                            const details = document.createElement('div');
                                            details.style.cssText = 'display:flex;align-items:center;gap:12px;';
                                            let imageUrl = '';
                                            try {
                                                const images = typeof product.images === 'string' ? JSON.parse(product.images) : product.images;
                                                imageUrl = Array.isArray(images) ? (images[0] || '') : '';
                                            } catch (error) {
                                                imageUrl = '';
                                            }
                                            if (imageUrl) {
                                                const image = document.createElement('img');
                                                const driveLink = getDriveImageInfo(imageUrl);
                                                const imageCandidates = driveLink
                                                    ? driveImageCandidates(driveLink.fileId, driveLink.resourceKey)
                                                    : [];
                                                if (imageCandidates.length) {
                                                    image.dataset.driveId = driveLink.fileId;
                                                    image.dataset.driveResourceKey = driveLink.resourceKey;
                                                    image.dataset.driveAttempt = '1';
                                                    image.src = imageCandidates[0];
                                                } else {
                                                    image.src = imageUrl;
                                                }
                                                image.alt = '';
                                                image.loading = 'lazy';
                                                image.style.cssText = 'width:40px;height:40px;object-fit:cover;border-radius:var(--radius-sm);';
                                                image.onerror = () => retryDriveImage(image);
                                                details.appendChild(image);
                                            }
                                            const nameDetails = document.createElement('div');
                                            const name = document.createElement('div');
                                            name.textContent = product.name;
                                            nameDetails.appendChild(name);
                                            if (product.product_type) {
                                                const productType = document.createElement('small');
                                                productType.textContent = product.product_type;
                                                productType.style.cssText = 'display:block;color:var(--text-muted);font-size:12px;';
                                                nameDetails.appendChild(productType);
                                            }
                                            details.appendChild(nameDetails);
                                            productCell.appendChild(details);
                                            [
                                                product.category,
                                                '₹' + Number(product.price).toFixed(2) + (product.compare_at_price ? ' / MRP ₹' + Number(product.compare_at_price).toFixed(2) : ''),
                                                product.stock_quantity + ' ' + product.unit
                                            ].forEach(value => {
                                                const cell = row.insertCell();
                                                cell.style.padding = '12px 16px';
                                                cell.textContent = value;
                                            });
                                            const statusCell = row.insertCell();
                                            statusCell.style.padding = '12px 16px';
                                            const badge = document.createElement('span');
                                            badge.className = 'badge ' + (Number(product.stock_quantity) > 0 ? 'badge-active' : 'badge-inactive');
                                            badge.textContent = Number(product.stock_quantity) > 0 ? 'Active' : 'Out of Stock';
                                            statusCell.appendChild(badge);
                                            const actionCell = row.insertCell();
                                            actionCell.style.padding = '12px 16px';
                                            const actions = document.createElement('div');
                                            actions.style.cssText = 'display:flex;align-items:center;gap:8px;';
                                            const editButton = document.createElement('button');
                                            editButton.type = 'button';
                                            editButton.className = 'action-btn';
                                            editButton.textContent = 'Edit';
                                            editButton.setAttribute('aria-label', 'Edit ' + product.name);
                                            editButton.style.cssText = 'width:auto;padding:6px 10px;';
                                            editButton.addEventListener('click', () => openEditProductModal(product.id));
                                            actions.appendChild(editButton);
                                            const deleteButton = document.createElement('button');
                                            deleteButton.type = 'button';
                                            deleteButton.className = 'action-btn delete';
                                            deleteButton.textContent = 'Delete';
                                            deleteButton.setAttribute('aria-label', 'Delete ' + product.name);
                                            deleteButton.style.cssText = 'width:auto;padding:6px 10px;';
                                            deleteButton.addEventListener('click', () => deleteProduct(product.id, deleteButton));
                                            actions.appendChild(deleteButton);
                                            actionCell.appendChild(actions);
                                            const stock = Number(product.stock_quantity);
                                            if (stock === 0) outOfStock++;
                                            else if (stock < 10) lowStock++;
                                            else active++;
                                        });
                                        document.getElementById('product-stat-total').textContent = products.length;
                                        document.getElementById('product-stat-active').textContent = active;
                                        document.getElementById('product-stat-out').textContent = outOfStock;
                                        document.getElementById('product-stat-low').textContent = lowStock;
                                    }

                                    function openEditProductModal(productId) {
                                        const product = currentProducts.find(item => String(item.id) === String(productId));
                                        if (!product) {
                                            showToast('Could not find that product in the current store.', 'error');
                                            return;
                                        }
                                        openAddProductModal(product);
                                    }

                                    async function deleteProduct(productId, button) {
                                        const product = currentProducts.find(item => String(item.id) === String(productId));
                                        if (!product) {
                                            showToast('Could not find that product in the current store.', 'error');
                                            return;
                                        }
                                        if (!window.confirm(`Delete "${product.name}" from this store?`)) return;

                                        button.disabled = true;
                                        try {
                                            const data = new FormData();
                                            data.set('action', 'delete');
                                            data.set('product_id', String(product.id));
                                            const response = await fetch('api/products.php', {
                                                method: 'POST',
                                                body: data,
                                                headers: { 'Accept': 'application/json' }
                                            });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) {
                                                throw new Error(result.message || 'Unable to delete product.');
                                            }
                                            currentProducts = currentProducts.filter(item => String(item.id) !== String(product.id));
                                            renderProducts(currentProducts);
                                            showToast(result.message, 'success');
                                        } catch (error) {
                                            button.disabled = false;
                                            showToast(error.message, 'error');
                                        }
                                    }

                                    async function saveProduct(btn) {
                                        const form = document.getElementById('add-product-form');
                                        if (!form.reportValidity()) return;
                                        const editing = Boolean(form.dataset.productId);
                                        const data = new FormData(form);
                                        const categoryChoice = form.elements.category_choice.value;
                                        const selectedNewTypeName = document.getElementById('new_product_type_name').value.trim();
                                        const categoryName = editing
                                            ? form.dataset.categoryName || ''
                                            : categoryChoice === 'new'
                                                ? ''
                                                : productCategories.find(category => String(category.id) === categoryChoice)?.name || '';
                                        form.dataset.categoryName = categoryName;
                                        let variants;
                                        try {
                                            variants = collectProductVariants();
                                        } catch (error) {
                                            showToast(error.message, 'error');
                                            return;
                                        }
                                        if (editing) {
                                            data.set('product_id', form.dataset.productId);
                                        } else {
                                            const productChoice = form.elements.catalog_product_choice.value;
                                            if (!categoryChoice || !productChoice) {
                                                showToast('Choose a category and product.', 'error');
                                                return;
                                            }
                                            data.delete('category_choice');
                                            data.delete('catalog_product_choice');
                                            if (categoryChoice === 'new') data.set('category_name', form.elements.category_name.value.trim());
                                            else data.set('category_id', categoryChoice);
                                            if (productChoice === 'new') data.set('product_name', form.elements.product_name.value.trim());
                                            else data.set('catalog_product_id', productChoice);
                                        }
                                        data.set('product_type_id', document.getElementById('product_type_id').value);
                                        data.set('new_product_type_name', selectedNewTypeName);
                                        if (productTypeSelection === 'new' || (selectedNewTypeName !== '' && !document.getElementById('product_type_id').value)) {
                                            data.set('product_type', selectedNewTypeName);
                                        }
                                        data.set('variants', JSON.stringify(variants));
                                        data.set('is_featured', form.elements.is_featured.checked ? '1' : '0');
                                        btn.disabled = true;
                                        const originalButtonLabel = btn.textContent;
                                        btn.textContent = editing ? 'Saving…' : 'Adding…';
                                        try {
                                            if (productListPromise) await productListPromise;
                                            const response = await fetch('api/products.php', { method: 'POST', body: data, headers: { 'Accept': 'application/json' } });
                                            const result = await response.json();
                                            if (!response.ok || !result.success) throw new Error(result.message || 'Unable to save product.');
                                            const savedProducts = Array.isArray(result.products) ? result.products : [result.product];
                                            savedProducts.forEach(savedProduct => {
                                                const existingIndex = currentProducts.findIndex(item => String(item.id) === String(savedProduct.id));
                                                if (existingIndex === -1) currentProducts.unshift(savedProduct);
                                                else currentProducts[existingIndex] = savedProduct;
                                            });
                                            if (!editing) {
                                                productOptionsLoaded = false;
                                                productCatalogCache.clear();
                                            }
                                            renderProducts(currentProducts);
                                            closeModal(btn);
                                            showToast(result.message, 'success');
                                        } catch (error) {
                                            showToast(error.message, 'error');
                                            btn.disabled = false;
                                            btn.textContent = originalButtonLabel;
                                        }
                                    }

                                    // Delivery Zone Functions
                                    function addDeliveryZone() {
                                        const modal = document.createElement('div');
                                        modal.className = 'modal-overlay active';
                                        modal.innerHTML = `
                                            <div class="modal">
                                                <div class="modal-header">
                                                    <h3 class="modal-title">Add Delivery Zone</h3>
                                                    <button class="modal-close" onclick="closeModal(this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
                                                </div>
                                                <div class="modal-body">
                                                    <form id="add-zone-form">
                                                        <div class="form-grid">
                                                            <div class="form-group form-group-full">
                                                                <label for="zone_name">Zone Name <span class="required">*</span></label>
                                                                <input type="text" id="zone_name" name="zone_name" required placeholder="e.g. Sector 15, Noida">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="zone_pincodes">Pincodes (comma separated) <span class="required">*</span></label>
                                                                <input type="text" id="zone_pincodes" name="zone_pincodes" required placeholder="201301, 201302, 201303">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="zone_fee">Delivery Fee (₹)</label>
                                                                <input type="number" id="zone_fee" name="zone_fee" min="0" value="30" step="5" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="zone_min_order">Min Order (₹)</label>
                                                                <input type="number" id="zone_min_order" name="zone_min_order" min="0" value="100" step="50" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group">
                                                                <label for="zone_time">Est. Time (min)</label>
                                                                <input type="number" id="zone_time" name="zone_time" min="15" max="120" value="30" step="5" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                            </div>
                                                            <div class="form-group form-group-full">
                                                                <label>
                                                                    <input type="checkbox" name="zone_active" value="1" checked style="margin-right: 8px;"> Active
                                                                </label>
                                                            </div>
                                                        </div>
                                                    </form>
                                                </div>
                                                <div class="modal-footer">
                                                    <button class="btn-secondary" onclick="closeModal(this)">Cancel</button>
                                                    <button class="btn-primary" onclick="saveDeliveryZone(this)">Save Zone</button>
                                                </div>
                                            </div>
                                        `;
                                        document.body.appendChild(modal);
                                    }

                                    function saveDeliveryZone(btn) {
                                        const form = document.getElementById('add-zone-form');
                                        const formData = new FormData(form);
                                        const zone = Object.fromEntries(formData);
                                        
                                        const list = document.getElementById('delivery-zones-list');
                                        const emptyState = list.querySelector('.text-muted');
                                        if (emptyState) emptyState.parentElement.remove();
                                        
                                        const zoneCard = document.createElement('div');
                                        zoneCard.style.cssText = 'padding: 16px; border: 1px solid var(--border); border-radius: var(--radius); margin-bottom: 12px; background: var(--card);';
                                        zoneCard.innerHTML = `
                                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                                                <div>
                                                    <div style="font-weight: 600; color: var(--text);">${zone.zone_name}</div>
                                                    <div style="font-size: 13px; color: var(--text-muted); margin-top: 4px;">Pincodes: ${zone.zone_pincodes}</div>
                                                </div>
                                                <div style="display: flex; align-items: center; gap: 16px; font-size: 13px; color: var(--text-muted);">
                                                    <span>Fee: ₹${zone.zone_fee}</span>
                                                    <span>Min: ₹${zone.zone_min_order}</span>
                                                    <span>Time: ${zone.zone_time} min</span>
                                                    <span class="badge ${zone.zone_active ? 'badge-active' : 'badge-inactive'}">${zone.zone_active ? 'Active' : 'Inactive'}</span>
                                                </div>
                                            </div>
                                        `;
                                        list.appendChild(zoneCard);
                                        closeModal(btn);
                                    }

                                                                            // Operating Hours - Initialize day-of-week inputs
                                                                            function initOperatingHours() {
                                                                                const grid = document.getElementById('operating-hours-grid');
                                                                                if (!grid) return;

                                                                                                                                                            // Get operating hours from PHP
                                                                                                                                                            const operatingHours = <?php echo json_encode($operatingHours); ?>;

                                                                                const days = [
                                                                                    { key: 'monday', label: 'Monday', short: 'Mon' },
                                                                                    { key: 'tuesday', label: 'Tuesday', short: 'Tue' },
                                                                                    { key: 'wednesday', label: 'Wednesday', short: 'Wed' },
                                                                                    { key: 'thursday', label: 'Thursday', short: 'Thu' },
                                                                                    { key: 'friday', label: 'Friday', short: 'Fri' },
                                                                                    { key: 'saturday', label: 'Saturday', short: 'Sat' },
                                                                                    { key: 'sunday', label: 'Sunday', short: 'Sun' }
                                                                                ];

                                                                                days.forEach((day, index) => {
                                                                                                                                                                const hours = operatingHours[day.key] || { open: 1, open_time: '09:00', close_time: '21:00' };
                                                                                    const dayDiv = document.createElement('div');
                                                                                    dayDiv.className = 'form-group';
                                                                                    dayDiv.style.cssText = 'display: flex; flex-direction: column; gap: 6px; min-width: 140px;';
                                                                                    dayDiv.innerHTML = `
                                                                                        <label style="font-size: 13px; font-weight: 600; color: var(--text); display: flex; align-items: center; gap: 8px;">
                                                                                            <span style="width: 40px; font-size: 12px; color: var(--text-muted);">${day.short}</span>
                                                                                                                                                                        <input type="checkbox" name="open_${day.key}" value="1" ${hours.open ? 'checked' : ''} style="width: 16px; height: 16px; accent-color: var(--primary);">
                                                                                            <span>${day.label}</span>
                                                                                        </label>
                                                                                        <div style="display: flex; gap: 8px; align-items: center;">
                                                                                                                                                                        <input type="time" name="open_${day.key}_time" value="${hours.open_time}" style="flex: 1; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 13px;">
                                                                                            <span style="color: var(--text-muted); font-size: 12px;">–</span>
                                                                                                                                                                        <input type="time" name="close_${day.key}_time" value="${hours.close_time}" style="flex: 1; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); font-size: 13px;">
                                                                                        </div>
                                                                                    `;
                                                                                    grid.appendChild(dayDiv);

                                                                                    // Toggle time inputs based on checkbox
                                                                                    const checkbox = dayDiv.querySelector(`input[name="open_${day.key}"]`);
                                                                                    const timeInputs = dayDiv.querySelectorAll('input[type="time"]');
                                            
                                                                                    function toggleTimes() {
                                                                                        timeInputs.forEach(input => {
                                                                                            input.disabled = !checkbox.checked;
                                                                                            input.style.opacity = checkbox.checked ? '1' : '0.5';
                                                                                        });
                                                                                    }
                                            
                                                                                    checkbox.addEventListener('change', toggleTimes);
                                                                                    toggleTimes(); // Initial state
                                                                                });
                                                                            }

                                                                            function initDeliverySettings() {
                                                                                const form = document.getElementById('delivery-settings-form');
                                                                                if (!form) return;

                                                                                const fields = document.getElementById('self-delivery-fields');
                                                                                const modeInputs = form.querySelectorAll('input[name="delivery_mode"]');
                                                                                const status = document.getElementById('delivery-settings-status');
                                                                                const saveButton = document.getElementById('delivery-settings-save');

                                                                                function updateFields() {
                                                                                    const selfDelivery = form.querySelector('input[name="delivery_mode"]:checked')?.value === 'self_delivery';
                                                                                    fields.hidden = !selfDelivery;
                                                                                    fields.querySelectorAll('input').forEach(input => input.disabled = !selfDelivery);
                                                                                }

                                                                                modeInputs.forEach(input => input.addEventListener('change', updateFields));
                                                                                updateFields();

                                                                                form.addEventListener('submit', async event => {
                                                                                    event.preventDefault();
                                                                                    saveButton.disabled = true;
                                                                                    status.textContent = 'Saving...';
                                                                                    try {
                                                                                        const response = await fetch('api/delivery-settings.php', {
                                                                                            method: 'POST',
                                                                                            headers: {
                                                                                                'Accept': 'application/json',
                                                                                                'X-Requested-With': 'XMLHttpRequest'
                                                                                            },
                                                                                            body: new FormData(form)
                                                                                        });
                                                                                        const result = await response.json();
                                                                                        if (!response.ok || !result.success) {
                                                                                            throw new Error(result.message || 'Could not save delivery settings.');
                                                                                        }
                                                                                        status.textContent = result.message;
                                                                                        status.style.color = 'var(--success)';
                                                                                        showToast(result.message, 'success');
                                                                                    } catch (error) {
                                                                                        status.textContent = error.message;
                                                                                        status.style.color = 'var(--error)';
                                                                                        showToast(error.message, 'error');
                                                                                    } finally {
                                                                                        saveButton.disabled = false;
                                                                                    }
                                                                                });
                                                                            }

                                                                            const commonBusinessDocuments = <?php echo json_encode(
                                                                                ShopBusinessDocuments::COMMON_DOCUMENTS,
                                                                                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
                                                                            ); ?>;
                                                                            const categoryBusinessDocuments = <?php echo json_encode(
                                                                                ShopBusinessDocuments::CATEGORY_DOCUMENTS,
                                                                                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
                                                                            ); ?>;
                                                                            const savedBusinessDocuments = <?php echo json_encode(
                                                                                $shopBusinessDocuments,
                                                                                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
                                                                            ); ?>;
                                                                            const businessDocumentValues = {};
                                                                            Object.entries(savedBusinessDocuments).forEach(([key, document]) => {
                                                                                if (document && typeof document.drive_url === 'string') {
                                                                                    businessDocumentValues[key] = document.drive_url;
                                                                                }
                                                                            });

                                                                            function renderBusinessDocumentFields() {
                                                                                const categoryInput = document.getElementById('shop_category');
                                                                                const container = document.getElementById('business-documents-fields');
                                                                                if (!categoryInput || !container) return;

                                                                                const definitions = {
                                                                                    ...(categoryBusinessDocuments[categoryInput.value] || {}),
                                                                                    ...commonBusinessDocuments
                                                                                };
                                                                                container.replaceChildren();

                                                                                Object.entries(definitions).forEach(([key, definition]) => {
                                                                                    const field = document.createElement('div');
                                                                                    field.className = 'business-document-field';
                                                                                    const label = document.createElement('label');
                                                                                    label.htmlFor = `business_document_${key}`;
                                                                                    label.textContent = definition.label;
                                                                                    if (definition.required) {
                                                                                        const required = document.createElement('span');
                                                                                        required.className = 'business-document-required';
                                                                                        required.textContent = ' *';
                                                                                        label.appendChild(required);
                                                                                    }

                                                                                    const input = document.createElement('input');
                                                                                    input.type = 'url';
                                                                                    input.id = `business_document_${key}`;
                                                                                    input.name = `business_documents[${key}]`;
                                                                                    input.dataset.documentKey = key;
                                                                                    input.className = 'business-document-drive-link';
                                                                                    input.placeholder = 'https://drive.google.com/file/d/FILE_ID/view';
                                                                                    input.value = businessDocumentValues[key] || '';

                                                                                    const preview = document.createElement('div');
                                                                                    preview.className = 'business-document-preview';
                                                                                    const image = document.createElement('img');
                                                                                    image.alt = `${definition.label} preview`;
                                                                                    image.hidden = true;
                                                                                    const hint = document.createElement('span');
                                                                                    hint.className = 'business-document-preview-hint';
                                                                                    hint.setAttribute('role', 'status');
                                                                                    hint.textContent = 'Paste a public Drive link to preview the document image.';
                                                                                    preview.append(image, hint);
                                                                                    field.append(label, input, preview);
                                                                                    container.appendChild(field);
                                                                                    if (input.value) previewBusinessDocument(input, false);
                                                                                });
                                                                            }

                                                                            function getBusinessDocumentDriveInfo(value) {
                                                                                try {
                                                                                    const url = new URL(value);
                                                                                    if (
                                                                                        url.protocol !== 'https:'
                                                                                        || !['drive.google.com', 'drive.usercontent.google.com'].includes(url.hostname.toLowerCase())
                                                                                        || url.username
                                                                                        || url.password
                                                                                        || (url.port && url.port !== '443')
                                                                                    ) {
                                                                                        return null;
                                                                                    }
                                                                                    const pathMatch = url.pathname.match(/\/(?:file\/)?d\/([A-Za-z0-9_-]+)/);
                                                                                    const fileId = pathMatch ? pathMatch[1] : (url.searchParams.get('id') || '');
                                                                                    const resourceKey = url.searchParams.get('resourcekey') || '';
                                                                                    if (!/^[A-Za-z0-9_-]+$/.test(fileId)
                                                                                        || (resourceKey && !/^[A-Za-z0-9_-]+$/.test(resourceKey))) {
                                                                                        return null;
                                                                                    }
                                                                                    return { fileId, resourceKey };
                                                                                } catch (error) {
                                                                                    return null;
                                                                                }
                                                                            }

                                                                            function previewBusinessDocument(input, saveWhenLoaded) {
                                                                                const field = input.closest('.business-document-field');
                                                                                const image = field.querySelector('img');
                                                                                const hint = field.querySelector('.business-document-preview-hint');
                                                                                const value = input.value.trim();
                                                                                image.onload = null;
                                                                                image.onerror = null;
                                                                                image.hidden = true;
                                                                                image.removeAttribute('src');

                                                                                if (!value) {
                                                                                    hint.textContent = 'Paste a public Drive link to preview the document image.';
                                                                                    return;
                                                                                }

                                                                                const driveFile = getBusinessDocumentDriveInfo(value);
                                                                                if (!driveFile) {
                                                                                    hint.textContent = 'Enter a valid Google Drive file link.';
                                                                                    return;
                                                                                }

                                                                                hint.textContent = 'Checking the Drive link and loading preview…';
                                                                                image.onload = () => {
                                                                                    if (input.value.trim() !== value) return;
                                                                                    image.hidden = false;
                                                                                    hint.textContent = 'Drive link is accessible and its image preview loaded.';
                                                                                    if (saveWhenLoaded) scheduleProfileAutoSave();
                                                                                };
                                                                                image.onerror = () => {
                                                                                    if (input.value.trim() !== value) return;
                                                                                    hint.textContent = 'Preview unavailable. Check that the image is shared with anyone who has the link.';
                                                                                };
                                                                                const parameters = new URLSearchParams({
                                                                                    id: driveFile.fileId,
                                                                                    sz: 'w1000'
                                                                                });
                                                                                if (driveFile.resourceKey) parameters.set('resourcekey', driveFile.resourceKey);
                                                                                image.src = '/dukaan/api/drive-image-proxy.php?' + parameters.toString();
                                                                            }

                                                                            // Initialize on DOM ready
                                                                            document.addEventListener('DOMContentLoaded', function() {
                                                                                initOperatingHours();
                                                                                initDeliverySettings();
                                                                                productListPromise = loadProducts();
                                                                                renderBusinessDocumentFields();

                                                                                const categoryInput = document.getElementById('shop_category');
                                                                                if (categoryInput) categoryInput.addEventListener('change', renderBusinessDocumentFields);

                                                                                const profileForm = document.getElementById('profile-form');
                                                                                if (profileForm) {
                                                                                    const scheduleSaveForField = event => {
                                                                                        const field = event.target;
                                                                                        if (!(field instanceof Element)
                                                                                            || !field.matches('input:not([type="file"]), select, textarea')
                                                                                            || field.matches('.business-document-drive-link')) {
                                                                                            return;
                                                                                        }
                                                                                        scheduleProfileAutoSave();
                                                                                    };
                                                                                    profileForm.addEventListener('input', scheduleSaveForField);
                                                                                    profileForm.addEventListener('change', scheduleSaveForField);
                                                                                    profileForm.addEventListener('input', event => {
                                                                                        const input = event.target;
                                                                                        if (!(input instanceof HTMLInputElement)
                                                                                            || !input.matches('.business-document-drive-link')) {
                                                                                            return;
                                                                                        }

                                                                                        businessDocumentValues[input.dataset.documentKey] = input.value;
                                                                                        clearTimeout(Number(input.dataset.previewTimer || 0));
                                                                                        if (!input.value.trim()) {
                                                                                            previewBusinessDocument(input, false);
                                                                                            scheduleProfileAutoSave();
                                                                                            return;
                                                                                        }
                                                                                        input.dataset.previewTimer = String(setTimeout(() => {
                                                                                            previewBusinessDocument(input, true);
                                                                                        }, 400));
                                                                                    });
                                                                                    profileForm.addEventListener('change', event => {
                                                                                        const input = event.target;
                                                                                        if (!(input instanceof HTMLInputElement)
                                                                                            || !input.matches('.business-document-drive-link')) {
                                                                                            return;
                                                                                        }
                                                                                        clearTimeout(Number(input.dataset.previewTimer || 0));
                                                                                        businessDocumentValues[input.dataset.documentKey] = input.value;
                                                                                        if (!input.value.trim()) {
                                                                                            previewBusinessDocument(input, false);
                                                                                            scheduleProfileAutoSave();
                                                                                            return;
                                                                                        }
                                                                                        previewBusinessDocument(input, true);
                                                                                    });
                                                                                }

                                                                            });

                                                                                                                                                        // Toast notification system
                                                                                                                                                        function showToast(message, type = 'success') {
                                                                                                                                                            const container = document.getElementById('toast-container') || createToastContainer();
                                                                                                                                                            const toast = document.createElement('div');
                                                                                                                                                            toast.className = `toast toast-${type}`;
                                                                                                                                                            toast.innerHTML = `
                                                                                                                                                                <div style="display: flex; align-items: center; gap: 10px;">
                                                                                                                                                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;">
                                                                                                                                                                        ${type === 'success' ? '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>' : '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>'}
                                                                                                                                                                    </svg>
                                                                                                                                                                    <span>${message}</span>
                                                                                                                                                                </div>
                                                                                                                                                            `;
                                                                                                                                                            container.appendChild(toast);
                                                                                                                                                            // Animate in
                                                                                                                                                            requestAnimationFrame(() => toast.classList.add('show'));
                                                                                                                                                            // Auto remove
                                                                                                                                                            setTimeout(() => {
                                                                                                                                                                toast.classList.remove('show');
                                                                                                                                                                setTimeout(() => toast.remove(), 300);
                                                                                                                                                            }, 4000);
                                                                                                                                                        }

                                                                                                                                                        function createToastContainer() {
                                                                                                                                                            const container = document.createElement('div');
                                                                                                                                                            container.id = 'toast-container';
                                                                                                                                                            container.style.cssText = `
                                                                                                                                                                position: fixed;
                                                                                                                                                                bottom: 24px;
                                                                                                                                                                right: 24px;
                                                                                                                                                                z-index: 10000;
                                                                                                                                                                display: flex;
                                                                                                                                                                flex-direction: column;
                                                                                                                                                                gap: 12px;
                                                                                                                                                            `;
                                                                                                                                                            document.body.appendChild(container);
                                                                                                                                                            return container;
                                                                                                                                                        }

                                                                                                                                                        const shopLogoUpload = document.getElementById('shop-logo-upload');
                                                                                                                                                        const shopLogoPreview = document.getElementById('shop-logo-preview');
                                                                                                                                                        const shopLogoPlaceholder = document.getElementById('shop-logo-placeholder');
                                                                                                                                                        let shopLogoPreviewObjectUrl = null;
                                                                                                                                                        function restoreSavedShopLogoPreview() {
                                                                                                                                                            if (!shopLogoPreview || !shopLogoPlaceholder) return;
                                                                                                                                                            if (shopLogoPreviewObjectUrl) URL.revokeObjectURL(shopLogoPreviewObjectUrl);
                                                                                                                                                            shopLogoPreviewObjectUrl = null;
                                                                                                                                                            const savedLogoUrl = shopLogoPreview.dataset.savedLogoUrl || '';
                                                                                                                                                            if (savedLogoUrl) {
                                                                                                                                                                shopLogoPreview.src = savedLogoUrl;
                                                                                                                                                                shopLogoPreview.hidden = false;
                                                                                                                                                                shopLogoPlaceholder.hidden = true;
                                                                                                                                                            } else {
                                                                                                                                                                shopLogoPreview.removeAttribute('src');
                                                                                                                                                                shopLogoPreview.hidden = true;
                                                                                                                                                                shopLogoPlaceholder.hidden = false;
                                                                                                                                                            }
                                                                                                                                                        }
                                                                                                                                                        if (shopLogoUpload && shopLogoPreview && shopLogoPlaceholder) {
                                                                                                                                                            shopLogoUpload.addEventListener('change', () => {
                                                                                                                                                                const file = shopLogoUpload.files && shopLogoUpload.files[0];
                                                                                                                                                                if (!file) return;
                                                                                                                                                                const extension = file.name.split('.').pop().toLowerCase();
                                                                                                                                                                const supportedExtension = ['jpg', 'jpeg', 'png'].includes(extension);
                                                                                                                                                                const supportedType = file.type === '' || ['image/jpeg', 'image/png'].includes(file.type);
                                                                                                                                                                if (file.size >= 200 * 1024 || !supportedExtension || !supportedType) {
                                                                                                                                                                    shopLogoUpload.value = '';
                                                                                                                                                                    restoreSavedShopLogoPreview();
                                                                                                                                                                    showToast('Choose a JPG or PNG image under 200 KB.', 'error');
                                                                                                                                                                    return;
                                                                                                                                                                }
                                                                                                                                                                if (shopLogoPreviewObjectUrl) URL.revokeObjectURL(shopLogoPreviewObjectUrl);
                                                                                                                                                                shopLogoPreviewObjectUrl = URL.createObjectURL(file);
                                                                                                                                                                shopLogoPreview.src = shopLogoPreviewObjectUrl;
                                                                                                                                                                shopLogoPreview.hidden = false;
                                                                                                                                                                shopLogoPlaceholder.hidden = true;
                                                                                                                                                                scheduleProfileAutoSave();
                                                                                                                                                            });
                                                                                                                                                        }

                                                                                                                                                        let profileAutoSaveTimer = null;
                                                                                                                                                        let profileSaveInProgress = false;
                                                                                                                                                        let profileSavePending = false;

                                                                                                                                                        function scheduleProfileAutoSave() {
                                                                                                                                                            clearTimeout(profileAutoSaveTimer);
                                                                                                                                                            profileAutoSaveTimer = setTimeout(() => saveProfile(), 800);
                                                                                                                                                        }

                                                                                                                                                        async function saveProfile() {
                                                                                                                                                            const form = document.getElementById('profile-form');
                                                                                                                                                            if (!form) return;

                                                                                                                                                            clearTimeout(profileAutoSaveTimer);
                                                                                                                                                            profileAutoSaveTimer = null;
                                                                                                                                                            if (profileSaveInProgress) {
                                                                                                                                                                profileSavePending = true;
                                                                                                                                                                return;
                                                                                                                                                            }

                                                                                                                                                            const uploadedLogoFile = shopLogoUpload && shopLogoUpload.files
                                                                                                                                                                ? shopLogoUpload.files[0] || null
                                                                                                                                                                : null;
                                                                                                                                                            profileSaveInProgress = true;

                                                                                                                                                            try {
                                                                                                                                                                const formData = new FormData(form);
                                                                                                                                                                if (!String(formData.get('shop_latitude') || '').trim() || !String(formData.get('shop_longitude') || '').trim()) {
                                                                                                                                                                    formData.delete('shop_latitude');
                                                                                                                                                                    formData.delete('shop_longitude');
                                                                                                                                                                }
                                                                                                                                                                // Add operating hours from the form
                                                                                                                                                                const operatingHours = {};
                                                                                                                                                                const days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
                                                                                                                                                                days.forEach(day => {
                                                                                                                                                                    const checkbox = form.querySelector(`input[name="open_${day}"]`);
                                                                                                                                                                    const openTime = form.querySelector(`input[name="open_${day}_time"]`);
                                                                                                                                                                    const closeTime = form.querySelector(`input[name="close_${day}_time"]`);
                                                                                                                                                                    operatingHours[day] = {
                                                                                                                                                                        open: checkbox ? (checkbox.checked ? '1' : '0') : '1',
                                                                                                                                                                        open_time: openTime ? openTime.value : '09:00',
                                                                                                                                                                        close_time: closeTime ? closeTime.value : '21:00'
                                                                                                                                                                    };
                                                                                                                                                                });
                                                                                                                                                                formData.append('operating_hours', JSON.stringify(operatingHours));

                                                                                                                                                                const response = await fetch('update-store-profile.php', {
                                                                                                                                                                    method: 'POST',
                                                                                                                                                                    headers: {
                                                                                                                                                                        'X-Requested-With': 'XMLHttpRequest'
                                                                                                                                                                    },
                                                                                                                                                                    body: formData
                                                                                                                                                                });

                                                                                                                                                                const result = await response.json();
                                                                                                                                                                 if (!response.ok || !result.success) {
                                                                                                                                                                     throw new Error(result.message || 'Failed to save profile.');
                                                                                                                                                                 }

                                                                                                                                                                  if (result.logo_url && shopLogoPreview && shopLogoPlaceholder
                                                                                                                                                                      && (!shopLogoUpload || shopLogoUpload.files[0] === uploadedLogoFile)) {
                                                                                                                                                                     if (shopLogoPreviewObjectUrl) URL.revokeObjectURL(shopLogoPreviewObjectUrl);
                                                                                                                                                                     shopLogoPreviewObjectUrl = null;
                                                                                                                                                                     shopLogoPreview.src = result.logo_url;
                                                                                                                                                                     shopLogoPreview.dataset.savedLogoUrl = result.logo_url;
                                                                                                                                                                     shopLogoPreview.hidden = false;
                                                                                                                                                                     shopLogoPlaceholder.hidden = true;
                                                                                                                                                                     if (shopLogoUpload) shopLogoUpload.value = '';
                                                                                                                                                                }
                                                                                                                                                                 showToast('Store profile saved.', 'success');
                                                                                                                                                            } catch (error) {
                                                                                                                                                                console.error('Save error:', error);
                                                                                                                                                                 showToast('Could not save changes: ' + error.message, 'error');
                                                                                                                                                            } finally {
                                                                                                                                                                 profileSaveInProgress = false;
                                                                                                                                                                 if (profileSavePending) {
                                                                                                                                                                     profileSavePending = false;
                                                                                                                                                                      saveProfile();
                                                                                                                                                                 }
                                                                                                                                                            }
                                                                                                                                                        }

                                                                                        // Store dropdown functions
                                                                                        function toggleStoreDropdown() {
                                                                                            const menu = document.getElementById('store-dropdown-menu');
                                                                                            if (menu) {
                                                                                                menu.classList.toggle('show');
                                                                                            }
                                                                                        }

                                                                                        // Close dropdown when clicking outside
                                                                                        document.addEventListener('click', function(e) {
                                                                                            const dropdown = document.getElementById('store-dropdown');
                                                                                            const menu = document.getElementById('store-dropdown-menu');
                                                                                            if (dropdown && menu && !dropdown.contains(e.target)) {
                                                                                                menu.classList.remove('show');
                                                                                            }
                                                                                        });

                                                                                        // Create store modal
                                                                                        function openCreateStoreModal() {
                                                                                            const menu = document.getElementById('store-dropdown-menu');
                                                                                            if (menu) menu.classList.remove('show');
                                                                                            
                                                                                            const modal = document.createElement('div');
                                                                                            modal.className = 'modal-overlay active';
                                                                                            modal.innerHTML = `
                                                                                                <div class="modal">
                                                                                                    <div class="modal-header">
                                                                                                        <h3 class="modal-title">Create New Store</h3>
                                                                                                        <button class="modal-close" onclick="closeModal(this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
                                                                                                    </div>
                                                                                                    <div class="modal-body">
                                                                                                        <form id="create-store-form">
                                                                                                            <div class="form-grid">
                                                                                                                <div class="form-group form-group-full">
                                                                                                                    <label for="new_store_name">Store Name <span class="required">*</span></label>
                                                                                                                    <input type="text" id="new_store_name" name="new_store_name" required placeholder="e.g. Sharma Kirana Store">
                                                                                                                </div>
                                                                                                                <div class="form-group">
                                                                                                                    <label for="new_store_category">Category</label>
                                                                                                                    <select id="new_store_category" name="new_store_category" style="width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text);">
                                                                                                                        <option value="grocery">Grocery / Kirana</option>
                                                                                                                        <option value="supermarket">Supermarket</option>
                                                                                                                        <option value="pharmacy">Pharmacy / Medical</option>
                                                                                                                        <option value="bakery">Bakery</option>
                                                                                                                        <option value="dairy">Dairy / Milk Booth</option>
                                                                                                                        <option value="fruits_vegetables">Fruits & Vegetables</option>
                                                                                                                        <option value="electronics">Electronics</option>
                                                                                                                        <option value="clothing">Clothing / Textiles</option>
                                                                                                                        <option value="hardware">Hardware</option>
                                                                                                                        <option value="stationery">Stationery / Books</option>
                                                                                                                        <option value="other">Other</option>
                                                                                                                    </select>
                                                                                                                </div>
                                                                                                            </div>
                                                                                                        </form>
                                                                                                    </div>
                                                                                                    <div class="modal-footer">
                                                                                                        <button class="btn-secondary" onclick="closeModal(this)">Cancel</button>
                                                                                                        <button class="btn-primary" onclick="createStore(this)">Create Store</button>
                                                                                                    </div>
                                                                                                </div>
                                                                                            `;
                                                                                            document.body.appendChild(modal);
                                                                                        }

                                                                                        async function createStore(btn) {
                                                                                            const form = document.getElementById('create-store-form');
                                                                                            if (!form) return;

                                                                                            const originalText = btn.textContent;
                                                                                            btn.disabled = true;
                                                                                            btn.textContent = 'Creating...';

                                                                                            try {
                                                                                                const formData = new FormData(form);
                                                                                                formData.append('create_store', '1');

                                                                                                const response = await fetch('Dashboard.php', {
                                                                                                    method: 'POST',
                                                                                                    headers: {
                                                                                                        'X-Requested-With': 'XMLHttpRequest'
                                                                                                    },
                                                                                                    body: formData
                                                                                                });

                                                                                                if (!response.ok) {
                                                                                                    const errorText = await response.text();
                                                                                                    throw new Error(`HTTP ${response.status}: ${errorText}`);
                                                                                                }

                                                                                                const result = await response.json();

                                                                                                if (result.success) {
                                                                                                    showToast('Store created successfully!', 'success');
                                                                                                    closeModal(btn);
                                                                                                    // Reload page to show new store
                                                                                                    setTimeout(() => window.location.reload(), 1000);
                                                                                                } else {
                                                                                                    showToast(result.message || 'Failed to create store', 'error');
                                                                                                }
                                                                                            } catch (error) {
                                                                                                console.error('Create store error:', error);
                                                                                                showToast('Error: ' + error.message, 'error');
                                                                                            } finally {
                                                                                                btn.disabled = false;
                                                                                                btn.textContent = originalText;
                                                                                            }
                                                                                        }

                                                                                        async function togglePublicStorePage(button) {
                                                                                            if (button.disabled) return;

                                                                                            const nextOnline = button.dataset.isOnline !== '1';
                                                                                            const originalText = button.textContent;
                                                                                            button.disabled = true;
                                                                                            button.textContent = 'Saving...';

                                                                                            try {
                                                                                                const formData = new FormData();
                                                                                                formData.append('shop_id', button.dataset.shopId);
                                                                                                formData.append('is_online', nextOnline ? '1' : '0');
                                                                                                const response = await fetch('api/toggle-store-status.php', {
                                                                                                    method: 'POST',
                                                                                                    headers: { 'Accept': 'application/json' },
                                                                                                    body: formData
                                                                                                });
                                                                                                const result = await response.json();
                                                                                                if (!response.ok || !result.success) {
                                                                                                    throw new Error(result.message || 'Could not update the store page status.');
                                                                                                }

                                                                                                button.dataset.isOnline = nextOnline ? '1' : '0';
                                                                                                button.textContent = nextOnline ? 'Deactivate page' : 'Activate page';
                                                                                                button.className = nextOnline ? 'btn-secondary' : 'btn-primary';
                                                                                                const status = document.getElementById('public-store-status');
                                                                                                status.textContent = nextOnline ? 'Active' : 'Deactivated';
                                                                                                status.className = 'badge ' + (nextOnline ? 'badge-active' : 'badge-inactive');
                                                                                                showToast(nextOnline ? 'Store page activated.' : 'Store page deactivated.', 'success');
                                                                                            } catch (error) {
                                                                                                console.error('Store page status update failed:', error);
                                                                                                showToast(error.message || 'Could not update the store page status.', 'error');
                                                                                                button.textContent = originalText;
                                                                                            } finally {
                                                                                                button.disabled = false;
                                                                                            }
                                                                                        }

                                                                                        const storeUrlInput = document.getElementById('store-url-slug');
                                                                                        const storeUrlStatus = document.getElementById('store-url-status');
                                                                                        const saveStoreUrlButton = document.getElementById('save-store-url');
                                                                                        if (storeUrlInput && storeUrlStatus && saveStoreUrlButton) {
                                                                                            let currentStoreSlug = storeUrlInput.value.trim().toLowerCase();
                                                                                            let checkedStoreSlug = '';
                                                                                            let storeSlugAvailable = false;
                                                                                            let checkSequence = 0;
                                                                                            let checkTimer;

                                                                                            const setStoreUrlStatus = (message, state) => {
                                                                                                storeUrlStatus.textContent = message;
                                                                                                storeUrlStatus.dataset.state = state;
                                                                                            };

                                                                                            const checkStoreUrlAvailability = async () => {
                                                                                                const slug = storeUrlInput.value.trim().toLowerCase();
                                                                                                const sequence = ++checkSequence;
                                                                                                checkedStoreSlug = '';
                                                                                                storeSlugAvailable = false;
                                                                                                saveStoreUrlButton.disabled = true;

                                                                                                if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug) || slug.length < 4 || slug.length > 80) {
                                                                                                    setStoreUrlStatus('Use at least 4 lowercase letters, numbers, and single hyphens between words.', 'unavailable');
                                                                                                    return;
                                                                                                }

                                                                                                setStoreUrlStatus('Checking availability…', 'checking');
                                                                                                try {
                                                                                                    const params = new URLSearchParams({
                                                                                                        shop_id: saveStoreUrlButton.dataset.shopId,
                                                                                                        slug: slug
                                                                                                    });
                                                                                                    const response = await fetch('api/check-store-slug.php?' + params.toString(), {
                                                                                                        headers: { 'Accept': 'application/json' },
                                                                                                        cache: 'no-store'
                                                                                                    });
                                                                                                    const result = await response.json();
                                                                                                    if (sequence !== checkSequence) return;
                                                                                                    if (!response.ok || !result.success) {
                                                                                                        throw new Error(result.message || 'Could not check this store URL.');
                                                                                                    }

                                                                                                    checkedStoreSlug = slug;
                                                                                                    storeSlugAvailable = result.available === true;
                                                                                                    if (storeSlugAvailable) {
                                                                                                        const isCurrent = result.is_current === true;
                                                                                                        setStoreUrlStatus(
                                                                                                            isCurrent ? 'This is your current store URL.' : 'This URL name is available.',
                                                                                                            'available'
                                                                                                        );
                                                                                                        saveStoreUrlButton.disabled = isCurrent;
                                                                                                    } else {
                                                                                                        setStoreUrlStatus(result.message || 'This URL name is already in use.', 'unavailable');
                                                                                                    }
                                                                                                } catch (error) {
                                                                                                    if (sequence !== checkSequence) return;
                                                                                                    setStoreUrlStatus(error.message || 'Could not check this store URL.', 'error');
                                                                                                }
                                                                                            };

                                                                                            storeUrlInput.addEventListener('input', () => {
                                                                                                storeUrlInput.value = storeUrlInput.value.toLowerCase();
                                                                                                checkSequence++;
                                                                                                checkedStoreSlug = '';
                                                                                                storeSlugAvailable = false;
                                                                                                saveStoreUrlButton.disabled = true;
                                                                                                clearTimeout(checkTimer);
                                                                                                checkTimer = setTimeout(checkStoreUrlAvailability, 300);
                                                                                            });
                                                                                            storeUrlInput.addEventListener('blur', () => {
                                                                                                storeUrlInput.value = storeUrlInput.value.trim().toLowerCase();
                                                                                                clearTimeout(checkTimer);
                                                                                                checkStoreUrlAvailability();
                                                                                            });

                                                                                            saveStoreUrlButton.addEventListener('click', async () => {
                                                                                                const slug = storeUrlInput.value.trim().toLowerCase();
                                                                                                if (!storeSlugAvailable || checkedStoreSlug !== slug) return;

                                                                                                saveStoreUrlButton.disabled = true;
                                                                                                setStoreUrlStatus('Saving your store URL…', 'checking');
                                                                                                const formData = new FormData();
                                                                                                formData.append('shop_id', saveStoreUrlButton.dataset.shopId);
                                                                                                formData.append('slug', slug);
                                                                                                formData.append('csrf_token', saveStoreUrlButton.dataset.csrfToken);
                                                                                                try {
                                                                                                    const response = await fetch('api/save-store-slug.php', {
                                                                                                        method: 'POST',
                                                                                                        headers: { 'Accept': 'application/json' },
                                                                                                        body: formData
                                                                                                    });
                                                                                                    const result = await response.json();
                                                                                                    if (!response.ok || !result.success) {
                                                                                                        const saveError = new Error(result.message || 'Could not save your store URL.');
                                                                                                        saveError.status = response.status;
                                                                                                        throw saveError;
                                                                                                    }

                                                                                                    currentStoreSlug = result.slug;
                                                                                                    storeUrlInput.value = result.slug;
                                                                                                    checkedStoreSlug = result.slug;
                                                                                                    storeSlugAvailable = true;
                                                                                                    const publicStoreUrl = document.getElementById('public-store-url');
                                                                                                    if (publicStoreUrl) {
                                                                                                        publicStoreUrl.href = result.url;
                                                                                                        publicStoreUrl.textContent = result.url;
                                                                                                    }
                                                                                                    setStoreUrlStatus('Store URL saved and ready to share.', 'available');
                                                                                                    saveStoreUrlButton.disabled = true;
                                                                                                    showToast('Store URL updated successfully.', 'success');
                                                                                                } catch (error) {
                                                                                                    setStoreUrlStatus(error.message || 'Could not save your store URL.', 'error');
                                                                                                    if (error.status === 409) {
                                                                                                        storeSlugAvailable = false;
                                                                                                        checkedStoreSlug = '';
                                                                                                        checkStoreUrlAvailability();
                                                                                                    }
                                                                                                    saveStoreUrlButton.disabled = !storeSlugAvailable || checkedStoreSlug !== slug || slug === currentStoreSlug;
                                                                                                    showToast(error.message || 'Could not save your store URL.', 'error');
                                                                                                }
                                                                                            });

                                                                                            checkStoreUrlAvailability();
                                                                                        }
                                </script>
</body>
</html>
