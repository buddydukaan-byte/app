<header class="customer-site-header">
    <div class="customer-header-inner">
        <a class="customer-brand" href="../index.php" aria-label="BuddyDukaan home">
            <span class="customer-brand-mark" aria-hidden="true">B</span>
            <span>BuddyDukaan</span>
        </a>
        <nav class="customer-main-nav" aria-label="Customer navigation">
            <a
                class="customer-nav-link<?= ($customerNavActive ?? '') === 'shop' ? ' is-active' : '' ?>"
                href="dashboard.php"
                <?= ($customerNavActive ?? '') === 'shop' ? 'aria-current="page"' : '' ?>
            >Shop</a>
            <a
                class="customer-nav-link<?= ($customerNavActive ?? '') === 'orders' ? ' is-active' : '' ?>"
                href="history.php"
                <?= ($customerNavActive ?? '') === 'orders' ? 'aria-current="page"' : '' ?>
            >My orders</a>
            <a
                class="customer-nav-link<?= ($customerNavActive ?? '') === 'account' ? ' is-active' : '' ?>"
                href="profile.php"
                <?= ($customerNavActive ?? '') === 'account' ? 'aria-current="page"' : '' ?>
            >Account</a>
        </nav>
        <div class="customer-header-actions">
            <label class="customer-theme-picker">
                <span>Theme</span>
                <select data-theme-picker aria-label="Choose color theme">
                    <option value="forest">Forest</option>
                    <option value="ocean">Ocean</option>
                    <option value="sunset">Sunset</option>
                    <option value="violet">Violet</option>
                    <option value="rose">Rose</option>
                    <option value="amber">Amber</option>
                    <option value="cyan">Cyan</option>
                    <option value="indigo">Indigo</option>
                </select>
            </label>
            <a class="customer-cart-link" href="cart.php" aria-label="Shopping cart" title="Cart">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                <span class="customer-cart-count" data-customer-cart-count hidden>0</span>
            </a>
        </div>
    </div>
</header>
