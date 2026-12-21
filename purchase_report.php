<?php
require_once __DIR__ . '/backend/bootstrap.php';
ErpSecurity::startSession();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}
ErpAuth::requireUser();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/report_chrome.php';

$pdo           = getDB();
$currentBranch = trim((string) ($_GET['branch'] ?? ($_SESSION['user']['branch'] ?? 'Boorama Branch')));
if ($currentBranch === '') {
    $currentBranch = 'Boorama Branch';
}

$startDate  = trim((string) ($_GET['start_date'] ?? ''));
$endDate    = trim((string) ($_GET['end_date'] ?? ''));
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$supplierId = intval($_GET['supplier_id'] ?? 0);
$searchKey  = trim((string) ($_GET['search'] ?? ''));
$isPrint    = (($_GET['print'] ?? '') === '1');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $supplierId > 0 || $searchKey !== '');

$rows = [];
$sumPurchaseAmt  = 0.00;
$sumQty          = 0.0;
$sumRemaining    = 0.00;
$sumAdditionals  = 0.00;
$seenPurchases   = [];

if ($isErp) {
    $where  = ["pu.status != 'cancelled'"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "b.name = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "pu.purchase_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "pu.purchase_date <= ?";
        $params[] = $endDate;
    }
    if ($supplierId > 0) {
        $where[] = "pu.supplier_id = ?";
        $params[] = $supplierId;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $where[] = "(p.name LIKE ? OR pu.purchase_no LIKE ? OR COALESCE(s.name, '') LIKE ?)";
        array_push($params, $kw, $kw, $kw);
    }

    $stmt = $pdo->prepare("
        SELECT pi.id,
               pu.id AS purchase_id,
               pu.purchase_no,
               pu.purchase_date,
               COALESCE(p.name, 'Product') AS product_name,
               COALESCE(u.code, 'Pcs') AS unit,
               pi.qty,
               pi.unit_cost AS price,
               (pi.qty * pi.additional_cost_per_unit) AS item_additional,
               pi.line_total AS total_price,
               pu.balance_amount AS purchase_balance
        FROM purchase_items pi
        INNER JOIN purchases pu ON pu.id = pi.purchase_id
        LEFT JOIN products p ON p.id = pi.product_id
        LEFT JOIN units u ON u.id = p.unit_id
        LEFT JOIN suppliers s ON s.id = pu.supplier_id
        LEFT JOIN branches b ON b.id = pu.branch_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY pu.purchase_date DESC, pi.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $where  = ["1=1"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "pu.warehouse = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "pu.purchase_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "pu.purchase_date <= ?";
        $params[] = $endDate;
    }
    $stmt = $pdo->prepare("
        SELECT pi.id,
               pu.id AS purchase_id,
               pu.purchase_no,
               pu.purchase_date,
               pi.product_name,
               pi.unit,
               pi.qty,
               pi.last_price AS price,
               pi.add_cost AS item_additional,
               pi.total_cost AS total_price,
               pu.balance AS purchase_balance
        FROM purchase_items pi
        INNER JOIN purchases pu ON pu.id = pi.purchase_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY pu.purchase_date DESC, pi.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($rows as $r) {
    $sumQty         += floatval($r['qty']);
    $sumAdditionals += floatval($r['item_additional']);
    $sumPurchaseAmt += floatval($r['total_price']);
    $purId = intval($r['purchase_id']);
    if (!isset($seenPurchases[$purId])) {
        $seenPurchases[$purId] = true;
        $sumRemaining += floatval($r['purchase_balance']);
    }
}
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'      => $currentBranch,
    'start_date'  => $startDate !== '' ? $startDate : null,
    'end_date'    => $endDate !== '' ? $endDate : null,
    'supplier_id' => $supplierId > 0 ? $supplierId : null,
    'search'      => $searchKey !== '' ? $searchKey : null,
]);
$backUrl  = 'purchase_report.php?' . http_build_query($baseParams);
$printUrl = 'purchase_report.php?' . http_build_query($baseParams + ['print' => '1']);

if ($isPrint) {
    $printRows = [];
    foreach ($rows as $r) {
        $printRows[] = [
            date('d/m/Y', strtotime($r['purchase_date'])),
            $r['product_name'],
            $r['unit'],
            number_format(floatval($r['qty']), 0),
            '$' . number_format(floatval($r['price']), 2),
            '$' . number_format(floatval($r['item_additional']), 2),
            '$' . number_format(floatval($r['total_price']), 2),
            '$' . number_format(floatval($r['purchase_balance']), 2),
            $r['purchase_no'],
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Purchases Report',
        'report_title' => 'PURCHASES REPORT',
        'back_label'   => 'Back to Purchases Report',
        'back_url'     => $backUrl,
        'start_date'   => $startDate,
        'end_date'     => $endDate,
        'user_display' => $userDisplay,
        'compact'      => true,
        'columns'      => [
            ['label' => 'Date',                'align' => 'text-center'],
            ['label' => 'Product',             'align' => 'text-left'],
            ['label' => 'Unit',                'align' => 'text-center'],
            ['label' => 'Quantity',            'align' => 'text-left'],
            ['label' => 'Price',               'align' => 'text-left'],
            ['label' => 'Additionals',         'align' => 'text-left'],
            ['label' => 'Total Price',         'align' => 'text-left', 'bold' => true],
            ['label' => 'Remaining',           'align' => 'text-left', 'bold' => true],
            ['label' => 'Purchase Payment ID', 'align' => 'text-center'],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 3, 'align' => 'text-right', 'text' => 'Grand Totals:'],
            ['colspan' => 1, 'align' => 'text-left',  'text' => number_format($sumQty, 0)],
            ['colspan' => 1, 'text' => ''],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumAdditionals, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumPurchaseAmt, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumRemaining, 2)],
            ['colspan' => 1, 'text' => ''],
        ],
    ]);
}

