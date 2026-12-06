<?php
require_once __DIR__ . '/../src/Auth.php';

$auth = new Auth();
$token = $_GET['token'] ?? '';
$result = null;

if ($token) {
    $result = $auth->verifyEmail($token);
    
    // If successful, redirect to login with success message
    if ($result && $result['success']) {
        header('Location: login.php?verified=1&email=' . urlencode($result['user']['email'] ?? ''));
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Verify your BuddyDukaan account email">
    <title>Verify Email - BuddyDukaan</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-primary: #ffffff;
            --bg-secondary: #f8fafc;
            --bg-tertiary: #f1f5f9;
            --text-primary: #0f172a;
            --text-secondary: #475569;
            --text-muted: #94a3b8;
            --accent-primary: #3b82f6;
            --accent-secondary: #06b6d4;
            --accent-tertiary: #22c55e;
            --accent-warm: #f59e0b;
            --error-color: #ef4444;
            --error-bg: #fef2f2;
            --success-color: #22c55e;
            --success-bg: #f0fdf4;
            --border-color: #e2e8f0;
            --shadow-sm: 0 1px 2px 0 rgb(0 0 0 / 0.05);
            --shadow-md: 0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1);
            --shadow-lg: 0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1);
            --shadow-xl: 0 20px 25px -5px rgb(0 0 0 / 0.1), 0 8px 10px -6px rgb(0 0 0 / 0.1);
            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 16px;
            --radius-xl: 24px;
            --transition-fast: 150ms ease;
            --transition-normal: 250ms ease;
        }

        [data-theme="ocean"] { --accent-primary: #0ea5e9; --accent-secondary: #06b6d4; --accent-tertiary: #14b8a6; --accent-warm: #f97316; }
        [data-theme="sunset"] { --accent-primary: #f97316; --accent-secondary: #fb923c; --accent-tertiary: #f43f5e; --accent-warm: #eab308; }
        [data-theme="forest"] { --accent-primary: #22c55e; --accent-secondary: #16a34a; --accent-tertiary: #0ea5e9; --accent-warm: #f59e0b; }
        [data-theme="violet"] { --accent-primary: #8b5cf6; --accent-secondary: #a855f7; --accent-tertiary: #ec4899; --accent-warm: #f59e0b; }
        [data-theme="rose"] { --accent-primary: #ec4899; --accent-secondary: #f43f5e; --accent-tertiary: #ef4444; --accent-warm: #f97316; }
        [data-theme="amber"] { --accent-primary: #f59e0b; --accent-secondary: #f97316; --accent-tertiary: #eab308; --accent-warm: #22c55e; }
        [data-theme="cyan"] { --accent-primary: #06b6d4; --accent-secondary: #0ea5e9; --accent-tertiary: #14b8a6; --accent-warm: #f59e0b; }
        [data-theme="indigo"] { --accent-primary: #6366f1; --accent-secondary: #8b5cf6; --accent-tertiary: #06b6d4; --accent-warm: #f59e0b; }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background-color: var(--bg-secondary);
            color: var(--text-primary);
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .skip-link {
            position: absolute; top: -100%; left: 50%; transform: translateX(-50%);
            background: var(--accent-primary); color: white; padding: 12px 24px;
            border-radius: var(--radius-md); z-index: 10000; text-decoration: none; font-weight: 600;
            transition: top var(--transition-fast);
        }
        .skip-link:focus { top: 16px; }

        .container { width: 100%; max-width: 1280px; margin: 0 auto; padding: 0 24px; flex: 1; display: flex; align-items: center; justify-content: center; }

        header { position: fixed; top: 0; left: 0; right: 0; background: rgba(255,255,255,0.9); backdrop-filter: blur(20px); border-bottom: 1px solid var(--border-color); z-index: 1000; }
        .header-inner { display: flex; align-items: center; justify-content: space-between; height: 72px; }
        .logo { display: flex; align-items: center; gap: 10px; text-decoration: none; color: var(--text-primary); font-weight: 800; font-size: 1.5rem; letter-spacing: -0.02em; }
        .logo-icon { width: 40px; height: 40px; border-radius: var(--radius-md); background: linear-gradient(135deg, var(--accent-primary), var(--accent-secondary)); display: flex; align-items: center; justify-content: center; color: white; font-size: 1.25rem; }

        .verify-card {
            width: 100%;
            max-width: 480px;
            background: white;
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-xl);
            border: 1px solid var(--border-color);
            overflow: hidden;
            animation: fadeInUp 0.6s ease forwards;
            opacity: 0;
        }

        @keyframes fadeInUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }

        .card-icon {
            width: 100px; height: 100px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            margin: 40px auto 24px;
            font-size: 48px;
        }
        .card-icon.success { background: linear-gradient(135deg, var(--success-color), #16a34a); color: white; }
        .card-icon.error { background: linear-gradient(135deg, var(--error-color), #dc2626); color: white; }
        .card-icon.pending { background: linear-gradient(135deg, var(--accent-warm), #f97316); color: white; animation: pulse 2s infinite; }
        @keyframes pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0.4); } 50% { box-shadow: 0 0 0 20px rgba(245, 158, 11, 0); } }

        .card-content { padding: 0 40px 48px; text-align: center; }
        .card-content h1 { font-size: 28px; font-weight: 800; color: var(--text-primary); margin-bottom: 12px; letter-spacing: -0.02em; }
        .card-content p { font-size: 16px; color: var(--text-secondary); margin-bottom: 24px; line-height: 1.7; }
        .card-content .detail { background: var(--bg-secondary); border-radius: var(--radius-md); padding: 16px; margin: 24px 0; font-size: 14px; color: var(--text-secondary); }
        .card-content .detail strong { color: var(--text-primary); display: block; margin-bottom: 4px; }

        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 16px 32px; border-radius: var(--radius-md); font-weight: 600; font-size: 1rem; text-decoration: none; border: none; cursor: pointer; transition: all var(--transition-fast); }
        .btn-primary { background: linear-gradient(135deg, var(--accent-primary), var(--accent-secondary)); color: white; box-shadow: var(--shadow-md); width: 100%; max-width: 300px; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: var(--shadow-lg); }
        .btn-secondary { background: var(--bg-tertiary); color: var(--text-primary); border: 1px solid var(--border-color); width: 100%; max-width: 300px; margin-top: 12px; }
        .btn-secondary:hover { background: var(--border-color); }

        .divider { display: flex; align-items: center; gap: 16px; margin: 24px 0; }
        .divider::before, .divider::after { content: ''; flex: 1; height: 1px; background: var(--border-color); }
        .divider span { font-size: 13px; color: var(--text-muted); font-weight: 500; text-transform: uppercase; letter-spacing: 0.05em; }

        footer { background: var(--bg-primary); border-top: 1px solid var(--border-color); padding: 32px 0; margin-top: auto; }
        .footer-inner { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; }
        .footer-brand { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 1.125rem; color: var(--text-primary); }
        .footer-brand .logo-icon { width: 32px; height: 32px; font-size: 1rem; }
        .footer-links { display: flex; gap: 24px; }
        .footer-links a { color: var(--text-secondary); text-decoration: none; font-size: 13px; transition: color var(--transition-fast); }
        .footer-links a:hover { color: var(--accent-primary); }
        .footer-copyright { font-size: 12px; color: var(--text-muted); }

        @media (max-width: 640px) {
            .container { padding: 0 16px; align-items: flex-start; padding-top: 100px; padding-bottom: 40px; }
            .card-icon { width: 80px; height: 80px; font-size: 40px; margin: 32px auto 20px; }
            .card-content { padding: 0 24px 40px; }
            .card-content h1 { font-size: 24px; }
            .footer-inner { flex-direction: column; text-align: center; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; transition-duration: 0.01ms !important; }
        }
        :focus:not(:focus-visible) { outline: none; }
        :focus-visible { outline: 2px solid var(--accent-primary); outline-offset: 2px; }
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to main content</a>

    <header role="banner">
        <div class="container header-inner" style="max-width: 480px; flex: none;">
            <a href="/dukaan.html" class="logo" aria-label="BuddyDukaan Home">
                <span class="logo-icon" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path>
                        <path d="M3 20V8"></path>
                        <path d="M21 20V8"></path>
                    </svg>
                </span>
                BuddyDukaan
            </a>
        </div>
    </header>

    <main id="main" role="main">
        <div class="container">
            <div class="verify-card" role="main">
                <?php if ($result && !$result['success']): ?>
                    <!-- Error State -->
                    <div class="card-icon error" aria-hidden="true">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="15" y1="9" x2="9" y2="15"></line>
                            <line x1="9" y1="9" x2="15" y2="15"></line>
                        </svg>
                    </div>
                    <div class="card-content">
                        <h1>Verification Failed</h1>
                        <p><?= htmlspecialchars($result['message'] ?? 'Invalid or expired verification link') ?></p>
                        <div class="divider"><span>What you can do</span></div>
                        <a href="signup.php" class="btn btn-primary">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
                            Create New Account
                        </a>
                        <a href="login.php" class="btn btn-secondary">Already have an account? Sign In</a>
                    </div>

                <?php else: ?>
                    <!-- Pending/Invalid State -->
                    <div class="card-icon pending" aria-hidden="true">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <path d="M12 6v6l4 2"></path>
                        </svg>
                    </div>
                    <div class="card-content">
                        <h1>Verify Your Email</h1>
                        <p>Please check your inbox for the verification email we sent you. Click the link in that email to verify your account.</p>
                        <div class="detail">
                            <strong>Didn't receive the email?</strong>
                            Check your spam folder, or try signing up again.
                        </div>
                        <div class="divider"><span>Actions</span></div>
                        <a href="signup.php" class="btn btn-primary">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
                            Sign Up Again
                        </a>
                        <a href="login.php" class="btn btn-secondary">Already have an account? Sign In</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <footer role="contentinfo">
        <div class="container footer-inner" style="max-width: 480px;">
            <div class="footer-brand">
                <span class="logo-icon" aria-hidden="true">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path>
                        <path d="M3 20V8"></path>
                        <path d="M21 20V8"></path>
                    </svg>
                </span>
                BuddyDukaan
            </div>
            <nav class="footer-links" aria-label="Footer">
                <a href="mailto:support@buddydukaan.com?subject=Terms%20of%20Service">Terms</a>
                <a href="mailto:support@buddydukaan.com?subject=Privacy%20Policy">Privacy</a>
                <a href="mailto:support@buddydukaan.com">Contact</a>
            </nav>
            <p class="footer-copyright">&copy; 2025 BuddyDukaan. All rights reserved.</p>
        </div>
    </footer>

    <script>
        // Theme System
        (function() {
            const themes = ['ocean', 'sunset', 'forest', 'violet', 'rose', 'amber', 'cyan', 'indigo'];
            const savedTheme = sessionStorage.getItem('buddydukaan-theme');
            let theme;
            if (savedTheme) {
                const availableThemes = themes.filter(t => t !== savedTheme);
                theme = availableThemes[Math.floor(Math.random() * availableThemes.length)];
            } else {
                theme = themes[Math.floor(Math.random() * themes.length)];
            }
            document.documentElement.setAttribute('data-theme', theme);
            sessionStorage.setItem('buddydukaan-theme', theme);
        })();
    </script>
</body>
</html>