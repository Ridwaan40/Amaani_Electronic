<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$name = lazyListString('supplier_name');
$phone = lazyListString('phone');
$address = lazyListString('address');

$where = ['s.deleted_at IS NULL'];
$params = [];
if ($name !== '') {
    $where[] = 's.name LIKE ?';
    $params[] = '%' . $name . '%';
}
if ($phone !== '') {
    $where[] = 's.phone LIKE ?';
    $params[] = '%' . $phone . '%';
}
if ($address !== '') {
    $where[] = 's.address LIKE ?';
    $params[] = '%' . $address . '%';
}
$whereSql = implode(' AND ', $where);

$countQuery = $lazyListPdo->prepare(
    "SELECT COUNT(*) FROM suppliers s WHERE {$whereSql}"
);
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();

$rowsQuery = $lazyListPdo->prepare(
    "SELECT s.*, s.current_balance AS balance, "
    . "COALESCE(u.full_name, 'N/A') AS created_user, DATE(s.created_at) AS joined_at "
    . "FROM suppliers s LEFT JOIN users u ON u.id = s.created_by WHERE {$whereSql} "
    . "ORDER BY s.id ASC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute($params);
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
