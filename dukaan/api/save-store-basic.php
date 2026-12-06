<?php
require_once __DIR__ . '/../../src/Auth.php';
require_once __DIR__ . '/../../src/StoreUrl.php';

header('Content-Type: application/json');

// Enable CORS for local development
header('Access-Control-Allow-Origin: http://localhost:8000');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../../src/Auth.php';

$auth = new Auth();
$pdo = $auth->getDbConnection();

// Start session before any output
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Debug: log session
error_log("Session ID: " . session_id());
error_log("Session user_id: " . ($_SESSION['user_id'] ?? 'not set'));

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated', 'debug' => ['session_id' => session_id(), 'session' => $_SESSION]]);
    exit;
}

$userId = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

// Get form data
$storeName = trim($_POST['store_name'] ?? '');
$storeCategory = trim($_POST['store_category'] ?? '');
$storePhone = trim($_POST['store_phone'] ?? '');
$storeEmail = trim($_POST['store_email'] ?? '');
$storeAddress = trim($_POST['store_address'] ?? '');
$storeCity = trim($_POST['store_city'] ?? '');
$storeState = trim($_POST['store_state'] ?? '');
$storePincode = trim($_POST['store_pincode'] ?? '');
$storeGst = trim($_POST['store_gst'] ?? '');

// Validation
$errors = [];
if (empty($storeName)) {
    $errors[] = 'Store name is required';
}
if (empty($storeCategory)) {
    $errors[] = 'Category is required';
}
if (empty($storePhone) || !preg_match('/^[6-9]\d{9}$/', $storePhone)) {
    $errors[] = 'Valid 10-digit Indian mobile number required';
}
if (!empty($storeEmail) && !filter_var($storeEmail, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Invalid email address';
}
if (empty($storeAddress)) {
    $errors[] = 'Address is required';
}
if (empty($storeCity)) {
    $errors[] = 'City is required';
}
if (empty($storeState)) {
    $errors[] = 'State is required';
}
if (empty($storePincode) || !preg_match('/^\d{6}$/', $storePincode)) {
    $errors[] = 'Valid 6-digit pincode required';
}
if (!empty($storeGst) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $storeGst)) {
    $errors[] = 'Invalid GST format';
}

if (!empty($errors)) {
    echo json_encode(['success' => false, 'message' => implode(', ', $errors)]);
    exit;
}

// Generate slug from store name
$slug = strtolower(trim($storeName));
$slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
$slug = trim($slug, '-');

// Check if slug exists, append number if needed
$originalSlug = $slug;
$counter = 1;
while (true) {
    $stmt = $pdo->prepare('SELECT id FROM shops WHERE slug = ? AND user_id != ?');
    $stmt->execute([$slug, $userId]);
    if (!$stmt->fetch()) {
        break;
    }
    $slug = $originalSlug . '-' . $counter;
    $counter++;
}

// Check if user already has a shop
$stmt = $pdo->prepare('SELECT id FROM shops WHERE user_id = ?');
$stmt->execute([$userId]);
$existingShop = $stmt->fetch();

try {
    if ($existingShop) {
        // Update existing shop
        $stmt = $pdo->prepare('
            UPDATE shops SET 
                name = ?, slug = ?, category = ?, phone = ?, email = ?, 
                address = ?, city = ?, state = ?, pincode = ?, gst_number = ?,
                updated_at = NOW()
            WHERE user_id = ?
        ');
        $stmt->execute([
            $storeName, $slug, $storeCategory, $storePhone, $storeEmail,
            $storeAddress, $storeCity, $storeState, $storePincode, $storeGst,
            $userId
        ]);
        $shopId = $existingShop['id'];
    } else {
        // Create new shop
        $stmt = $pdo->prepare('
            INSERT INTO shops (user_id, name, slug, category, phone, email, address, city, state, pincode, gst_number, is_active, is_online)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, TRUE, FALSE)
        ');
        $stmt->execute([
            $userId, $storeName, $slug, $storeCategory, $storePhone, $storeEmail,
            $storeAddress, $storeCity, $storeState, $storePincode, $storeGst
        ]);
        $shopId = $pdo->lastInsertId();
    }

    // Update user with shop info
    $stmt = $pdo->prepare('UPDATE users SET shop_name = ?, shop_category = ?, shop_address = ?, city = ?, state = ?, pincode = ?, gst_number = ? WHERE id = ?');
    $stmt->execute([$storeName, $storeCategory, $storeAddress, $storeCity, $storeState, $storePincode, $storeGst, $userId]);

    echo json_encode([
        'success' => true,
        'message' => 'Store information saved successfully',
        'shop' => [
            'id' => $shopId,
            'name' => $storeName,
            'slug' => $slug,
            'url' => getPublicStoreUrl($slug)
        ]
    ]);
} catch (PDOException $e) {
    error_log("Save store error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Failed to save store information']);
}