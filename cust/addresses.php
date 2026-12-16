<?php
session_start();

require_once __DIR__ . '/../src/CustomerAuth.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: /cust/sign_in.php');
    exit;
}

$customerId = (int)$_SESSION['customer_id'];
$customer = null;
$addresses = [];
$pdo = null;
$pageError = '';
$formError = '';
$successMessage = '';
$showAddressForm = false;

function customerAddressEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function customerAddressInput(array $input, string $key): string
{
    return isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';
}

function customerAddressLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function customerAddressExecute(PDOStatement $statement, array $parameters): void
{
    if ($statement->execute($parameters)) {
        return;
    }

    $errorInfo = $statement->errorInfo();
    $sqlState = isset($errorInfo[0]) ? (string)$errorInfo[0] : 'HY000';
    $message = isset($errorInfo[2]) ? (string)$errorInfo[2] : 'Database statement failed.';
    throw new PDOException('SQLSTATE[' . $sqlState . ']: ' . $message);
}

if (empty($_SESSION['cust_address_csrf'])) {
    $_SESSION['cust_address_csrf'] = bin2hex(random_bytes(32));
}

$locationStageRequestHandled = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && customerAddressInput($_POST, 'action') === 'stage_location') {
    $locationStageRequestHandled = true;
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedToken) || !hash_equals($_SESSION['cust_address_csrf'], $postedToken)) {
        http_response_code(403);
        $formError = 'This request expired. Reload the page and try again.';
    } else {
        $latitudeInput = customerAddressInput($_POST, 'latitude');
        $longitudeInput = customerAddressInput($_POST, 'longitude');
        $locationLabel = customerAddressInput($_POST, 'location_label');
        $latitude = is_numeric($latitudeInput) ? (float)$latitudeInput : null;
        $longitude = is_numeric($longitudeInput) ? (float)$longitudeInput : null;

        if ($latitude === null || $longitude === null
            || !is_finite($latitude) || !is_finite($longitude)
            || $latitude < -90 || $latitude > 90
            || $longitude < -180 || $longitude > 180) {
            http_response_code(400);
            $formError = 'Choose a valid map location before completing your saved address.';
        } elseif (customerAddressLength($locationLabel) > 255) {
            http_response_code(400);
            $formError = 'The selected location label is too long. Choose the location again.';
        } else {
            $_SESSION['cust_address_location_draft'] = [
                'customer_id' => $customerId,
                'created_at' => time(),
                'latitude' => $latitude,
                'longitude' => $longitude,
                'label' => $locationLabel,
            ];
            $_SESSION['cust_address_flash'] = 'Complete the address details below and save this location as your default.';
            header('Location: /cust/addresses.php?complete_location=1');
            exit;
        }
    }
}

try {
    $auth = new CustomerAuth();
    $auth->initializeTables();
    $pdo = $auth->getDbConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $customer = $auth->getCustomerById($customerId);

    if (!$customer) {
        session_destroy();
        header('Location: /cust/sign_in.php');
        exit;
    }

    $flashMessage = $_SESSION['cust_address_flash'] ?? null;
    unset($_SESSION['cust_address_flash']);
    if (is_string($flashMessage)) {
        $successMessage = $flashMessage;
    }
} catch (PDOException $exception) {
    error_log('Customer address page database initialization failed: ' . $exception->getMessage());
    $pageError = 'Saved addresses could not be loaded. Please try again later.';
} catch (Exception $exception) {
    error_log('Customer address page initialization failed: ' . $exception->getMessage());
    $pageError = 'Saved addresses could not be loaded. Please try again later.';
}

