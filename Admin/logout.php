<?php
require_once __DIR__ . '/../src/AdminAuth.php';

AdminAuth::startSession();
$auth = new AdminAuth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(405);
    exit('Use the sign-out form to end your session.');
}
$user = $auth->currentUser();
if ($user) {
    error_log('Admin user signed out: ' . (int)$user['id']);
}
$auth->logout();
header('Location: index.php?action=login');
exit;
