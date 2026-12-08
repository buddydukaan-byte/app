<?php
session_start();
require_once __DIR__ . '/../src/CustomerAuth.php';
require_once __DIR__ . '/../src/StoreSelectionCriteria.php';

if (empty($_SESSION['cust_order_csrf'])) {
    $_SESSION['cust_order_csrf'] = bin2hex(random_bytes(32));
}
$cartOrderRequest = [
    'csrf_token' => $_SESSION['cust_order_csrf'],
    'checkout_token' => bin2hex(random_bytes(32)),
];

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
$selectionConfig = StoreSelectionCriteria::get($pdo);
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
if ($selectedAddressId === null && $savedAddresses !== []) {
    $selectedAddressId = (int)$savedAddresses[0]['id'];
}
$statement = $pdo->prepare(
    'SELECT ci.product_id, ci.shop_id AS cart_shop_id, ci.selected_offer_product_id,
            ci.quantity,
            p.catalog_product_id, p.name, p.product_type, p.category, p.price,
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

$catalogIds = [];
foreach ($cartRows as $cartRow) {
    if (!empty($cartRow['catalog_product_id'])) {
        $catalogIds[] = (int)$cartRow['catalog_product_id'];
    }
}
$catalogIds = array_values(array_unique($catalogIds));

$offersByVariant = [];
if ($catalogIds !== []) {
    $placeholders = implode(', ', array_fill(0, count($catalogIds), '?'));
    $offerStatement = $pdo->prepare(
        "SELECT p.id AS product_id, p.catalog_product_id, p.product_type, p.price,
                p.unit, p.stock_quantity, s.id AS shop_id, s.name AS shop_name,
                s.latitude, s.longitude,
                s.delivery_fee, s.free_delivery_above, s.min_order_amount
         FROM products p
         JOIN shops s ON s.id = p.shop_id
         WHERE p.catalog_product_id IN ($placeholders)
           AND p.is_active = TRUE AND p.stock_quantity > 0
           AND s.is_active = TRUE AND s.is_online = TRUE
         ORDER BY p.id"
    );
    $offerStatement->execute($catalogIds);
    foreach ($offerStatement->fetchAll() as $offer) {
        $variantKey = (int)$offer['catalog_product_id'] . '|'
            . strtolower(trim((string)($offer['product_type'] ?? ''))) . '|'
            . strtolower(trim((string)($offer['unit'] ?? '')));
        $offer['latitude'] = $offer['latitude'] === null ? null : (float)$offer['latitude'];
        $offer['longitude'] = $offer['longitude'] === null ? null : (float)$offer['longitude'];
        $offer['price'] = (float)$offer['price'];
        $offer['delivery_fee'] = (float)$offer['delivery_fee'];
        $offer['free_delivery_above'] = (float)$offer['free_delivery_above'];
        $offer['min_order_amount'] = (float)$offer['min_order_amount'];
        $offer['stock_quantity'] = (int)$offer['stock_quantity'];
        $offer['product_id'] = (int)$offer['product_id'];
        $offer['shop_id'] = (int)$offer['shop_id'];
        $offersByVariant[$variantKey][] = $offer;
    }
}

$cartItems = [];
$subtotal = 0;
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

    $variantKey = (int)($cartRow['catalog_product_id'] ?? 0) . '|'
        . strtolower(trim((string)($cartRow['product_type'] ?? ''))) . '|'
        . strtolower(trim((string)($cartRow['unit'] ?? '')));
    $offers = [];
    foreach ($offersByVariant[$variantKey] ?? [] as $offer) {
        if ($offer['stock_quantity'] >= $cartRow['quantity']) {
            $offers[] = $offer;
        }
    }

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
            if ($offer['product_id'] === $cartRow['product_id']) {
                $selectedOfferId = $offer['product_id'];
                break;
            }
        }
    }
    if ($selectedOfferId === null && $offers !== []) {
        usort($offers, static function (array $left, array $right): int {
            $leftCost = $left['price'] + $left['delivery_fee'];
            $rightCost = $right['price'] + $right['delivery_fee'];
            return ($leftCost <=> $rightCost) ?: ($left['product_id'] <=> $right['product_id']);
        });
        $selectedOfferId = $offers[0]['product_id'];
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
        $lineSubtotal = $selectedOffer['price'] * $cartRow['quantity'];
        $subtotal += $lineSubtotal;
    }
    $cartQuantity += $cartRow['quantity'];
}

$deliveryTotal = $selectionConfig['settings']['standard_delivery_fee'];

