<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$supplier = lazyListString('supplier');
$transactionType = lazyListString('tx', 20);
$term = lazyListString('term', 60);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');
$search = lazyListString('search');

if ($transactionType !== '' && !in_array($transactionType, ['Debit', 'Credit'], true)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid liability transaction filter.'], 400);
}
if ($term !== '' && !in_array($term, ['Short Term Liability', 'Long Term Liability'], true)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid liability term filter.'], 400);
}

$where = ['1 = 1'];
$params = [];
if ($supplier !== '') {
    $where[] = 'supplier_name = ?';
    $params[] = $supplier;
}
if ($transactionType !== '') {
    $where[] = 'transaction_type = ?';
    $params[] = $transactionType;
}
if ($term !== '') {
    $where[] = 'liability_term = ?';
    $params[] = $term;
}
if ($startDate !== '') {
    $where[] = 'payment_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'payment_date <= ?';
    $params[] = $endDate;
}
if ($search !== '') {
    $where[] = '(supplier_name LIKE ? OR description LIKE ? OR created_user LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern);
}
$whereSql = implode(' AND ', $where);

$countQuery = $lazyListPdo->prepare("SELECT COUNT(*) FROM liabilities WHERE {$whereSql}");
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();
$rowsQuery = $lazyListPdo->prepare(
    "SELECT * FROM liabilities WHERE {$whereSql} ORDER BY payment_date DESC, id DESC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute($params);
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
