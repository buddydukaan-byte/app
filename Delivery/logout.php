<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || !$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('This sign-out request is invalid. Return to the portal and try again.');
}

$auth->logout();
header('Location: index.php', true, 303);
exit;
