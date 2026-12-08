<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/StoreSelectionCriteria.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.checkout_pricing.view');
$canManageSelection = $adminAuth->hasPermission('admin.checkout_pricing.manage');
$pdo = Database::getConnection();

$errorMessage = '';
$successMessage = '';
$configuration = null;

if (empty($_SESSION['store_selection_csrf'])) {
    $_SESSION['store_selection_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$canManageSelection) {
    http_response_code(403);
    exit('You do not have permission to change store selection criteria.');
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!is_string($csrfToken)
            || !hash_equals($_SESSION['store_selection_csrf'], $csrfToken)) {
            http_response_code(403);
            throw new RuntimeException('This settings form expired. Reload the page and try again.');
        }

        $action = $_POST['action'] ?? 'save';
        if ($action === 'add_criterion') {
            $key = $_POST['criterion_key'] ?? '';
            if (!is_string($key)) {
                throw new InvalidArgumentException('Choose a supported criterion.');
            }
            StoreSelectionCriteria::addCriterion($pdo, $key);
            $successMessage = 'Criterion added. Adjust its weight and save the criteria.';
        } elseif (isset($_POST['remove_criterion'])) {
            $key = $_POST['remove_criterion'];
            if (!is_string($key)) {
                throw new InvalidArgumentException('Choose a criterion to remove.');
            }
            StoreSelectionCriteria::removeCriterion($pdo, $key);
            $successMessage = 'Criterion removed.';
        } elseif ($action === 'save') {
            $weights = $_POST['weights'] ?? null;
            $settings = $_POST['settings'] ?? null;
            if (!is_array($weights) || !is_array($settings)) {
                throw new InvalidArgumentException('Submit the criterion weights and selection settings.');
            }
            StoreSelectionCriteria::save($pdo, $weights, $settings);
            $successMessage = 'Store selection criteria saved.';
        } else {
            throw new InvalidArgumentException('Choose a supported action.');
        }
    }

    $configuration = StoreSelectionCriteria::get($pdo);
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
    try {
        $configuration = StoreSelectionCriteria::get($pdo);
    } catch (Throwable $loadException) {
        error_log('Store selection criteria reload failed: ' . $loadException->getMessage());
    }
} catch (Throwable $exception) {
    error_log('Store selection admin error: ' . $exception->getMessage());
    $errorMessage = http_response_code() === 403
        ? $exception->getMessage()
        : 'Could not load or save store selection criteria. Check the application error log.';
    try {
        $configuration = StoreSelectionCriteria::get($pdo);
    } catch (Throwable $loadException) {
        error_log('Store selection criteria reload failed: ' . $loadException->getMessage());
    }
}

function storeSelectionEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

