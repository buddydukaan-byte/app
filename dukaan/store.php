<?php
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/StoreUrl.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';
require_once __DIR__ . '/../src/ShopBusinessDocuments.php';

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
$stmt = $pdo->prepare('SELECT * FROM shops WHERE slug = ? AND is_active = TRUE AND is_online = TRUE');
$stmt->execute([$slug]);
$shop = $stmt->fetch();

if (!$shop) {
    header('HTTP/1.0 404 Not Found');
    include __DIR__ . '/404.php';
    exit;
}

// Get products for this shop
$stmt = $pdo->prepare('SELECT * FROM products WHERE shop_id = ? AND is_active = TRUE ORDER BY is_featured DESC, created_at DESC');
$stmt->execute([$shop['id']]);
$products = $stmt->fetchAll();

// Get shop owner info
$stmt = $pdo->prepare('SELECT full_name, phone, email FROM users WHERE id = ?');
$stmt->execute([$shop['user_id']]);
$owner = $stmt->fetch();

$cartUrl = getPublicStoreUrl($shop['slug'], 'cart');
$storeTheme = ShopThemeSettings::isValid((string)($shop['store_theme'] ?? ''))
    ? (string)$shop['store_theme']
    : null;
$publicBusinessDocuments = ShopBusinessDocuments::forPublicDisplay(
    (string)($shop['category'] ?? ''),
    $shop['business_documents'] ?? []
);
?>
<!DOCTYPE html>
<html lang="en"<?php if ($storeTheme !== null): ?> data-theme="<?= htmlspecialchars($storeTheme, ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>>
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
            align-items: center;
            gap: 12px;
            text-decoration: none;
            color: var(--text);
        }

        .store-logo-mark {
            width: 44px; height: 44px; border-radius: 12px;
            background: linear-gradient(135deg, var(--primary), var(--primary-hover));
            display: flex; align-items: center; justify-content: center; color: white; font-size: 1.25rem;
        }

        .store-logo-info h1 {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--text);
            line-height: 1.2;
        }

        .store-logo-info .store-tagline {
            font-size: 0.8125rem;
            color: var(--text-muted);
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 18px;
            border-radius: var(--radius-sm);
            font-weight: 600;
            font-size: 0.875rem;
            text-decoration: none;
            border: none;
            cursor: pointer;
            transition: all var(--transition);
        }

        .btn-primary {
            background: var(--primary);
            color: white;
            box-shadow: 0 1px 2px rgba(37,99,235,0.2);
        }

        .btn-primary:hover {
            background: var(--primary-hover);
        }

        .btn-secondary {
            background: var(--bg);
            color: var(--text);
            border: 1px solid var(--border);
        }

        .btn-secondary:hover {
            background: var(--border);
        }

        .btn-icon {
            width: 40px;
            height: 40px;
            padding: 0;
            border-radius: var(--radius-sm);
        }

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

        .store-actions {
            display: flex;
            gap: 12px;
        }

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

        /* Categories */
        .categories-bar {
            display: flex;
            gap: 8px;
            overflow-x: auto;
            padding: 8px 0 16px;
            margin-bottom: 24px;
            scrollbar-width: none;
        }

        .categories-bar::-webkit-scrollbar {
            display: none;
        }

        .category-btn {
            padding: 8px 16px;
            border-radius: 100px;
            border: 1px solid var(--border);
            background: var(--card);
            color: var(--text-secondary);
            font-size: 0.875rem;
            font-weight: 500;
            white-space: nowrap;
            cursor: pointer;
            transition: all var(--transition);
        }

        .category-btn.active,
        .category-btn:hover {
            background: var(--primary);
            border-color: var(--primary);
            color: white;
        }

        /* Products Grid */
        .section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 16px;
        }

        .section-title {
            font-size: 1.125rem;
            font-weight: 700;
            color: var(--text);
        }

        .products-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
            gap: 16px;
        }

        .product-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            overflow: hidden;
            transition: all var(--transition);
        }

        .product-card:hover {
            box-shadow: var(--shadow-lg);
            border-color: transparent;
        }

        .product-image {
            aspect-ratio: 1;
            background: var(--bg);
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
        }

        .product-image svg {
            width: 60px;
            height: 60px;
            color: var(--text-muted);
        }

        .product-image .product-slide {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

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
            padding: 16px;
        }

        .product-name {
            font-size: 0.875rem;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 4px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .product-category {
            font-size: 0.75rem;
            color: var(--text-muted);
            margin-bottom: 8px;
        }

        .product-price-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .product-price {
            font-size: 1rem;
            font-weight: 700;
            color: var(--text);
        }

        .product-original-price {
            font-size: 0.75rem;
            color: var(--text-muted);
            text-decoration: line-through;
            margin-left: 8px;
        }

        .add-to-cart-btn {
            width: 100%;
            padding: 10px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: var(--radius-sm);
            font-weight: 600;
            font-size: 0.8125rem;
            cursor: pointer;
            transition: all var(--transition);
        }

        .add-to-cart-btn:hover {
            background: var(--primary-hover);
        }

        .add-to-cart-btn:disabled {
            background: var(--text-muted);
            cursor: not-allowed;
        }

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

        /* Responsive */
        @media (max-width: 768px) {
            .store-header {
                padding: 12px 16px;
            }

            .header-inner {
                flex-wrap: wrap;
            }

            .store-logo-info h1 {
                font-size: 1.125rem;
            }

            .main-content {
                padding: 16px;
            }

            .store-info-bar {
                flex-direction: column;
                align-items: flex-start;
                padding: 16px;
            }

            .store-meta {
                flex-direction: column;
                align-items: flex-start;
                gap: 8px;
            }

            .store-actions {
                width: 100%;
            }

            .store-actions .btn {
                flex: 1;
            }

            .products-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 12px;
            }

            .footer-inner {
                flex-direction: column;
                text-align: center;
            }
        }

        @media (max-width: 480px) {
            .products-grid {
                grid-template-columns: 1fr;
            }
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
            <a href="/dukaan.html" class="store-logo" aria-label="BuddyDukaan Home">
                <span class="store-logo-mark" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path>
                        <path d="M3 20V8"></path>
                        <path d="M21 20V8"></path>
                    </svg>
                </span>
                <div class="store-logo-info">
                    <span class="store-tagline">Powered by</span>
                    <span>BuddyDukaan</span>
                </div>
            </a>

            <div class="header-actions">
                <a href="<?= htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-icon" aria-label="Cart">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"></circle><circle cx="20" cy="21" r="1"></circle><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path></svg>
                </a>
                <a href="https://wa.me/<?= htmlspecialchars($shop['phone']) ?>" target="_blank" class="btn btn-secondary" style="font-size: 0.8125rem;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M20.52 3.48A11.78 11.78 0 0 0 12 0C5.37 0 0 5.37 0 12c0 1.78.44 3.48 1.2 4.92L0 24l6.6-1.78A11.77 11.77 0 0 0 12 24c6.63 0 12-5.37 12-12 0-.78-.07-1.54-.19-2.28a8.23 8.23 0 0 0-2.41-5.8 8.2 8.2 0 0 0-5.8-2.41C8.55 2.07 7.01 2 5.48 2.07A11.78 11.78 0 0 0 3.48 5.52 11.78 11.78 0 0 0 2.07 7.01 11.78 11.78 0 0 0 2.07 8.55 11.78 11.78 0 0 0 3.48 10.12 11.78 11.78 0 0 0 5.52 11.55c.5.07 1 .1 1.5.1 3.1 0 5.84-1.07 8.02-2.92a8.23 8.23 0 0 0 2.41-5.8 8.2 8.2 0 0 0-2.41-5.8 11.77 11.77 0 0 0-2.92-8.02z"></path></svg>
                    WhatsApp
                </a>
            </div>
        </div>
    </header>

    <main id="main" class="main-content" role="main">
        <!-- Store Info Bar -->
        <div class="store-info-bar">
            <div class="store-status">
                <span class="status-indicator <?= $shop['is_online'] ? '' : 'offline' ?>" aria-hidden="true"></span>
                <div>
                    <strong style="color: var(--text);"><?= $shop['is_online'] ? 'Open' : 'Closed' ?></strong>
                    <span style="color: var(--text-muted); font-size: 0.8125rem; margin-left: 8px;"><?= $shop['is_online'] ? 'Accepting orders' : 'Not accepting orders' ?></span>
                </div>
            </div>

            <div class="store-meta">
                <div class="meta-item">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                    <span><?= htmlspecialchars($shop['city']) ?>, <?= htmlspecialchars($shop['state']) ?></span>
                </div>
                <div class="meta-item">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
                    <span><?= htmlspecialchars($shop['phone']) ?></span>
                </div>
                <?php if (!empty($shop['email'])): ?>
                    <div class="meta-item">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                        <span><?= htmlspecialchars($shop['email']) ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="store-actions">
                <button class="btn btn-secondary btn-icon" onclick="copyStoreUrl()" aria-label="Copy store link">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                </button>
                <a href="https://wa.me/<?= htmlspecialchars($shop['phone']) ?>" target="_blank" class="btn btn-primary">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M20.52 3.48A11.78 11.78 0 0 0 12 0C5.37 0 0 5.37 0 12c0 1.78.44 3.48 1.2 4.92L0 24l6.6-1.78A11.77 11.77 0 0 0 12 24c6.63 0 12-5.37 12-12 0-.78-.07-1.54-.19-2.28a8.23 8.23 0 0 0-2.41-5.8 8.2 8.2 0 0 0-5.8-2.41C8.55 2.07 7.01 2 5.48 2.07A11.78 11.78 0 0 0 3.48 5.52 11.78 11.78 0 0 0 2.07 7.01 11.78 11.78 0 0 0 2.07 8.55 11.78 11.78 0 0 0 3.48 10.12 11.78 11.78 0 0 0 5.52 11.55c.5.07 1 .1 1.5.1 3.1 0 5.84-1.07 8.02-2.92a8.23 8.23 0 0 0 2.41-5.8 8.2 8.2 0 0 0-2.41-5.8 11.77 11.77 0 0 0-2.92-8.02z"></path></svg>
                    Order on WhatsApp
                </a>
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

        <!-- Categories -->
        <div class="categories-bar" role="tablist" aria-label="Product categories">
            <button class="category-btn active" role="tab" aria-selected="true" data-category="all">All</button>
            <?php
            $categories = array_unique(array_column($products, 'category'));
            foreach ($categories as $cat):
                if (!empty($cat)):
            ?>
                <button class="category-btn" role="tab" aria-selected="false" data-category="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></button>
            <?php endif; endforeach; ?>
        </div>

        <!-- Products -->
        <div class="section-header">
            <h2 class="section-title">Products</h2>
            <span style="color: var(--text-muted); font-size: 0.875rem;"><?= count($products) ?> items</span>
        </div>

        <?php if (empty($products)): ?>
            <div class="empty-state">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path><path d="M3 20V8"></path><path d="M21 20V8"></path></svg>
                <h3>No products yet</h3>
                <p>This store hasn't added any products yet</p>
            </div>
        <?php else: ?>
            <div class="products-grid" id="productsGrid">
                <?php foreach ($products as $product): ?>
                    <?php
                    $productImages = json_decode($product['images'] ?? '[]', true);
                    $productImages = is_array($productImages) ? array_values(array_filter($productImages, 'is_string')) : [];
                    ?>
                    <article class="product-card" data-category="<?= htmlspecialchars($product['category']) ?>">
                        <div class="product-image">
                            <?php if (!empty($productImages)): ?>
                                <?php foreach ($productImages as $imageIndex => $imageUrl): ?>
                                    <img class="product-slide" src="<?= htmlspecialchars($imageUrl) ?>" alt="<?= htmlspecialchars($product['name']) ?> image <?= $imageIndex + 1 ?>" style="display: <?= $imageIndex === 0 ? 'block' : 'none' ?>;" onerror="retryDriveImage(this)">
                                <?php endforeach; ?>
                                <?php if (count($productImages) > 1): ?>
                                    <button type="button" class="product-slider-control product-slider-prev" aria-label="Previous product image" onclick="changeProductSlide(this, -1)">&#8249;</button>
                                    <button type="button" class="product-slider-control product-slider-next" aria-label="Next product image" onclick="changeProductSlide(this, 1)">&#8250;</button>
                                    <span class="product-slider-counter" aria-live="polite">1 / <?= count($productImages) ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><path d="M21 15l-5-5L5 21"></path></svg>
                            <?php endif; ?>
                            <?php if ($product['is_featured']): ?>
                                <span class="product-badge">Featured</span>
                            <?php endif; ?>
                        </div>
                        <div class="product-info">
                            <h3 class="product-name"><?= htmlspecialchars($product['name']) ?></h3>
                            <p class="product-category"><?= htmlspecialchars($product['category']) ?></p>
                            <div class="product-price-row">
                                <div>
                                    <span class="product-price">₹<?= number_format($product['price'], 2) ?></span>
                                    <?php if (in_array($product['packaging_charge_enabled'] ?? false, [true, 1, '1', 't', 'true'], true)
                                        && (float)$product['packaging_charge'] > 0): ?>
                                        <small class="product-packaging-fee">+ ₹<?= number_format((float)$product['packaging_charge'], 2) ?> packaging per unit</small>
                                    <?php endif; ?>
                                    <?php if (!empty($product['compare_at_price']) && $product['compare_at_price'] > $product['price']): ?>
                                        <span class="product-original-price">₹<?= number_format($product['compare_at_price'], 2) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <button class="add-to-cart-btn" data-product-id="<?= $product['id'] ?>" <?= $product['stock_quantity'] <= 0 ? 'disabled' : '' ?>>
                                <?= $product['stock_quantity'] <= 0 ? 'Out of Stock' : 'Add to Cart' ?>
                            </button>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>

    <footer class="store-footer" role="contentinfo">
        <div class="footer-inner">
            <div class="footer-brand">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path><path d="M3 20V8"></path><path d="M21 20V8"></path></svg>
                BuddyDukaan
            </div>
            <nav class="footer-links" aria-label="Footer">
                <a href="/dukaan.html">BuddyDukaan Home</a>
                <a href="mailto:support@buddydukaan.com?subject=Privacy%20Policy">Privacy</a>
                <a href="mailto:support@buddydukaan.com?subject=Terms%20of%20Service">Terms</a>
                <a href="https://wa.me/<?= rawurlencode((string)$shop['phone']) ?>" target="_blank" rel="noopener noreferrer">Contact Store</a>
            </nav>
        </div>
    </footer>

    <script>
        // Theme System
        (function() {
            const themes = <?= json_encode(array_keys(ShopThemeSettings::THEMES), JSON_THROW_ON_ERROR) ?>;
            const storeTheme = <?= json_encode($storeTheme, JSON_THROW_ON_ERROR) ?>;
            if (storeTheme) {
                document.documentElement.setAttribute('data-theme', storeTheme);
                return;
            }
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

        // Category filtering
        const categoryBtns = document.querySelectorAll('.category-btn');
        const productCards = document.querySelectorAll('.product-card');

        categoryBtns.forEach(btn => {
            btn.addEventListener('click', function() {
                const category = this.dataset.category;

                categoryBtns.forEach(b => {
                    b.classList.remove('active');
                    b.setAttribute('aria-selected', 'false');
                });
                this.classList.add('active');
                this.setAttribute('aria-selected', 'true');

                productCards.forEach(card => {
                    if (category === 'all' || card.dataset.category === category) {
                        card.style.display = 'block';
                    } else {
                        card.style.display = 'none';
                    }
                });
            });
        });

        // Copy store URL
        function copyStoreUrl() {
            const url = window.location.href;
            navigator.clipboard.writeText(url).then(() => {
                // Show toast
                const toast = document.createElement('div');
                toast.textContent = 'Link copied!';
                toast.style.cssText = 'position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); background: var(--text); color: white; padding: 12px 24px; border-radius: 8px; z-index: 1000; font-weight: 500;';
                document.body.appendChild(toast);
                setTimeout(() => toast.remove(), 2000);
            });
        }

        // Add to cart (placeholder)
        document.querySelectorAll('.add-to-cart-btn').forEach(btn => {
            btn.addEventListener('click', function() {
                const productId = this.dataset.productId;
                alert('Add to cart functionality coming soon! Product ID: ' + productId);
            });
        });
    </script>
</body>
</html>