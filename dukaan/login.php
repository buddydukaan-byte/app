<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();
require_once __DIR__ . '/../src/Auth.php';

$auth = new Auth();
$errors = [];
$success = false;
$formData = [];
$needsVerification = false;
$verificationEmail = '';
$canResend = false;
$resendAfter = 0;

// Check for verification success redirect
$verified = isset($_GET['verified']) && $_GET['verified'] === '1';
$verifiedEmail = $_GET['email'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = $_POST;
    $result = $auth->login($_POST['email'] ?? '', $_POST['password'] ?? '');
    
    if ($result['success']) {
        // Set session
        session_regenerate_id(true);
        $_SESSION['user_id'] = $result['user']['id'];
        $_SESSION['user_email'] = $result['user']['email'];
        $_SESSION['user_name'] = $result['user']['full_name'];
        $_SESSION['shop_name'] = $result['user']['shop_name'];
        
        // Redirect to dashboard after successful login
        header('Location: Dashboard.php');
        exit;
    } else {
        $errors = [$result['message']];
        if (isset($result['needs_verification']) && $result['needs_verification']) {
            $needsVerification = true;
            $verificationEmail = $result['email'] ?? '';
            $canResend = $result['can_resend'] ?? false;
            $resendAfter = $result['resend_after'] ?? 0;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Sign in to your BuddyDukaan account">
    <title>Sign In - BuddyDukaan</title>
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

        .login-wrapper {
            width: 100%;
            max-width: 420px;
            background: var(--card);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            overflow: hidden;
        }

        .login-header {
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
        .login-header h1 { font-size: 1.75rem; font-weight: 700; color: var(--text); margin-bottom: 6px; letter-spacing: -0.02em; }
        .login-header p { color: var(--text-muted); font-size: 0.95rem; }

        .login-body { padding: 32px; }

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

        .form-options { display: flex; align-items: center; justify-content: space-between; margin: 8px 0 24px; }
        .checkbox-wrapper { display: flex; align-items: center; gap: 8px; }
        .checkbox-input { position: absolute; opacity: 0; pointer-events: none; }
        .checkbox-custom { width: 18px; height: 18px; border: 1.5px solid var(--border); border-radius: 5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: all var(--transition); background: var(--card); }
        .checkbox-input:checked + .checkbox-custom { background: var(--primary); border-color: var(--primary); }
        .checkbox-input:checked + .checkbox-custom svg { opacity: 1; transform: scale(1); }
        .checkbox-custom svg { width: 12px; height: 12px; color: white; opacity: 0; transform: scale(0.5); transition: all var(--transition); }
        .checkbox-input:focus-visible + .checkbox-custom { outline: 2px solid var(--primary); outline-offset: 2px; }
        .checkbox-label { font-size: 0.85rem; color: var(--text-muted); cursor: pointer; }

        .forgot-link { font-size: 0.875rem; color: var(--primary); text-decoration: none; font-weight: 500; }
        .forgot-link:hover { text-decoration: underline; }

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

        .signup-link { text-align: center; font-size: 0.9rem; color: var(--text-muted); }
        .signup-link a { color: var(--primary); font-weight: 600; text-decoration: none; }
        .signup-link a:hover { text-decoration: underline; }

        .login-footer { text-align: center; padding: 20px 32px 32px; color: var(--text-muted); font-size: 0.8rem; border-top: 1px solid var(--border); background: var(--bg); }

        @media (max-width: 480px) {
            body { padding: 24px 12px; align-items: flex-start; min-height: auto; }
            .login-wrapper { border-radius: var(--radius); }
            .login-header { padding: 32px 24px 20px; }
            .login-header h1 { font-size: 1.5rem; }
            .login-body { padding: 24px; }
            .login-footer { padding: 16px 24px 24px; }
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

    <main id="main" class="login-wrapper" role="main">
        <!-- Header -->
        <header class="login-header">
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
            <h1>Welcome back</h1>
            <p>Sign in to your account</p>
        </header>

        <!-- Body -->
        <div class="login-body">
                    <?php if ($verified): ?>
                        <div class="alert alert-success" role="alert">
                            <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                <polyline points="22 4 12 14.01 9 11.01"></polyline>
                            </svg>
                            <div>
                                <div class="alert-title">Email verified successfully! 🎉</div>
                                <p style="margin: 4px 0 0; font-size: 0.85rem;">You can now sign in with your account.</p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($needsVerification): ?>
                        <div class="alert alert-warning" role="alert" style="background: #fffbeb; color: #92400e; border: 1px solid #fde68a;">
                            <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                                <line x1="12" y1="9" x2="12" y2="13"></line>
                                <line x1="12" y1="17" x2="12.01" y2="17"></line>
                            </svg>
                            <div>
                                <div class="alert-title">Email not verified</div>
                                <p style="margin: 4px 0 0; font-size: 0.85rem;"><?= htmlspecialchars($errors[0]) ?></p>
                                <?php if ($canResend): ?>
                                    <div style="margin-top: 16px;">
                                        <button type="button" class="btn btn-secondary" id="resendBtn" style="width: auto; padding: 10px 20px; font-size: 0.875rem;" disabled>
                                            <span id="resendText">Resend verification email</span>
                                            <span id="resendTimer" style="display: none;"></span>
                                        </button>
                                        <p style="margin: 8px 0 0; font-size: 0.75rem; color: var(--text-muted);">We've sent a new verification link to <strong><?= htmlspecialchars($verificationEmail) ?></strong>. Check your inbox (and spam folder).</p>
                                    </div>
                                <?php else: ?>
                                    <p style="margin: 8px 0 0; font-size: 0.85rem;">A verification link was already sent to <strong><?= htmlspecialchars($verificationEmail) ?></strong>. Check your inbox (and spam folder).</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php elseif (!empty($errors)): ?>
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

            <form method="POST" action="" novalidate id="loginForm">
                <div class="form-group">
                    <label for="email" class="required">Email</label>
                    <div class="input-wrapper">
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                        <input type="email" id="email" name="email" placeholder="ramesh@kirana.com" value="<?= htmlspecialchars($formData['email'] ?? '') ?>" required autocomplete="email" aria-describedby="email_error">
                        <div class="field-error" id="email_error" role="alert">Enter your email address</div>
                    </div>
                </div>

                <div class="form-group">
                    <label for="password" class="required">Password</label>
                    <div class="input-wrapper">
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                        <input type="password" id="password" name="password" placeholder="••••••••" required autocomplete="current-password" aria-describedby="password_error">
                        <button type="button" class="password-toggle" aria-label="Show password" tabindex="-1">
                            <svg class="eye-open" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-closed" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                        <div class="field-error" id="password_error" role="alert">Enter your password</div>
                    </div>
                </div>

                <div class="form-options">
                    <div class="checkbox-wrapper">
                        <input type="checkbox" id="remember" name="remember" class="checkbox-input">
                        <span class="checkbox-custom" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                        </span>
                        <label for="remember" class="checkbox-label">Remember me</label>
                    </div>
                    <a href="forgot-password.php" class="forgot-link">Forgot password?</a>
                </div>

                <button type="submit" class="btn btn-primary" id="submitBtn">
                    <span class="btn-text">Sign in</span>
                    <span class="btn-loader" aria-hidden="true"></span>
                </button>
            </form>

            <div class="divider"><span>Or</span></div>

            <p class="signup-link">Don't have an account? <a href="signup.php">Create one</a></p>
        </div>

        <footer class="login-footer">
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

        // Form Interactions
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('loginForm');
            if (!form) return;

            const submitBtn = document.getElementById('submitBtn');
            const passwordInput = document.getElementById('password');
            const passwordToggle = document.querySelector('.password-toggle');

            // Password visibility toggle
            passwordToggle?.addEventListener('click', function() {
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

            // Validation
            const validators = {
                email: (val) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val.trim()) || 'Enter a valid email address',
                password: (val) => val.length > 0 || 'Enter your password'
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

                        // Resend verification email
                        const resendBtn = document.getElementById('resendBtn');
                        if (resendBtn) {
                            let countdown = <?= $resendAfter ?>;
                            const resendText = document.getElementById('resendText');
                            const resendTimer = document.getElementById('resendTimer');

                            if (countdown > 0) {
                                resendBtn.disabled = true;
                                resendText.style.display = 'none';
                                resendTimer.style.display = 'inline';
                                resendTimer.textContent = `Resend in ${countdown}s`;

                                const timer = setInterval(() => {
                                    countdown--;
                                    if (countdown > 0) {
                                        resendTimer.textContent = `Resend in ${countdown}s`;
                                    } else {
                                        clearInterval(timer);
                                        resendBtn.disabled = false;
                                        resendText.style.display = 'inline';
                                        resendTimer.style.display = 'none';
                                    }
                                }, 1000);
                            }

                            resendBtn.addEventListener('click', async function() {
                                if (this.disabled) return;

                                const email = '<?= htmlspecialchars($verificationEmail, ENT_QUOTES) ?>';
                                this.disabled = true;
                                this.classList.add('loading');
                                resendText.textContent = 'Sending...';

                                try {
                                    const response = await fetch('resend-verification.php', {
                                        method: 'POST',
                                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                        body: 'email=' + encodeURIComponent(email)
                                    });
                                    const data = await response.json();

                                    if (data.success) {
                                        resendText.textContent = 'Verification email sent!';
                                        setTimeout(() => {
                                            resendText.textContent = 'Resend verification email';
                                        }, 3000);
                            
                                        // Restart countdown
                                        countdown = 60;
                                        resendBtn.disabled = true;
                                        resendText.style.display = 'none';
                                        resendTimer.style.display = 'inline';
                                        resendTimer.textContent = `Resend in ${countdown}s`;

                                        const timer = setInterval(() => {
                                            countdown--;
                                            if (countdown > 0) {
                                                resendTimer.textContent = `Resend in ${countdown}s`;
                                            } else {
                                                clearInterval(timer);
                                                resendBtn.disabled = false;
                                                resendText.style.display = 'inline';
                                                resendTimer.style.display = 'none';
                                            }
                                        }, 1000);
                                    } else {
                                        resendText.textContent = data.message || 'Failed to send';
                                        setTimeout(() => {
                                            resendText.textContent = 'Resend verification email';
                                        }, 3000);
                                        this.disabled = false;
                                    }
                                } catch (e) {
                                    resendText.textContent = 'Error. Try again.';
                                    setTimeout(() => {
                                        resendText.textContent = 'Resend verification email';
                                    }, 3000);
                                    this.disabled = false;
                                }
                            });
                        }
        });
    </script>
</body>
</html>