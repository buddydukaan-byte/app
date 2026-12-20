<?php
session_start();
require_once __DIR__ . '/../src/CustomerAuth.php';

$auth = new CustomerAuth();

if (!isset($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$customer = $auth->getCustomerById($_SESSION['customer_id']);
if (!$customer) {
    session_destroy();
    header('Location: /cust/sign_in.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="BuddyDukaan Customer Dashboard">
    <title>Dashboard | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #ffffff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --orange: #e98135;
            --shadow: 0 8px 26px rgba(22, 50, 31, .07);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }

        * { box-sizing: border-box; }
        body { margin: 0; background: var(--canvas); color: var(--ink); min-height: 100vh; }
        button, input, select { font: inherit; }
        a { color: var(--green-dark); text-decoration: none; font-weight: 600; }
        a:hover { text-decoration: underline; }

        .site-header {
            position: sticky;
            top: 0;
            z-index: 5;
            background: rgba(255,255,255,.96);
            border-bottom: 1px solid var(--line);
            backdrop-filter: blur(12px);
        }
        .header-inner {
            max-width: 1240px;
            min-height: 64px;
            margin: auto;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            gap: 24px;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            color: var(--green-dark);
            font-size: 1.25rem;
            font-weight: 800;
            text-decoration: none;
        }
        .brand-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dashboard-back-link {
            width: 44px;
            height: 44px;
            display: inline-grid;
            place-items: center;
            flex: 0 0 auto;
            border: 1px solid var(--line);
            border-radius: 12px;
            color: var(--green-dark);
            background: #fff;
            text-decoration: none;
            transition: background .15s ease, border-color .15s ease;
        }
        .dashboard-back-link:hover { border-color: var(--green); background: var(--green-soft); text-decoration: none; }
        .dashboard-back-link:focus-visible { outline: 3px solid var(--green); outline-offset: 3px; }
        .dashboard-back-link svg { width: 19px; height: 19px; }
        .brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            color: white;
            background: var(--green);
        }
        .user-menu {
            margin-left: auto;
            display: flex;
            align-items: center;
            gap: 16px;
        }
        .account-menu { display: none; position: relative; }
        .account-menu summary { list-style: none; cursor: pointer; }
        .account-menu summary::-webkit-details-marker { display: none; }
        .account-menu-toggle {
            width: 44px;
            height: 44px;
            display: inline-grid;
            place-items: center;
            border: 1px solid var(--line);
            border-radius: 12px;
            color: var(--green-dark);
            background: #fff;
        }
        .account-menu-toggle:hover { border-color: var(--green); background: var(--green-soft); }
        .account-menu-toggle:focus-visible { outline: 3px solid var(--green); outline-offset: 3px; }
        .account-menu-toggle svg { width: 21px; height: 21px; }
        .account-menu-panel {
            position: absolute;
            top: calc(100% + 8px);
            right: 0;
            z-index: 10;
            width: min(260px, calc(100vw - 24px));
            display: grid;
            gap: 14px;
            padding: 16px;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: #fff;
            box-shadow: var(--shadow);
        }
        .account-menu-panel .user-info { min-width: 0; text-align: left; }
        .account-menu-panel .user-name,
        .account-menu-panel .user-phone { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .account-menu-panel .btn { min-height: 44px; display: inline-flex; align-items: center; justify-content: center; }
        .user-info {
            text-align: right;
        }
        .user-name {
            font-weight: 600;
            font-size: .9rem;
        }
        .user-phone {
            font-size: .75rem;
            color: var(--muted);
        }
        .btn {
            padding: 8px 16px;
            border: none;
            border-radius: 10px;
            font-weight: 600;
            cursor: pointer;
            transition: all .15s ease;
        }
        .btn-primary {
            background: var(--green);
            color: white;
        }
        .btn-primary:hover { background: var(--green-dark); }
        .btn-secondary {
            background: var(--canvas);
            color: var(--ink);
            border: 1px solid var(--line);
        }
        .btn-secondary:hover { background: var(--line); }

        main { max-width: 1240px; margin: 0 auto; padding: 32px 24px 64px; }

        .welcome-section {
            background: linear-gradient(135deg, var(--green), var(--green-dark));
            color: white;
            border-radius: 20px;
            padding: 32px;
            margin-bottom: 32px;
        }
        .welcome-section h1 { margin: 0 0 8px; font-size: 1.75rem; }
        .welcome-section p { margin: 0; opacity: .9; }

        .dashboard-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 20px;
        }

        .card {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 3px 12px rgba(22, 50, 31, .035);
            transition: transform .16s ease, box-shadow .16s ease;
        }
        .card:hover { transform: translateY(-2px); box-shadow: var(--shadow); }

        .card-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: grid;
            place-items: center;
            margin-bottom: 16px;
        }
        .card-icon.green { background: var(--green-soft); color: var(--green); }
        .card-icon.orange { background: #fff4ed; color: var(--orange); }
        .card-icon.blue { background: #eff6ff; color: #3b82f6; }

        .card h3 { margin: 0 0 8px; font-size: 1.1rem; }
        .card p { margin: 0; color: var(--muted); font-size: .9rem; line-height: 1.5; }

        .card-footer {
            margin-top: 16px;
            padding-top: 16px;
            border-top: 1px solid var(--line);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .profile-section {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 24px;
            margin-top: 32px;
        }
        .profile-section h2 { margin: 0 0 20px; font-size: 1.2rem; }
        .profile-fields {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
        }
        .profile-field label {
            display: block;
            font-size: .75rem;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: .05em;
            margin-bottom: 4px;
        }
        .profile-field value {
            font-size: 1rem;
            font-weight: 500;
        }
        .profile-field .edit-btn {
            font-size: .8rem;
            color: var(--green-dark);
        }

        .empty-state {
            text-align: center;
            padding: 48px 24px;
            color: var(--muted);
        }
        .empty-state svg { width: 64px; height: 64px; margin-bottom: 16px; opacity: .5; }
        .empty-state h3 { margin: 0 0 8px; color: var(--ink); }
        .empty-state p { margin: 0 0 16px; }

        @media (max-width: 640px) {
            .header-inner {
                display: flex;
                gap: 8px;
                padding: 8px 12px;
            }
            .dashboard-back-link { width: 40px; height: 40px; }
            .brand { min-width: 0; gap: 7px; font-size: 1rem; }
            .brand-mark { width: 34px; height: 34px; flex: 0 0 auto; }
            .user-menu {
                display: flex;
                min-width: 0;
                gap: 8px;
            }
            .user-menu > .user-info,
            .user-menu > .btn { display: none; }
            .account-menu { display: block; }
            .dashboard-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 380px) {
            .header-inner { gap: 6px; padding-right: 10px; padding-left: 10px; }
            .user-menu { gap: 6px; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=6">
    <script src="/cust/theme.js?v=5" defer></script>
    <script src="/cust/cart-nav.js?v=1" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a class="dashboard-back-link" href="/index.php" aria-label="Back to home" title="Back to home">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M19 12H5M12 19l-7-7 7-7"></path>
                </svg>
            </a>
            <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                <span class="brand-mark" aria-hidden="true">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9v12h14V9M9 21v-7h6v7"></path>
                    </svg>
                </span>
                <span class="brand-name">BuddyDukaan</span>
            </a>
            <div class="user-menu">
                <div class="user-info">
                    <div class="user-name"><?= htmlspecialchars($customer['full_name'] ?? 'Customer') ?></div>
                    <div class="user-phone"><?= htmlspecialchars($customer['phone'] ?? '') ?></div>
                </div>
                <a href="/cust/cart.php" class="customer-cart-link" aria-label="Shopping cart" title="Cart">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                        <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                    </svg>
                    <span class="customer-cart-count" data-customer-cart-count hidden>0</span>
                </a>
                <a href="/cust/logout.php" class="btn btn-secondary">Logout</a>
                <details class="account-menu">
                    <summary class="account-menu-toggle" aria-label="Account options" title="Account options">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <path d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </summary>
                    <div class="account-menu-panel">
                        <div class="user-info">
                            <div class="user-name"><?= htmlspecialchars($customer['full_name'] ?? 'Customer') ?></div>
                            <div class="user-phone"><?= htmlspecialchars($customer['phone'] ?? '') ?></div>
                        </div>
                        <a href="/cust/logout.php" class="btn btn-secondary">Logout</a>
                    </div>
                </details>
            </div>
        </div>
    </header>

    <main>
        <section class="welcome-section">
            <h1>Welcome back, <?= htmlspecialchars(explode(' ', $customer['full_name'] ?? 'Customer')[0]) ?>! 👋</h1>
            <p>Your account is verified and ready to shop from local stores.</p>
        </section>

        <div class="dashboard-grid">
            <article class="card">
                <div class="card-icon green">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                        <circle cx="12" cy="10" r="2.5"></circle>
                    </svg>
                </div>
                <h3>Nearby Stores</h3>
                <p>Discover local shops and products near your location.</p>
                <div class="card-footer">
                    <a href="/index.php?nearby=1&amp;distance=2&amp;openLocation=1" class="btn btn-primary">Explore</a>
                </div>
            </article>

            <article class="card">
                <div class="card-icon blue">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <path d="M12 6v6l4 2"></path>
                    </svg>
                </div>
                <h3>Order History</h3>
                <p>View your past purchases and reorder favorites.</p>
                <div class="card-footer">
                    <a href="/cust/history.php" class="btn btn-secondary">View History</a>
                </div>
            </article>

            <article class="card">
                <div class="card-icon green">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                        <circle cx="12" cy="10" r="2.5"></circle>
                    </svg>
                </div>
                <h3>Saved Address</h3>
                <p>Manage your saved delivery addresses.</p>
                <div class="card-footer">
                    <a href="/cust/addresses.php" class="btn btn-secondary">Manage Addresses</a>
                </div>
            </article>

            <article class="card">
                <div class="card-icon green">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                        <circle cx="12" cy="7" r="4"></circle>
                    </svg>
                </div>
                <h3>Profile Settings</h3>
                <p>Manage your account details and preferences.</p>
                <div class="card-footer">
                    <a href="/cust/profile.php" class="btn btn-secondary">Edit Profile</a>
                </div>
            </article>
        </div>

        <section class="profile-section">
            <h2>Account Information</h2>
            <div class="profile-fields">
                <div class="profile-field">
                    <label>Full Name</label>
                    <value><?= htmlspecialchars($customer['full_name'] ?? 'Not set') ?></value>
                </div>
                <div class="profile-field">
                    <label>Phone Number</label>
                    <value><?= htmlspecialchars($customer['phone'] ?? '') ?></value>
                </div>
                <div class="profile-field">
                    <label>Email</label>
                    <value><?= htmlspecialchars($customer['email'] ?? 'Not set') ?></value>
                </div>
                <div class="profile-field">
                    <label>Account Status</label>
                    <value style="color: <?= $customer['is_verified'] ? 'var(--green)' : 'var(--orange)' ?>">
                        <?= $customer['is_verified'] ? 'Verified ✓' : 'Pending Verification' ?>
                    </value>
                </div>
                <div class="profile-field">
                    <label>Member Since</label>
                    <value><?= date('M d, Y', strtotime($customer['created_at'])) ?></value>
                </div>
            </div>
        </section>
    </main>
</body>
</html>