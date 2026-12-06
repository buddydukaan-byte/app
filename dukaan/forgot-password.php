<?php
require_once __DIR__ . '/../src/Auth.php';

$auth = new Auth();
$errors = [];
$success = false;
$formData = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = $_POST;
    $email = strtolower(trim($_POST['email'] ?? ''));
    
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address';
    } else {
        $result = $auth->requestPasswordReset($email);
        if ($result['success']) {
            $success = true;
        } else {
            $errors = [$result['message']];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Reset your BuddyDukaan account password">
    <title>Forgot Password - BuddyDukaan</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #fafafa;
            --card: #ffffff;
            --text: #111827;
            --text-muted: #6b7280;
            --border: #e5e7eb;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-light: #eff6ff;
            --error: #dc2626;
            --error-bg: #fef2f2;
            --success: #16a34a;
            --success-bg: #f0fdf4;
            --shadow: 0 1px 3px rgba(0,0,0,0.08), 0 1px 2px rgba(0,0,0,0.06);
            --shadow-lg: 0 10px 25px rgba(0,0,0,0.1), 0 4px 6px rgba(0,0,0,0.05);
            --radius: 12px;
            --radius-sm: 8px;
            --transition: 150ms ease;
        }

        [data-theme="ocean"] { --primary: #0284c7; --primary-hover: #0369a1; --primary-light: #e0f2fe; }
        [data-theme="sunset"] { --primary: #ea580c; --primary-hover: #c2410c; --primary-light: #ffedd5; }
        [data-theme="forest"] { --primary: #16a34a; --primary-hover: #15803d; --primary-light: #dcfce7; }
        [data-theme="violet"] { --primary: #7c3aed; --primary-hover: #6d28d9; --primary-light: #f5f3ff; }
        [data-theme="rose"] { --primary: #e11d48; --primary-hover: #be123c; --primary-light: #fff1f2; }
        [data-theme="amber"] { --primary: #d97706; --primary-hover: #b45309; --primary-light: #fffbeb; }
        [data-theme="cyan"] { --primary: #0891b2; --primary-hover: #0e7490; --primary-light: #ecfeff; }
        [data-theme="indigo"] { --primary: #4f46e5; --primary-hover: #4338ca; --primary-light: #eef2ff; }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        html { -webkit-font-smoothing: antialiased; }
        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 48px 16px;
        }

        .skip-link {
            position: absolute; top: -100%; left: 50%; transform: translateX(-50%);
            background: var(--primary); color: white; padding: 12px 24px;
            border-radius: var(--radius-sm); z-index: 10000; text-decoration: none; font-weight: 600;
        }
        .skip-link:focus { top: 16px; }

        .forgot-wrapper {
            width: 100%;
            max-width: 420px;
            background: var(--card);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            overflow: hidden;
        }

        .forgot-header {
            text-align: center;
            padding: 40px 32px 24px;
            border-bottom: 1px solid var(--border);
        }
        .logo {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: var(--text);
            font-weight: 700;
            font-size: 1.5rem;
            letter-spacing: -0.02em;
            margin-bottom: 24px;
        }
        .logo-mark {
            width: 40px; height: 40px; border-radius: 10px;
            background: linear-gradient(135deg, var(--primary), var(--primary-hover));
            display: flex; align-items: center; justify-content: center; color: white; font-size: 1.25rem;
        }
        .forgot-header h1 { font-size: 1.75rem; font-weight: 700; color: var(--text); margin-bottom: 6px; letter-spacing: -0.02em; }
        .forgot-header p { color: var(--text-muted); font-size: 0.95rem; }

        .forgot-body { padding: 32px; }

        .alert { display: flex; gap: 10px; padding: 14px 16px; border-radius: var(--radius-sm); margin-bottom: 20px; font-size: 0.9rem; }
        .alert-error { background: var(--error-bg); color: var(--error); border: 1px solid #fecaca; }
        .alert-success { background: var(--success-bg); color: var(--success); border: 1px solid #bbf7d0; }
        .alert-icon { flex-shrink: 0; width: 18px; height: 18px; margin-top: 2px; }
        .alert-title { font-weight: 600; }

        .form-group { margin-bottom: 20px; }
        label { display: block; font-size: 0.875rem; font-weight: 500; color: var(--text); margin-bottom: 6px; }
        .required::after { content: ' *'; color: var(--error); }

        .input-wrapper { position: relative; }
        .input-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); width: 18px; height: 18px; color: var(--text-muted); pointer-events: none; transition: color var(--transition); }
        input {
            width: 100%; padding: 12px 14px 12px 44px; font-size: 1rem; font-family: inherit;
            border: 1px solid var(--border); border-radius: var(--radius-sm);
            background: var(--card); color: var(--text);
            transition: border-color var(--transition), box-shadow var(--transition);
        }
        input::placeholder { color: var(--text-muted); opacity: 0.7; }
        input:hover { border-color: #d1d5db; }
        input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); }
        input:focus + .input-icon { color: var(--primary); }
        input.error { border-color: var(--error); }
        input.error:focus { box-shadow: 0 0 0 3px rgba(220,38,38,0.1); }

        .field-error { display: none; margin-top: 6px; font-size: 0.8rem; color: var(--error); }
        .field-error.visible { display: block; }

        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 100%; padding: 14px 20px; border-radius: var(--radius-sm); font-weight: 600; font-size: 1rem; text-decoration: none; border: none; cursor: pointer; transition: all var(--transition); }
        .btn-primary { background: var(--primary); color: white; box-shadow: 0 1px 2px rgba(37,99,235,0.2); }
        .btn-primary:hover { background: var(--primary-hover); transform: translateY(-1px); box-shadow: 0 4px 12px rgba(37,99,235,0.25); }
        .btn-primary:active { transform: translateY(0); }
        .btn-primary:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }
        .btn-loader { display: none; width: 18px; height: 18px; border: 2px solid rgba(255,255,255,0.3); border-top-color: white; border-radius: 50%; animation: spin 0.8s linear infinite; }
        .btn.loading .btn-text { display: none; }
        .btn.loading .btn-loader { display: block; }
        @keyframes spin { to { transform: rotate(360deg); } }

        .divider { display: flex; align-items: center; gap: 14px; margin: 24px 0; }
        .divider::before, .divider::after { content: ''; flex: 1; height: 1px; background: var(--border); }
        .divider span { font-size: 0.75rem; color: var(--text-muted); font-weight: 500; text-transform: uppercase; letter-spacing: 0.05em; }

        .login-link { text-align: center; font-size: 0.9rem; color: var(--text-muted); }
        .login-link a { color: var(--primary); font-weight: 600; text-decoration: none; }
        .login-link a:hover { text-decoration: underline; }

        .forgot-footer { text-align: center; padding: 20px 32px 32px; color: var(--text-muted); font-size: 0.8rem; border-top: 1px solid var(--border); background: var(--bg); }

        @media (max-width: 480px) {
            body { padding: 24px 12px; align-items: flex-start; min-height: auto; }
            .forgot-wrapper { border-radius: var(--radius); }
            .forgot-header { padding: 32px 24px 20px; }
            .forgot-header h1 { font-size: 1.5rem; }
            .forgot-body { padding: 24px; }
            .forgot-footer { padding: 16px 24px 24px; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; transition-duration: 0.01ms !important; }
        }
        :focus:not(:focus-visible) { outline: none; }
        :focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to main content</a>

    <main id="main" class="forgot-wrapper" role="main">
        <!-- Header -->
        <header class="forgot-header">
            <a href="/dukaan.html" class="logo" aria-label="BuddyDukaan Home">
                <span class="logo-mark" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 20V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 20z"></path>
                        <path d="M3 20V8"></path>
                        <path d="M21 20V8"></path>
                    </svg>
                </span>
                BuddyDukaan
            </a>
            <h1>Forgot password?</h1>
            <p>Enter your email and we'll send you a reset link</p>
        </header>

        <!-- Body -->
        <div class="forgot-body">
            <?php if (!empty($errors)): ?>
                <div class="alert alert-error" role="alert">
                    <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="15" y1="9" x2="9" y2="15"></line>
                        <line x1="9" y1="9" x2="15" y2="15"></line>
                    </svg>
                    <div>
                        <div class="alert-title"><?= htmlspecialchars($errors[0]) ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success" role="alert">
                    <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                    <div>
                        <div class="alert-title">Check your email! 📧</div>
                        <p style="margin: 4px 0 0; font-size: 0.85rem;">We've sent a password reset link to <strong><?= htmlspecialchars($formData['email'] ?? '') ?></strong>. The link expires in 1 hour.</p>
                    </div>
                </div>
            <?php else: ?>
                <form method="POST" action="" novalidate id="forgotForm">
                    <div class="form-group">
                        <label for="email" class="required">Email Address</label>
                        <div class="input-wrapper">
                            <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                            <input type="email" id="email" name="email" placeholder="ramesh@kirana.com" value="<?= htmlspecialchars($formData['email'] ?? '') ?>" required autocomplete="email" aria-describedby="email_error">
                            <div class="field-error" id="email_error" role="alert">Enter a valid email address</div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary" id="submitBtn">
                        <span class="btn-text">Send reset link</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

                <div class="divider"><span>Or</span></div>

                <p class="login-link">Remember your password? <a href="login.php">Sign in</a></p>
            <?php endif; ?>
        </div>

        <footer class="forgot-footer">
            <p>&copy; 2025 BuddyDukaan. All rights reserved.</p>
        </footer>
    </main>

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

        // Form Validation
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('forgotForm');
            if (!form) return;

            const submitBtn = document.getElementById('submitBtn');

            const validators = {
                email: (val) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val.trim()) || 'Enter a valid email address'
            };

            function validateField(name) {
                const input = document.getElementById(name);
                const errorEl = document.getElementById(name + '_error');
                if (!input || !validators[name]) return true;

                const error = validators[name](input.value);
                const isValid = error === true;

                input.classList.toggle('error', !isValid);
                if (errorEl) {
                    errorEl.textContent = isValid ? '' : error;
                    errorEl.classList.toggle('visible', !isValid);
                }
                return isValid;
            }

            Object.keys(validators).forEach(name => {
                const input = document.getElementById(name);
                if (input) {
                    input.addEventListener('blur', () => validateField(name));
                    input.addEventListener('input', () => {
                        if (input.classList.contains('error')) validateField(name);
                    });
                }
            });

            form.addEventListener('submit', function(e) {
                let isValid = true;
                Object.keys(validators).forEach(name => {
                    if (!validateField(name)) isValid = false;
                });

                if (!isValid) {
                    e.preventDefault();
                    const firstError = form.querySelector('.error');
                    if (firstError) firstError.focus();
                    return;
                }

                submitBtn.classList.add('loading');
                submitBtn.disabled = true;
            });
        });
    </script>
</body>
</html>