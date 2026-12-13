<?php

require_once __DIR__ . '/../src/ShopOrderPolicy.php';

$settings = ShopOrderPolicy::validateSettings([
    'acceptance_deadline_minutes' => '5',
    'preparation_deadline_minutes' => '30',
]);
assert($settings === [
    'acceptance_deadline_minutes' => 5,
    'preparation_deadline_minutes' => 30,
]);

foreach ([
    ['acceptance_deadline_minutes' => 0, 'preparation_deadline_minutes' => 30],
    ['acceptance_deadline_minutes' => 121, 'preparation_deadline_minutes' => 30],
    ['acceptance_deadline_minutes' => 1.5, 'preparation_deadline_minutes' => 30],
    ['acceptance_deadline_minutes' => 5, 'preparation_deadline_minutes' => 481],
    ['acceptance_deadline_minutes' => 5, 'preparation_deadline_minutes' => 'invalid'],
] as $invalidSettings) {
    $rejected = false;
    try {
        ShopOrderPolicy::validateSettings($invalidSettings);
    } catch (InvalidArgumentException $exception) {
        $rejected = true;
    }
    assert($rejected);
}

echo "Shop order policy checks passed.\n";
