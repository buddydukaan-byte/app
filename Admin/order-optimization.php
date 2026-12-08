<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/../src/OrderOptimization.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$adminAuth = new AdminAuth();
$adminAuth->requirePermission('admin.checkout_pricing.view');
$canManage = $adminAuth->hasPermission('admin.checkout_pricing.manage');
$pdo = Database::getConnection();
$user = $adminAuth->currentUser();

$sections = [
    'dashboard' => ['Optimization Dashboard', 'Operational overview and shortcuts.'],
    'product-margin' => ['Product Margin Engine', 'Margin categories and classification thresholds.'],
    'store-inventory' => ['Store Inventory Engine', 'Live inventory, availability, prices, and location data.'],
    'price-optimization' => ['Price Optimization Engine', 'Cost weights and combination policy.'],
    'route-optimization' => ['Route Optimization Engine', 'Collection distance and travel-cost limits.'],
    'order-splitting' => ['Order Splitting Engine', 'Shop limits and split-cost controls.'],
    'delivery-allocation' => ['Delivery Cost Allocation', 'Customer, shopkeeper, and platform contributions.'],
    'simulation' => ['Simulation & Testing', 'Test combinations against current store offers.'],
    'history' => ['Optimization History', 'Past simulations and policy changes.'],
    'configuration' => ['Engine Configuration', 'Integration readiness and active policy.'],
    'reports' => ['Performance Reports', 'Inventory, order, and simulation metrics.'],
];
$section = $_GET['section'] ?? 'dashboard';
if (!is_string($section) || !isset($sections[$section])) {
    http_response_code(404);
    $section = 'dashboard';
}

$errorMessage = '';
$successMessage = '';
$settings = [];
$marginRules = [];
$inventory = [];
$catalog = [];
$simulation = null;

try {
    $settings = OrderOptimization::settings($pdo);
    $marginRules = OrderOptimization::marginRules($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$canManage) {
            http_response_code(403);
            throw new RuntimeException('You have read-only access to order optimization settings.');
        }
        if (!$adminAuth->verifyCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            throw new RuntimeException('This form expired. Reload the page and try again.');
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'save_settings') {
            $submitted = $_POST['settings'] ?? null;
            if (!is_array($submitted)) {
                throw new InvalidArgumentException('Submit valid optimization settings.');
            }
            $settings = OrderOptimization::saveSettings($pdo, array_replace($settings, $submitted));
            OrderOptimization::recordHistory(
                $pdo,
                (int)$user['id'],
                'configuration',
                'saved',
                ['section' => $section],
                $settings
            );
            $successMessage = 'Optimization settings saved.';
        } elseif ($action === 'save_margin_rules') {
            $rules = $_POST['rules'] ?? null;
            if (!is_array($rules)) {
                throw new InvalidArgumentException('Submit all margin thresholds.');
            }
            OrderOptimization::saveMarginRules($pdo, $rules);
            $marginRules = OrderOptimization::marginRules($pdo);
            OrderOptimization::recordHistory(
                $pdo,
                (int)$user['id'],
                'configuration',
                'saved',
                ['section' => 'product-margin'],
                ['rules' => $marginRules]
            );
            $successMessage = 'Margin classification thresholds saved.';
        } elseif ($action === 'simulate') {
            $items = $_POST['items'] ?? null;
            $latitude = filter_var($_POST['destination_latitude'] ?? null, FILTER_VALIDATE_FLOAT);
            $longitude = filter_var($_POST['destination_longitude'] ?? null, FILTER_VALIDATE_FLOAT);
            if (!is_array($items) || $latitude === false || $longitude === false) {
                throw new InvalidArgumentException('Enter product quantities and a valid customer map location.');
            }
            $requestedItems = [];
            foreach ($items as $item) {
                $itemProductId = is_array($item) ? ($item['product_id'] ?? '') : '';
                if (!is_scalar($itemProductId) || trim((string)$itemProductId) === '') {
                    continue;
                }
                $requestedItems[] = $item;
            }
            if ($requestedItems === []) {
                throw new InvalidArgumentException('Choose at least one product to simulate.');
            }
            $simulation = OrderOptimization::simulate($pdo, $requestedItems, (float)$latitude, (float)$longitude);
            OrderOptimization::recordHistory(
                $pdo,
                (int)$user['id'],
                'simulation',
                'completed',
                ['items' => $requestedItems],
                $simulation
            );
            $successMessage = $simulation['route_source'] === 'google_routes'
                ? 'Simulation completed using Google Maps Routes.'
                : 'Simulation completed using straight-line distance estimates. Configure GOOGLE_MAPS_API_KEY to enable road routing.';
        } else {
            throw new InvalidArgumentException('Choose a supported optimization action.');
        }
    }

    if (in_array($section, ['store-inventory', 'product-margin', 'reports', 'dashboard', 'configuration'], true)) {
        $inventory = OrderOptimization::inventory($pdo);
    }
    if ($section === 'simulation') {
        $catalog = $pdo->query(
            "SELECT DISTINCT ON (
                        p.catalog_product_id,
                        LOWER(BTRIM(COALESCE(p.product_type, ''))),
                        LOWER(BTRIM(p.unit))
                    )
                    p.id AS product_id, p.name, p.product_type, p.unit
             FROM products p
             JOIN shops s ON s.id = p.shop_id
             WHERE p.is_active = TRUE
               AND s.is_active = TRUE AND s.is_online = TRUE
             ORDER BY p.catalog_product_id,
                      LOWER(BTRIM(COALESCE(p.product_type, ''))),
                      LOWER(BTRIM(p.unit)), p.id
             LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
} catch (Throwable $exception) {
    error_log('Order optimization admin error: ' . $exception->getMessage());
    $errorMessage = http_response_code() === 403
        ? $exception->getMessage()
        : 'Order optimization data is unavailable. Run database/order_optimization.sql and check the application error log.';
}

function optimizationEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function optimizationIsTrue($value): bool
{
    return in_array($value, [true, 1, '1', 't', 'true'], true);
}

function optimizationSettingInput(string $key, string $label, string $step = '0.01', string $min = '0'): void
{
    global $settings;
    ?>
    <label for="<?= optimizationEscape($key) ?>"><?= optimizationEscape($label) ?>
        <input id="<?= optimizationEscape($key) ?>" name="settings[<?= optimizationEscape($key) ?>]"
               type="number" min="<?= optimizationEscape($min) ?>" step="<?= optimizationEscape($step) ?>"
               required value="<?= optimizationEscape(number_format((float)($settings[$key] ?? 0), 2, '.', '')) ?>">
    </label>
    <?php
}

function optimizationSettingsForm(string $csrf, array $fields, bool $canManage): void
{
    ?>
    <?php if (!$canManage): ?><div class="notice">You have read-only access to these settings.</div><?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= optimizationEscape($csrf) ?>">
        <input type="hidden" name="action" value="save_settings">
        <div class="fields">
            <?php foreach ($fields as $field): ?>
                <?php optimizationSettingInput($field[0], $field[1], $field[2] ?? '0.01', $field[3] ?? '0'); ?>
            <?php endforeach; ?>
        </div>
        <?php if ($canManage): ?><button type="submit">Save settings</button><?php endif; ?>
    </form>
    <?php
}

