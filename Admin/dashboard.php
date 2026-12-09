<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$auth = new AdminAuth();
$auth->requirePermission('admin.dashboard.view');
$user = $auth->currentUser();

$statistics = null;
$statisticsError = '';
try {
    $statistics = Database::getConnection()->query(
        "SELECT
            (SELECT COUNT(*) FROM shops) AS shops_total,
            (SELECT COUNT(*) FROM shops WHERE is_active IS TRUE) AS shops_active,
            (SELECT COUNT(*) FROM shops WHERE is_active IS NOT TRUE) AS shops_inactive,
            (SELECT COUNT(*) FROM delivery_persons) AS delivery_agents_total,
            (SELECT COUNT(*) FROM customers) AS customers_total,
            (SELECT COUNT(*) FROM delivery_tracking_sessions WHERE status = 'delivered') AS delivered_orders_total"
    )->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Admin dashboard statistics failed to load: ' . $exception->getMessage());
    $statisticsError = 'Dashboard statistics could not be loaded. Check the application error log.';
}

adminLayoutStart($auth, 'Dashboard');
?>
<section class="card">
    <h1>Admin dashboard</h1>
    <p>Signed in as <?= AdminAuth::escape($user['full_name']) ?>. Your role controls what you can do in the portal.</p>
</section>
<?php if ($statisticsError !== ''): ?>
    <div class="notice error" role="alert"><?= AdminAuth::escape($statisticsError) ?></div>
<?php elseif (is_array($statistics)): ?>
    <section class="dashboard-stats" aria-label="Platform statistics">
        <a class="card dashboard-stat" href="analysis-report.php?report=shopkeepers">
            <span class="dashboard-stat-label">Shops onboarded</span>
            <strong class="dashboard-stat-value"><?= number_format((int)$statistics['shops_total']) ?></strong>
            <span class="dashboard-stat-detail">
                Active <?= number_format((int)$statistics['shops_active']) ?>
                · Inactive <?= number_format((int)$statistics['shops_inactive']) ?>
            </span>
            <span class="dashboard-stat-action">Shopkeeper analysis →</span>
        </a>
        <a class="card dashboard-stat" href="analysis-report.php?report=delivery-agents">
            <span class="dashboard-stat-label">Registered delivery agents</span>
            <strong class="dashboard-stat-value"><?= number_format((int)$statistics['delivery_agents_total']) ?></strong>
            <span class="dashboard-stat-detail">All delivery agent accounts</span>
            <span class="dashboard-stat-action">Delivery agent analysis →</span>
        </a>
        <a class="card dashboard-stat" href="analysis-report.php?report=customers">
            <span class="dashboard-stat-label">Customers</span>
            <strong class="dashboard-stat-value"><?= number_format((int)$statistics['customers_total']) ?></strong>
            <span class="dashboard-stat-detail">Registered customer accounts</span>
            <span class="dashboard-stat-action">Customer analysis →</span>
        </a>
        <a class="card dashboard-stat" href="analysis-report.php?report=delivered-orders">
            <span class="dashboard-stat-label">Successfully delivered orders</span>
            <strong class="dashboard-stat-value"><?= number_format((int)$statistics['delivered_orders_total']) ?></strong>
            <span class="dashboard-stat-detail">Orders with completed delivery tracking</span>
            <span class="dashboard-stat-action">Order delivery analysis →</span>
        </a>
    </section>
<?php endif; ?>
<?php adminLayoutEnd(); ?>
