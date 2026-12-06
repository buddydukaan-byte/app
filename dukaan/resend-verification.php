<?php
require_once __DIR__ . '/../src/Auth.php';

header('Content-Type: application/json');

$auth = new Auth();
$email = $_POST['email'] ?? '';

if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email address']);
    exit;
}

// Check if user exists and is not verified
$stmt = $auth->getDbConnection()->prepare('SELECT id, email, full_name, is_verified, verification_token, verification_token_expires FROM users WHERE email = ?');
$stmt->execute([strtolower(trim($email))]);
$user = $stmt->fetch();

if (!$user) {
    // Don't reveal if email exists or not for security
    echo json_encode(['success' => true, 'message' => 'If the email exists, a verification link has been sent.']);
    exit;
}

if ($user['is_verified']) {
    echo json_encode(['success' => false, 'message' => 'This account is already verified. You can sign in.']);
    exit;
}

// Check if we can resend (token expired or doesn't exist)
$hasValidToken = !empty($user['verification_token']) 
    && !empty($user['verification_token_expires'])
    && new DateTime($user['verification_token_expires']) > new DateTime();

if ($hasValidToken) {
    echo json_encode(['success' => false, 'message' => 'A verification link was already sent and is still valid. Please check your inbox.']);
    exit;
}

// Resend verification email
$sent = $auth->resendVerificationEmail($user['id'], $user['email'], $user['full_name']);

if ($sent) {
    echo json_encode(['success' => true, 'message' => 'Verification email sent! Please check your inbox.']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to send verification email. Please try again later.']);
}