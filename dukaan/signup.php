<?php
require_once __DIR__ . '/../src/Auth.php';

$auth = new Auth();
$errors = [];
$success = false;
$emailSent = false;
$formData = [];

// Load reCAPTCHA config
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();
$recaptchaSiteKey = $_ENV['RECAPTCHA_SITE_KEY'] ?? '';
$recaptchaSecretKey = $_ENV['RECAPTCHA_SECRET_KEY'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = $_POST;
    
    // Verify reCAPTCHA
    $recaptchaToken = $_POST['g-recaptcha-response'] ?? '';
    $recaptchaValid = false;
    
    if (!empty($recaptchaToken) && !empty($recaptchaSecretKey)) {
        $verifyUrl = $_ENV['RECAPTCHA_VERIFY_URL'] ?? 'https://www.google.com/recaptcha/api/siteverify';
        $postData = http_build_query([
            'secret' => $recaptchaSecretKey,
            'response' => $recaptchaToken,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/x-www-form-urlencoded',
                'content' => $postData,
                'timeout' => 10
            ]
        ]);
        
        $response = @file_get_contents($verifyUrl, false, $context);
        if ($response) {
            $result = json_decode($response, true);
            $recaptchaValid = $result['success'] ?? false;
        }
    }
    
    if (!$recaptchaValid) {
        $errors[] = 'Please complete the reCAPTCHA verification';
    } else {
        // Add empty shop fields for now (will be collected later)
        $formData['shop_name'] = $formData['shop_name'] ?? '';
        $formData['shop_category'] = $formData['shop_category'] ?? '';
        $formData['shop_address'] = $formData['shop_address'] ?? '';
        $formData['city'] = $formData['city'] ?? '';
        $formData['state'] = $formData['state'] ?? '';
        $formData['pincode'] = $formData['pincode'] ?? '';
        $formData['gst_number'] = $formData['gst_number'] ?? '';
        
        $result = $auth->register($formData);
        
        if ($result['success']) {
            $success = true;
            $emailSent = (bool)($result['email_sent'] ?? false);
        } else {
            $errors = $result['errors'] ?? ['Registration failed'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Create your free BuddyDukaan account and take your shop online in minutes">
    <title>Sign Up - BuddyDukaan</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <!-- Google reCAPTCHA -->
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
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

        /* Layout */
        .signup-wrapper {
            width: 100%;
            max-width: 420px;
            background: var(--card);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            overflow: hidden;
        }

        /* Header */
        .signup-header {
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
        .signup-header h1 { font-size: 1.75rem; font-weight: 700; color: var(--text); margin-bottom: 6px; letter-spacing: -0.02em; }
        .signup-header p { color: var(--text-muted); font-size: 0.95rem; }

        /* Body */
        .signup-body { padding: 32px; }

        /* Alerts */
        .alert { display: flex; gap: 10px; padding: 14px 16px; border-radius: var(--radius-sm); margin-bottom: 20px; font-size: 0.9rem; }
        .alert-error { background: var(--error-bg); color: var(--error); border: 1px solid #fecaca; }
        .alert-success { background: var(--success-bg); color: var(--success); border: 1px solid #bbf7d0; }
        .alert-icon { flex-shrink: 0; width: 18px; height: 18px; margin-top: 2px; }
        .alert-title { font-weight: 600; margin-bottom: 4px; }
        .alert-list { margin: 0; padding-left: 18px; }
        .alert-list li { margin-bottom: 3px; }

        /* Form */
        .form-group { margin-bottom: 20px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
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

        .checkbox-wrapper { display: flex; align-items: flex-start; gap: 10px; }
        .checkbox-input { position: absolute; opacity: 0; pointer-events: none; }
        .checkbox-custom { width: 18px; height: 18px; border: 1.5px solid var(--border); border-radius: 5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; margin-top: 2px; transition: all var(--transition); background: var(--card); }
        .checkbox-input:checked + .checkbox-custom { background: var(--primary); border-color: var(--primary); }
        .checkbox-input:checked + .checkbox-custom svg { opacity: 1; transform: scale(1); }
        .checkbox-custom svg { width: 12px; height: 12px; color: white; opacity: 0; transform: scale(0.5); transition: all var(--transition); }
        .checkbox-input:focus-visible + .checkbox-custom { outline: 2px solid var(--primary); outline-offset: 2px; }
        .checkbox-label { font-size: 0.85rem; color: var(--text-muted); line-height: 1.5; cursor: pointer; }
        .checkbox-label a { color: var(--primary); text-decoration: none; font-weight: 500; }
        .checkbox-label a:hover { text-decoration: underline; }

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

        /* Benefits - simplified */
        .benefits { margin-top: 28px; padding-top: 24px; border-top: 1px solid var(--border); }
        .benefits-title { font-size: 0.75rem; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 16px; text-align: center; }
        .benefits-list { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }
        .benefit { display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: var(--bg); border-radius: var(--radius-sm); transition: background var(--transition); }
        .benefit:hover { background: var(--border); }
        .benefit-icon { width: 28px; height: 28px; border-radius: 7px; background: var(--primary-light); color: var(--primary); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .benefit-text { font-size: 0.8rem; color: var(--text-muted); line-height: 1.3; }
        .benefit-text strong { color: var(--text); display: block; margin-bottom: 1px; }

        /* Footer */
        .signup-footer { text-align: center; padding: 20px 32px 32px; color: var(--text-muted); font-size: 0.8rem; border-top: 1px solid var(--border); background: var(--bg); }

        /* Responsive */
        @media (max-width: 480px) {
            body { padding: 24px 12px; align-items: flex-start; min-height: auto; }
            .signup-wrapper { border-radius: var(--radius); }
            .signup-header { padding: 32px 24px 20px; }
            .signup-header h1 { font-size: 1.5rem; }
            .signup-body { padding: 24px; }
            .form-row { grid-template-columns: 1fr; gap: 0; }
            .benefits-list { grid-template-columns: 1fr; }
            .signup-footer { padding: 16px 24px 24px; }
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

    <main id="main" class="signup-wrapper" role="main">
        <!-- Header -->
        <header class="signup-header">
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
            <h1>Create your account</h1>
            <p>Start selling online in minutes</p>
        </header>

        <!-- Body -->
        <div class="signup-body">
            <?php if (!empty($errors)): ?>
                <div class="alert alert-error" role="alert">
                    <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="15" y1="9" x2="9" y2="15"></line>
                        <line x1="9" y1="9" x2="15" y2="15"></line>
                    </svg>
                    <div>
                        <div class="alert-title">Please fix the following:</div>
                        <ul class="alert-list">
                            <?php foreach ($errors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert <?= $emailSent ? 'alert-success' : 'alert-error' ?>" role="alert">
                    <svg class="alert-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                    <div>
                        <div class="alert-title"><?= $emailSent ? 'Account created! 🎉' : 'Account created, but email could not be sent' ?></div>
                        <p style="margin: 0;">
                            <?php if ($emailSent): ?>
                                We've sent a verification email to <strong><?= htmlspecialchars($formData['email'] ?? '') ?></strong>. Check your inbox and click the link to verify.
                            <?php else: ?>
                                We could not send a verification email to <strong><?= htmlspecialchars($formData['email'] ?? '') ?></strong>. Please try resending the verification email from the sign-in page; do not create another account.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
            <?php else: ?>
                <form method="POST" action="" novalidate id="signupForm">
                    <div class="form-group">
                        <label for="full_name" class="required">Full Name</label>
                        <div class="input-wrapper">
                            <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                            <input type="text" id="full_name" name="full_name" placeholder="Ramesh Kumar" value="<?= htmlspecialchars($formData['full_name'] ?? '') ?>" required autocomplete="name" aria-describedby="full_name_error">
                            <div class="field-error" id="full_name_error" role="alert">Enter your full name</div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="phone" class="required">Mobile</label>
                            <div class="input-wrapper">
                                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
                                <input type="tel" id="phone" name="phone" placeholder="9876543210" value="<?= htmlspecialchars($formData['phone'] ?? '') ?>" required autocomplete="tel" pattern="[6-9]\d{9}" aria-describedby="phone_error">
                                <div class="field-error" id="phone_error" role="alert">Valid 10-digit Indian mobile number</div>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="email" class="required">Email</label>
                            <div class="input-wrapper">
                                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                                <input type="email" id="email" name="email" placeholder="ramesh@kirana.com" value="<?= htmlspecialchars($formData['email'] ?? '') ?>" required autocomplete="email" aria-describedby="email_error">
                                <div class="field-error" id="email_error" role="alert">Enter a valid email address</div>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="password" class="required">Password</label>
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
                        <label for="confirm_password" class="required">Confirm Password</label>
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

                    <div class="form-group">
                        <div class="checkbox-wrapper">
                            <input type="checkbox" id="terms" name="terms" class="checkbox-input" required aria-describedby="terms_error">
                            <span class="checkbox-custom" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                            </span>
                            <label for="terms" class="checkbox-label">I agree to the <a href="mailto:support@buddydukaan.com?subject=Terms%20of%20Service">Terms of Service</a> and <a href="mailto:support@buddydukaan.com?subject=Privacy%20Policy">Privacy Policy</a></label>
                        </div>
                        <div class="field-error" id="terms_error" role="alert">You must accept the terms</div>
                    </div>

                                        <!-- reCAPTCHA -->
                                        <div class="form-group">
                                            <div class="g-recaptcha" data-sitekey="<?= htmlspecialchars($recaptchaSiteKey) ?>" data-theme="light"></div>
                                            <div class="field-error" id="recaptcha_error" role="alert" style="display: none;">Please complete the reCAPTCHA verification</div>
                                        </div>

                    <button type="submit" class="btn btn-primary" id="submitBtn">
                        <span class="btn-text">Create account</span>
                        <span class="btn-loader" aria-hidden="true"></span>
                    </button>
                </form>

                <div class="divider"><span>Or</span></div>

                <p class="login-link">Already have an account? <a href="login.php">Sign in</a></p>

                <!-- Benefits -->
                <div class="benefits">
                    <div class="benefits-title">Why BuddyDukaan?</div>
                    <div class="benefits-list">
                        <div class="benefit">
                            <span class="benefit-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"></rect><path d="M3 9h18"></path><path d="M9 21V9"></path></svg></span>
                            <span class="benefit-text"><strong>Zero-code storefront</strong>Live in 5 minutes</span>
                        </div>
                        <div class="benefit">
                            <span class="benefit-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg></span>
                            <span class="benefit-text"><strong>30-min delivery</strong>500+ riders</span>
                        </div>
                        <div class="benefit">
                            <span class="benefit-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg></span>
                            <span class="benefit-text"><strong>Lowest rates</strong>Save up to 40%</span>
                        </div>
                        <div class="benefit">
                            <span class="benefit-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg></span>
                            <span class="benefit-text"><strong>WhatsApp orders</strong>One dashboard</span>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <footer class="signup-footer">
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
            const form = document.getElementById('signupForm');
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

            // Validation
            const validators = {
                full_name: (val) => val.trim().length >= 2 || 'Enter your full name',
                phone: (val) => /^[6-9]\d{9}$/.test(val.trim()) || 'Valid 10-digit Indian mobile number',
                email: (val) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val.trim()) || 'Enter a valid email address',
                password: (val) => val.length >= 8 || 'Minimum 8 characters',
                confirm_password: (val) => val === passwordInput.value || 'Passwords don\'t match',
                terms: () => document.getElementById('terms').checked || 'You must accept the terms'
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

                            // Check reCAPTCHA
                            const recaptchaResponse = grecaptcha.getResponse();
                            const recaptchaError = document.getElementById('recaptcha_error');
                            if (!recaptchaResponse) {
                                isValid = false;
                                if (recaptchaError) {
                                    recaptchaError.style.display = 'block';
                                }
                            } else if (recaptchaError) {
                                recaptchaError.style.display = 'none';
                            }

                if (!isValid) {
                    e.preventDefault();
                    const firstError = form.querySelector('.error');
                    if (firstError) firstError.focus();
                    return;
                }

                submitBtn.classList.add('loading');
                submitBtn.disabled = true;
            });

            // Auto-format phone
            document.getElementById('phone')?.addEventListener('input', function(e) {
                this.value = this.value.replace(/\D/g, '').slice(0, 10);
            });
        });
    </script>
</body>
</html>