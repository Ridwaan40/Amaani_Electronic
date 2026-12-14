<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$customerId = lazyListString('customer_id', 20);
$search = lazyListString('q');
$department = lazyListString('dept', 100);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');
if ($customerId !== '' && !ctype_digit($customerId)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid customer selection.'], 400);
}
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
if (!defined('DB_NAME') || DB_NAME !== 'erp' || ((int) $customerId <= 0 && $search === '')) {
    lazyListRespond(['success' => true, 'rows' => [], 'total' => 0, 'has_more' => false]);
}

$customerWhere = ['c.deleted_at IS NULL'];
$customerParams = [];
if ((int) $customerId > 0) {
    $customerWhere[] = 'c.id = ?';
    $customerParams[] = (int) $customerId;
} else {
    $pattern = '%' . $search . '%';
    $customerWhere[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(s.sale_no, '') LIKE ?)";
    array_push($customerParams, $pattern, $pattern, $pattern);
}
$customerStatement = $lazyListPdo->prepare(
    'SELECT DISTINCT c.id FROM customers c LEFT JOIN sales s ON s.customer_id = c.id '
    . 'WHERE ' . implode(' AND ', $customerWhere)
);
$customerStatement->execute($customerParams);
$customerIds = array_map('intval', $customerStatement->fetchAll(PDO::FETCH_COLUMN));
if (!$customerIds) {
    lazyListRespond(['success' => true, 'rows' => [], 'total' => 0, 'has_more' => false]);
}

$placeholders = implode(',', array_fill(0, count($customerIds), '?'));
$where = [
    "cp.customer_id IN ({$placeholders})",
    "cp.status = 'posted'",
    "cp.direction = 'in'",
    "cp.purpose IN ('debt_collection', 'repair_deposit')",
];
$params = $customerIds;
if ($department !== '' && $department !== 'All Departments') {
    $where[] = 'b.name = ?';
    $params[] = $department;
}
if ($startDate !== '') {
    $where[] = 'cp.payment_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'cp.payment_date <= ?';
    $params[] = $endDate;
}
$whereSql = implode(' AND ', $where);
$fromSql = 'FROM customer_payments cp LEFT JOIN customers c ON c.id = cp.customer_id '
    . 'LEFT JOIN branches b ON b.id = cp.branch_id '
    . 'LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id '
    . 'LEFT JOIN financial_accounts fa ON fa.id = cp.financial_account_id '
    . 'LEFT JOIN users uc ON uc.id = cp.created_by';

$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();
$rowsStatement = $lazyListPdo->prepare(
    'SELECT cp.payment_no, cp.payment_date, cp.purpose, cp.amount, cp.discount_amount, '
    . 'cp.previous_balance, cp.balance_after, cp.reference_no, cp.notes, c.name AS customer_name, '
    . "COALESCE(pm.name, 'Cash On Hand') AS payment_method, COALESCE(fa.name, '') AS account_name, "
    . "COALESCE(uc.full_name, uc.username, 'Admin') AS received_by {$fromSql} "
    . "WHERE {$whereSql} ORDER BY cp.payment_date DESC, cp.id DESC LIMIT 80 OFFSET {$offset}"
);
$rowsStatement->execute($params);
$rows = $rowsStatement->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
