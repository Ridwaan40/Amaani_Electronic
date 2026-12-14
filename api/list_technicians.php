<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$total = (int) $lazyListPdo->query('SELECT COUNT(*) FROM technicians')->fetchColumn();
$rowsQuery = $lazyListPdo->prepare(
    'SELECT t.*, t.full_name AS name, t.current_balance AS balance, '
    . '(SELECT COUNT(*) FROM repair_jobs j WHERE j.technician_id = t.id) AS assigned_jobs '
    . "FROM technicians t ORDER BY t.id ASC LIMIT 80 OFFSET {$offset}"
);
$rowsQuery->execute();
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