$formValues = [
    'id' => '',
    'address_label' => 'Home',
    'recipient_name' => (string)($customer['full_name'] ?? ''),
    'phone' => (string)($customer['phone'] ?? ''),
    'address_line1' => '',
    'address_line2' => '',
    'landmark' => '',
    'city' => '',
    'state' => '',
    'pincode' => '',
    'country' => 'India',
    'latitude' => '',
    'longitude' => '',
    'is_default' => false,
];
$currentAddress = null;
$locationDraftForForm = null;
$locationDraft = $_SESSION['cust_address_location_draft'] ?? null;
if (is_array($locationDraft)
    && (int)($locationDraft['customer_id'] ?? 0) === $customerId
    && (int)($locationDraft['created_at'] ?? 0) > time() - 600
    && isset($locationDraft['latitude'], $locationDraft['longitude'], $locationDraft['label'])
    && is_string($locationDraft['label'])) {
    $formValues['address_line1'] = $locationDraft['label'];
    $formValues['latitude'] = (string)$locationDraft['latitude'];
    $formValues['longitude'] = (string)$locationDraft['longitude'];
    $formValues['is_default'] = true;
    $showAddressForm = true;
    $locationDraftForForm = [
        'latitude' => (float)$locationDraft['latitude'],
        'longitude' => (float)$locationDraft['longitude'],
        'label' => $locationDraft['label'],
    ];
} elseif ($locationDraft !== null) {
    unset($_SESSION['cust_address_location_draft']);
}
$forceStagedAddressDefault = $locationDraftForForm !== null
    && customerAddressInput($_POST, 'address_id') === '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo instanceof PDO && $pageError === '' && !$locationStageRequestHandled) {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedToken) || !hash_equals($_SESSION['cust_address_csrf'], $postedToken)) {
        http_response_code(403);
        $formError = 'This request expired. Reload the page and try again.';
    } else {
        $action = customerAddressInput($_POST, 'action');
        $addressIdInput = customerAddressInput($_POST, 'address_id');

        if ($action === 'save') {
            $locationDraftForForm = null;
            $showAddressForm = true;
            foreach (array_keys($formValues) as $key) {
                if ($key === 'is_default') {
                    $formValues[$key] = $forceStagedAddressDefault
                        || (isset($_POST[$key]) && $_POST[$key] === '1');
                    continue;
                }
                if ($key === 'id') {
                    $formValues[$key] = $addressIdInput;
                    continue;
                }
                $formValues[$key] = customerAddressInput($_POST, $key);
            }

            if ($formValues['address_label'] === '') {
                $formValues['address_label'] = 'Home';
            }
            if ($formValues['country'] === '') {
                $formValues['country'] = 'India';
            }

            $requiredFields = [
                'address_line1' => ['Address line 1', 255],
                'city' => ['City', 100],
                'state' => ['State', 100],
                'pincode' => ['Postal code', 10],
                'country' => ['Country', 100],
            ];
            foreach ($requiredFields as $field => [$label, $maximumLength]) {
                if ($formValues[$field] === '') {
                    $formError = $label . ' is required.';
                    break;
                }
                if (customerAddressLength($formValues[$field]) > $maximumLength) {
                    $formError = $label . ' is too long.';
                    break;
                }
            }

            $lengthLimits = [
                'address_label' => 50,
                'recipient_name' => 255,
                'phone' => 20,
                'address_line2' => 255,
                'landmark' => 255,
            ];
            if ($formError === '') {
                foreach ($lengthLimits as $field => $maximumLength) {
                    if (customerAddressLength($formValues[$field]) > $maximumLength) {
                        $formError = 'One of the address details is too long.';
                        break;
                    }
                }
            }

            if ($formError === '' && $formValues['phone'] !== ''
                && !preg_match('/^[+0-9() .-]{6,20}$/', $formValues['phone'])) {
                $formError = 'Enter a valid contact phone number.';
            }
            if ($formError === '' && !preg_match('/^[A-Za-z0-9 -]{3,10}$/', $formValues['pincode'])) {
                $formError = 'Enter a valid postal code.';
            }

            $latitude = is_numeric($formValues['latitude']) ? (float)$formValues['latitude'] : null;
            $longitude = is_numeric($formValues['longitude']) ? (float)$formValues['longitude'] : null;
            $hasLatitude = $formValues['latitude'] !== '';
            $hasLongitude = $formValues['longitude'] !== '';
            if ($formError === '' && $hasLatitude !== $hasLongitude) {
                $formError = 'The selected map coordinates are incomplete. Choose the address again.';
            } elseif ($formError === '' && $hasLatitude && (
                $latitude === null || $longitude === null
                || !is_finite($latitude) || !is_finite($longitude)
                || $latitude < -90 || $latitude > 90
                || $longitude < -180 || $longitude > 180
            )) {
                $formError = 'Choose a valid Google Maps location before saving this address.';
            } elseif ($formError === '' && !$hasLatitude && $addressIdInput === '') {
                $formError = 'Choose a Google Maps location before saving a new address.';
            }

            $addressId = null;
            if ($addressIdInput !== '') {
                $addressId = filter_var($addressIdInput, FILTER_VALIDATE_INT);
                if ($addressId === false || $addressId < 1) {
                    $formError = 'The selected address is invalid.';
                }
            }

            if ($formError === '') {
                try {
                    $pdo->beginTransaction();
                    $lockCustomer = $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE');
                    $lockCustomer->execute([$customerId]);

                    $countStatement = $pdo->prepare('SELECT COUNT(*) FROM cust_address WHERE customer_id = ?');
                    $countStatement->execute([$customerId]);
                    $isFirstAddress = (int)$countStatement->fetchColumn() === 0;
                    $makeDefault = $formValues['is_default'] || $isFirstAddress;
                    if ($addressId !== null && !$hasLatitude && !$hasLongitude) {
                        $existingLocationStatement = $pdo->prepare(
                            'SELECT latitude, longitude FROM cust_address WHERE id = ? AND customer_id = ? FOR UPDATE'
                        );
                        $existingLocationStatement->execute([$addressId, $customerId]);
                        $existingLocation = $existingLocationStatement->fetch();
                        if ($existingLocation && $existingLocation['latitude'] !== null && $existingLocation['longitude'] !== null) {
                            $latitude = (float)$existingLocation['latitude'];
                            $longitude = (float)$existingLocation['longitude'];
                        }
                    }
                    if ($makeDefault) {
                        $clearDefaults = $pdo->prepare(
                            'UPDATE cust_address SET is_default = FALSE WHERE customer_id = ? AND is_default = TRUE'
                        );
                        $clearDefaults->execute([$customerId]);
                    }

                    $values = [
                        $formValues['address_label'],
                        $formValues['recipient_name'] !== '' ? $formValues['recipient_name'] : null,
                        $formValues['phone'] !== '' ? $formValues['phone'] : null,
                        $formValues['address_line1'],
                        $formValues['address_line2'] !== '' ? $formValues['address_line2'] : null,
                        $formValues['landmark'] !== '' ? $formValues['landmark'] : null,
                        $formValues['city'],
                        $formValues['state'],
                        $formValues['pincode'],
                        $formValues['country'],
                        $latitude,
                        $longitude,
                        $makeDefault ? 'true' : 'false',
                    ];

                    if ($addressId !== null) {
                        $saveStatement = $pdo->prepare(
                            'UPDATE cust_address
                             SET address_label = ?, recipient_name = ?, phone = ?, address_line1 = ?,
                                 address_line2 = ?, landmark = ?, city = ?, state = ?, pincode = ?,
                                 country = ?, latitude = ?, longitude = ?, is_default = CAST(? AS BOOLEAN)
                             WHERE id = ? AND customer_id = ?
                             RETURNING id'
                        );
                        $saveStatement->execute(array_merge($values, [$addressId, $customerId]));
                    } else {
                        $saveStatement = $pdo->prepare(
                            'INSERT INTO cust_address (
                                address_label, recipient_name, phone, address_line1, address_line2,
                                landmark, city, state, pincode, country, latitude, longitude, is_default, customer_id
                             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS BOOLEAN), ?)
                             RETURNING id'
                        );
                        $saveStatement->execute(array_merge(array_slice($values, 0, 12), [$makeDefault ? 'true' : 'false', $customerId]));
                    }

                    if ($saveStatement->fetchColumn() === false) {
                        $pdo->rollBack();
                        $formError = 'That address could not be found for your account.';
                    } else {
                        $pdo->commit();
                        unset($_SESSION['cust_address_location_draft']);
                        if ($forceStagedAddressDefault) {
                            unset($_SESSION['cust_address_flash']);
                            header('Location: /index.php');
                        } else {
                            $_SESSION['cust_address_flash'] = $addressId === null
                                ? 'Address saved.'
                                : 'Address updated.';
                            header('Location: /cust/addresses.php');
                        }
                        exit;
                    }
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Customer address save failed: ' . $exception->getMessage());
                    $formError = 'The address could not be saved. Please try again.';
                }
            }
        } elseif ($action === 'make_default' || $action === 'set_default' || $action === 'delete') {
            $addressId = filter_var($addressIdInput, FILTER_VALIDATE_INT);
            if ($addressId === false || $addressId < 1) {
                $formError = 'Select a valid saved address.';
            } else {
                $addressOperationStep = 'begin transaction';
                try {
                    $pdo->beginTransaction();
                    $addressOperationStep = 'lock customer';
                    $lockCustomer = $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE');
                    $lockCustomer->execute([$customerId]);
                    $addressOperationStep = 'lock selected address';
                    $addressStatement = $pdo->prepare(
                        'SELECT id FROM cust_address WHERE id = ? AND customer_id = ? FOR UPDATE'
                    );
                    $addressStatement->execute([$addressId, $customerId]);
                    $address = $addressStatement->fetch();
                    if (!$address) {
                        $pdo->rollBack();
                        $formError = 'That saved address was not found.';
                    } elseif ($action === 'make_default' || $action === 'set_default') {
                        $addressOperationStep = 'clear previous default';
                        $clearDefaultsStatement = $pdo->prepare(
                            'UPDATE cust_address SET is_default = FALSE
                             WHERE customer_id = ? AND id <> ? AND is_default = TRUE'
                        );
                        customerAddressExecute($clearDefaultsStatement, [$customerId, $addressId]);
                        $addressOperationStep = 'set selected address as default';
                        $defaultStatement = $pdo->prepare(
                            'UPDATE cust_address SET is_default = TRUE WHERE id = ? AND customer_id = ?'
                        );
                        customerAddressExecute($defaultStatement, [$addressId, $customerId]);
                        $addressOperationStep = 'verify selected default';
                        $selectedAddressStatement = $pdo->prepare(
                            'SELECT id FROM cust_address
                             WHERE id = ? AND customer_id = ? AND is_default = TRUE'
                        );
                        $selectedAddressStatement->execute([$addressId, $customerId]);
                        if ($selectedAddressStatement->fetchColumn() === false) {
                            $pdo->rollBack();
                            $formError = 'The database did not confirm this address as the default. No changes were saved.';
                        } else {
                            $addressOperationStep = 'commit default selection';
                            $pdo->commit();
                            $_SESSION['cust_address_flash'] = 'Default delivery address updated.';
                            header('Location: /cust/addresses.php');
                            exit;
                        }
                    } else {
                        $addressOperationStep = 'delete selected address';
                        $deleteStatement = $pdo->prepare('DELETE FROM cust_address WHERE id = ? AND customer_id = ?');
                        $deleteStatement->execute([$addressId, $customerId]);
                        $addressOperationStep = 'check remaining defaults';
                        $defaultAddressStatement = $pdo->prepare(
                            'SELECT id FROM cust_address WHERE customer_id = ? AND is_default = TRUE LIMIT 1'
                        );
                        $defaultAddressStatement->execute([$customerId]);
                        if ($defaultAddressStatement->fetchColumn() === false) {
                            $addressOperationStep = 'find replacement default';
                            $replacementStatement = $pdo->prepare(
                                'SELECT id FROM cust_address WHERE customer_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1'
                            );
                            $replacementStatement->execute([$customerId]);
                            $replacementId = $replacementStatement->fetchColumn();
                            if ($replacementId !== false) {
                                $addressOperationStep = 'promote replacement default';
                                $pdo->prepare(
                                    'UPDATE cust_address SET is_default = TRUE WHERE id = ? AND customer_id = ?'
                                )->execute([$replacementId, $customerId]);
                            }
                        }
                        $addressOperationStep = 'commit address deletion';
                        $pdo->commit();
                        $_SESSION['cust_address_flash'] = 'Address removed.';
                        header('Location: /cust/addresses.php');
                        exit;
                    }
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log(
                        'Customer address ' . $action . ' failed for customer ' . $customerId
                        . ' and address ' . $addressId . ' at ' . $addressOperationStep
                        . ': ' . $exception->getMessage()
                    );
                    $errorCode = isset($exception->errorInfo[0])
                        ? (string)$exception->errorInfo[0]
                        : (string)$exception->getCode();
                    if (!isset($exception->errorInfo[0])
                        && preg_match('/SQLSTATE\[([A-Za-z0-9]{1,5})\]/', $exception->getMessage(), $matches)) {
                        $errorCode = $matches[1];
                    }
                    $safeErrorCode = preg_match('/^[A-Za-z0-9]{1,5}$/', $errorCode) ? $errorCode : '';
                    $errorSuffix = $safeErrorCode === '' ? '' : ' (database error ' . $safeErrorCode . ')';
                    $formError = in_array($action, ['make_default', 'set_default'], true)
                        ? 'Could not make this address the default during ' . $addressOperationStep . '. Please try again.' . $errorSuffix
                        : 'Could not delete the saved address during ' . $addressOperationStep . '. Please try again.' . $errorSuffix;
                }
            }
        } else {
            $formError = 'Choose a valid address action.';
        }
    }
}

