<?php
require_once __DIR__ . '/../src/ShopSession.php';
ShopSession::start();

function deleteManagedShopLogo(?string $logoUrl): void
{
    $prefix = '/images/cust_logo/';
    if (!is_string($logoUrl) || strpos($logoUrl, $prefix) !== 0) {
        return;
    }

    $filename = substr($logoUrl, strlen($prefix));
    if (!preg_match('/\A[a-f0-9]{32}\.(?:jpg|png)\z/', $filename)) {
        return;
    }

    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR
        . 'cust_logo' . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path) && !unlink($path)) {
        error_log('Could not remove replaced shop logo: ' . $path);
    }
}

// Check if AJAX request
$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Redirect to login if user is not authenticated
if (empty($_SESSION['user_id'])) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Not authenticated']);
        exit;
    }
    header('Location: login.php');
    exit;
}

// Include database connection
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/ShopThemeSettings.php';
require_once __DIR__ . '/../src/ShopBusinessDocuments.php';
require_once __DIR__ . '/../src/CustomerInvoiceSchema.php';
$auth = new Auth();
$pdo = $auth->getDbConnection();
CustomerInvoiceSchema::ensureSellerProductSchema($pdo);
ShopBusinessDocuments::ensureSchema($pdo);

// Get form data
$action = $_POST['action'] ?? '';
$shopName = $_POST['shop_name'] ?? '';
$ownerName = $_POST['owner_name'] ?? '';
$email = $_POST['email'] ?? '';
$phone = $_POST['phone'] ?? '';
$address = $_POST['shop_address'] ?? '';
$city = $_POST['city'] ?? '';
$state = $_POST['state'] ?? '';
$pincode = $_POST['pincode'] ?? '';
$gstNumber = strtoupper(trim((string)($_POST['gst_number'] ?? '')));
$gstRegistrationType = trim((string)($_POST['gst_registration_type'] ?? 'unconfirmed'));
$storeTheme = trim((string)($_POST['store_theme'] ?? ''));
$shopCategory = $_POST['shop_category'] ?? '';
$establishedYear = $_POST['established_year'] ?? '';
$openTime = $_POST['open_time'] ?? '09:00';
$closeTime = $_POST['close_time'] ?? '21:00';
$openSunday = isset($_POST['open_sunday']) ? 1 : 0;
$homeDelivery = isset($_POST['home_delivery']) ? 1 : 0;
$latitude = $_POST['shop_latitude'] ?? null;
$longitude = $_POST['shop_longitude'] ?? null;

// Get operating hours from JSON (AJAX) or form fields (regular submit)
$operatingHoursJson = $_POST['operating_hours'] ?? '';
if (!empty($operatingHoursJson)) {
    $operatingHours = json_decode($operatingHoursJson, true);
} else {
    // Fallback to form fields
    $operatingHours = [];
    $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    foreach ($days as $day) {
        $operatingHours[$day] = [
            'open' => isset($_POST["open_{$day}"]) ? 1 : 0,
            'open_time' => $_POST["open_{$day}_time"] ?? '09:00',
            'close_time' => $_POST["close_{$day}_time"] ?? '21:00',
        ];
    }
}

// Build working days array from operating hours
$workingDays = [];
$days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
foreach ($days as $index => $day) {
    if (!empty($operatingHours[$day]['open'])) {
        $workingDays[] = $index + 1; // 1=Monday, 7=Sunday
    }
}
if (empty($workingDays)) {
    $workingDays = [1,2,3,4,5,6,7];
}

$uploadedLogoAbsolutePath = null;
$logoSaved = false;
$previousLogoUrl = null;
$newLogoUrl = null;

