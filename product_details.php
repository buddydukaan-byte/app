<?php
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/GoogleDriveFileLink.php';
require_once __DIR__ . '/src/ShopAvailability.php';
require_once __DIR__ . '/src/ShopThemeSettings.php';

function productDetailsEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$productId = filter_var($_GET['product_id'] ?? null, FILTER_VALIDATE_INT);
if ($productId === false || $productId < 1) {
    http_response_code(404);
    exit('Product not found.');
}

$auth = new Auth();
$pdo = $auth->getDbConnection();
ShopThemeSettings::ensureSchema($pdo);
$productStatement = $pdo->prepare(
    'SELECT p.id, p.name, p.category, p.product_type,
            p.variant_attributes, p.description, p.price,
            p.packaging_charge_enabled, p.packaging_charge, p.compare_at_price,
            p.stock_quantity, p.unit, p.images,
            s.name AS shop_name, s.slug AS shop_slug, s.city AS shop_city,
            s.store_theme, s.is_active, s.is_online,
            ' . ShopAvailability::presenceSql('s') . ' AS inbox_present
     FROM products AS p
     JOIN shops AS s ON s.id = p.shop_id
     WHERE p.id = ? AND p.is_active = TRUE'
);
$productStatement->execute([(int)$productId]);
$product = $productStatement->fetch(PDO::FETCH_ASSOC);
if (!$product) {
    http_response_code(404);
    exit('Product not found.');
}

$storeAvailable = ShopAvailability::isAvailable($product);
$stockQuantity = max(0, (int)$product['stock_quantity']);
$canPurchase = $storeAvailable && $stockQuantity > 0;
$productTheme = ShopThemeSettings::getOrDefault(
    isset($product['store_theme']) ? (string)$product['store_theme'] : null
);
$packagingEnabled = ShopAvailability::isDatabaseTrue($product['packaging_charge_enabled'] ?? false)
    && (float)$product['packaging_charge'] > 0;

