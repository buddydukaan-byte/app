<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$auth = new AdminAuth();
$auth->requirePermission('admin.dashboard.view');

$reports = [
    'shopkeepers' => 'Shopkeeper analysis report',
    'delivery-agents' => 'Delivery agent analysis report',
    'customers' => 'Customer analysis report',
    'delivered-orders' => 'Order delivery analysis report',
];
$reportKey = $_GET['report'] ?? '';
$isNotFound = !is_string($reportKey) || !isset($reports[$reportKey]);
$reportTitle = $isNotFound ? 'Report not found' : $reports[$reportKey];
if ($isNotFound) {
    http_response_code(404);
}

adminLayoutStart($auth, $reportTitle);
?>
<section class="card">
    <p><a class="button secondary" href="dashboard.php">Back to dashboard</a></p>
    <h1><?= AdminAuth::escape($reportTitle) ?></h1>
    <?php if ($isNotFound): ?>
        <p>This report page does not exist.</p>
    <?php else: ?>
        <p class="muted">This is the placeholder for the detailed report. Report analysis and visualizations can be added here.</p>
    <?php endif; ?>
</section>
<?php adminLayoutEnd(); ?>
