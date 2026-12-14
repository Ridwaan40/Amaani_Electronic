<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

ErpSecurity::startSession();
$currentUser = ErpAuth::requireUser();
$db = erp_db();
$branchId = (int) $currentUser['branch_id'];
ErpAuth::requirePermission($db, 'purchases.view', $branchId);
$canCreatePurchase = ErpAuth::hasPermission($db, (int) $currentUser['id'], $branchId, 'purchases.create');
$canCreateReturn = ErpAuth::hasPermission($db, (int) $currentUser['id'], $branchId, 'purchase_returns.create')
    && ErpAuth::hasPermission($db, (int) $currentUser['id'], $branchId, 'purchase_returns.approve');

$productQ = isset($_GET['product']) && is_string($_GET['product']) ? trim($_GET['product']) : '';
$supplierQ = isset($_GET['supplier']) && is_string($_GET['supplier']) ? trim($_GET['supplier']) : 'All';
$startDate = isset($_GET['start_date']) && is_string($_GET['start_date']) ? trim($_GET['start_date']) : '';
$endDate = isset($_GET['end_date']) && is_string($_GET['end_date']) ? trim($_GET['end_date']) : '';
$filterError = '';

$isValidDate = static function (string $date): bool {
    if ($date === '') {
        return true;
    }

    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $errors = DateTimeImmutable::getLastErrors();
    return $parsed !== false
        && $parsed->format('Y-m-d') === $date
        && ($errors === false || $errors['warning_count'] === 0 && $errors['error_count'] === 0);
};

if (!$isValidDate($startDate) || !$isValidDate($endDate)) {
    $filterError = 'Enter valid start and end dates.';
} elseif ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    $filterError = 'The start date cannot be later than the end date.';
}

$supplierIdFilter = 0;
if ($supplierQ !== '' && $supplierQ !== 'All') {
    $supplierIdFilter = filter_var($supplierQ, FILTER_VALIDATE_INT);
    if ($supplierIdFilter === false || $supplierIdFilter <= 0) {
        $supplierIdFilter = -1;
    }
}

