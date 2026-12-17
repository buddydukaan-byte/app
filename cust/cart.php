<?php
session_start();
require_once __DIR__ . '/../src/CustomerAuth.php';
require_once __DIR__ . '/../src/StoreSelectionCriteria.php';
require_once __DIR__ . '/../src/OrderOptimization.php';
require_once __DIR__ . '/../src/ShopDeliverySettings.php';
require_once __DIR__ . '/../src/ShopAvailability.php';
require_once __DIR__ . '/../src/ShopPushNotifications.php';

if (empty($_SESSION['cust_order_csrf'])) {
    $_SESSION['cust_order_csrf'] = bin2hex(random_bytes(32));
}
$cartOrderRequest = [
    'csrf_token' => $_SESSION['cust_order_csrf'],
    'checkout_token' => bin2hex(random_bytes(32)),
];
if (empty($_SESSION['customer_push_csrf'])) {
    $_SESSION['customer_push_csrf'] = bin2hex(random_bytes(32));
}
$customerPushConfigurationStatus = ShopPushNotifications::configurationStatus();
$customerPushVapidPublicKey = $customerPushConfigurationStatus['configured']
    ? ShopPushNotifications::publicKey()
    : '';
$customerPushConfigurationIssues = implode(' ', $customerPushConfigurationStatus['issues']);

$auth = new CustomerAuth();

