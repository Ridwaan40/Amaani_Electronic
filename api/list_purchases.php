<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$supplier = lazyListString('supplier');
$phone = lazyListString('phone');
$type = lazyListString('type', 30);
$method = lazyListString('method', 50);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');
$search = lazyListString('q');

$purchaseTypeExpression = "CASE "
    . "WHEN p.paid_amount > 0 AND p.balance_amount > 0 THEN 'Cash & Credit' "
    . "WHEN p.paid_amount > 0 THEN 'Cash' ELSE 'Credit' END";
$where = ['1 = 1'];
$params = [];
if ($supplier !== '') {
    $where[] = 's.name LIKE ?';
    $params[] = '%' . $supplier . '%';
}
if ($phone !== '') {
    $where[] = 's.phone LIKE ?';
    $params[] = '%' . $phone . '%';
}
if ($type !== '' && $type !== 'All') {
    if (!in_array($type, ['Cash', 'Credit', 'Cash & Credit'], true)) {
        lazyListRespond(['success' => false, 'error' => 'Invalid purchase type filter.'], 400);
    }
    $where[] = $purchaseTypeExpression . ' = ?';
    $params[] = $type;
}
if ($method !== '' && $method !== 'All') {
    if (!in_array($method, ['ZAAD', 'e-Dahab', 'Cash On Hand', 'Bank Transfer'], true)) {
        lazyListRespond(['success' => false, 'error' => 'Invalid payment method filter.'], 400);
    }
    $paymentMethodCodes = [
        'ZAAD' => 'zaad',
        'e-Dahab' => 'edahab',
        'Cash On Hand' => 'cash',
        'Bank Transfer' => 'bank',
    ];
    $where[] = "EXISTS (SELECT 1 FROM supplier_payments payment_filter "
        . 'JOIN payment_methods method_filter ON method_filter.id = payment_filter.payment_method_id '
        . "WHERE payment_filter.purchase_id = p.id AND payment_filter.purpose = 'purchase' "
        . "AND payment_filter.status = 'posted' AND method_filter.code = ?)";
    $params[] = $paymentMethodCodes[$method] ?? $method;
}
if ($startDate !== '') {
    $where[] = 'p.purchase_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'p.purchase_date <= ?';
    $params[] = $endDate;
}

$paymentMethodLabelSql = "CASE method_summary.code "
    . "WHEN 'zaad' THEN 'ZAAD' WHEN 'edahab' THEN 'e-Dahab' "
    . "WHEN 'cash' THEN 'Cash On Hand' WHEN 'bank' THEN 'Bank Transfer' "
    . "WHEN 'trade_in' THEN 'Trade-in Credit' ELSE method_summary.name END";
$paymentSummarySql = 'LEFT JOIN ('
    . 'SELECT payment.purchase_id, GROUP_CONCAT(DISTINCT ' . $paymentMethodLabelSql
    . " ORDER BY method_summary.code SEPARATOR ', ') AS payment_method "
    . 'FROM supplier_payments payment '
    . 'JOIN payment_methods method_summary ON method_summary.id = payment.payment_method_id '
    . "WHERE payment.purpose = 'purchase' AND payment.status = 'posted' "
    . 'GROUP BY payment.purchase_id'
    . ') payment_summary ON payment_summary.purchase_id = p.id';
$returnSummarySql = 'LEFT JOIN ('
    . 'SELECT pr.purchase_id, SUM(pr.total_amount) AS return_value, '
    . 'SUM(COALESCE(return_items.returned_qty, 0)) AS returned_qty '
    . 'FROM purchase_returns pr '
    . 'LEFT JOIN (SELECT return_id, SUM(qty) AS returned_qty '
    . 'FROM purchase_return_items GROUP BY return_id) return_items '
    . 'ON return_items.return_id = pr.id '
    . "WHERE pr.status = 'completed' AND pr.purchase_id IS NOT NULL "
    . 'GROUP BY pr.purchase_id'
    . ') return_summary ON return_summary.purchase_id = p.id';
