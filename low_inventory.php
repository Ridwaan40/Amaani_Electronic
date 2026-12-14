<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

ErpSecurity::startSession();
$currentUser = ErpAuth::requireUser();
$db = erp_db();

$requestedBranch = isset($_GET['branch']) && is_string($_GET['branch'])
    ? trim($_GET['branch'])
    : (string) $currentUser['branch'];
$branchId = (int) $currentUser['branch_id'];
$selectedBranchName = (string) $currentUser['branch'];
$isGlobalView = !empty($currentUser['is_super_admin']) && $requestedBranch === 'All Branches';

if (!$isGlobalView) {
    $branchStatement = $db->prepare(
        "SELECT id, name FROM branches WHERE name = ? AND status = 'active' LIMIT 1"
    );
    $branchStatement->bind_param('s', $requestedBranch);
    $branchStatement->execute();
    $requestedBranchRow = $branchStatement->get_result()->fetch_assoc();
    $branchStatement->close();

    if (
        $requestedBranchRow !== null
        && ErpAuth::canAccessBranch($db, (int) $currentUser['id'], (int) $requestedBranchRow['id'])
    ) {
        $branchId = (int) $requestedBranchRow['id'];
        $selectedBranchName = (string) $requestedBranchRow['name'];
    }
}

ErpAuth::requirePermission($db, 'inventory.view', $branchId);

$search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$groupedSql = 'SELECT p.id, p.sku, p.name, c.name AS category, u.code AS unit, '
    . 'b.name AS branch_name, bp.reorder_level, COALESCE(SUM(sb.qty_on_hand), 0) AS quantity '
    . ', GREATEST(bp.reorder_level - COALESCE(SUM(sb.qty_on_hand), 0), 0) AS shortage '
    . 'FROM branch_products bp '
    . "JOIN products p ON p.id = bp.product_id AND p.status = 'active' AND p.product_kind = 'stock' "
    . 'JOIN branches b ON b.id = bp.branch_id '
    . 'LEFT JOIN stock_balances sb ON sb.product_id = bp.product_id AND sb.branch_id = bp.branch_id '
    . 'LEFT JOIN categories c ON c.id = p.category_id '
    . 'LEFT JOIN units u ON u.id = p.unit_id '
    . 'WHERE bp.is_active = 1';
$params = [];
$types = '';

if (!$isGlobalView) {
    $groupedSql .= ' AND bp.branch_id = ?';
    $types .= 'i';
    $params[] = $branchId;
}
if ($search !== '') {
    $groupedSql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR c.name LIKE ? OR b.name LIKE ?)';
    $searchPattern = '%' . $search . '%';
    $types .= 'ssss';
    array_push($params, $searchPattern, $searchPattern, $searchPattern, $searchPattern);
}

$groupedSql .= ' GROUP BY p.id, p.sku, p.name, c.name, u.code, b.name, bp.reorder_level '
    . 'HAVING quantity <= bp.reorder_level';
$summaryStatement = $db->prepare(
    'SELECT COUNT(*) AS total_rows, COALESCE(SUM(shortage), 0) AS total_shortage '
    . 'FROM (' . $groupedSql . ') low_items'
);
if ($params !== []) {
    $summaryStatement->bind_param($types, ...$params);
}
$summaryStatement->execute();
$summary = $summaryStatement->get_result()->fetch_assoc();
$summaryStatement->close();
$totalRows = (int) ($summary['total_rows'] ?? 0);
$totalShortage = (float) ($summary['total_shortage'] ?? 0);

$statement = $db->prepare(
    'SELECT * FROM (' . $groupedSql . ') low_items '
    . 'ORDER BY quantity ASC, name ASC, branch_name ASC LIMIT 80 OFFSET 0'
);
if ($params !== []) {
    $statement->bind_param($types, ...$params);
}
$statement->execute();
$lowInventoryItems = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();

