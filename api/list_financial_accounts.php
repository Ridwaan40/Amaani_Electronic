<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$branch = lazyListRequireBranch(erp_db(), $lazyListUser, 'banking.view');
$type = lazyListString('type', 20);
if ($type !== '' && !in_array($type, ['cash', 'bank', 'mobile_wallet'], true)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid account type filter.'], 400);
}

$where = [];
$params = [];
if ($branch['id'] > 0) {
    $where[] = '(fa.branch_id = ? OR fa.branch_id IS NULL)';
    $params[] = $branch['id'];
}
if ($type !== '') {
    $where[] = 'fa.account_type = ?';
    $params[] = $type;
}
$fromSql = 'FROM financial_accounts fa LEFT JOIN branches b ON b.id = fa.branch_id '
    . 'JOIN payment_methods pm ON pm.id = fa.payment_method_id '
    . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id';
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$countQuery = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql}{$whereSql}");
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();
$rowsQuery = $lazyListPdo->prepare(
    'SELECT fa.id, fa.branch_id, fa.payment_method_id, fa.account_type, fa.name, fa.bank_name, '
    . 'fa.account_no, fa.account_name, fa.merchant_no, fa.gl_account_id, fa.opening_balance, fa.current_balance, '
    . 'fa.is_main, fa.status, b.name AS branch_name, pm.name AS payment_method_name, '
    . 'ga.code AS gl_code, ga.name AS gl_name '
    . "{$fromSql}{$whereSql} "
    . 'ORDER BY (fa.branch_id IS NULL) DESC, b.name, fa.account_type, fa.name, fa.id '
    . "LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute($params);
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
