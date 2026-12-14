<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$search = lazyListString('q', 200);
$type = lazyListString('type', 20);
if ($type !== '' && $type !== 'used') {
    lazyListRespond(['success' => false, 'error' => 'Invalid inventory type filter.'], 400);
}

$user = $lazyListUser;
$isSuperAdmin = !empty($user['is_super_admin']);
$branchId = (int) ($user['branch_id'] ?? 0);
$requestedBranch = lazyListString('branch', 100);
$allBranchesSelected = $isSuperAdmin && $requestedBranch === 'All Branches';
if ($isSuperAdmin && !$allBranchesSelected) {
    $branchQuery = $lazyListPdo->prepare("SELECT id FROM branches WHERE name = ? AND status = 'active' LIMIT 1");
    $branchQuery->execute([$requestedBranch]);
    $branchId = (int) $branchQuery->fetchColumn();
}

$branchScopeSql = '';
$stockScopeSql = '';
$scopeParams = [];
if (!$allBranchesSelected && $branchId > 0) {
    $branchScopeSql = ' AND bp.branch_id = ?';
    $stockScopeSql = ' WHERE branch_id = ?';
    $scopeParams = [$branchId, $branchId];
} elseif (!$allBranchesSelected) {
    $branchScopeSql = ' AND 1 = 0';
    $stockScopeSql = ' WHERE branch_id = 0';
}

$fromSql = 'FROM products p '
    . 'LEFT JOIN categories c ON c.id = p.category_id '
    . 'LEFT JOIN units u ON u.id = p.unit_id '
    . 'LEFT JOIN suppliers sup ON sup.id = p.default_supplier_id '
    . 'LEFT JOIN users creator ON creator.id = p.created_by '
    . 'LEFT JOIN (SELECT product_id, SUM(qty_on_hand) AS stock_qty FROM stock_balances'
    . $stockScopeSql
    . ' GROUP BY product_id) sb ON sb.product_id = p.id';
$whereSql = "WHERE p.product_kind = 'stock' AND p.status <> 'archived' "
    . 'AND EXISTS (SELECT 1 FROM branch_products bp WHERE bp.product_id = p.id AND bp.is_active = 1'
    . $branchScopeSql
    . ')';
$params = $scopeParams;
if ($type === 'used') {
    $whereSql .= ' AND LOWER(p.item_condition) = ?';
    $params[] = 'used';
}
if ($search !== '') {
    $whereSql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR c.name LIKE ? OR sup.name LIKE ? OR p.description LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern, $pattern);
}

$countQuery = $lazyListPdo->prepare('SELECT COUNT(*) ' . $fromSql . ' ' . $whereSql);
$countQuery->execute($params);
$total = (int) $countQuery->fetchColumn();

$listQuery = $lazyListPdo->prepare(
    'SELECT p.*, p.sku AS code, COALESCE(c.name, \'\') AS category, '
    . "COALESCE(NULLIF(u.code, ''), u.name, 'Pcs') AS unit, "
    . 'COALESCE(sb.stock_qty, 0) AS stock_qty, p.item_condition AS type, p.last_cost AS last_price, '
    . 'p.description AS notes, COALESCE(sup.name, \'\') AS supplier, '
    . 'COALESCE(creator.full_name, \'\') AS created_user '
    . $fromSql . ' ' . $whereSql . ' ORDER BY p.id DESC LIMIT 80 OFFSET ' . $offset
);
$listQuery->execute($params);
$rows = $listQuery->fetchAll(PDO::FETCH_ASSOC);

$productIds = array_values(array_unique(array_map(
    static fn(array $row): int => (int) $row['id'],
    $rows
)));
$costs = [];
if ($productIds !== []) {
    $idPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
    $stockWhere = "WHERE product_id IN ({$idPlaceholders})";
    $stockParams = $productIds;
    if (!$allBranchesSelected) {
        $stockWhere .= ' AND branch_id = ?';
        $stockParams[] = $branchId;
    }
    $stockCostQuery = $lazyListPdo->prepare(
        'SELECT product_id, SUM(qty_on_hand * avg_cost) / NULLIF(SUM(qty_on_hand), 0) AS avg_cost '
        . "FROM stock_balances {$stockWhere} GROUP BY product_id"
    );
    $stockCostQuery->execute($stockParams);
    foreach ($stockCostQuery->fetchAll(PDO::FETCH_ASSOC) as $costRow) {
        $costs[(int) $costRow['product_id']] = [
            'avg_cost' => (float) $costRow['avg_cost'],
            'batch_count' => 0,
        ];
    }

    $purchaseWhere = "WHERE pi.product_id IN ({$idPlaceholders}) AND pu.status = 'received'";
    $purchaseParams = $productIds;
    if (!$allBranchesSelected) {
        $purchaseWhere .= ' AND pu.branch_id = ?';
        $purchaseParams[] = $branchId;
    }
    $batchQuery = $lazyListPdo->prepare(
        'SELECT pi.product_id, COUNT(*) AS batch_count '
        . "FROM purchase_items pi JOIN purchases pu ON pu.id = pi.purchase_id {$purchaseWhere} "
        . 'GROUP BY pi.product_id'
    );
    $batchQuery->execute($purchaseParams);
    foreach ($batchQuery->fetchAll(PDO::FETCH_ASSOC) as $batchRow) {
        $productId = (int) $batchRow['product_id'];
        if (!isset($costs[$productId])) {
            $costs[$productId] = ['avg_cost' => 0.0, 'batch_count' => 0];
        }
        $costs[$productId]['batch_count'] = (int) $batchRow['batch_count'];
    }
}

foreach ($rows as $index => &$row) {
    $cost = $costs[(int) $row['id']] ?? null;
    $row['avg_cost'] = $cost['avg_cost'] ?? 0;
    $row['batch_count'] = $cost['batch_count'] ?? 0;
    $row['row_number'] = $offset + $index + 1;
}
unset($row);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
