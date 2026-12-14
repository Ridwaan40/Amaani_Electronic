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

$writeOffSql = 'SELECT sa.id AS adjustment_id, sai.id AS adjustment_item_id, '
    . 'sa.adjustment_no, sa.adjustment_date, sa.reason AS adjustment_reason, '
    . 'sai.reason AS item_reason, p.name AS product_name, p.sku, u.code AS unit_code, '
    . 'b.name AS branch_name, w.name AS warehouse_name, sm.qty_change, sm.unit_cost, '
    . 'ABS(sm.qty_change) * sm.unit_cost AS writeoff_value, creator.full_name AS created_by_name '
    . 'FROM stock_adjustments sa '
    . 'JOIN stock_adjustment_items sai ON sai.adjustment_id = sa.id '
    . "JOIN stock_movements sm ON sm.ref_type = 'stock_adjustment' AND sm.ref_id = sa.id "
    . "AND sm.ref_line_id = sai.id AND sm.movement_type = 'write_off' "
    . 'JOIN products p ON p.id = sai.product_id '
    . 'JOIN branches b ON b.id = sa.branch_id '
    . 'JOIN warehouses w ON w.id = sa.warehouse_id '
    . 'LEFT JOIN units u ON u.id = p.unit_id '
    . 'LEFT JOIN users creator ON creator.id = sa.created_by '
    . "WHERE sa.status = 'posted' AND sa.adjustment_type IN ('damaged', 'lost', 'other')";
$params = [];
$types = '';
if (!$isGlobalView) {
    $writeOffSql .= ' AND sa.branch_id = ?';
    $params[] = $branch['id'];
    $types .= 'i';
}
if ($search !== '') {
    $writeOffSql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR b.name LIKE ? OR sa.adjustment_no LIKE ? '
        . 'OR sa.reason LIKE ? OR sai.reason LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern);
    $types .= 'ssssss';
}

$summaryStatement = $db->prepare(
    'SELECT COUNT(*) AS total_rows, COALESCE(SUM(ABS(qty_change)), 0) AS total_units, '
    . 'COALESCE(SUM(writeoff_value), 0) AS total_value FROM (' . $writeOffSql . ') writeoff_items'
);
if ($params !== []) {
    $summaryStatement->bind_param($types, ...$params);
}
$summaryStatement->execute();
$summary = $summaryStatement->get_result()->fetch_assoc();
$summaryStatement->close();
$total = (int) ($summary['total_rows'] ?? 0);

$listStatement = $db->prepare(
    $writeOffSql . ' ORDER BY sa.adjustment_date DESC, sa.id DESC, sai.id DESC LIMIT 80 OFFSET ' . $offset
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
    'total_units' => (float) ($summary['total_units'] ?? 0),
    'total_value' => (float) ($summary['total_value'] ?? 0),
    'has_more' => $offset + count($rows) < $total,
]);