$currentBranch = $isGlobalView ? 'All Branches' : $selectedBranchName;
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div>
            <h1 class="text-lg font-black text-slate-900 tracking-tight">Low Inventory</h1>
            <p class="text-xs text-slate-500 font-medium">
                Products at or below their branch reorder level<?= $isGlobalView ? ' across all branches' : ' for ' . htmlspecialchars($selectedBranchName) ?>.
            </p>
        </div>
        <a href="add_inventory.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-xs">
            <i data-lucide="plus" class="w-4 h-4"></i>
            <span>Add Inventory</span>
        </a>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-slate-400">Low-stock products</span>
            <p class="mt-1 text-2xl font-black text-amber-600"><?= $totalRows ?></p>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-slate-400">Units below reorder level</span>
            <p class="mt-1 text-2xl font-black text-red-600"><?= number_format($totalShortage, 3) ?></p>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 p-3 shadow-xs">
        <form method="GET" class="flex flex-col sm:flex-row sm:items-center gap-2">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <label for="low-inventory-search" class="sr-only">Search low inventory</label>
            <input id="low-inventory-search" type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search product, SKU, category, or branch..." class="w-full sm:max-w-md px-3 py-2 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
            <button type="submit" class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-900 text-white font-bold text-xs">
                <i data-lucide="search" class="w-3.5 h-3.5"></i>
                <span>Search</span>
            </button>
            <?php if ($search !== ''): ?>
                <a href="low_inventory.php?branch=<?= urlencode($currentBranch) ?>" class="px-3 py-2 text-xs font-bold text-slate-500 hover:text-slate-800">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-red-600 text-white font-extrabold text-[11px] tracking-tight">
                    <tr>
                        <th class="py-3 px-3">#</th>
                        <?php if ($isGlobalView): ?><th class="py-3 px-3">Branch</th><?php endif; ?>
                        <th class="py-3 px-3">Product</th>
                        <th class="py-3 px-3">SKU</th>
                        <th class="py-3 px-3">Category</th>
                        <th class="py-3 px-3 text-center">Quantity</th>
                        <th class="py-3 px-3 text-center">Reorder Level</th>
                        <th class="py-3 px-3 text-center">Shortage</th>
                        <th class="py-3 px-3 text-center">Status</th>
                        <th class="py-3 px-3 text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="low-inventory-tbody" class="divide-y divide-slate-100">
                    <?php foreach ($lowInventoryItems as $index => $item): ?>
                    <?php
                    $quantity = (float) $item['quantity'];
                    $reorderLevel = (float) $item['reorder_level'];
                    $shortage = max(0.0, $reorderLevel - $quantity);
                    $viewUrl = 'inventory.php?branch=' . urlencode($currentBranch) . '&q=' . urlencode((string) $item['name']);
                    ?>
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="py-3 px-3 font-mono text-slate-500"><?= $index + 1 ?></td>
                        <?php if ($isGlobalView): ?><td class="py-3 px-3 font-semibold text-slate-600"><?= htmlspecialchars($item['branch_name']) ?></td><?php endif; ?>
                        <td class="py-3 px-3 font-bold text-slate-900"><?= htmlspecialchars($item['name']) ?></td>
                        <td class="py-3 px-3 font-mono text-slate-600"><?= htmlspecialchars($item['sku']) ?></td>
                        <td class="py-3 px-3 text-slate-600"><?= htmlspecialchars($item['category'] ?? '—') ?></td>
                        <td class="py-3 px-3 text-center font-mono font-bold text-red-600"><?= number_format($quantity, 3) ?> <?= htmlspecialchars($item['unit'] ?? '') ?></td>
                        <td class="py-3 px-3 text-center font-mono text-slate-700"><?= number_format($reorderLevel, 3) ?></td>
                        <td class="py-3 px-3 text-center font-mono font-bold text-amber-600"><?= number_format($shortage, 3) ?></td>
                        <td class="py-3 px-3 text-center">
                            <span class="inline-flex px-2 py-1 rounded-full text-[10px] font-extrabold <?= $quantity <= 0 ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-700' ?>">
                                <?= $quantity <= 0 ? 'Out of Stock' : 'Low Stock' ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-center">
                            <a href="<?= htmlspecialchars($viewUrl) ?>" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:bg-slate-100 text-slate-700 font-bold text-[11px]">
                                <i data-lucide="eye" class="w-3 h-3"></i>
                                <span>View</span>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-slate-100 flex items-center justify-between gap-3 text-xs text-slate-500 font-medium">
            <span id="low-inventory-list-info" aria-live="polite"></span>
            <button id="low-inventory-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-red-600 text-white font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </div>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function renderLowInventoryItem(item) {
    const quantity = Number(item.quantity || 0);
    const reorderLevel = Number(item.reorder_level || 0);
    const shortage = Number(item.shortage || Math.max(0, reorderLevel - quantity));
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50 transition-colors';
    row.innerHTML = `
        <td class="py-3 px-3 font-mono text-slate-500">${Number(item.row_number)}</td>
        <?php if ($isGlobalView): ?><td class="py-3 px-3 font-semibold text-slate-600">${escapeListValue(item.branch_name)}</td><?php endif; ?>
        <td class="py-3 px-3 font-bold text-slate-900">${escapeListValue(item.name)}</td>
        <td class="py-3 px-3 font-mono text-slate-600">${escapeListValue(item.sku)}</td>
        <td class="py-3 px-3 text-slate-600">${escapeListValue(item.category || '—')}</td>
        <td class="py-3 px-3 text-center font-mono font-bold text-red-600">${quantity.toFixed(3)} ${escapeListValue(item.unit || '')}</td>
        <td class="py-3 px-3 text-center font-mono text-slate-700">${reorderLevel.toFixed(3)}</td>
        <td class="py-3 px-3 text-center font-mono font-bold text-amber-600">${shortage.toFixed(3)}</td>
        <td class="py-3 px-3 text-center"><span class="inline-flex px-2 py-1 rounded-full text-[10px] font-extrabold ${quantity <= 0 ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-700'}">${quantity <= 0 ? 'Out of Stock' : 'Low Stock'}</span></td>
        <td class="py-3 px-3 text-center"><a href="inventory.php?branch=<?= rawurlencode($currentBranch) ?>&q=${encodeURIComponent(item.name || '')}" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 hover:bg-slate-100 text-slate-700 font-bold text-[11px]">View</a></td>`;
    return row;
}

function escapeListValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

window.initLazyList({
    endpoint: 'api/list_low_inventory.php',
    cacheNamespace: 'low_inventory',
    userId: <?= (int) $currentUser['id'] ?>,
    tbodyId: 'low-inventory-tbody',
    infoId: 'low-inventory-list-info',
    buttonId: 'low-inventory-load-more',
    initialCount: <?= count($lowInventoryItems) ?>,
    total: <?= $totalRows ?>,
    hasMore: <?= $totalRows > count($lowInventoryItems) ? 'true' : 'false' ?>,
    params: <?= json_encode(['branch' => $currentBranch, 'q' => $search], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderLowInventoryItem,
    onError: (error) => alert(`Could not load more low-inventory records: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
