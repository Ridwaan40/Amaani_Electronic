<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$name = lazyListString('customer_name');
$phone = lazyListString('phone_number');
$address = lazyListString('address');
$balanceStatus = lazyListString('balance_status', 30);
$search = lazyListString('search');

$where = ['1 = 1'];
$params = [];
if ($name !== '') {
    $where[] = 'name LIKE ?';
    $params[] = '%' . $name . '%';
}
if ($phone !== '') {
    $where[] = 'phone LIKE ?';
    $params[] = '%' . $phone . '%';
}
if ($address !== '') {
    $where[] = 'address LIKE ?';
    $params[] = '%' . $address . '%';
}
if ($balanceStatus === 'Has Balance/Debt' || $balanceStatus === 'debt') {
    $where[] = 'current_balance > 0';
} elseif ($balanceStatus === 'Zero Balance' || $balanceStatus === 'zero') {
    $where[] = 'current_balance <= 0';
} elseif (!in_array($balanceStatus, ['', 'All Customers'], true)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid customer balance filter.'], 400);
}
if ($search !== '') {
    $where[] = '(name LIKE ? OR phone LIKE ? OR code LIKE ? OR address LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern);
}
$whereSql = implode(' AND ', $where);

$countQuery = $lazyListPdo->prepare("SELECT COUNT(*) FROM customers WHERE {$whereSql}");
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();

$rowsQuery = $lazyListPdo->prepare(
    'SELECT customers.*, customers.current_balance AS balance, DATE(customers.created_at) AS joined_at '
    . "FROM customers WHERE {$whereSql} ORDER BY id DESC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute($params);
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
