<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$customer = lazyListString('customer');
$phone = lazyListString('phone');
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');
$user = lazyListString('user');
$search = lazyListString('search');
$department = lazyListString('branch', 100);
if ($department === '') {
    $department = (string) ($lazyListUser['branch'] ?? 'Boorama Branch');
}

$paymentWhere = [
    "cp.purpose = 'debt_collection'",
    "cp.direction = 'in'",
    "cp.status = 'posted'",
];
$paymentParams = [];
if ($customer !== '' && $customer !== 'All Customers') {
    $paymentWhere[] = 'c.name = ?';
    $paymentParams[] = $customer;
}
if ($phone !== '') {
    $paymentWhere[] = 'c.phone LIKE ?';
    $paymentParams[] = '%' . $phone . '%';
}
if ($startDate !== '') {
    $paymentWhere[] = 'cp.payment_date >= ?';
    $paymentParams[] = $startDate;
}
if ($endDate !== '') {
    $paymentWhere[] = 'cp.payment_date <= ?';
    $paymentParams[] = $endDate;
}
if ($user !== '' && $user !== 'All Users') {
    $paymentWhere[] = 'u.full_name = ?';
    $paymentParams[] = $user;
}
if ($search !== '') {
    $paymentWhere[] = '(c.name LIKE ? OR c.phone LIKE ? OR cp.payment_no LIKE ? OR pm.name LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($paymentParams, $pattern, $pattern, $pattern, $pattern);
}
$paymentWhereSql = implode(' AND ', $paymentWhere);
$paymentFromSql = 'FROM customer_payments cp '
    . 'JOIN customers c ON c.id = cp.customer_id '
    . 'LEFT JOIN users u ON u.id = cp.created_by '
    . 'JOIN payment_methods pm ON pm.id = cp.payment_method_id';

$paymentCount = $lazyListPdo->prepare("SELECT COUNT(*) {$paymentFromSql} WHERE {$paymentWhereSql}");
$paymentCount->execute($paymentParams);
$paymentTotal = (int) $paymentCount->fetchColumn();

$debtorWhere = ['c.current_balance > 0', 'c.deleted_at IS NULL'];
$debtorParams = [];
if ($customer !== '' && $customer !== 'All Customers') {
    $debtorWhere[] = 'c.name = ?';
    $debtorParams[] = $customer;
}
if ($phone !== '') {
    $debtorWhere[] = 'c.phone LIKE ?';
    $debtorParams[] = '%' . $phone . '%';
}
if ($search !== '') {
    $debtorWhere[] = '(c.name LIKE ? OR c.phone LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($debtorParams, $pattern, $pattern);
}
$debtorWhereSql = implode(' AND ', $debtorWhere);
$debtorCount = $lazyListPdo->prepare("SELECT COUNT(*) FROM customers c WHERE {$debtorWhereSql}");
$debtorCount->execute($debtorParams);
$debtorTotal = (int) $debtorCount->fetchColumn();
$total = $debtorTotal + $paymentTotal;

$rows = [];
if ($offset < $debtorTotal) {
    $debtorLimit = min(80, $debtorTotal - $offset);
    $debtorQuery = $lazyListPdo->prepare(
        'SELECT c.id, c.id AS row_id, \'due\' AS row_type, c.name AS customer_name, '
        . "c.phone AS customer_phone, c.current_balance AS previous_balance, 0 AS discount, "
        . "0 AS amount, c.current_balance AS remaining_balance, 'Unpaid / Dayn' AS payment_method, "
        . '? AS department, \'Pending\' AS created_user, NULL AS paid_at '
        . "FROM customers c WHERE {$debtorWhereSql} ORDER BY c.current_balance DESC, c.id ASC "
        . "LIMIT {$debtorLimit} OFFSET {$offset}"
    );
    $debtorQuery->execute(array_merge([$department], $debtorParams));
    $rows = $debtorQuery->fetchAll(PDO::FETCH_ASSOC);
}

$paymentOffset = max(0, $offset - $debtorTotal);
$paymentLimit = 80 - count($rows);
if ($paymentLimit > 0 && $paymentOffset < $paymentTotal) {
    $paymentQuery = $lazyListPdo->prepare(
        'SELECT cp.id, cp.customer_id, cp.id AS row_id, \'payment\' AS row_type, cp.payment_no AS invoice_number, '
        . 'c.name AS customer_name, c.phone AS customer_phone, c.current_balance AS customer_current_balance, cp.created_at AS paid_at, '
        . 'u.full_name AS created_user, cp.previous_balance, cp.discount_amount AS discount, cp.amount, '
        . 'cp.balance_after AS remaining_balance, pm.name AS payment_method, b.name AS department '
        . $paymentFromSql . ' JOIN branches b ON b.id = cp.branch_id '
        . "WHERE {$paymentWhereSql} ORDER BY cp.id DESC LIMIT {$paymentLimit} OFFSET {$paymentOffset}"
    );
    $paymentQuery->execute($paymentParams);
    $rows = array_merge($rows, $paymentQuery->fetchAll(PDO::FETCH_ASSOC));
}

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
