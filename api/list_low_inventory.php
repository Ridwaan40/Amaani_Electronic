<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$db = erp_db();
$branch = lazyListRequireBranch($db, $lazyListUser, 'inventory.view');
$isGlobalView = $branch['id'] === 0;
$search = lazyListString('q', 200);
$offset = lazyListOffset();

$groupedSql = 'SELECT p.id, p.sku, p.name, c.name AS category, u.code AS unit, '
    . 'b.name AS branch_name, bp.reorder_level, COALESCE(SUM(sb.qty_on_hand), 0) AS quantity, '
    . 'GREATEST(bp.reorder_level - COALESCE(SUM(sb.qty_on_hand), 0), 0) AS shortage '
    . 'FROM branch_products bp '
    . "JOIN products p ON p.id = bp.product_id AND p.status = 'active' AND p.product_kind = 'stock' "
    . 'JOIN branches b ON b.id = bp.branch_id '
    . 'LEFT JOIN stock_balances sb ON sb.product_id = bp.product_id AND sb.branch_id = bp.branch_id '
    . 'LEFT JOIN categories c ON c.id = p.category_id '
    . 'LEFT JOIN units u ON u.id = p.unit_id '
    . 'WHERE bp.is_active = 1';
$params = [];
$types = '';
if (!$isGlobalView) {
    $groupedSql .= ' AND bp.branch_id = ?';
    $params[] = $branch['id'];
    $types .= 'i';
}
if ($search !== '') {
    $groupedSql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR c.name LIKE ? OR b.name LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern);
    $types .= 'ssss';
}
$groupedSql .= ' GROUP BY p.id, p.sku, p.name, c.name, u.code, b.name, bp.reorder_level '
    . 'HAVING quantity <= bp.reorder_level';

$summaryStatement = $db->prepare(
    'SELECT COUNT(*) AS total_rows, COALESCE(SUM(shortage), 0) AS total_shortage '
    . 'FROM (' . $groupedSql . ') low_items'
);
if ($params !== []) {
    $summaryStatement->bind_param($types, ...$params);
}
$summaryStatement->execute();
$summary = $summaryStatement->get_result()->fetch_assoc();
$summaryStatement->close();
$total = (int) ($summary['total_rows'] ?? 0);

$listStatement = $db->prepare(
    'SELECT * FROM (' . $groupedSql . ') low_items '
    . 'ORDER BY quantity ASC, name ASC, branch_name ASC LIMIT 80 OFFSET ' . $offset
);
if ($params !== []) {
    $listStatement->bind_param($types, ...$params);
}
$listStatement->execute();
$rows = $listStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$listStatement->close();
foreach ($rows as $index => &$row) {
    $row['row_number'] = $offset + $index + 1;
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'total_shortage' => (float) ($summary['total_shortage'] ?? 0),
    'has_more' => $offset + count($rows) < $total,
]);
