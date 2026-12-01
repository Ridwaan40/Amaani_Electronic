<?php
declare(strict_types=1);

require_once __DIR__ . '/../backend/bootstrap.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../backend/PosSaleService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if (empty($_SESSION['user']['id'])) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'Sign in before creating a sale.'], 401);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    if (!is_array($input)) {
        throw new InvalidArgumentException('Invalid sale request.');
    }
    ErpSecurity::assertSameOrigin();
    ErpSecurity::verifyCsrfToken($input['csrf_token'] ?? null);

    $userId = (int) $_SESSION['user']['id'];
    $branchName = trim((string) ($input['branch'] ?? ''));
    if ($branchName === '') {
        throw new InvalidArgumentException('Choose a branch for this sale.');
    }

    $db = erp_db();
    $branchQuery = $db->prepare("SELECT id FROM branches WHERE name = ? AND status = 'active' LIMIT 1");
    $branchQuery->bind_param('s', $branchName);
    $branchQuery->execute();
    $branchRow = $branchQuery->get_result()->fetch_assoc();
    $branchQuery->close();
    $branchId = $branchRow === null ? 0 : (int) $branchRow['id'];
    if (
        $branchId <= 0
        || !ErpAuth::canAccessBranch($db, $userId, $branchId)
        || !ErpAuth::hasPermission($db, $userId, $branchId, 'sales.create')
    ) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'You cannot create sales for this branch.'], 403);
    }

    $canOverridePrice = ErpAuth::hasPermission($db, $userId, $branchId, 'sales.price_override');
    $canDiscount = ErpAuth::hasPermission($db, $userId, $branchId, 'sales.discount');
    $sale = PosSaleService::create(getDB(), $userId, $branchId, $input, $canOverridePrice, $canDiscount);

    ErpSecurity::jsonResponse([
        'success' => true,
        'saleId' => $sale['sale_id'],
        'invoiceNumber' => $sale['sale_no'],
        'customerName' => $sale['customer_name'],
        'date' => $sale['date'],
        'subtotal' => $sale['subtotal'],
        'totalSale' => $sale['total_sale'],
        'paidAmount' => $sale['paid_amount'],
        'remainingDebt' => $sale['remaining_debt'],
    ]);
} catch (InvalidArgumentException $exception) {
    ErpSecurity::jsonResponse(['success' => false, 'error' => $exception->getMessage()], 422);
} catch (Throwable $exception) {
    error_log('POS sale creation failed: ' . $exception->getMessage());
    ErpSecurity::jsonResponse(
        ['success' => false, 'error' => 'The sale could not be saved. No sale, payment, or stock changes were kept.'],
        500
    );
}
