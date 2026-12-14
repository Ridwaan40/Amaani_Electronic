<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$db = erp_db();
$branch = lazyListRequireBranch($db, $lazyListUser, 'exchanges.view');
$offset = lazyListOffset();
$allBranches = $branch['name'] === 'All Branches';

$where = "e.status IN ('completed', 'cancelled')";
$params = [];
if (!$allBranches) {
    $where .= ' AND e.branch_id = ?';
    $params[] = $branch['id'];
}
$countStatement = $lazyListPdo->prepare(
    "SELECT COUNT(*) FROM exchanges e WHERE {$where}"
);
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sql = "SELECT e.id, e.exchange_no AS exchange_number, e.exchange_date, c.name AS customer_name, "
    . 'b.name AS branch_name, '
    . "CONCAT(old_product.name, CASE WHEN di.condition_notes IS NULL OR di.condition_notes = '' "
    . "THEN '' ELSE CONCAT(' (', di.condition_notes, ')') END) AS returned_item, "
    . "COALESCE((SELECT COALESCE(si.description, new_product.name) FROM sale_items si "
    . 'LEFT JOIN products new_product ON new_product.id = si.product_id '
    . 'WHERE si.sale_id = e.sale_id ORDER BY si.line_no LIMIT 1), \'\') AS new_item, '
    . 'e.difference_amount AS price_diff, e.notes, e.status, e.branch_id, '
    . '(SELECT cp.financial_account_id FROM customer_payments cp '
    . "WHERE cp.exchange_id = e.id AND cp.direction = 'out' AND cp.purpose = 'refund' "
    . 'ORDER BY cp.id LIMIT 1) AS refund_account_id '
    . 'FROM exchanges e JOIN branches b ON b.id = e.branch_id '
    . 'JOIN customers c ON c.id = e.customer_id '
    . 'JOIN device_intakes di ON di.id = e.intake_id '
    . 'JOIN products old_product ON old_product.id = di.product_id '
    . "WHERE {$where} ORDER BY e.id DESC LIMIT 80 OFFSET {$offset}";
$statement = $lazyListPdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as &$row) {
    $row['can_cancel'] = $row['status'] === 'completed'
        && ErpAuth::hasPermission(
            $db,
            (int) $lazyListUser['id'],
            (int) $row['branch_id'],
            'exchanges.cancel'
        );
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
    'csrf_token' => ErpSecurity::csrfToken(),
]);
