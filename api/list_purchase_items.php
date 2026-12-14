<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$db = erp_db();
$branch = lazyListRequireBranch($db, $lazyListUser, 'purchases.view', false);
$offset = lazyListOffset();
$product = lazyListString('product');
$supplier = lazyListString('supplier', 20);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');

$supplierId = 0;
if ($supplier !== '' && $supplier !== 'All') {
    $supplierId = filter_var($supplier, FILTER_VALIDATE_INT);
    if ($supplierId === false || $supplierId <= 0) {
        lazyListRespond(['success' => false, 'error' => 'Invalid supplier filter.'], 400);
    }
}

$where = ["pu.branch_id = ?", "pu.status = 'received'"];
$params = [$branch['id']];
if ($product !== '') {
    $where[] = 'p.name LIKE ?';
    $params[] = '%' . $product . '%';
}
if ($supplierId > 0) {
    $where[] = 's.id = ?';
    $params[] = $supplierId;
}
if ($startDate !== '') {
    $where[] = 'pu.purchase_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'pu.purchase_date <= ?';
    $params[] = $endDate;
}
$whereSql = implode(' AND ', $where);
$fromSql = 'FROM purchase_items pi JOIN purchases pu ON pu.id = pi.purchase_id '
    . 'JOIN products p ON p.id = pi.product_id JOIN suppliers s ON s.id = pu.supplier_id '
    . 'LEFT JOIN users u ON u.id = pu.created_by ';

$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sql = "SELECT pi.id, pu.id AS purchase_id, p.name AS product_name, pi.qty, pi.returned_qty, "
    . 'pi.unit_cost AS last_price, '
    . 'ROUND(pi.additional_cost_per_unit * pi.qty, 2) AS add_cost, pi.line_total AS total_cost, '
    . 'GREATEST(pi.qty - pi.returned_qty, 0) AS remaining_qty, s.name AS supplier, '
    . "COALESCE(u.full_name, '') AS created_user, pu.purchase_date AS purchased_date "
    . "{$fromSql} WHERE {$whereSql} ORDER BY pi.id DESC LIMIT 80 OFFSET {$offset}";
$statement = $lazyListPdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