adminLayoutStart($adminAuth, 'Store selection criteria');
?>
<section class="card">
    <h1>Store selection criteria</h1>
    <p>Choose the best eligible offer for the whole cart by weighting supported price, delivery, route, and pickup factors. New automatic factors need matching data and scoring logic before they can be added.</p>

    <?php if ($errorMessage !== ''): ?>
        <div class="notice error" role="alert"><?= storeSelectionEscape($errorMessage) ?></div>
    <?php elseif ($successMessage !== ''): ?>
        <div class="notice" role="status"><?= storeSelectionEscape($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($configuration === null): ?>
        <div class="notice error" role="alert">Store selection settings are unavailable. Check the application error log.</div>
    <?php else: ?>
        <?php if (!$canManageSelection): ?>
            <div class="notice">You have read-only access to these settings.</div>
        <?php endif; ?>

        <h2>Mandatory offer checks</h2>
        <ul>
            <li>Only the matching catalog product, type, and unit can be selected.</li>
            <li>The offer must be active and have enough stock for the requested quantity.</li>
            <li>These checks are always applied and cannot be disabled by changing weights.</li>
        </ul>

        <h2>Scoring criteria</h2>
        <?php if ($canManageSelection): ?>
            <p class="muted">Adding a supported factor starts it at 10% and transfers that weight from the currently highest-weight factor. You can adjust the weights below; their total must remain 100%.</p>
            <form method="post" class="fields">
                <input type="hidden" name="csrf_token" value="<?= storeSelectionEscape($_SESSION['store_selection_csrf']) ?>">
                <input type="hidden" name="action" value="add_criterion">
                <?php if ($configuration['available_criteria'] !== []): ?>
                    <label for="criterion_key">Add a supported criterion
                        <select id="criterion_key" name="criterion_key" required>
                            <?php foreach ($configuration['available_criteria'] as $key => $definition): ?>
                                <option value="<?= storeSelectionEscape($key) ?>"><?= storeSelectionEscape($definition['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" style="align-self:end;">Add criterion</button>
                <?php else: ?>
                    <p class="muted">All currently supported criteria are already enabled. New automatic factors require matching store data and scoring logic.</p>
                <?php endif; ?>
            </form>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= storeSelectionEscape($_SESSION['store_selection_csrf']) ?>">
                <input type="hidden" name="action" value="save">
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr><th>Criterion</th><th>How it affects selection</th><th>Weight (%)</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($configuration['criteria'] as $criterion): ?>
                                <tr>
                                    <td><?= storeSelectionEscape($criterion['label']) ?></td>
                                    <td class="muted"><?= storeSelectionEscape($criterion['description']) ?></td>
                                    <td>
                                        <label>
                                            <span class="muted"><?= storeSelectionEscape($criterion['label']) ?> weight</span>
                                            <input name="weights[<?= storeSelectionEscape($criterion['key']) ?>]" type="number" min="0" max="100" step="0.01" required value="<?= number_format($criterion['weight'], 2, '.', '') ?>">
                                        </label>
                                    </td>
                                    <td>
                                        <?php if (count($configuration['criteria']) > 1): ?>
                                            <button class="danger" type="submit" name="remove_criterion" value="<?= storeSelectionEscape($criterion['key']) ?>" formnovalidate>Remove</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <h2 style="margin-top:24px;">Delivery and pickup settings</h2>
                <div class="fields">
                    <label for="minimum_unique_products">Minimum unique products for shared delivery (legacy)
                        <input id="minimum_unique_products" name="settings[minimum_unique_products_for_shared_delivery]" type="number" min="2" max="100" step="1" required value="<?= (int)$configuration['settings']['minimum_unique_products_for_shared_delivery'] ?>">
                    </label>
                    <label for="minimum_subtotal">Minimum cart subtotal for shared delivery (₹, legacy)
                        <input id="minimum_subtotal" name="settings[minimum_subtotal_for_shared_delivery]" type="number" min="0" step="0.01" required value="<?= number_format($configuration['settings']['minimum_subtotal_for_shared_delivery'], 2, '.', '') ?>">
                    </label>
                    <label for="standard_delivery_fee">Standard delivery fee (₹ per order, legacy)
                        <input id="standard_delivery_fee" name="settings[standard_delivery_fee]" type="number" min="0" step="0.01" required value="<?= number_format($configuration['settings']['standard_delivery_fee'], 2, '.', '') ?>">
                    </label>
                    <label for="platform_fee">Handling/platform fee (₹ per order)
                        <input id="platform_fee" name="settings[platform_fee]" type="number" min="0" step="0.01" required value="<?= number_format($configuration['settings']['platform_fee'], 2, '.', '') ?>">
                    </label>
                    <label for="travel_cost">Estimated travel cost (₹ per km)
                        <input id="travel_cost" name="settings[estimated_travel_cost_per_km]" type="number" min="0" step="0.01" required value="<?= number_format($configuration['settings']['estimated_travel_cost_per_km'], 2, '.', '') ?>">
                    </label>
                    <label for="additional_store_cost">Estimated cost per extra store pickup (₹)
                        <input id="additional_store_cost" name="settings[additional_store_cost]" type="number" min="0" step="0.01" required value="<?= number_format($configuration['settings']['additional_store_cost'], 2, '.', '') ?>">
                    </label>
                </div>
                <p class="muted">Live cart selection uses the configured scoring weights, pickup travel settings, and each shop’s delivery fee and free-delivery threshold. Customer delivery charges, handling, minimum driver payout, and profit caps are configured in Order Optimization → Delivery Cost Allocation. The shared-delivery count/subtotal and standard-fee values marked legacy do not override live checkout fees.</p>
                <button type="submit">Save criteria and settings</button>
            </form>
        <?php else: ?>
            <table>
                <thead><tr><th>Criterion</th><th>How it affects selection</th><th>Weight</th></tr></thead>
                <tbody>
                    <?php foreach ($configuration['criteria'] as $criterion): ?>
                        <tr>
                            <td><?= storeSelectionEscape($criterion['label']) ?></td>
                            <td><?= storeSelectionEscape($criterion['description']) ?></td>
                            <td><?= number_format($criterion['weight'], 2) ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <dl>
                <dt>Shared-delivery product count</dt><dd><?= (int)$configuration['settings']['minimum_unique_products_for_shared_delivery'] ?> products</dd>
                <dt>Shared-delivery subtotal</dt><dd>₹<?= number_format($configuration['settings']['minimum_subtotal_for_shared_delivery'], 2) ?></dd>
                <dt>Standard delivery fee</dt><dd>₹<?= number_format($configuration['settings']['standard_delivery_fee'], 2) ?></dd>
                <dt>Handling/platform fee</dt><dd>₹<?= number_format($configuration['settings']['platform_fee'], 2) ?></dd>
                <dt>Travel cost per km</dt><dd>₹<?= number_format($configuration['settings']['estimated_travel_cost_per_km'], 2) ?></dd>
                <dt>Cost per extra pickup</dt><dd>₹<?= number_format($configuration['settings']['additional_store_cost'], 2) ?></dd>
            </dl>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php adminLayoutEnd(); ?>
