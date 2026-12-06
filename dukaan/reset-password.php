<?php
require_once __DIR__ . '/../src/Auth.php';

$auth = new Auth();
$token = $_GET['token'] ?? '';
$errors = [];
$success = false;
$formData = [];
$validToken = false;

if ($token) {
    // Validate token
    $databaseUrl = $_ENV['DATABASE_URL'] ?? '';
    $parsed = parse_url($databaseUrl);
    $host = $parsed['host'] ?? '';
    $port = $parsed['port'] ?? 5432;
    $dbname = ltrim($parsed['path'] ?? '', '/');
    $user = $parsed['user'] ?? '';
    $pass = $parsed['pass'] ?? '';

    $dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";
    if (isset($parsed['query'])) {
        parse_str($parsed['query'], $queryParams);
        if (isset($queryParams['sslmode'])) {
            $dsn .= ";sslmode={$queryParams['sslmode']}";
        }
    }

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $stmt = $pdo->prepare('SELECT id, email, full_name, reset_token_expires FROM users WHERE reset_token = ?');
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if ($user && new DateTime($user['reset_token_expires']) > new DateTime()) {
        $validToken = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $validToken) {
    $formData = $_POST;
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters';
    } elseif ($password !== $confirmPassword) {
        $errors[] = 'Passwords do not match';
    } else {
        $result = $auth->resetPassword($token, $password);
        if ($result['success']) {
            $success = true;
        } else {
            $errors = [$result['message']];
            $validToken = false;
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
    <title>Reset Password - BuddyDukaan</title>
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

        .reset-wrapper {
            width: 100%;
            max-width: 420px;
            background: var(--card);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            overflow: hidden;
        }

        .reset-header {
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
        .reset-header h1 { font-size: 1.75rem; font-weight: 700; color: var(--text); margin-bottom: 6px; letter-spacing: -0.02em; }
        .reset-header p { color: var(--text-muted); font-size: 0.95rem; }

        .reset-body { padding: 32px; }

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

        .password-toggle { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: none; border: none; padding: 4px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center; justify-content: center; transition: color var(--transition); }
        .password-toggle:hover { color: var(--text); }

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

        .reset-footer { text-align: center; padding: 20px 32px 32px; color: var(--text-muted); font-size: 0.8rem; border-top: 1px solid var(--border); background: var(--bg); }

        @media (max-width: 480px) {
            body { padding: 24px 12px; align-items: flex-start; min-height: auto; }
            .reset-wrapper { border-radius: var(--radius); }
            .reset-header { padding: 32px 24px 20px; }
            .reset-header h1 { font-size: 1.5rem; }
            .reset-body { padding: 24px; }
            .reset-footer { padding: 16px 24px 24px; }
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

    <main id="main" class="reset-wrapper" role="main">
        <!-- Header -->
        <header class="reset-header">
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
            <h1>Create new password</h1>
            <p>Your new password must be different from previous ones</p>
        </header>

        <!-- Body -->
        <div class="reset-body">
            <?php if (!$validToken): ?>
                <div class="alert alert-error" role="alert">
                    <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="15" y1="9" x2="9" y2="15"></line>
                        <line x1="9" y1="9" x2="15" y2="15"></line>
                    </svg>
                    <div>
                        <div class="alert-title">Invalid or expired reset link</div>
                        <p style="margin: 4px 0 0; font-size: 0.85rem;">This password reset link is invalid or has expired. Please request a new one.</p>
                    </div>
                </div>
                <div class="divider"><span>Actions</span></div>
                <a href="forgot-password.php" class="btn btn-primary">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
                    Request new reset link
                </a>
            <?php elseif ($success): ?>
                <div class="alert alert-success" role="alert">
                    <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                    <div>
                        <div class="alert-title">Password reset successful! 🎉</div>
                        <p style="margin: 4px 0 0; font-size: 0.85rem;">Your password has been updated. You can now sign in with your new password.</p>
                    </div>
                </div>
                <div class="divider"><span>Next step</span></div>
                <a href="login.php" class="btn btn-primary">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path><polyline points="10 17 15 12 10 7"></polyline><line x1="15" y1="12" x2="3" y2="12"></line></svg>
                    Sign in with new password
                </a>
            <?php else: ?>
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

                <form method="POST" action="" novalidate id="resetForm">
                    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

                    <div class="form-group">
                        <label for="password" class="required">New Password</label>
                        <div class="input-wrapper">
                            <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                            <input type="password" id="password" name="password" placeholder="••••••••" required autocomplete="new-password" minlength="8" aria-describedby="password_error">
                            <button type="button" class="password-toggle" aria-label="Show password" tabindex="-1">
                                <svg class="eye-open" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="eye-closed" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                            <div class="field-error" id="password_error" role="alert">Minimum 8 characters</div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirm_password" class="required">Confirm New Password</label>
                        <div class="input-wrapper">
                            <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                            <input type="password" id="confirm_password" name="confirm_password" placeholder="••••••••" required autocomplete="new-password" aria-describedby="confirm_password_error">
                            <button type="button" class="password-toggle" aria-label="Show password" tabindex="-1">
                                <svg class="eye-open" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="eye-closed" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                            <div class="field-error" id="confirm_password_error" role="alert">Passwords don't match</div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary" id="submitBtn">
                        <span class="btn-text">Reset password</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <footer class="reset-footer">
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
            const form = document.getElementById('resetForm');
            if (!form) return;

            const submitBtn = document.getElementById('submitBtn');
            const passwordInput = document.getElementById('password');
            const confirmPasswordInput = document.getElementById('confirm_password');
            const passwordToggles = document.querySelectorAll('.password-toggle');

            // Password visibility toggle
            passwordToggles.forEach(toggle => {
                toggle.addEventListener('click', function() {
                    const input = this.parentElement.querySelector('input');
                    const eyeOpen = this.querySelector('.eye-open');
                    const eyeClosed = this.querySelector('.eye-closed');
                    if (input.type === 'password') {
                        input.type = 'text';
                        eyeOpen.style.display = 'none';
                        eyeClosed.style.display = 'block';
                    } else {
                        input.type = 'password';
                        eyeOpen.style.display = 'block';
                        eyeClosed.style.display = 'none';
                    }
                });
            });

            const validators = {
                password: (val) => val.length >= 8 || 'Minimum 8 characters',
                confirm_password: (val) => val === passwordInput.value || 'Passwords don\'t match'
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

            confirmPasswordInput.addEventListener('input', () => validateField('confirm_password'));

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