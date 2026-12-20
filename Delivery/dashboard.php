<?php
require_once __DIR__ . '/../src/DeliveryAuth.php';
require_once __DIR__ . '/_layout.php';
require_once __DIR__ . '/../Maps/TrackingService.php';
require_once __DIR__ . '/../Maps/_common.php';

DeliveryAuth::startSession();
$auth = new DeliveryAuth();
$person = $auth->currentUser();
if (!$person) {
    header('Location: index.php');
    exit;
}

$dashboardData = null;
$dashboardError = '';
$trackingCsrf = '';
try {
    $dashboardData = (new TrackingService())->dashboardDataForDriver((int)$person['id']);
    $trackingCsrf = mapsCsrfToken();
} catch (Throwable $exception) {
    error_log('Delivery dashboard data could not be loaded: ' . $exception->getMessage());
    http_response_code(503);
    $dashboardError = 'Your delivery information could not be loaded. Please try again later.';
}

deliveryPortalStart('Dashboard', $auth, $person);
?>
<style>
    .dashboard { max-width: 1040px; margin: 34px auto; padding: 0 18px; }
    .dashboard-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 20px; }
    .dashboard-heading h1 { margin-bottom: 6px; }
    .dashboard-heading p { margin: 0; }
    .eyebrow { margin: 0 0 7px !important; color: #647168; font-size: .75rem; font-weight: 750; letter-spacing: .08em; text-transform: uppercase; }
    .summary-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    .summary-card { padding: 18px; background: #fff; border: 1px solid #e1e9e2; border-radius: 14px; box-shadow: 0 8px 26px rgba(22, 50, 31, .05); }
    .summary-card span { display: block; color: #647168; font-size: .9rem; }
    .summary-card strong { display: block; margin-top: 5px; font-size: 1.65rem; }
    .assignment-list { display: grid; gap: 14px; }
    .assignment-card { padding: 20px; border: 1px solid #e1e9e2; border-radius: 12px; }
    .assignment-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 16px; }
    .assignment-actions .button { margin: 0; }
    .accept-button { border: 0; background: #187a45; color: #fff; }
    .accept-button:hover { background: #105d34; }
    .accept-button:disabled { opacity: .65; cursor: wait; }
    .accept-status { color: #647168; font-size: .82rem; }
    .assignment-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
    .assignment-heading h3 { margin: 0 0 5px; font-size: 1.05rem; }
    .assignment-heading p { margin: 0; font-size: .88rem; }
    .status-chip { display: inline-flex; padding: 6px 10px; border-radius: 999px; background: var(--primary-light); color: var(--primary-hover); font-size: .78rem; font-weight: 750; white-space: nowrap; }
    .assignment-details { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin: 18px 0; }
    .assignment-details strong { display: block; margin-bottom: 4px; font-size: .84rem; }
    .assignment-details span { color: #647168; font-size: .9rem; line-height: 1.5; overflow-wrap: anywhere; }
    .pickup-list { display: grid; gap: 8px; margin: 0 0 16px; padding: 0; list-style: none; }
    .pickup-list li { display: flex; align-items: flex-start; gap: 9px; color: #46564b; font-size: .88rem; line-height: 1.45; }
    .pickup-state { flex: 0 0 auto; min-width: 84px; color: #647168; font-size: .78rem; font-weight: 700; }
    .delivery-progress { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin: 16px 0; padding: 0; list-style: none; }
    .delivery-progress li { padding-top: 9px; border-top: 3px solid #e1e9e2; color: #647168; font-size: .75rem; }
    .delivery-progress li.is-complete, .delivery-progress li.is-current { border-color: var(--primary); color: var(--primary-hover); font-weight: 750; }
    .history-list { display: grid; gap: 0; }
    .history-item { display: flex; justify-content: space-between; gap: 16px; padding: 13px 0; border-bottom: 1px solid #e8eee9; }
    .history-item:last-child { border-bottom: 0; }
    .history-item strong, .history-item span { display: block; }
    .history-item span { margin-top: 4px; color: #647168; font-size: .86rem; line-height: 1.4; }
    .history-date { flex: 0 0 auto; text-align: right; }
    .history-feedback { flex: 1 1 220px; padding: 10px 12px; border: 1px solid #cfe5d5; border-radius: 10px; background: #effaf1; }
    .history-feedback strong { color: #17613a; font-size: .82rem; }
    .history-feedback span { margin-top: 5px; color: #35443a; white-space: pre-wrap; }
    .empty-state { padding: 18px; border: 1px dashed #cbd8cd; border-radius: 12px; color: #647168; }
    .empty-state p { margin: 0; }
    .dashboard .notice.error { margin: 0 0 18px; }
    @media (max-width: 640px) {
        .dashboard { margin-top: 22px; }
        .dashboard-heading { align-items: flex-start; flex-direction: column; }
        .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .summary-card { padding: 15px; }
        .assignment-details { grid-template-columns: 1fr; gap: 11px; }
        .assignment-heading { flex-direction: column; }
        .delivery-progress { gap: 5px; }
        .delivery-progress li { font-size: .68rem; }
        .history-item { flex-direction: column; gap: 5px; }
        .history-date { text-align: left; }
    }
</style>
<main class="dashboard">
        <header class="dashboard-heading">
            <div>
                <p class="eyebrow">Delivery partner dashboard</p>
                <h1>Welcome, <?= DeliveryAuth::escape($person['full_name']) ?></h1>
                <p>Active delivery account</p>
                <p class="muted"><?= DeliveryAuth::escape($person['email']) ?> | <?= DeliveryAuth::escape($person['phone']) ?></p>
            </div>
            <a class="button" href="tracking.php">Open delivery map</a>
        </header>

        <?php if ($dashboardError !== ''): ?>
            <section class="card" role="alert">
                <div class="notice error"><?= DeliveryAuth::escape($dashboardError) ?></div>
                <a class="button secondary" href="dashboard.php">Try again</a>
            </section>
        <?php else: ?>
            <section class="summary-grid" aria-label="Delivery summary">
                <div class="summary-card">
                    <span>Active assignments</span>
                    <strong><?= (int)$dashboardData['active_count'] ?></strong>
                </div>
                <div class="summary-card">
                    <span>Completed today</span>
                    <strong><?= (int)$dashboardData['completed_today'] ?></strong>
                </div>
                <div class="summary-card">
                    <span>Completed delivery payout due</span>
                    <strong>₹<?= number_format((float)$dashboardData['completed_payout_today'], 2) ?></strong>
                </div>
            </section>

            <section class="card" aria-labelledby="activeAssignmentsHeading">
                <h2 id="activeAssignmentsHeading">Active assignments</h2>
                <?php if ($dashboardData['active_assignments'] === []): ?>
                    <div class="empty-state">
                        <p>You have no active deliveries right now. New assignments will appear here.</p>
                    </div>
                <?php else: ?>
                    <div class="assignment-list">
                        <?php foreach ($dashboardData['active_assignments'] as $assignment): ?>
                            <?php
                            $statusLabels = [
                                'pending_partner_acceptance' => 'Waiting for your acceptance',
                                'assigned' => 'Pickup in progress',
                                'going_to_shop' => 'Going to shop',
                                'arrived_at_shop' => 'Arrived at shop',
                                'collecting' => 'Collecting order',
                                'picked_up' => 'Picked up',
                                'in_transit' => 'On the way',
                            ];
                            $statusSteps = [
                                'pending_partner_acceptance' => 0,
                                'assigned' => 0,
                                'going_to_shop' => 0,
                                'arrived_at_shop' => 0,
                                'collecting' => 0,
                                'picked_up' => 1,
                                'in_transit' => 2,
                                'delivered' => 3,
                            ];
                            $currentStep = $statusSteps[$assignment['status']] ?? 0;
                            $stops = $assignment['stops'] ?? [];
                            $completedStops = count(array_filter(
                                $stops,
                                static function (array $stop): bool {
                                    return $stop['status'] === 'completed';
                                }
                            ));
                            $nextPickupId = null;
                            foreach ($stops as $stop) {
                                if ($stop['status'] === 'pending') {
                                    $nextPickupId = (int)$stop['id'];
                                    break;
                                }
                            }
                            $assignedTimestamp = strtotime((string)$assignment['assigned_at']);
                            ?>
                            <article class="assignment-card" data-tracking-assignment="<?= (int)$assignment['id'] ?>">
                                <div class="assignment-heading">
                                    <div>
                                        <h3>Order <?= DeliveryAuth::escape($assignment['order_reference']) ?></h3>
                                        <p>Assigned <?= $assignedTimestamp === false ? 'recently' : DeliveryAuth::escape(date('M j, Y, g:i A', $assignedTimestamp)) ?></p>
                                    </div>
                                    <span class="status-chip"><?= DeliveryAuth::escape($statusLabels[$assignment['status']] ?? $assignment['status']) ?></span>
                                </div>

                                <ol class="delivery-progress" aria-label="Delivery progress">
                                    <?php foreach (['Assigned', 'Picked up', 'In transit', 'Delivered'] as $step => $label): ?>
                                        <?php $stepClass = $step < $currentStep ? 'is-complete' : ($step === $currentStep ? 'is-current' : ''); ?>
                                        <li class="<?= $stepClass ?>"><?= DeliveryAuth::escape($label) ?></li>
                                    <?php endforeach; ?>
                                </ol>

                                <div class="assignment-details">
                                    <div>
                                        <strong>Pickup stops</strong>
                                        <span><?= $completedStops ?> of <?= count($stops) ?> completed</span>
                                    </div>
                                    <div>
                                        <strong>Delivery destination</strong>
                                        <span><?= DeliveryAuth::escape($assignment['delivery_address']) ?></span>
                                    </div>
                                    <div>
                                        <strong>Estimated delivery payout</strong>
                                        <span>₹<?= number_format((float)($assignment['driver_payout'] ?? 0), 2) ?></span>
                                    </div>
                                </div>

                                <?php if ($stops !== []): ?>
                                    <ul class="pickup-list" aria-label="Pickup stop progress">
                                        <?php foreach ($stops as $stop): ?>
                                            <li>
                                                <span class="pickup-state"><?= $stop['status'] === 'completed' ? 'Completed' : ((int)$stop['id'] === $nextPickupId ? 'Next pickup' : 'Upcoming') ?></span>
                                                <span><?= DeliveryAuth::escape($stop['store_name']) ?> — <?= DeliveryAuth::escape($stop['store_address']) ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>

                                <div class="assignment-actions">
                                    <?php if ($assignment['status'] === 'pending_partner_acceptance'): ?>
                                        <button
                                            type="button"
                                            class="button accept-button"
                                            data-accept-delivery="<?= (int)$assignment['id'] ?>"
                                        >Accept delivery request</button>
                                    <?php else: ?>
                                        <a class="button" href="tracking.php">Continue delivery</a>
                                    <?php endif; ?>
                                    <span class="accept-status" role="status" aria-live="polite"></span>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="card" aria-labelledby="recentDeliveriesHeading">
                <h2 id="recentDeliveriesHeading">Recently completed</h2>
                <?php if ($dashboardData['recent_completed'] === []): ?>
                    <div class="empty-state">
                        <p>Completed deliveries will appear here after your first delivery.</p>
                    </div>
                <?php else: ?>
                    <div class="history-list">
                        <?php foreach ($dashboardData['recent_completed'] as $delivery): ?>
                            <?php $deliveredTimestamp = strtotime((string)$delivery['delivered_at']); ?>
                            <div class="history-item">
                                <div>
                                    <strong>Order <?= DeliveryAuth::escape($delivery['order_reference']) ?></strong>
                                    <span><?= DeliveryAuth::escape($delivery['delivery_address']) ?></span>
                                </div>
                                <div class="history-date">
                                    <strong>Recorded payout · ₹<?= number_format((float)($delivery['driver_payout'] ?? 0), 2) ?></strong>
                                    <span><?= $deliveredTimestamp === false ? 'Date unavailable' : DeliveryAuth::escape(date('M j, Y, g:i A', $deliveredTimestamp)) ?></span>
                                </div>
                                <?php if ($delivery['feedback_rating'] !== null): ?>
                                    <div class="history-feedback">
                                        <strong>Customer feedback · <?= (int)$delivery['feedback_rating'] ?>/5 ★</strong>
                                        <?php if ($delivery['feedback_comment'] !== ''): ?>
                                            <span><?= DeliveryAuth::escape($delivery['feedback_comment']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
</main>
<script>
    (function () {
        const csrf = <?= json_encode($trackingCsrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const deliveryPortalUrl = new URL('.', window.location.href);
        const trackingApiUrl = new URL('tracking-api.php', deliveryPortalUrl);
        const acceptButtons = document.querySelectorAll('[data-accept-delivery]');

        function openTracking(trackingId) {
            const trackingUrl = new URL('tracking.php', deliveryPortalUrl);
            trackingUrl.searchParams.set('tracking_id', String(trackingId));
            window.location.assign(trackingUrl.href);
        }

        async function assignmentWasAccepted(trackingId) {
            const assignmentsUrl = new URL('tracking-api.php?action=assignments', deliveryPortalUrl);
            try {
                const response = await fetch(assignmentsUrl.href, {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                if (!response.ok) return false;
                const result = await response.json();
                return Array.isArray(result.assignments) && result.assignments.some(function (assignment) {
                    return String(assignment.id) === String(trackingId)
                        && assignment.status !== 'pending_partner_acceptance';
                });
            } catch (error) {
                console.error('Could not verify the accepted delivery assignment.', error);
                return false;
            }
        }

        acceptButtons.forEach(function (button) {
            button.addEventListener('click', async function () {
                const card = button.closest('[data-tracking-assignment]');
                const status = card.querySelector('.accept-status');
                const originalLabel = button.textContent;
                button.disabled = true;
                button.textContent = 'Accepting…';
                status.textContent = '';

                try {
                    const response = await fetch(trackingApiUrl.href, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json'
                        },
                        credentials: 'same-origin',
                        cache: 'no-store',
                        body: JSON.stringify({
                            csrf: csrf,
                            action: 'status',
                            status: 'assigned',
                            tracking_id: Number(button.dataset.acceptDelivery)
                        })
                    });
                    let result;
                    try {
                        result = await response.json();
                    } catch (parseError) {
                        const trackingId = button.dataset.acceptDelivery;
                        if (await assignmentWasAccepted(trackingId)) {
                            status.textContent = 'Delivery accepted. Opening tracking.';
                            openTracking(trackingId);
                            return;
                        }
                        throw new Error('The server response could not be read. Refresh the dashboard to check this assignment.');
                    }
                    if (!response.ok || !result.success) {
                        throw new Error(result.error || 'The delivery request could not be accepted.');
                    }
                    status.textContent = 'Delivery accepted. Customer tracking is updating.';
                    openTracking(button.dataset.acceptDelivery);
                } catch (error) {
                    status.textContent = error.message || 'The delivery request could not be accepted.';
                    button.disabled = false;
                    button.textContent = originalLabel;
                }
            });
        });
    }());
</script>
<?php deliveryPortalEnd(); ?>
