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

$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$customerId = intval($_GET['customer_id'] ?? 0);
$categoryId = intval($_GET['category_id'] ?? 0);
$settlement = trim((string) ($_GET['settlement'] ?? ''));
$deptFilter = trim((string) ($_GET['dept'] ?? 'All Branches'));
$startDate  = trim((string) ($_GET['start_date'] ?? date('Y-m-01')));
$endDate    = trim((string) ($_GET['end_date'] ?? date('Y-m-d')));
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$isPrint = (($_GET['print'] ?? '') === '1');

$rows = [];
$totalTrades     = 0;
$sumOldVal       = 0.00;
$sumResalePrice  = 0.00;
$sumNewPrice     = 0.00;
$sumCollected    = 0.00;
$sumRefunds      = 0.00;

if ($isErp) {
    $where  = ["e.status != 'cancelled'"];
    $params = [];
    if ($deptFilter !== 'All Branches' && $deptFilter !== '') {
        $where[] = "b.name = ?";
        $params[] = $deptFilter;
    }
    if ($customerId > 0) {
        $where[] = "e.customer_id = ?";
        $params[] = $customerId;
    }
    if ($categoryId > 0) {
        $where[] = "p_old.category_id = ?";
        $params[] = $categoryId;
    }
    if ($settlement !== '' && in_array($settlement, ['customer_pays', 'store_refunds', 'even'], true)) {
        $where[] = "e.settlement = ?";
        $params[] = $settlement;
    }
    if ($startDate !== '') {
        $where[] = "e.exchange_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "e.exchange_date <= ?";
        $params[] = $endDate;
    }

    $stmt = $pdo->prepare("
        SELECT e.id,
               e.exchange_no,
               e.exchange_date,
               COALESCE(c.name, 'Walk-In Customer') AS customer_name,
               COALESCE(p_old.name, 'Trade-In Device') AS old_device_name,
               e.old_value,
               COALESCE(di.resale_retail_price, 0) AS resale_price,
               COALESCE((
                   SELECT GROUP_CONCAT(COALESCE(pn.name, si.description) SEPARATOR ', ')
                   FROM sale_items si
                   LEFT JOIN products pn ON pn.id = si.product_id
                   WHERE si.sale_id = e.sale_id
               ), 'Stock Item') AS new_product_name,
               e.new_product_price,
               e.settlement,
               e.difference_amount,
               COALESCE((
                   SELECT SUM(CASE WHEN cp.direction = 'in' THEN cp.amount ELSE 0 END)
                   FROM customer_payments cp
                   WHERE cp.exchange_id = e.id AND cp.status = 'posted'
               ), 0) AS paid_cash,
               COALESCE((
                   SELECT SUM(CASE WHEN cp.direction = 'out' THEN cp.amount ELSE 0 END)
                   FROM customer_payments cp
                   WHERE cp.exchange_id = e.id AND cp.status = 'posted'
               ), 0) AS refund_cash
        FROM exchanges e
        LEFT JOIN customers c ON c.id = e.customer_id
        LEFT JOIN branches b ON b.id = e.branch_id
        LEFT JOIN device_intakes di ON di.id = e.intake_id
        LEFT JOIN products p_old ON p_old.id = di.product_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY e.exchange_date DESC, e.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $chk = $pdo->query("SHOW TABLES LIKE 'product_exchanges'");
    if ($chk && $chk->rowCount() > 0) {
        $stmt = $pdo->prepare("
            SELECT id, exchange_number AS exchange_no, exchange_date, customer_name,
                   returned_item AS old_device_name, 0 AS old_value, 0 AS resale_price,
                   new_item AS new_product_name, price_diff AS new_product_price,
                   'customer_pays' AS settlement, price_diff AS difference_amount,
                   GREATEST(0, price_diff) AS paid_cash, 0 AS refund_cash
            FROM product_exchanges
            WHERE exchange_date BETWEEN ? AND ?
            ORDER BY exchange_date DESC, id DESC
        ");
        $stmt->execute([$startDate, $endDate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

foreach ($rows as $r) {
    $totalTrades++;
    $sumOldVal       += floatval($r['old_value']);
    $sumResalePrice  += floatval($r['resale_price']);
    $sumNewPrice     += floatval($r['new_product_price']);
    $sumCollected += floatval($r['paid_cash']);
    $sumRefunds   += floatval($r['refund_cash']);
}

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="exchange_report_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['#', 'Exchange No', 'Date', 'Customer', 'Traded Old Device', 'Old Valuation', 'Resale Price', 'New Stock Product', 'New Price', 'Settlement / Diff', 'Paid Cash']);
    foreach ($rows as $i => $r) {
        fputcsv($out, [
            $i + 1, $r['exchange_no'], $r['exchange_date'], $r['customer_name'], $r['old_device_name'],
            $r['old_value'], $r['resale_price'], $r['new_product_name'], $r['new_product_price'],
            $r['settlement'] . ' ($' . $r['difference_amount'] . ')', $r['paid_cash']
        ]);
    }
    fclose($out);
    exit;
}

$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'      => $currentBranch,
    'customer_id' => $customerId ?: null,
    'category_id' => $categoryId ?: null,
    'settlement'  => $settlement !== '' ? $settlement : null,
    'dept'        => $deptFilter !== 'All Branches' ? $deptFilter : null,
    'start_date'  => $startDate,
    'end_date'    => $endDate,
]);
$backUrl   = 'exchange_report.php?' . http_build_query($baseParams);
$printUrl  = 'exchange_report.php?' . http_build_query($baseParams + ['print' => '1']);
$exportUrl = 'exchange_report.php?' . http_build_query($baseParams + ['export' => 'csv']);

if ($isPrint) {
    $printRows = [];
    foreach ($rows as $idx => $r) {
        $printRows[] = [
            $idx + 1,
            $r['exchange_no'],
            date('d/m/Y', strtotime($r['exchange_date'])),
            $r['customer_name'],
            $r['old_device_name'],
            '$' . number_format(floatval($r['old_value']), 2),
            '$' . number_format(floatval($r['resale_price']), 2),
            $r['new_product_name'],
            '$' . number_format(floatval($r['new_product_price']), 2),
            ucwords(str_replace('_', ' ', $r['settlement'])),
            '$' . number_format(floatval($r['paid_cash']), 2),
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Product Exchanges & Trade-In Report',
        'report_title' => 'PRODUCT EXCHANGES & TRADE-IN REPORT',
        'back_label'   => 'Back to Exchange Report',
        'back_url'     => $backUrl,
        'start_date'   => $startDate,
        'end_date'     => $endDate,
        'user_display' => $userDisplay,
        'compact'      => true,
        'header_bg'    => '#f8fafc',
        'header_color' => '#dc2626',
        'border_color' => '#cbd5e1',
        'columns'      => [
            ['label' => '#',                  'align' => 'text-center'],
            ['label' => 'Exchange No',        'align' => 'text-left', 'bold' => true],
            ['label' => 'Date',               'align' => 'text-center'],
            ['label' => 'Customer',           'align' => 'text-left'],
            ['label' => 'Traded Old Device',  'align' => 'text-left'],
            ['label' => 'Old Valuation',      'align' => 'text-right'],
            ['label' => 'Resale Price',       'align' => 'text-right'],
            ['label' => 'New Product Issued', 'align' => 'text-left'],
            ['label' => 'New Price',          'align' => 'text-right'],
            ['label' => 'Settlement Type',    'align' => 'text-center'],
            ['label' => 'Paid Cash',          'align' => 'text-right', 'bold' => true],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 5, 'align' => 'text-right', 'text' => 'Totals:'],
            ['colspan' => 1, 'align' => 'text-right', 'text' => '$' . number_format($sumOldVal, 2)],
            ['colspan' => 1, 'align' => 'text-right', 'text' => '$' . number_format($sumResalePrice, 2)],
            ['colspan' => 1, 'text' => ''],
            ['colspan' => 1, 'align' => 'text-right', 'text' => '$' . number_format($sumNewPrice, 2)],
            ['colspan' => 1, 'text' => ''],
            ['colspan' => 1, 'align' => 'text-right', 'text' => '$' . number_format($sumCollected, 2)],
        ],
    ]);
}

$customersList  = $pdo->query("SELECT id, name FROM customers " . ($isErp ? "WHERE deleted_at IS NULL " : "") . "ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$categoriesList = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$branchesList   = $pdo->query("SELECT name FROM branches ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
if (empty($branchesList)) {
    $branchesList = ['Boorama Branch'];
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Header matching Screenshot 9 -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div class="flex items-center gap-2.5">
            <i data-lucide="refresh-cw" class="w-5 h-5 text-red-600 shrink-0"></i>
            <div>
                <h1 class="text-base font-black text-red-600 tracking-tight">Product Exchanges &amp; Trade-In Report</h1>
                <p class="text-[11px] text-slate-500 font-medium">Analyze old device trade-ins, inventory acquisitions, customer balance collections and refunds</p>
            </div>
        </div>
        <a href="exchanges.php?branch=<?= urlencode($currentBranch) ?>"
           class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5">
            <span>+ New Exchange</span>
        </a>
    </div>

    <!-- Filter Card matching Screenshot 9 -->
    <form method="GET" id="exchange-filter-form" class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-3 text-xs no-print">
        <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <div>
                <label class="block font-bold text-slate-700 mb-1">Customer</label>
                <select name="customer_id" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                    <option value="0">All Customers</option>
                    <?php foreach ($customersList as $cl): ?>
                        <option value="<?= intval($cl['id']) ?>" <?= $customerId === intval($cl['id']) ? 'selected' : '' ?>><?= htmlspecialchars($cl['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Device Category</label>
                <select name="category_id" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                    <option value="0">All Categories</option>
                    <?php foreach ($categoriesList as $cat): ?>
                        <option value="<?= intval($cat['id']) ?>" <?= $categoryId === intval($cat['id']) ? 'selected' : '' ?>><?= htmlspecialchars($cat['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Settlement Type</label>
                <select name="settlement" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                    <option value="">All Trade Types</option>
                    <option value="customer_pays" <?= $settlement === 'customer_pays' ? 'selected' : '' ?>>Customer Pays Difference</option>
                    <option value="store_refunds" <?= $settlement === 'store_refunds' ? 'selected' : '' ?>>Store Refunds Difference</option>
                    <option value="even" <?= $settlement === 'even' ? 'selected' : '' ?>>Even Exchange</option>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Department / Branch</label>
                <select name="dept" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                    <option value="All Branches">All Branches</option>
                    <?php foreach ($branchesList as $bn): ?>
                        <option value="<?= htmlspecialchars($bn) ?>" <?= $deptFilter === $bn ? 'selected' : '' ?>><?= htmlspecialchars($bn) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
            </div>
        </div>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="w-full sm:w-56">
                <label class="block font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold flex items-center gap-1.5 cursor-pointer">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                    <span>Generate Report</span>
                </button>
                <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openExchangeReportPrint(event)" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold flex items-center gap-1.5 cursor-pointer">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print</span>
                </a>
                <a href="<?= htmlspecialchars($exportUrl) ?>" class="px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold flex items-center gap-1.5">
                    <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                    <span>Excel</span>
                </a>
            </div>
        </div>
    </form>

    <!-- 5 KPI Cards matching Screenshot 9 -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Total Trades</span>
            <span class="text-xl font-black text-blue-600 mt-1 block"><?= number_format($totalTrades) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Completed Exchanges</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Old Valuation ($)</span>
            <span class="text-xl font-black text-amber-500 mt-1 block">$<?= number_format($sumOldVal, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Traded-In Inventory Value</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">New Product Outflow ($)</span>
            <span class="text-xl font-black text-cyan-500 mt-1 block">$<?= number_format($sumNewPrice, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Stock Items Sold Via Trade</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Collected Cash ($)</span>
            <span class="text-xl font-black text-emerald-600 mt-1 block">$<?= number_format($sumCollected, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Customer Balance Paid</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Store Refunds ($)</span>
            <span class="text-xl font-black text-red-600 mt-1 block">$<?= number_format($sumRefunds, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Store Cash Payouts</span>
        </div>
    </div>

    <!-- Exchanges Table matching Screenshot 9 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-xs border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">#</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Exchange No</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Customer</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Traded Old Device</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Old Valuation</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Resale Price</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">New Stock Product</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">New Price</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Settlement / Diff</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Paid Cash</th>
                        <th class="py-2.5 px-3 text-center no-print">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="12" class="py-6 text-center text-slate-400 font-medium">
                                <i data-lucide="info" class="w-3.5 h-3.5 inline-block mr-1"></i>
                                No exchange records found for the selected criteria.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $idx => $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2 px-3 text-center text-slate-400 font-bold border-r border-slate-200"><?= $idx + 1 ?></td>
                                <td class="py-2 px-3 font-mono font-bold text-slate-800 border-r border-slate-200"><?= htmlspecialchars($r['exchange_no']) ?></td>
                                <td class="py-2 px-3 text-center font-mono text-slate-500 border-r border-slate-200"><?= htmlspecialchars($r['exchange_date']) ?></td>
                                <td class="py-2 px-3 font-bold text-slate-800 border-r border-slate-200"><?= htmlspecialchars($r['customer_name']) ?></td>
                                <td class="py-2 px-3 text-slate-700 border-r border-slate-200"><?= htmlspecialchars($r['old_device_name']) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-amber-600 font-bold border-r border-slate-200">$<?= number_format(floatval($r['old_value']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-slate-600 border-r border-slate-200">$<?= number_format(floatval($r['resale_price']), 2) ?></td>
                                <td class="py-2 px-3 text-slate-700 border-r border-slate-200"><?= htmlspecialchars($r['new_product_name']) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-cyan-600 font-bold border-r border-slate-200">$<?= number_format(floatval($r['new_product_price']), 2) ?></td>
                                <td class="py-2 px-3 text-center border-r border-slate-200">
                                    <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 font-bold text-[10px]">
                                        <?= htmlspecialchars(ucwords(str_replace('_', ' ', $r['settlement']))) ?> ($<?= number_format(floatval($r['difference_amount']), 2) ?>)
                                    </span>
                                </td>
                                <td class="py-2 px-3 text-right font-mono text-emerald-600 font-bold border-r border-slate-200">$<?= number_format(floatval($r['paid_cash']), 2) ?></td>
                                <td class="py-2 px-3 text-center no-print">
                                    <a href="exchanges.php?branch=<?= urlencode($currentBranch) ?>" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[10px]">Open</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="5" class="py-2.5 px-3 text-right text-slate-800 border-r border-slate-300">Grand Totals:</td>
                        <td class="py-2.5 px-3 text-right font-mono text-amber-500 border-r border-slate-300">$<?= number_format($sumOldVal, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-slate-500 border-r border-slate-300">$<?= number_format($sumResalePrice, 2) ?></td>
                        <td class="py-2.5 px-3 border-r border-slate-300"></td>
                        <td class="py-2.5 px-3 text-right font-mono text-cyan-600 border-r border-slate-300">$<?= number_format($sumNewPrice, 2) ?></td>
                        <td class="py-2.5 px-3 border-r border-slate-300"></td>
                        <td class="py-2.5 px-3 text-right font-mono text-emerald-600 border-r border-slate-300">$<?= number_format($sumCollected, 2) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</main>

<script>
function openExchangeReportPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('exchange-filter-form');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !((k === 'customer_id' || k === 'category_id') && val === '0')) {
                params.set(k, val);
            }
        }
    }
    params.set('print', '1');
    window.open('exchange_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
