<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$auth = new AdminAuth();
$auth->requirePermission('admin.dashboard.view');
$user = $auth->currentUser();
adminLayoutStart($auth, 'Dashboard');
?>
<section class="card">
    <h1>Admin dashboard</h1>
    <p>Signed in as <?= AdminAuth::escape($user['full_name']) ?>. Your role controls what you can do in the portal.</p>
</section>
<?php adminLayoutEnd(); ?>
