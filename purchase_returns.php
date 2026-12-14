<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

ErpSecurity::startSession();
$currentUser = ErpAuth::requireUser();
$db = erp_db();
$branchId = (int) $currentUser['branch_id'];
ErpAuth::requirePermission($db, 'purchase_returns.view', $branchId);

$returnNoQ = isset($_GET['return_no']) && is_string($_GET['return_no']) ? trim($_GET['return_no']) : '';
$supplierQ = isset($_GET['supplier']) && is_string($_GET['supplier']) ? trim($_GET['supplier']) : 'All';
$productQ = isset($_GET['product']) && is_string($_GET['product']) ? trim($_GET['product']) : 'All';
$methodQ = isset($_GET['method']) && is_string($_GET['method']) ? trim($_GET['method']) : 'All';
$startDate = isset($_GET['start_date']) && is_string($_GET['start_date']) ? trim($_GET['start_date']) : '';
$endDate = isset($_GET['end_date']) && is_string($_GET['end_date']) ? trim($_GET['end_date']) : '';
$filterError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(405);
    $filterError = 'Purchase return records cannot be deleted from the ledger. Use an approved reversal workflow.';
}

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

if (!in_array($methodQ, ['All', 'cash_refund', 'supplier_credit'], true)) {
    $filterError = 'Choose a valid refund method.';
}

$supplierIdFilter = 0;
if ($supplierQ !== '' && $supplierQ !== 'All') {
    $supplierIdFilter = filter_var($supplierQ, FILTER_VALIDATE_INT);
    if ($supplierIdFilter === false || $supplierIdFilter <= 0) {
        $filterError = 'Choose a valid supplier.';
        $supplierIdFilter = -1;
    }
}

$productIdFilter = 0;
if ($productQ !== '' && $productQ !== 'All') {
    $productIdFilter = filter_var($productQ, FILTER_VALIDATE_INT);
    if ($productIdFilter === false || $productIdFilter <= 0) {
        $filterError = 'Choose a valid product.';
        $productIdFilter = -1;
    }
}

$returns = [];
$suppliers = [];
$productsList = [];
$totalRecords = 0;
$totalReturnRecords = 0;
$totalItemsReturned = 0.0;
$totalRefundedValue = 0.0;