$cartItemsJson = json_encode($cartItems, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
$selectionConfigJson = json_encode($selectionConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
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
        .user-menu {
            margin-left: auto;
            display: flex;
            align-items: center;
            gap: 16px;
        }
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

                /* Floating Cart Button (FAB) */
                .cart-fab {
                    position: fixed;
                    bottom: 24px;
                    right: 24px;
                    z-index: 100;
                    width: 56px;
                    height: 56px;
                    border-radius: 50%;
                    background: var(--green);
                    color: white;
                    border: none;
                    box-shadow: 0 4px 20px rgba(24, 122, 69, 0.4);
                    cursor: move;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    transition: transform .2s ease, box-shadow .2s ease, background .15s ease;
                    touch-action: none;
                    text-decoration: none;
                }
                .cart-fab:hover {
                    background: var(--green-dark);
                    transform: scale(1.05);
                    box-shadow: 0 6px 28px rgba(24, 122, 69, 0.5);
                }
                .cart-fab:active {
                    transform: scale(0.95);
                }
                .cart-fab.dragging {
                    transition: none;
                    z-index: 1000;
                }
                .cart-fab svg {
                    width: 24px;
                    height: 24px;
                    pointer-events: none;
                }
                .cart-fab-count {
                    position: absolute;
                    top: -2px;
                    right: -2px;
                    min-width: 20px;
                    height: 20px;
                    padding: 0 6px;
                    border-radius: 10px;
                    background: var(--orange);
                    color: white;
                    font-size: .7rem;
                    font-weight: 700;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    pointer-events: none;
                }

        main { max-width: 1240px; margin: 0 auto; padding: 32px 24px 64px; }

        .cart-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }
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
        .offer-panel { grid-column: 2 / 4; min-width: 0; }
        .offer-panel label { display: block; margin-bottom: 5px; color: var(--muted); font-size: .75rem; font-weight: 650; }
        .store-offer-select { width: 100%; min-height: 38px; padding: 7px 9px; border: 1px solid #cfd9d1; border-radius: 8px; background: white; color: var(--ink); }
        .offer-note { min-height: 17px; margin: 5px 0 0; color: var(--muted); font-size: .73rem; }
        .offer-note.unavailable { color: var(--red); }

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
        .store-fee-detail { color: var(--muted); margin-top: 5px; line-height: 1.45; }
        .minimum-note { color: #925600; }

        .delivery-card {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            overflow: hidden;
        }
        .delivery-card-heading { padding: 20px 22px 0; }
        .delivery-card-heading h2 { margin: 0; font-size: 1.12rem; }
        .delivery-card-heading p { color: var(--muted); margin: 6px 0 0; font-size: .83rem; line-height: 1.5; }
        .address-form { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 10px; padding: 18px 22px 20px; }
        .address-form label { grid-column: 1 / -1; font-weight: 700; font-size: .85rem; }
        .address-form select { grid-column: 1 / -1; width: 100%; max-width: 100%; min-width: 0; min-height: 42px; padding: 8px 10px; border: 1px solid #cfd9d1; border-radius: 9px; background: #fff; color: var(--ink); font-size: .72rem; text-overflow: ellipsis; white-space: nowrap; overflow: hidden; }
        .address-form option { font-size: .72rem; }
        .address-form select:focus, .store-offer-select:focus, button:focus-visible, a:focus-visible {
            outline: 3px solid rgba(24, 122, 69, .22); outline-offset: 2px; border-color: var(--green);
        }
        .address-status { grid-column: 1 / -1; min-height: 20px; margin: 0; color: var(--muted); font-size: .82rem; }
        .no-saved-addresses { padding: 18px 22px 20px; color: var(--muted); font-size: .88rem; line-height: 1.5; }
        .address-confirmation { margin: 0 22px 18px; padding: 12px 14px; border-radius: 10px; background: var(--green-soft); color: var(--green-dark); font-size: .84rem; line-height: 1.5; }
        .address-confirmation label { display: flex; align-items: flex-start; gap: 9px; cursor: pointer; }
        .address-confirmation input { margin-top: 3px; accent-color: var(--green); }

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
            .cart-fab { display: none; }
            .cart-item { grid-template-columns: 72px minmax(0, 1fr) auto; gap: 14px; padding: 18px; }
            .cart-item-image { width: 72px; height: 72px; }
        }
        @media (max-width: 640px) {
            .header-inner {
                min-height: 56px;
                padding: 10px 14px;
                gap: 10px;
            }
            .brand { gap: 8px; font-size: 1.05rem; }
            .brand-mark { width: 32px; height: 32px; border-radius: 10px; }
            .user-menu { gap: 8px; }
            .user-info { max-width: 130px; }
            .user-name, .user-phone { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .user-name { font-size: .8rem; }
            .user-phone { font-size: .7rem; }
            .user-menu .btn { padding: 7px 10px; font-size: .8rem; }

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
                grid-template-columns: 64px minmax(0, 1fr);
                grid-template-rows: auto auto;
                align-items: start;
                gap: 10px 12px;
                padding: 14px;
            }
            .cart-item-image {
                grid-column: 1;
                grid-row: 1 / 3;
                width: 64px;
                height: 64px;
                border-radius: 10px;
            }
            .cart-item-details { grid-column: 2; grid-row: 1; }
            .offer-panel { grid-column: 2; grid-row: 3; }
            .cart-item-name { font-size: .95rem; overflow-wrap: anywhere; }
            .cart-item-controls {
                grid-column: 2;
                grid-row: 2;
                flex-direction: row;
                justify-content: space-between;
                align-items: center;
                width: 100%;
                min-width: 0;
            }
            .quantity-control { gap: 0; }
            .quantity-btn { width: 40px; height: 40px; }
            .quantity-value { min-width: 34px; }
            .remove-btn { padding: 8px 4px; }

            .cart-summary { padding: 18px; border-radius: 14px; }
            .cart-summary h2 { margin-bottom: 16px; }
            .summary-row { font-size: .9rem; }
            .summary-row.total { font-size: 1.05rem; }
            .checkout-btn { padding: 13px 10px; }
            .empty-cart { padding: 44px 18px; }
            .empty-cart svg { width: 64px; height: 64px; }
            .continue-shopping { max-width: 100%; }
            .delivery-card-heading { padding: 17px 16px 0; }
            .address-form { grid-template-columns: 1fr; padding: 16px; }
            .address-form label, .address-status { grid-column: auto; }
            .address-confirmation { margin: 0 16px 16px; }
            .no-saved-addresses { padding: 16px; }
        }

        @media (max-width: 360px) {
            .header-inner { padding-right: 10px; padding-left: 10px; }
            .user-info { max-width: 76px; }
            main { padding-right: 10px; padding-left: 10px; }
            .cart-item { grid-template-columns: 56px minmax(0, 1fr); gap: 10px; padding: 12px; }
            .cart-item-image { width: 56px; height: 56px; }
            .quantity-btn { width: 36px; height: 38px; }
            .quantity-value { min-width: 30px; }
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
            <div class="user-menu">
                <div class="user-info">
                    <div class="user-name"><?= htmlspecialchars($customer['full_name'] ?? 'Customer') ?></div>
                    <div class="user-phone"><?= htmlspecialchars($customer['phone'] ?? '') ?></div>
                </div>
                <a href="/cust/logout.php" class="btn btn-secondary">Logout</a>
            </div>
        </div>
    </header>

    <main>
        <div class="cart-header">
            <div>
                <h1>Shopping Cart</h1>
                <p>Compare store prices, confirm your delivery address, and review the total.</p>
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
                                    <p class="cart-line-total"><?= $displayPrice === null ? 'No available offer for this quantity' : 'Line total: ' . '₹' . number_format($displayPrice * $item['quantity'], 2) ?></p>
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
                                    <p class="offer-note" aria-live="polite"></p>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <section class="delivery-card">
                        <div class="delivery-card-heading">
                            <h2>Delivery address</h2>
                            <p>Select a saved address and confirm it before placing your order.</p>
                        </div>
                        <?php if ($savedAddresses !== []): ?>
                            <div class="address-form" id="deliveryAddressForm">
                                <label for="deliveryAddress">Saved address</label>
                                <select id="deliveryAddress" name="delivery_address" required>
                                    <option value="">Choose a saved address</option>
                                    <?php foreach ($savedAddresses as $savedAddress): ?>
                                        <?php
                                        $addressOptionLabel = (string)$savedAddress['address_label']
                                            . ($savedAddress['is_default'] ? ' (Default)' : '');
                                        $addressDisplay = $addressOptionLabel . ' · ' . $savedAddress['display_address'];
                                        $addressOptionDisplay = function_exists('mb_strimwidth')
                                            ? mb_strimwidth($addressDisplay, 0, 42, '...', 'UTF-8')
                                            : $addressDisplay;
                                        if (!function_exists('mb_strimwidth')) {
                                            $addressCharacters = preg_split('//u', $addressDisplay, -1, PREG_SPLIT_NO_EMPTY);
                                            if (is_array($addressCharacters) && count($addressCharacters) > 42) {
                                                $addressOptionDisplay = implode('', array_slice($addressCharacters, 0, 39)) . '...';
                                            }
                                        }
                                        ?>
                                        <option
                                            value="<?= (int)$savedAddress['id'] ?>"
                                            data-address-label="<?= htmlspecialchars($addressDisplay, ENT_QUOTES, 'UTF-8') ?>"
                                            data-latitude="<?= $savedAddress['latitude'] === null ? '' : number_format($savedAddress['latitude'], 8, '.', '') ?>"
                                            data-longitude="<?= $savedAddress['longitude'] === null ? '' : number_format($savedAddress['longitude'], 8, '.', '') ?>"
                                            <?= (int)$savedAddress['id'] === $selectedAddressId ? 'selected' : '' ?>
                                        ><?= htmlspecialchars($addressOptionDisplay, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <a class="btn btn-secondary" href="/cust/addresses.php">Manage saved addresses</a>
                                <p class="address-status" id="addressStatus" role="status" aria-live="polite">Choose a saved address to compare nearby store offers.</p>
                            </div>
                            <div class="address-confirmation" id="addressConfirmation" hidden>
                                <label>
                                    <input type="checkbox" id="confirmAddress">
                                    <span>I confirm delivery to: <strong id="confirmedAddress"></strong></span>
                                </label>
                            </div>
                        <?php else: ?>
                            <div class="no-saved-addresses">
                                You don’t have a saved delivery address yet.
                                <a href="/cust/addresses.php">Add a saved address</a> to continue.
                            </div>
                        <?php endif; ?>
                    </section>
                </div>

                <aside class="cart-summary">
                    <h2>Order Summary</h2>
                    <div class="summary-row">
                        <span>Products</span>
                        <span id="productSubtotal">₹<?= number_format($subtotal, 2) ?></span>
                    </div>
                    <div class="summary-row">
                        <span>Handling / platform fee</span>
                        <span id="platformFee">₹<?= number_format($selectionConfig['settings']['platform_fee'], 2) ?></span>
                    </div>
                    <div class="summary-row">
                        <span>Delivery</span>
                        <span id="deliveryTotal">₹<?= number_format($deliveryTotal, 2) ?></span>
                    </div>
                    <div class="store-breakdown">
                        <h3>By store</h3>
                        <div id="storeBreakdown"></div>
                    </div>
                    <div class="summary-row total">
                        <span>Total</span>
                        <span id="orderTotal">₹<?= number_format($subtotal + $deliveryTotal + $selectionConfig['settings']['platform_fee'], 2) ?></span>
                    </div>
                    <button type="button" class="btn btn-primary checkout-btn" id="proceedToPay" disabled>Proceed to Pay</button>
                    <p class="checkout-note">For now, this places the order without collecting payment. Payment can be connected later.</p>
                    <p class="payment-status" id="paymentStatus" role="status" aria-live="polite"></p>
                </aside>
            </div>
        <?php endif; ?>
    </main>

    <script>
        window.cartItemsData = <?= $cartItemsJson ?>;
        window.cartSelectionConfig = <?= $selectionConfigJson ?>;
        window.cartOrderRequest = <?= json_encode($cartOrderRequest, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>;
    </script>

        <!-- Floating Cart Button (FAB) -->
        <a class="cart-fab" href="/cust/cart.php" id="cartFab" aria-label="Shopping Cart">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M3 3h2l.4 2M7 13h10l.4-2M11 15l.4-2M15 13l.4-2M19 13l.4-2M6 8l.4 2M10 11l.4 2M14 11l.4 2M18 11l.4 2M2 4l20.56-4.1A2 2 0 0 1 22 4H2z"></path>
                <path d="M2 10h20a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2z"></path>
            </svg>
            <span class="cart-fab-count" id="cartFabCount"><?= array_sum(array_column($cartItems, 'quantity')) ?></span>
        </a>

    <script>
        const cartData = window.cartItemsData || [];
        const selectionConfig = window.cartSelectionConfig || {};
        const selectionSettings = selectionConfig.settings || {};
        const criteriaWeights = selectionConfig.criteria_weights || {};
        const currency = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
        const cartItemElements = new Map();
        let deliveryLocation = null;
        let deliveryAddressLabel = '';
        let selectedDeliveryAddressId = '';

        function setAddressStatus(message, isError = false) {
            const status = document.getElementById('addressStatus');
            if (status) {
                status.textContent = message;
                status.style.color = isError ? '#dc2626' : '';
            }
        }

        function getOffer(item, offerId) {
            return item.offers.find(offer => String(offer.product_id) === String(offerId)) || null;
        }

        function availableOffers(item) {
            return item.offers.filter(offer => offer.stock_quantity >= item.quantity);
        }

        function selectedOffer(item) {
            const elements = cartItemElements.get(item.product_id);
            return elements ? getOffer(item, elements.select.value) : null;
        }

        function setSelectedOffer(item, offer, note) {
            const elements = cartItemElements.get(item.product_id);
            if (!elements) return;
            elements.select.value = offer ? String(offer.product_id) : '';
            elements.price.textContent = offer ? offer.price.toFixed(2) : '—';
            elements.note.textContent = note || '';
        }

        async function persistSelectedOffer(item, offer) {
            if (!offer) return false;
            try {
                const response = await fetch('/dukaan/api/customer-catalog.php?action=set_cart_offer', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        product_id: item.product_id,
                        offer_product_id: offer.product_id
                    })
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Could not save the selected store offer.');
                }
                item.selected_offer_id = offer.product_id;
                return true;
            } catch (error) {
                console.error('Could not save the selected cart offer:', error);
                setAddressStatus('The selected store offer could not be saved. Refresh the cart and try again.', true);
                return false;
            }
        }

        function buildOfferOptions(item, preserveSelection) {
            const elements = cartItemElements.get(item.product_id);
            if (!elements) return;
            const currentId = preserveSelection ? elements.select.value : '';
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
                option.textContent = offer.shop_name + ' · ' + currency.format(offer.price);
                elements.select.appendChild(option);
            });
            let offer = getOffer(item, currentId)
                || getOffer(item, item.selected_offer_id)
                || offers[0];
            if (!offers.some(candidate => candidate.product_id === offer.product_id)) {
                offer = offers[0];
            }
            const note = deliveryLocation
                ? 'Selected store offer for this address · ' + offer.shop_name
                : 'Saved store offer · ' + offer.shop_name;
            setSelectedOffer(item, offer, note);
        }

        function distanceKm(latitudeA, longitudeA, latitudeB, longitudeB) {
            const radians = degrees => degrees * Math.PI / 180;
            const deltaLatitude = radians(latitudeB - latitudeA);
            const deltaLongitude = radians(longitudeB - longitudeA);
            const value = Math.sin(deltaLatitude / 2) ** 2
                + Math.cos(radians(latitudeA)) * Math.cos(radians(latitudeB))
                * Math.sin(deltaLongitude / 2) ** 2;
            return 6371 * 2 * Math.atan2(Math.sqrt(value), Math.sqrt(1 - value));
        }

        function getStoreGroups() {
            const groups = new Map();
            cartData.filter(item => !item.removed).forEach(item => {
                const offer = selectedOffer(item);
                if (!offer) return;
                const key = String(offer.shop_id);
                if (!groups.has(key)) groups.set(key, { offer, subtotal: 0, quantity: 0 });
                const group = groups.get(key);
                group.subtotal += offer.price * item.quantity;
                group.quantity += item.quantity;
            });
            return Array.from(groups.values());
        }

        function estimatedBasketCost() {
            let productCost = 0;
            const knownDistances = [];
            cartData.filter(item => !item.removed).forEach(item => {
                const offer = selectedOffer(item);
                if (offer) productCost += offer.price * item.quantity;
                availableOffers(item).forEach(candidate => {
                    if (deliveryLocation && candidate.latitude !== null && candidate.latitude !== ''
                        && candidate.longitude !== null && candidate.longitude !== ''
                        && Number.isFinite(Number(candidate.latitude))
                        && Number.isFinite(Number(candidate.longitude))) {
                        knownDistances.push(distanceKm(
                            deliveryLocation.lat,
                            deliveryLocation.lng,
                            Number(candidate.latitude),
                            Number(candidate.longitude)
                        ));
                    }
                });
            });

            let deliveryCost = 0;
            let travelCost = 0;
            const unknownDistance = knownDistances.length ? Math.max(...knownDistances) : 0;
            getStoreGroups().forEach(group => {
                const freeDeliveryThreshold = Number(group.offer.free_delivery_above) || 0;
                if (freeDeliveryThreshold <= 0 || group.subtotal < freeDeliveryThreshold) {
                    deliveryCost += Number(group.offer.delivery_fee) || 0;
                }
                if (deliveryLocation) {
                    const hasCoordinates = group.offer.latitude !== null && group.offer.latitude !== ''
                        && group.offer.longitude !== null && group.offer.longitude !== ''
                        && Number.isFinite(Number(group.offer.latitude))
                        && Number.isFinite(Number(group.offer.longitude));
                    const distance = hasCoordinates
                        ? distanceKm(
                            deliveryLocation.lat,
                            deliveryLocation.lng,
                            Number(group.offer.latitude),
                            Number(group.offer.longitude)
                        )
                        : unknownDistance;
                    travelCost += distance * Number(selectionSettings.estimated_travel_cost_per_km || 0);
                }
            });

            const extraStoreCount = Math.max(0, getStoreGroups().length - 1);
            const consolidationCost = extraStoreCount * Number(selectionSettings.additional_store_cost || 0);
            return productCost * Number(criteriaWeights.product_price || 0) / 100
                + deliveryCost * Number(criteriaWeights.store_delivery_fee || 0) / 100
                + travelCost * Number(criteriaWeights.route_cost || 0) / 100
                + consolidationCost * Number(criteriaWeights.store_consolidation || 0) / 100;
        }

        async function selectBestOffers() {
            const items = cartData.filter(item => !item.removed && availableOffers(item).length > 0);
            let changed;
            do {
                changed = false;
                for (const item of items) {
                    const previousOffer = selectedOffer(item);
                    let bestOffer = previousOffer || availableOffers(item)[0];
                    let bestCost = estimatedBasketCost();
                    for (const candidate of availableOffers(item)) {
                        setSelectedOffer(item, candidate, 'Comparing estimated basket cost…');
                        const candidateCost = estimatedBasketCost();
                        if (candidateCost < bestCost - 0.000001) {
                            bestCost = candidateCost;
                            bestOffer = candidate;
                        }
                    }
                    setSelectedOffer(
                        item,
                        bestOffer,
                        (deliveryLocation ? 'Best estimated cost for this address · ' : 'Best estimated cost · ')
                            + bestOffer.shop_name
                    );
                    if (!previousOffer || previousOffer.product_id !== bestOffer.product_id) changed = true;
                }
            } while (changed);

            const saveResults = await Promise.all(items.map(item =>
                persistSelectedOffer(item, selectedOffer(item))
            ));
            const offersSaved = saveResults.every(Boolean);
            if (offersSaved) {
                setAddressStatus(
                    deliveryLocation
                        ? 'Best estimated-cost offers selected and saved for this address.'
                        : 'Best estimated-cost store offers selected and saved.',
                    false
                );
            }
            updateSummary();
            return offersSaved;
        }

        function isSharedDeliveryEligible(subtotal) {
            const selectedProducts = new Set(
                cartData.filter(item => !item.removed && selectedOffer(item)).map(item =>
                    String(item.catalog_product_id) + '|'
                    + String(item.product_type || '').trim().toLocaleLowerCase() + '|'
                    + String(item.unit || '').trim().toLocaleLowerCase()
                )
            );
            const minimumProducts = Number(selectionSettings.minimum_unique_products_for_shared_delivery) || 2;
            const minimumSubtotal = Number(selectionSettings.minimum_subtotal_for_shared_delivery) || 0;
            return selectedProducts.size >= minimumProducts
                || (minimumSubtotal > 0 && subtotal >= minimumSubtotal);
        }

        function updateSummary() {
            if (!document.getElementById('storeBreakdown')) return;
            let subtotal = 0;
            let quantityTotal = 0;
            let allItemsAvailable = true;
            cartData.filter(item => !item.removed).forEach(item => {
                const elements = cartItemElements.get(item.product_id);
                if (!elements) return;
                const offer = selectedOffer(item);
                quantityTotal += item.quantity;
                if (!offer) {
                    allItemsAvailable = false;
                    elements.lineTotal.textContent = 'No available offer for this quantity';
                    return;
                }
                const hasPickupCoordinates = offer.latitude !== null && offer.latitude !== ''
                    && offer.longitude !== null && offer.longitude !== ''
                    && Number.isFinite(Number(offer.latitude))
                    && Number.isFinite(Number(offer.longitude));
                if (!hasPickupCoordinates) {
                    allItemsAvailable = false;
                    elements.lineTotal.textContent = 'Pickup store needs map coordinates before delivery';
                    return;
                }
                const lineTotal = offer.price * item.quantity;
                subtotal += lineTotal;
                elements.lineTotal.textContent = 'Line total: ' + currency.format(lineTotal);
            });

            const breakdown = document.getElementById('storeBreakdown');
            if (breakdown) {
                breakdown.replaceChildren();
                const storeGroups = getStoreGroups();
                const standardDeliveryFee = Number(selectionSettings.standard_delivery_fee) || 0;
                const sharedDelivery = isSharedDeliveryEligible(subtotal);
                const eligibleSubtotal = storeGroups.reduce((total, group) => total + group.subtotal, 0);
                let allocatedDelivery = 0;
                storeGroups.forEach((group, index) => {
                    const threshold = Number(group.offer.free_delivery_above) || 0;
                    const freeDelivery = threshold > 0 && group.subtotal >= threshold;
                    let deliveryShare = 0;
                    if (sharedDelivery && eligibleSubtotal > 0) {
                        deliveryShare = index === storeGroups.length - 1
                            ? standardDeliveryFee - allocatedDelivery
                            : Math.round(standardDeliveryFee * group.subtotal / eligibleSubtotal * 100) / 100;
                        allocatedDelivery += deliveryShare;
                    }

                    const row = document.createElement('div');
                    row.className = 'store-fee-row';
                    const head = document.createElement('div');
                    head.className = 'store-fee-head';
                    const storeName = document.createElement('span');
                    storeName.textContent = group.offer.shop_name;
                    const feeAmount = document.createElement('span');
                    feeAmount.textContent = sharedDelivery ? currency.format(deliveryShare) : '—';
                    head.append(storeName, feeAmount);
                    const detail = document.createElement('div');
                    detail.className = 'store-fee-detail';
                    detail.textContent = 'Items: ' + currency.format(group.subtotal)
                        + (sharedDelivery
                            ? ' · Delivery share based on this store’s item subtotal'
                            : ' · Standard delivery is charged once; fee is not shared');
                    if (threshold > 0) {
                        detail.textContent += freeDelivery
                            ? ' · Store free-delivery threshold met'
                            : ' · Store free-delivery at ' + currency.format(threshold);
                    }
                    const minimum = Number(group.offer.min_order_amount) || 0;
                    if (minimum > 0 && group.subtotal < minimum) {
                        detail.classList.add('minimum-note');
                        detail.textContent += ' · Store minimum: ' + currency.format(minimum);
                    }
                    row.append(head, detail);
                    breakdown.appendChild(row);
                });

                const platformFee = Number(selectionSettings.platform_fee) || 0;
                document.getElementById('productSubtotal').textContent = currency.format(subtotal);
                document.getElementById('platformFee').textContent = currency.format(platformFee);
                document.getElementById('deliveryTotal').textContent = currency.format(standardDeliveryFee);
                document.getElementById('orderTotal').textContent = currency.format(subtotal + standardDeliveryFee + platformFee);
            }

            const itemCount = document.getElementById('cartItemCount');
            if (itemCount) itemCount.textContent = quantityTotal + ' item' + (quantityTotal === 1 ? '' : 's');
            const cartFabCount = document.getElementById('cartFabCount');
            if (cartFabCount) cartFabCount.textContent = quantityTotal;
            const confirmAddress = document.getElementById('confirmAddress');
            const proceedButton = document.getElementById('proceedToPay');
            if (proceedButton) {
                proceedButton.disabled = !selectedDeliveryAddressId
                    || !confirmAddress
                    || !confirmAddress.checked
                    || !deliveryLocation
                    || !allItemsAvailable
                    || quantityTotal === 0;
            }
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
                note: article.querySelector('.offer-note')
            });
            buildOfferOptions(item, false);
            const elements = cartItemElements.get(item.product_id);
            elements.select.addEventListener('change', async () => {
                const offer = selectedOffer(item);
                elements.price.textContent = offer ? offer.price.toFixed(2) : '—';
                elements.note.textContent = offer
                    ? 'Selected from ' + offer.shop_name
                    : 'No store selected';
                await persistSelectedOffer(item, offer);
                updateSummary();
            });

            const decreaseButton = article.querySelector('.decrease-btn');
            const increaseButton = article.querySelector('.increase-btn');
            const quantityValue = article.querySelector('.quantity-value');
            const removeButton = article.querySelector('.remove-btn');
            async function updateQuantity(newQuantity) {
                decreaseButton.disabled = true;
                increaseButton.disabled = true;
                try {
                    const response = await fetch('/dukaan/api/customer-catalog.php?action=update_cart', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ product_id: item.product_id, quantity: newQuantity })
                    });
                    const result = await response.json();
                    if (!result.success) {
                        alert(result.message || 'Failed to update quantity');
                        return;
                    }
                    item.quantity = newQuantity;
                    quantityValue.textContent = String(newQuantity);
                    decreaseButton.disabled = newQuantity <= 1;
                    increaseButton.disabled = newQuantity >= Number(article.dataset.stock);
                    buildOfferOptions(item, true);
                    await selectBestOffers();
                    await updateCartCount();
                } catch (error) {
                    console.error('Update quantity failed:', error);
                    alert('Failed to update quantity');
                } finally {
                    decreaseButton.disabled = item.quantity <= 1;
                    increaseButton.disabled = item.quantity >= Number(article.dataset.stock);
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
                    updateSummary();
                } catch (error) {
                    console.error('Remove item failed:', error);
                    alert('Failed to remove item');
                } finally {
                    removeButton.disabled = false;
                }
            });
        });

        updateSummary();

        const addressSelect = document.getElementById('deliveryAddress');
        if (addressSelect) {
            const confirmationBox = document.getElementById('addressConfirmation');
            const confirmAddress = document.getElementById('confirmAddress');
            const proceedButton = document.getElementById('proceedToPay');
            const paymentStatus = document.getElementById('paymentStatus');

            async function applySelectedAddress() {
                const selectedOption = addressSelect.options[addressSelect.selectedIndex];
                selectedDeliveryAddressId = addressSelect.value;
                deliveryLocation = null;
                deliveryAddressLabel = selectedOption ? selectedOption.dataset.addressLabel || '' : '';
                confirmationBox.hidden = !selectedDeliveryAddressId;
                confirmAddress.checked = false;
                paymentStatus.textContent = '';
                cartData.filter(item => !item.removed).forEach(item => buildOfferOptions(item, false));

                if (!selectedDeliveryAddressId || !selectedOption) {
                    deliveryAddressLabel = '';
                    if (await selectBestOffers()) {
                        setAddressStatus('Choose a saved address to compare offers.');
                    }
                    return;
                }

                document.getElementById('confirmedAddress').textContent = deliveryAddressLabel;
                const latitude = selectedOption.dataset.latitude;
                const longitude = selectedOption.dataset.longitude;
                if (latitude !== '' && longitude !== ''
                    && Number.isFinite(Number(latitude)) && Number.isFinite(Number(longitude))) {
                    deliveryLocation = { lat: Number(latitude), lng: Number(longitude) };
                    if (await selectBestOffers()) {
                        setAddressStatus('Best estimated-cost offers selected for this address. Confirm it to proceed.');
                    }
                } else {
                    if (await selectBestOffers()) {
                        setAddressStatus('This saved address has no coordinates, so offers cannot be ranked by distance. You can update it in Saved Addresses.');
                    }
                }
            }

            addressSelect.addEventListener('change', applySelectedAddress);
            confirmAddress.addEventListener('change', updateSummary);
            proceedButton.addEventListener('click', async () => {
                if (proceedButton.disabled) return;
                proceedButton.disabled = true;
                proceedButton.textContent = 'Placing order…';
                paymentStatus.textContent = 'Placing your order. No payment will be collected.';
                try {
                    const activeItems = cartData.filter(item => !item.removed);
                    const offerResults = await Promise.all(activeItems.map(item =>
                        persistSelectedOffer(item, selectedOffer(item))
                    ));
                    if (!offerResults.every(Boolean)) {
                        throw new Error('Your selected store offers could not be saved. Refresh the cart and try again.');
                    }

                    const response = await fetch('/cust/place-order.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            address_id: Number(selectedDeliveryAddressId),
                            csrf_token: window.cartOrderRequest.csrf_token,
                            checkout_token: window.cartOrderRequest.checkout_token
                        })
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) {
                        const message = result.message || 'Your order could not be placed. Please try again.';
                        throw new Error(result.diagnostic ? message + ' (' + result.diagnostic + ')' : message);
                    }
                    window.location.href = '/cust/order-confirmation.php?reference='
                        + encodeURIComponent(result.order_reference);
                } catch (error) {
                    paymentStatus.textContent = error.message || 'Your order could not be placed. Please try again.';
                    proceedButton.textContent = 'Proceed to Pay';
                    updateSummary();
                }
            });
            if (addressSelect.value) {
                applySelectedAddress();
            } else {
                selectBestOffers();
            }
        } else {
            selectBestOffers();
        }

                // Make floating cart button draggable
                function initDraggableCartFab() {
                    const cartFab = document.getElementById('cartFab');
                    if (!cartFab) return;

                    let isDragging = false;
                    let startX, startY;
                    let initialX, initialY;
                    let hasMoved = false;

                    // Load saved position from localStorage
                    const savedPos = localStorage.getItem('cartFabPosition');
                    if (savedPos) {
                        try {
                            const pos = JSON.parse(savedPos);
                            cartFab.style.right = 'auto';
                            cartFab.style.bottom = 'auto';
                            cartFab.style.left = pos.x + 'px';
                            cartFab.style.top = pos.y + 'px';
                        } catch (e) {
                            console.warn('Failed to parse saved cart position');
                        }
                    }

                    const onPointerDown = (e) => {
                        if (e.button !== 0 && e.type !== 'touchstart') return;
                
                        isDragging = true;
                        hasMoved = false;
                        cartFab.classList.add('dragging');
                
                        const rect = cartFab.getBoundingClientRect();
                        initialX = rect.left;
                        initialY = rect.top;
                
                        if (e.type === 'touchstart') {
                            startX = e.touches[0].clientX;
                            startY = e.touches[0].clientY;
                        } else {
                            startX = e.clientX;
                            startY = e.clientY;
                        }
                
                        e.preventDefault();
                    };

                    const onPointerMove = (e) => {
                        if (!isDragging) return;
                
                        let clientX, clientY;
                        if (e.type === 'touchmove') {
                            clientX = e.touches[0].clientX;
                            clientY = e.touches[0].clientY;
                        } else {
                            clientX = e.clientX;
                            clientY = e.clientY;
                        }
                
                        const deltaX = clientX - startX;
                        const deltaY = clientY - startY;
                
                        if (Math.abs(deltaX) > 5 || Math.abs(deltaY) > 5) {
                            hasMoved = true;
                        }
                
                        let newX = initialX + deltaX;
                        let newY = initialY + deltaY;
                
                        const fabRect = cartFab.getBoundingClientRect();
                        const maxX = window.innerWidth - fabRect.width;
                        const maxY = window.innerHeight - fabRect.height;
                
                        newX = Math.max(0, Math.min(newX, maxX));
                        newY = Math.max(0, Math.min(newY, maxY));
                
                        cartFab.style.right = 'auto';
                        cartFab.style.bottom = 'auto';
                        cartFab.style.left = newX + 'px';
                        cartFab.style.top = newY + 'px';
                    };

                    const onPointerUp = () => {
                        if (!isDragging) return;
                        isDragging = false;
                        cartFab.classList.remove('dragging');
                
                        if (hasMoved) {
                            const rect = cartFab.getBoundingClientRect();
                            localStorage.setItem('cartFabPosition', JSON.stringify({
                                x: rect.left,
                                y: rect.top
                            }));
                        }
                    };

                    cartFab.addEventListener('mousedown', onPointerDown);
                    document.addEventListener('mousemove', onPointerMove);
                    document.addEventListener('mouseup', onPointerUp);
            
                    cartFab.addEventListener('touchstart', onPointerDown, { passive: false });
                    document.addEventListener('touchmove', onPointerMove, { passive: false });
                    document.addEventListener('touchend', onPointerUp);
            
                    cartFab.addEventListener('click', (e) => {
                        if (hasMoved) {
                            e.preventDefault();
                            e.stopPropagation();
                        }
                    });
                }

                // Initialize draggable cart FAB
                initDraggableCartFab();
    </script>
</body>
</html>