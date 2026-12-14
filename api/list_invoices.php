<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$branch = lazyListRequireBranch(erp_db(), $lazyListUser, 'sales.view');
$offset = lazyListOffset();
$filterCustomer = lazyListString('customer');
$filterPhone = lazyListString('phone');
$filterProduct = lazyListString('product');
$filterMethod = lazyListString('method', 50);
$filterCashier = lazyListString('cashier', 100);
$filterStartDate = lazyListDate('start_date');
$filterEndDate = lazyListDate('end_date');
$quickSearch = lazyListString('q');

$where = ["s.status <> 'cancelled'"];
$params = [];
if ($branch['name'] !== 'All Branches') {
    $where[] = '(b.name = ? OR b.name LIKE ?)';
    $params[] = $branch['name'];
    $params[] = '%' . $branch['name'] . '%';
}
if ($filterProduct !== '') {
    $where[] = "COALESCE(NULLIF(si.description, ''), p.name, '') LIKE ?";
    $params[] = '%' . $filterProduct . '%';
}
if ($filterCustomer !== '') {
    $where[] = 'c.name LIKE ?';
    $params[] = '%' . $filterCustomer . '%';
}
if ($filterPhone !== '') {
    $where[] = 'c.phone LIKE ?';
    $params[] = '%' . $filterPhone . '%';
}
if ($filterMethod !== '') {
    if ($filterMethod === 'Credit') {
        $where[] = 's.paid_amount <= 0';
    } else {
        $paymentMethodCodes = [
            'Cash' => 'cash',
            'Cash On Hand' => 'cash',
            'ZAAD' => 'zaad',
            'eDahab' => 'edahab',
            'Cheque' => 'cheque',
        ];
        $where[] = "EXISTS (SELECT 1 FROM customer_payments cp "
            . 'JOIN payment_methods pm ON pm.id = cp.payment_method_id '
            . "WHERE cp.sale_id = s.id AND cp.direction = 'in' "
            . "AND cp.purpose = 'sale' AND cp.status = 'posted' AND pm.code = ?)";
        $params[] = $paymentMethodCodes[$filterMethod] ?? $filterMethod;
    }
}
if ($filterCashier !== '') {
    $where[] = 'u.full_name = ?';
    $params[] = $filterCashier;
}
if ($filterStartDate !== '') {
    $where[] = 's.sale_datetime >= ?';
    $params[] = $filterStartDate . ' 00:00:00';
}
if ($filterEndDate !== '') {
    $where[] = 's.sale_datetime <= ?';
    $params[] = $filterEndDate . ' 23:59:59';
}
if ($quickSearch !== '') {
    $term = '%' . $quickSearch . '%';
    $where[] = '(s.sale_no LIKE ? OR c.name LIKE ? OR c.phone LIKE ? '
        . "OR COALESCE(NULLIF(si.description, ''), p.name, '') LIKE ? OR u.full_name LIKE ?)";
    array_push($params, $term, $term, $term, $term, $term);
}

$whereClause = implode(' AND ', $where);
$fromClause = 'FROM sale_items si JOIN sales s ON s.id = si.sale_id '
    . 'LEFT JOIN customers c ON c.id = s.customer_id '
    . 'LEFT JOIN products p ON p.id = si.product_id '
    . 'LEFT JOIN branches b ON b.id = s.branch_id '
    . 'LEFT JOIN users u ON u.id = s.created_by ';
$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromClause} WHERE {$whereClause}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sql = "SELECT si.id, s.sale_no AS transaction_id, "
    . "COALESCE(NULLIF(si.description, ''), p.name, 'Service') AS product_name, "
    . "CASE WHEN si.item_kind = 'service' THEN 'Service' ELSE COALESCE(p.unit, 'Pcs') END AS unit, "
    . 'si.qty, si.returned_qty, si.unit_price AS sold_price, si.line_total AS total_price, '
    . 'si.item_kind AS sale_type, u.full_name AS created_by, b.name AS branch, '
    . 'c.name AS customer_name, c.phone AS customer_phone, s.subtotal, '
    . 's.discount_amount AS discount, s.net_total AS total_sale, s.paid_amount, '
    . 's.balance_amount AS balance, '
    . "COALESCE((SELECT GROUP_CONCAT(DISTINCT pm.name ORDER BY pm.sort_order SEPARATOR ', ') "
    . 'FROM customer_payments cp JOIN payment_methods pm ON pm.id = cp.payment_method_id '
    . "WHERE cp.sale_id = s.id AND cp.direction = 'in' "
    . "AND cp.purpose = 'sale' AND cp.status = 'posted'), "
    . "CASE WHEN s.paid_amount <= 0 THEN 'Credit' ELSE 'Unspecified' END) AS payment_method, "
    . 's.notes AS sale_notes, s.sale_date, '
    . '(SELECT MAX(sr.return_date) FROM sales_returns sr WHERE sr.sale_id = s.id) AS return_date, '
    . 's.return_status, s.status AS sale_status, s.sale_datetime AS created_at '
    . "{$fromClause} WHERE {$whereClause} ORDER BY si.id DESC LIMIT 80 OFFSET {$offset}";
$statement = $lazyListPdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
