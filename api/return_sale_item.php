<?php
declare(strict_types=1);

require_once __DIR__ . '/../backend/bootstrap.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../backend/SalesReturnService.php';

if (empty($_SESSION['user']['id'])) {
    ErpSecurity::jsonResponse(['success' => false, 'error' => 'Sign in before returning a sale item.'], 401);
}

try {
    try {
        ErpSecurity::assertSameOrigin();
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            throw new InvalidArgumentException('Invalid sales-return request.');
        }
        ErpSecurity::verifyCsrfToken($input['csrf_token'] ?? null);
    } catch (RuntimeException $exception) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => $exception->getMessage()], 403);
    }

    $saleItemId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if ($saleItemId === false || $saleItemId <= 0) {
        throw new InvalidArgumentException('Choose a valid sale item.');
    }

    $userId = (int) $_SESSION['user']['id'];
    $db = getDB();
    $branchQuery = $db->prepare(
        'SELECT s.branch_id FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.id = ? LIMIT 1'
    );
    $branchQuery->execute([$saleItemId]);
    $branchId = (int) $branchQuery->fetchColumn();
    if ($branchId <= 0) {
        ErpSecurity::jsonResponse(['success' => false, 'error' => 'The sale item was not found.'], 404);
    }

    $authDb = erp_db();
    if (
        !ErpAuth::canAccessBranch($authDb, $userId, $branchId)
        || !ErpAuth::hasPermission($authDb, $userId, $branchId, 'sales_returns.create')
        || !ErpAuth::hasPermission($authDb, $userId, $branchId, 'sales_returns.approve')
    ) {
        ErpSecurity::jsonResponse(
            ['success' => false, 'error' => 'You need branch access and sales-return create/approve permissions.'],
            403
        );
    }

    $result = SalesReturnService::create(
        $db,
        $userId,
        $branchId,
        (int) $saleItemId,
        $input['qty'] ?? null
    );
    ErpSecurity::jsonResponse(['success' => true] + $result);
} catch (InvalidArgumentException $exception) {
    ErpSecurity::jsonResponse(['success' => false, 'error' => $exception->getMessage()], 422);
} catch (Throwable $exception) {
    error_log('Sales return failed: ' . $exception->getMessage());
    ErpSecurity::jsonResponse(
        ['success' => false, 'error' => 'The sales return could not be posted. No stock or financial changes were kept.'],
        500
    );
}