try {
    $supplierQuery = $db->prepare(
        "SELECT DISTINCT s.id, s.name FROM purchase_returns pr "
        . "JOIN suppliers s ON s.id = pr.supplier_id "
        . "WHERE pr.branch_id = ? AND pr.status = 'completed' ORDER BY s.name, s.id"
    );
    $supplierQuery->bind_param('i', $branchId);
    $supplierQuery->execute();
    $suppliers = $supplierQuery->get_result()->fetch_all(MYSQLI_ASSOC);
    $supplierQuery->close();

    $productQuery = $db->prepare(
        "SELECT DISTINCT p.id, p.name FROM purchase_return_items pri "
        . 'JOIN purchase_returns pr ON pr.id = pri.return_id '
        . "JOIN products p ON p.id = pri.product_id WHERE pr.branch_id = ? "
        . "AND pr.status = 'completed' ORDER BY p.name, p.id"
    );
    $productQuery->bind_param('i', $branchId);
    $productQuery->execute();
    $productsList = $productQuery->get_result()->fetch_all(MYSQLI_ASSOC);
    $productQuery->close();

    $returnCountQuery = $db->prepare(
        "SELECT COUNT(*) AS total FROM purchase_returns WHERE branch_id = ? AND status = 'completed'"
    );
    $returnCountQuery->bind_param('i', $branchId);
    $returnCountQuery->execute();
    $totalReturnRecords = (int) $returnCountQuery->get_result()->fetch_assoc()['total'];
    $returnCountQuery->close();

    $itemTotalQuery = $db->prepare(
        "SELECT COALESCE(SUM(pri.qty), 0) AS total FROM purchase_return_items pri "
        . "JOIN purchase_returns pr ON pr.id = pri.return_id "
        . "WHERE pr.branch_id = ? AND pr.status = 'completed'"
    );
    $itemTotalQuery->bind_param('i', $branchId);
    $itemTotalQuery->execute();
    $totalItemsReturned = (float) $itemTotalQuery->get_result()->fetch_assoc()['total'];
    $itemTotalQuery->close();

    $refundTotalQuery = $db->prepare(
        "SELECT COALESCE(SUM(refund_received), 0) AS total FROM purchase_returns "
        . "WHERE branch_id = ? AND status = 'completed'"
    );
    $refundTotalQuery->bind_param('i', $branchId);
    $refundTotalQuery->execute();
    $totalRefundedValue = (float) $refundTotalQuery->get_result()->fetch_assoc()['total'];
    $refundTotalQuery->close();

    if ($filterError === '') {
        $returnNoPattern = '%' . $returnNoQ . '%';
        $startDateParam = $startDate;
        $endDateParam = $endDate;
        $returnsQuery = $db->prepare(
            "SELECT pri.id, pr.id AS return_id, pr.return_no, pr.return_date, s.name AS supplier, "
            . 'p.name AS product_name, pri.qty AS return_qty, pri.unit_cost, pri.line_total AS total_amount, '
            . "pr.settlement, CASE pr.settlement WHEN 'cash_refund' THEN 'Cash Refund' "
            . "ELSE 'Supplier Credit' END AS refund_method, pr.reason, COALESCE(u.full_name, '') AS recorded_by "
            . 'FROM purchase_return_items pri JOIN purchase_returns pr ON pr.id = pri.return_id '
            . 'JOIN suppliers s ON s.id = pr.supplier_id JOIN products p ON p.id = pri.product_id '
            . 'LEFT JOIN users u ON u.id = pr.created_by '
            . "WHERE pr.branch_id = ? AND pr.status = 'completed' "
            . "AND (? = '' OR pr.return_no LIKE ?) AND (? = 0 OR pr.supplier_id = ?) "
            . "AND (? = 0 OR pri.product_id = ?) AND (? = 'All' OR pr.settlement = ?) "
            . "AND (? = '' OR pr.return_date >= ?) AND (? = '' OR pr.return_date <= ?) "
            . 'ORDER BY pr.id DESC, pri.id DESC LIMIT 80'
        );
        $returnsQuery->bind_param(
            'issiiiissssss',
            $branchId,
            $returnNoQ,
            $returnNoPattern,
            $supplierIdFilter,
            $supplierIdFilter,
            $productIdFilter,
            $productIdFilter,
            $methodQ,
            $methodQ,
            $startDate,
            $startDateParam,
            $endDate,
            $endDateParam
        );
        $returnsQuery->execute();
        $returns = $returnsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
        $returnsQuery->close();

        $countQuery = $db->prepare(
            "SELECT COUNT(*) AS total FROM purchase_return_items pri "
            . 'JOIN purchase_returns pr ON pr.id = pri.return_id '
            . "WHERE pr.branch_id = ? AND pr.status = 'completed' "
            . "AND (? = '' OR pr.return_no LIKE ?) AND (? = 0 OR pr.supplier_id = ?) "
            . "AND (? = 0 OR pri.product_id = ?) AND (? = 'All' OR pr.settlement = ?) "
            . "AND (? = '' OR pr.return_date >= ?) AND (? = '' OR pr.return_date <= ?)"
        );
        $countQuery->bind_param(
            'issiiiissssss',
            $branchId,
            $returnNoQ,
            $returnNoPattern,
            $supplierIdFilter,
            $supplierIdFilter,
            $productIdFilter,
            $productIdFilter,
            $methodQ,
            $methodQ,
            $startDate,
            $startDateParam,
            $endDate,
            $endDateParam
        );
        $countQuery->execute();
        $totalRecords = (int) $countQuery->get_result()->fetch_assoc()['total'];
        $countQuery->close();
    }
} catch (Throwable $exception) {
    error_log('Purchase returns ledger query failed: ' . $exception->getMessage());
    $returns = [];
    $filterError = 'Purchase return records could not be loaded. Please reload or contact an administrator.';
}
$hasMoreReturns = $totalRecords > count($returns);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="space-y-4 animate-fade-in">
    <!-- Header (Image 6) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center font-bold">
                <i data-lucide="rotate-ccw" class="w-5 h-5"></i>
            </div>
            <div>
                <h1 class="text-lg font-black text-slate-900 tracking-tight">Purchase Returns</h1>
                <p class="text-xs text-slate-500 font-medium">Manage product returns to suppliers, stock deductions, and refund reconciliations.</p>
            </div>
        </div>
        <a href="create_purchase_return.php" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-black text-xs shadow-md transition-all active:scale-95 cursor-pointer">
            <i data-lucide="plus" class="w-4 h-4"></i>
            <span>Create Purchase Return</span>
        </a>
    </div>

    <?php if ($filterError !== ''): ?>
        <div class="p-3.5 rounded-2xl bg-red-50 border border-red-200 text-red-900 text-xs font-bold" role="alert">
            <?= htmlspecialchars($filterError, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <!-- 3 KPI Cards (Image 6) -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <!-- 1. Total Return Records -->
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs flex items-center gap-4">
            <div class="w-12 h-12 rounded-2xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0">
                <i data-lucide="receipt" class="w-6 h-6"></i>
            </div>
            <div>
                <span class="text-2xl font-black text-slate-900 block"><?= $totalReturnRecords ?></span>
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400 block">TOTAL RETURN RECORDS</span>
            </div>
        </div>

        <!-- 2. Total Items Returned -->
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs flex items-center gap-4">
            <div class="w-12 h-12 rounded-2xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
                <i data-lucide="boxes" class="w-6 h-6"></i>
            </div>
            <div>
                <span class="text-2xl font-black text-slate-900 block"><?= $totalItemsReturned ?></span>
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400 block">TOTAL ITEMS RETURNED</span>
            </div>
        </div>

        <!-- 3. Total Refunded Value -->
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs flex items-center gap-4">
            <div class="w-12 h-12 rounded-2xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                <i data-lucide="dollar-sign" class="w-6 h-6"></i>
            </div>
            <div>
                <span class="text-2xl font-black text-emerald-600 block">$<?= number_format($totalRefundedValue, 2) ?></span>
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400 block">TOTAL REFUNDED VALUE</span>
            </div>
        </div>
    </div>

    <!-- Filter Card (Image 6) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs">
        <form method="GET" class="space-y-3">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <!-- Return No -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Return No</label>
                    <input type="text" name="return_no" value="<?= htmlspecialchars($returnNoQ) ?>" placeholder="Search PR-..." class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
                </div>

                <!-- Supplier -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Supplier</label>
                    <select name="supplier" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 outline-none bg-white">
                        <option value="All">All Suppliers</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= (int) $s['id'] ?>" <?= $supplierQ === (string) $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Product -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Product</label>
                    <select name="product" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 outline-none bg-white">
                        <option value="All">All Products</option>
                        <?php foreach ($productsList as $p): ?>
                            <option value="<?= (int) $p['id'] ?>" <?= $productQ === (string) $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Refund Method -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Refund Method</label>
                    <select name="method" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 outline-none bg-white">
                        <option value="All">All Methods</option>
                        <option value="supplier_credit" <?= $methodQ === 'supplier_credit' ? 'selected' : '' ?>>Deduct Balance</option>
                        <option value="cash_refund" <?= $methodQ === 'cash_refund' ? 'selected' : '' ?>>Cash Refund</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Start Date</label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none">
                </div>

                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">End Date</label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none">
                </div>

                <div class="flex items-center gap-2">
                    <button type="submit" class="flex-1 px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-black text-xs shadow-md transition-colors cursor-pointer">
                        Apply Filter
                    </button>
                    <a href="purchase_returns.php" class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs transition-colors">
                        Reset
                    </a>
                </div>
            </div>
        </form>
    </div>

    <!-- Purchase Returns Log Table (Image 6) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-3 border-b border-slate-100 flex items-center justify-between text-xs">
            <div class="flex items-center gap-2">
                <div class="w-6 h-6 rounded-md bg-red-100 text-red-600 flex items-center justify-center font-bold">
                    <i data-lucide="menu" class="w-3.5 h-3.5"></i>
                </div>
                <h3 class="font-black text-slate-900">Purchase Returns Log</h3>
            </div>
            <span class="text-[11px] text-slate-400">Showing all returned inventory items and supplier credit adjustments</span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-red-600 text-white font-black text-[11px] tracking-tight uppercase">
                    <tr>
                        <th class="py-3 px-3"># ⇅</th>
                        <th class="py-3 px-3">RETURN NO ⇅</th>
                        <th class="py-3 px-3 text-center">DATE ⇅</th>
                        <th class="py-3 px-3">SUPPLIER ⇅</th>
                        <th class="py-3 px-3">PRODUCT NAME ⇅</th>
                        <th class="py-3 px-3 text-center">RETURN QTY ⇅</th>
                        <th class="py-3 px-3 text-right">UNIT COST ⇅</th>
                        <th class="py-3 px-3 text-right">TOTAL AMOUNT ⇅</th>
                        <th class="py-3 px-3 text-center">REFUND TYPE ⇅</th>
                        <th class="py-3 px-3">REASON ⇅</th>
                        <th class="py-3 px-3 text-center">RECORDED BY ⇅</th>
                        <th class="py-3 px-3 text-center">ACTIONS</th>
                    </tr>
                </thead>
                <tbody id="purchase-returns-tbody" class="divide-y divide-slate-100">
                    <?php if (empty($returns)): ?>
                    <tr>
                        <td colspan="12" class="py-12 text-center text-slate-400 font-medium">
                            No purchase return records found.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($returns as $r): ?>
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="py-3 px-3 font-mono font-black text-slate-900">#<?= (int) $r['return_id'] ?></td>
                        <td class="py-3 px-3 font-mono font-black text-red-600 flex items-center gap-1.5">
                            <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                            <span><?= htmlspecialchars($r['return_no']) ?></span>
                        </td>
                        <td class="py-3 px-3 text-center font-mono text-slate-500 text-[11px]"><?= htmlspecialchars($r['return_date']) ?></td>
                        <td class="py-3 px-3 font-bold text-slate-800 uppercase"><?= htmlspecialchars($r['supplier']) ?></td>
                        <td class="py-3 px-3 font-bold text-slate-900"><?= htmlspecialchars($r['product_name']) ?></td>
                        <td class="py-3 px-3 text-center font-mono font-bold text-slate-800"><?= $r['return_qty'] ?></td>
                        <td class="py-3 px-3 text-right font-mono text-slate-700">$<?= number_format((float) $r['unit_cost'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-mono font-black text-emerald-600">$<?= number_format((float) $r['total_amount'], 2) ?></td>
                        <td class="py-3 px-3 text-center">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                                <?= htmlspecialchars($r['refund_method']) ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-slate-600 max-w-xs truncate"><?= htmlspecialchars($r['reason'] ?: '-') ?></td>
                        <td class="py-3 px-3 text-center text-slate-600">
                            <span class="inline-flex items-center gap-1 text-[11px]">
                                <i data-lucide="user" class="w-3 h-3 text-red-500"></i>
                                <span><?= htmlspecialchars($r['recorded_by']) ?></span>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-center">
                            <div class="inline-flex items-center gap-1">
                                <button type="button" onclick="window.print()" class="p-1.5 rounded-lg bg-red-600 hover:bg-red-700 text-white shadow-xs cursor-pointer" title="Print">
                                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                                </button>
                                <button type="button" onclick="confirmDeleteReturn(<?= (int) $r['return_id'] ?>)" class="p-1.5 rounded-lg border border-red-300 text-red-600 hover:bg-red-50 transition-colors cursor-pointer" title="Delete">
                                    <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="p-3.5 bg-slate-50 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500 font-medium">
            <span id="purchase-returns-list-info" aria-live="polite"></span>
            <button id="purchase-returns-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </div>
</main>

<form id="delete-return-form" method="POST" class="hidden">
    <input type="hidden" name="action" value="delete_return">
    <input type="hidden" name="return_id" id="delete-return-id">
</form>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function escapePurchaseReturn(value) {
    return String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function confirmDeleteReturn(id) {
    if (confirm('Are you sure you want to delete this purchase return record?')) {
        document.getElementById('delete-return-id').value = id;
        document.getElementById('delete-return-form').submit();
    }
}

const renderPurchaseReturn = (item) => {
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50 transition-colors';
    row.innerHTML = `
        <td class="py-3 px-3 font-mono font-black text-slate-900">#${Number(item.return_id)}</td>
        <td class="py-3 px-3 font-mono font-black text-red-600">${escapePurchaseReturn(item.return_no)}</td>
        <td class="py-3 px-3 text-center font-mono text-slate-500 text-[11px]">${escapePurchaseReturn(item.return_date)}</td>
        <td class="py-3 px-3 font-bold text-slate-800 uppercase">${escapePurchaseReturn(item.supplier)}</td>
        <td class="py-3 px-3 font-bold text-slate-900">${escapePurchaseReturn(item.product_name)}</td>
        <td class="py-3 px-3 text-center font-mono font-bold text-slate-800">${Number(item.return_qty).toFixed(3)}</td>
        <td class="py-3 px-3 text-right font-mono text-slate-700">$${Number(item.unit_cost).toFixed(2)}</td>
        <td class="py-3 px-3 text-right font-mono font-black text-emerald-600">$${Number(item.total_amount).toFixed(2)}</td>
        <td class="py-3 px-3 text-center"><span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">${escapePurchaseReturn(item.refund_method)}</span></td>
        <td class="py-3 px-3 text-slate-600 max-w-xs truncate">${escapePurchaseReturn(item.reason || '-')}</td>
        <td class="py-3 px-3 text-center text-slate-600">${escapePurchaseReturn(item.recorded_by)}</td>
        <td class="py-3 px-3 text-center">
            <div class="inline-flex items-center gap-1">
                <button type="button" onclick="window.print()" class="p-1.5 rounded-lg bg-red-600 hover:bg-red-700 text-white shadow-xs" title="Print">Print</button>
                <button type="button" data-delete-return="${Number(item.return_id)}" class="p-1.5 rounded-lg border border-red-300 text-red-600 hover:bg-red-50" title="Delete">Delete</button>
            </div>
        </td>`;
    return row;
};

document.getElementById('purchase-returns-tbody')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-delete-return]');
    if (button) confirmDeleteReturn(Number(button.dataset.deleteReturn));
});
document.getElementById('delete-return-form')?.addEventListener('submit', () => {
    window.clearLazyListCache('purchase_returns');
});

window.initLazyList({
    endpoint: 'api/list_purchase_returns.php',
    cacheNamespace: 'purchase_returns',
    userId: <?= (int) $currentUser['id'] ?>,
    tbodyId: 'purchase-returns-tbody',
    infoId: 'purchase-returns-list-info',
    buttonId: 'purchase-returns-load-more',
    initialCount: <?= count($returns) ?>,
    total: <?= $totalRecords ?>,
    hasMore: <?= $hasMoreReturns ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'branch' => (string) $currentUser['branch'],
        'return_no' => $returnNoQ,
        'supplier' => $supplierQ,
        'product' => $productQ,
        'method' => $methodQ,
        'start_date' => $startDate,
        'end_date' => $endDate,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
    renderRow: renderPurchaseReturn,
    onError: (error) => alert(`Could not load more purchase returns: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
