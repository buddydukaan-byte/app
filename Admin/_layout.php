<?php

function adminLayoutStart(AdminAuth $auth, string $title): void
{
    $user = $auth->currentUser();
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= AdminAuth::escape($title) ?> | BuddyDukaan Admin</title>
        <style>
            :root { font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #17211b; background: #f5f8f5; }
            * { box-sizing: border-box; }
            body { margin: 0; }
            header { background: #fff; border-bottom: 1px solid #e1e9e2; padding: 14px max(20px, calc((100% - 1040px) / 2)); display: flex; align-items: center; justify-content: space-between; gap: 20px; }
            .admin-menu { position: relative; }
            .admin-menu summary { list-style: none; }
            .admin-menu summary::-webkit-details-marker { display: none; }
            .admin-menu summary.button { user-select: none; }
            .admin-menu nav { position: absolute; z-index: 2; top: calc(100% + 8px); right: 0; display: flex; width: 250px; min-width: 0; max-width: calc(100vw - 32px); max-height: calc(100vh - 110px); flex-direction: column; align-items: stretch; gap: 14px; overflow-y: auto; overflow-wrap: anywhere; padding: 16px; background: #fff; border: 1px solid #e1e9e2; border-radius: 12px; box-shadow: 0 8px 26px rgba(22, 50, 31, .12); }
            a { color: var(--primary-hover); font-weight: 650; }
            .admin-menu form { margin: 0; }
            button, .button { display: inline-flex; align-items: center; justify-content: center; min-height: 42px; padding: 9px 14px; border: 0; border-radius: 9px; background: var(--primary); color: #fff; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
            button.secondary, .button.secondary { background: var(--primary-light); color: var(--primary-hover); }
            button.danger { background: #a42b24; }
            main { max-width: 1040px; margin: 34px auto; padding: 0 18px; }
            .card { background: #fff; border: 1px solid #e1e9e2; border-radius: 14px; padding: 24px; margin-bottom: 18px; box-shadow: 0 8px 26px rgba(22, 50, 31, .05); }
            .dashboard-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 16px; }
            .dashboard-stat { display: flex; min-width: 0; min-height: 170px; flex-direction: column; align-items: flex-start; margin: 0; color: inherit; text-decoration: none; transition: border-color .15s ease, box-shadow .15s ease, transform .15s ease; }
            .dashboard-stat:hover { border-color: var(--primary); box-shadow: 0 10px 28px rgba(22, 50, 31, .1); transform: translateY(-2px); text-decoration: none; }
            .dashboard-stat:focus-visible { outline: 3px solid var(--primary); outline-offset: 3px; }
            .dashboard-stat-label { color: #647168; font-size: .9rem; font-weight: 650; }
            .dashboard-stat-value { margin-top: 12px; font-size: 2rem; font-weight: 800; line-height: 1.1; }
            .dashboard-stat-detail { margin-top: 9px; color: #647168; font-size: .86rem; }
            .dashboard-stat-action { margin-top: auto; padding-top: 18px; color: var(--primary-hover); font-size: .85rem; font-weight: 700; }
            h1 { margin: 0 0 10px; font-size: 1.7rem; }
            h2 { margin: 0 0 14px; font-size: 1.15rem; }
            p { color: #647168; line-height: 1.55; }
            label { display: grid; gap: 6px; color: #35443a; font-size: .92rem; font-weight: 650; }
            input, select { width: 100%; padding: 10px 11px; border: 1px solid #ccd8ce; border-radius: 8px; font: inherit; }
            input[type=checkbox] { width: auto; }
            input:focus, select:focus { outline: 3px solid var(--primary-light); border-color: var(--primary); }
            .fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin: 16px 0; }
            .notice { padding: 12px 14px; border-radius: 9px; margin: 14px 0; background: var(--primary-light); color: var(--primary-hover); }
            .notice.error { background: #fff0ef; color: #a42b24; }
            .muted { color: #647168; font-size: .9rem; }
            .role-list { display: flex; flex-wrap: wrap; gap: 10px 18px; margin: 12px 0; }
            .role-list label { display: flex; align-items: center; gap: 7px; }
            table { width: 100%; border-collapse: collapse; }
            th, td { padding: 11px 8px; border-bottom: 1px solid #e8eee9; text-align: left; vertical-align: top; }
            th { color: #46564b; font-size: .88rem; }
            @media (max-width: 640px) { header { align-items: center; flex-direction: row; gap: 12px; } header > strong { min-width: 0; } .admin-menu { flex: 0 0 auto; margin-left: auto; } main { margin-top: 20px; } .card { padding: 18px; } table { display: block; overflow-x: auto; } }
            @media (max-width: 360px) { header { gap: 8px; padding-right: 14px; padding-left: 14px; } header > strong { font-size: .92rem; } .admin-menu summary.button { padding: 8px 11px; } }
        </style>
        <link rel="stylesheet" href="/cust/theme.css?v=4">
        <script src="/cust/theme.js?v=4" defer></script>
    </head>
    <body>
    <header>
        <strong>BuddyDukaan Admin</strong>
        <details class="admin-menu">
            <summary class="button" aria-label="Toggle admin navigation">Menu</summary>
            <nav aria-label="Admin navigation">
            <?php if ($user && $auth->hasPermission('admin.dashboard.view')): ?><a href="dashboard.php">Dashboard</a><?php endif; ?>
            <?php if ($user && AdminAuth::isProtectedAdminEmail($user['email'])): ?>
                <a href="members.php">Members</a>
                <a href="roles.php">Role groups</a>
            <?php endif; ?>
            <?php if ($user && $auth->hasPermission('admin.checkout_pricing.view')): ?><a href="store-selection.php">Store selection criteria</a><?php endif; ?>
            <?php if ($user && $auth->hasPermission('admin.checkout_pricing.view')): ?><a href="order-optimization.php">Order Optimization Engine</a><?php endif; ?>
            <?php if ($user && $auth->hasPermission('admin.shop_order_policy.view')): ?><a href="shop-order-policy.php">Shop order policy</a><?php endif; ?>
            <?php if ($user && $auth->hasPermission('admin.store_management.view')): ?><a href="store-management.php">Store management</a><?php endif; ?>
            <?php if ($user && $auth->hasPermission('admin.customer_catalog.view')): ?><a href="customer-catalog-settings.php">Customer product radius</a><?php endif; ?>
            <?php if ($user && $auth->hasPermission('admin.delivery_persons.view')): ?><a href="delivery-persons.php">Delivery applications</a><?php endif; ?>
            <?php if ($user): ?>
                <span class="muted"><?= AdminAuth::escape($user['email']) ?></span>
                <form method="post" action="logout.php">
                    <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($auth->csrfToken()) ?>">
                    <button class="secondary" type="submit">Sign out</button>
                </form>
            <?php endif; ?>
            </nav>
        </details>
    </header>
    <main>
    <?php
}

function adminLayoutEnd(): void
{
    ?>
    </main>
    </body>
    </html>
    <?php
}
