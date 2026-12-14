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
$writeOffSql = 'SELECT sa.id AS adjustment_id, sai.id AS adjustment_item_id, '
    . 'sa.adjustment_no, sa.adjustment_date, sa.reason AS adjustment_reason, '
    . 'sai.reason AS item_reason, p.name AS product_name, p.sku, u.code AS unit_code, '
    . 'b.name AS branch_name, w.name AS warehouse_name, sm.qty_change, sm.unit_cost, '
    . 'ABS(sm.qty_change) * sm.unit_cost AS writeoff_value, creator.full_name AS created_by_name '
    . 'FROM stock_adjustments sa '
    . 'JOIN stock_adjustment_items sai ON sai.adjustment_id = sa.id '
    . "JOIN stock_movements sm ON sm.ref_type = 'stock_adjustment' AND sm.ref_id = sa.id "
    . "AND sm.ref_line_id = sai.id AND sm.movement_type = 'write_off' "
    . 'JOIN products p ON p.id = sai.product_id '
    . 'JOIN branches b ON b.id = sa.branch_id '
    . 'JOIN warehouses w ON w.id = sa.warehouse_id '
    . 'LEFT JOIN units u ON u.id = p.unit_id '
    . 'LEFT JOIN users creator ON creator.id = sa.created_by '
    . "WHERE sa.status = 'posted' AND sa.adjustment_type IN ('damaged', 'lost', 'other')";
$writeOffParams = [];
$writeOffTypes = '';

if (!$isGlobalView) {
    $writeOffSql .= ' AND sa.branch_id = ?';
    $writeOffTypes .= 'i';
    $writeOffParams[] = $branchId;
}
if ($search !== '') {
    $writeOffSql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR b.name LIKE ? OR sa.adjustment_no LIKE ? '
        . 'OR sa.reason LIKE ? OR sai.reason LIKE ?)';
    $searchPattern = '%' . $search . '%';
    $writeOffTypes .= 'ssssss';
    array_push(
        $writeOffParams,
        $searchPattern,
        $searchPattern,
        $searchPattern,
        $searchPattern,
        $searchPattern,
        $searchPattern
    );
}

$summaryStatement = $db->prepare(
    'SELECT COUNT(*) AS total_rows, '
    . 'COALESCE(SUM(ABS(qty_change)), 0) AS total_units, '
    . 'COALESCE(SUM(writeoff_value), 0) AS total_value '
    . 'FROM (' . $writeOffSql . ') writeoff_items'
);
if ($writeOffParams !== []) {
    $summaryStatement->bind_param($writeOffTypes, ...$writeOffParams);
}
$summaryStatement->execute();
$summary = $summaryStatement->get_result()->fetch_assoc();
$summaryStatement->close();
$totalRows = (int) ($summary['total_rows'] ?? 0);
$totalWrittenOffUnits = (float) ($summary['total_units'] ?? 0);
$totalWriteOffValue = (float) ($summary['total_value'] ?? 0);

$writeOffStatement = $db->prepare(
    $writeOffSql . ' ORDER BY adjustment_date DESC, adjustment_id DESC, adjustment_item_id DESC LIMIT 80'
);
if ($writeOffParams !== []) {
    $writeOffStatement->bind_param($writeOffTypes, ...$writeOffParams);
}
$writeOffStatement->execute();
$writeOffItems = $writeOffStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$writeOffStatement->close();

