<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$isErp = defined('DB_NAME') && DB_NAME === 'erp';
$currentBranch = lazyListString('branch', 100);
$customerId = lazyListString('customer_id', 20);
$search = lazyListString('q');
$tableSearch = lazyListString('table_search');
$sort = lazyListString('sort', 20);
$direction = strtolower(lazyListString('dir', 4)) === 'asc' ? 'ASC' : 'DESC';
if ($customerId !== '' && !ctype_digit($customerId)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid customer selection.'], 400);
}

$balanceColumn = $isErp ? 'c.current_balance' : 'c.balance';
$where = [$isErp ? 'c.deleted_at IS NULL' : '1 = 1'];
$params = [];
$joinSql = $isErp ? ' LEFT JOIN branches b ON b.id = c.home_branch_id' : '';
if ($currentBranch !== 'All Branches') {
    if ($isErp) {
        $where[] = '(b.name = ? OR c.home_branch_id IS NULL)';
    } else {
        $where[] = 'c.branch = ?';
    }
    $params[] = $currentBranch;
}
if ((int) $customerId > 0) {
    $where[] = 'c.id = ?';
    $params[] = (int) $customerId;
} elseif ($search !== '') {
    $where[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(c.address, '') LIKE ?)";
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern);
} else {
    $where[] = "{$balanceColumn} > 0";
}
if ($tableSearch !== '') {
    $where[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(c.address, '') LIKE ? "
        . "OR CAST({$balanceColumn} AS CHAR) LIKE ?)";
    $pattern = '%' . $tableSearch . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern);
}
$whereSql = implode(' AND ', $where);
$fromSql = "FROM customers c{$joinSql}";

$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sortColumns = [
    'name' => 'c.name',
    'phone' => 'c.phone',
    'address' => 'c.address',
    'balance' => $balanceColumn,
];
$orderBy = $sortColumns[$sort] ?? $balanceColumn;
$rowsStatement = $lazyListPdo->prepare(
    'SELECT c.id, c.code, c.name, COALESCE(c.phone, \'0\') AS phone, '
    . "COALESCE(c.address, 'Boorama') AS address, {$balanceColumn} AS balance "
    . "{$fromSql} WHERE {$whereSql} ORDER BY {$orderBy} {$direction}, c.name ASC "
    . "LIMIT 80 OFFSET {$offset}"
);
$rowsStatement->execute($params);
$rows = $rowsStatement->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
