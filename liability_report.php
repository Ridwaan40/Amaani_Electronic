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
$txFilter   = trim((string) ($_GET['transaction_type'] ?? ''));
$termFilter = trim((string) ($_GET['liability_term'] ?? ''));
$searchKey  = trim((string) ($_GET['search'] ?? ''));
$isPrint    = (($_GET['print'] ?? '') === '1');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $supplierId > 0 || $txFilter !== '' || $termFilter !== '' || $searchKey !== '');

$supCond   = $isErp ? 'WHERE deleted_at IS NULL' : '';
$suppliers = $pdo->query("SELECT id, name FROM suppliers {$supCond} ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

$where = ["1=1"];
$params = [];
if ($currentBranch !== 'All Branches') {
    $where[] = "l.branch = ?";
    $params[] = $currentBranch;
}
if ($startDate !== '') {
    $where[] = "l.payment_date >= ?";
    $params[] = $startDate;
}
if ($endDate !== '') {
    $where[] = "l.payment_date <= ?";
    $params[] = $endDate;
}
if ($supplierId > 0) {
    $where[] = "l.supplier_id = ?";
    $params[] = $supplierId;
}
if ($txFilter !== '' && in_array($txFilter, ['Debit', 'Credit'], true)) {
    $where[] = "l.transaction_type = ?";
    $params[] = $txFilter;
}
if ($termFilter !== '') {
    $where[] = "l.liability_term = ?";
    $params[] = $termFilter;
}
if ($searchKey !== '') {
    $kw = '%' . $searchKey . '%';
    $where[] = "(l.supplier_name LIKE ? OR COALESCE(l.description, '') LIKE ? OR l.liability_term LIKE ?)";
    array_push($params, $kw, $kw, $kw);
}

$stmt = $pdo->prepare("
    SELECT l.*
    FROM liabilities l
    WHERE " . implode(' AND ', $where) . "
    ORDER BY l.payment_date DESC, l.id DESC
");
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalAmount = 0.00;
foreach ($rows as $r) {
    $totalAmount += floatval($r['paid_amount']);
}
$totalTransactions = count($rows);
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'           => $currentBranch,
    'start_date'       => $startDate !== '' ? $startDate : null,
    'end_date'         => $endDate !== '' ? $endDate : null,
    'supplier_id'      => $supplierId > 0 ? $supplierId : null,
    'transaction_type' => $txFilter !== '' ? $txFilter : null,
    'liability_term'   => $termFilter !== '' ? $termFilter : null,
    'search'           => $searchKey !== '' ? $searchKey : null,
]);
$backUrl  = 'liability_report.php?' . http_build_query($baseParams);
$printUrl = 'liability_report.php?' . http_build_query($baseParams + ['print' => '1']);

