<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$total = (int) $lazyListPdo->query('SELECT COUNT(*) FROM repair_services')->fetchColumn();
$rowsQuery = $lazyListPdo->prepare(
    'SELECT s.*, s.default_labor_price AS labor_cost, '
    . '(SELECT COUNT(*) FROM repair_jobs j WHERE j.repair_service_id = s.id) AS total_repairs '
    . "FROM repair_services s ORDER BY s.id ASC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute();
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