if (!isset($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$customer = $auth->getCustomerById($_SESSION['customer_id']);
if (!$customer) {
    session_destroy();
    header('Location: /cust/sign_in.php');
    exit;
}

$pdo = $auth->getDbConnection();
ShopDeliverySettings::ensureSchema($pdo);
$selectionConfig = StoreSelectionCriteria::get($pdo);
$optimizationSettings = OrderOptimization::settings($pdo);
$selectionConfig['optimization_settings'] = $optimizationSettings;
StoreSelectionCriteria::ensureCartSelectionColumn($pdo);
$addressStatement = $pdo->prepare(
    'SELECT id, address_label, address_line1, address_line2, landmark,
            city, state, pincode, country, latitude, longitude, is_default
     FROM cust_address
     WHERE customer_id = ?
     ORDER BY is_default DESC, updated_at DESC, id DESC'
);
$addressStatement->execute([(int)$_SESSION['customer_id']]);
$savedAddresses = $addressStatement->fetchAll();
$selectedAddressId = null;
foreach ($savedAddresses as $index => $savedAddress) {
    $addressParts = array_filter(
        [
            trim((string)($savedAddress['address_line1'] ?? '')),
            trim((string)($savedAddress['address_line2'] ?? '')),
            trim((string)($savedAddress['landmark'] ?? '')),
            trim((string)($savedAddress['city'] ?? '')),
            trim((string)($savedAddress['state'] ?? '')),
            trim((string)($savedAddress['pincode'] ?? '')),
            trim((string)($savedAddress['country'] ?? '')),
        ],
        static function (string $part): bool {
            return $part !== '';
        }
    );
    $savedAddresses[$index]['display_address'] = implode(', ', $addressParts);
    $savedAddresses[$index]['latitude'] = $savedAddress['latitude'] === null
        ? null
        : (float)$savedAddress['latitude'];
    $savedAddresses[$index]['longitude'] = $savedAddress['longitude'] === null
        ? null
        : (float)$savedAddress['longitude'];
    $savedAddresses[$index]['is_default'] = in_array(
        $savedAddress['is_default'],
        [true, 1, '1', 't', 'true'],
        true
    );
    if ($savedAddresses[$index]['is_default'] && $selectedAddressId === null) {
        $selectedAddressId = (int)$savedAddress['id'];
    }
}
$selectedDeliveryAddress = null;
foreach ($savedAddresses as $savedAddress) {
    if ((int)$savedAddress['id'] === $selectedAddressId) {
        $selectedDeliveryAddress = [
            'id' => (int)$savedAddress['id'],
            'latitude' => $savedAddress['latitude'] === null ? null : (float)$savedAddress['latitude'],
            'longitude' => $savedAddress['longitude'] === null ? null : (float)$savedAddress['longitude'],
        ];
        break;
    }
}
$statement = $pdo->prepare(
    'SELECT ci.product_id, ci.shop_id AS cart_shop_id, ci.selected_offer_product_id,
            ci.customer_selected_shop_id,
            ci.quantity,
            p.catalog_product_id, p.name, p.product_type, p.variant_attributes::text AS variant_attributes,
            p.category, p.price,
            p.compare_at_price, p.unit, p.stock_quantity, p.images,
            s.name AS cart_shop_name
     FROM cart_items ci
     LEFT JOIN products p ON p.id = ci.product_id AND p.shop_id = ci.shop_id
     LEFT JOIN shops s ON s.id = ci.shop_id
     WHERE ci.customer_id = ?
     ORDER BY ci.created_at DESC'
);
$statement->execute([$_SESSION['customer_id']]);
$cartRows = $statement->fetchAll();

$offersByProductId = [];
if ($cartRows !== []) {
    $offerStatement = $pdo->prepare(
        "SELECT ci.product_id AS cart_product_id,
                p.id AS product_id, p.price,
                p.packaging_charge_enabled, p.packaging_charge,
                p.unit, p.stock_quantity, s.id AS shop_id, s.name AS shop_name,
                s.latitude, s.longitude,
                s.delivery_fee, s.free_delivery_above, s.min_order_amount,
                s.delivery_mode
         FROM cart_items ci
         JOIN products base ON base.id = ci.product_id AND base.shop_id = ci.shop_id
         JOIN products p
           ON p.catalog_product_id = base.catalog_product_id
          AND LOWER(BTRIM(COALESCE(p.product_type, ''))) =
              LOWER(BTRIM(COALESCE(base.product_type, '')))
          AND LOWER(BTRIM(COALESCE(p.unit, ''))) =
              LOWER(BTRIM(COALESCE(base.unit, '')))
          AND p.variant_attributes = base.variant_attributes
         JOIN shops s ON s.id = p.shop_id
         WHERE ci.customer_id = ?
           AND p.is_active = TRUE AND p.stock_quantity >= ci.quantity
           AND s.is_active = TRUE AND s.is_online = TRUE
           AND " . ShopAvailability::presenceSql('s') . "
         ORDER BY ci.product_id, p.id"
    );
    $offerStatement->execute([$_SESSION['customer_id']]);
    foreach ($offerStatement->fetchAll() as $offer) {
        $cartProductId = (int)$offer['cart_product_id'];
        unset($offer['cart_product_id']);
        $offer['latitude'] = $offer['latitude'] === null ? null : (float)$offer['latitude'];
        $offer['longitude'] = $offer['longitude'] === null ? null : (float)$offer['longitude'];
        $offer['price'] = (float)$offer['price'];
        $offer['packaging_charge_enabled'] = in_array(
            $offer['packaging_charge_enabled'],
            [true, 1, '1', 't', 'true'],
            true
        );
        $offer['packaging_charge'] = $offer['packaging_charge_enabled']
            ? (float)$offer['packaging_charge']
            : 0.0;
        $offer['delivery_fee'] = (float)$offer['delivery_fee'];
        $offer['free_delivery_above'] = (float)$offer['free_delivery_above'];
        $offer['min_order_amount'] = (float)$offer['min_order_amount'];
        $offer['delivery_mode'] = (string)($offer['delivery_mode'] ?? 'buddydukaan');
        $offer['stock_quantity'] = (int)$offer['stock_quantity'];
        $offer['product_id'] = (int)$offer['product_id'];
        $offer['shop_id'] = (int)$offer['shop_id'];
        $offersByProductId[$cartProductId][] = $offer;
    }
}

$cartItems = [];
$subtotal = 0;
$packagingTotal = 0;
$cartQuantity = 0;
foreach ($cartRows as $cartRow) {
    $cartRow['product_id'] = (int)$cartRow['product_id'];
    $cartRow['cart_shop_id'] = (int)$cartRow['cart_shop_id'];
    $cartRow['quantity'] = (int)$cartRow['quantity'];
    $cartRow['price'] = $cartRow['price'] === null ? 0.0 : (float)$cartRow['price'];
    $cartRow['stock_quantity'] = $cartRow['stock_quantity'] === null ? 0 : (int)$cartRow['stock_quantity'];
    $cartRow['images'] = is_string($cartRow['images'] ?? null)
        ? json_decode($cartRow['images'], true)
        : ($cartRow['images'] ?? []);

    $offers = $offersByProductId[$cartRow['product_id']] ?? [];

    $selectedOfferId = $cartRow['selected_offer_product_id'] === null
        ? null
        : (int)$cartRow['selected_offer_product_id'];
    foreach ($offers as $offer) {
        if ($offer['product_id'] === $selectedOfferId) {
            $selectedOfferId = $offer['product_id'];
            break;
        }
    }
    if ($selectedOfferId !== null && !in_array(
        $selectedOfferId,
        array_column($offers, 'product_id'),
        true
    )) {
        $selectedOfferId = null;
    }
    if ($selectedOfferId === null) {
        foreach ($offers as $offer) {
            if ($offer['product_id'] === $cartRow['product_id']
                && $offer['delivery_mode'] === 'buddydukaan') {
                $selectedOfferId = $offer['product_id'];
                break;
            }
        }
    }
    if ($selectedOfferId === null && $offers !== []) {
        usort($offers, static function (array $left, array $right): int {
            $leftPlatform = $left['delivery_mode'] === 'buddydukaan' ? 0 : 1;
            $rightPlatform = $right['delivery_mode'] === 'buddydukaan' ? 0 : 1;
            $leftCost = $left['price'] + $left['packaging_charge'] + $left['delivery_fee'];
            $rightCost = $right['price'] + $right['packaging_charge'] + $right['delivery_fee'];
            return ($leftPlatform <=> $rightPlatform)
                ?: ($leftCost <=> $rightCost)
                ?: ($left['product_id'] <=> $right['product_id']);
        });
        $automaticOffer = null;
        foreach ($offers as $offer) {
            if ($offer['delivery_mode'] === 'buddydukaan') {
                $automaticOffer = $offer;
                break;
            }
        }
        $selectedOfferId = $automaticOffer['product_id'] ?? null;
    }

    $images = is_array($cartRow['images']) ? $cartRow['images'] : [];
    $maxOfferStock = $offers === []
        ? 0
        : max(array_column($offers, 'stock_quantity'));
    $cartItems[] = [
        'product_id' => $cartRow['product_id'],
        'catalog_product_id' => (int)($cartRow['catalog_product_id'] ?? 0),
        'name' => (string)($cartRow['name'] ?? 'Unavailable product'),
        'product_type' => (string)($cartRow['product_type'] ?? ''),
        'category' => (string)($cartRow['category'] ?? ''),
        'unit' => (string)($cartRow['unit'] ?? ''),
        'quantity' => $cartRow['quantity'],
        'customer_selected_shop_id' => $cartRow['customer_selected_shop_id'] === null
            ? null
            : (int)$cartRow['customer_selected_shop_id'],
        'stock_quantity' => $cartRow['stock_quantity'],
        'max_offer_stock' => $maxOfferStock,
        'price' => $cartRow['price'],
        'images' => $images,
        'selected_offer_id' => $selectedOfferId,
        'offers' => $offers,
    ];
    $selectedOffer = null;
    foreach ($offers as $offer) {
        if ($offer['product_id'] === $selectedOfferId) {
            $selectedOffer = $offer;
            break;
        }
    }
    if ($selectedOffer !== null) {
        $lineSubtotal = ($selectedOffer['price'] + $selectedOffer['packaging_charge']) * $cartRow['quantity'];
        $subtotal += $lineSubtotal;
        $packagingTotal += $selectedOffer['packaging_charge'] * $cartRow['quantity'];
    }
    $cartQuantity += $cartRow['quantity'];
}

$deliveryTotal = $subtotal < $optimizationSettings['minimum_free_delivery_subtotal']
    ? $optimizationSettings['customer_delivery_fee_below_minimum']
    : 0.0;
$handlingTotal = $optimizationSettings['handling_fee'] + $selectionConfig['settings']['platform_fee'];

$cartItemsJson = json_encode($cartItems, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
$googleMapsApiKeyJson = json_encode(
    $_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
$googleMapsMapIdJson = json_encode(
    $_ENV['GOOGLE_MAPS_MAP_ID'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Your Shopping Cart - BuddyDukaan">
    <title>Cart | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #ffffff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --orange: #e98135;
            --red: #dc2626;
            --shadow: 0 8px 26px rgba(22, 50, 31, .07);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }

        * { box-sizing: border-box; }
        body { margin: 0; background: var(--canvas); color: var(--ink); min-height: 100vh; }
        button, input, select { font: inherit; }
        a { color: var(--green-dark); text-decoration: none; font-weight: 600; }
        a:hover { text-decoration: underline; }

        .site-header {
            position: sticky;
            top: 0;
            z-index: 5;
            background: rgba(255,255,255,.96);
            border-bottom: 1px solid var(--line);
            backdrop-filter: blur(12px);
        }
        .header-inner {
            max-width: 1240px;
            min-height: 64px;
            margin: auto;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            gap: 24px;
            position: relative;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--green-dark);
            font-size: 1.25rem;
            font-weight: 800;
            text-decoration: none;
        }
        .brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            color: white;
            background: var(--green);
        }
        .customer-location-link {
            max-width: 600px;
            min-width: 0;
            margin-left: auto;
            padding: 6px 10px;
            display: flex;
            align-items: center;
            gap: 8px;
            border-radius: 10px;
            color: var(--green-dark);
            text-decoration: none;
        }
        .customer-location-link:hover { background: var(--green-soft); }
        .customer-location-link svg { width: 20px; height: 20px; flex: 0 0 auto; }
        .customer-location-copy { min-width: 0; }
        .customer-location-label { display: block; color: var(--muted); font-size: .68rem; }
        .customer-location-value {
            display: block;
            overflow: hidden;
            font-size: .8rem;
            font-weight: 700;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .cart-location-dialog {
            width: min(460px, calc(100% - 28px));
            padding: 0;
            border: 0;
            border-radius: 16px;
            color: var(--ink);
            background: var(--surface);
            box-shadow: 0 25px 80px rgba(15, 35, 22, .25);
        }
        .cart-location-dialog::backdrop { background: rgba(12, 24, 16, .48); backdrop-filter: blur(3px); }
        .cart-location-dialog-content { padding: 22px; }
        .cart-location-dialog h2 { margin: 0 0 6px; font-size: 1.15rem; }
        .cart-location-dialog p { margin: 0 0 16px; color: var(--muted); font-size: .88rem; line-height: 1.5; }
        .cart-location-dialog label { display: block; margin-bottom: 6px; font-size: .84rem; font-weight: 700; }
        .cart-location-dialog select {
            width: 100%;
            min-height: 44px;
            padding: 8px 10px;
            border: 1px solid var(--line);
            border-radius: 9px;
            color: var(--ink);
            background: var(--surface);
            font: inherit;
        }
        .cart-location-dialog select:focus-visible { outline: 3px solid var(--green-soft); border-color: var(--green); }
        .cart-location-dialog-status { min-height: 20px; margin: 10px 0 0 !important; color: var(--red) !important; }
        .cart-location-dialog-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 16px; }
        .cart-location-dialog-actions .btn { min-height: 42px; }
        .user-menu {
            margin-left: 0;
            display: flex;
            align-items: center;
            gap: 16px;
        }
        .user-menu-toggle {
            display: none;
            width: 40px;
            height: 40px;
            padding: 0;
            place-items: center;
            border: 1px solid var(--line);
            border-radius: 10px;
            color: var(--green-dark);
            background: var(--surface);
            cursor: pointer;
        }
        .user-menu-toggle svg { width: 21px; height: 21px; }
        .user-info {
            text-align: right;
        }
        .user-name {
            font-weight: 600;
            font-size: .9rem;
        }
        .user-phone {
            font-size: .75rem;
            color: var(--muted);
        }
        .btn {
            padding: 8px 16px;
            border: none;
            border-radius: 10px;
            font-weight: 600;
            cursor: pointer;
            transition: all .15s ease;
        }
        .btn-primary {
            background: var(--green);
            color: white;
        }
        .btn-primary:hover { background: var(--green-dark); }
        .btn-secondary {
            background: var(--canvas);
            color: var(--ink);
            border: 1px solid var(--line);
        }
        .btn-secondary:hover { background: var(--line); }
        .btn-danger {
            background: var(--red);
            color: white;
        }
        .btn-danger:hover { background: #b91c1c; }

        main { max-width: 1240px; margin: 0 auto; padding: 32px 24px 64px; }

        .cart-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }
        .cart-title {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            min-width: 0;
        }
        .cart-back-link {
            width: 44px;
            height: 44px;
            display: inline-grid;
            place-items: center;
            flex: 0 0 auto;
            border: 1px solid var(--line);
            border-radius: 12px;
            color: var(--green-dark);
            background: var(--surface);
            text-decoration: none;
        }
        .cart-back-link:hover { background: var(--canvas); text-decoration: none; }
        .cart-back-link svg { width: 19px; height: 19px; }
        .cart-header h1 { margin: 0; font-size: 1.75rem; }
        .cart-header p { margin: 5px 0 0; color: var(--muted); font-size: .9rem; }
        .cart-item-count {
            display: inline-flex;
            padding: 6px 10px;
            border-radius: 999px;
            color: var(--green-dark);
            background: var(--green-soft);
            font-size: .8rem;
            font-weight: 700;
        }

        .cart-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 360px;
            gap: 24px;
            align-items: start;
        }

        .cart-main {
            display: grid;
            gap: 20px;
        }

        .cart-items {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            overflow: hidden;
        }

        .cart-item {
            display: grid;
            grid-template-columns: 80px minmax(0, 1fr) auto;
            gap: 16px;
            padding: 20px;
            border-bottom: 1px solid var(--line);
            align-items: center;
        }
        .cart-item:last-child { border-bottom: none; }

        .cart-item-image {
            width: 80px;
            height: 80px;
            border-radius: 12px;
            overflow: hidden;
            background: #f0f5ef;
            display: grid;
            place-items: center;
        }
        .cart-item-image img { width: 100%; height: 100%; object-fit: contain; }
        .image-placeholder { color: #83a48b; font-size: 2rem; }

        .cart-item-details { min-width: 0; }
        .cart-item-name { margin: 0 0 4px; font-size: 1rem; font-weight: 600; }
        .cart-item-type { margin: 0 0 4px; color: var(--muted); font-size: .8rem; }
        .cart-item-price { margin: 0; font-weight: 700; font-size: 1rem; color: var(--ink); }
        .cart-item-price small { color: var(--muted); font-size: .76rem; font-weight: 400; }
        .cart-line-total { margin: 6px 0 0; color: var(--muted); font-size: .8rem; }
        .offer-panel { grid-column: 1 / -1; min-width: 0; }
        .offer-panel label { display: block; margin-bottom: 5px; color: var(--muted); font-size: .75rem; font-weight: 650; }
        .store-offer-select { width: 100%; min-height: 38px; padding: 7px 9px; border: 1px solid #cfd9d1; border-radius: 8px; background: white; color: var(--ink); }
        .offer-note { min-height: 17px; margin: 5px 0 0; color: var(--muted); font-size: .73rem; }
        .offer-note.unavailable { color: var(--red); }
        .offer-extra-mile-note { margin: 5px 0 0; color: var(--muted); font-size: .73rem; }
        .offer-preference { margin-top: 6px; padding: 0; border: 0; background: none; color: var(--green-dark); font-size: .78rem; font-weight: 650; cursor: pointer; }
        .offer-preference[hidden] { display: none; }

        .cart-item-controls {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 8px;
        }

        .quantity-control {
            display: flex;
            align-items: center;
            gap: 8px;
            border: 1px solid var(--line);
            border-radius: 8px;
            overflow: hidden;
        }
        .quantity-btn {
            width: 36px;
            height: 36px;
            border: none;
            background: var(--canvas);
            color: var(--ink);
            font-size: 1.1rem;
            cursor: pointer;
            display: grid;
            place-items: center;
        }
        .quantity-btn:hover { background: var(--line); }
        .quantity-btn:disabled { opacity: .5; cursor: not-allowed; }
        .quantity-value {
            min-width: 40px;
            text-align: center;
            font-weight: 600;
        }
        .quantity-btn:focus-visible,
        .remove-btn:focus-visible,
        .btn:focus-visible,
        a:focus-visible {
            outline: 3px solid rgba(24, 122, 69, .35);
            outline-offset: 2px;
        }

        .remove-btn {
            background: none;
            border: none;
            color: var(--red);
            font-size: .85rem;
            font-weight: 600;
            cursor: pointer;
            padding: 4px 8px;
        }
        .remove-btn:hover { text-decoration: underline; }

        .cart-summary {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 24px;
            height: fit-content;
            position: sticky;
            top: 90px;
        }
        .cart-summary h2 { margin: 0 0 20px; font-size: 1.2rem; }

        .summary-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 12px;
            font-size: .95rem;
        }
        .summary-row[hidden] { display: none; }
        .delivery-hint { display: block; margin-top: 4px; color: var(--muted); font-size: .75rem; font-weight: 400; }
        .delivery-original { margin-right: 6px; color: var(--muted); }
        .free-delivery-note { margin: -4px 0 12px; color: #c62828; font-size: .82rem; line-height: 1.4; }
        .free-delivery-note[hidden] { display: none; }
        .summary-row.total {
            font-size: 1.1rem;
            font-weight: 700;
            padding-top: 16px;
            border-top: 1px solid var(--line);
            margin-top: 16px;
        }
        .store-breakdown { padding: 14px 0 2px; border-top: 1px solid var(--line); }
        .store-breakdown h3 { margin: 0 0 10px; font-size: .9rem; }
        .store-fee-row { padding: 10px 0; border-bottom: 1px solid #f0f3f0; font-size: .79rem; }
        .store-fee-head { display: flex; justify-content: space-between; gap: 10px; font-weight: 700; }
        .store-items-detail { color: var(--muted); margin-top: 5px; line-height: 1.45; }
        .delivery-section-label { margin: 14px 0 4px; color: var(--green-dark); font-size: .76rem; font-weight: 750; text-transform: uppercase; letter-spacing: .04em; }
        .self-delivery-note { margin-top: 6px; padding: 8px 10px; border-radius: 8px; background: #fff6e8; color: #73521c; font-size: .73rem; line-height: 1.45; }
        .minimum-note { color: #925600; }

        .delivery-card {
            padding: 14px 16px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            overflow: hidden;
        }
        .visually-hidden {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }
        .store-offer-select:focus, button:focus-visible, a:focus-visible {
            outline: 3px solid rgba(24, 122, 69, .22); outline-offset: 2px; border-color: var(--green);
        }
        .no-saved-addresses { padding: 0; color: var(--muted); font-size: .88rem; line-height: 1.5; }
        .no-saved-addresses p { margin: 0 0 12px; }
        .address-confirmation { padding: 12px 14px; border-radius: 10px; background: var(--green-soft); color: var(--green-dark); font-size: .84rem; line-height: 1.5; }
        .address-confirmation label { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; }
        .address-confirmation input { width: 18px; height: 18px; flex: 0 0 auto; margin: 2px 0 0; accent-color: var(--green); }
        .route-card { margin-top: 18px; padding: 18px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); }
        .route-card h2 { margin: 0 0 5px; font-size: 1.05rem; }
        .route-note { margin: 0 0 12px; color: var(--muted); font-size: .84rem; line-height: 1.5; }
        .route-status { margin: 0 0 12px; color: var(--muted); font-size: .84rem; }
        .route-map { min-height: 320px; border-radius: 10px; overflow: hidden; background: #edf2ef; }
        .route-map[hidden] { display: none; }
        .route-stops { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0 0; padding: 0; list-style: none; }
        .route-stops li { padding: 7px 10px; border: 1px solid var(--line); border-radius: 999px; background: #fff; font-size: .78rem; }
        .route-stops button { padding: 0; border: 0; background: none; color: var(--ink); font: inherit; cursor: pointer; }
        .surcharge-confirmation { margin: 12px 0 0; padding: 11px; border: 1px solid #e7d5a5; border-radius: 9px; background: #fffbeb; }
        .surcharge-confirmation[hidden] { display: none; }
        .delivery-notification-confirmation { margin-top: 14px; padding: 11px 12px; border: 1px solid var(--line); border-radius: 10px; background: #f7faf7; }
        .delivery-notification-confirmation label { display: flex; align-items: flex-start; gap: 8px; font-size: .82rem; line-height: 1.45; }
        .delivery-notification-confirmation input { width: auto; min-height: auto; margin: 2px 0 0; }
        .delivery-notification-status { margin: 7px 0 0; color: var(--muted); font-size: .76rem; line-height: 1.4; }
        .surcharge-confirmation label { display: flex; align-items: flex-start; gap: 8px; font-size: .82rem; }

        .checkout-btn {
            width: 100%;
            margin-top: 20px;
            padding: 14px;
            font-size: 1rem;
        }
        .checkout-note { margin: 10px 0 0; color: var(--muted); font-size: .78rem; line-height: 1.45; text-align: center; }
        .checkout-btn:disabled { opacity: .7; cursor: not-allowed; }
        .payment-status { margin: 10px 0 0; color: var(--muted); font-size: .78rem; line-height: 1.45; }
        .cart-summary .checkout-btn { border: 0; text-decoration: none; }

        .empty-cart {
            text-align: center;
            padding: 60px 24px;
            color: var(--muted);
        }
        .empty-cart svg { width: 80px; height: 80px; margin-bottom: 20px; opacity: .5; }
        .empty-cart h2 { margin: 0 0 8px; color: var(--ink); }
        .empty-cart p { margin: 0 0 24px; }
        .continue-shopping {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 12px 24px;
            background: var(--green);
            color: white;
            border-radius: 10px;
            font-weight: 600;
            text-decoration: none;
        }
        .continue-shopping:hover { background: var(--green-dark); color: white; text-decoration: none; }

        @media (max-width: 960px) {
            main { padding: 26px 20px 48px; }
            .cart-grid { grid-template-columns: minmax(0, 1fr); gap: 20px; }
            .cart-summary { position: static; }
            .cart-item { grid-template-columns: 72px minmax(0, 1fr) auto; gap: 14px; padding: 18px; }
            .cart-item-image { width: 72px; height: 72px; }
        }
        @media (max-width: 640px) {
            .cart-main { display: contents; }
            .cart-items { grid-row: 1; }
            .delivery-card { grid-row: 2; }
            .cart-summary { grid-row: 3; }
            .route-card { grid-row: 4; }
            .header-inner {
                min-height: 56px;
                padding: 10px 14px;
                gap: 10px;
            }
            .brand { gap: 0; font-size: 0; flex: 0 0 auto; }
            .brand-mark { width: 32px; height: 32px; border-radius: 10px; }
            .customer-location-link { max-width: 250px; margin-left: 0; padding: 5px 3px; gap: 5px; }
            .customer-location-value { font-size: .72rem; }
            .user-menu-toggle { display: grid; flex: 0 0 40px; margin-left: auto; }
            .user-menu {
                display: none;
                position: absolute;
                top: calc(100% + 6px);
                right: 14px;
                z-index: 20;
                min-width: 190px;
                flex-direction: column;
                align-items: stretch;
                gap: 12px;
                margin: 0;
                padding: 14px;
                border: 1px solid var(--line);
                border-radius: 12px;
                background: var(--surface);
                box-shadow: 0 12px 32px rgba(15, 35, 22, .18);
            }
            .user-menu.is-open { display: flex; }
            .user-info { max-width: none; text-align: left; }
            .user-name, .user-phone { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .user-name { font-size: .8rem; }
            .user-phone { font-size: .7rem; }
            .user-menu .btn { width: 100%; padding: 9px 10px; font-size: .8rem; }

            main { padding: 20px 14px 36px; }
            .cart-header {
                display: grid;
                grid-template-columns: minmax(0, 1fr) auto;
                align-items: center;
                gap: 12px;
                margin-bottom: 18px;
            }
            .cart-header h1 { font-size: 1.45rem; }
            .cart-header p { font-size: .82rem; }
            .cart-header .btn { grid-column: 1 / -1; justify-self: start; }
            .cart-item-count { white-space: nowrap; }

            .cart-item {
                grid-template-columns: 64px minmax(0, 1fr) auto;
                grid-template-rows: auto auto;
                align-items: start;
                gap: 10px 12px;
                padding: 14px;
            }
            .cart-item-image {
                grid-column: 1;
                grid-row: 1;
                width: 64px;
                height: 64px;
                border-radius: 10px;
            }
            .cart-item-details { grid-column: 2; grid-row: 1; }
            .offer-panel { grid-column: 1 / -1; grid-row: 2; }
            .cart-item-name { font-size: .95rem; overflow-wrap: anywhere; }
            .cart-item-controls {
                grid-column: 3;
                grid-row: 1;
                flex-direction: column;
                justify-content: flex-start;
                align-items: flex-end;
                gap: 4px;
                min-width: 0;
            }
            .quantity-control { gap: 0; }
            .quantity-btn { width: 40px; height: 40px; }
            .quantity-value { min-width: 34px; }
            .remove-btn { padding: 4px 2px; }

            .cart-summary { padding: 18px; border-radius: 14px; }
            .cart-summary h2 { margin-bottom: 16px; }
            .summary-row { font-size: .9rem; }
            .summary-row.total { font-size: 1.05rem; }
            .checkout-btn { padding: 13px 10px; }
            .empty-cart { padding: 44px 18px; }
            .empty-cart svg { width: 64px; height: 64px; }
            .continue-shopping { max-width: 100%; }
            .delivery-card { padding: 12px; }
            .route-card { padding: 14px; }
            .route-map { min-height: 260px; }
        }

        @media (max-width: 360px) {
            .header-inner { padding-right: 10px; padding-left: 10px; }
            .brand { gap: 0; font-size: 0; }
            .customer-location-link { max-width: 105px; }
            .customer-location-label { display: none; }
            main { padding-right: 10px; padding-left: 10px; }
            .cart-item { grid-template-columns: 56px minmax(0, 1fr) auto; gap: 10px; padding: 12px; }
            .cart-item-image { width: 56px; height: 56px; }
            .quantity-btn { width: 34px; height: 38px; }
            .quantity-value { min-width: 26px; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                <span class="brand-mark" aria-hidden="true">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9v12h14V9M9 21v-7h6v7"></path>
                    </svg>
                </span>
                BuddyDukaan
            </a>
            <a class="customer-location-link" data-location-link href="/index.php?openLocation=1" aria-label="Change delivery location" aria-haspopup="dialog" aria-controls="cartLocationDialog">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                    <circle cx="12" cy="10" r="2.5"></circle>
                </svg>
                <span class="customer-location-copy">
                    <span class="customer-location-label">Deliver to</span>
                    <span class="customer-location-value" data-customer-location>Getting your location…</span>
                </span>
            </a>
            <button type="button" class="user-menu-toggle" id="userMenuToggle"
                    aria-label="Open account menu" aria-expanded="false" aria-controls="userMenu">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="8" r="4"></circle>
                    <path d="M5 21a7 7 0 0 1 14 0"></path>
                </svg>
            </button>
            <div class="user-menu" id="userMenu">
                <div class="user-info">
                    <div class="user-name"><?= htmlspecialchars($customer['full_name'] ?? 'Customer') ?></div>
                    <div class="user-phone"><?= htmlspecialchars($customer['phone'] ?? '') ?></div>
                </div>
                <a href="/cust/logout.php" class="btn btn-secondary">Logout</a>
            </div>
        </div>
        <dialog class="cart-location-dialog" id="cartLocationDialog" aria-labelledby="cartLocationDialogTitle">
            <div class="cart-location-dialog-content">
                <h2 id="cartLocationDialogTitle">Change delivery location</h2>
                <p>Select a saved address to make it your default delivery location.</p>
                <?php if ($savedAddresses !== []): ?>
                    <form id="cartLocationForm">
                        <label for="cartDeliveryAddress">Saved addresses</label>
                        <select id="cartDeliveryAddress" required>
                            <?php foreach ($savedAddresses as $savedAddress): ?>
                                <?php
                                $addressPickerDisplayLabel = trim((string)$savedAddress['address_label']);
                                if ($addressPickerDisplayLabel === '') {
                                    $addressPickerDisplayLabel = 'Saved address';
                                }
                                $addressPickerLabel = $addressPickerDisplayLabel;
                                if ($savedAddress['display_address'] !== '') {
                                    $addressPickerLabel .= ' · ' . $savedAddress['display_address'];
                                    $addressPickerDisplayLabel .= ' · ' . $savedAddress['display_address'];
                                }
                                $addressPickerOptionLabel = $addressPickerLabel
                                    . ($savedAddress['is_default'] ? ' (Default)' : '');
                                ?>
                                <option
                                    value="<?= (int)$savedAddress['id'] ?>"
                                    data-address-label="<?= htmlspecialchars($addressPickerDisplayLabel, ENT_QUOTES, 'UTF-8') ?>"
                                    data-latitude="<?= $savedAddress['latitude'] === null ? '' : number_format($savedAddress['latitude'], 8, '.', '') ?>"
                                    data-longitude="<?= $savedAddress['longitude'] === null ? '' : number_format($savedAddress['longitude'], 8, '.', '') ?>"
                                    <?= (int)$savedAddress['id'] === $selectedAddressId ? 'selected' : '' ?>
                                ><?= htmlspecialchars($addressPickerOptionLabel, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="cart-location-dialog-status" id="cartLocationStatus" role="status" aria-live="polite"></p>
                        <div class="cart-location-dialog-actions">
                            <button type="button" class="btn btn-secondary" id="closeCartLocationDialog">Cancel</button>
                            <button type="submit" class="btn btn-primary" id="saveCartLocation">Use this address</button>
                        </div>
                    </form>
                <?php else: ?>
                    <p>You don’t have any saved addresses to select. Add one from the address section in your cart.</p>
                    <div class="cart-location-dialog-actions">
                        <button type="button" class="btn btn-secondary" id="closeCartLocationDialog">Close</button>
                    </div>
                <?php endif; ?>
            </div>
        </dialog>
    </header>

    <main>
        <div class="cart-header">
            <div class="cart-title">
                <a href="/index.php" class="cart-back-link" id="cartBackLink"
                   aria-label="Go back to the previous page" title="Go back to the previous page">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M19 12H5M12 19l-7-7 7-7"></path>
                    </svg>
                </a>
                <div>
                    <h1>Shopping Cart</h1>
                    <p>Compare store prices, confirm your delivery address, and review the total.</p>
                </div>
            </div>
            <span class="cart-item-count" id="cartItemCount"><?= $cartQuantity ?> item<?= $cartQuantity !== 1 ? 's' : '' ?></span>
            <a href="/index.php" class="btn btn-secondary">Continue Shopping</a>
        </div>

        <?php if (empty($cartItems)): ?>
            <div class="empty-cart">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                    <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <line x1="3" y1="6" x2="21" y2="6"></line>
                    <path d="M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                <h2>Your cart is empty</h2>
                <p>Looks like you haven't added any products yet.</p>
                <a href="/index.php" class="continue-shopping">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M19 12H5M12 19l-7-7 7-7"></path>
                    </svg>
                    Continue Shopping
                </a>
            </div>
        <?php else: ?>
            <div class="cart-grid">
                <div class="cart-main">
                    <div class="cart-items" id="cartItems">
                        <?php foreach ($cartItems as $item): ?>
                            <?php
                            $defaultOffer = null;
                            foreach ($item['offers'] as $offer) {
                                if ($offer['product_id'] === $item['selected_offer_id']) {
                                    $defaultOffer = $offer;
                                    break;
                                }
                            }
                            $images = $item['images'];
                            $imageUrl = isset($images[0]) && is_string($images[0]) ? $images[0] : '';
                            $displayPrice = $defaultOffer['price'] ?? null;
                            $displayPackagingCharge = $defaultOffer['packaging_charge'] ?? 0;
                            $displayLineTotal = $displayPrice === null
                                ? null
                                : ($displayPrice + $displayPackagingCharge) * $item['quantity'];
                            ?>
                            <article class="cart-item"
                                     data-product-id="<?= (int)$item['product_id'] ?>"
                                     data-stock="<?= (int)$item['max_offer_stock'] ?>">
                                <div class="cart-item-image">
                                    <?php if ($imageUrl !== ''): ?>
                                        <img src="<?= htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
                                    <?php else: ?>
                                        <span class="image-placeholder" aria-hidden="true">▧</span>
                                    <?php endif; ?>
                                </div>
                                <div class="cart-item-details">
                                    <h3 class="cart-item-name"><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                    <?php if ($item['product_type'] !== ''): ?>
                                        <p class="cart-item-type"><?= htmlspecialchars($item['product_type'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <?php elseif ($item['category'] !== ''): ?>
                                        <p class="cart-item-type"><?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <?php endif; ?>
                                    <p class="cart-item-price">₹<span class="unit-price"><?= $displayPrice === null ? '—' : number_format($displayPrice, 2) ?></span> <small>each</small></p>
                                    <p class="cart-packaging" <?= $displayPackagingCharge > 0 ? '' : 'hidden' ?>>Packaging: ₹<?= number_format($displayPackagingCharge, 2) ?> per unit</p>
                                    <!-- <p class="cart-line-total"><?= $displayPrice === null ? 'No available offer for this quantity' : 'Line total: ₹' . number_format($displayLineTotal, 2) ?></p> -->
                                </div>
                                <div class="cart-item-controls">
                                    <div class="quantity-control">
                                        <button type="button" class="quantity-btn decrease-btn" aria-label="Decrease quantity" <?= $item['quantity'] <= 1 ? 'disabled' : '' ?>>−</button>
                                        <span class="quantity-value"><?= (int)$item['quantity'] ?></span>
                                        <button type="button" class="quantity-btn increase-btn" aria-label="Increase quantity" <?= $item['quantity'] >= $item['max_offer_stock'] ? 'disabled' : '' ?>>+</button>
                                    </div>
                                    <button type="button" class="remove-btn" aria-label="Remove item">Remove</button>
                                </div>
                                <div class="offer-panel">
                                    <label for="store-offer-<?= (int)$item['product_id'] ?>">Delivering store</label>
                                    <select class="store-offer-select" id="store-offer-<?= (int)$item['product_id'] ?>" aria-label="Choose a store offer for <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>"></select>
                                    <p class="offer-extra-mile-note">Choosing a store farther from your delivery address may incur extra-mile charges.</p>
                                    <p class="offer-note" aria-live="polite"></p>
                                    <button type="button" class="offer-preference" hidden>Use app recommendation</button>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <section class="delivery-card" aria-label="Address confirmation">
                        <?php if ($savedAddresses !== []): ?>
                            <div class="address-confirmation" id="addressConfirmation">
                                <label>
                                    <input type="checkbox" id="confirmAddress">
                                    <span><strong>Address confirmation:</strong> I confirm delivery to the address shown in the navigation bar.</span>
                                </label>
                            </div>
                            <p class="visually-hidden" id="addressStatus" role="status" aria-live="polite"></p>
                        <?php else: ?>
                            <div class="no-saved-addresses">
                                <p>Choose a default delivery address in Saved Addresses to place your order.</p>
                                <a class="btn btn-primary" href="/cust/addresses.php"><?= $savedAddresses !== [] ? 'Manage Addresses' : 'Add Address' ?></a>
                            </div>
                        <?php endif; ?>
                    </section>
                    <section class="route-card" aria-labelledby="routeHeading">
                        <h2 id="routeHeading">Selected stores to delivery address</h2>
                        <!-- <p class="route-note">The route line covers every selected pickup store before continuing to your delivery address. Store numbers show the pickup order.</p> -->
                        <p class="route-status" id="routeStatus" role="status" aria-live="polite">Choose a delivery address to calculate the route.</p>
                        <div class="route-map" id="cartRouteMap" aria-label="Route through every selected store to the delivery address"></div>
                        <ol class="route-stops" id="routeStops" aria-label="Selected store pickup order"></ol>
                    </section>
                </div>

                <aside class="cart-summary">
                    <h2>Order Summary</h2>
                    <div class="summary-row">
                        <span>Products</span>
                        <span id="productSubtotal">₹<?= number_format($subtotal - $packagingTotal, 2) ?></span>
                    </div>
                    <div class="summary-row" id="packagingChargesRow" <?= $packagingTotal > 0 ? '' : 'hidden' ?>>
                        <span>Packaging charges by shopkeeper</span>
                        <span id="packagingChargesTotal">₹<?= number_format($packagingTotal, 2) ?></span>
                    </div>
                    <div class="summary-row">
                        <span>Handling fee</span>
                        <span id="handlingTotal">₹<?= number_format($optimizationSettings['handling_fee'], 2) ?></span>
                    </div>
                    <div class="summary-row">
                        <span>
                            Delivery
                            <small class="delivery-hint" id="deliveryHint"></small>
                        </span>
                        <span>
                            <del class="delivery-original" id="deliveryOriginal" hidden>₹<?= number_format($optimizationSettings['customer_delivery_fee_below_minimum'], 2) ?></del>
                            <span id="deliveryTotal"><?= number_format($deliveryTotal, 2) === '0.00' ? '(Free)' : '₹' . number_format($deliveryTotal, 2) ?></span>
                        </span>
                    </div>
                    <div class="summary-row" id="storeDeliveryRow" hidden>
                        <span>Store delivery fees</span>
                        <span id="storeDeliveryTotal">₹0.00</span>
                    </div>
                    <div class="summary-row" id="storeSurchargeRow" hidden>
                        <span>Selected-store distance surcharge</span>
                        <span id="storeSurchargeTotal">₹0.00</span>
                    </div>
                    <div class="summary-row">
                        <span>Platform fees</span>
                        <span id="platformFee">₹<?= number_format($selectionConfig['settings']['platform_fee'], 2) ?></span>
                    </div>
                    <div class="store-breakdown">
                        <h3>By store</h3>
                        <div id="storeBreakdown"></div>
                    </div>
                    <div class="summary-row total">
                        <span>Total</span>
                        <span id="orderTotal">₹<?= number_format($subtotal + $deliveryTotal + $handlingTotal, 2) ?></span>
                    </div>
                    <p class="free-delivery-note" id="freeDeliveryNote" hidden></p>
                    <div class="surcharge-confirmation" id="surchargeConfirmation" hidden>
                        <label>
                            <input type="checkbox" id="confirmStoreSurcharge">
                            <span>I accept the displayed additional charge for the selected farther store.</span>
                        </label>
                    </div>
                    <div
                        class="delivery-notification-confirmation"
                        hidden
                        data-customer-push
                        data-csrf-token="<?= htmlspecialchars($_SESSION['customer_push_csrf'], ENT_QUOTES, 'UTF-8') ?>"
                        data-vapid-public-key="<?= htmlspecialchars($customerPushVapidPublicKey, ENT_QUOTES, 'UTF-8') ?>"
                        data-push-config-issues="<?= htmlspecialchars($customerPushConfigurationIssues, ENT_QUOTES, 'UTF-8') ?>"
                    >
                        <label>
                            <input type="checkbox" id="enableDeliveryNotifications">
                            <span>Notify me about delivery partner assignment and live order updates.</span>
                        </label>
                        <p class="delivery-notification-status" data-customer-push-status role="status" aria-live="polite">Delivery notifications will be enabled when you place this order.</p>
                        <button type="button" class="btn btn-secondary" data-customer-push-enable hidden>Enable delivery notifications</button>
                    </div>
                    <button type="button" class="btn btn-primary checkout-btn" id="proceedToPay" disabled>Proceed to Pay</button>
                    <p class="checkout-note">For now, this places the order without collecting payment. Payment can be connected later.</p>
                    <p class="payment-status" id="paymentStatus" role="status" aria-live="polite"></p>
                </aside>
            </div>
        <?php endif; ?>
    </main>

    <script src="/cust/customer-location.js"></script>
    <script src="/cust/customer-push-notifications.js" defer></script>
    <script>
        window.cartItemsData = <?= $cartItemsJson ?>;
        window.cartDeliveryPricing = <?= json_encode([
            'minimum_free_delivery_subtotal' => (float)$optimizationSettings['minimum_free_delivery_subtotal'],
            'customer_delivery_fee_below_minimum' => (float)$optimizationSettings['customer_delivery_fee_below_minimum'],
        ], JSON_THROW_ON_ERROR) ?>;
        window.cartOrderRequest = <?= json_encode($cartOrderRequest, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>;
        window.cartDeliveryAddress = <?= json_encode(
            $selectedDeliveryAddress,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
        ) ?>;
        window.googleMapsApiKey = <?= $googleMapsApiKeyJson ?>;
        window.googleMapsMapId = <?= $googleMapsMapIdJson ?>;
    </script>

        <!-- Floating Cart Button (FAB) -->
        <a class="cart-fab" href="/cust/cart.php" id="cartFab" aria-label="Shopping Cart" hidden>
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M3 3h2l.4 2M7 13h10l.4-2M11 15l.4-2M15 13l.4-2M19 13l.4-2M6 8l.4 2M10 11l.4 2M14 11l.4 2M18 11l.4 2M2 4l20.56-4.1A2 2 0 0 1 22 4H2z"></path>
                <path d="M2 10h20a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2z"></path>
            </svg>
            <span class="cart-fab-count" id="cartFabCount"><?= array_sum(array_column($cartItems, 'quantity')) ?></span>
        </a>

    <script>
        const cartData = window.cartItemsData || [];
        const currency = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
        const cartBackLink = document.getElementById('cartBackLink');
        if (cartBackLink) {
            cartBackLink.addEventListener('click', event => {
                if (window.history.length > 1) {
                    event.preventDefault();
                    window.history.back();
                }
            });
        }
        const minimumFreeDeliverySubtotal =
            Number(window.cartDeliveryPricing.minimum_free_delivery_subtotal);
        const deliveryFeeBelowMinimum =
            Number(window.cartDeliveryPricing.customer_delivery_fee_below_minimum);
        const cartItemElements = new Map();
        const quantitySyncs = new Map();
        let selectedDeliveryAddress = window.cartDeliveryAddress;
        let deliveryLocation = selectedDeliveryAddress
            && selectedDeliveryAddress.latitude !== null
            && selectedDeliveryAddress.longitude !== null
            && Number.isFinite(Number(selectedDeliveryAddress.latitude))
            && Number.isFinite(Number(selectedDeliveryAddress.longitude))
            ? {
                lat: Number(selectedDeliveryAddress.latitude),
                lng: Number(selectedDeliveryAddress.longitude)
            }
            : null;
        let selectedDeliveryAddressId = selectedDeliveryAddress
            ? String(selectedDeliveryAddress.id)
            : '';
        let deliveryQuote = null;
        let optimizationRequestId = 0;
        let routeMap = null;
        let routePolyline = null;
        let routeMarkers = [];
        let routeInfoWindow = null;
        let routeMarkerLibrary = null;
        let mapsPromise = null;

        const cartLocationLink = document.querySelector('[data-location-link]');
        const cartLocationDialog = document.getElementById('cartLocationDialog');
        if (cartLocationLink && cartLocationDialog) {
            cartLocationLink.addEventListener('click', event => {
                event.preventDefault();
                cartLocationDialog.showModal();
            });
        }
        const closeCartLocationDialog = document.getElementById('closeCartLocationDialog');
        if (closeCartLocationDialog && cartLocationDialog) {
            closeCartLocationDialog.addEventListener('click', () => cartLocationDialog.close());
        }

        const userMenuToggle = document.getElementById('userMenuToggle');
        const userMenu = document.getElementById('userMenu');
        if (userMenuToggle && userMenu) {
            const closeUserMenu = () => {
                userMenu.classList.remove('is-open');
                userMenuToggle.setAttribute('aria-expanded', 'false');
                userMenuToggle.setAttribute('aria-label', 'Open account menu');
            };
            userMenuToggle.addEventListener('click', () => {
                const isOpen = userMenu.classList.toggle('is-open');
                userMenuToggle.setAttribute('aria-expanded', String(isOpen));
                userMenuToggle.setAttribute('aria-label', isOpen ? 'Close account menu' : 'Open account menu');
            });
            document.addEventListener('click', event => {
                if (!userMenu.contains(event.target) && !userMenuToggle.contains(event.target)) {
                    closeUserMenu();
                }
            });
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape' && userMenu.classList.contains('is-open')) {
                    closeUserMenu();
                    userMenuToggle.focus();
                }
            });
        }

        function setAddressStatus(message, isError = false) {
            const status = document.getElementById('addressStatus');
            if (status) {
                status.textContent = message;
                status.style.color = isError ? '#dc2626' : '';
            }
            if (isError) setRouteStatus(message, true);
        }

        function getOffer(item, offerId) {
            return item.offers.find(offer => String(offer.product_id) === String(offerId)) || null;
        }

        function availableOffers(item) {
            return item.offers.filter(offer => offer.stock_quantity >= item.quantity);
        }

        function selectedOffer(item) {
            return item.current_offer || null;
        }

        function formatOfferLineTotal(item, offer) {
            const productTotal = Math.round(Number(offer.price) * item.quantity * 100) / 100;
            const packagingTotal = Math.round(Number(offer.packaging_charge || 0) * item.quantity * 100) / 100;
            const total = productTotal + packagingTotal;
            return packagingTotal > 0
                ? 'Products: ' + currency.format(productTotal)
                    + ' · Packaging: ' + currency.format(packagingTotal)
                    + ' · Total: ' + currency.format(total)
                : 'Line total: ' + currency.format(total);
        }

        function setSelectedOffer(item, offer, note) {
            const elements = cartItemElements.get(item.product_id);
            if (!elements) return;
            item.current_offer = offer;
            elements.select.value = offer ? String(offer.product_id) : '';
            const priceElement = elements.price || elements.article.querySelector('.unit-price');
            if (priceElement) {
                elements.price = priceElement;
                priceElement.textContent = offer ? offer.price.toFixed(2) : '—';
            } else {
                console.error('Cart item is missing its unit-price element:', item.product_id);
            }
            const packagingCharge = offer ? Number(offer.packaging_charge) || 0 : 0;
            elements.packaging.hidden = packagingCharge <= 0;
            elements.packaging.textContent = packagingCharge > 0
                ? 'Packaging: ' + currency.format(packagingCharge) + ' per unit'
                : '';
            if (elements.lineTotal) {
                elements.lineTotal.textContent = offer
                    ? formatOfferLineTotal(item, offer)
                    : 'No available offer for this quantity';
            }
            elements.note.textContent = note || '';
            elements.note.classList.toggle('self-delivery-note', Boolean(offer && offer.delivery_mode === 'self_delivery'));
        }

        function buildOfferOptions(item) {
            const elements = cartItemElements.get(item.product_id);
            if (!elements) return;
            const offers = availableOffers(item);
            elements.select.replaceChildren();

            if (offers.length === 0) {
                const option = document.createElement('option');
                option.value = '';
                option.textContent = 'No available store offer';
                elements.select.appendChild(option);
                elements.select.disabled = true;
                elements.note.textContent = 'No matching online store has enough stock for this quantity.';
                elements.note.classList.add('unavailable');
                setSelectedOffer(item, null, elements.note.textContent);
                return;
            }

            elements.select.disabled = false;
            elements.note.classList.remove('unavailable');
            offers.forEach(offer => {
                const option = document.createElement('option');
                option.value = String(offer.product_id);
                option.textContent = offer.shop_name + ' · ' + currency.format(offer.price)
                    + (Number(offer.packaging_charge) > 0
                        ? ' + ' + currency.format(offer.packaging_charge) + ' packaging/unit'
                        : '')
                    + (offer.delivery_mode === 'self_delivery' ? ' · Shop delivery' : ' · BuddyDukaan delivery');
                elements.select.appendChild(option);
            });
            const current = getOffer(item, item.selected_offer_id);
            if (current && offers.some(offer => offer.product_id === current.product_id)) {
                elements.select.value = String(current.product_id);
                item.current_offer = current;
            } else {
                item.current_offer = null;
            }
        }

        function updateSummary() {
            const quantityTotal = cartData.filter(item => !item.removed)
                .reduce((total, item) => total + item.quantity, 0);
            const itemCount = document.getElementById('cartItemCount');
            if (itemCount) itemCount.textContent = quantityTotal + ' item' + (quantityTotal === 1 ? '' : 's');
            const cartFabCount = document.getElementById('cartFabCount');
            if (cartFabCount) cartFabCount.textContent = quantityTotal;
            const confirmAddress = document.getElementById('confirmAddress');
            const proceedButton = document.getElementById('proceedToPay');
            const surchargeConfirmation = document.getElementById('surchargeConfirmation');
            const surchargeCheckbox = document.getElementById('confirmStoreSurcharge');
            const summarySubtotal = deliveryQuote
                ? Number(deliveryQuote.subtotal)
                : cartData.filter(item => !item.removed).reduce((total, item) => {
                    const offer = selectedOffer(item);
                    return total + (offer
                        ? Math.round((Number(offer.price) + Number(offer.packaging_charge || 0))
                            * item.quantity * 100) / 100
                        : 0);
                }, 0);
            const packagingCharges = deliveryQuote
                ? Number(deliveryQuote.packaging_charges || 0)
                : cartData.filter(item => !item.removed).reduce((total, item) => {
                    const offer = selectedOffer(item);
                    return total + (offer
                        ? Math.round(Number(offer.packaging_charge || 0) * item.quantity * 100) / 100
                        : 0);
                }, 0);
            const roundedSubtotal = Math.round(summarySubtotal * 100) / 100;
            const productSubtotal = Math.max(0, roundedSubtotal - packagingCharges);
            const qualifiesForFreeDelivery = roundedSubtotal >= minimumFreeDeliverySubtotal;
            const deliveryAmount = deliveryQuote
                ? Number(deliveryQuote.delivery_fee)
                : (qualifiesForFreeDelivery ? 0 : deliveryFeeBelowMinimum);
            document.getElementById('deliveryOriginal').hidden = !qualifiesForFreeDelivery;
            document.getElementById('deliveryTotal').textContent = qualifiesForFreeDelivery
                ? '(Free)'
                : currency.format(deliveryAmount);
            document.getElementById('deliveryHint').textContent = qualifiesForFreeDelivery
                ? ''
                : 'Free delivery on orders of ' + currency.format(minimumFreeDeliverySubtotal) + ' or more';
            const freeDeliveryNote = document.getElementById('freeDeliveryNote');
            freeDeliveryNote.hidden = qualifiesForFreeDelivery;
            freeDeliveryNote.textContent = qualifiesForFreeDelivery
                ? ''
                : 'Add ' + currency.format(
                    Math.round((minimumFreeDeliverySubtotal - roundedSubtotal) * 100) / 100
                )
                    + ' more in products to get free delivery.';
            let hasSurchargeToConfirm = false;
            document.getElementById('productSubtotal').textContent = currency.format(productSubtotal);
            document.getElementById('packagingChargesRow').hidden = packagingCharges <= 0;
            document.getElementById('packagingChargesTotal').textContent = currency.format(packagingCharges);
            if (deliveryQuote) {
                document.getElementById('handlingTotal').textContent = currency.format(deliveryQuote.handling_fee);
                document.getElementById('storeDeliveryTotal').textContent =
                    currency.format(deliveryQuote.store_delivery_fees);
                document.getElementById('storeDeliveryRow').hidden =
                    Number(deliveryQuote.store_delivery_fees) <= 0;
                document.getElementById('platformFee').textContent = currency.format(deliveryQuote.platform_fee);
                document.getElementById('orderTotal').textContent = currency.format(deliveryQuote.total);
                const surcharge = Number(deliveryQuote.selected_store_surcharge) || 0;
                const hasExplicitStoreSelection = (deliveryQuote.shops || [])
                    .some(shop => Boolean(shop.customer_selected));
                hasSurchargeToConfirm = hasExplicitStoreSelection && surcharge > 0;
                document.getElementById('storeSurchargeRow').hidden = !hasSurchargeToConfirm;
                document.getElementById('storeSurchargeTotal').textContent = currency.format(surcharge);
                surchargeConfirmation.hidden = !hasSurchargeToConfirm;
                if (!hasSurchargeToConfirm) surchargeCheckbox.checked = false;
                renderStoreBreakdown(deliveryQuote.shops || []);
                renderRoute(deliveryQuote);
            } else {
                document.getElementById('storeBreakdown').replaceChildren();
                document.getElementById('storeSurchargeRow').hidden = true;
                surchargeConfirmation.hidden = true;
                document.getElementById('routeStops').replaceChildren();
                clearRouteMap();
            }
            if (proceedButton) {
                proceedButton.disabled = !selectedDeliveryAddressId
                    || !confirmAddress
                    || !confirmAddress.checked
                    || !deliveryLocation
                    || !deliveryQuote
                    || (hasSurchargeToConfirm && !surchargeCheckbox.checked)
                    || quantityTotal === 0;
            }
        }

        function renderStoreBreakdown(shops) {
            const breakdown = document.getElementById('storeBreakdown');
            breakdown.replaceChildren();
            const platformShops = shops.filter(shop => shop.delivery_mode !== 'self_delivery');
            const selfDeliveryShops = shops.filter(shop => shop.delivery_mode === 'self_delivery');

            const appendSection = (label, sectionShops, isSelfDelivery) => {
                if (sectionShops.length === 0) return;
                const heading = document.createElement('div');
                heading.className = 'delivery-section-label';
                heading.textContent = label;
                breakdown.appendChild(heading);
                sectionShops.forEach((shop, index) => {
                const row = document.createElement('div');
                row.className = 'store-fee-row';
                const head = document.createElement('div');
                head.className = 'store-fee-head';
                const name = document.createElement('span');
                name.textContent = isSelfDelivery
                    ? shop.shop_name + ' · Shop delivery'
                    : 'Pickup ' + (shop.pickup_order || index + 1) + ': ' + shop.shop_name;
                const count = document.createElement('span');
                count.textContent = isSelfDelivery
                    ? currency.format(Number(shop.self_delivery_fee) || 0) + ' delivery'
                    : (shop.items || []).length + ' item'
                        + ((shop.items || []).length === 1 ? '' : 's');
                head.append(name, count);
                const detail = document.createElement('div');
                detail.className = 'store-items-detail';
                const itemsText = (shop.items || []).map(item =>
                    item.quantity + ' × ' + item.name
                ).join(', ');
                detail.textContent = itemsText;
                row.append(head, detail);
                if (isSelfDelivery) {
                    const note = document.createElement('div');
                    note.className = 'self-delivery-note';
                    note.textContent = shop.minimum_order_met
                        ? 'This shopkeeper will deliver the products. Contact the shopkeeper for delivery concerns.'
                        : 'Minimum order of ' + currency.format(Number(shop.minimum_order_amount) || 0)
                            + ' is not met for this shop-delivery section.';
                    row.appendChild(note);
                }
                breakdown.appendChild(row);
                });
            };

            appendSection('BuddyDukaan delivery', platformShops, false);
            appendSection('Shopkeeper delivery', selfDeliveryShops, true);
        }

        function setRouteStatus(message, isError = false) {
            const routeCard = document.querySelector('.route-card');
            if (!routeCard) {
                console.error('Unable to update delivery route: route section is missing.');
                return;
            }
            let status = routeCard.querySelector('#routeStatus');
            if (!status) {
                status = document.createElement('p');
                status.id = 'routeStatus';
                status.className = 'route-status';
                status.setAttribute('role', 'status');
                status.setAttribute('aria-live', 'polite');
                const routeMap = routeCard.querySelector('#cartRouteMap');
                if (routeMap) {
                    routeMap.before(status);
                } else {
                    routeCard.append(status);
                }
            }
            status.textContent = message;
            status.style.color = isError ? '#dc2626' : '';
        }

        function clearRouteMap() {
            if (routePolyline) {
                routePolyline.setMap(null);
                routePolyline = null;
            }
            routeMarkers.forEach(marker => {
                if (routeMarkerLibrary) {
                    marker.map = null;
                } else {
                    marker.setMap(null);
                }
            });
            routeMarkers = [];
            if (routeInfoWindow) routeInfoWindow.close();
        }

        function ensureGoogleMap() {
            if (routeMap) return Promise.resolve(routeMap);
            if (mapsPromise) return mapsPromise;
            if (!window.googleMapsApiKey) {
                return Promise.reject(new Error('Google Maps is not configured.'));
            }
            mapsPromise = new Promise((resolve, reject) => {
                window.cartGoogleMapsInitialized = async () => {
                    try {
                        const mapOptions = {
                        center: deliveryLocation || { lat: 20.5937, lng: 78.9629 },
                        zoom: 11,
                        mapTypeControl: false,
                        streetViewControl: false,
                        fullscreenControl: true
                        };
                        if (window.googleMapsMapId) {
                            mapOptions.mapId = window.googleMapsMapId;
                            routeMarkerLibrary = await google.maps.importLibrary('marker');
                        }
                        const mapElement = document.getElementById('cartRouteMap');
                        if (!mapElement) {
                            throw new Error('The delivery route map container is missing.');
                        }
                        routeMap = new google.maps.Map(mapElement, mapOptions);
                        routeInfoWindow = new google.maps.InfoWindow();
                        resolve(routeMap);
                    } catch (error) {
                        reject(error);
                    }
                };
                const script = document.createElement('script');
                const params = new URLSearchParams({
                    key: window.googleMapsApiKey,
                    callback: 'cartGoogleMapsInitialized',
                    libraries: 'geometry',
                    loading: 'async'
                });
                script.src = 'https://maps.googleapis.com/maps/api/js?' + params.toString();
                script.async = true;
                script.onerror = () => reject(new Error('Google Maps could not be loaded.'));
                document.head.appendChild(script);
            }).catch(error => {
                mapsPromise = null;
                throw error;
            });
            return mapsPromise;
        }

        function createRouteMarker({ position, title, label, destination = false }) {
            if (routeMarkerLibrary) {
                const pin = new routeMarkerLibrary.PinElement({
                    background: destination ? '#1b7542' : '#111111',
                    borderColor: '#ffffff',
                    glyphColor: '#ffffff',
                    glyphText: label || ''
                });
                const marker = new routeMarkerLibrary.AdvancedMarkerElement({
                    map: routeMap,
                    position,
                    title,
                    gmpClickable: !destination
                });
                marker.append(pin);
                return marker;
            }
            return new google.maps.Marker({
                map: routeMap,
                position,
                title,
                ...(label ? { label } : {}),
                ...(destination ? {
                    icon: {
                        path: google.maps.SymbolPath.CIRCLE,
                        scale: 7,
                        fillColor: '#1b7542',
                        fillOpacity: 1,
                        strokeColor: '#ffffff',
                        strokeWeight: 2
                    }
                } : {})
            });
        }

        function openShopInfo(shop, marker) {
            const content = document.createElement('div');
            const heading = document.createElement('strong');
            heading.textContent = shop.shop_name;
            content.appendChild(heading);
            const list = document.createElement('ul');
            (shop.items || []).forEach(item => {
                const row = document.createElement('li');
                row.textContent = item.quantity + ' × ' + item.name
                    + ' · ' + currency.format(item.line_total)
                    + (Number(item.packaging_line_total) > 0
                        ? ' (includes ' + currency.format(item.packaging_line_total) + ' packaging)'
                        : '');
                list.appendChild(row);
            });
            content.appendChild(list);
            routeInfoWindow.setContent(content);
            routeInfoWindow.open({ map: routeMap, anchor: marker });
        }

        async function renderRoute(quote) {
            const shops = (quote.shops || []).filter(shop => shop.delivery_mode !== 'self_delivery');
            const deliveryOrder = [...shops].reverse().map((shop, index) => ({
                ...shop,
                pickup_order: index + 1
            }));
            const stops = document.getElementById('routeStops');
            stops.replaceChildren();
            deliveryOrder.forEach(shop => {
                const row = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = shop.pickup_order + '. ' + shop.shop_name
                    + ' · ' + (shop.items || []).length + ' product'
                    + ((shop.items || []).length === 1 ? '' : 's');
                row.appendChild(button);
                stops.appendChild(row);
            });

            setRouteStatus('');
            try {
                await ensureGoogleMap();
                clearRouteMap();
                const bounds = new google.maps.LatLngBounds();
                const routePath = quote.delivery_route_polyline
                    && google.maps.geometry
                    && google.maps.geometry.encoding
                    ? google.maps.geometry.encoding.decodePath(quote.delivery_route_polyline)
                    : (quote.route_points || []).map(point => ({
                        lat: Number(point.latitude),
                        lng: Number(point.longitude)
                    }));
                if (routePath.length > 1) {
                    routePolyline = new google.maps.Polyline({
                        path: routePath,
                        geodesic: true,
                        strokeColor: quote.delivery_route_polyline ? '#111111' : '#6b7280',
                        strokeOpacity: 0.9,
                        strokeWeight: 5,
                        map: routeMap
                    });
                }
                deliveryOrder.forEach(shop => {
                    const position = {
                        lat: Number(shop.latitude),
                        lng: Number(shop.longitude)
                    };
                    const marker = createRouteMarker({
                        position,
                        label: String(shop.pickup_order),
                        title: shop.shop_name
                    });
                    const openInfo = () => openShopInfo(shop, marker);
                    if (routeMarkerLibrary) {
                        marker.addEventListener('gmp-click', openInfo);
                    } else {
                        marker.addListener('click', openInfo);
                    }
                    routeMarkers.push(marker);
                    bounds.extend(position);
                });
                if (deliveryLocation) {
                    const destinationMarker = createRouteMarker({
                        position: deliveryLocation,
                        title: 'Delivery address',
                        destination: true
                    });
                    routeMarkers.push(destinationMarker);
                    bounds.extend(deliveryLocation);
                }
                if (shops.length || deliveryLocation) routeMap.fitBounds(bounds);
                stops.querySelectorAll('button').forEach((button, index) => {
                    button.addEventListener('click', () => {
                        const marker = routeMarkers[index];
                        if (marker) openShopInfo(deliveryOrder[index], marker);
                    });
                });
            } catch (error) {
                console.error('Delivery route map rendering failed:', error);
                setRouteStatus(
                    'The pickup order was calculated, but the route map could not be displayed. Store order and products are still listed below.',
                    true
                );
            }
        }

        async function refreshOptimization() {
            const requestId = ++optimizationRequestId;
            deliveryQuote = null;
            updateSummary();
            if (!selectedDeliveryAddressId || !deliveryLocation) {
                setRouteStatus('Choose a saved address with a map location to calculate the route.');
                return false;
            }
            setRouteStatus('Calculating the best pickup route…');
            try {
                const response = await fetch('/cust/cart-optimization-preview.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        address_id: Number(selectedDeliveryAddressId),
                        csrf_token: window.cartOrderRequest.csrf_token
                    })
                });
                const result = await response.json();
                if (requestId !== optimizationRequestId) return false;
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'The delivery plan could not be calculated.');
                }
                deliveryQuote = result;
                result.offers.forEach(offer => {
                    const item = cartData.find(candidate => candidate.product_id === Number(offer.cart_product_id));
                    if (!item) return;
                    item.selected_offer_id = Number(offer.product_id);
                    item.customer_selected_shop_id = offer.customer_selected
                        ? Number(offer.shop_id)
                        : item.customer_selected_shop_id;
                    setSelectedOffer(item, getOffer(item, offer.product_id), offer.customer_selected
                        ? (offer.delivery_mode === 'self_delivery'
                            ? 'Shopkeeper will deliver this product. Contact the shopkeeper for any concern.'
                            : 'Your requested store · ' + offer.shop_name)
                        : 'App recommendation · ' + offer.shop_name);
                    const elements = cartItemElements.get(item.product_id);
                    if (!elements) {
                        console.error('Cart item display elements are missing:', item.product_id);
                        return;
                    }
                    elements.preferenceButton.hidden = !item.customer_selected_shop_id;
                    elements.note.classList.remove('unavailable');
                });
                const surchargeCheckbox = document.getElementById('confirmStoreSurcharge');
                if (Number(result.selected_store_surcharge) > 0) surchargeCheckbox.checked = false;
                updateSummary();
                if (result.route_warning) {
                    setAddressStatus(result.route_warning + ' Review the estimated plan and confirm your address.', true);
                }
                return true;
            } catch (error) {
                if (requestId !== optimizationRequestId) return false;
                console.error('Delivery route optimization failed:', error);
                deliveryQuote = null;
                updateSummary();
                setAddressStatus(error.message || 'The delivery plan could not be calculated.', true);
                return false;
            }
        }

        async function saveStorePreference(item, offer, selected) {
            const response = await fetch('/dukaan/api/customer-catalog.php?action=set_cart_offer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    product_id: item.product_id,
                    offer_product_id: offer.product_id,
                    customer_selected: selected,
                    csrf_token: window.cartOrderRequest.csrf_token
                })
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Could not save the requested store.');
            }
            item.selected_offer_id = Number(result.selected_offer_product_id);
            item.customer_selected_shop_id = result.customer_selected_shop_id;
        }

        async function clearStorePreference(item) {
            const response = await fetch('/dukaan/api/customer-catalog.php?action=clear_cart_offer_preference', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    product_id: item.product_id,
                    csrf_token: window.cartOrderRequest.csrf_token
                })
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Could not clear the requested store.');
            }
            item.selected_offer_id = null;
            item.customer_selected_shop_id = null;
        }

        async function updateCartCount() {
            try {
                const response = await fetch('/dukaan/api/customer-catalog.php?action=cart_count');
                const result = await response.json();
                if (result.success) {
                    const count = Number(result.count) || 0;
                    const cartFabCount = document.getElementById('cartFabCount');
                    const cartCount = document.getElementById('cartCount');
                    if (cartFabCount) cartFabCount.textContent = count;
                    if (cartCount) cartCount.textContent = count;
                }
            } catch (error) {
                console.error('Cart count update failed:', error);
            }
        }

        cartData.forEach(item => {
            const article = document.querySelector('.cart-item[data-product-id="' + item.product_id + '"]');
            if (!article) return;
            cartItemElements.set(item.product_id, {
                article,
                select: article.querySelector('.store-offer-select'),
                price: article.querySelector('.unit-price'),
                lineTotal: article.querySelector('.cart-line-total'),
                packaging: article.querySelector('.cart-packaging'),
                note: article.querySelector('.offer-note'),
                preferenceButton: article.querySelector('.offer-preference')
            });
            buildOfferOptions(item);
            const elements = cartItemElements.get(item.product_id);
            elements.select.addEventListener('change', async () => {
                const offer = getOffer(item, elements.select.value);
                if (!offer) return;
                elements.select.disabled = true;
                try {
                    await saveStorePreference(item, offer, true);
                    elements.preferenceButton.hidden = false;
                    elements.note.textContent = offer.delivery_mode === 'self_delivery'
                        ? 'Shopkeeper will deliver this product. Contact the shopkeeper for any concern.'
                        : 'Requested store · ' + offer.shop_name;
                    elements.note.classList.toggle('self-delivery-note', offer.delivery_mode === 'self_delivery');
                    await refreshOptimization();
                } catch (error) {
                    setAddressStatus(error.message || 'Could not save your store preference.', true);
                } finally {
                    elements.select.disabled = false;
                }
            });
            elements.preferenceButton.hidden = !item.customer_selected_shop_id;
            elements.preferenceButton.addEventListener('click', async () => {
                elements.preferenceButton.disabled = true;
                try {
                    await clearStorePreference(item);
                    elements.preferenceButton.hidden = true;
                    await refreshOptimization();
                } catch (error) {
                    setAddressStatus(error.message || 'Could not restore the app recommendation.', true);
                } finally {
                    elements.preferenceButton.disabled = false;
                }
            });

            const decreaseButton = article.querySelector('.decrease-btn');
            const increaseButton = article.querySelector('.increase-btn');
            const quantityValue = article.querySelector('.quantity-value');
            const removeButton = article.querySelector('.remove-btn');
            function renderQuantity() {
                quantityValue.textContent = String(item.quantity);
                decreaseButton.disabled = item.quantity <= 1;
                increaseButton.disabled = item.quantity >= Number(article.dataset.stock);
            }

            async function synchronizeQuantity(syncState) {
                let errorMessage = '';
                try {
                    while (syncState.confirmedQuantity !== item.quantity) {
                        const targetQuantity = item.quantity;
                        const response = await fetch('/dukaan/api/customer-catalog.php?action=update_cart', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: JSON.stringify({ product_id: item.product_id, quantity: targetQuantity })
                        });
                        const result = await response.json();
                        if (!response.ok || !result.success) {
                            throw new Error(result.message || 'Failed to update quantity.');
                        }
                        syncState.confirmedQuantity = targetQuantity;
                    }
                } catch (error) {
                    console.error('Update quantity failed:', error);
                    errorMessage = error.message || 'Failed to update quantity.';
                    item.quantity = syncState.confirmedQuantity;
                    renderQuantity();
                    updateSummary();
                } finally {
                    quantitySyncs.delete(item.product_id);
                    removeButton.disabled = false;
                }

                buildOfferOptions(item);
                updateSummary();
                await refreshOptimization();
                if (errorMessage) setAddressStatus(errorMessage, true);
            }

            function updateQuantity(newQuantity) {
                const stock = Number(article.dataset.stock);
                const targetQuantity = Math.max(1, Math.min(
                    Number.isFinite(stock) ? stock : 1,
                    Math.trunc(Number(newQuantity) || 1)
                ));
                if (targetQuantity === item.quantity) return;

                const confirmedQuantity = item.quantity;
                item.quantity = targetQuantity;
                renderQuantity();
                optimizationRequestId += 1;
                deliveryQuote = null;
                updateSummary();

                let syncState = quantitySyncs.get(item.product_id);
                if (!syncState) {
                    syncState = { confirmedQuantity };
                    quantitySyncs.set(item.product_id, syncState);
                    removeButton.disabled = true;
                    synchronizeQuantity(syncState);
                }
            }
            decreaseButton.addEventListener('click', () => {
                if (item.quantity > 1) updateQuantity(item.quantity - 1);
            });
            increaseButton.addEventListener('click', () => {
                if (item.quantity < Number(article.dataset.stock)) updateQuantity(item.quantity + 1);
            });
            removeButton.addEventListener('click', async () => {
                if (!confirm('Remove this item from your cart?')) return;
                removeButton.disabled = true;
                try {
                    const response = await fetch('/dukaan/api/customer-catalog.php?action=remove_from_cart', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ product_id: item.product_id })
                    });
                    const result = await response.json();
                    if (!result.success) {
                        alert(result.message || 'Failed to remove item');
                        return;
                    }
                    item.removed = true;
                    article.remove();
                    await updateCartCount();
                    if (cartData.every(cartItem => cartItem.removed)) {
                        location.reload();
                        return;
                    }
                    await refreshOptimization();
                } catch (error) {
                    console.error('Remove item failed:', error);
                    alert('Failed to remove item');
                } finally {
                    removeButton.disabled = false;
                }
            });
        });

        const confirmAddress = document.getElementById('confirmAddress');
        if (confirmAddress) {
            const proceedButton = document.getElementById('proceedToPay');
            const paymentStatus = document.getElementById('paymentStatus');

            confirmAddress.addEventListener('change', updateSummary);
            document.getElementById('confirmStoreSurcharge').addEventListener('change', updateSummary);
            proceedButton.addEventListener('click', async () => {
                if (proceedButton.disabled) return;
                proceedButton.disabled = true;
                proceedButton.textContent = 'Placing order…';
                paymentStatus.textContent = 'Placing your order. No payment will be collected.';
                const enableDeliveryNotifications = document.getElementById('enableDeliveryNotifications');
                const pushRequest = enableDeliveryNotifications.checked
                    && window.customerPushNotifications
                    ? window.customerPushNotifications.requestPermissionAndSubscribe()
                    : Promise.resolve(false);
                try {
                    const response = await fetch('/cust/place-order.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            address_id: Number(selectedDeliveryAddressId),
                            csrf_token: window.cartOrderRequest.csrf_token,
                            checkout_token: window.cartOrderRequest.checkout_token,
                            quote_id: deliveryQuote.quote_id,
                            surcharge_accepted: document.getElementById('confirmStoreSurcharge').checked
                        })
                    });
                    const responseText = await response.text();
                    let result;
                    try {
                        result = JSON.parse(responseText);
                    } catch {
                        throw new Error(
                            'The order service returned an invalid response (HTTP '
                            + response.status
                            + '). Check your order history before trying again.'
                        );
                    }
                    if (!response.ok || !result.success) {
                        const message = result.message || 'Your order could not be placed. Please try again.';
                        throw new Error(result.diagnostic ? message + ' (' + result.diagnostic + ')' : message);
                    }
                    await pushRequest;
                    window.location.href = '/cust/order-confirmation.php?reference='
                        + encodeURIComponent(result.order_reference);
                } catch (error) {
                    paymentStatus.textContent = error.message || 'Your order could not be placed. Please try again.';
                    proceedButton.textContent = 'Proceed to Pay';
                    await refreshOptimization();
                    updateSummary();
                }
            });
            if (selectedDeliveryAddressId && deliveryLocation) {
                refreshOptimization();
            } else if (selectedDeliveryAddressId) {
                setAddressStatus('This address has no map coordinates. Update it in Saved Addresses.', true);
                updateSummary();
            }
        } else {
            if (cartData.length > 0) updateSummary();
        }

        const cartLocationForm = document.getElementById('cartLocationForm');
        if (cartLocationForm) {
            const addressSelect = document.getElementById('cartDeliveryAddress');
            const locationStatus = document.getElementById('cartLocationStatus');
            const saveLocationButton = document.getElementById('saveCartLocation');
            cartLocationForm.addEventListener('submit', async event => {
                event.preventDefault();
                const selectedOption = addressSelect.options[addressSelect.selectedIndex];
                if (!selectedOption) {
                    locationStatus.textContent = 'Choose a saved address.';
                    return;
                }

                const addressId = Number(selectedOption.value);
                if (String(addressId) === selectedDeliveryAddressId) {
                    cartLocationDialog.close();
                    return;
                }

                locationStatus.textContent = 'Updating your default delivery address…';
                saveLocationButton.disabled = true;
                try {
                    const response = await fetch('/dukaan/api/customer-address.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            address_id: addressId,
                            csrf_token: window.cartOrderRequest.csrf_token
                        })
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'Could not change your default delivery address.');
                    }

                    selectedDeliveryAddress = {
                        id: addressId,
                        latitude: selectedOption.dataset.latitude === ''
                            ? null
                            : Number(selectedOption.dataset.latitude),
                        longitude: selectedOption.dataset.longitude === ''
                            ? null
                            : Number(selectedOption.dataset.longitude)
                    };
                    Array.from(addressSelect.options).forEach(option => {
                        option.textContent = option.dataset.addressLabel
                            + (Number(option.value) === addressId ? ' (Default)' : '');
                    });
                    window.cartDeliveryAddress = selectedDeliveryAddress;
                    selectedDeliveryAddressId = String(addressId);
                    deliveryLocation = selectedDeliveryAddress.latitude !== null
                        && selectedDeliveryAddress.longitude !== null
                        && Number.isFinite(selectedDeliveryAddress.latitude)
                        && Number.isFinite(selectedDeliveryAddress.longitude)
                        ? {
                            lat: selectedDeliveryAddress.latitude,
                            lng: selectedDeliveryAddress.longitude
                        }
                        : null;
                    if (confirmAddress) confirmAddress.checked = false;
                    const paymentStatus = document.getElementById('paymentStatus');
                    if (paymentStatus) paymentStatus.textContent = '';
                    document.dispatchEvent(new CustomEvent('customer-default-address-changed', {
                        detail: { label: selectedOption.dataset.addressLabel || '' }
                    }));

                    cartLocationDialog.close();
                    if (cartData.length > 0 && deliveryLocation) {
                        await refreshOptimization();
                    } else if (cartData.length > 0) {
                        setAddressStatus('This address has no map coordinates. Update it in Saved Addresses.', true);
                        updateSummary();
                    }
                } catch (error) {
                    locationStatus.textContent = error.message
                        || 'Could not change your default delivery address.';
                } finally {
                    saveLocationButton.disabled = false;
                }
            });
        }
    </script>
</body>
</html>