<?php
require_once __DIR__ . '/../src/AdminAuth.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.checkout_pricing.view');

header('Location: store-selection.php', true, 302);
exit;
