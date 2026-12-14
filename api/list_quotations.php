<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$db = erp_db();
$user = $lazyListUser;
$requestedBranch = lazyListString('branch', 100);
if ($requestedBranch === '') {
    $requestedBranch = (string) ($user['branch'] ?? '');
}
$showAllBranches = !empty($user['is_super_admin']) && $requestedBranch === 'All Branches';
if ($showAllBranches) {
    $branchId = (int) $user['branch_id'];
} else {
    $branchStatement = $lazyListPdo->prepare(
        "SELECT id, name FROM branches WHERE name = ? AND status = 'active' LIMIT 1"
    );
    $branchStatement->execute([$requestedBranch]);
    $selectedBranch = $branchStatement->fetch(PDO::FETCH_ASSOC);
    if (
        !$selectedBranch
        || !ErpAuth::canAccessBranch($db, (int) $user['id'], (int) $selectedBranch['id'])
        || !ErpAuth::hasPermission($db, (int) $user['id'], (int) $selectedBranch['id'], 'quotations.view')
    ) {
        lazyListRespond(['success' => false, 'error' => 'You cannot view quotations for this branch.'], 403);
    }
    $branchId = (int) $selectedBranch['id'];
}

$offset = lazyListOffset();
$search = lazyListString('q');
$sortColumn = lazyListString('sort', 30);
$sortDirection = strtolower(lazyListString('direction', 4)) === 'desc' ? 'DESC' : 'ASC';
$sortExpressions = [
    '0' => 'q.quotation_no',
    '1' => "COALESCE(NULLIF(q.contact_name, ''), c.name)",
    '2' => 'b.name',
    '3' => 'q.quotation_date',
    '4' => 'q.valid_until',
    '5' => 'items_summary',
    '6' => 'q.net_total',
    '7' => 'status',
];
$orderBy = $sortExpressions[$sortColumn] ?? 'q.id';
if ($sortColumn === '') {
    $orderBy = 'q.id';
    $sortDirection = 'DESC';
}

$where = [];
$params = [];
if (!$showAllBranches) {
    $where[] = 'q.branch_id = ?';
    $params[] = $branchId;
}
if ($search !== '') {
    $term = '%' . $search . '%';
    $where[] = "(q.quotation_no LIKE ? OR COALESCE(NULLIF(q.contact_name, ''), c.name) LIKE ? "
        . "OR b.name LIKE ? OR q.quotation_date LIKE ? OR q.valid_until LIKE ? OR q.terms LIKE ? "
        . "OR q.status LIKE ? OR CAST(q.net_total AS CHAR) LIKE ? "
        . "OR (CASE WHEN q.status = 'converted' THEN 'Converted' "
        . "WHEN q.status IN ('draft', 'sent', 'accepted') AND q.valid_until < CURRENT_DATE() THEN 'Expired' "
        . "WHEN q.status IN ('draft', 'sent', 'accepted') THEN 'Pending' "
        . "ELSE CONCAT(UPPER(LEFT(q.status, 1)), SUBSTRING(q.status, 2)) END) LIKE ? "
        . "OR EXISTS (SELECT 1 FROM quotation_items sqi "
        . 'JOIN products sp ON sp.id = sqi.product_id '
        . "WHERE sqi.quotation_id = q.id AND CONCAT(sqi.qty, ' x ', sp.name) LIKE ?))";
    array_push($params, $term, $term, $term, $term, $term, $term, $term, $term, $term, $term);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$fromSql = 'FROM quotations q JOIN customers c ON c.id = q.customer_id '
    . 'JOIN branches b ON b.id = q.branch_id ';
$countStatement = $lazyListPdo->prepare("SELECT COUNT(*) {$fromSql} {$whereSql}");
$countStatement->execute($params);
$total = (int) $countStatement->fetchColumn();

$sql = "SELECT q.id, q.branch_id, q.quotation_no AS quotation_number, q.status AS workflow_status, "
    . '(SELECT COUNT(*) FROM quotation_items qi WHERE qi.quotation_id = q.id) AS item_count, '
    . "COALESCE(NULLIF(q.contact_name, ''), c.name) AS customer_name, b.name AS branch, "
    . 'q.quotation_date AS quote_date, q.valid_until, '
    . "COALESCE((SELECT GROUP_CONCAT(CONCAT(qi.qty, ' x ', p.name) ORDER BY qi.line_no SEPARATOR ', ') "
    . 'FROM quotation_items qi JOIN products p ON p.id = qi.product_id '
    . "WHERE qi.quotation_id = q.id), NULLIF(q.terms, ''), '') AS items_summary, "
    . 'q.net_total AS total_amount, '
    . "CASE WHEN q.status = 'converted' THEN 'Converted' "
    . "WHEN q.status IN ('draft', 'sent', 'accepted') AND q.valid_until < CURRENT_DATE() THEN 'Expired' "
    . "WHEN q.status IN ('draft', 'sent', 'accepted') THEN 'Pending' "
    . 'ELSE CONCAT(UPPER(LEFT(q.status, 1)), SUBSTRING(q.status, 2)) END AS status '
    . "{$fromSql} {$whereSql} ORDER BY {$orderBy} {$sortDirection}, q.id DESC LIMIT 80 OFFSET {$offset}";
$statement = $lazyListPdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as &$row) {
    $rowBranchId = (int) $row['branch_id'];
    $canView = ErpAuth::canAccessBranch($db, (int) $user['id'], $rowBranchId)
        && ErpAuth::hasPermission($db, (int) $user['id'], $rowBranchId, 'quotations.view');
    $row['can_edit'] = $canView
        && $row['workflow_status'] === 'draft'
        && ErpAuth::hasPermission($db, (int) $user['id'], $rowBranchId, 'quotations.edit');
    $row['can_convert'] = $canView
        && ErpAuth::hasPermission($db, (int) $user['id'], $rowBranchId, 'quotations.convert')
        && ErpAuth::hasPermission($db, (int) $user['id'], $rowBranchId, 'sales.create');
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
    'csrf_token' => ErpSecurity::csrfToken(),
]);
