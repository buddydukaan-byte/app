<?php

require_once __DIR__ . '/../src/ShopSession.php';

$customerSessionName = session_name();
session_id(bin2hex(random_bytes(16)));
session_start();
$_SESSION['customer_id'] = 101;
$customerSessionId = session_id();
session_write_close();

session_id('');
ShopSession::start();
$shopSessionId = session_id();
if (session_name() === $customerSessionName || isset($_SESSION['customer_id'])) {
    throw new RuntimeException('The shopkeeper session must be separate from the customer session.');
}
$_SESSION['user_id'] = 202;
session_write_close();

session_name($customerSessionName);
session_id($customerSessionId);
session_start();
if ((int)($_SESSION['customer_id'] ?? 0) !== 101 || isset($_SESSION['user_id'])) {
    throw new RuntimeException('Shopkeeper session data affected the customer session.');
}
$_SESSION = [];
session_destroy();

session_name('BUDDYDUKAAN_SHOPSESSID');
session_id($shopSessionId);
session_start();
if ((int)($_SESSION['user_id'] ?? 0) !== 202 || isset($_SESSION['customer_id'])) {
    throw new RuntimeException('Customer session data affected the shopkeeper session.');
}
$_SESSION = [];
session_destroy();

echo "ShopSession test passed.\n";
