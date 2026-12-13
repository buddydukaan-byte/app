<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();
$destination = empty($_SESSION['user_id']) ? 'login.php' : 'Dashboard.php';
header('Location: ' . $destination);
exit;
