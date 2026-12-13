<?php

require_once __DIR__ . '/../src/ShopAvailability.php';

$activeStatus = [
    'is_active' => true,
    'is_online' => 't',
    'inbox_present' => true,
];
assert(ShopAvailability::isAvailable($activeStatus));
assert(!ShopAvailability::isAvailable(array_merge($activeStatus, ['is_active' => false])));
assert(!ShopAvailability::isAvailable(array_merge($activeStatus, ['is_online' => 'f'])));
assert(!ShopAvailability::isAvailable(array_merge($activeStatus, ['inbox_present' => false])));

$disabledMessage = ShopAvailability::statusMessage(array_merge($activeStatus, ['is_active' => false]));
assert(strpos($disabledMessage, 'support team of BuddyDukaan') !== false);
assert(ShopAvailability::presenceSql('s') === "s.order_inbox_last_seen_at >= NOW() - INTERVAL '45 seconds'");

$rejectedAlias = false;
try {
    ShopAvailability::presenceSql('s; DROP TABLE shops');
} catch (InvalidArgumentException $exception) {
    $rejectedAlias = true;
}
assert($rejectedAlias);

echo "Shop availability checks passed.\n";