// Update the user's shop information in the database
try {
    if (!ShopThemeSettings::isValid($storeTheme)) {
        throw new InvalidArgumentException('Choose a valid store page color theme.');
    }
    if (!in_array($gstRegistrationType, ['regular', 'composition', 'unregistered', 'unconfirmed'], true)) {
        throw new InvalidArgumentException('Choose a valid GST registration type.');
    }
    if ($gstRegistrationType !== 'unconfirmed'
        && $gstRegistrationType !== 'unregistered'
        && preg_match('/\A[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/', $gstNumber) !== 1) {
        throw new InvalidArgumentException('Enter a valid GSTIN for this GST registration type.');
    }

    $shopIdInput = trim((string)($_POST['shop_id'] ?? ''));
    if ($shopIdInput === '') {
        if (!empty($auth->getShopsByUserId((int)$_SESSION['user_id']))) {
            throw new InvalidArgumentException('A store must be selected before updating its profile.');
        }
        $shopId = null;
    } else {
        $shopId = filter_var($shopIdInput, FILTER_VALIDATE_INT);
        if ($shopId === false || $shopId === null || $shopId < 1) {
            throw new InvalidArgumentException('A valid store must be selected before updating its profile.');
        }

        $shop = $auth->getShopById($shopId, (int)$_SESSION['user_id']);
        if (!$shop) {
            throw new RuntimeException('Store not found or you do not have permission to edit it.');
        }
        $previousLogoUrl = $shop['logo_url'] ?? null;
    }

    $businessDocuments = ShopBusinessDocuments::mergeSubmitted(
        $shop['business_documents'] ?? [],
        $_POST['business_documents'] ?? []
    );

    $logoUpload = $_FILES['shop_logo'] ?? null;
    if ($logoUpload !== null) {
        if (!is_array($logoUpload)) {
            throw new InvalidArgumentException('Choose a valid shop logo image.');
        }
        $uploadError = $logoUpload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($uploadError !== UPLOAD_ERR_NO_FILE) {
            if ($uploadError !== UPLOAD_ERR_OK) {
                if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    throw new InvalidArgumentException('Shop logo must be smaller than 200 KB.');
                }
                throw new RuntimeException('The shop logo upload failed. Please try again.');
            }

            $temporaryPath = $logoUpload['tmp_name'] ?? '';
            if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
                throw new InvalidArgumentException('Choose a valid shop logo image.');
            }
            $actualFileSize = filesize($temporaryPath);
            if ($actualFileSize === false) {
                throw new RuntimeException('Could not verify the shop logo file size.');
            }
            if ($actualFileSize >= 200 * 1024) {
                throw new InvalidArgumentException('Shop logo must be smaller than 200 KB.');
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->file($temporaryPath);
            $imageInfo = @getimagesize($temporaryPath);
            $imageTypes = [
                'image/jpeg' => IMAGETYPE_JPEG,
                'image/png' => IMAGETYPE_PNG,
            ];
            if (
                !is_string($mimeType)
                || !isset($imageTypes[$mimeType])
                || $imageInfo === false
                || ($imageInfo['mime'] ?? '') !== $mimeType
                || ($imageInfo[2] ?? null) !== $imageTypes[$mimeType]
            ) {
                throw new InvalidArgumentException('Shop logo must be a valid JPG or PNG image.');
            }
            $uploadedExtension = strtolower(pathinfo((string)($logoUpload['name'] ?? ''), PATHINFO_EXTENSION));
            if (
                ($mimeType === 'image/jpeg' && !in_array($uploadedExtension, ['jpg', 'jpeg'], true))
                || ($mimeType === 'image/png' && $uploadedExtension !== 'png')
            ) {
                throw new InvalidArgumentException('Shop logo must be a JPG or PNG file.');
            }

            $logoDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'images'
                . DIRECTORY_SEPARATOR . 'cust_logo';
            if (!is_dir($logoDirectory) && !mkdir($logoDirectory, 0755, true) && !is_dir($logoDirectory)) {
                throw new RuntimeException('Could not create the shop logo storage directory.');
            }
            if (!is_writable($logoDirectory)) {
                throw new RuntimeException('The shop logo storage directory is not writable.');
            }

            $extension = $mimeType === 'image/jpeg' ? 'jpg' : 'png';
            $filename = bin2hex(random_bytes(16)) . '.' . $extension;
            $uploadedLogoAbsolutePath = $logoDirectory . DIRECTORY_SEPARATOR . $filename;
            if (!move_uploaded_file($temporaryPath, $uploadedLogoAbsolutePath)) {
                $uploadedLogoAbsolutePath = null;
                throw new RuntimeException('Could not save the shop logo. Please try again.');
            }
            $newLogoUrl = '/images/cust_logo/' . $filename;
        }
    }

    // Update users table with owner_name and email
    $stmt = $pdo->prepare(
        'UPDATE users SET full_name = ?, email = ?, phone = ? WHERE id = ?'
    );
    $stmt->execute([$ownerName, $email, $phone, $_SESSION['user_id']]);
    
    $shopData = [
        'name' => $shopName,
        'category' => $shopCategory,
        'address' => $address,
        'city' => $city,
        'state' => $state,
        'pincode' => $pincode,
        'phone' => $phone,
        'email' => $email,
        'gst_number' => $gstNumber,
        'gst_registration_type' => $gstRegistrationType,
        'store_theme' => $storeTheme,
        'opening_time' => $openTime,
        'closing_time' => $closeTime,
        'working_days' => $workingDays,
        'delivery_mode' => $shop['delivery_mode'] ?? 'buddydukaan',
        'delivery_radius_km' => $shop['delivery_radius_km'] ?? 5,
        'min_order_amount' => $shop['min_order_amount'] ?? 0,
        'delivery_fee' => $shop['delivery_fee'] ?? 0,
        'free_delivery_above' => $shop['free_delivery_above'] ?? 0,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'operating_hours' => $operatingHours,
    ];
    if ($newLogoUrl !== null) {
        $shopData['logo_url'] = $newLogoUrl;
    }
    $shopResult = $auth->updateShop((int)$_SESSION['user_id'], $shopData, $shopId);
    if (empty($shopResult['success'])) {
        throw new RuntimeException($shopResult['message'] ?? 'Failed to update store profile.');
    }
    $documentStatement = $pdo->prepare(
        'UPDATE shops SET business_documents = CAST(? AS JSONB), updated_at = NOW()
         WHERE id = ? AND user_id = ?'
    );
    $documentStatement->execute([
        ShopBusinessDocuments::encodeForStorage($businessDocuments),
        (int)$shopResult['shop_id'],
        (int)$_SESSION['user_id'],
    ]);
    if ($documentStatement->rowCount() !== 1) {
        throw new RuntimeException('Could not save the business documents for this store.');
    }

    $logoSaved = $newLogoUrl !== null;
    if ($newLogoUrl !== null) {
        deleteManagedShopLogo($previousLogoUrl);
    }
    $savedLogoUrl = $shopResult['logo_url'] ?? $previousLogoUrl;

    $_SESSION['current_shop_id'] = (int)$shopResult['shop_id'];
    
    // Store address in session
    $_SESSION['shop_name'] = $shopName;
    $_SESSION['shop_address'] = $address;
    $_SESSION['shop_city'] = $city;
    $_SESSION['shop_state'] = $state;
    $_SESSION['shop_pincode'] = $pincode;
    $_SESSION['shop_gst'] = $gstNumber;
        $_SESSION['shop_category'] = $shopCategory;
        $_SESSION['shop_established_year'] = $establishedYear;
        $_SESSION['shop_open_time'] = $openTime;
        $_SESSION['shop_close_time'] = $closeTime;
        $_SESSION['shop_open_sunday'] = $openSunday;
        $_SESSION['shop_home_delivery'] = $homeDelivery;
        $_SESSION['shop_operating_hours'] = $operatingHours;
        $_SESSION['shop_slug'] = $shopResult['slug'] ?? '';
    
    // Return JSON for AJAX requests, HTML for regular form submit
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'message' => 'Store profile saved successfully!',
            'shop_slug' => $shopResult['slug'] ?? '',
            'logo_url' => $savedLogoUrl
        ]);
        exit;
    }
    
    // For now, just show success - in production, you'd update a shops table
    echo '<!DOCTYPE html>';
    echo '<html lang="en">';
    echo '<head>';
    echo '    <meta charset="UTF-8">';
    echo '    <meta name="viewport" content="width=device-width, initial-scale=1.0">';
    echo '    <title>Profile Updated - BuddyDukaan</title>';
    echo '    <link rel="preconnect" href="https://fonts.googleapis.com">';
    echo '    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
    echo '    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">';
    echo '    <style>';
    echo '        :root {';
    echo '            --bg: #fafafa;';
    echo '            --card: #ffffff;';
    echo '            --text: #111827;';
    echo '            --text-secondary: #475569;';
    echo '            --text-muted: #6b7280;';
    echo '            --border: #e5e7eb;';
    echo '            --primary: #2563eb;';
    echo '            --primary-hover: #1d4ed8;';
    echo '            --primary-light: #eff6ff;';
    echo '            --success: #16a34a;';
    echo '            --success-bg: #f0fdf4;';
    echo '            --warning: #d97706;';
    echo '            --warning-bg: #fffbeb;';
    echo '            --error: #dc2626;';
    echo '            --error-bg: #fef2f2;';
    echo '            --shadow: 0 1px 3px rgba(0,0,0,0.08), 0 1px 2px rgba(0,0,0,0.06);';
    echo '            --shadow-lg: 0 10px 25px rgba(0,0,0,0.1), 0 4px 6px rgba(0,0,0,0.05);';
    echo '            --radius: 12px;';
    echo '            --radius-sm: 8px;';
    echo '            --transition: 150ms ease;';
    echo '        }';
    echo '        * { margin: 0; padding: 0; box-sizing: border-box; }';
    echo '        html { -webkit-font-smoothing: antialiased; }';
    echo '        body {';
    echo '            font-family: \'Inter\', system-ui, -apple-system, sans-serif;';
    echo '            background: var(--bg);';
    echo '            color: var(--text);';
    echo '            line-height: 1.5;';
    echo '            min-height: 100vh;';
    echo '            display: grid;';
    echo '            place-items: center;';
    echo '            padding: 48px 16px;';
    echo '        }';
    echo '        .skip-link {';
    echo '            position: absolute; top: -100%; left: 50%; transform: translateX(-50%);';
    echo '            background: var(--primary); color: white; padding: 12px 24px;';
    echo '            border-radius: 6px; z-index: 10000; text-decoration: none; font-weight: 600;';
    echo '        }';
    echo '        .skip-link:focus { top: 16px; }';
    echo '        .card {';
    echo '            background: var(--card);';
    echo '            border: 1px solid var(--border);';
    echo '            border-radius: var(--radius);';
    echo '            padding: 32px;';
    echo '            box-shadow: var(--shadow);';
    echo '            max-width: 500px;';
    echo '            width: 100%;';
    echo '        }';
    echo '        .card-title {';
    echo '            font-size: 20px;';
    echo '            font-weight: 600;';
    echo '            color: var(--text);';
    echo '            margin-bottom: 24px;';
    echo '        }';
    echo '        .success-icon {';
    echo '            width: 64px;';
    echo '            height: 64px;';
    echo '            background: var(--primary-light);';
    echo '            border-radius: var(--radius);';
    echo '            display: flex;';
    echo '            align-items: center;';
    echo '            justify-content: center;';
    echo '            margin: 0 auto 24px;';
    echo '        }';
    echo '        .success-icon svg {';
    echo '            width: 32px;';
    echo '            height: 32px;';
    echo '            color: var(--primary);';
    echo '        }';
    echo '        .btn {';
    echo '            display: inline-block;';
    echo '            padding: 12px 24px;';
    echo '            font-size: 14px;';
    echo '            font-weight: 500;';
    echo '            color: white;';
    echo '            background: var(--primary);';
    echo '            border: none;';
    echo '            border-radius: var(--radius-sm);';
    echo '            text-decoration: none;';
    echo '            transition: var(--transition);';
    echo '        }';
    echo '        .btn:hover { background: var(--primary-hover); }';
    echo '        .form-group { margin-bottom: 20px; }';
    echo '        label { display: block; font-size: 0.875rem; font-weight: 500; color: var(--text); margin-bottom: 6px; }';
    echo '        input { width: 100%; padding: 12px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--card); color: var(--text); }';
    echo '        input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); }';
    echo '    </style>';
    echo '</head>';
    echo '<body>';
    echo '    <a href="#main" class="skip-link">Skip to main content</a>';
    echo '    <main id="main">';
    echo '        <div class="card">';
    echo '            <div class="success-icon">';
    echo '                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>';
    echo '            </div>';
    echo '            <h2 class="card-title">Profile Updated Successfully</h2>';
    echo '            <p style="color: var(--text-muted); margin-bottom: 32px;">Your store profile has been updated.</p>';
    echo '            <p><strong>Shop Name:</strong> ' . htmlspecialchars($shopName) . '</p>';
    echo '            <p><strong>Address:</strong> ' . htmlspecialchars($address) . ($city ? ', ' . htmlspecialchars($city) : '') . ($state ? ', ' . htmlspecialchars($state) : '') . ($pincode ? ' ' . htmlspecialchars($pincode) : '') . '</p>';
        echo '            <p><strong>Operating Hours:</strong> ' . htmlspecialchars(json_encode($operatingHours)) . '</p>';
    echo '            <a href="Dashboard.php?tab=store" class="btn">Go to Store Dashboard</a>';
    echo '        </div>';
    echo '    </main>';
    echo '</body>';
    echo '</html>';
} catch (Exception $e) {
    error_log("Update profile failed: " . $e->getMessage());
    if ($uploadedLogoAbsolutePath !== null && !$logoSaved && is_file($uploadedLogoAbsolutePath)) {
        if (!unlink($uploadedLogoAbsolutePath)) {
            error_log('Could not remove unsaved shop logo: ' . $uploadedLogoAbsolutePath);
        }
    }
    if ($isAjax) {
        http_response_code($e instanceof InvalidArgumentException ? 422 : 500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
    echo '<!DOCTYPE html>';
    echo '<html lang="en">';
    echo '<head>';
    echo '    <meta charset="UTF-8">';
    echo '    <meta name="viewport" content="width=device-width, initial-scale=1.0">';
    echo '    <title>Error - BuddyDukaan</title>';
    echo '    <style>';
    echo '        :root { --bg: #fafafa; --card: #ffffff; --text: #111827; --text-muted: #6b7280; --border: #e5e7eb; --primary: #2563eb; --primary-hover: #1d4ed8; --radius: 12px; --radius-sm: 8px; --transition: 150ms ease; }';
    echo '        * { margin: 0; padding: 0; box-sizing: border-box; }';
    echo '        html { -webkit-font-smoothing: antialiased; }';
    echo '        body { font-family: \'Inter\', system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); padding: 40px; }';
    echo '        .error { color: var(--error); background: var(--error-bg); padding: 20px; border-radius: var(--radius); max-width: 500px; margin: 0 auto; }';
    echo '    </style>';
    echo '</head>';
    echo '<body>';
    echo '    <div class="error">';
    echo '        <h2>Update Failed</h2>';
    echo '        <p>' . htmlspecialchars($e->getMessage()) . '</p>';
    echo '        <a href="Dashboard.php?tab=store">Go back to Store</a>';
    echo '    </div>';
    echo '</body>';
    echo '</html>';
}