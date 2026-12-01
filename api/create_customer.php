<?php
declare(strict_types=1);

require_once __DIR__ . '/../backend/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$db = null;
$transactionStarted = false;

try {
    if (empty($_SESSION['user']['id'])) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'Sign in before creating a customer.'], 401);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    if (!is_array($input)) {
        throw new InvalidArgumentException('Invalid customer request.');
    }

    ErpSecurity::assertSameOrigin();
    ErpSecurity::verifyCsrfToken($input['csrf_token'] ?? null);

    $userId = (int) $_SESSION['user']['id'];
    $branchId = filter_var($input['branch_id'] ?? null, FILTER_VALIDATE_INT);
    if ($branchId === false || $branchId <= 0) {
        throw new InvalidArgumentException('Choose an active branch.');
    }

    $name = trim(is_scalar($input['name'] ?? null) ? (string) $input['name'] : '');
    $phone = trim(is_scalar($input['phone'] ?? null) ? (string) $input['phone'] : '');
    $address = trim(is_scalar($input['address'] ?? null) ? (string) $input['address'] : '');
    if ($name === '' || mb_strlen($name) > 150) {
        throw new InvalidArgumentException('Enter a customer name up to 150 characters.');
    }
    if (strlen($phone) > 30) {
        throw new InvalidArgumentException('The phone number must be 30 characters or fewer.');
    }
    if (mb_strlen($address) > 255) {
        throw new InvalidArgumentException('The address must be 255 characters or fewer.');
    }

    $normalizedPhone = preg_replace('/\D+/', '', $phone);
    $normalizedPhone = $normalizedPhone === '' ? null : $normalizedPhone;
    if ($normalizedPhone !== null && strlen($normalizedPhone) > 20) {
        throw new InvalidArgumentException('The normalized phone number is too long.');
    }

    $db = erp_db();
    if (
        !ErpAuth::canAccessBranch($db, $userId, $branchId)
        || !ErpAuth::hasPermission($db, $userId, $branchId, 'customers.create')
    ) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'You cannot create customers for this branch.'], 403);
    }

    $db->begin_transaction();
    $transactionStarted = true;

    $duplicateCheck = $db->prepare(
        "SELECT id FROM customers WHERE name = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1 FOR UPDATE"
    );
    $duplicateCheck->bind_param('s', $name);
    $duplicateCheck->execute();
    $duplicate = $duplicateCheck->get_result()->fetch_assoc();
    $duplicateCheck->close();
    if ($duplicate !== null) {
        $db->rollback();
        $transactionStarted = false;
        ErpSecurity::jsonResponse(
            ['success' => false, 'error' => 'An active customer with this name already exists. Select that customer from the list.'],
            409
        );
    }

    $code = 'CUS-' . strtoupper(bin2hex(random_bytes(6)));
    $phoneValue = $phone === '' ? null : $phone;
    $addressValue = $address === '' ? null : $address;
    $customerInsert = $db->prepare(
        'INSERT INTO customers (code, name, phone, phone_normalized, address, home_branch_id, created_by) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $customerInsert->bind_param('sssssii', $code, $name, $phoneValue, $normalizedPhone, $addressValue, $branchId, $userId);
    $customerInsert->execute();
    $customerId = (int) $db->insert_id;
    $customerInsert->close();

    $action = 'create';
    $entityType = 'customer';
    $auditValues = json_encode([
        'code' => $code,
        'name' => $name,
        'phone' => $phoneValue,
        'address' => $addressValue,
        'home_branch_id' => $branchId,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $auditInsert = $db->prepare(
        'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, new_values, ip_address, user_agent) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $auditInsert->bind_param('iississs', $userId, $branchId, $action, $entityType, $customerId, $auditValues, $ipAddress, $userAgent);
    $auditInsert->execute();
    $auditInsert->close();

    $db->commit();
    $transactionStarted = false;

    ErpSecurity::jsonResponse([
        'success' => true,
        'customer' => [
            'id' => $customerId,
            'name' => $name,
            'phone' => $phoneValue,
        ],
    ], 201);
} catch (InvalidArgumentException $exception) {
    if ($transactionStarted && $db instanceof mysqli) {
        $db->rollback();
    }
    ErpSecurity::jsonResponse(['success' => false, 'error' => $exception->getMessage()], 422);
} catch (Throwable $exception) {
    if ($transactionStarted && $db instanceof mysqli) {
        $db->rollback();
    }
    error_log('POS customer creation failed: ' . $exception->getMessage());
    ErpSecurity::jsonResponse(['success' => false, 'error' => 'The customer could not be saved. No customer changes were kept.'], 500);
}