$csrf = $adminAuth->csrfToken();
$mapsConfigured = isset($_ENV['GOOGLE_MAPS_API_KEY']) && trim((string)$_ENV['GOOGLE_MAPS_API_KEY']) !== '';
adminLayoutStart($adminAuth, $sections[$section][0]);
?>
<style>
    .optimization-shell { display: grid; grid-template-columns: minmax(190px, 230px) minmax(0, 1fr); gap: 18px; align-items: start; }
    .optimization-nav { display: grid; gap: 5px; }
    .optimization-nav a { display: block; padding: 9px 10px; border-radius: 8px; color: #355342; text-decoration: none; }
    .optimization-nav a[aria-current="page"] { color: var(--primary-hover); background: var(--primary-light); }
    .optimization-content { min-width: 0; }
    .optimization-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; }
    .optimization-tile { display: block; border: 1px solid #e1e9e2; border-radius: 11px; padding: 15px; color: inherit; text-decoration: none; }
    .optimization-tile strong { display: block; color: var(--primary-hover); margin-bottom: 6px; }
    .optimization-tile span { color: #647168; font-size: .9rem; }
    .status { display: inline-block; padding: 3px 8px; border-radius: 99px; background: var(--primary-light); color: var(--primary-hover); font-size: .85rem; }
    .status.warning { background: #fff4e5; color: #895500; }
    @media (max-width: 760px) { .optimization-shell { grid-template-columns: 1fr; } .optimization-nav { grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); } }
</style>
<div class="optimization-shell">
    <aside class="card">
        <h2>Order Optimization Engine</h2>
        <nav class="optimization-nav" aria-label="Order optimization sections">
            <?php foreach ($sections as $key => $definition): ?>
                <a href="order-optimization.php?section=<?= rawurlencode($key) ?>"
                   <?= $section === $key ? 'aria-current="page"' : '' ?>><?= optimizationEscape($definition[0]) ?></a>
            <?php endforeach; ?>
        </nav>
    </aside>
    <div class="optimization-content">
        <?php if ($errorMessage !== ''): ?><div class="notice error" role="alert"><?= optimizationEscape($errorMessage) ?></div><?php endif; ?>
        <?php if ($successMessage !== ''): ?><div class="notice" role="status"><?= optimizationEscape($successMessage) ?></div><?php endif; ?>
        <section class="card">
            <h1><?= optimizationEscape($sections[$section][0]) ?></h1>
            <p><?= optimizationEscape($sections[$section][1]) ?></p>

            <?php if ($section === 'dashboard'): ?>
                <?php
                $activeInventory = count(array_filter($inventory, static function (array $row): bool {
                    return in_array($row['product_is_active'], [true, 1, '1', 't', 'true'], true);
                }));
                $missingCost = count(array_filter($inventory, static function (array $row): bool {
                    return $row['purchase_price'] === null;
                }));
                ?>
                <div class="optimization-grid">
                    <div class="optimization-tile"><strong><?= count($inventory) ?></strong><span>Inventory records displayed (up to 500)</span></div>
                    <div class="optimization-tile"><strong><?= $activeInventory ?></strong><span>Active product listings</span></div>
                    <div class="optimization-tile"><strong><?= $missingCost ?></strong><span>Displayed products without purchase cost</span></div>
                    <div class="optimization-tile"><strong><?= (int)$settings['maximum_shops_per_order'] ?></strong><span>Maximum shops per order</span></div>
                </div>
                <h2 style="margin-top:24px;">Optimization modules</h2>
                <div class="optimization-grid">
                    <?php foreach ($sections as $key => $definition): if ($key === 'dashboard') { continue; } ?>
                        <a class="optimization-tile" href="order-optimization.php?section=<?= rawurlencode($key) ?>">
                            <strong><?= optimizationEscape($definition[0]) ?></strong><span><?= optimizationEscape($definition[1]) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($section === 'product-margin'): ?>
                <p>Gross margin is calculated as <code>(selling price − purchase price) ÷ selling price × 100</code>. Products without a recorded purchase price remain unclassified.</p>
                <?php if ($canManage): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= optimizationEscape($csrf) ?>">
                        <input type="hidden" name="action" value="save_margin_rules">
                        <div class="fields">
                            <?php foreach ($marginRules as $rule): ?>
                                <?php $category = (string)$rule['category']; ?>
                                <?php if ($category === 'High'): ?>
                                    <label>High category upper margin
                                        <input type="text" value="No upper limit" disabled>
                                        <input type="hidden" name="rules[High]" value="">
                                    </label>
                                <?php else: ?>
                                    <label for="margin-<?= optimizationEscape($category) ?>">
                                        <?= optimizationEscape($category) ?> category maximum margin (%)
                                        <input id="margin-<?= optimizationEscape($category) ?>"
                                               name="rules[<?= optimizationEscape($category) ?>]" type="number" min="0"
                                               max="10000" step="0.01" required
                                               value="<?= $rule['maximum_margin_percent'] === null ? '' : optimizationEscape(number_format((float)$rule['maximum_margin_percent'], 2, '.', '')) ?>">
                                    </label>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <p class="muted">Each threshold is inclusive; the next category begins immediately above it. Leave High blank for no upper limit.</p>
                        <button type="submit">Save margin rules</button>
                    </form>
                <?php else: ?>
                    <div class="notice">You have read-only access to these settings.</div>
                    <table><thead><tr><th>Category</th><th>Upper margin boundary</th></tr></thead><tbody>
                    <?php foreach ($marginRules as $rule): ?>
                        <tr><td><?= optimizationEscape($rule['category']) ?></td><td><?= $rule['maximum_margin_percent'] === null ? 'No upper limit' : optimizationEscape($rule['maximum_margin_percent']) . '%' ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
                <p class="muted">Default example thresholds: Low ≤ 5%, Standard ≤ 15%, High above 15%. These are editable examples, not fixed standards.</p>
                <h2 style="margin-top:24px;">Current product classifications</h2>
                <div style="overflow-x:auto;"><table>
                    <thead><tr><th>Shop / product</th><th>Selling</th><th>Purchase</th><th>Gross margin</th><th>Category</th></tr></thead>
                    <tbody>
                    <?php foreach ($inventory as $row): ?>
                        <?php
                        $margin = null;
                        $classification = 'Not classified';
                        if ($row['purchase_price'] !== null && (float)$row['selling_price'] > 0) {
                            $margin = ((float)$row['selling_price'] - (float)$row['purchase_price'])
                                / (float)$row['selling_price'] * 100;
                            foreach ($marginRules as $rule) {
                                if ($rule['maximum_margin_percent'] === null
                                    || $margin <= (float)$rule['maximum_margin_percent']) {
                                    $classification = (string)$rule['category'];
                                    break;
                                }
                            }
                        }
                        ?>
                        <tr>
                            <td><?= optimizationEscape($row['shop_name']) ?> · <?= optimizationEscape($row['product_name']) ?></td>
                            <td>₹<?= number_format((float)$row['selling_price'], 2) ?></td>
                            <td><?= $row['purchase_price'] === null ? 'Not recorded' : '₹' . number_format((float)$row['purchase_price'], 2) ?></td>
                            <td><?= $margin === null ? '—' : number_format($margin, 2) . '%' ?></td>
                            <td><?= optimizationEscape($classification) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>

            <?php elseif ($section === 'store-inventory'): ?>
                <p>Inventory is read directly from the existing <code>products</code> and <code>shops</code> tables. “Updated” reflects the product row timestamp; there is no separate external synchronization job in the current application.</p>
                <div style="overflow-x:auto;"><table>
                    <thead><tr><th>Shop / product</th><th>Stock / availability</th><th>Selling</th><th>Purchase</th><th>Shop location</th><th>Updated</th></tr></thead>
                    <tbody><?php foreach ($inventory as $row): ?>
                        <?php
                        $availability = !optimizationIsTrue($row['product_is_active'])
                            ? 'Listing inactive'
                            : (!optimizationIsTrue($row['shop_is_active'])
                                ? 'Shop inactive'
                                : (!optimizationIsTrue($row['is_online'])
                                    ? 'Shop offline'
                                    : ((int)$row['stock_quantity'] < 1 ? 'Out of stock' : 'Available')));
                        ?>
                        <tr>
                            <td><?= optimizationEscape($row['shop_name']) ?><br><span class="muted"><?= optimizationEscape($row['product_name']) ?> <?= optimizationEscape($row['product_type']) ?></span><br><span class="muted">Shop #<?= (int)$row['shop_id'] ?> · Product #<?= (int)$row['product_id'] ?></span></td>
                            <td><?= (int)$row['stock_quantity'] ?> · <?= optimizationEscape($availability) ?></td>
                            <td>₹<?= number_format((float)$row['selling_price'], 2) ?></td>
                            <td><?= $row['purchase_price'] === null ? 'Not recorded' : '₹' . number_format((float)$row['purchase_price'], 2) ?></td>
                            <td><?= optimizationEscape(trim((string)$row['shop_address'] . ', ' . (string)$row['city'], ', ')) ?><br><span class="muted"><?= $row['latitude'] === null || $row['longitude'] === null ? 'Map coordinates missing' : optimizationEscape($row['latitude'] . ', ' . $row['longitude']) ?></span></td>
                            <td><?= optimizationEscape($row['inventory_updated_at']) ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>

            <?php elseif ($section === 'price-optimization'): ?>
                <p>Combination simulation evaluates eligible shop offers using product cost, shop delivery fees, estimated pickup travel cost, and the configured constraints. The customer checkout currently continues to use its existing offer-selection flow.</p>
                <?php optimizationSettingsForm($csrf, [
                    ['small_cost_difference', 'Prefer one shop when the cost difference is within (₹)'],
                    ['estimated_travel_cost_per_km', 'Estimated travel cost per km (₹)'],
                ], $canManage); ?>
                <p><a href="store-selection.php">Open existing checkout store-selection criteria</a></p>

            <?php elseif ($section === 'route-optimization'): ?>
                <p>Current simulations use straight-line distance between recorded coordinates, not road routes or Google Maps travel times.</p>
                <?php optimizationSettingsForm($csrf, [
                    ['maximum_collection_distance_km', 'Maximum collection distance (km)'],
                    ['estimated_travel_cost_per_km', 'Estimated travel cost per km (₹)'],
                    ['additional_store_cost', 'Estimated cost per additional pickup (₹)'],
                ], $canManage); ?>

            <?php elseif ($section === 'order-splitting'): ?>
                <p>These constraints are enforced by the simulation. The configured “small cost difference” is available to tune the consolidation preference; the simulator reports the lowest total-cost valid combination.</p>
                <?php optimizationSettingsForm($csrf, [
                    ['maximum_shops_per_order', 'Maximum shops per order', '1', '1'],
                    ['small_cost_difference', 'Prefer one shop within cost difference (₹)'],
                    ['low_margin_split_penalty', 'Penalty per low-margin product split (₹)'],
                    ['maximum_delivery_cost', 'Maximum delivery expense per order (₹)'],
                ], $canManage); ?>

            <?php elseif ($section === 'delivery-allocation'): ?>
                <p>Contributions are compared with estimated delivery expenses to report a net amount. Shopkeeper contributions are applied per selected shop. The ₹20 / ₹15-per-shop / ₹20 defaults are illustrative and configurable; these settings do not alter customer checkout charges.</p>
                <?php optimizationSettingsForm($csrf, [
                    ['customer_delivery_contribution', 'Customer contribution per order (₹)'],
                    ['shopkeeper_delivery_contribution_per_shop', 'Shopkeeper contribution per selected shop (₹)'],
                    ['platform_delivery_contribution', 'BuddyDukaan contribution per order (₹)'],
                ], $canManage); ?>

            <?php elseif ($section === 'simulation'): ?>
                <p>Choose exact product variants and a destination coordinate. Simulation does not place an order or modify inventory.</p>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= optimizationEscape($csrf) ?>">
                    <input type="hidden" name="action" value="simulate">
                    <div class="fields">
                        <label for="destination_latitude">Customer latitude<input id="destination_latitude" name="destination_latitude" type="number" min="-90" max="90" step="any" required></label>
                        <label for="destination_longitude">Customer longitude<input id="destination_longitude" name="destination_longitude" type="number" min="-180" max="180" step="any" required></label>
                        <?php for ($index = 0; $index < 5; $index++): ?>
                            <label for="catalog-<?= $index ?>">Product variant <?= $index + 1 ?>
                            <select id="catalog-<?= $index ?>" name="items[<?= $index ?>][product_id]" <?= $index === 0 ? 'required' : '' ?>>
                                    <option value="">Choose a product</option>
                                    <?php foreach ($catalog as $item): ?>
                                    <option value="<?= (int)$item['product_id'] ?>"><?= optimizationEscape($item['name']) ?> <?= optimizationEscape($item['product_type']) ?> (<?= optimizationEscape($item['unit']) ?>) · #<?= (int)$item['product_id'] ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label for="quantity-<?= $index ?>">Quantity <?= $index + 1 ?>
                                <input id="quantity-<?= $index ?>" name="items[<?= $index ?>][quantity]" type="number" min="1" max="1000" value="1">
                            </label>
                        <?php endfor; ?>
                    </div>
                    <button type="submit">Run simulation</button>
                </form>
                <?php if (is_array($simulation)): ?>
                    <h2>Recommended combination</h2>
                    <div class="notice">Estimated total: ₹<?= number_format($simulation['total_cost'], 2) ?> · Product cost ₹<?= number_format($simulation['product_cost'], 2) ?> · Delivery expense ₹<?= number_format($simulation['delivery_expense'], 2) ?> · Route <?= number_format($simulation['route_distance_km'], 2) ?> km (<?= $simulation['route_source'] === 'google_routes' ? 'Google Maps road distance' : 'straight-line estimate' ?>)</div>
                    <p class="muted">Collection order: <?= optimizationEscape(implode(' → ', $simulation['optimized_shop_sequence'])) ?></p>
                    <table><thead><tr><th>Product</th><th>Shop</th><th>Qty</th><th>Price</th></tr></thead><tbody>
                        <?php foreach ($simulation['offers'] as $offer): ?>
                            <tr><td><?= optimizationEscape($offer['product_name']) ?></td><td><?= optimizationEscape($offer['shop_name']) ?></td><td><?= (int)$offer['quantity'] ?></td><td>₹<?= number_format($offer['line_total'], 2) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                    <h2 style="margin-top:24px;">Delivery cost allocation</h2>
                    <table><thead><tr><th>Party</th><th>Contribution</th></tr></thead><tbody>
                        <tr><td>Customer</td><td>₹<?= number_format($simulation['delivery_allocation']['customer'], 2) ?></td></tr>
                        <tr><td>Shopkeepers</td><td>₹<?= number_format($simulation['delivery_allocation']['shopkeepers'], 2) ?></td></tr>
                        <tr><td>BuddyDukaan</td><td>₹<?= number_format($simulation['delivery_allocation']['platform'], 2) ?></td></tr>
                        <tr><th>Total contributions</th><th>₹<?= number_format($simulation['delivery_allocation']['total'], 2) ?></th></tr>
                    </tbody></table>
                    <p>Estimated delivery expense: ₹<?= number_format($simulation['delivery_expense'], 2) ?> · BuddyDukaan net after delivery expense: ₹<?= number_format($simulation['buddydukaan_net'], 2) ?> · Low-margin products split: <?= (int)$simulation['low_margin_split_count'] ?>.</p>
                <?php endif; ?>

            <?php elseif ($section === 'history'): ?>
                <?php $history = $pdo->query(
                    'SELECT h.run_type, h.outcome, h.input, h.result, h.created_at, u.full_name
                     FROM order_optimization_history h
                     LEFT JOIN admin_users u ON u.id = h.admin_user_id
                     ORDER BY h.created_at DESC, h.id DESC LIMIT 100'
                )->fetchAll(PDO::FETCH_ASSOC); ?>
                <div style="overflow-x:auto;"><table><thead><tr><th>When</th><th>Run</th><th>Admin</th><th>Outcome</th><th>Summary</th></tr></thead><tbody>
                    <?php foreach ($history as $entry): ?>
                        <?php $result = is_array($entry['result']) ? $entry['result'] : json_decode((string)$entry['result'], true); ?>
                        <tr><td><?= optimizationEscape($entry['created_at']) ?></td><td><?= optimizationEscape($entry['run_type']) ?></td><td><?= optimizationEscape($entry['full_name'] ?? 'Former admin') ?></td><td><?= optimizationEscape($entry['outcome']) ?></td><td><?= isset($result['total_cost']) ? 'Estimated total ₹' . number_format((float)$result['total_cost'], 2) : optimizationEscape($entry['outcome']) ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table></div>

            <?php elseif ($section === 'configuration'): ?>
                <p>Policies are stored in PostgreSQL. Updates are restricted to users with the existing checkout-pricing manage permission.</p>
                <dl>
                    <dt>Policy storage</dt><dd><span class="status">Database configured</span></dd>
                    <dt>Google Maps Routes</dt><dd><span class="status<?= $mapsConfigured ? '' : ' warning' ?>"><?= $mapsConfigured ? 'API key present; simulations use Routes API' : 'Not configured; simulations use straight-line estimates' ?></span></dd>
                    <dt>Live checkout</dt><dd>Optimization simulations do not change customer checkout or place orders.</dd>
                    <dt>Purchase cost</dt><dd><?= $inventory === [] ? 'Product costs are optional; populate purchase_price to classify margins.' : count(array_filter($inventory, static function (array $row): bool { return $row['purchase_price'] !== null; })) . ' of ' . count($inventory) . ' inventory records have purchase costs.' ?></dd>
                </dl>

            <?php elseif ($section === 'reports'): ?>
                <?php
                $orderMetrics = $pdo->query(
                    "SELECT COUNT(*) AS order_count,
                            COALESCE(SUM(delivery_fee), 0) AS delivery_revenue,
                            COALESCE(AVG(subtotal), 0) AS average_subtotal
                     FROM customer_orders
                     WHERE created_at >= NOW() - INTERVAL '30 days'"
                )->fetch(PDO::FETCH_ASSOC);
                $zeroStock = count(array_filter($inventory, static function (array $row): bool {
                    return (int)$row['stock_quantity'] === 0;
                }));
                $missingLocation = count(array_filter($inventory, static function (array $row): bool {
                    return $row['latitude'] === null || $row['longitude'] === null;
                }));
                ?>
                <div class="optimization-grid">
                    <div class="optimization-tile"><strong><?= (int)$orderMetrics['order_count'] ?></strong><span>Orders in the last 30 days</span></div>
                    <div class="optimization-tile"><strong>₹<?= number_format((float)$orderMetrics['delivery_revenue'], 2) ?></strong><span>Recorded delivery fees in the last 30 days</span></div>
                    <div class="optimization-tile"><strong>₹<?= number_format((float)$orderMetrics['average_subtotal'], 2) ?></strong><span>Average order subtotal in the last 30 days</span></div>
                    <div class="optimization-tile"><strong><?= $zeroStock ?></strong><span>Inventory records at zero stock (loaded page set)</span></div>
                    <div class="optimization-tile"><strong><?= $missingLocation ?></strong><span>Inventory records missing shop coordinates (loaded page set)</span></div>
                </div>
                <p class="muted">These are operational metrics from current order and inventory tables; cost savings are not reported until optimizer decisions are connected to live checkout.</p>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php adminLayoutEnd(); ?>
