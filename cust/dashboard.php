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
            color: var(--green-dark);
            font-size: 1.25rem;
            font-weight: 800;
            text-decoration: none;
        }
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

                /* Floating Cart Button (FAB) */
                .cart-fab {
                    position: fixed;
                    bottom: 24px;
                    right: 24px;
                    z-index: 100;
                    width: 56px;
                    height: 56px;
                    border-radius: 50%;
                    background: var(--green);
                    color: white;
                    border: none;
                    box-shadow: 0 4px 20px rgba(24, 122, 69, 0.4);
                    cursor: move;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    transition: transform .2s ease, box-shadow .2s ease, background .15s ease;
                    touch-action: none;
                    text-decoration: none;
                }
                .cart-fab:hover {
                    background: var(--green-dark);
                    transform: scale(1.05);
                    box-shadow: 0 6px 28px rgba(24, 122, 69, 0.5);
                }
                .cart-fab:active {
                    transform: scale(0.95);
                }
                .cart-fab.dragging {
                    transition: none;
                    z-index: 1000;
                }
                .cart-fab svg {
                    width: 24px;
                    height: 24px;
                    pointer-events: none;
                }
                .cart-fab-count {
                    position: absolute;
                    top: -2px;
                    right: -2px;
                    min-width: 20px;
                    height: 20px;
                    padding: 0 6px;
                    border-radius: 10px;
                    background: var(--orange);
                    color: white;
                    font-size: .7rem;
                    font-weight: 700;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    pointer-events: none;
                }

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
            .header-inner { flex-wrap: wrap; gap: 12px; }
            .user-info { display: none; }
            .dashboard-grid { grid-template-columns: 1fr; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                <span class="brand-mark" aria-hidden="true">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 10.5 12 3l9 7.5"></path>
                        <path d="M5 9v12h14V9M9 21v-7h6v7"></path>
                    </svg>
                </span>
                BuddyDukaan
            </a>
            <div class="user-menu">
                <div class="user-info">
                    <div class="user-name"><?= htmlspecialchars($customer['full_name'] ?? 'Customer') ?></div>
                    <div class="user-phone"><?= htmlspecialchars($customer['phone'] ?? '') ?></div>
                </div>
                <a href="/cust/logout.php" class="btn btn-secondary">Logout</a>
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

        <!-- Floating Cart Button (FAB) -->
        <a class="cart-fab" href="/cust/cart.php" id="cartFab" aria-label="Shopping Cart">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M3 3h2l.4 2M7 13h10l.4-2M11 15l.4-2M15 13l.4-2M19 13l.4-2M6 8l.4 2M10 11l.4 2M14 11l.4 2M18 11l.4 2M2 4l20.56-4.1A2 2 0 0 1 22 4H2z"></path>
                        <path d="M2 10h20a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2z"></path>
            </svg>
            <span class="cart-fab-count" id="cartFabCount">0</span>
        </a>

        <script>
            // Update cart count on dashboard
            async function updateCartCount() {
                try {
                    const response = await fetch('/dukaan/api/customer-catalog.php?action=cart_count');
                    const result = await response.json();
                    if (result.success) {
                        const cartFabCount = document.getElementById('cartFabCount');
                        if (cartFabCount) cartFabCount.textContent = result.count || 0;
                    }
                } catch (error) {
                    console.error('Cart count update failed:', error);
                }
            }

            // Make floating cart button draggable
            function initDraggableCartFab() {
                const cartFab = document.getElementById('cartFab');
                if (!cartFab) return;

                let isDragging = false;
                let startX, startY;
                let initialX, initialY;
                let hasMoved = false;

                // Load saved position from localStorage
                const savedPos = localStorage.getItem('cartFabPosition');
                if (savedPos) {
                    try {
                        const pos = JSON.parse(savedPos);
                        cartFab.style.right = 'auto';
                        cartFab.style.bottom = 'auto';
                        cartFab.style.left = pos.x + 'px';
                        cartFab.style.top = pos.y + 'px';
                    } catch (e) {
                        console.warn('Failed to parse saved cart position');
                    }
                }

                const onPointerDown = (e) => {
                    if (e.button !== 0 && e.type !== 'touchstart') return;
                
                    isDragging = true;
                    hasMoved = false;
                    cartFab.classList.add('dragging');
                
                    const rect = cartFab.getBoundingClientRect();
                    initialX = rect.left;
                    initialY = rect.top;
                
                    if (e.type === 'touchstart') {
                        startX = e.touches[0].clientX;
                        startY = e.touches[0].clientY;
                    } else {
                        startX = e.clientX;
                        startY = e.clientY;
                    }
                
                    e.preventDefault();
                };

                const onPointerMove = (e) => {
                    if (!isDragging) return;
                
                    let clientX, clientY;
                    if (e.type === 'touchmove') {
                        clientX = e.touches[0].clientX;
                        clientY = e.touches[0].clientY;
                    } else {
                        clientX = e.clientX;
                        clientY = e.clientY;
                    }
                
                    const deltaX = clientX - startX;
                    const deltaY = clientY - startY;
                
                    if (Math.abs(deltaX) > 5 || Math.abs(deltaY) > 5) {
                        hasMoved = true;
                    }
                
                    let newX = initialX + deltaX;
                    let newY = initialY + deltaY;
                
                    const fabRect = cartFab.getBoundingClientRect();
                    const maxX = window.innerWidth - fabRect.width;
                    const maxY = window.innerHeight - fabRect.height;
                
                    newX = Math.max(0, Math.min(newX, maxX));
                    newY = Math.max(0, Math.min(newY, maxY));
                
                    cartFab.style.right = 'auto';
                    cartFab.style.bottom = 'auto';
                    cartFab.style.left = newX + 'px';
                    cartFab.style.top = newY + 'px';
                };

                const onPointerUp = () => {
                    if (!isDragging) return;
                    isDragging = false;
                    cartFab.classList.remove('dragging');
                
                    if (hasMoved) {
                        const rect = cartFab.getBoundingClientRect();
                        localStorage.setItem('cartFabPosition', JSON.stringify({
                            x: rect.left,
                            y: rect.top
                        }));
                    }
                };

                cartFab.addEventListener('mousedown', onPointerDown);
                document.addEventListener('mousemove', onPointerMove);
                document.addEventListener('mouseup', onPointerUp);
            
                cartFab.addEventListener('touchstart', onPointerDown, { passive: false });
                document.addEventListener('touchmove', onPointerMove, { passive: false });
                document.addEventListener('touchend', onPointerUp);
            
                cartFab.addEventListener('click', (e) => {
                    if (hasMoved) {
                        e.preventDefault();
                        e.stopPropagation();
                    }
                });
            }

            // Initialize
            updateCartCount();
            initDraggableCartFab();
        </script>
</body>
</html>