require_once __DIR__ . '/includes/header.php';
$currentBranch = $isGlobalView ? 'All Branches' : $selectedBranchName;
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div>
            <h1 class="text-lg font-black text-slate-900 tracking-tight">Bad Inventory</h1>
            <p class="text-xs text-slate-500 font-medium">
                Posted write-offs<?= $isGlobalView ? ' across all branches' : ' for ' . htmlspecialchars($selectedBranchName) ?>.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a href="inventory.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs">
                <i data-lucide="boxes" class="w-4 h-4"></i>
                <span>Inventory List</span>
            </a>
            <a href="add_inventory.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-xs">
                <i data-lucide="plus" class="w-4 h-4"></i>
                <span>Add Inventory</span>
            </a>
            <a href="add_bad_inventory.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-red-200 hover:bg-red-50 text-red-700 font-bold text-xs">
                <i data-lucide="minus-circle" class="w-4 h-4"></i>
                <span>Write Off Stock</span>
            </a>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 p-3 shadow-xs">
        <form method="GET" class="flex flex-col sm:flex-row sm:items-center gap-2">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <label for="bad-inventory-search" class="sr-only">Search written-off products</label>
            <input id="bad-inventory-search" type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search written-off products, SKU, reason, or adjustment..." class="w-full sm:max-w-md px-3 py-2 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
            <button type="submit" class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-900 text-white font-bold text-xs">
                <i data-lucide="search" class="w-3.5 h-3.5"></i>
                <span>Search</span>
            </button>
            <?php if ($search !== ''): ?>
                <a href="bad_inventory_list.php?branch=<?= urlencode($currentBranch) ?>" class="px-3 py-2 text-xs font-bold text-slate-500 hover:text-slate-800">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <section class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 p-4 border-b border-slate-100">
            <div>
                <h2 class="text-sm font-black text-slate-900">Written-off products</h2>
                <p class="mt-1 text-xs text-slate-500">
                    Posted damaged, expired, lost, or other write-offs<?= $isGlobalView ? ' across all branches' : ' for ' . htmlspecialchars($selectedBranchName) ?>.
                </p>
            </div>
            <div class="text-xs font-semibold text-slate-600">
                <?= $totalRows ?> product line(s)
                <span class="mx-1 text-slate-300">|</span>
                <?= number_format($totalWrittenOffUnits, 3) ?> units
                <span class="mx-1 text-slate-300">|</span>
                <?= htmlspecialchars(number_format($totalWriteOffValue, 2)) ?> written off
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-slate-800 text-white font-extrabold text-[11px] tracking-tight">
                    <tr>
                        <th class="py-3 px-3">#</th>
                        <?php if ($isGlobalView): ?><th class="py-3 px-3">Branch</th><?php endif; ?>
                        <th class="py-3 px-3">Date</th>
                        <th class="py-3 px-3">Adjustment</th>
                        <th class="py-3 px-3">Product</th>
                        <th class="py-3 px-3">SKU</th>
                        <th class="py-3 px-3">Warehouse</th>
                        <th class="py-3 px-3 text-center">Quantity</th>
                        <th class="py-3 px-3 text-right">Unit Cost</th>
                        <th class="py-3 px-3 text-right">Value</th>
                        <th class="py-3 px-3">Reason</th>
                        <th class="py-3 px-3">Recorded By</th>
                    </tr>
                </thead>
                <tbody id="bad-inventory-tbody" class="divide-y divide-slate-100">
                    <?php foreach ($writeOffItems as $index => $item): ?>
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="py-3 px-3 font-mono text-slate-500"><?= $index + 1 ?></td>
                        <?php if ($isGlobalView): ?><td class="py-3 px-3 font-semibold text-slate-600"><?= htmlspecialchars($item['branch_name']) ?></td><?php endif; ?>
                        <td class="py-3 px-3 text-slate-600"><?= htmlspecialchars($item['adjustment_date']) ?></td>
                        <td class="py-3 px-3 font-mono font-semibold text-slate-700"><?= htmlspecialchars($item['adjustment_no']) ?></td>
                        <td class="py-3 px-3 font-bold text-slate-900"><?= htmlspecialchars($item['product_name']) ?></td>
                        <td class="py-3 px-3 font-mono text-slate-600"><?= htmlspecialchars($item['sku']) ?></td>
                        <td class="py-3 px-3 text-slate-600"><?= htmlspecialchars($item['warehouse_name']) ?></td>
                        <td class="py-3 px-3 text-center font-mono font-bold text-red-600">
                            <?= number_format(abs((float) $item['qty_change']), 3) ?> <?= htmlspecialchars($item['unit_code'] ?? '') ?>
                        </td>
                        <td class="py-3 px-3 text-right font-mono text-slate-600"><?= number_format((float) $item['unit_cost'], 4) ?></td>
                        <td class="py-3 px-3 text-right font-mono font-bold text-slate-800"><?= number_format((float) $item['writeoff_value'], 2) ?></td>
                        <td class="py-3 px-3 text-slate-600"><?= htmlspecialchars($item['item_reason'] ?: $item['adjustment_reason']) ?></td>
                        <td class="py-3 px-3 text-slate-600"><?= htmlspecialchars($item['created_by_name'] ?? 'N/A') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-slate-100 flex items-center justify-between gap-3 text-xs text-slate-500 font-medium">
            <span id="bad-inventory-list-info" aria-live="polite"></span>
            <button id="bad-inventory-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-red-600 text-white font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </section>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function escapeBadInventoryValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderBadInventoryItem(item) {
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50 transition-colors';
    row.innerHTML = `
        <td class="py-3 px-3 font-mono text-slate-500">${Number(item.row_number)}</td>
        <?php if ($isGlobalView): ?><td class="py-3 px-3 font-semibold text-slate-600">${escapeBadInventoryValue(item.branch_name)}</td><?php endif; ?>
        <td class="py-3 px-3 text-slate-600">${escapeBadInventoryValue(item.adjustment_date)}</td>
        <td class="py-3 px-3 font-mono font-semibold text-slate-700">${escapeBadInventoryValue(item.adjustment_no)}</td>
        <td class="py-3 px-3 font-bold text-slate-900">${escapeBadInventoryValue(item.product_name)}</td>
        <td class="py-3 px-3 font-mono text-slate-600">${escapeBadInventoryValue(item.sku)}</td>
        <td class="py-3 px-3 text-slate-600">${escapeBadInventoryValue(item.warehouse_name)}</td>
        <td class="py-3 px-3 text-center font-mono font-bold text-red-600">${Math.abs(Number(item.qty_change || 0)).toFixed(3)} ${escapeBadInventoryValue(item.unit_code || '')}</td>
        <td class="py-3 px-3 text-right font-mono text-slate-600">${Number(item.unit_cost || 0).toFixed(4)}</td>
        <td class="py-3 px-3 text-right font-mono font-bold text-slate-800">${Number(item.writeoff_value || 0).toFixed(2)}</td>
        <td class="py-3 px-3 text-slate-600">${escapeBadInventoryValue(item.item_reason || item.adjustment_reason)}</td>
        <td class="py-3 px-3 text-slate-600">${escapeBadInventoryValue(item.created_by_name || 'N/A')}</td>`;
    return row;
}

window.initLazyList({
    endpoint: 'api/list_bad_inventory.php',
    cacheNamespace: 'bad_inventory',
    userId: <?= (int) $currentUser['id'] ?>,
    tbodyId: 'bad-inventory-tbody',
    infoId: 'bad-inventory-list-info',
    buttonId: 'bad-inventory-load-more',
    initialCount: <?= count($writeOffItems) ?>,
    total: <?= $totalRows ?>,
    hasMore: <?= $totalRows > count($writeOffItems) ? 'true' : 'false' ?>,
    params: <?= json_encode(['branch' => $currentBranch, 'q' => $search], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderBadInventoryItem,
    onError: (error) => alert(`Could not load more write-off records: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
