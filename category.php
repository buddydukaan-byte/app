<?php
$categoryName = $_GET['category'] ?? '';
if (!is_string($categoryName)) {
    $categoryName = '';
}
$categoryName = trim($categoryName);
if ($categoryName === '' || strlen($categoryName) > 80) {
    http_response_code(400);
    $categoryName = '';
}
$categoryNameJson = json_encode(
    $categoryName,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
if ($categoryNameJson === false) {
    throw new RuntimeException('Could not encode the selected category.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Browse BuddyDukaan products by category and product type.">
    <title><?= htmlspecialchars($categoryName !== '' ? $categoryName : 'Category', ENT_QUOTES, 'UTF-8') ?> | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #fff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --orange: #e98135;
            --shadow: 0 8px 26px rgba(22, 50, 31, .07);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; color: var(--ink); background: var(--canvas); }
        button, a { font: inherit; -webkit-tap-highlight-color: transparent; }
        a { color: inherit; }
        .site-header {
            position: sticky;
            top: 0;
            z-index: 5;
            border-bottom: 1px solid var(--line);
            background: rgba(255,255,255,.96);
            backdrop-filter: blur(12px);
        }
        .header-inner {
            max-width: 1240px;
            min-height: 76px;
            margin: auto;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            gap: 24px;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--green-dark);
            font-size: 1.25rem;
            font-weight: 800;
            text-decoration: none;
            white-space: nowrap;
        }
        .category-back-link {
            width: 44px;
            height: 44px;
            display: inline-grid;
            place-items: center;
            flex: 0 0 auto;
            border: 1px solid var(--line);
            border-radius: 12px;
            color: var(--green-dark);
            background: #fff;
            text-decoration: none;
            transition: background .15s ease, border-color .15s ease;
        }
        .category-back-link:hover { border-color: var(--green); background: var(--green-soft); text-decoration: none; }
        .category-back-link:focus-visible { outline: 3px solid var(--green); outline-offset: 3px; }
        .category-back-link svg { width: 19px; height: 19px; }
        .brand-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            color: #fff;
            background: var(--green);
        }
        .header-actions { display: flex; align-items: center; gap: 12px; margin-left: auto; }
        .location-button {
            min-width: 180px;
            max-width: 330px;
            padding: 8px 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            border: 0;
            border-radius: 12px;
            color: var(--ink);
            text-align: left;
            background: transparent;
            cursor: pointer;
        }
        .location-button:hover { background: var(--canvas); }
        .location-copy { min-width: 0; }
        .location-label { display: block; color: var(--muted); font-size: .73rem; }
        .location-value {
            display: block;
            overflow: hidden;
            font-size: .88rem;
            font-weight: 700;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .account-link {
            min-width: 44px;
            height: 44px;
            padding: 0 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border-radius: 12px;
            color: var(--green-dark);
            font-size: .9rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }
        .account-link:hover, .cart-link:hover { background: var(--green); color: #fff; }
        .account-icon { width: 22px; height: 22px; flex: 0 0 auto; }
        .cart-link {
            position: relative;
            width: 44px;
            height: 44px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            color: var(--green-dark);
            background: var(--green-soft);
            text-decoration: none;
            transition: background .15s ease, color .15s ease;
        }
        .cart-link svg { width: 22px; height: 22px; }
        .cart-count {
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
            background: var(--orange);
            font-size: .7rem;
            font-weight: 700;
        }
        @media (max-width: 900px) {
            .brand { display: none; }
            .header-inner { justify-content: space-between; gap: 12px; }
            .location-button {
                min-width: 0;
                max-width: none;
                flex: 1;
                margin-left: 0;
                justify-content: flex-start;
            }
        }
        @media (max-width: 640px) {
            .header-inner { min-height: 66px; padding: 10px 14px; gap: 6px; }
            .location-button { padding: 6px 8px; }
            .location-label { font-size: .65rem; }
            .location-value { font-size: .8rem; }
            .header-actions { gap: 4px; }
            .account-link {
                width: 44px;
                padding: 0;
                margin-left: 4px;
                background: var(--green-soft);
                font-size: 0;
            }
            .account-link:hover .account-icon { color: #fff; }
            .account-label { display: none; }
        }
        @media (min-width: 901px) {
            .account-link { width: 44px; padding: 0; background: var(--green-soft); }
            .account-label { display: none; }
        }
        main { max-width: 1240px; margin: 0 auto; padding: 28px 24px 56px; }
        .breadcrumb { margin: 0 0 16px; color: var(--muted); font-size: .85rem; }
        .breadcrumb a { color: var(--green-dark); font-weight: 650; text-decoration: none; }
        .page-heading { margin: 0 0 22px; }
        .page-heading h1 { margin: 0 0 5px; font-size: clamp(1.55rem, 3vw, 2rem); letter-spacing: -.03em; }
        .page-heading p { margin: 0; color: var(--muted); font-size: .92rem; }
        .catalog-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 22px; align-items: start; }
        .catalog-layout.has-types { grid-template-columns: 190px minmax(0, 1fr); }
        .type-sidebar {
            position: sticky;
            top: 84px;
            max-height: calc(100vh - 104px);
            padding: 12px;
            overflow-y: auto;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: var(--surface);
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
            color: var(--ink);
            text-align: left;
            background: transparent;
            cursor: pointer;
        }
        .type-link:hover, .type-link.active { border-color: #cde2d2; background: var(--green-soft); }
        .type-thumbnail {
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            overflow: hidden;
            border-radius: 9px;
            background: #f7faf7;
        }
        .type-thumbnail img { width: 86%; height: 86%; object-fit: contain; }
        .type-thumbnail .image-placeholder { font-size: 1.5rem; }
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
        .product-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
        .product-card {
            min-width: 0;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: var(--surface);
            box-shadow: 0 3px 12px rgba(22, 50, 31, .04);
        }
        .product-image {
            width: 100%;
            height: 180px;
            min-height: 180px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            overflow: hidden;
            background: #f7faf7;
        }
        .product-details-link { width: 100%; height: 100%; display: grid; place-items: center; }
        .product-details-link:focus-visible { outline: 3px solid var(--green); outline-offset: -3px; }
        .product-image img { width: 86%; height: 86%; object-fit: contain; }
        .image-placeholder { color: #83a48b; font-size: 2rem; }
        .product-info { min-width: 0; flex: 1; padding: 12px; display: flex; flex-direction: column; align-items: flex-start; }
        .product-name {
            width: 100%;
            min-height: 2.6em;
            margin: 0;
            display: -webkit-box;
            overflow: hidden;
            font-size: .95rem;
            line-height: 1.3;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
        }
        .product-unit { margin: 5px 0 8px; color: var(--muted); font-size: .77rem; }
        .variant-dialog {
            width: min(460px, calc(100% - 28px));
            max-height: calc(100vh - 28px);
            padding: 0;
            overflow: auto;
            border: 0;
            border-radius: 16px;
            box-shadow: 0 25px 80px rgba(15, 35, 22, .25);
        }
        .variant-dialog::backdrop { background: rgba(12, 24, 16, .48); backdrop-filter: blur(3px); }
        .variant-dialog-content { padding: 22px; }
        .variant-dialog-content h2 { margin: 0 0 6px; font-size: 1.15rem; }
        .variant-dialog-content > p { margin: 0 0 14px; color: var(--muted); font-size: .86rem; }
        .variant-options { display: grid; gap: 8px; }
        .variant-option {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 10px;
            padding: 11px;
            border: 1px solid var(--line);
            border-radius: 10px;
        }
        .variant-option-details { min-width: 0; display: grid; gap: 4px; }
        .variant-option-name { min-width: 0; font-size: .86rem; font-weight: 700; }
        .variant-option-price { font-size: .82rem; font-weight: 700; white-space: nowrap; }
        .variant-quantity-control { display: flex; align-items: center; gap: 4px; }
        .variant-quantity-control button {
            min-width: 34px;
            min-height: 34px;
            padding: 0 8px;
            border: 1px solid var(--line);
            border-radius: 8px;
            color: var(--green-dark);
            background: #fff;
            font-weight: 750;
            cursor: pointer;
        }
        .variant-quantity-control button:disabled { opacity: .55; cursor: not-allowed; }
        .variant-quantity-value { min-width: 22px; text-align: center; font-weight: 700; }
        .variant-dialog-actions { display: flex; gap: 10px; margin-top: 16px; }
        .variant-dialog-actions button { flex: 1; min-height: 42px; border-radius: 9px; font-weight: 700; cursor: pointer; }
        .variant-dialog-cancel { border: 1px solid var(--line); color: var(--ink); background: #fff; }
        .price-row { display: flex; align-items: baseline; gap: 7px; flex-wrap: wrap; }
        .product-price { font-size: 1rem; font-weight: 800; }
        .product-price-note { margin: 4px 0 8px; color: var(--muted); font-size: .72rem; line-height: 1.35; }
        .product-price-help-link {
            padding: 0;
            border: 0;
            color: var(--green-dark);
            background: transparent;
            font: inherit;
            text-decoration: underline;
            cursor: pointer;
        }
        .price-info-dialog {
            width: min(460px, calc(100% - 28px));
            max-height: min(85vh, 640px);
            padding: 0;
            border: 0;
            border-radius: 16px;
            box-shadow: 0 25px 80px rgba(15, 35, 22, .25);
        }
        .price-info-dialog::backdrop { background: rgba(12, 24, 16, .48); backdrop-filter: blur(3px); }
        .price-info-content { padding: 22px; }
        .price-info-content h2 { margin: 0 0 6px; }
        .price-info-content > p, .price-info-content li { color: var(--muted); font-size: .88rem; line-height: 1.5; }
        .price-info-content ul { padding-left: 22px; }
        .price-info-content li + li { margin-top: 6px; }
        .price-info-close {
            width: 100%;
            min-height: 42px;
            margin-top: 10px;
            border: 0;
            border-radius: 9px;
            color: white;
            background: var(--green);
            font-weight: 700;
            cursor: pointer;
        }
        .cart-control { width: 100%; margin-top: auto; }
        .add-button {
            width: 100%;
            min-height: 38px;
            border: 1px solid #b9d6c1;
            border-radius: 9px;
            color: var(--green-dark);
            background: #fff;
            font-size: .82rem;
            font-weight: 750;
            cursor: pointer;
        }
        .add-button:hover { border-color: var(--green); background: var(--green-soft); }
        .add-button:disabled, .quantity-button:disabled { opacity: .6; cursor: wait; }
        .quantity-control {
            min-height: 38px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            overflow: hidden;
            border: 1px solid var(--green);
            border-radius: 9px;
            color: #fff;
            background: var(--green);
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
        .quantity-value { min-width: 24px; text-align: center; font-weight: 750; }
        .cart-status { margin: 5px 0 0; color: #b42318; font-size: .72rem; line-height: 1.35; }
        .state-panel {
            min-height: 180px;
            padding: 30px 18px;
            display: grid;
            place-items: center;
            border: 1px dashed #cbd8cd;
            border-radius: 16px;
            color: var(--muted);
            text-align: center;
            background: rgba(255,255,255,.65);
        }
        .state-panel p { margin: 0; line-height: 1.55; }
        .load-more {
            min-height: 44px;
            margin: 24px auto 0;
            padding: 0 22px;
            display: block;
            border: 1px solid #b9d6c1;
            border-radius: 10px;
            color: var(--green-dark);
            background: #fff;
            font-weight: 700;
            cursor: pointer;
        }
        .load-more:hover { background: var(--green-soft); }
        button:focus-visible, a:focus-visible { outline: 3px solid rgba(24, 122, 69, .35); outline-offset: 2px; }
        [hidden] { display: none !important; }
        @media (max-width: 1100px) {
            .product-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        }
        @media (max-width: 960px) {
            .product-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        }
        @media (max-width: 760px) {
            .header-actions { gap: 4px; }
            main { padding: 22px 16px 42px; }
            .catalog-layout.has-types { grid-template-columns: 96px minmax(0, 1fr); gap: 10px; }
            .type-sidebar { top: 70px; max-height: calc(100vh - 84px); padding: 6px; border-radius: 11px; }
            .type-sidebar h2 { margin-bottom: 6px; font-size: .76rem; text-align: center; }
            .type-navigation { gap: 4px; }
            .type-link { grid-template-columns: 1fr; gap: 4px; padding: 5px 3px; text-align: center; }
            .type-thumbnail { width: 42px; height: 42px; justify-self: center; }
            .type-label { font-size: .68rem; }
            .product-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
            .product-image { height: 104px; min-height: 104px; }
            .product-info { padding: 8px; }
            .product-name { font-size: .84rem; }
            .product-unit { margin: 4px 0 6px; font-size: .7rem; }
            .product-price { font-size: .88rem; }
            .product-price-note { font-size: .63rem; }
            .quantity-button { width: 28px; height: 34px; }
            .quantity-value { min-width: 18px; font-size: .8rem; }
            .add-button { min-height: 34px; font-size: .76rem; }
        }
        @media (max-width: 380px) {
            .header-inner { padding-right: 10px; padding-left: 10px; }
            main { padding-right: 10px; padding-left: 10px; }
            .product-card { border-radius: 11px; }
            .product-image { height: 92px; min-height: 92px; }
            .product-info { padding: 6px; }
            .product-name { font-size: .78rem; }
            .product-unit { font-size: .66rem; }
            .product-price { font-size: .82rem; }
            .quantity-button { width: 24px; }
            .quantity-value { min-width: 16px; }
            .catalog-layout.has-types { grid-template-columns: 82px minmax(0, 1fr); gap: 8px; }
            .type-thumbnail { width: 36px; height: 36px; }
            .type-label { font-size: .64rem; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a class="category-back-link" href="/index.php" aria-label="Back to home" title="Back to home">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M19 12H5M12 19l-7-7 7-7"></path>
                </svg>
            </a>
            <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                <span class="brand-mark" aria-hidden="true">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9v12h14V9M9 21v-7h6v7"></path>
                    </svg>
                </span>
                BuddyDukaan
            </a>
            <a class="location-button" id="locationButton" data-location-link href="/index.php?openLocation=1" aria-label="Change delivery location">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                    <circle cx="12" cy="10" r="2.5"></circle>
                </svg>
                <span class="location-copy">
                    <span class="location-label">Deliver to</span>
                    <span class="location-value" id="locationValue" data-customer-location>Choose your location</span>
                </span>
            </a>
            <nav class="header-actions" aria-label="Account and cart">
                <a class="account-link" href="/cust/sign_in.php" id="accountLink" aria-label="Sign in or open your account">
                    <svg class="account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="8" r="4"></circle>
                        <path d="M4 21a8 8 0 0 1 16 0"></path>
                    </svg>
                    <span class="account-label" id="accountLabel">Sign in</span>
                </a>
                <a class="cart-link" href="/cust/cart.php" id="cartLink" hidden aria-label="Shopping cart">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                        <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                    </svg>
                    <span class="cart-count" id="cartCount">0</span>
                </a>
            </nav>
        </div>
    </header>

    <main>
        <p class="breadcrumb"><a href="/index.php">Shop by category</a> <span aria-hidden="true">/</span> <?= htmlspecialchars($categoryName, ENT_QUOTES, 'UTF-8') ?></p>
        <div class="page-heading">
            <h1><?= htmlspecialchars($categoryName !== '' ? $categoryName : 'Category unavailable', ENT_QUOTES, 'UTF-8') ?></h1>
            <p id="deliveryRadiusNote">Browse available products from stores near your delivery address.</p>
        </div>
        <div class="catalog-layout" id="catalogLayout">
            <aside class="type-sidebar" id="typeSidebar" aria-label="Product types" hidden>
                <h2>Product types</h2>
                <nav class="type-navigation" id="productTypeNavigation" aria-label="Browse product types"></nav>
            </aside>
            <div class="catalog-content">
                <div id="productsState" class="state-panel" role="status" aria-live="polite">
                    <p><?= $categoryName === '' || strlen($categoryName) > 80 ? 'Choose a category from the shop homepage.' : 'Loading products...' ?></p>
                </div>
                <div id="productGroups"></div>
                <button type="button" class="load-more" id="loadMoreButton" hidden>Load more products</button>
            </div>
        </div>
    </main>

    <dialog id="priceInfoDialog" class="price-info-dialog" aria-labelledby="priceInfoDialogTitle">
        <div class="price-info-content">
            <h2 id="priceInfoDialogTitle">How will we choose the price?</h2>
            <p>Temporary price-selection assumption</p>
            <p>At checkout, we plan to compare current offers for the same product, type and unit.</p>
            <ul>
                <li>Only offers from online shops with available stock are considered.</li>
                <li>We assume the lowest current price is the best price.</li>
                <li>If prices match, we may prefer better stock availability and then a nearer shop.</li>
            </ul>
            <p>These are temporary assumptions. Prices and stock can change, and the final selection rules will be confirmed before checkout.</p>
            <form method="dialog">
                <button type="submit" class="price-info-close">Got it</button>
            </form>
        </div>
    </dialog>

    <dialog id="variantDialog" class="variant-dialog" aria-labelledby="variantDialogTitle">
        <div class="variant-dialog-content">
            <h2 id="variantDialogTitle">Choose variants</h2>
            <p id="variantDialogProductName"></p>
            <div class="variant-options" id="variantOptions"></div>
            <div class="variant-dialog-actions">
                <button type="button" class="variant-dialog-cancel" id="variantDialogCancel">Close</button>
            </div>
        </div>
    </dialog>

    <script src="/cust/pending-cart.js"></script>
    <script src="/cust/customer-location.js"></script>
    <script>
        const categoryName = <?php echo $categoryNameJson; ?>;
        const catalogEndpoint = '/dukaan/api/customer-catalog.php';
        const catalogLayout = document.getElementById('catalogLayout');
        const typeSidebar = document.getElementById('typeSidebar');
        const productTypeNavigation = document.getElementById('productTypeNavigation');
        const productGroups = document.getElementById('productGroups');
        const productsState = document.getElementById('productsState');
        const loadMoreButton = document.getElementById('loadMoreButton');
        const accountLink = document.getElementById('accountLink');
        const accountLabel = document.getElementById('accountLabel');
        const cartLink = document.getElementById('cartLink');
        const cartCount = document.getElementById('cartCount');
        const locationButton = document.getElementById('locationButton');
        const locationValue = document.getElementById('locationValue');
        const priceInfoDialog = document.getElementById('priceInfoDialog');
        const variantDialog = document.getElementById('variantDialog');
        const variantDialogProductName = document.getElementById('variantDialogProductName');
        const variantOptions = document.getElementById('variantOptions');
        const variantDialogCancel = document.getElementById('variantDialogCancel');
        const locationCacheKey = 'buddydukaan-shop-location';
        const cartQuantities = new Map();
        const serverCartQuantities = new Map();
        const productControls = new Map();
        const busyProducts = new Set();
        const touchedProducts = new Set();
        const productTypeGrids = new Map();
        const typeImageCacheKey = 'buddydukaan-product-type-images';
        const typeImageCacheTtl = 30 * 60 * 1000;
        const typeImageSelections = readTypeImageSelections();
        const pageSize = 48;
        let selectedLocation = null;
        let serverCartCount = 0;
        let cartStateReady = false;
        let offset = 0;
        let loading = false;
        let hasMore = false;
        let loadedProducts = 0;
        let nextProductGroupId = 0;
        let selectedProductType = '';

        function setCartCount(count) {
            cartCount.textContent = String(Number(count) || 0);
        }

        function renderCartCount() {
            let count = serverCartCount;
            for (const [productId, quantity] of cartQuantities) {
                count += quantity - (serverCartQuantities.get(productId) || 0);
            }
            setCartCount(count);
        }

        function restoreLocationLabel() {
            try {
                const cached = JSON.parse(sessionStorage.getItem(locationCacheKey) || 'null');
                const location = cached && cached.location;
                if (
                    !cached
                    || !Number.isFinite(cached.expiresAt)
                    || cached.expiresAt <= Date.now()
                    || !location
                    || typeof location.label !== 'string'
                    || !Number.isFinite(Number(location.latitude))
                    || Number(location.latitude) < -90
                    || Number(location.latitude) > 90
                    || !Number.isFinite(Number(location.longitude))
                    || Number(location.longitude) < -180
                    || Number(location.longitude) > 180
                ) return;
                selectedLocation = {
                    latitude: Number(location.latitude),
                    longitude: Number(location.longitude),
                    label: location.label
                };
                locationValue.textContent = selectedLocation.label;
                locationButton.title = selectedLocation.label;
            } catch (error) {
                console.error('Could not read the cached shop location:', error);
            }
        }

        locationButton.addEventListener('click', () => {
            const returnTo = window.location.pathname + window.location.search;
            window.location.href = '/index.php?openLocation=1&returnTo=' + encodeURIComponent(returnTo);
        });

        function formatPrice(value) {
            return new Intl.NumberFormat('en-IN', {
                style: 'currency',
                currency: 'INR',
                maximumFractionDigits: 2
            }).format(Number(value));
        }

        function formatPriceRange(product) {
            const minimum = Number(product.min_price ?? product.price);
            const maximum = Number(product.max_price ?? product.price);
            const range = minimum === maximum
                ? formatPrice(minimum)
                : `${formatPrice(minimum)} – ${formatPrice(maximum)}`;
            return `${range}${product.unit ? ` / ${product.unit}` : ''}`;
        }

        function formatVariantPriceRange(variants) {
            const prices = variants.map(variant => Number(variant.price));
            const minimum = Math.min(...prices);
            const maximum = Math.max(...prices);
            return minimum === maximum
                ? formatPrice(minimum)
                : `${formatPrice(minimum)} – ${formatPrice(maximum)}`;
        }

        function getProductImageCandidates(value) {
            if (typeof value !== 'string' || value.trim() === '') return [];
            let url;
            try {
                url = new URL(value, window.location.href);
            } catch (error) {
                return [];
            }
            if (url.protocol !== 'https:' && url.origin !== window.location.origin) return [];
            if (!['drive.google.com', 'drive.usercontent.google.com'].includes(url.hostname.toLowerCase())) {
                return [url.href];
            }

            const pathMatch = url.pathname.match(/\/(?:file\/)?d\/([A-Za-z0-9_-]+)/);
            const fileId = pathMatch ? pathMatch[1] : url.searchParams.get('id');
            const resourceKey = url.searchParams.get('resourcekey') || '';
            if (!fileId || !/^[A-Za-z0-9_-]+$/.test(fileId) || (resourceKey && !/^[A-Za-z0-9_-]+$/.test(resourceKey))) {
                return [url.href];
            }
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

        function readTypeImageSelections() {
            try {
                const cached = JSON.parse(sessionStorage.getItem(typeImageCacheKey) || 'null');
                if (!cached || typeof cached !== 'object' || !cached.images || typeof cached.images !== 'object') {
                    return {};
                }
                const validSelections = {};
                for (const [key, selection] of Object.entries(cached.images)) {
                    if (
                        !selection
                        || typeof selection.url !== 'string'
                        || !Number.isFinite(selection.expiresAt)
                        || selection.expiresAt <= Date.now()
                    ) {
                        continue;
                    }
                    const safeImage = getProductImageCandidates(selection.url)[0];
                    if (safeImage) validSelections[key] = { url: safeImage, expiresAt: selection.expiresAt };
                }
                return validSelections;
            } catch (error) {
                console.error('Could not read cached product type images:', error);
                return {};
            }
        }

        function persistTypeImageSelections() {
            try {
                sessionStorage.setItem(typeImageCacheKey, JSON.stringify({ images: typeImageSelections }));
            } catch (error) {
                console.error('Could not cache product type images:', error);
            }
        }

        function selectTypeImage(productType, products) {
            const cacheId = categoryName.toLocaleLowerCase() + '::' + productType.toLocaleLowerCase();
            const cached = typeImageSelections[cacheId];
            if (cached && cached.expiresAt > Date.now()) return cached.url;

            const availableImages = [];
            for (const product of products) {
                if (!Array.isArray(product.images)) continue;
                for (const image of product.images) {
                    const imageUrl = getProductImageCandidates(image)[0];
                    if (imageUrl) availableImages.push(imageUrl);
                }
            }
            if (availableImages.length === 0) return '';

            const imageUrl = availableImages[Math.floor(Math.random() * availableImages.length)];
            typeImageSelections[cacheId] = {
                url: imageUrl,
                expiresAt: Date.now() + typeImageCacheTtl
            };
            persistTypeImageSelections();
            return imageUrl;
        }

        function renderTypeThumbnail(frame, imageUrl) {
            frame.replaceChildren();
            const imageCandidates = getProductImageCandidates(imageUrl);
            if (imageCandidates.length === 0) {
                const placeholder = document.createElement('span');
                placeholder.className = 'image-placeholder';
                placeholder.setAttribute('aria-hidden', 'true');
                placeholder.textContent = '▧';
                frame.appendChild(placeholder);
                return;
            }

            const image = document.createElement('img');
            let imageAttempt = 0;
            image.src = imageCandidates[imageAttempt++];
            image.alt = '';
            image.setAttribute('aria-hidden', 'true');
            image.loading = 'lazy';
            image.onerror = () => {
                if (imageAttempt < imageCandidates.length) {
                    image.src = imageCandidates[imageAttempt++];
                    return;
                }
                image.remove();
                const placeholder = document.createElement('span');
                placeholder.className = 'image-placeholder';
                placeholder.setAttribute('aria-hidden', 'true');
                placeholder.textContent = '▧';
                frame.appendChild(placeholder);
            };
            frame.appendChild(image);
        }

        function setActiveProductType(productType) {
            let selectedGroup = null;
            for (const [type, group] of productTypeGrids) {
                const isActive = type === productType;
                group.navigationButton.classList.toggle('active', isActive);
                group.navigationButton.setAttribute('aria-pressed', String(isActive));
                group.section.hidden = !isActive;
                if (isActive) selectedGroup = group;
            }
            if (selectedGroup) selectedProductType = productType;
            return selectedGroup;
        }

        function getProductTypeGrid(productType, products) {
            let group = productTypeGrids.get(productType);
            if (group) {
                const imageUrl = selectTypeImage(productType, products);
                if (imageUrl && imageUrl !== group.imageUrl) {
                    group.imageUrl = imageUrl;
                    renderTypeThumbnail(group.thumbnail, imageUrl);
                }
                return group;
            }

            const section = document.createElement('section');
            section.className = 'product-group';
            section.id = 'product-type-' + (++nextProductGroupId);
            const heading = document.createElement('h2');
            heading.textContent = productType;
            const grid = document.createElement('div');
            grid.className = 'product-grid';
            section.append(heading, grid);
            productGroups.appendChild(section);

            const navigationButton = document.createElement('button');
            navigationButton.type = 'button';
            navigationButton.className = 'type-link';
            navigationButton.setAttribute('aria-controls', section.id);
            navigationButton.setAttribute('aria-pressed', 'false');
            const thumbnail = document.createElement('span');
            thumbnail.className = 'type-thumbnail';
            thumbnail.setAttribute('aria-hidden', 'true');
            const label = document.createElement('span');
            label.className = 'type-label';
            label.textContent = productType;
            navigationButton.append(thumbnail, label);
            navigationButton.addEventListener('click', () => {
                setActiveProductType(productType);
            });
            productTypeNavigation.appendChild(navigationButton);

            group = { section, grid, navigationButton, thumbnail, imageUrl: '' };
            productTypeGrids.set(productType, group);
            typeSidebar.hidden = false;
            catalogLayout.classList.add('has-types');
            if (!selectedProductType) selectedProductType = productType;
            const imageUrl = selectTypeImage(productType, products);
            if (imageUrl) {
                group.imageUrl = imageUrl;
                renderTypeThumbnail(thumbnail, imageUrl);
            } else {
                renderTypeThumbnail(thumbnail, '');
            }
            return group;
        }

        function renderCartControl(product, control, status) {
            const productGroup = product;
            const variants = Array.isArray(product.variants) ? product.variants : [product];
            control.replaceChildren();
            if (variants.length > 1) {
                const selectedCount = variants.filter(variant =>
                    (cartQuantities.get(String(variant.id)) || 0) > 0
                ).length;
                const hasAvailableVariant = variants.some(variant => Number(variant.stock_quantity) > 0);
                const variantButton = document.createElement('button');
                variantButton.type = 'button';
                variantButton.className = 'add-button';
                variantButton.textContent = selectedCount > 0
                    ? `Edit variants (${selectedCount} selected)`
                    : 'Choose variants';
                variantButton.disabled = !hasAvailableVariant && selectedCount === 0;
                variantButton.addEventListener('click', () => openVariantDialog(productGroup));
                control.appendChild(variantButton);
                return;
            }
            product = variants[0];
            const productId = String(product.id);
            const quantity = cartQuantities.get(productId) || 0;

            if (quantity === 0) {
                const addButton = document.createElement('button');
                addButton.type = 'button';
                addButton.className = 'add-button';
                addButton.textContent = Number(product.stock_quantity) > 0 ? 'ADD' : 'Out of stock';
                addButton.disabled = Number(product.stock_quantity) <= 0;
                addButton.addEventListener('click', () => openVariantDialog(productGroup));
                control.appendChild(addButton);
                return;
            }

            const stepper = document.createElement('div');
            stepper.className = 'quantity-control';
            const decreaseButton = document.createElement('button');
            decreaseButton.type = 'button';
            decreaseButton.className = 'quantity-button';
            decreaseButton.textContent = '−';
            decreaseButton.setAttribute('aria-label', `Decrease ${product.name} quantity`);
            decreaseButton.addEventListener('click', () => changeProductQuantity(product, quantity - 1));

            const value = document.createElement('span');
            value.className = 'quantity-value';
            value.textContent = String(quantity);
            value.setAttribute('aria-live', 'polite');

            const increaseButton = document.createElement('button');
            increaseButton.type = 'button';
            increaseButton.className = 'quantity-button';
            increaseButton.textContent = '+';
            increaseButton.setAttribute('aria-label', `Increase ${product.name} quantity`);
            increaseButton.disabled = quantity >= Number(product.stock_quantity);
            increaseButton.addEventListener('click', () => changeProductQuantity(product, quantity + 1));

            stepper.append(decreaseButton, value, increaseButton);
            control.appendChild(stepper);
        }

        function createProductCard(productGroup) {
            const variants = Array.isArray(productGroup.variants) ? productGroup.variants : [productGroup];
            const product = variants[0];
            const card = document.createElement('article');
            card.className = 'product-card';
            card.dataset.catalogProductId = String(product.catalog_product_id);

            const imageFrame = document.createElement('div');
            imageFrame.className = 'product-image';
            const imageLink = document.createElement('a');
            imageLink.className = 'product-details-link';
            const returnTo = window.location.pathname + window.location.search;
            imageLink.href = '/product_details.php?product_id='
                + encodeURIComponent(String(product.id))
                + '&return_to=' + encodeURIComponent(returnTo);
            imageLink.setAttribute('aria-label', `View details for ${product.name}`);
            const imageUrl = Array.isArray(product.images)
                ? product.images.map(getProductImageCandidates).find(candidates => candidates.length) || []
                : [];
            if (imageUrl.length) {
                const image = document.createElement('img');
                let imageAttempt = 0;
                image.src = imageUrl[imageAttempt++];
                image.alt = product.name;
                image.loading = 'lazy';
                image.onerror = () => {
                    if (imageAttempt < imageUrl.length) {
                        image.src = imageUrl[imageAttempt++];
                        return;
                    }
                    image.remove();
                    const fallback = document.createElement('span');
                    fallback.className = 'image-placeholder';
                    fallback.setAttribute('aria-hidden', 'true');
                    fallback.textContent = '▧';
                    imageFrame.appendChild(fallback);
                };
                imageLink.appendChild(image);
            } else {
                const fallback = document.createElement('span');
                fallback.className = 'image-placeholder';
                fallback.setAttribute('aria-hidden', 'true');
                fallback.textContent = '▧';
                imageLink.appendChild(fallback);
            }
            imageFrame.appendChild(imageLink);

            const info = document.createElement('div');
            info.className = 'product-info';
            const name = document.createElement('h3');
            name.className = 'product-name';
            name.textContent = product.name;

            const unit = document.createElement('p');
            unit.className = 'product-unit';
            unit.textContent = variants.length > 1
                ? `${variants.length} variants available`
                : product.unit || 'per item';

            const priceRow = document.createElement('div');
            priceRow.className = 'price-row';
            const price = document.createElement('span');
            price.className = 'product-price';
            price.textContent = variants.length > 1
                ? formatVariantPriceRange(variants)
                : formatPriceRange(product);
            priceRow.appendChild(price);

            const packagingNote = document.createElement('p');
            packagingNote.className = 'product-price-note';
            const packagingOffers = variants.filter(variant =>
                variant.packaging_charge_enabled && Number(variant.packaging_charge) > 0
            );
            if (packagingOffers.length === 1 && variants.length === 1) {
                packagingNote.textContent = 'Packaging: '
                    + formatPrice(packagingOffers[0].packaging_charge)
                    + ' per unit, added separately at checkout';
            } else if (packagingOffers.length > 0) {
                packagingNote.textContent = 'Packaging charges may apply to the selected variant; shown separately at checkout';
            }

            let priceNote = null;
            if (Number(product.offer_count) > 1) {
                priceNote = document.createElement('p');
                priceNote.className = 'product-price-note';
                const priceHelpLink = document.createElement('button');
                priceHelpLink.type = 'button';
                priceHelpLink.className = 'product-price-help-link';
                priceHelpLink.textContent = 'Best price chosen';
                priceHelpLink.addEventListener('click', () => priceInfoDialog.showModal());
                priceNote.appendChild(priceHelpLink);
            }

            const control = document.createElement('div');
            control.className = 'cart-control';
            const status = document.createElement('p');
            status.className = 'cart-status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            variants.forEach(variant => {
                productControls.set(String(variant.id), {
                    product: variant,
                    productGroup,
                    control,
                    status
                });
            });
            renderCartControl(productGroup, control, status);

            info.append(name, unit, priceRow);
            if (packagingNote.textContent) info.appendChild(packagingNote);
            if (priceNote) info.appendChild(priceNote);
            info.append(control, status);
            card.append(imageFrame, info);
            return card;
        }

        function openVariantDialog(productGroup) {
            const variants = Array.isArray(productGroup.variants) ? productGroup.variants : [productGroup];
            if (variants.length === 1) {
                changeProductQuantity(variants[0], 1);
                return;
            }
            variantDialogProductName.textContent = variants[0].name
                + ': Add each variant, then use + or − to manage quantities. Your cart updates as you make changes.';
            variantOptions.replaceChildren();
            variants.forEach((variant, index) => {
                const row = document.createElement('div');
                row.className = 'variant-option';
                const stockQuantity = Number(variant.stock_quantity);
                const isAvailable = Number.isFinite(stockQuantity) && stockQuantity > 0;
                const details = document.createElement('div');
                details.className = 'variant-option-details';
                const name = document.createElement('span');
                name.className = 'variant-option-name';
                name.textContent = variant.variant_name
                    || variant.product_type
                    || variant.unit
                    || 'Variant ' + (index + 1);
                if (!isAvailable) name.textContent += ' (Out of stock)';
                const price = document.createElement('span');
                price.className = 'variant-option-price';
                price.textContent = formatPrice(variant.price)
                    + (variant.packaging_charge_enabled && Number(variant.packaging_charge) > 0
                        ? ' + ' + formatPrice(variant.packaging_charge) + ' packaging/unit'
                        : '');
                details.append(name, price);
                const quantityControl = document.createElement('div');
                quantityControl.className = 'variant-quantity-control';
                const renderQuantityControl = () => {
                    const currentQuantity = cartQuantities.get(String(variant.id)) || 0;
                    quantityControl.replaceChildren();
                    if (currentQuantity === 0) {
                        const addButton = document.createElement('button');
                        addButton.type = 'button';
                        addButton.textContent = 'Add';
                        addButton.disabled = !isAvailable;
                        addButton.setAttribute('aria-label', `Add ${name.textContent} to cart`);
                        addButton.addEventListener('click', async () => {
                            const update = changeProductQuantity(variant, 1);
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
                        const update = changeProductQuantity(variant, currentQuantity - 1);
                        renderQuantityControl();
                        await update;
                        renderQuantityControl();
                    });
                    const quantity = document.createElement('span');
                    quantity.className = 'variant-quantity-value';
                    quantity.textContent = String(currentQuantity);
                    quantity.setAttribute('aria-live', 'polite');
                    const increaseButton = document.createElement('button');
                    increaseButton.type = 'button';
                    increaseButton.textContent = '+';
                    increaseButton.disabled = !isAvailable || currentQuantity >= stockQuantity;
                    increaseButton.setAttribute('aria-label', `Increase ${name.textContent} quantity`);
                    increaseButton.addEventListener('click', async () => {
                        const update = changeProductQuantity(variant, currentQuantity + 1);
                        renderQuantityControl();
                        await update;
                        renderQuantityControl();
                    });
                    quantityControl.append(decreaseButton, quantity, increaseButton);
                };
                renderQuantityControl();
                row.append(details, quantityControl);
                variantOptions.appendChild(row);
            });
            variantDialog.showModal();
        }

        variantDialogCancel.addEventListener('click', () => {
            variantDialog.close();
        });

        function appendProducts(products) {
            const productsByTypeAndCatalog = new Map();
            for (const product of products) {
                const productType = String(product.product_type || '').trim() || 'Other products';
                const catalogId = String(product.catalog_product_id);
                const groupKey = `${productType.toLocaleLowerCase()}::${catalogId}`;
                if (!productsByTypeAndCatalog.has(groupKey)) {
                    productsByTypeAndCatalog.set(groupKey, []);
                }
                productsByTypeAndCatalog.get(groupKey).push(product);
            }
            for (const variants of productsByTypeAndCatalog.values()) {
                const productType = String(variants[0].product_type || '').trim() || 'Other products';
                const group = getProductTypeGrid(productType, variants);
                group.grid.appendChild(createProductCard({ variants }));
            }
            if (selectedProductType) setActiveProductType(selectedProductType);
        }

        async function loadSelectedLocation() {
            if (selectedLocation) return selectedLocation;

            const response = await fetch('/dukaan/api/customer-address.php', {
                headers: { 'Accept': 'application/json' }
            });
            if (response.status === 401) return null;

            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Could not load your delivery address.');
            }
            if (!result.location) return null;

            const latitude = Number(result.location.latitude);
            const longitude = Number(result.location.longitude);
            if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
                || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
                throw new Error('Your saved delivery address does not have valid map coordinates.');
            }

            selectedLocation = {
                latitude,
                longitude,
                label: String(result.location.label || result.address_label || 'Saved delivery address')
            };
            locationValue.textContent = selectedLocation.label;
            locationButton.title = selectedLocation.label;
            return selectedLocation;
        }

        async function loadProducts() {
            if (loading || !categoryName || categoryName.length > 80) return;
            loading = true;
            loadMoreButton.disabled = true;
            loadMoreButton.textContent = 'Loading...';
            if (loadedProducts === 0) {
                productsState.hidden = false;
                productsState.querySelector('p').textContent = 'Loading products...';
            }

            try {
                const location = await loadSelectedLocation();
                if (!location) {
                    productsState.querySelector('p').textContent =
                        'Choose your delivery location from the header to see nearby products.';
                    hasMore = false;
                    loadMoreButton.hidden = true;
                    return;
                }

                const response = await fetch(catalogEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        category: categoryName,
                        latitude: location.latitude,
                        longitude: location.longitude,
                        limit: pageSize,
                        offset
                    })
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Could not load products for this category.');
                }
                if (!Array.isArray(result.products) || typeof result.has_more !== 'boolean') {
                    throw new Error('The product response is invalid.');
                }
                if (result.products.length === 0 && loadedProducts === 0) {
                    productsState.querySelector('p').textContent =
                        'No in-stock products are available within your delivery area for this category.';
                    hasMore = false;
                    loadMoreButton.hidden = true;
                    return;
                }
                appendProducts(result.products);
                loadedProducts += result.products.length;
                offset += result.products.length;
                hasMore = result.has_more;
                productsState.hidden = true;
                loadMoreButton.hidden = !hasMore;
            } catch (error) {
                if (loadedProducts === 0) {
                    productsState.hidden = false;
                    productsState.querySelector('p').textContent = error.message || 'Products are temporarily unavailable.';
                } else {
                    productsState.hidden = false;
                    productsState.querySelector('p').textContent = error.message || 'Could not load more products.';
                }
                loadMoreButton.hidden = false;
            } finally {
                loading = false;
                loadMoreButton.disabled = false;
                loadMoreButton.textContent = hasMore || loadedProducts > 0 ? 'Load more products' : 'Try again';
            }
        }

        async function changeProductQuantity(product, targetQuantity) {
            const productId = String(product.id);
            const currentQuantity = cartQuantities.get(productId) || 0;
            const entry = productControls.get(productId);
            if (!entry) return;
            entry.product = product;

            const stockQuantity = Number(product.stock_quantity);
            const nextQuantity = Math.max(0, Math.min(
                Number.isFinite(stockQuantity) ? stockQuantity : 0,
                Math.trunc(Number(targetQuantity) || 0)
            ));
            if (nextQuantity === currentQuantity) return;

            touchedProducts.add(productId);
            if (nextQuantity === 0) {
                cartQuantities.delete(productId);
            } else {
                cartQuantities.set(productId, nextQuantity);
            }
            renderCartCount();
            entry.status.textContent = '';
            renderCartControl(entry.productGroup, entry.control, entry.status);
            if (cartStateReady) return synchronizeCartQuantity(product, entry);
        }

        async function synchronizeCartQuantity(product, entry) {
            const productId = String(product.id);
            if (busyProducts.has(productId)) return;

            busyProducts.add(productId);
            let redirectingForLogin = false;
            try {
                while (true) {
                    const serverQuantity = serverCartQuantities.get(productId) || 0;
                    const targetQuantity = cartQuantities.get(productId) || 0;
                    if (targetQuantity === serverQuantity) break;

                    const action = targetQuantity === 0
                        ? 'remove_from_cart'
                        : serverQuantity === 0 ? 'add_to_cart' : 'update_cart';
                    const body = {
                        product_id: product.id,
                        ...(action === 'remove_from_cart' ? {} : { quantity: targetQuantity })
                    };
                    const response = await fetch(catalogEndpoint + '?action=' + action, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify(body)
                    });
                    const result = await response.json();
                    if (response.status === 401) {
                        const latestTarget = cartQuantities.get(productId) || 0;
                        if (latestTarget > 0 || serverQuantity > 0) {
                            const pendingAction = latestTarget === 0
                                ? 'remove_from_cart'
                                : serverQuantity === 0 ? 'add_to_cart' : 'update_cart';
                            if (!window.CustomerPendingCart.begin(
                                pendingAction,
                                product.id,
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
                    serverCartCount += savedQuantity - serverQuantity;
                    if (savedQuantity === 0) {
                        serverCartQuantities.delete(productId);
                    } else {
                        serverCartQuantities.set(productId, savedQuantity);
                    }
                    renderCartCount();
                }
            } catch (error) {
                console.error('Could not update product quantity:', error);
                const serverQuantity = serverCartQuantities.get(productId) || 0;
                if (serverQuantity === 0) {
                    cartQuantities.delete(productId);
                } else {
                    cartQuantities.set(productId, serverQuantity);
                }
                renderCartCount();
                entry.status.textContent = error.message || 'Could not update your cart.';
            } finally {
                busyProducts.delete(productId);
                renderCartControl(entry.productGroup, entry.control, entry.status);
                if (!redirectingForLogin
                    && (cartQuantities.get(productId) || 0) !== (serverCartQuantities.get(productId) || 0)) {
                    synchronizeCartQuantity(product, entry);
                }
            }
        }

        async function initializeAccount() {
            try {
                const authResponse = await fetch(catalogEndpoint + '?action=check_auth', {
                    headers: { 'Accept': 'application/json' }
                });
                const authResult = await authResponse.json();
                if (!authResponse.ok || !authResult.success) {
                    throw new Error(authResult.message || 'Could not check your account status.');
                }
                if (!authResult.authenticated) return;

                accountLink.href = '/cust/dashboard.php';
                accountLabel.textContent = 'My account';
                accountLink.setAttribute('aria-label', 'Open your account');
                cartLink.hidden = false;
                const cartResponse = await fetch(catalogEndpoint + '?action=cart_count', {
                    headers: { 'Accept': 'application/json' }
                });
                const cartResult = await cartResponse.json();
                if (!cartResponse.ok || !cartResult.success) {
                    throw new Error(cartResult.message || 'Could not load your cart.');
                }
                const preInitializationQuantities = new Map();
                for (const productId of touchedProducts) {
                    preInitializationQuantities.set(productId, cartQuantities.get(productId) || 0);
                }
                cartQuantities.clear();
                serverCartQuantities.clear();
                if (Array.isArray(cartResult.items)) {
                    for (const item of cartResult.items) {
                        const quantity = Number(item.quantity);
                        if (Number.isInteger(quantity) && quantity > 0) {
                            const productId = String(item.product_id);
                            cartQuantities.set(productId, quantity);
                            serverCartQuantities.set(productId, quantity);
                        }
                    }
                }
                serverCartCount = Number(cartResult.count) || 0;
                for (const [productId, optimisticDelta] of preInitializationQuantities) {
                    const quantity = Math.max(
                        0,
                        (serverCartQuantities.get(productId) || 0) + optimisticDelta
                    );
                    if (quantity === 0) {
                        cartQuantities.delete(productId);
                    } else {
                        cartQuantities.set(productId, quantity);
                    }
                }
                renderCartCount();
                for (const entry of productControls.values()) {
                    renderCartControl(entry.productGroup, entry.control, entry.status);
                }
                await window.CustomerPendingCart.resume();
            } catch (error) {
                console.error('Could not initialize account and cart controls:', error);
            } finally {
                cartStateReady = true;
                renderCartCount();
                for (const productId of touchedProducts) {
                    const entry = productControls.get(productId);
                    if (entry && (cartQuantities.get(productId) || 0)
                        !== (serverCartQuantities.get(productId) || 0)) {
                        synchronizeCartQuantity(entry.product, entry);
                    }
                }
            }
        }

        loadMoreButton.addEventListener('click', loadProducts);
        restoreLocationLabel();
        if (categoryName && categoryName.length <= 80) {
            loadProducts();
        } else {
            loadMoreButton.hidden = true;
        }
        initializeAccount();
    </script>
</body>
</html>
