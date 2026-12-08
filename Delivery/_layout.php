<?php

function deliveryPortalStart(string $title, DeliveryAuth $auth, ?array $person = null): void
{
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#17613a">
        <title><?= DeliveryAuth::escape($title) ?> | BuddyDukaan Delivery</title>
        <style>
            :root { font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #17211b; background: #f3f7f4; }
            * { box-sizing: border-box; }
            body { min-height: 100vh; margin: 0; }
            header { min-height: 68px; padding: 14px max(18px, calc((100% - 1040px) / 2)); background: #fff; border-bottom: 1px solid #e1e9e2; display: flex; align-items: center; justify-content: space-between; gap: 18px; }
            .brand { display: grid; gap: 2px; color: var(--primary-hover); text-decoration: none; }
            .brand small { color: #647168; font-size: .75rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
            nav { display: flex; align-items: center; gap: 16px; }
            a { color: var(--primary-hover); font-weight: 650; }
            nav a { text-decoration: none; }
            main { max-width: 1040px; margin: 36px auto; padding: 0 18px; }
            .auth-wrap { max-width: 540px; margin: 46px auto; }
            .card { background: #fff; border: 1px solid #e1e9e2; border-radius: 16px; padding: 26px; margin-bottom: 18px; box-shadow: 0 10px 28px rgba(22, 50, 31, .06); }
            h1 { margin: 0 0 8px; font-size: 1.65rem; }
            h2 { margin: 0 0 12px; font-size: 1.15rem; }
            p { color: #647168; line-height: 1.55; }
            form { display: grid; gap: 15px; }
            label { display: grid; gap: 7px; color: #35443a; font-size: .92rem; font-weight: 650; }
            input { width: 100%; padding: 12px; border: 1px solid #ccd8ce; border-radius: 9px; font: inherit; }
            input:focus { outline: 3px solid var(--primary-light); border-color: var(--primary); }
            button, .button { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 10px 16px; border: 0; border-radius: 9px; background: var(--primary); color: #fff; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
            button.secondary, .button.secondary { background: var(--primary-light); color: var(--primary-hover); }
            .notice { padding: 13px 15px; border-radius: 10px; margin: 16px 0; background: var(--primary-light); color: var(--primary-hover); line-height: 1.5; }
            .notice.error { background: #fff0ef; color: #a42b24; }
            .field-help, .muted { color: #647168; font-size: .88rem; }
            .links { display: flex; flex-wrap: wrap; gap: 12px 18px; margin-top: 20px; }
            .summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; }
            .summary > div { padding: 14px; border: 1px solid #e5ece6; border-radius: 10px; }
            .summary strong { display: block; margin-bottom: 5px; }
            @media (max-width: 620px) { header { align-items: flex-start; flex-direction: column; } main { margin: 22px auto; } .card { padding: 20px; } .auth-wrap { margin: 18px auto; } }
        </style>
        <link rel="stylesheet" href="/cust/theme.css?v=4">
        <script src="/cust/theme.js?v=4" defer></script>
    </head>
    <body>
    <header>
        <a class="brand" href="/Delivery/">
            <strong>BuddyDukaan</strong>
            <small>Delivery partner portal</small>
        </a>
        <nav aria-label="Delivery portal navigation">
            <?php if ($person !== null): ?>
                <a href="dashboard.php">Dashboard</a>
                <span class="muted"><?= DeliveryAuth::escape($person['full_name']) ?></span>
                <form method="post" action="logout.php" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= DeliveryAuth::escape($auth->csrfToken()) ?>">
                    <button class="secondary" type="submit">Sign out</button>
                </form>
            <?php else: ?>
                <a href="index.php">Sign in</a>
                <a href="signup.php">Create account</a>
            <?php endif; ?>
        </nav>
    </header>
    <?php
}

function deliveryPortalEnd(): void
{
    ?>
    </body>
    </html>
    <?php
}