if ($pdo instanceof PDO && $customer !== null) {
    try {
        $addressStatement = $pdo->prepare(
            'SELECT id, address_label, recipient_name, phone, address_line1, address_line2,
                    landmark, city, state, pincode, country, latitude, longitude, is_default,
                    created_at, updated_at
             FROM cust_address
             WHERE customer_id = ?
             ORDER BY is_default DESC, updated_at DESC, id DESC'
        );
        $addressStatement->execute([$customerId]);
        $addresses = $addressStatement->fetchAll();
        foreach ($addresses as $address) {
            if (in_array($address['is_default'], [true, 1, '1', 't', 'true'], true)) {
                $currentAddress = $address;
                break;
            }
        }
        if ($currentAddress === null && $addresses !== []) {
            $currentAddress = $addresses[0];
        }
        if ($addresses === []) {
            $formValues['is_default'] = true;
        }
    } catch (PDOException $exception) {
        error_log('Customer addresses query failed: ' . $exception->getMessage());
        $pageError = 'Saved addresses could not be loaded. Please try again later.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Manage your saved BuddyDukaan delivery addresses.">
    <title>Saved addresses | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #fff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --red: #b42318;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--canvas); color: var(--ink); }
        button, input, select { font: inherit; }
        a { color: var(--green-dark); text-decoration: none; font-weight: 650; }
        .site-header { position: sticky; top: 0; z-index: 4; background: rgba(255,255,255,.96); border-bottom: 1px solid var(--line); }
        .header-inner { max-width: 1160px; min-height: 64px; margin: auto; padding: 10px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        .header-brand-group { display: flex; align-items: center; gap: 14px; min-width: 0; }
        .back-link { width: 42px; height: 42px; display: inline-grid; place-items: center; flex: 0 0 auto; border: 1px solid var(--line); border-radius: 11px; color: var(--green-dark); background: #fff; }
        .back-link:hover { border-color: var(--green); background: var(--green-soft); text-decoration: none; }
        .back-link:focus-visible { outline: 3px solid rgba(24, 122, 69, .35); outline-offset: 2px; }
        .back-link svg { width: 19px; height: 19px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; color: var(--green-dark); font-size: 1.15rem; font-weight: 800; }
        .brand-mark { width: 36px; height: 36px; display: grid; place-items: center; border-radius: 11px; color: #fff; background: var(--green); }
        .header-actions { display: flex; align-items: center; gap: 10px; }
        .customer-name { color: var(--muted); font-size: .85rem; }
        main { max-width: 1160px; margin: auto; padding: 30px 24px 60px; }
        .page-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 22px; }
        h1 { margin: 0; font-size: 1.75rem; }
        .page-heading p { margin: 6px 0 0; color: var(--muted); }
        .layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(340px, .85fr); gap: 20px; align-items: start; }
        .panel { padding: 22px; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: 0 8px 26px rgba(22, 50, 31, .06); }
        .panel h2 { margin: 0 0 16px; font-size: 1.12rem; }
        .address-list { display: grid; gap: 12px; }
        .address-card { padding: 16px; border: 1px solid var(--line); border-radius: 12px; }
        .address-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .address-heading h3 { margin: 0; font-size: 1rem; }
        .default-badge { display: inline-flex; padding: 4px 8px; border-radius: 999px; background: var(--green-soft); color: var(--green-dark); font-size: .7rem; font-weight: 750; white-space: nowrap; }
        .address-details { margin: 10px 0 0; color: #435047; font-size: .88rem; line-height: 1.55; overflow-wrap: anywhere; }
        .address-contact { margin: 7px 0 0; color: var(--muted); font-size: .82rem; }
        .address-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 8px 13px; border: 1px solid transparent; border-radius: 9px; font-weight: 700; cursor: pointer; }
        .btn-primary { background: var(--green); color: #fff; }
        .btn-primary:hover { background: var(--green-dark); }
        .btn-secondary { background: #eef4ef; border-color: var(--line); color: var(--green-dark); }
        .btn-danger { background: #fff; border-color: #f2c9c6; color: var(--red); }
        .btn:disabled { opacity: .6; cursor: not-allowed; }
        form.inline { margin: 0; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 13px; }
        .field { display: grid; gap: 6px; min-width: 0; }
        .field.full { grid-column: 1 / -1; }
        .field label { color: #35443a; font-size: .82rem; font-weight: 700; }
        .field input { width: 100%; min-width: 0; min-height: 42px; padding: 9px 11px; border: 1px solid #cfd9d1; border-radius: 8px; background: white; }
        .field input:focus { outline: 3px solid rgba(24,122,69,.17); border-color: var(--green); }
        .checkbox-field { grid-column: 1 / -1; display: flex; align-items: center; gap: 9px; color: #35443a; font-size: .85rem; }
        .checkbox-field input { accent-color: var(--green); }
        .form-actions { display: flex; flex-wrap: wrap; gap: 9px; margin-top: 17px; }
        .notice { margin-bottom: 16px; padding: 12px 14px; border-radius: 9px; line-height: 1.45; }
        .notice.success { background: var(--green-soft); color: var(--green-dark); }
        .notice.error { background: #fff0ef; color: var(--red); }
        .empty-state { padding: 16px; border: 1px dashed #cbd8cd; border-radius: 12px; color: var(--muted); font-size: .88rem; line-height: 1.5; }
        .page-error { padding: 18px; border: 1px solid #f2c9c6; border-radius: 12px; background: #fff0ef; color: var(--red); }
        .heading-action { white-space: nowrap; }
        .selected-address { margin: 0 0 15px; padding: 12px; border: 1px solid var(--line); border-radius: 9px; background: var(--canvas); color: #435047; font-size: .88rem; line-height: 1.5; overflow-wrap: anywhere; }
        .location-dialog { width: min(620px, calc(100% - 24px)); max-height: min(88vh, 760px); padding: 0; border: 1px solid var(--line); border-radius: 16px; box-shadow: 0 24px 70px rgba(10, 30, 18, .24); }
        .location-dialog::backdrop { background: rgba(15, 25, 18, .55); }
        .location-dialog-content { padding: 22px; }
        .dialog-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
        .dialog-header h2 { margin: 0; font-size: 1.2rem; }
        .dialog-header p, .dialog-note { margin: 6px 0 0; color: var(--muted); font-size: .82rem; line-height: 1.45; }
        .dialog-close { width: 36px; height: 36px; border: 1px solid var(--line); border-radius: 9px; background: #fff; cursor: pointer; }
        .location-search-form { display: flex; gap: 8px; }
        .location-search-form input { flex: 1; min-width: 0; min-height: 42px; padding: 9px 11px; border: 1px solid #cfd9d1; border-radius: 8px; }
        .location-search-form input:focus { outline: 3px solid rgba(24,122,69,.17); border-color: var(--green); }
        .location-suggestions { max-height: 210px; overflow-y: auto; margin-top: 8px; border: 1px solid var(--line); border-radius: 9px; }
        .location-suggestions[hidden], .location-preview[hidden], #addressFormPanel[hidden] { display: none; }
        .location-suggestion { width: 100%; padding: 11px; border: 0; background: #fff; color: var(--ink); text-align: left; cursor: pointer; }
        .location-suggestion + .location-suggestion { border-top: 1px solid var(--line); }
        .location-suggestion:hover, .location-suggestion:focus { background: var(--green-soft); outline: 0; }
        .location-branding { display: flex; justify-content: flex-end; padding: 7px 3px 0; }
        .location-branding[hidden] { display: none; }
        .location-branding img { width: 120px; height: 14px; object-fit: contain; }
        .location-error { min-height: 1.4em; margin: 9px 0; color: var(--red); font-size: .82rem; }
        .location-preview { margin-top: 12px; }
        .location-preview-label { margin: 0 0 10px; color: #35443a; font-size: .88rem; line-height: 1.5; }
        .location-map { height: 230px; overflow: hidden; border-radius: 10px; background: var(--canvas); }
        .current-location-button { width: 100%; margin-bottom: 13px; }
        @media (max-width: 820px) { .layout { grid-template-columns: 1fr; } }
        @media (max-width: 600px) {
            .header-inner { padding: 9px 14px; }
            .customer-name { display: none; }
            main { padding: 22px 14px 40px; }
            .page-heading { align-items: flex-start; }
            h1 { font-size: 1.5rem; }
            .panel { padding: 17px; }
            .form-grid { grid-template-columns: 1fr; }
            .field.full, .checkbox-field { grid-column: auto; }
            .address-heading { align-items: flex-start; }
            .page-heading { flex-direction: column; }
            .heading-action { width: 100%; }
            .location-dialog-content { padding: 17px; }
            .location-search-form { flex-direction: column; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=5">
    <script src="/cust/theme.js?v=4" defer></script>
    <script src="/cust/cart-nav.js?v=1" defer></script>
</head>
<body>
<header class="site-header">
    <div class="header-inner">
        <div class="header-brand-group">
            <a class="back-link" href="/cust/dashboard.php" aria-label="Back to dashboard" title="Back to dashboard">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M19 12H5M12 19l-7-7 7-7"></path>
                </svg>
            </a>
            <a class="brand" href="/cust/dashboard.php">
                <span class="brand-mark" aria-hidden="true">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"></path><path d="M5 9v12h14V9M9 21v-7h6v7"></path></svg>
                </span>
                BuddyDukaan
            </a>
        </div>
        <div class="header-actions">
            <span class="customer-name"><?= customerAddressEscape((string)($customer['full_name'] ?? 'Customer')) ?></span>
            <a class="customer-cart-link" href="/cust/cart.php" aria-label="Shopping cart" title="Cart">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <path d="M3 6h18M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                <span class="customer-cart-count" data-customer-cart-count hidden>0</span>
            </a>
        </div>
    </div>
</header>
<main>
    <div class="page-heading">
        <div>
            <h1>Saved addresses</h1>
            <p>Choose a delivery address or add a new location from Google Maps.</p>
        </div>
        <button type="button" class="btn btn-primary heading-action" id="openAddressPicker">
            <span aria-hidden="true">+</span> Select new address
        </button>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="notice success" role="status"><?= customerAddressEscape($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($formError !== ''): ?>
        <div class="notice error" role="alert"><?= customerAddressEscape($formError) ?></div>
    <?php endif; ?>
    <?php if ($pageError !== ''): ?>
        <div class="page-error" role="alert"><?= customerAddressEscape($pageError) ?></div>
    <?php elseif ($customer !== null): ?>
        <div class="layout">
            <section class="panel" aria-labelledby="currentAddressTitle">
                <h2 id="currentAddressTitle">Current delivery address</h2>
                <?php if ($currentAddress === null): ?>
                    <div class="empty-state">You haven’t selected a delivery address yet. Choose a new address to get started.</div>
                <?php else: ?>
                    <?php
                    $currentAddressLines = [
                        $currentAddress['address_line1'],
                        $currentAddress['address_line2'],
                        $currentAddress['landmark'] !== null && $currentAddress['landmark'] !== ''
                            ? 'Near ' . $currentAddress['landmark']
                            : '',
                        trim($currentAddress['city'] . ', ' . $currentAddress['state'] . ' ' . $currentAddress['pincode']),
                        $currentAddress['country'],
                    ];
                    $currentIsDefault = in_array($currentAddress['is_default'], [true, 1, '1', 't', 'true'], true);
                    ?>
                    <article class="address-card">
                        <div class="address-heading">
                            <h3><?= customerAddressEscape((string)$currentAddress['address_label']) ?></h3>
                            <span class="default-badge">Currently selected</span>
                        </div>
                        <?php if (!empty($currentAddress['recipient_name'])): ?>
                            <p class="address-contact"><?= customerAddressEscape((string)$currentAddress['recipient_name']) ?></p>
                        <?php endif; ?>
                        <p class="address-details">
                            <?php foreach ($currentAddressLines as $line): ?>
                                <?php if ($line !== ''): ?>
                                    <?= customerAddressEscape((string)$line) ?><br>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </p>
                        <?php if (!empty($currentAddress['phone'])): ?>
                            <p class="address-contact">Phone: <?= customerAddressEscape((string)$currentAddress['phone']) ?></p>
                        <?php endif; ?>
                        <div class="address-actions">
                            <button
                                type="button"
                                class="btn btn-secondary edit-address"
                                data-address="<?= customerAddressEscape((string)json_encode([
                                    'id' => (int)$currentAddress['id'],
                                    'address_label' => $currentAddress['address_label'],
                                    'recipient_name' => $currentAddress['recipient_name'],
                                    'phone' => $currentAddress['phone'],
                                    'address_line1' => $currentAddress['address_line1'],
                                    'address_line2' => $currentAddress['address_line2'],
                                    'landmark' => $currentAddress['landmark'],
                                    'city' => $currentAddress['city'],
                                    'state' => $currentAddress['state'],
                                    'pincode' => $currentAddress['pincode'],
                                    'country' => $currentAddress['country'],
                                    'latitude' => $currentAddress['latitude'],
                                    'longitude' => $currentAddress['longitude'],
                                    'is_default' => $currentIsDefault,
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>"
                            >Edit</button>
                            <form class="inline delete-address-form" method="post">
                                <input type="hidden" name="csrf_token" value="<?= customerAddressEscape($_SESSION['cust_address_csrf']) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="address_id" value="<?= (int)$currentAddress['id'] ?>">
                                <button type="submit" class="btn btn-danger">Delete</button>
                            </form>
                        </div>
                    </article>
                <?php endif; ?>
            </section>

            <section class="panel" aria-labelledby="savedAddressesTitle">
                <h2 id="savedAddressesTitle">Other saved addresses</h2>
                <?php
                $otherAddresses = array_values(array_filter(
                    $addresses,
                    static function (array $address) use ($currentAddress): bool {
                        return $currentAddress === null || (int)$address['id'] !== (int)$currentAddress['id'];
                    }
                ));
                ?>
                <?php if ($otherAddresses === []): ?>
                    <div class="empty-state">No other saved addresses yet. Use “+ Select new address” to add one.</div>
                <?php else: ?>
                    <div class="address-list">
                        <?php foreach ($otherAddresses as $address): ?>
                            <?php $isDefault = in_array($address['is_default'], [true, 1, '1', 't', 'true'], true); ?>
                            <article class="address-card">
                                <div class="address-heading">
                                    <h3><?= customerAddressEscape((string)$address['address_label']) ?></h3>
                                    <?php if ($isDefault): ?><span class="default-badge">Default</span><?php endif; ?>
                                </div>
                                <?php if (!empty($address['recipient_name'])): ?>
                                    <p class="address-contact"><?= customerAddressEscape((string)$address['recipient_name']) ?></p>
                                <?php endif; ?>
                                <p class="address-details">
                                    <?= customerAddressEscape((string)$address['address_line1']) ?><br>
                                    <?php if (!empty($address['address_line2'])): ?><?= customerAddressEscape((string)$address['address_line2']) ?><br><?php endif; ?>
                                    <?php if (!empty($address['landmark'])): ?>Near <?= customerAddressEscape((string)$address['landmark']) ?><br><?php endif; ?>
                                    <?= customerAddressEscape(trim($address['city'] . ', ' . $address['state'] . ' ' . $address['pincode'])) ?><br>
                                    <?= customerAddressEscape((string)$address['country']) ?>
                                </p>
                                <?php if (!empty($address['phone'])): ?>
                                    <p class="address-contact">Phone: <?= customerAddressEscape((string)$address['phone']) ?></p>
                                <?php endif; ?>
                                <div class="address-actions">
                                    <button
                                        type="button"
                                        class="btn btn-secondary edit-address"
                                        data-address="<?= customerAddressEscape((string)json_encode([
                                            'id' => (int)$address['id'],
                                            'address_label' => $address['address_label'],
                                            'recipient_name' => $address['recipient_name'],
                                            'phone' => $address['phone'],
                                            'address_line1' => $address['address_line1'],
                                            'address_line2' => $address['address_line2'],
                                            'landmark' => $address['landmark'],
                                            'city' => $address['city'],
                                            'state' => $address['state'],
                                            'pincode' => $address['pincode'],
                                            'country' => $address['country'],
                                            'latitude' => $address['latitude'],
                                            'longitude' => $address['longitude'],
                                            'is_default' => $isDefault,
                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>"
                                    >Edit</button>
                                    <form class="inline" method="post">
                                        <input type="hidden" name="csrf_token" value="<?= customerAddressEscape($_SESSION['cust_address_csrf']) ?>">
                                        <input type="hidden" name="action" value="make_default">
                                        <input type="hidden" name="address_id" value="<?= (int)$address['id'] ?>">
                                        <button type="submit" class="btn btn-secondary">Make default</button>
                                    </form>
                                    <form class="inline delete-address-form" method="post">
                                        <input type="hidden" name="csrf_token" value="<?= customerAddressEscape($_SESSION['cust_address_csrf']) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="address_id" value="<?= (int)$address['id'] ?>">
                                        <button type="submit" class="btn btn-danger">Delete</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <section class="panel" id="addressFormPanel" aria-labelledby="addressFormTitle" <?= $showAddressForm ? '' : 'hidden' ?> style="margin-top:20px">
                <h2 id="addressFormTitle"><?= $formValues['id'] !== '' ? 'Edit address details' : 'Address details' ?></h2>
                <div class="selected-address" id="selectedAddressSummary" <?= $formValues['address_line1'] !== '' ? '' : 'hidden' ?>>
                    <?= customerAddressEscape($formValues['address_line1']) ?>
                </div>
                <form method="post" id="addressForm">
                    <input type="hidden" name="csrf_token" value="<?= customerAddressEscape($_SESSION['cust_address_csrf']) ?>">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="address_id" id="address_id" value="<?= customerAddressEscape($formValues['id']) ?>">
                    <input type="hidden" name="address_line1" id="address_line1" value="<?= customerAddressEscape($formValues['address_line1']) ?>">
                    <input type="hidden" name="city" id="city" value="<?= customerAddressEscape($formValues['city']) ?>">
                    <input type="hidden" name="state" id="state" value="<?= customerAddressEscape($formValues['state']) ?>">
                    <input type="hidden" name="pincode" id="pincode" value="<?= customerAddressEscape($formValues['pincode']) ?>">
                    <input type="hidden" name="country" id="country" value="<?= customerAddressEscape($formValues['country']) ?>">
                    <input type="hidden" name="latitude" id="latitude" value="<?= customerAddressEscape($formValues['latitude']) ?>">
                    <input type="hidden" name="longitude" id="longitude" value="<?= customerAddressEscape($formValues['longitude']) ?>">
                    <div class="form-grid">
                        <div class="field">
                            <label for="address_label">Address label</label>
                            <input id="address_label" name="address_label" maxlength="50" value="<?= customerAddressEscape($formValues['address_label']) ?>" placeholder="Home, Work, etc.">
                        </div>
                        <div class="field">
                            <label for="recipient_name">Recipient name</label>
                            <input id="recipient_name" name="recipient_name" maxlength="255" value="<?= customerAddressEscape($formValues['recipient_name']) ?>">
                        </div>
                        <div class="field">
                            <label for="phone">Contact phone</label>
                            <input id="phone" name="phone" type="tel" maxlength="20" value="<?= customerAddressEscape($formValues['phone']) ?>" autocomplete="tel">
                        </div>
                        <div class="field full">
                            <label for="address_line2">Building name, flat / house number, or other reference</label>
                            <input id="address_line2" name="address_line2" maxlength="255" value="<?= customerAddressEscape($formValues['address_line2']) ?>" autocomplete="address-line2">
                        </div>
                        <div class="field full">
                            <label for="landmark">Landmark or nearby reference</label>
                            <input id="landmark" name="landmark" maxlength="255" value="<?= customerAddressEscape($formValues['landmark']) ?>">
                        </div>
                        <label class="checkbox-field">
                            <input type="checkbox" name="is_default" value="1" <?= $formValues['is_default'] ? 'checked' : '' ?>>
                            Use as my default delivery address
                        </label>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit" id="saveAddressButton" <?= $formValues['id'] !== '' || ($formValues['latitude'] !== '' && $formValues['longitude'] !== '' && $locationDraftForForm === null) ? '' : 'disabled' ?>><?= $formValues['id'] !== '' ? 'Save changes' : 'Save address' ?></button>
                        <button class="btn btn-secondary" type="button" id="changeAddressLocation">Change Google address</button>
                    </div>
                </form>

        </section>

        <dialog class="location-dialog" id="addressLocationDialog" aria-labelledby="locationDialogTitle">
            <div class="location-dialog-content">
                <div class="dialog-header">
                    <div>
                        <h2 id="locationDialogTitle">Select a delivery address</h2>
                        <p>Choose a Google address or use your current location. Your map coordinates will be saved with the address.</p>
                    </div>
                    <button type="button" class="dialog-close" id="closeLocationDialog" aria-label="Close address selection">×</button>
                </div>
                <button type="button" class="btn btn-secondary current-location-button" id="useCurrentLocation">Use my current location</button>
                <form id="locationSearchForm" autocomplete="off">
                    <div class="location-search-form">
                        <input id="locationSearch" name="location" type="search" maxlength="160" placeholder="Search address, area or landmark" aria-label="Search a Google address" required>
                        <button type="submit" id="locationSearchButton" class="btn btn-primary">Search</button>
                    </div>
                </form>
                <div class="location-suggestions" id="locationSuggestions" role="listbox" aria-label="Google address suggestions" hidden></div>
                <div class="location-branding" id="locationBranding" hidden>
                    <img src="https://maps.gstatic.com/mapfiles/api-3/images/powered-by-google-on-white3.png" alt="Powered by Google">
                </div>
                <p class="dialog-note">Select a suggestion to preview its location. Google provides the address and map point.</p>
                <p class="location-error" id="locationError" role="status" aria-live="polite"></p>
                <div class="location-preview" id="locationPreview" hidden>
                    <p class="location-preview-label" id="locationPreviewLabel"></p>
                    <div class="form-actions">
                        <button type="button" class="btn btn-primary" id="useSelectedLocation" disabled>Select this location</button>
                    </div>
                    <div class="location-map" id="locationMap" role="application" aria-label="Map showing selected address"></div>
                </div>
            </div>
        </dialog>
    <?php endif; ?>
</main>
<script>
    const GOOGLE_MAPS_API_KEY = <?= json_encode($_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const pendingLocationDraft = <?= json_encode(
        $locationDraftForForm,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
    ) ?>;
    const addressForm = document.getElementById('addressForm');
    const addressFormPanel = document.getElementById('addressFormPanel');
    if (addressForm && addressFormPanel) {
        const defaults = {
            id: '',
            address_label: 'Home',
            recipient_name: <?= json_encode((string)($customer['full_name'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            phone: <?= json_encode((string)($customer['phone'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            address_line1: '',
            address_line2: '',
            landmark: '',
            city: '',
            state: '',
            pincode: '',
            country: 'India',
            latitude: '',
            longitude: '',
            is_default: <?= $formValues['is_default'] ? 'true' : 'false' ?>
        };
        const fields = ['address_label', 'recipient_name', 'phone', 'address_line2', 'landmark'];
        const title = document.getElementById('addressFormTitle');
        const idInput = document.getElementById('address_id');
        const defaultInput = addressForm.querySelector('[name="is_default"]');
        const addressSummary = document.getElementById('selectedAddressSummary');
        const saveAddressButton = document.getElementById('saveAddressButton');
        const locationDialog = document.getElementById('addressLocationDialog');
        const locationError = document.getElementById('locationError');
        const locationSearchForm = document.getElementById('locationSearchForm');
        const locationSearch = document.getElementById('locationSearch');
        const locationSearchButton = document.getElementById('locationSearchButton');
        const useCurrentLocationButton = document.getElementById('useCurrentLocation');
        const locationSuggestions = document.getElementById('locationSuggestions');
        const locationBranding = document.getElementById('locationBranding');
        const locationPreview = document.getElementById('locationPreview');
        const locationPreviewLabel = document.getElementById('locationPreviewLabel');
        const locationMap = document.getElementById('locationMap');
        const useSelectedLocationButton = document.getElementById('useSelectedLocation');
        let googleMapsLoader = null;
        let placesLibraryPromise = null;
        let autocompleteSessionToken = null;
        let suggestionTimer = null;
        let suggestionRequestId = 0;
        let pendingLocation = null;
        let locationMapInstance = null;
        let locationMarker = null;

        function setFormLocation(location) {
            document.getElementById('address_line1').value = location.label;
            document.getElementById('city').value = location.city;
            document.getElementById('state').value = location.state;
            document.getElementById('pincode').value = location.pincode;
            document.getElementById('country').value = location.country || 'India';
            document.getElementById('latitude').value = String(location.latitude);
            document.getElementById('longitude').value = String(location.longitude);
            addressSummary.textContent = location.label;
            addressSummary.hidden = false;
            saveAddressButton.disabled = false;
            addressFormPanel.hidden = false;
            addressFormPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        function resetAddressForm() {
            idInput.value = defaults.id;
            fields.forEach(field => {
                document.getElementById(field).value = defaults[field];
            });
            document.getElementById('address_line1').value = defaults.address_line1;
            document.getElementById('city').value = defaults.city;
            document.getElementById('state').value = defaults.state;
            document.getElementById('pincode').value = defaults.pincode;
            document.getElementById('country').value = defaults.country;
            document.getElementById('latitude').value = defaults.latitude;
            document.getElementById('longitude').value = defaults.longitude;
            addressSummary.textContent = defaults.address_line1;
            addressSummary.hidden = defaults.address_line1 === '';
            defaultInput.checked = defaults.is_default;
            title.textContent = 'Address details';
            addressForm.querySelector('button[type="submit"]').textContent = 'Save address';
            saveAddressButton.disabled = defaults.latitude === '' || defaults.longitude === '';
            addressFormPanel.hidden = true;
        }

        function openLocationPicker() {
            clearTimeout(suggestionTimer);
            suggestionRequestId++;
            locationError.textContent = '';
            locationPreview.hidden = true;
            locationSuggestions.replaceChildren();
            locationSuggestions.hidden = true;
            locationBranding.hidden = true;
            locationSearch.value = '';
            pendingLocation = null;
            useSelectedLocationButton.disabled = true;
            autocompleteSessionToken = null;
            locationDialog.showModal();
        }

        function getComponent(components, componentTypes) {
            const component = components.find(item => componentTypes.some(type => item.types.includes(type)));
            return component ? (component.longText || component.long_name || '') : '';
        }

        function locationComponents(components) {
            return {
                city: getComponent(components, ['locality', 'postal_town', 'administrative_area_level_2']),
                state: getComponent(components, ['administrative_area_level_1']),
                pincode: getComponent(components, ['postal_code']),
                country: getComponent(components, ['country']) || 'India'
            };
        }

        function loadGoogleMaps() {
            if (window.google && window.google.maps && window.google.maps.Geocoder) {
                return Promise.resolve(window.google.maps);
            }
            if (!GOOGLE_MAPS_API_KEY) {
                return Promise.reject(new Error('Google Maps is not configured. Please contact support.'));
            }
            if (!googleMapsLoader) {
                googleMapsLoader = new Promise((resolve, reject) => {
                    const callbackName = 'buddyDukaanAddressesGoogleMapsReady';
                    window[callbackName] = () => {
                        delete window[callbackName];
                        if (window.google && window.google.maps && window.google.maps.Geocoder) {
                            resolve(window.google.maps);
                        } else {
                            reject(new Error('Google Maps could not be initialized.'));
                        }
                    };
                    const script = document.createElement('script');
                    script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(GOOGLE_MAPS_API_KEY)}&callback=${callbackName}&loading=async`;
                    script.async = true;
                    script.onerror = () => {
                        delete window[callbackName];
                        reject(new Error('Google Maps could not be loaded.'));
                    };
                    document.head.appendChild(script);
                }).catch(error => {
                    googleMapsLoader = null;
                    throw error;
                });
            }
            return googleMapsLoader;
        }

        function loadPlacesLibrary() {
            if (!placesLibraryPromise) {
                placesLibraryPromise = loadGoogleMaps()
                    .then(maps => maps.importLibrary('places'))
                    .catch(error => {
                        placesLibraryPromise = null;
                        throw error;
                    });
            }
            return placesLibraryPromise;
        }

        async function completeLocation(latitude, longitude, label, components) {
            let addressComponents = components || [];
            let resolvedLabel = label || '';
            let parts = locationComponents(addressComponents);
            if (!resolvedLabel || !parts.city || !parts.state || !parts.pincode) {
                const maps = await loadGoogleMaps();
                const response = await new maps.Geocoder().geocode({
                    location: { lat: latitude, lng: longitude },
                    region: 'IN'
                });
                const result = response.results && response.results[0];
                if (result) {
                    resolvedLabel = resolvedLabel || result.formatted_address || '';
                    addressComponents = result.address_components || addressComponents;
                    parts = locationComponents(addressComponents);
                }
            }
            if (!resolvedLabel) {
                throw new Error('Google could not resolve a readable address for this location.');
            }
            if (!parts.city || !parts.state || !parts.pincode) {
                throw new Error('Google did not return the city, state, and postal code. Choose a more specific address.');
            }
            return {
                latitude,
                longitude,
                label: resolvedLabel,
                ...parts
            };
        }

        function renderLocationPreview(location) {
            pendingLocation = location;
            locationPreviewLabel.textContent = location.label;
            locationPreview.hidden = false;
            useSelectedLocationButton.disabled = false;
            locationError.textContent = '';

            const maps = window.google && window.google.maps;
            if (!maps || !maps.Map || !maps.Marker) {
                locationMap.hidden = true;
                return;
            }
            try {
                locationMap.hidden = false;
                const position = { lat: location.latitude, lng: location.longitude };
                if (!locationMapInstance) {
                    locationMapInstance = new maps.Map(locationMap, {
                        center: position,
                        zoom: 16,
                        mapTypeControl: false,
                        streetViewControl: false,
                        fullscreenControl: false
                    });
                    locationMarker = new maps.Marker({ map: locationMapInstance, position });
                } else {
                    locationMapInstance.setCenter(position);
                    locationMapInstance.setZoom(16);
                    locationMarker.setPosition(position);
                }
                requestAnimationFrame(() => {
                    maps.event.trigger(locationMapInstance, 'resize');
                    locationMapInstance.setCenter(position);
                });
            } catch (error) {
                locationMap.hidden = true;
                locationError.textContent = 'The map preview is unavailable, but this address can still be selected.';
                console.error('Could not display the selected Google address:', error);
            }
        }

        async function usePlacePrediction(prediction) {
            const requestId = ++suggestionRequestId;
            locationSuggestions.replaceChildren();
            locationSuggestions.hidden = true;
            locationBranding.hidden = true;
            locationError.textContent = 'Loading the selected address…';
            useSelectedLocationButton.disabled = true;
            try {
                const place = prediction.toPlace();
                await place.fetchFields({ fields: ['location', 'formattedAddress', 'addressComponents'] });
                if (requestId !== suggestionRequestId) return;
                if (!place.location) throw new Error('Google could not find a map point for that address.');
                const location = await completeLocation(
                    place.location.lat(),
                    place.location.lng(),
                    place.formattedAddress || '',
                    place.addressComponents || []
                );
                if (requestId === suggestionRequestId) renderLocationPreview(location);
            } catch (error) {
                if (requestId === suggestionRequestId) {
                    locationError.textContent = error.message || 'Could not load that address.';
                    useSelectedLocationButton.disabled = !pendingLocation;
                }
            }
        }

        async function fetchSuggestions(query, requestId) {
            try {
                const places = await loadPlacesLibrary();
                if (requestId !== suggestionRequestId || query !== locationSearch.value.trim()) return;
                if (!autocompleteSessionToken) {
                    autocompleteSessionToken = new places.AutocompleteSessionToken();
                }
                const response = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                    input: query,
                    language: 'en-IN',
                    region: 'in',
                    sessionToken: autocompleteSessionToken
                });
                if (requestId !== suggestionRequestId || query !== locationSearch.value.trim()) return;

                const fragment = document.createDocumentFragment();
                for (const suggestion of response.suggestions) {
                    const prediction = suggestion.placePrediction;
                    if (!prediction) continue;
                    const option = document.createElement('button');
                    option.type = 'button';
                    option.className = 'location-suggestion';
                    option.setAttribute('role', 'option');
                    option.textContent = prediction.text.toString();
                    option.addEventListener('click', () => usePlacePrediction(prediction));
                    fragment.appendChild(option);
                }
                if (fragment.childElementCount === 0) {
                    locationError.textContent = 'No Google suggestions found. Try a nearby area or landmark.';
                    return;
                }
                locationSuggestions.replaceChildren(fragment);
                locationSuggestions.hidden = false;
                locationBranding.hidden = false;
                locationError.textContent = '';
            } catch (error) {
                if (requestId === suggestionRequestId) {
                    locationError.textContent = 'Live suggestions are unavailable. Try searching the full address.';
                    console.error('Could not fetch Google address suggestions:', error);
                }
            }
        }

        document.getElementById('openAddressPicker').addEventListener('click', () => {
            resetAddressForm();
            openLocationPicker();
        });
        document.getElementById('changeAddressLocation').addEventListener('click', openLocationPicker);
        document.getElementById('closeLocationDialog').addEventListener('click', () => locationDialog.close());

        document.querySelectorAll('.edit-address').forEach(button => {
            button.addEventListener('click', () => {
                const address = JSON.parse(button.dataset.address);
                idInput.value = String(address.id);
                fields.forEach(field => {
                    document.getElementById(field).value = address[field] || '';
                });
                document.getElementById('address_line1').value = address.address_line1 || '';
                document.getElementById('city').value = address.city || '';
                document.getElementById('state').value = address.state || '';
                document.getElementById('pincode').value = address.pincode || '';
                document.getElementById('country').value = address.country || 'India';
                document.getElementById('latitude').value = address.latitude ?? '';
                document.getElementById('longitude').value = address.longitude ?? '';
                addressSummary.textContent = address.address_line1 || 'Choose a Google Maps location to finish this address.';
                addressSummary.hidden = false;
                defaultInput.checked = Boolean(address.is_default);
                title.textContent = 'Edit address details';
                addressForm.querySelector('button[type="submit"]').textContent = 'Save changes';
                saveAddressButton.disabled = false;
                addressFormPanel.hidden = false;
                addressFormPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });

        document.getElementById('useCurrentLocation').addEventListener('click', () => {
            if (!navigator.geolocation) {
                locationError.textContent = 'Location access is not supported by this browser.';
                return;
            }
            const requestId = ++suggestionRequestId;
            useCurrentLocationButton.disabled = true;
            useCurrentLocationButton.textContent = 'Finding your address…';
            locationError.textContent = 'Allow location access in your browser when prompted.';
            navigator.geolocation.getCurrentPosition(async position => {
                try {
                    const location = await completeLocation(
                        position.coords.latitude,
                        position.coords.longitude,
                        '',
                        []
                    );
                    if (requestId === suggestionRequestId) renderLocationPreview(location);
                } catch (error) {
                    if (requestId === suggestionRequestId) {
                        locationError.textContent = error.message || 'Could not resolve your current address.';
                    }
                } finally {
                    useCurrentLocationButton.disabled = false;
                    useCurrentLocationButton.textContent = 'Use my current location';
                }
            }, error => {
                const messages = {
                    1: 'Permission denied. Allow location access in your browser settings, then try again.',
                    2: 'Your location is unavailable. Check your device location settings and try again.',
                    3: 'The location request timed out. Please try again.'
                };
                if (requestId === suggestionRequestId) {
                    locationError.textContent = messages[error.code] || 'Could not get your location. Please try again.';
                }
                useCurrentLocationButton.disabled = false;
                useCurrentLocationButton.textContent = 'Use my current location';
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
        });

        locationSearch.addEventListener('input', () => {
            clearTimeout(suggestionTimer);
            const query = locationSearch.value.trim();
            const requestId = ++suggestionRequestId;
            locationSuggestions.replaceChildren();
            locationSuggestions.hidden = true;
            locationBranding.hidden = true;
            locationPreview.hidden = true;
            pendingLocation = null;
            useSelectedLocationButton.disabled = true;
            if (query.length < 2) {
                autocompleteSessionToken = null;
                return;
            }
            suggestionTimer = setTimeout(() => fetchSuggestions(query, requestId), 250);
        });

        locationSearchForm.addEventListener('submit', async event => {
            event.preventDefault();
            clearTimeout(suggestionTimer);
            const requestId = ++suggestionRequestId;
            autocompleteSessionToken = null;
            locationSuggestions.replaceChildren();
            locationSuggestions.hidden = true;
            locationBranding.hidden = true;
            locationPreview.hidden = true;
            pendingLocation = null;
            useSelectedLocationButton.disabled = true;
            const query = locationSearch.value.trim();
            if (query.length < 2) {
                locationError.textContent = 'Enter at least 2 characters to search.';
                return;
            }
            locationSearchButton.disabled = true;
            locationSearchButton.textContent = 'Searching…';
            locationError.textContent = 'Searching Google Maps…';
            try {
                const maps = await loadGoogleMaps();
                const response = await new maps.Geocoder().geocode({ address: query, region: 'IN' });
                const result = response.results && response.results[0];
                if (!result || !result.geometry || !result.geometry.location) {
                    throw new Error('No matching address found. Try a nearby area or landmark.');
                }
                if (requestId !== suggestionRequestId) return;
                const location = await completeLocation(
                    result.geometry.location.lat(),
                    result.geometry.location.lng(),
                    result.formatted_address || '',
                    result.address_components || []
                );
                if (requestId === suggestionRequestId) renderLocationPreview(location);
            } catch (error) {
                if (requestId === suggestionRequestId) {
                    locationError.textContent = error.message || 'Could not search that location.';
                }
            } finally {
                locationSearchButton.disabled = false;
                locationSearchButton.textContent = 'Search';
            }
        });

        useSelectedLocationButton.addEventListener('click', () => {
            if (!pendingLocation) return;
            setFormLocation(pendingLocation);
            locationDialog.close();
        });

        document.querySelectorAll('.delete-address-form').forEach(form => {
            form.addEventListener('submit', event => {
                if (!window.confirm('Delete this saved address?')) event.preventDefault();
            });
        });

        if (pendingLocationDraft) {
            defaultInput.checked = true;
            saveAddressButton.disabled = true;
            completeLocation(
                pendingLocationDraft.latitude,
                pendingLocationDraft.longitude,
                pendingLocationDraft.label,
                []
            ).then(location => {
                setFormLocation(location);
                defaultInput.checked = true;
                locationError.textContent = 'Add your building or flat details, then save this as your default address.';
            }).catch(error => {
                openLocationPicker();
                locationError.textContent = error.message || 'Could not complete the selected address. Search for a more specific location.';
            });
        }
    }
</script>
</body>
</html>
