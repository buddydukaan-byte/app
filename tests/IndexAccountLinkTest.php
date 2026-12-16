<?php

$indexPage = file_get_contents(__DIR__ . '/../index.php');
if ($indexPage === false) {
    throw new RuntimeException('Homepage could not be read.');
}

if (!str_contains($indexPage, 'href="<?= $customerIsLoggedIn ?')
    || !str_contains($indexPage, "'/cust/dashboard.php' : '/cust/sign_in.php'")) {
    throw new RuntimeException('Homepage account link should reflect the current customer session on first render.');
}

if (!str_contains($indexPage, '$showDashboardBackLink = $customerIsLoggedIn && (($_GET[\'nearby\'] ?? \'\') === \'1\');')
    || !str_contains($indexPage, 'class="dashboard-back-link" href="/cust/dashboard.php"')) {
    throw new RuntimeException('Nearby stores should provide signed-in customers a back link to the dashboard.');
}

echo "Homepage account link test passed.\n";