$items = [];
$totalItems = 0;
$suppliers = [];
if ($filterError === '') {
    try {
        $supplierQuery = $db->prepare(
            "SELECT DISTINCT s.id, s.name FROM purchase_items pi "
            . "JOIN purchases pu ON pu.id = pi.purchase_id AND pu.branch_id = ? AND pu.status = 'received' "
            . 'JOIN suppliers s ON s.id = pu.supplier_id ORDER BY s.name, s.id'
        );
        $supplierQuery->bind_param('i', $branchId);
        $supplierQuery->execute();
        $suppliers = $supplierQuery->get_result()->fetch_all(MYSQLI_ASSOC);
        $supplierQuery->close();

        $itemsQuery = $db->prepare(
            "SELECT pi.id, pu.id AS purchase_id, p.name AS product_name, pi.qty, pi.returned_qty, "
            . 'pi.unit_cost AS last_price, '
            . 'ROUND(pi.additional_cost_per_unit * pi.qty, 2) AS add_cost, pi.line_total AS total_cost, '
            . 'GREATEST(pi.qty - pi.returned_qty, 0) AS remaining_qty, s.name AS supplier, '
            . "COALESCE(u.full_name, '') AS created_user, pu.purchase_date AS purchased_date "
            . 'FROM purchase_items pi JOIN purchases pu ON pu.id = pi.purchase_id '
            . 'JOIN products p ON p.id = pi.product_id JOIN suppliers s ON s.id = pu.supplier_id '
            . 'LEFT JOIN users u ON u.id = pu.created_by '
            . "WHERE pu.branch_id = ? AND pu.status = 'received' "
            . "AND (? = '' OR p.name LIKE ?) AND (? = 0 OR s.id = ?) "
            . "AND (? = '' OR pu.purchase_date >= ?) AND (? = '' OR pu.purchase_date <= ?) "
            . 'ORDER BY pi.id DESC LIMIT 80'
        );
        $productPattern = '%' . $productQ . '%';
        $startDateParam = $startDate;
        $endDateParam = $endDate;
        $itemsQuery->bind_param(
            'issiissss',
            $branchId,
            $productQ,
            $productPattern,
            $supplierIdFilter,
            $supplierIdFilter,
            $startDate,
            $startDateParam,
            $endDate,
            $endDateParam
        );
        $itemsQuery->execute();
        $items = $itemsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
        $itemsQuery->close();

        $countQuery = $db->prepare(
            "SELECT COUNT(*) AS total FROM purchase_items pi "
            . 'JOIN purchases pu ON pu.id = pi.purchase_id '
            . 'JOIN products p ON p.id = pi.product_id JOIN suppliers s ON s.id = pu.supplier_id '
            . "WHERE pu.branch_id = ? AND pu.status = 'received' "
            . "AND (? = '' OR p.name LIKE ?) AND (? = 0 OR s.id = ?) "
            . "AND (? = '' OR pu.purchase_date >= ?) AND (? = '' OR pu.purchase_date <= ?)"
        );
        $countQuery->bind_param(
            'issiissss',
            $branchId,
            $productQ,
            $productPattern,
            $supplierIdFilter,
            $supplierIdFilter,
            $startDate,
            $startDateParam,
            $endDate,
            $endDateParam
        );
        $countQuery->execute();
        $totalItems = (int) $countQuery->get_result()->fetch_assoc()['total'];
        $countQuery->close();
    } catch (Throwable $exception) {
        error_log('Purchase items ledger query failed: ' . $exception->getMessage());
        $items = [];
        $totalItems = 0;
        $filterError = 'Purchase records could not be loaded. Please reload or contact an administrator.';
    }
    $hasMoreItems = $totalItems > count($items);
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="space-y-4 animate-fade-in">
    <!-- Header (Image 4) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                <i data-lucide="bar-chart-2" class="w-5 h-5"></i>
            </div>
            <div>
                <h1 class="text-lg font-black text-slate-900 tracking-tight">Purchases &amp; Stock Inflows</h1>
                <p class="text-xs text-slate-500 font-medium">Manage product purchases, supplier cost allocations, and inventory stock inflows.</p>
            </div>
        </div>
        <?php if ($canCreatePurchase): ?>
            <a href="create_purchase.php" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-black text-xs shadow-md transition-all active:scale-95 cursor-pointer">
                <i data-lucide="plus" class="w-4 h-4"></i>
                <span>+ Add Purchase</span>
            </a>
        <?php endif; ?>
    </div>

    <?php if ($filterError !== ''): ?>
        <div class="p-3.5 rounded-2xl bg-red-50 border border-red-200 text-red-900 text-xs font-bold" role="alert">
            <?= htmlspecialchars($filterError, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <!-- Filter Bar Card (Image 4) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs">
        <form method="GET" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
            <!-- Filter By Product -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Filter By Product</label>
                <div class="relative">
                    <i data-lucide="package" class="w-3.5 h-3.5 absolute left-3 top-2.5 text-slate-400"></i>
                    <input type="text" name="product" value="<?= htmlspecialchars($productQ) ?>" placeholder="Type product name..." class="w-full pl-8 pr-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
                </div>
            </div>

            <!-- Filter By Supplier -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Filter By Supplier</label>
                <div class="relative">
                    <i data-lucide="truck" class="w-3.5 h-3.5 absolute left-3 top-2.5 text-slate-400"></i>
                    <select name="supplier" class="w-full pl-8 pr-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 outline-none bg-white">
                        <option value="All">All Suppliers</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= (int) $s['id'] ?>" <?= $supplierQ === (string) $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Start Date -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none">
            </div>

            <!-- End Date -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none">
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center gap-2">
                <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs shadow-md transition-colors cursor-pointer">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                    <span>Search</span>
                </button>
                <a href="purchase_items.php" class="w-9 h-9 rounded-xl border border-slate-200 hover:bg-slate-50 flex items-center justify-center text-slate-600 transition-colors shadow-xs" title="Reset">
                    <i data-lucide="rotate-ccw" class="w-4 h-4"></i>
                </a>
            </div>
        </form>
    </div>

    <!-- Purchases Ledger Card (Image 4) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-3 border-b border-slate-100 flex items-center justify-between text-xs">
            <div class="flex items-center gap-2">
                <div class="w-6 h-6 rounded-md bg-blue-100 text-blue-600 flex items-center justify-center font-bold">
                    <i data-lucide="menu" class="w-3.5 h-3.5"></i>
                </div>
                <h3 class="font-black text-slate-900">Purchases Ledger</h3>
            </div>
            <span class="text-[11px] text-slate-400">Showing all stock replenishment records</span>
        </div>

        <div class="p-3 bg-slate-50 border-b border-slate-100 flex items-center justify-between text-xs">
            <span class="text-slate-600 font-medium">Records load in chunks of 80</span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-red-600 text-white font-black text-[11px] tracking-tight uppercase">
                    <tr>
                        <th class="py-3 px-3"># ⇅</th>
                        <th class="py-3 px-3">PRODUCT NAME ⇅</th>
                        <th class="py-3 px-3 text-center">QUANTITY ⇅</th>
                        <th class="py-3 px-3 text-right">UNIT COST ⇅</th>
                        <th class="py-3 px-3 text-right">ADD COST ⇅</th>
                        <th class="py-3 px-3 text-right">TOTAL COST ⇅</th>
                        <th class="py-3 px-3 text-center">RETURNED / REMAINING ⇅</th>
                        <th class="py-3 px-3">SUPPLIER ⇅</th>
                        <th class="py-3 px-3 text-center">CREATED USER ⇅</th>
                        <th class="py-3 px-3 text-center">PURCHASED DATE ⇅</th>
                        <th class="py-3 px-3 text-center">ACTION</th>
                    </tr>
                </thead>
                <tbody id="purchase-items-tbody" class="divide-y divide-slate-100">
                    <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="11" class="py-12 text-center text-slate-400 font-medium">
                            No purchased items records found.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($items as $it): 
                        $itId = '#' . $it['id'];
                    ?>
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="py-3 px-3 font-mono font-black text-red-600"><?= htmlspecialchars($itId) ?></td>
                        <td class="py-3 px-3">
                            <div class="flex items-center gap-2">
                                <div class="w-7 h-7 rounded-lg bg-red-100 text-red-600 flex items-center justify-center shrink-0">
                                    <i data-lucide="package" class="w-3.5 h-3.5"></i>
                                </div>
                                <span class="font-bold text-slate-900"><?= htmlspecialchars($it['product_name']) ?></span>
                            </div>
                        </td>
                        <td class="py-3 px-3 text-center">
                            <span class="px-2.5 py-1 rounded-full text-xs font-mono font-black bg-slate-100 text-slate-800">
                                <?= $it['qty'] ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-right font-mono font-bold text-slate-800">$<?= number_format((float) $it['last_price'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-mono text-slate-400">$<?= number_format((float) $it['add_cost'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-mono font-black text-red-600">$<?= number_format((float) $it['total_cost'], 2) ?></td>
                        <td class="py-3 px-3 text-center font-mono">
                            <span class="text-slate-600"><?= number_format((float) $it['returned_qty'], 3) ?></span>
                            <span class="text-slate-400"> / </span>
                            <span class="<?= (float) $it['remaining_qty'] > 0 ? 'text-emerald-700 font-bold' : 'text-slate-400' ?>">
                                <?= number_format((float) $it['remaining_qty'], 3) ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 font-medium text-slate-700"><?= htmlspecialchars($it['supplier'] ?: 'INVENTORY STORE') ?></td>
                        <td class="py-3 px-3 text-center text-slate-600">
                            <span class="inline-flex items-center gap-1 text-[11px] font-medium">
                                <i data-lucide="user" class="w-3 h-3 text-red-500"></i>
                                <span><?= htmlspecialchars($it['created_user']) ?></span>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-center font-mono text-slate-500 text-[11px]">
                            <span class="inline-flex items-center gap-1">
                                <i data-lucide="calendar" class="w-3 h-3 text-slate-400"></i>
                                <span><?= htmlspecialchars($it['purchased_date']) ?></span>
                            </span>
                        </td>
                        <!-- Action (Image 4: Return button) -->
                        <td class="py-3 px-3 text-center">
                            <?php if (!$canCreateReturn): ?>
                                <span class="text-slate-400">—</span>
                            <?php elseif ((float) $it['remaining_qty'] <= 0): ?>
                                <span class="text-slate-400 font-bold">Fully Returned</span>
                            <?php else: ?>
                                <a href="create_purchase_return.php?purchase_id=<?= (int) $it['purchase_id'] ?>&product=<?= urlencode($it['product_name']) ?>&supplier=<?= urlencode($it['supplier']) ?>&cost=<?= urlencode((string) $it['last_price']) ?>" class="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-white font-bold text-[11px] shadow-xs transition-colors">
                                    <i data-lucide="rotate-ccw" class="w-3 h-3"></i>
                                    <span>Return</span>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="p-3.5 bg-slate-50 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500 font-medium">
            <span id="purchase-items-list-info" aria-live="polite"></span>
            <button id="purchase-items-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </div>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
const escapePurchaseItem = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
})[character]);

const renderPurchaseItem = (item) => {
    const remaining = Number(item.remaining_qty || 0);
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50 transition-colors';
    const returnAction = <?= $canCreateReturn ? 'true' : 'false' ?>
        ? (remaining <= 0
            ? '<span class="text-slate-400 font-bold">Fully Returned</span>'
            : `<a href="create_purchase_return.php?purchase_id=${Number(item.purchase_id)}&product=${encodeURIComponent(item.product_name)}&supplier=${encodeURIComponent(item.supplier || '')}&cost=${encodeURIComponent(String(item.last_price))}"
                class="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-white font-bold text-[11px] shadow-xs">
                <span>Return</span>
            </a>`)
        : '<span class="text-slate-400">—</span>';
    row.innerHTML = `
        <td class="py-3 px-3 font-mono font-black text-red-600">#${Number(item.id)}</td>
        <td class="py-3 px-3 font-bold text-slate-900">${escapePurchaseItem(item.product_name)}</td>
        <td class="py-3 px-3 text-center"><span class="px-2.5 py-1 rounded-full text-xs font-mono font-black bg-slate-100 text-slate-800">${Number(item.qty).toFixed(3)}</span></td>
        <td class="py-3 px-3 text-right font-mono font-bold text-slate-800">$${Number(item.last_price).toFixed(2)}</td>
        <td class="py-3 px-3 text-right font-mono text-slate-400">$${Number(item.add_cost).toFixed(2)}</td>
        <td class="py-3 px-3 text-right font-mono font-black text-red-600">$${Number(item.total_cost).toFixed(2)}</td>
        <td class="py-3 px-3 text-center font-mono">
            <span class="text-slate-600">${Number(item.returned_qty).toFixed(3)}</span>
            <span class="text-slate-400"> / </span>
            <span class="${remaining > 0 ? 'text-emerald-700 font-bold' : 'text-slate-400'}">${remaining.toFixed(3)}</span>
        </td>
        <td class="py-3 px-3 font-medium text-slate-700">${escapePurchaseItem(item.supplier || 'INVENTORY STORE')}</td>
        <td class="py-3 px-3 text-center text-slate-600">${escapePurchaseItem(item.created_user)}</td>
        <td class="py-3 px-3 text-center font-mono text-slate-500 text-[11px]">${escapePurchaseItem(item.purchased_date)}</td>
        <td class="py-3 px-3 text-center">${returnAction}</td>`;
    return row;
};

window.initLazyList({
    endpoint: 'api/list_purchase_items.php',
    cacheNamespace: 'purchase_items',
    userId: <?= (int) $currentUser['id'] ?>,
    tbodyId: 'purchase-items-tbody',
    infoId: 'purchase-items-list-info',
    buttonId: 'purchase-items-load-more',
    initialCount: <?= count($items) ?>,
    total: <?= $totalItems ?>,
    hasMore: <?= $hasMoreItems ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'branch' => (string) $currentUser['branch'],
        'product' => $productQ,
        'supplier' => $supplierQ,
        'start_date' => $startDate,
        'end_date' => $endDate,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
    renderRow: renderPurchaseItem,
    onError: (error) => alert(`Could not load more purchased items: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
