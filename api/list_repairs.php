<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$status = lazyListString('status', 30);
$technician = lazyListString('technician', 20);
$startDate = lazyListDate('start_date');
$endDate = lazyListDate('end_date');
$search = lazyListString('search');

$statusMap = [
    'Received' => 'received',
    'In Progress' => 'in_progress',
    'Ready' => 'ready_for_pickup',
    'Delivered' => 'delivered',
    'Cancelled' => 'cancelled',
];
if (!in_array($status, ['', 'All Statuses'], true) && !isset($statusMap[$status])) {
    lazyListRespond(['success' => false, 'error' => 'Invalid repair status filter.'], 400);
}
if ($technician !== '' && (!ctype_digit($technician) || (int) $technician < 0)) {
    lazyListRespond(['success' => false, 'error' => 'Invalid technician filter.'], 400);
}

$where = ['1 = 1'];
$params = [];
if (isset($statusMap[$status])) {
    $where[] = 'j.status = ?';
    $params[] = $statusMap[$status];
}
if ((int) $technician > 0) {
    $where[] = 'j.technician_id = ?';
    $params[] = (int) $technician;
}
if ($startDate !== '') {
    $where[] = 'j.intake_date >= ?';
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = 'j.intake_date <= ?';
    $params[] = $endDate;
}
if ($search !== '') {
    $where[] = '(j.job_no LIKE ? OR c.name LIKE ? OR c.phone LIKE ? OR j.device_name LIKE ? OR j.reported_problem LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern, $pattern);
}
$whereSql = implode(' AND ', $where);
$fromSql = 'FROM repair_jobs j LEFT JOIN customers c ON c.id = j.customer_id';

$countQuery = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();

$rowsQuery = $lazyListPdo->prepare(
    'SELECT j.*, j.job_no AS job_number, c.name AS customer_name, c.phone AS customer_phone, '
    . 'c.current_balance AS customer_balance, '
    . 'j.device_name AS device_model, t.full_name AS technician_name, '
    . 'j.service_description AS service_name, '
    . 'GREATEST(0, j.service_price - j.discount_amount + COALESCE(parts.parts_amount, 0)) AS total_amount, '
    . 'COALESCE(payments.paid_amount, 0) AS paid_amount, COALESCE(parts.parts_count, 0) AS parts_count '
    . $fromSql . ' LEFT JOIN technicians t ON t.id = j.technician_id '
    . 'LEFT JOIN ('
    . "SELECT repair_job_id, SUM(line_total) AS parts_amount, COUNT(*) AS parts_count "
    . "FROM repair_job_parts WHERE status = 'attached' AND charge_mode = 'billed' GROUP BY repair_job_id"
    . ') parts ON parts.repair_job_id = j.id '
    . 'LEFT JOIN ('
    . "SELECT repair_job_id, SUM(CASE WHEN direction = 'in' THEN amount + discount_amount "
    . "WHEN direction = 'out' THEN -amount ELSE 0 END) AS paid_amount "
    . "FROM customer_payments WHERE repair_job_id IS NOT NULL AND status = 'posted' GROUP BY repair_job_id"
    . ') payments ON payments.repair_job_id = j.id '
    . "WHERE {$whereSql} ORDER BY j.id DESC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute($params);
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
