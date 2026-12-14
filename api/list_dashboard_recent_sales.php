<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$branch = lazyListRequireBranch(erp_db(), $lazyListUser, 'dashboard.view');
$where = [];
$params = [];
if ($branch['id'] > 0) {
    $where[] = 's.branch_id = ?';
    $params[] = $branch['id'];
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$fromSql = 'FROM sales s JOIN customers c ON c.id = s.customer_id '
    . 'JOIN branches b ON b.id = s.branch_id';

$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql}{$whereSql}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$rowsStatement = $lazyListPdo->prepare(
    "SELECT s.id, s.sale_no AS invoice_number, c.name AS customer_name, c.phone, "
    . "b.name AS branch, s.sale_date, NULL AS return_date, s.net_total AS total_sale, "
    . "s.paid_amount, s.balance_amount AS balance, "
    . "COALESCE((SELECT pm.name FROM customer_payments cp "
    . "JOIN payment_methods pm ON pm.id = cp.payment_method_id "
    . "WHERE cp.sale_id = s.id AND cp.status = 'posted' ORDER BY cp.id DESC LIMIT 1), '—') AS payment_method, "
    . "(SELECT GROUP_CONCAT(COALESCE(si.description, p.name) ORDER BY si.line_no SEPARATOR ', ') "
    . "FROM sale_items si LEFT JOIN products p ON p.id = si.product_id WHERE si.sale_id = s.id) AS items_summary "
    . "{$fromSql}{$whereSql} ORDER BY s.id DESC LIMIT 80 OFFSET {$offset}"
);
$rowsStatement->execute($params);
$rows = $rowsStatement->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