$productImages = [];
try {
    $storedImages = json_decode((string)($product['images'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    error_log('Product detail images could not be decoded: ' . $exception->getMessage());
    $storedImages = [];
}
if (is_array($storedImages)) {
    foreach ($storedImages as $storedImage) {
        if (!is_string($storedImage) || trim($storedImage) === '') {
            continue;
        }
        try {
            $driveImage = GoogleDriveFileLink::parse($storedImage, 'product_image');
            $productImages[] = GoogleDriveFileLink::imageProxyUrl(
                $driveImage['file_id'],
                $driveImage['resource_key'],
                'w1000'
            );
        } catch (InvalidArgumentException $exception) {
            error_log('A product detail image link is invalid: ' . $exception->getMessage());
        }
    }
}
$productImages = array_values(array_unique($productImages));

$variantAttributes = [];
try {
    $decodedAttributes = json_decode(
        (string)($product['variant_attributes'] ?? '{}'),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    if (is_array($decodedAttributes)) {
        $variantAttributes = $decodedAttributes;
    }
} catch (JsonException $exception) {
    error_log('Product detail variant attributes could not be decoded: ' . $exception->getMessage());
}
$variantAttributes = array_filter(
    $variantAttributes,
    static fn($value): bool => is_scalar($value) && trim((string)$value) !== ''
);
$description = trim((string)($product['description'] ?? ''));
$productPrice = (float)$product['price'];
$compareAtPrice = $product['compare_at_price'] === null
    ? null
    : (float)$product['compare_at_price'];
$packagingCharge = $packagingEnabled ? (float)$product['packaging_charge'] : 0.0;
$storeUrl = '/dukaan/store.php?slug=' . rawurlencode((string)$product['shop_slug']);
$backUrl = $storeUrl;
$returnToInput = $_GET['return_to'] ?? null;
if (is_string($returnToInput) && strlen($returnToInput) <= 2048) {
    $returnToParts = parse_url($returnToInput);
    if (is_array($returnToParts)
        && !isset($returnToParts['scheme'])
        && !isset($returnToParts['host'])
        && !isset($returnToParts['user'])
        && !isset($returnToParts['pass'])) {
        $returnToQuery = [];
        parse_str((string)($returnToParts['query'] ?? ''), $returnToQuery);
        if (($returnToParts['path'] ?? '') === '/category.php'
            && is_string($returnToQuery['category'] ?? null)
            && trim($returnToQuery['category']) !== ''
            && strlen($returnToQuery['category']) <= 80) {
            $backUrl = '/category.php?category=' . rawurlencode($returnToQuery['category']);
        } elseif (($returnToParts['path'] ?? '') === '/dukaan/store.php'
            && is_string($returnToQuery['slug'] ?? null)
            && $returnToQuery['slug'] === (string)$product['shop_slug']
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9-]{0,254}\z/D', $returnToQuery['slug']) === 1) {
            $backUrl = '/dukaan/store.php?slug=' . rawurlencode($returnToQuery['slug']);
        }
    }
}
$categoryUrl = '/category.php?category=' . rawurlencode((string)$product['category']);
$storeStatusMessage = $storeAvailable
    ? 'Store is accepting orders.'
    : 'This store is temporarily not accepting orders.';
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= productDetailsEscape($productTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#187a45">
    <meta name="description" content="<?= productDetailsEscape($product['name']) ?> details and availability at <?= productDetailsEscape($product['shop_name']) ?>.">
    <title><?= productDetailsEscape($product['name']) ?> | BuddyDukaan</title>
    <style>
        :root { --primary: #187a45; --primary-hover: #116238; --primary-light: #e9f5ed; --ink: #17211b; --muted: #68756c; --line: #e4ebe5; --canvas: #f5f8f5; font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: var(--canvas); }
        [data-theme="ocean"] { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; }
        [data-theme="sunset"] { --primary: #ea580c; --primary-hover: #c2410c; --primary-light: #ffedd5; }
        [data-theme="forest"] { --primary: #16a34a; --primary-hover: #15803d; --primary-light: #dcfce7; }
        [data-theme="violet"] { --primary: #7c3aed; --primary-hover: #6d28d9; --primary-light: #f5f3ff; }
        [data-theme="rose"] { --primary: #e11d48; --primary-hover: #be123c; --primary-light: #fff1f2; }
        [data-theme="amber"] { --primary: #d97706; --primary-hover: #b45309; --primary-light: #fffbeb; }
        [data-theme="cyan"] { --primary: #0891b2; --primary-hover: #0e7490; --primary-light: #ecfeff; }
        [data-theme="indigo"] { --primary: #4f46e5; --primary-hover: #4338ca; --primary-light: #eef2ff; }
        * { box-sizing: border-box; }
        body { min-width: 320px; min-height: 100vh; margin: 0; }
        a { color: inherit; }
        button { font: inherit; -webkit-tap-highlight-color: transparent; }
        .site-header { position: sticky; top: 0; z-index: 4; border-bottom: 1px solid var(--line); background: rgba(255,255,255,.96); backdrop-filter: blur(12px); }
        .header-inner { max-width: 1160px; min-height: 70px; margin: auto; padding: 10px 24px; display: flex; align-items: center; gap: 14px; }
        .back-link { width: 42px; height: 42px; flex: 0 0 42px; display: grid; place-items: center; border: 1px solid var(--line); border-radius: 12px; color: var(--primary); background: #fff; text-decoration: none; }
        .back-link:hover { border-color: var(--primary); background: var(--primary-light); }
        .back-link svg { width: 20px; height: 20px; }
        .brand { display: flex; align-items: center; gap: 9px; color: var(--primary-hover); font-size: 1.05rem; font-weight: 850; text-decoration: none; }
        .brand-mark { width: 34px; height: 34px; display: grid; place-items: center; border-radius: 11px; background: var(--primary); color: #fff; font-size: .85rem; }
        .header-actions { display: flex; align-items: center; gap: 8px; margin-left: auto; }
        .account-link, .cart-link { min-height: 42px; display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 0 11px; border-radius: 11px; color: var(--primary-hover); font-size: .85rem; font-weight: 750; text-decoration: none; }
        .account-link:hover { background: var(--primary-light); }
        .cart-link { position: relative; width: 44px; height: 44px; padding: 0; border-radius: 12px; color: var(--primary-hover); background: var(--primary-light); transition: background .15s ease, color .15s ease; }
        .cart-link:hover { background: var(--primary); color: #fff; }
        .cart-link svg { width: 22px; height: 22px; }
        .cart-count { position: absolute; top: -4px; right: -4px; min-width: 20px; height: 18px; padding: 0 5px; display: flex; align-items: center; justify-content: center; border-radius: 9px; background: #e98135; color: #fff; font-size: .7rem; font-weight: 700; }
        main { max-width: 1120px; margin: 0 auto; padding: 27px 24px 60px; }
        .breadcrumb { margin: 0 0 17px; color: var(--muted); font-size: .83rem; }
        .breadcrumb a { color: var(--primary-hover); font-weight: 700; text-decoration: none; }
        .breadcrumb a:hover { text-decoration: underline; }
        .product-title { margin: 0 0 17px; }
        .product-layout { display: grid; grid-template-columns: minmax(0, 1.08fr) minmax(340px, .92fr); align-items: start; gap: 30px; }
        .gallery, .details-card { border: 1px solid var(--line); border-radius: 20px; background: #fff; box-shadow: 0 7px 25px rgba(22, 50, 31, .055); }
        .gallery { padding: 16px; }
        .main-image-frame { position: relative; min-height: 390px; display: grid; place-items: center; overflow: hidden; border-radius: 15px; background: #f7faf7; }
        .main-image { width: 100%; height: 390px; object-fit: contain; }
        .image-fallback { width: 100%; height: 390px; place-items: center; color: #8ca392; font-size: 4rem; }
        .image-fallback:not([hidden]) { display: grid; }
        .gallery-thumbnails { display: flex; gap: 9px; margin-top: 12px; overflow-x: auto; }
        .gallery-thumbnail { width: 64px; height: 64px; flex: 0 0 64px; padding: 3px; border: 1px solid var(--line); border-radius: 11px; background: #fff; cursor: pointer; }
        .gallery-thumbnail[aria-current="true"] { border: 2px solid var(--primary); }
        .gallery-thumbnail img { width: 100%; height: 100%; border-radius: 7px; object-fit: contain; }
        .details-card { padding: 25px; }
        .category-label { margin: 0 0 9px; color: var(--primary); font-size: .75rem; font-weight: 850; letter-spacing: .1em; text-transform: uppercase; }
        h1 { font-size: clamp(1.65rem, 3vw, 2.2rem); letter-spacing: -.035em; line-height: 1.15; overflow-wrap: anywhere; }
        .product-type { margin: 0 0 20px; color: var(--muted); font-size: .92rem; }
        .price-row { display: flex; flex-wrap: wrap; align-items: baseline; gap: 9px; margin-bottom: 7px; }
        .price { color: var(--ink); font-size: 1.75rem; font-weight: 850; font-variant-numeric: tabular-nums; }
        .compare-price { color: #879189; font-size: 1rem; text-decoration: line-through; }
        .unit-note, .packaging-note { color: var(--muted); font-size: .83rem; }
        .packaging-note { margin: 5px 0 0; }
        .availability { display: inline-flex; align-items: center; gap: 7px; margin: 17px 0 15px; padding: 7px 10px; border-radius: 999px; background: #e9f5ed; color: #17613a; font-size: .78rem; font-weight: 750; }
        .availability::before { width: 8px; height: 8px; border-radius: 50%; background: currentColor; content: ""; }
        .availability-out, .availability-unavailable { background: #fff0ef; color: #a42b24; }
        .cart-panel { padding: 14px; border: 1px solid var(--line); border-radius: 14px; background: #fbfcfb; }
        .cart-label { display: block; margin-bottom: 9px; color: #425047; font-size: .8rem; font-weight: 800; }
        .cart-control { min-height: 48px; }
        .add-to-cart, .quantity-button { min-height: 46px; border: 0; border-radius: 11px; font-weight: 800; cursor: pointer; }
        .add-to-cart { width: 100%; padding: 10px 16px; background: var(--primary); color: #fff; }
        .add-to-cart:hover:not(:disabled) { background: var(--primary-hover); }
        .add-to-cart:disabled { background: #dce5de; color: #68756c; cursor: not-allowed; }
        .quantity-control { display: grid; grid-template-columns: 48px minmax(55px, 1fr) 48px; align-items: center; gap: 10px; }
        .quantity-button { border: 1px solid var(--primary); background: #fff; color: var(--primary); font-size: 1.3rem; }
        .quantity-button:hover:not(:disabled) { background: var(--primary-light); }
        .quantity-button:disabled { opacity: .45; cursor: not-allowed; }
        .quantity-value { font-size: 1.15rem; font-weight: 850; text-align: center; font-variant-numeric: tabular-nums; }
        .cart-feedback { min-height: 18px; margin: 8px 0 0; color: var(--muted); font-size: .78rem; line-height: 1.4; }
        .cart-feedback.is-error { color: #a42b24; }
        .attributes { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 9px; margin: 17px 0 0; }
        .attribute { min-width: 0; padding: 10px 11px; border: 1px solid #edf1ed; border-radius: 11px; background: #fff; }
        .attribute dt { margin-bottom: 4px; color: var(--muted); font-size: .7rem; font-weight: 700; }
        .attribute dd { margin: 0; color: var(--ink); font-size: .84rem; font-weight: 750; overflow-wrap: anywhere; }
        .store-card { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 17px; padding: 13px 14px; border: 1px solid var(--line); border-radius: 13px; background: #fff; }
        .store-copy { min-width: 0; }
        .store-label { display: block; margin-bottom: 3px; color: var(--muted); font-size: .7rem; }
        .store-name { color: var(--ink); font-size: .9rem; font-weight: 800; text-decoration: none; overflow-wrap: anywhere; }
        .store-location { margin: 3px 0 0; color: var(--muted); font-size: .76rem; }
        .store-status { flex: 0 0 auto; max-width: 145px; color: <?= $storeAvailable ? '#17613a' : '#9f2822' ?>; font-size: .72rem; font-weight: 700; text-align: right; }
        .description-section { margin-top: 24px; padding-top: 20px; border-top: 1px solid var(--line); }
        .description-section h2 { margin: 0 0 9px; font-size: 1.02rem; }
        .description-text { margin: 0; color: #4b5a50; font-size: .9rem; line-height: 1.7; white-space: pre-wrap; overflow-wrap: anywhere; }
        .page-footer { max-width: 1120px; margin: 0 auto; padding: 0 24px 28px; color: var(--muted); font-size: .78rem; text-align: center; }
        [hidden] { display: none !important; }
        button:focus-visible, a:focus-visible { outline: 3px solid color-mix(in srgb, var(--primary) 38%, transparent); outline-offset: 2px; }
        @media (max-width: 800px) {
            .header-inner { padding-right: 17px; padding-left: 17px; }
            main { padding: 22px 17px 45px; }
            .product-layout { grid-template-columns: minmax(0, 1fr); gap: 17px; }
            .gallery { padding: 12px; }
            .main-image-frame, .main-image, .image-fallback { min-height: 320px; height: 320px; }
            .details-card { padding: 21px; }
        }
        @media (max-width: 520px) {
            .header-inner { min-height: 62px; padding: 8px 12px; gap: 8px; }
            .back-link { width: 38px; height: 38px; flex-basis: 38px; border-radius: 11px; }
            .brand { gap: 7px; font-size: .94rem; }
            .brand-mark { width: 31px; height: 31px; flex-basis: 31px; border-radius: 9px; }
            .account-link { display: none; }
            main { padding: 17px 12px 34px; }
            .breadcrumb { margin-bottom: 12px; font-size: .77rem; }
            .product-layout { gap: 12px; }
            .gallery { padding: 9px; border-radius: 16px; }
            .main-image-frame, .main-image, .image-fallback { min-height: 250px; height: 250px; }
            .gallery-thumbnail { width: 54px; height: 54px; flex-basis: 54px; }
            .details-card { padding: 17px; border-radius: 16px; }
            h1 { font-size: 1.65rem; }
            .product-type { margin-bottom: 15px; }
            .price { font-size: 1.55rem; }
            .attributes { gap: 7px; }
            .attribute { padding: 9px; }
            .store-card { align-items: flex-start; flex-direction: column; }
            .store-status { max-width: none; text-align: left; }
            .page-footer { padding-right: 14px; padding-left: 14px; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; animation-duration: .01ms !important; }
        }
    </style>
</head>
<body>
<header class="site-header">
    <div class="header-inner">
        <a class="back-link" href="<?= productDetailsEscape($backUrl) ?>" aria-label="Go back to the previous product list">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg>
        </a>
        <a class="brand" href="/">
            <span class="brand-mark" aria-hidden="true">BD</span>
            <span>BuddyDukaan</span>
        </a>
        <nav class="header-actions" aria-label="Customer navigation">
            <a class="account-link" href="/cust/dashboard.php">My account</a>
            <a class="cart-link" href="/cust/cart.php" aria-label="Shopping cart">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                <span class="cart-count" id="cart-count" hidden>0</span>
            </a>
        </nav>
    </div>
</header>
<main>
    <p class="breadcrumb"><a href="<?= productDetailsEscape($categoryUrl) ?>"><?= productDetailsEscape($product['category']) ?></a> / Product details</p>
    <h1 class="product-title"><?= productDetailsEscape($product['name']) ?></h1>
    <div class="product-layout">
        <section class="gallery" aria-label="Product images">
            <div class="main-image-frame">
                <?php if ($productImages !== []): ?>
                    <img class="main-image" id="main-product-image" src="<?= productDetailsEscape($productImages[0]) ?>"
                         alt="<?= productDetailsEscape($product['name']) ?>" fetchpriority="high"
                         onerror="this.hidden=true;document.getElementById('product-image-fallback').hidden=false">
                    <div class="image-fallback" id="product-image-fallback" hidden aria-hidden="true">▧</div>
                <?php else: ?>
                    <div class="image-fallback" id="product-image-fallback" aria-hidden="true">▧</div>
                <?php endif; ?>
            </div>
            <?php if (count($productImages) > 1): ?>
                <div class="gallery-thumbnails" role="group" aria-label="Choose a product image">
                    <?php foreach ($productImages as $imageIndex => $imageUrl): ?>
                        <button class="gallery-thumbnail" type="button" data-image-index="<?= $imageIndex ?>"
                                aria-label="Show product image <?= $imageIndex + 1 ?>"
                                aria-current="<?= $imageIndex === 0 ? 'true' : 'false' ?>">
                            <img src="<?= productDetailsEscape($imageUrl) ?>" alt="" loading="lazy"
                                 onerror="this.closest('button').hidden=true">
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <article class="details-card">
            <p class="category-label"><a href="<?= productDetailsEscape($categoryUrl) ?>"><?= productDetailsEscape($product['category']) ?></a></p>
            <p class="product-type"><?= productDetailsEscape($product['product_type'] ?: 'Product') ?></p>
            <div class="price-row">
                <span class="price">₹<?= number_format($productPrice, 2) ?></span>
                <?php if ($compareAtPrice !== null && $compareAtPrice > $productPrice): ?>
                    <span class="compare-price">₹<?= number_format($compareAtPrice, 2) ?></span>
                <?php endif; ?>
            </div>
            <span class="unit-note">Price per <?= productDetailsEscape($product['unit'] ?: 'item') ?></span>
            <?php if ($packagingEnabled): ?>
                <p class="packaging-note">Packaging charge: ₹<?= number_format($packagingCharge, 2) ?> per unit, added at checkout.</p>
            <?php endif; ?>
            <div class="availability<?= !$storeAvailable ? ' availability-unavailable' : ($stockQuantity < 1 ? ' availability-out' : '') ?>" id="availability-status">
                <?= !$storeAvailable ? 'Store unavailable' : ($stockQuantity > 0 ? 'In stock · ' . $stockQuantity . ' available' : 'Out of stock') ?>
            </div>

            <section class="cart-panel" aria-label="Add product to cart">
                <span class="cart-label">Quantity</span>
                <div class="cart-control" id="product-cart-control" aria-live="polite">
                    <button class="add-to-cart" type="button" disabled>Loading cart…</button>
                </div>
                <p class="cart-feedback" id="cart-feedback" role="status" aria-live="polite"></p>
            </section>

            <dl class="attributes">
                <div class="attribute"><dt>Category</dt><dd><?= productDetailsEscape($product['category']) ?></dd></div>
                <div class="attribute"><dt>Unit</dt><dd><?= productDetailsEscape($product['unit'] ?: 'Item') ?></dd></div>
                <?php foreach ($variantAttributes as $attributeName => $attributeValue): ?>
                    <div class="attribute">
                        <dt><?= productDetailsEscape(ucwords(str_replace(['_', '-'], ' ', (string)$attributeName))) ?></dt>
                        <dd><?= productDetailsEscape($attributeValue) ?></dd>
                    </div>
                <?php endforeach; ?>
                <div class="attribute"><dt>Availability</dt><dd><?= $stockQuantity > 0 ? $stockQuantity . ' in stock' : 'Currently unavailable' ?></dd></div>
            </dl>

            <section class="description-section" aria-labelledby="description-heading">
                <h2 id="description-heading">Product description</h2>
                <p class="description-text"><?= $description !== '' ? productDetailsEscape($description) : 'The shopkeeper has not added a description for this product.' ?></p>
            </section>

            <section class="store-card" aria-label="Seller information">
                <div class="store-copy">
                    <span class="store-label">Sold by</span>
                    <a class="store-name" href="<?= productDetailsEscape($storeUrl) ?>"><?= productDetailsEscape($product['shop_name']) ?></a>
                    <?php if (trim((string)$product['shop_city']) !== ''): ?>
                        <p class="store-location"><?= productDetailsEscape($product['shop_city']) ?></p>
                    <?php endif; ?>
                </div>
                <span class="store-status"><?= productDetailsEscape($storeStatusMessage) ?></span>
            </section>
        </article>
    </div>
</main>
<footer class="page-footer">Product information provided by <?= productDetailsEscape($product['shop_name']) ?>.</footer>
<script src="/cust/pending-cart.js"></script>
<script>
    const productId = <?= (int)$product['id'] ?>;
    const productStock = <?= $stockQuantity ?>;
    const canPurchaseProduct = <?= json_encode($canPurchase, JSON_THROW_ON_ERROR) ?>;
    const customerCatalogEndpoint = '/dukaan/api/customer-catalog.php';
    const cartControl = document.getElementById('product-cart-control');
    const cartFeedback = document.getElementById('cart-feedback');
    const cartCountElement = document.getElementById('cart-count');
    let cartQuantity = 0;
    let serverCartQuantity = 0;
    let serverCartCount = 0;
    let cartReady = false;
    let cartUpdatePending = false;

    function renderCartCount() {
        cartCountElement.textContent = String(serverCartCount);
        cartCountElement.hidden = serverCartCount < 1;
    }

    function renderCartControl() {
        cartControl.replaceChildren();
        if (!cartReady) {
            const loadingButton = document.createElement('button');
            loadingButton.className = 'add-to-cart';
            loadingButton.type = 'button';
            loadingButton.disabled = true;
            loadingButton.textContent = 'Loading cart…';
            cartControl.appendChild(loadingButton);
            return;
        }
        if (cartQuantity === 0 && !canPurchaseProduct) {
            const unavailableButton = document.createElement('button');
            unavailableButton.className = 'add-to-cart';
            unavailableButton.type = 'button';
            unavailableButton.disabled = true;
            unavailableButton.textContent = productStock > 0 ? 'Store unavailable' : 'Out of stock';
            cartControl.appendChild(unavailableButton);
            return;
        }
        if (cartQuantity === 0) {
            const addButton = document.createElement('button');
            addButton.className = 'add-to-cart';
            addButton.type = 'button';
            addButton.textContent = 'Add to cart';
            addButton.addEventListener('click', () => changeCartQuantity(1));
            cartControl.appendChild(addButton);
            return;
        }

        const quantityControl = document.createElement('div');
        quantityControl.className = 'quantity-control';
        const decreaseButton = document.createElement('button');
        decreaseButton.className = 'quantity-button';
        decreaseButton.type = 'button';
        decreaseButton.textContent = '−';
        decreaseButton.setAttribute('aria-label', 'Decrease product quantity');
        decreaseButton.addEventListener('click', () => changeCartQuantity(cartQuantity - 1));
        const quantity = document.createElement('span');
        quantity.className = 'quantity-value';
        quantity.textContent = String(cartQuantity);
        quantity.setAttribute('aria-live', 'polite');
        const increaseButton = document.createElement('button');
        increaseButton.className = 'quantity-button';
        increaseButton.type = 'button';
        increaseButton.textContent = '+';
        increaseButton.setAttribute('aria-label', 'Increase product quantity');
        increaseButton.disabled = !canPurchaseProduct || cartQuantity >= productStock || cartUpdatePending;
        decreaseButton.disabled = cartUpdatePending;
        increaseButton.addEventListener('click', () => changeCartQuantity(cartQuantity + 1));
        quantityControl.append(decreaseButton, quantity, increaseButton);
        cartControl.appendChild(quantityControl);
    }

    function changeCartQuantity(requestedQuantity) {
        const requested = Math.max(0, Math.trunc(Number(requestedQuantity) || 0));
        const nextQuantity = requested > cartQuantity
            ? Math.min(productStock, requested)
            : requested;
        if (nextQuantity === cartQuantity || (!canPurchaseProduct && nextQuantity > cartQuantity)) return;
        cartQuantity = nextQuantity;
        cartFeedback.textContent = '';
        cartFeedback.classList.remove('is-error');
        renderCartControl();
        synchronizeCartQuantity();
    }

    async function synchronizeCartQuantity() {
        if (!cartReady || cartUpdatePending) return;
        cartUpdatePending = true;
        renderCartControl();
        try {
            while (cartQuantity !== serverCartQuantity) {
                const targetQuantity = cartQuantity;
                const action = targetQuantity === 0
                    ? 'remove_from_cart'
                    : serverCartQuantity === 0 ? 'add_to_cart' : 'update_cart';
                const requestBody = { product_id: productId };
                if (action !== 'remove_from_cart') requestBody.quantity = targetQuantity;
                const response = await fetch(customerCatalogEndpoint + '?action=' + action, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(requestBody)
                });
                let result = null;
                try {
                    result = await response.json();
                } catch (parseError) {
                    result = null;
                }
                if (response.status === 401) {
                    const pendingAction = targetQuantity === 0
                        ? 'remove_from_cart'
                        : serverCartQuantity === 0 ? 'add_to_cart' : 'update_cart';
                    const pendingQuantity = pendingAction === 'remove_from_cart' ? 0 : targetQuantity;
                    if (!window.CustomerPendingCart.begin(pendingAction, productId, pendingQuantity)) {
                        throw new Error('Please sign in to update your cart and try again.');
                    }
                    return;
                }
                if (!response.ok || !result || result.success !== true) {
                    throw new Error(result && result.message ? result.message : 'Could not update your cart.');
                }

                serverCartQuantity = action === 'remove_from_cart'
                    ? 0
                    : action === 'add_to_cart'
                        ? Number(result.quantity) || targetQuantity
                        : targetQuantity;
                serverCartCount = Number(result.cart_count) || 0;
                renderCartCount();
            }
            cartFeedback.textContent = cartQuantity > 0 ? 'Added to your cart.' : 'Removed from your cart.';
        } catch (error) {
            cartQuantity = serverCartQuantity;
            cartFeedback.textContent = error instanceof Error ? error.message : 'Could not update your cart.';
            cartFeedback.classList.add('is-error');
        } finally {
            cartUpdatePending = false;
            renderCartControl();
        }
    }

    document.querySelectorAll('.gallery-thumbnail').forEach(button => {
        button.addEventListener('click', () => {
            const images = <?= json_encode(
                $productImages,
                JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
            ) ?>;
            const selectedImage = images[Number(button.dataset.imageIndex)];
            const mainImage = document.getElementById('main-product-image');
            const fallback = document.getElementById('product-image-fallback');
            if (!selectedImage || !mainImage) return;
            mainImage.hidden = false;
            fallback.hidden = true;
            mainImage.src = selectedImage;
            document.querySelectorAll('.gallery-thumbnail').forEach(thumbnail => {
                thumbnail.setAttribute('aria-current', String(thumbnail === button));
            });
        });
    });

    async function initializeProductCart() {
        try {
            const response = await fetch(customerCatalogEndpoint + '?action=cart_count', {
                headers: { 'Accept': 'application/json' }
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Could not load your cart.');
            }
            serverCartCount = Number(result.count) || 0;
            const item = Array.isArray(result.items)
                ? result.items.find(cartItem => Number(cartItem.product_id) === productId)
                : null;
            serverCartQuantity = item ? Number(item.quantity) || 0 : 0;
            cartQuantity = serverCartQuantity;
            cartReady = true;
            renderCartCount();
            renderCartControl();
            await window.CustomerPendingCart.resume();
        } catch (error) {
            cartFeedback.textContent = error instanceof Error ? error.message : 'Could not load your cart.';
            cartFeedback.classList.add('is-error');
        }
    }

    renderCartControl();
    initializeProductCart();
</script>
</body>
</html>
