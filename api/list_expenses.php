<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$db = erp_db();
$branch = lazyListRequireBranch($db, $lazyListUser, 'expenses.view');
$status = lazyListString('status', 30);
$categoryId = lazyListString('category_id', 20);
$dateFrom = lazyListDate('date_from');
$dateTo = lazyListDate('date_to');
$search = lazyListString('search', 100);
if ($status !== '' && !in_array($status, ['posted', 'pending_approval', 'rejected', 'voided'], true)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid expense status filter.'], 400);
}
if ($categoryId !== '' && !ctype_digit($categoryId)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid expense category filter.'], 400);
}

$where = [];
$params = [];
if ($branch['id'] > 0) {
    $where[] = 'e.branch_id = ?';
    $params[] = $branch['id'];
}
if ($status !== '') {
    $where[] = 'e.status = ?';
    $params[] = $status;
}
if ($categoryId !== '') {
    $where[] = 'e.expense_category_id = ?';
    $params[] = (int) $categoryId;
}
if ($dateFrom !== '') {
    $where[] = 'e.expense_date >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'e.expense_date <= ?';
    $params[] = $dateTo;
}
if ($search !== '') {
    $where[] = '(e.expense_no LIKE ? OR e.payee LIKE ? OR e.description LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern);
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$fromSql = 'FROM expenses e JOIN expense_categories ec ON ec.id = e.expense_category_id '
    . 'JOIN financial_accounts fa ON fa.id = e.financial_account_id '
    . 'JOIN payment_methods pm ON pm.id = e.payment_method_id '
    . 'JOIN branches b ON b.id = e.branch_id '
    . 'LEFT JOIN journal_entries je ON je.id = e.journal_entry_id '
    . "LEFT JOIN journal_entries reversal ON reversal.reversal_of_id = e.journal_entry_id "
    . "AND reversal.source_type = 'expense_reversal'";

$countQuery = $db->prepare("SELECT COUNT(*) {$fromSql}{$whereSql}");
$countQuery->execute($params);
$total = (int) $countQuery->get_result()->fetch_row()[0];
$rowsQuery = $db->prepare(
    'SELECT e.id, e.expense_no, e.branch_id, e.expense_category_id, e.expense_date, e.amount, '
    . 'e.payment_method_id, e.financial_account_id, e.payee, e.description, e.status, '
    . 'e.journal_entry_id, ec.name AS category_name, ec.classification, '
    . 'fa.name AS account_name, pm.name AS payment_method_name, b.name AS branch_name, '
    . 'je.entry_no AS journal_no, reversal.entry_no AS reversal_journal_no '
    . "{$fromSql}{$whereSql} ORDER BY e.expense_date DESC, e.id DESC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute($params);
$rows = $rowsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
$rowsQuery->close();
$countQuery->close();
foreach ($rows as &$row) {
    $rowBranchId = (int) $row['branch_id'];
    $row['can_edit'] = ErpAuth::hasPermission($db, (int) $lazyListUser['id'], $rowBranchId, 'expenses.edit');
    $row['can_delete'] = ErpAuth::hasPermission($db, (int) $lazyListUser['id'], $rowBranchId, 'expenses.delete');
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
