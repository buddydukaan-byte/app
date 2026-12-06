<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.delivery_persons.view');
$canManageApplications = $adminAuth->hasPermission('admin.delivery_persons.manage');
$deliveryAuth = new DeliveryAuth();
$adminUser = $adminAuth->currentUser();

$errorMessage = '';
$successMessage = ($_GET['updated'] ?? '') === '1' ? 'Application review saved.' : '';
$applications = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$canManageApplications) {
    http_response_code(403);
    exit('You do not have permission to review delivery applications.');
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$adminAuth->verifyCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            throw new RuntimeException('This form expired. Reload the page and try again.');
        }
        $personId = filter_var($_POST['person_id'] ?? null, FILTER_VALIDATE_INT);
        $decision = $_POST['decision'] ?? '';
        if ($personId === false || !is_string($decision)) {
            throw new InvalidArgumentException('Choose a valid application and review decision.');
        }
        $deliveryAuth->reviewApplication(
            $personId,
            $decision,
            (int)$adminUser['id']
        );
        header('Location: delivery-persons.php?updated=1', true, 303);
        exit;
    }

    $applications = $deliveryAuth->pendingApplications();
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
    try {
        $applications = $deliveryAuth->pendingApplications();
    } catch (Throwable $loadException) {
        error_log('Delivery application list reload failed: ' . $loadException->getMessage());
    }
} catch (Throwable $exception) {
    error_log('Delivery application review failed: ' . $exception->getMessage());
    $errorMessage = http_response_code() === 403
        ? $exception->getMessage()
        : 'Could not load or review delivery applications. Check the application error log.';
    try {
        $applications = $deliveryAuth->pendingApplications();
    } catch (Throwable $loadException) {
        error_log('Delivery application list reload failed: ' . $loadException->getMessage());
    }
}

adminLayoutStart($adminAuth, 'Delivery applications');
?>
<section class="card">
    <h1>Delivery partner applications</h1>
    <p>Review applications after the applicant has verified their email. Approval enables delivery-portal sign-in.</p>

    <?php if ($errorMessage !== ''): ?>
        <div class="notice error" role="alert"><?= AdminAuth::escape($errorMessage) ?></div>
    <?php elseif ($successMessage !== ''): ?>
        <div class="notice" role="status"><?= AdminAuth::escape($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($applications === []): ?>
        <p class="muted">There are no applications waiting for review.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr><th>Name</th><th>Email</th><th>Phone</th><th>Applied</th><?php if ($canManageApplications): ?><th>Decision</th><?php endif; ?></tr>
                </thead>
                <tbody>
                    <?php foreach ($applications as $application): ?>
                        <tr>
                            <td><?= AdminAuth::escape($application['full_name']) ?></td>
                            <td><?= AdminAuth::escape($application['email']) ?></td>
                            <td><?= AdminAuth::escape($application['phone']) ?></td>
                            <td><?= AdminAuth::escape(date('Y-m-d H:i', strtotime($application['created_at']))) ?></td>
                            <?php if ($canManageApplications): ?>
                                <td>
                                    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;">
                                        <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($adminAuth->csrfToken()) ?>">
                                        <input type="hidden" name="person_id" value="<?= (int)$application['id'] ?>">
                                        <button type="submit" name="decision" value="approve">Approve</button>
                                        <button type="submit" name="decision" value="reject" class="danger">Reject</button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php adminLayoutEnd(); ?>