$fromSql = 'FROM purchases p '
    . 'LEFT JOIN suppliers s ON s.id = p.supplier_id '
    . 'LEFT JOIN users creator ON creator.id = p.created_by ';

if ($search !== '') {
    $term = '%' . $search . '%';
    $where[] = "(COALESCE(p.purchase_no, CONCAT('#', p.id)) LIKE ? "
        . "OR COALESCE(s.name, 'INVENTORY STORE') LIKE ? OR COALESCE(s.phone, 'N/A') LIKE ? "
        . 'OR ' . $purchaseTypeExpression . ' LIKE ? '
        . 'OR CAST(p.subtotal AS CHAR) LIKE ? OR CAST(p.discount_amount AS CHAR) LIKE ? '
        . 'OR CAST(p.net_total AS CHAR) LIKE ? OR CAST(p.additional_cost AS CHAR) LIKE ? '
        . 'OR CAST(p.paid_amount AS CHAR) LIKE ? OR CAST(p.balance_amount AS CHAR) LIKE ? '
        . 'OR COALESCE(return_summary.returned_qty, 0) LIKE ? '
        . 'OR COALESCE(return_summary.return_value, 0) LIKE ? '
        . "OR COALESCE(payment_summary.payment_method, '—') LIKE ? "
        . 'OR p.purchase_date LIKE ? OR creator.full_name LIKE ?)';
    array_push(
        $params,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term,
        $term
    );
}

$whereSql = implode(' AND ', $where);
$joinsSql = $paymentSummarySql . ' ' . $returnSummarySql;
$countStatement = $lazyListPdo->prepare(
    "SELECT COUNT(*) {$fromSql} {$joinsSql} WHERE {$whereSql}"
);
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sql = 'SELECT p.id, COALESCE(p.purchase_no, CONCAT(\'#\', p.id)) AS purchase_no, '
    . "COALESCE(s.name, 'INVENTORY STORE') AS supplier_name, "
    . "COALESCE(s.phone, 'N/A') AS phone, {$purchaseTypeExpression} AS type, "
    . 'p.purchase_date, p.subtotal, p.discount_amount AS discount, p.net_total AS net_price, '
    . 'p.additional_cost AS additionals, p.paid_amount, p.balance_amount AS balance, '
    . 'COALESCE(return_summary.returned_qty, 0) AS returned_qty, '
    . 'COALESCE(return_summary.return_value, 0) AS return_value, '
    . "COALESCE(payment_summary.payment_method, '—') AS payment_method, "
    . "COALESCE(creator.full_name, 'N/A') AS created_user "
    . "{$fromSql} {$joinsSql} WHERE {$whereSql} ORDER BY p.id DESC LIMIT 80 OFFSET {$offset}";
$statement = $lazyListPdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

$purchaseIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
$itemsByPurchase = [];
if ($purchaseIds !== []) {
    $placeholders = implode(',', array_fill(0, count($purchaseIds), '?'));
    $itemsStatement = $lazyListPdo->prepare(
        'SELECT pi.purchase_id, p.name AS product_name, pi.qty, pi.unit_cost, pi.line_total '
        . 'FROM purchase_items pi LEFT JOIN products p ON p.id = pi.product_id '
        . "WHERE pi.purchase_id IN ({$placeholders}) ORDER BY pi.id ASC"
    );
    $itemsStatement->execute($purchaseIds);
    foreach ($itemsStatement->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $itemsByPurchase[(int) $item['purchase_id']][] = [
            'name' => ($item['product_name'] ?? '') ?: 'N/A',
            'qty' => (float) $item['qty'],
            'cost' => (float) ($item['unit_cost'] ?? 0),
            'total' => (float) ($item['line_total'] ?? 0),
        ];
    }
}

foreach ($rows as &$row) {
    $row['items'] = $itemsByPurchase[(int) $row['id']] ?? [];
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
