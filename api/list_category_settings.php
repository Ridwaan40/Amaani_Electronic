<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$tab = lazyListString('tab', 20);
$search = lazyListString('search', 200);
$offset = lazyListOffset();

$lists = [
    'category' => ['table' => 'categories', 'search_columns' => ['name']],
    'subcategory' => ['table' => 'sub_categories', 'search_columns' => ['name', 'category_name']],
    'measurement' => ['table' => 'measurements', 'search_columns' => ['name', 'symbol']],
];
if (!isset($lists[$tab])) {
    lazyListRespond(['success' => false, 'error' => 'Invalid category list.'], 400);
}

$list = $lists[$tab];
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(' . implode(' OR ', array_map(
        static fn(string $column): string => "{$column} LIKE ?",
        $list['search_columns']
    )) . ')';
    $pattern = '%' . $search . '%';
    $params = array_fill(0, count($list['search_columns']), $pattern);
}
$whereSql = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

$countQuery = $lazyListPdo->prepare('SELECT COUNT(*) FROM ' . $list['table'] . $whereSql);
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();

$rowsQuery = $lazyListPdo->prepare(
    'SELECT * FROM ' . $list['table'] . $whereSql . ' ORDER BY id ASC LIMIT 80 OFFSET ' . $offset
);
$rowsQuery->execute($params);
$rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $index => &$row) {
    $row['row_number'] = $offset + $index + 1;
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
