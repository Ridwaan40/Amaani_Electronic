<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$db = erp_db();
$branch = lazyListRequireBranch($db, $lazyListUser, 'purchase_returns.view', false);
$offset = lazyListOffset();
$returnNo = lazyListString('return_no');
$supplier = lazyListString('supplier', 20);
$product = lazyListString('product', 20);
$method = lazyListString('method', 30);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');

if (!in_array($method, ['', 'All', 'cash_refund', 'supplier_credit'], true)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid refund method filter.'], 400);
}

$supplierId = 0;
if ($supplier !== '' && $supplier !== 'All') {
    $supplierId = filter_var($supplier, FILTER_VALIDATE_INT);
    if ($supplierId === false || $supplierId <= 0) {
        lazyListRespond(['success' => false, 'error' => 'Invalid supplier filter.'], 400);
    }
}
$productId = 0;
if ($product !== '' && $product !== 'All') {
    $productId = filter_var($product, FILTER_VALIDATE_INT);
    if ($productId === false || $productId <= 0) {
        lazyListRespond(['success' => false, 'error' => 'Invalid product filter.'], 400);
    }
}

$where = ["pr.branch_id = ?", "pr.status = 'completed'"];
$params = [$branch['id']];
if ($returnNo !== '') {
    $where[] = 'pr.return_no LIKE ?';
    $params[] = '%' . $returnNo . '%';
}
if ($supplierId > 0) {
    $where[] = 'pr.supplier_id = ?';
    $params[] = $supplierId;
}
if ($productId > 0) {
    $where[] = 'pri.product_id = ?';
    $params[] = $productId;
}
if ($method !== '' && $method !== 'All') {
    $where[] = 'pr.settlement = ?';
    $params[] = $method;
}
if ($startDate !== '') {
    $where[] = 'pr.return_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'pr.return_date <= ?';
    $params[] = $endDate;
}
$whereSql = implode(' AND ', $where);
$fromSql = 'FROM purchase_return_items pri '
    . 'JOIN purchase_returns pr ON pr.id = pri.return_id '
    . 'JOIN suppliers s ON s.id = pr.supplier_id '
    . 'JOIN products p ON p.id = pri.product_id '
    . 'LEFT JOIN users u ON u.id = pr.created_by ';

$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sql = "SELECT pri.id, pr.id AS return_id, pr.return_no, pr.return_date, s.name AS supplier, "
    . 'p.name AS product_name, pri.qty AS return_qty, pri.unit_cost, pri.line_total AS total_amount, '
    . "pr.settlement, CASE pr.settlement WHEN 'cash_refund' THEN 'Cash Refund' "
    . "ELSE 'Supplier Credit' END AS refund_method, pr.reason, COALESCE(u.full_name, '') AS recorded_by "
    . "{$fromSql} WHERE {$whereSql} ORDER BY pr.id DESC, pri.id DESC LIMIT 80 OFFSET {$offset}";
$statement = $lazyListPdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
