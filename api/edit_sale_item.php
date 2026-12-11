<?php
declare(strict_types=1);

require_once __DIR__ . '/../backend/bootstrap.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../backend/SaleItemEditService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if (empty($_SESSION['user']['id'])) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'Sign in before editing a sale item.'], 401);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        throw new InvalidArgumentException('Invalid sale-item edit request.');
    }
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($input['csrf_token'] ?? null);
    } catch (RuntimeException $exception) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => $exception->getMessage()], 403);
    }

    $saleItemId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if ($saleItemId === false || $saleItemId <= 0) {
        throw new InvalidArgumentException('Choose a valid sale item.');
    }
    if (!is_string($input['product_name'] ?? null)) {
        throw new InvalidArgumentException('Enter an item description.');
    }

    $db = getDB();
    $branchQuery = $db->prepare(
        'SELECT s.branch_id FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.id = ? LIMIT 1'
    );
    $branchQuery->execute([(int) $saleItemId]);
    $branchId = (int) $branchQuery->fetchColumn();
    if ($branchId <= 0) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'The sale item was not found.'], 404);
    }

    $userId = (int) $_SESSION['user']['id'];
    $authDb = erp_db();
    if (
        !ErpAuth::canAccessBranch($authDb, $userId, $branchId)
        || !ErpAuth::hasPermission($authDb, $userId, $branchId, 'sales.approve')
    ) {
        ErpSecurity::jsonResponse(
            ['success' => false, 'error' => 'You need branch access and sales-approval permission to edit a posted invoice.'],
            403
        );
    }

    $result = SaleItemEditService::update(
        $db,
        $userId,
        $branchId,
        (int) $saleItemId,
        $input['product_name'],
        $input['qty'] ?? null,
        $input['sold_price'] ?? null,
        ErpAuth::hasPermission($authDb, $userId, $branchId, 'sales.price_override')
    );
    ErpSecurity::jsonResponse(['success' => true] + $result);
} catch (InvalidArgumentException $exception) {
    ErpSecurity::jsonResponse(['success' => false, 'error' => $exception->getMessage()], 422);
} catch (Throwable $exception) {
    error_log('Sale item edit failed: ' . $exception->getMessage());
    ErpSecurity::jsonResponse(
        ['success' => false, 'error' => 'The sale item could not be updated. No invoice, stock, or ledger changes were kept.'],
        500
    );
}
