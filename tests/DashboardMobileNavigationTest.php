<?php

$dashboardPage = file_get_contents(__DIR__ . '/../cust/dashboard.php');
if ($dashboardPage === false) {
    throw new RuntimeException('Customer dashboard could not be read.');
}

foreach ([
    '@media (max-width: 640px)',
    '.user-menu > .user-info,',
    '.user-menu > .btn { display: none; }',
    '.account-menu { display: block; }',
    '<details class="account-menu">',
    'class="account-menu-toggle"',
    'href="/cust/cart.php" class="customer-cart-link"',
    'href="/cust/logout.php" class="btn btn-secondary">Logout</a>',
] as $requiredFragment) {
    if (!str_contains($dashboardPage, $requiredFragment)) {
        throw new RuntimeException('Dashboard mobile navigation fragment is missing: ' . $requiredFragment);
    }
}

if (str_contains($dashboardPage, 'grid-template-areas: "back brand" "user user"')) {
    throw new RuntimeException('Dashboard mobile navigation should fit in a single header row.');
}

echo "Dashboard mobile navigation test passed.\n";