if ($isPrint) {
    $printRows = [];
    foreach ($rows as $r) {
        $printRows[] = [
            date('d/m/Y', strtotime($r['payment_date'])),
            $r['supplier_name'],
            '$' . number_format(floatval($r['paid_amount']), 2),
            $r['liability_term'] ?: 'Short Term Liability',
            $r['transaction_type'] ?: 'Debit',
            $r['description'] ?: '—',
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Liabilities Report',
        'report_title' => 'LIABILITIES REPORT',
        'back_label'   => 'Back to Liability Report',
        'back_url'     => $backUrl,
        'start_date'   => $startDate,
        'end_date'     => $endDate,
        'user_display' => $userDisplay,
        'columns'      => [
            ['label' => 'Date',             'width' => '13%', 'align' => 'text-center'],
            ['label' => 'Supplier',         'width' => '21%', 'align' => 'text-left'],
            ['label' => 'Amount',           'width' => '14%', 'align' => 'text-left', 'bold' => true],
            ['label' => 'Liability Type',   'width' => '18%', 'align' => 'text-center'],
            ['label' => 'Transaction Type', 'width' => '15%', 'align' => 'text-center'],
            ['label' => 'Description',      'width' => '19%', 'align' => 'text-left'],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 2, 'align' => 'text-right', 'text' => 'Total Liabilities:'],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($totalAmount, 2)],
            ['colspan' => 3, 'text' => ''],
        ],
    ]);
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Heading -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Liability Transactions Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Liability Transactions</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openLiabilityPrint(event)"
               class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </a>
            <a href="liabilities.php?branch=<?= urlencode($currentBranch) ?>" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="scale" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Liability List</span>
            </a>
        </div>
    </div>

    <!-- Main Report Container Card -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">

        <!-- Filter Toggle Button (Green button matching screenshot 2) -->
        <div class="flex flex-wrap items-center justify-between gap-3 no-print">
            <button type="button" onclick="document.getElementById('liability-filter-box').classList.toggle('hidden')"
                    class="w-9 h-9 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shadow-xs transition-colors cursor-pointer"
                    title="Toggle Filters">
                <i data-lucide="filter" class="w-4 h-4"></i>
            </button>
        </div>

        <!-- Collapsible Filter Form -->
        <form method="GET" id="liability-filter-box" class="<?= $hasFilters ? '' : 'hidden' ?> bg-slate-50 rounded-xl border border-slate-200 p-4 text-xs no-print">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Start Date</label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>"
                           class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">End Date</label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>"
                           class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Supplier</label>
                    <select name="supplier_id" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                        <option value="0">All Suppliers</option>
                        <?php foreach ($suppliers as $sup): ?>
                            <option value="<?= intval($sup['id']) ?>" <?= $supplierId === intval($sup['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sup['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Transaction Type</label>
                    <select name="transaction_type" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                        <option value="">All Types</option>
                        <option value="Debit" <?= $txFilter === 'Debit' ? 'selected' : '' ?>>Debit</option>
                        <option value="Credit" <?= $txFilter === 'Credit' ? 'selected' : '' ?>>Credit</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Search</label>
                    <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Supplier or notes..."
                           class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer">
                        Filter
                    </button>
                    <a href="liability_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold">
                        Reset
                    </a>
                </div>
            </div>
        </form>

        <!-- 2 Summary KPI Gradient Cards matching Screenshot 2 (Red left, Blue right) -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <div class="rounded-xl bg-gradient-to-r from-[#dc2626] to-[#ef4444] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-red-100 block">Total Liabilities Amount</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($totalAmount, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="file-dollar" class="w-5 h-5 text-white"></i>
                </div>
            </div>

            <div class="rounded-xl bg-gradient-to-r from-blue-600 to-blue-500 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-blue-100 block">Total Transactions</span>
                    <span class="text-2xl font-black mt-1 block"><?= number_format($totalTransactions) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="list" class="w-5 h-5 text-white"></i>
                </div>
            </div>
        </div>

        <!-- Printable Company Letterhead -->
        <div class="pt-4 text-center space-y-1.5">
            <img src="assets/images/amaani-logo.jpg" alt="Amaani Electronics" class="h-14 mx-auto object-contain">
            <h2 class="text-lg font-black text-[#c00000] tracking-wide uppercase">AMAANI ELECTRONICS</h2>
            <p class="text-[11px] italic text-slate-500">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <p class="text-[10px] font-semibold text-slate-600 flex flex-wrap items-center justify-center gap-3 pt-0.5">
                <span><span class="text-amber-500">&#9742;</span> Tel: 634547497 / 0634515815</span>
                <span class="text-slate-300">|</span>
                <span class="text-emerald-600 font-extrabold">ZAAD: 509900</span>
                <span class="text-slate-300">|</span>
                <span class="text-amber-600 font-extrabold">eDahab: 721118</span>
            </p>
            <div class="border-t-2 border-[#c00000] pt-3 mt-3">
                <h3 class="text-sm font-black text-[#c00000] uppercase tracking-wider">LIABILITIES REPORT</h3>
            </div>
        </div>

        <!-- Liabilities Table -->
        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Supplier</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Amount</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Liability Type</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Transaction Type</th>
                        <th class="py-2.5 px-4 text-center">Description</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="6" class="py-6 text-center text-slate-400 italic">No liability transactions recorded.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 text-center font-mono text-slate-600 border-r border-slate-200">
                                    <?= htmlspecialchars(date('d/m/Y', strtotime($r['payment_date']))) ?>
                                </td>
                                <td class="py-2.5 px-4 font-bold text-slate-800 border-r border-slate-200">
                                    <?= htmlspecialchars($r['supplier_name']) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center font-mono font-bold text-slate-900 border-r border-slate-200">
                                    $<?= number_format(floatval($r['paid_amount']), 2) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center text-slate-600 border-r border-slate-200">
                                    <?= htmlspecialchars($r['liability_term'] ?: 'Short Term Liability') ?>
                                </td>
                                <td class="py-2.5 px-4 text-center border-r border-slate-200">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= ($r['transaction_type'] ?? 'Debit') === 'Debit' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700' ?>">
                                        <?= htmlspecialchars($r['transaction_type'] ?: 'Debit') ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-4 text-slate-600">
                                    <?= htmlspecialchars($r['description'] ?: '—') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="2" class="py-2.5 px-4 text-right text-slate-800 border-r border-slate-300">Total Liabilities:</td>
                        <td class="py-2.5 px-4 text-left font-mono text-[#c00000] border-r border-slate-300">$<?= number_format($totalAmount, 2) ?></td>
                        <td colspan="3"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- Bottom Report Footer Strip -->
        <div class="pt-4 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2 text-[9px] text-slate-400">
            <div>
                <span class="font-black text-[#c00000]">AMAANI ELECTRONICS</span>
                <span class="mx-1">&bull;</span>
                <span class="italic">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</span>
            </div>
            <div class="font-semibold text-slate-500">
                Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="text-emerald-600 font-bold">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="text-amber-600 font-bold">eDahab: 721118</span>
            </div>
            <div>
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
            </div>
        </div>

    </div>
</main>

<script>
function openLiabilityPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('liability-filter-box');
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
    window.open('liability_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
