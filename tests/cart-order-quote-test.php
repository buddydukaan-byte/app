<?php

require_once __DIR__ . '/../src/CartOrderQuote.php';

$cart = [[
    'id' => 3,
    'product_id' => 14,
    'shop_id' => 2,
    'selected_offer_product_id' => 25,
    'quantity' => 1,
    'customer_selected_shop_id' => null,
]];
$fingerprint = CartOrderQuote::cartFingerprint($cart);
assert($fingerprint === CartOrderQuote::cartFingerprint($cart));

$changedQuantity = $cart;
$changedQuantity[0]['quantity'] = 2;
assert($fingerprint !== CartOrderQuote::cartFingerprint($changedQuantity));

$changedStorePreference = $cart;
$changedStorePreference[0]['customer_selected_shop_id'] = 8;
assert($fingerprint !== CartOrderQuote::cartFingerprint($changedStorePreference));

$changedOffer = $cart;
$changedOffer[0]['selected_offer_product_id'] = 26;
assert($fingerprint !== CartOrderQuote::cartFingerprint($changedOffer));

$settingsFingerprint = CartOrderQuote::settingsFingerprint(
    ['maximum_shops' => 3],
    ['platform_fee' => 0],
    ['product_price' => 100]
);
$legacySettingsFingerprint = hash('sha256', json_encode([
    'optimization' => ['maximum_shops' => 3],
    'checkout' => ['platform_fee' => 0],
    'criterion_weights' => ['product_price' => 100],
], JSON_THROW_ON_ERROR));
assert($settingsFingerprint !== $legacySettingsFingerprint);

$changedWeightsFingerprint = CartOrderQuote::settingsFingerprint(
    ['maximum_shops' => 3],
    ['platform_fee' => 0],
    ['product_price' => 80, 'route_cost' => 20]
);
assert($settingsFingerprint !== $changedWeightsFingerprint);

echo "Cart order quote checks passed.\n";