$suppliers = $pdo->query("SELECT id, name FROM suppliers " . ($isErp ? "WHERE deleted_at IS NULL " : "") . "ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Purchases Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Inventory Purchases Report</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openPurchaseReportPrint(event)" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </a>
            <a href="purchase_items.php?branch=<?= urlencode($currentBranch) ?>" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="package" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Purchase Items</span>
            </a>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">
        <div class="flex items-center justify-between no-print">
            <button type="button" onclick="document.getElementById('purrep-filter-box').classList.toggle('hidden')"
                    class="w-9 h-9 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shadow-xs transition-colors cursor-pointer"
                    title="Toggle Filters">
                <i data-lucide="filter" class="w-4 h-4"></i>
            </button>
        </div>

        <form method="GET" id="purrep-filter-box" class="<?= $hasFilters ? '' : 'hidden' ?> bg-slate-50 rounded-xl border border-slate-200 p-4 text-xs no-print">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Start Date</label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">End Date</label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Supplier</label>
                    <select name="supplier_id" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                        <option value="0">All Suppliers</option>
                        <?php foreach ($suppliers as $sup): ?>
                            <option value="<?= intval($sup['id']) ?>" <?= $supplierId === intval($sup['id']) ? 'selected' : '' ?>><?= htmlspecialchars($sup['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Search</label>
                    <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Product, purchase #, supplier..." class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer">Filter</button>
                    <a href="purchase_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold">Reset</a>
                </div>
            </div>
        </form>

        <!-- 4 KPI Gradient Cards matching Screenshot 8 -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="rounded-xl bg-gradient-to-r from-blue-600 to-blue-500 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-blue-100 block">Total Purchases Amount</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($sumPurchaseAmt, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="shopping-cart" class="w-5 h-5 text-white"></i>
                </div>
            </div>
            <div class="rounded-xl bg-gradient-to-r from-[#0f766e] to-[#10b981] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-emerald-100 block">Total Purchased Qty</span>
                    <span class="text-2xl font-black mt-1 block"><?= number_format($sumQty, 0) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="boxes" class="w-5 h-5 text-white"></i>
                </div>
            </div>
            <div class="rounded-xl bg-gradient-to-r from-[#dc2626] to-[#ef4444] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-red-100 block">Total Remaining Balance</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($sumRemaining, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="hand-coins" class="w-5 h-5 text-white"></i>
                </div>
            </div>
            <div class="rounded-xl bg-gradient-to-r from-cyan-500 to-sky-400 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-cyan-50 block">Total Additional Costs</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($sumAdditionals, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="file-text" class="w-5 h-5 text-white"></i>
                </div>
            </div>
        </div>

        <?php renderReportLetterhead('PURCHASES REPORT'); ?>

        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Product</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Unit</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Quantity</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Price</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Additionals</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Total Price</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Remaining</th>
                        <th class="py-2.5 px-3 text-center">Purchase Payment ID</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="9" class="py-6 text-center text-slate-400 italic">No purchase records found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2 px-3 text-center font-mono text-slate-600 border-r border-slate-200"><?= htmlspecialchars(date('d/m/Y', strtotime($r['purchase_date']))) ?></td>
                                <td class="py-2 px-3 font-bold text-slate-800 border-r border-slate-200"><?= htmlspecialchars($r['product_name']) ?></td>
                                <td class="py-2 px-3 text-center text-slate-500 border-r border-slate-200"><?= htmlspecialchars($r['unit']) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold border-r border-slate-200"><?= number_format(floatval($r['qty']), 0) ?></td>
                                <td class="py-2 px-3 text-right font-mono border-r border-slate-200">$<?= number_format(floatval($r['price']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-slate-500 border-r border-slate-200">$<?= number_format(floatval($r['item_additional']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-blue-600 border-r border-slate-200">$<?= number_format(floatval($r['total_price']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-red-600 border-r border-slate-200">$<?= number_format(floatval($r['purchase_balance']), 2) ?></td>
                                <td class="py-2 px-3 text-center font-mono font-bold text-slate-700"><?= htmlspecialchars($r['purchase_no']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="3" class="py-2.5 px-3 text-right text-slate-800 border-r border-slate-300">Grand Totals:</td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-300"><?= number_format($sumQty, 0) ?></td>
                        <td class="py-2.5 px-3 border-r border-slate-300"></td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-300">$<?= number_format($sumAdditionals, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-blue-600 border-r border-slate-300">$<?= number_format($sumPurchaseAmt, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-red-600 border-r border-slate-300">$<?= number_format($sumRemaining, 2) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php renderReportFooterStrip($userDisplay); ?>
    </div>
</main>

<script>
function openPurchaseReportPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('purrep-filter-box');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !(k === 'supplier_id' && val === '0')) {
                params.set(k, val);
            }
        }
    }
    params.set('print', '1');
    window.open('purchase_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
