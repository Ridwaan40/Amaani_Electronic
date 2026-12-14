<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$customerId = lazyListString('customer_id', 20);
$search = lazyListString('q');
$department = lazyListString('dept', 100);
$invoiceStatus = lazyListString('inv_status', 30);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');
if ($customerId !== '' && !ctype_digit($customerId)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid customer selection.'], 400);
}
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
if ((int) $customerId <= 0 && $search === '') {
    lazyListRespond(['success' => true, 'rows' => [], 'total' => 0, 'has_more' => false]);
}

$isErp = defined('DB_NAME') && DB_NAME === 'erp';
$where = [];
$params = [];
if ($isErp) {
    $where[] = "s.status != 'cancelled'";
    if ((int) $customerId > 0) {
        $where[] = 's.customer_id = ?';
        $params[] = (int) $customerId;
    } else {
        $where[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR s.sale_no LIKE ?)";
        $pattern = '%' . $search . '%';
        array_push($params, $pattern, $pattern, $pattern);
    }
    if ($department !== '' && $department !== 'All Departments') {
        $where[] = 'b.name = ?';
        $params[] = $department;
    }
    if ($invoiceStatus === 'Paid') {
        $where[] = 's.balance_amount <= 0.001';
    } elseif ($invoiceStatus === 'Partial') {
        $where[] = 's.paid_amount > 0 AND s.balance_amount > 0.001';
    } elseif ($invoiceStatus === 'Unpaid / Due') {
        $where[] = 's.balance_amount > 0.001';
    }
    if ($startDate !== '') {
        $where[] = 's.sale_date >= ?';
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = 's.sale_date <= ?';
        $params[] = $endDate;
    }
    $whereSql = implode(' AND ', $where);
    $fromSql = 'FROM sales s LEFT JOIN customers c ON c.id = s.customer_id '
        . 'LEFT JOIN branches b ON b.id = s.branch_id';
    $countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
    $countStatement->execute($params);
    $total = (int) $countStatement->fetchColumn();

    $rowsStatement = $lazyListPdo->prepare(
        'SELECT s.id, s.sale_no AS invoice_number, s.sale_date, '
        . "COALESCE(s.sale_datetime, CONCAT(s.sale_date, ' 00:00:00')) AS sale_datetime, "
        . "COALESCE(b.name, 'Boorama Branch') AS branch_name, "
        . "COALESCE(c.name, 'Walk-In Customer') AS customer_name, COALESCE(c.phone, '') AS customer_phone, "
        . "COALESCE(u.full_name, u.username, 'Admin') AS seller_name, s.subtotal, "
        . 's.discount_amount AS discount, s.net_total, s.paid_amount, s.balance_amount, s.payment_status, '
        . "COALESCE((SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ') "
        . 'FROM customer_payments cp JOIN payment_methods pm ON pm.id = cp.payment_method_id '
        . "WHERE cp.sale_id = s.id AND cp.status = 'posted'), "
        . "CASE WHEN s.balance_amount > 0 THEN 'Credit' ELSE 'Cash On Hand' END) AS payment_method "
        . "{$fromSql} LEFT JOIN users u ON u.id = s.created_by "
        . "WHERE {$whereSql} ORDER BY s.sale_date DESC, s.id DESC LIMIT 80 OFFSET {$offset}"
    );
    $rowsStatement->execute($params);
    $rows = $rowsStatement->fetchAll(PDO::FETCH_ASSOC);
} else {
    $customerName = '';
    if ((int) $customerId > 0) {
        $customerStatement = $lazyListPdo->prepare('SELECT name FROM customers WHERE id = ?');
        $customerStatement->execute([(int) $customerId]);
        $customerName = (string) ($customerStatement->fetchColumn() ?: '');
    }
    if ($customerName !== '') {
        $where[] = 's.customer_name = ?';
        $params[] = $customerName;
    } else {
        $pattern = '%' . $search . '%';
        $where[] = '(s.customer_name LIKE ? OR s.phone LIKE ? OR s.invoice_number LIKE ?)';
        array_push($params, $pattern, $pattern, $pattern);
    }
    if ($startDate !== '') {
        $where[] = 's.sale_date >= ?';
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = 's.sale_date <= ?';
        $params[] = $endDate;
    }
    $whereSql = implode(' AND ', $where);
    $countStatement = $lazyListPdo->prepare("SELECT COUNT(*) FROM sales s WHERE {$whereSql}");
    $countStatement->execute($params);
    $total = (int) $countStatement->fetchColumn();
    $rowsStatement = $lazyListPdo->prepare(
        "SELECT s.id, s.invoice_number, s.sale_date, "
        . "COALESCE(s.created_at, CONCAT(s.sale_date, ' 00:00:00')) AS sale_datetime, "
        . "s.branch AS branch_name, s.customer_name, s.phone AS customer_phone, "
        . "'Admin' AS seller_name, s.subtotal, s.discount, s.total_sale AS net_total, "
        . "s.paid_amount, GREATEST(0, s.total_sale - s.paid_amount) AS balance_amount, "
        . 's.status AS payment_status, s.payment_method FROM sales s '
        . "WHERE {$whereSql} ORDER BY s.sale_date DESC, s.id DESC LIMIT 80 OFFSET {$offset}"
    );
    $rowsStatement->execute($params);
    $rows = $rowsStatement->fetchAll(PDO::FETCH_ASSOC);
}

if ($rows) {
    $saleIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($saleIds), '?'));
    if ($isErp) {
        $itemsStatement = $lazyListPdo->prepare(
            'SELECT si.sale_id, COALESCE(p.name, si.description) AS product_name, '
            . "COALESCE(u.code, 'Pcs') AS unit, si.qty, si.unit_price, si.line_total, si.returned_qty "
            . 'FROM sale_items si LEFT JOIN products p ON p.id = si.product_id '
            . "LEFT JOIN units u ON u.id = p.unit_id WHERE si.sale_id IN ({$placeholders}) ORDER BY si.id ASC"
        );
    } else {
        $itemsStatement = $lazyListPdo->prepare(
            'SELECT sale_id, product_name, unit, qty, unit_price, total_price AS line_total, '
            . "0 AS returned_qty FROM sale_items WHERE sale_id IN ({$placeholders}) ORDER BY id ASC"
        );
    }
    $itemsStatement->execute($saleIds);
    $itemsBySale = [];
    foreach ($itemsStatement->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $itemsBySale[(int) $item['sale_id']][] = $item;
    }
    foreach ($rows as &$row) {
        $row['items'] = $itemsBySale[(int) $row['id']] ?? [];
    }
    unset($row);
}

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
