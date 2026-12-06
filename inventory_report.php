<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/report_chrome.php';

$isErp  = defined('DB_NAME') && DB_NAME === 'erp';
$preset = trim($_GET['preset'] ?? 'All Time');
$today  = date('Y-m-d');

switch ($preset) {
    case 'Today':
        $startDate = $today;
        $endDate   = $today;
        break;
    case 'Last Week':
        $startDate = date('Y-m-d', strtotime('-7 days'));
        $endDate   = $today;
        break;
    case 'This Month':
        $startDate = date('Y-m-01');
        $endDate   = $today;
        break;
    case 'Last Month':
        $startDate = date('Y-m-01', strtotime('first day of last month'));
        $endDate   = date('Y-m-t', strtotime('last month'));
        break;
    case 'Custom':
        $startDate = trim($_GET['start_date'] ?? date('Y-m-01'));
        $endDate   = trim($_GET['end_date'] ?? $today);
        break;
    default:
        $preset    = 'All Time';
        $startDate = '2020-01-01';
        $endDate   = $today;
        break;
}
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$rows = [];
if ($isErp) {
    $branchJoin = $currentBranch === 'All Branches' ? '1=1' : 'b.name = ?';
    $params     = $currentBranch === 'All Branches' ? [$startDate, $endDate] : [$startDate, $endDate, $currentBranch];
    $stmt = $pdo->prepare("
        SELECT DATE(COALESCE(sb.last_movement_at, p.created_at)) AS stock_date,
               p.id,
               p.name AS product_name,
               COALESCE(sb.qty_on_hand, 0) AS remaining_qty,
               COALESCE(sold_sub.sold_qty, 0) AS sold_qty,
               COALESCE(NULLIF(p.last_cost, 0), COALESCE(sb.avg_cost, 0)) AS unit_price,
               p.retail_price AS selling_price
        FROM products p
        LEFT JOIN stock_balances sb ON sb.product_id = p.id
        LEFT JOIN branches b ON b.id = sb.branch_id
        LEFT JOIN (
            SELECT si.product_id, SUM(GREATEST(0, si.qty - si.returned_qty)) AS sold_qty
            FROM sale_items si
            INNER JOIN sales s ON s.id = si.sale_id
            WHERE s.status != 'cancelled'
              AND DATE(s.sale_date) BETWEEN ? AND ?
            GROUP BY si.product_id
        ) AS sold_sub ON sold_sub.product_id = p.id
        WHERE p.status = 'active'
          AND {$branchJoin}
        ORDER BY p.name ASC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->prepare("
        SELECT DATE(p.created_at) AS stock_date,
               p.id,
               p.name AS product_name,
               COALESCE(p.stock_qty, 0) AS remaining_qty,
               COALESCE((
                   SELECT SUM(si.qty)
                   FROM sale_items si
                   LEFT JOIN sales s ON s.id = si.sale_id
                   WHERE (si.product_id = p.id OR LOWER(TRIM(si.product_name)) = LOWER(TRIM(p.name)))
                     AND COALESCE(si.sale_type, 'Retail') != 'Returned'
                     AND DATE(COALESCE(s.sale_date, si.created_at)) BETWEEN ? AND ?
               ), 0) AS sold_qty,
               COALESCE(p.last_price, 0) AS unit_price,
               p.retail_price AS selling_price
        FROM products p
        ORDER BY p.name ASC
    ");
    $stmt->execute([$startDate, $endDate]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$totalOpeningQty = 0.0;
$totalSoldQty    = 0.0;
$totalRemaining  = 0.0;
$totalValuation  = 0.0;

foreach ($rows as &$r) {
    $rem  = floatval($r['remaining_qty']);
    $sold = floatval($r['sold_qty']);
    $qty  = $rem + $sold;
    $uPrc = floatval($r['unit_price']);
    $totP = $rem * $uPrc;

    $r['total_qty']   = $qty;
    $r['total_price'] = $totP;

    $totalOpeningQty += $qty;
    $totalSoldQty    += $sold;
    $totalRemaining  += $rem;
    $totalValuation  += $totP;
}
unset($r);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventory_report_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Product', 'Quantity', 'Sold', 'Remaining', 'Unit Price', 'Selling Price', 'Total Price']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['stock_date'], $r['product_name'], $r['total_qty'], $r['sold_qty'], $r['remaining_qty'], $r['unit_price'], $r['selling_price'], $r['total_price']]);
    }
    fputcsv($out, ['Totals:', '', $totalOpeningQty, $totalSoldQty, $totalRemaining, '', '', $totalValuation]);
    fclose($out);
    exit;
}

require_once __DIR__ . '/includes/sidebar.php';

$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');
$exportUrl = 'inventory_report.php?' . http_build_query([
    'branch'     => $currentBranch,
    'preset'     => $preset,
    'start_date' => $startDate,
    'end_date'   => $endDate,
    'export'     => 'csv',
]);
?>

<main class="flex-1 min-w-0 space-y-4">
    <div class="no-print">
        <h1 class="text-base font-black text-slate-800 tracking-tight">Inventory Report</h1>
        <p class="text-[11px] text-slate-500 font-medium">Manage Your Inventory Report</p>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-4">
        <!-- Report Date Preset & Generate Row matching Screenshot 7 -->
        <form method="GET" class="space-y-3 no-print">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end text-xs">
                <div class="md:col-span-3">
                    <label class="block font-bold text-slate-700 mb-1">Report Date:</label>
                    <select name="preset" onchange="toggleCustomDates(this.value)"
                            class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium">
                        <?php foreach (['All Time', 'Today', 'Last Week', 'This Month', 'Last Month', 'Custom'] as $opt): ?>
                            <option value="<?= $opt ?>" <?= $preset === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="inv-custom-dates" class="md:col-span-4 grid grid-cols-2 gap-2 <?= $preset === 'Custom' ? '' : 'hidden' ?>">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Start</label>
                        <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-2.5 py-2 rounded-lg border border-slate-200 bg-white outline-none">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">End</label>
                        <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-2.5 py-2 rounded-lg border border-slate-200 bg-white outline-none">
                    </div>
                </div>
                <div class="<?= $preset === 'Custom' ? 'md:col-span-5' : 'md:col-span-9' ?>">
                    <button type="submit"
                            class="w-full py-2.5 px-4 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center justify-center gap-1.5 cursor-pointer">
                        <i data-lucide="filter" class="w-3.5 h-3.5"></i>
                        <span>Generate Report</span>
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 text-xs pt-1">
                <button type="button" onclick="window.print()" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold flex items-center gap-1 cursor-pointer">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print</span>
                </button>
                <a href="<?= htmlspecialchars($exportUrl) ?>" class="px-3 py-1.5 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white font-bold flex items-center gap-1">
                    <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                    <span>Excel</span>
                </a>
                <button type="button" onclick="window.print()" class="px-3 py-1.5 rounded-lg bg-[#dc2626] hover:bg-red-700 text-white font-bold flex items-center gap-1 cursor-pointer">
                    <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                    <span>PDF</span>
                </button>
            </div>
        </form>

        <?php renderReportLetterhead('INVENTORY REPORT', 'Inventory changes between ' . $startDate . ' and ' . $endDate); ?>

        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b-2 border-[#c00000]">
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Product</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Quantity</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Sold</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Remaining</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Unit Price</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Selling Price</th>
                        <th class="py-2.5 px-3 text-right">Total Price</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="8" class="py-6 text-center text-slate-400 italic">No inventory products found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2 px-3 font-mono text-slate-500 border-r border-slate-200"><?= htmlspecialchars($r['stock_date']) ?></td>
                                <td class="py-2 px-3 font-bold text-slate-800 border-r border-slate-200"><?= htmlspecialchars($r['product_name']) ?></td>
                                <td class="py-2 px-3 text-right font-mono border-r border-slate-200"><?= number_format($r['total_qty'], 0) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-amber-600 border-r border-slate-200"><?= number_format(floatval($r['sold_qty']), 0) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-slate-900 border-r border-slate-200"><?= number_format(floatval($r['remaining_qty']), 0) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-slate-600 border-r border-slate-200">$<?= number_format(floatval($r['unit_price']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-blue-600 border-r border-slate-200">$<?= number_format(floatval($r['selling_price']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-slate-900">$<?= number_format($r['total_price'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-100 border-t-2 border-slate-300 font-black text-xs">
                        <td colspan="2" class="py-2.5 px-3 text-left text-slate-700 border-r border-slate-200">Totals:</td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-200"><?= number_format($totalOpeningQty, 0) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-200"><?= number_format($totalSoldQty, 0) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-200"><?= number_format($totalRemaining, 0) ?></td>
                        <td class="py-2.5 px-3 border-r border-slate-200"></td>
                        <td class="py-2.5 px-3 text-right text-slate-400 border-r border-slate-200">—</td>
                        <td class="py-2.5 px-3 text-right font-mono text-slate-900">$<?= number_format($totalValuation, 2) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php renderReportFooterStrip($userDisplay); ?>
    </div>
</main>

<script>
function toggleCustomDates(val) {
    const box = document.getElementById('inv-custom-dates');
    if (val === 'Custom') {
        box.classList.remove('hidden');
    } else {
        box.classList.add('hidden');
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
