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
$payStatus  = trim((string) ($_GET['payment_status'] ?? ''));
$searchKey  = trim((string) ($_GET['search'] ?? ''));
$isPrint    = (($_GET['print'] ?? '') === '1');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $supplierId > 0 || $payStatus !== '' || $searchKey !== '');

$rows = [];
$sumSubtotal   = 0.00;
$sumDiscount   = 0.00;
$sumNet        = 0.00;
$sumAdditional = 0.00;
$sumPaid       = 0.00;
$sumBalance    = 0.00;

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
    if ($payStatus !== '' && in_array($payStatus, ['paid', 'partial', 'unpaid'], true)) {
        $where[] = "pu.payment_status = ?";
        $params[] = $payStatus;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $where[] = "(pu.purchase_no LIKE ? OR COALESCE(s.name, '') LIKE ? OR COALESCE(s.phone, '') LIKE ?)";
        array_push($params, $kw, $kw, $kw);
    }

    $stmt = $pdo->prepare("
        SELECT pu.id,
               pu.purchase_no,
               pu.purchase_date,
               COALESCE(s.name, 'General Supplier') AS supplier_name,
               COALESCE(s.phone, '—') AS supplier_phone,
               CASE
                   WHEN pu.balance_amount <= 0.001 THEN 'Cash'
                   WHEN pu.paid_amount > 0 THEN 'Cash & Credit'
                   ELSE 'Credit'
               END AS tx_type,
               pu.subtotal,
               pu.discount_amount AS discount,
               pu.net_total AS net_price,
               pu.additional_cost AS additionals,
               pu.paid_amount,
               pu.balance_amount AS balance,
               COALESCE((
                   SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ')
                   FROM supplier_payments sp
                   JOIN payment_methods pm ON pm.id = sp.payment_method_id
                   WHERE sp.purchase_id = pu.id AND sp.status = 'posted'
               ), CASE WHEN pu.balance_amount > 0 THEN 'Credit' ELSE 'Cash On Hand' END) AS payment_method,
               COALESCE(u.full_name, u.username, 'Admin') AS purchased_by
        FROM purchases pu
        LEFT JOIN suppliers s ON s.id = pu.supplier_id
        LEFT JOIN branches b ON b.id = pu.branch_id
        LEFT JOIN users u ON u.id = pu.created_by
        WHERE " . implode(' AND ', $where) . "
        ORDER BY pu.purchase_date DESC, pu.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $where  = ["1=1"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "warehouse = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "purchase_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "purchase_date <= ?";
        $params[] = $endDate;
    }
    $stmt = $pdo->prepare("
        SELECT id, purchase_no, purchase_date, supplier_name, COALESCE(phone, '—') AS supplier_phone,
               type AS tx_type, subtotal, discount, net_price, additionals, paid_amount, balance,
               payment_method, created_user AS purchased_by
        FROM purchases
        WHERE " . implode(' AND ', $where) . "
        ORDER BY purchase_date DESC, id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($rows as $r) {
    $sumSubtotal   += floatval($r['subtotal']);
    $sumDiscount   += floatval($r['discount']);
    $sumNet        += floatval($r['net_price']);
    $sumAdditional += floatval($r['additionals']);
    $sumPaid       += floatval($r['paid_amount']);
    $sumBalance    += floatval($r['balance']);
}
$totalTx = count($rows);
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'         => $currentBranch,
    'start_date'     => $startDate !== '' ? $startDate : null,
    'end_date'       => $endDate !== '' ? $endDate : null,
    'supplier_id'    => $supplierId > 0 ? $supplierId : null,
    'payment_status' => $payStatus !== '' ? $payStatus : null,
    'search'         => $searchKey !== '' ? $searchKey : null,
]);
$backUrl  = 'purchase_payment_report.php?' . http_build_query($baseParams);
$printUrl = 'purchase_payment_report.php?' . http_build_query($baseParams + ['print' => '1']);

if ($isPrint) {
    $printRows = [];
    foreach ($rows as $r) {
        $printRows[] = [
            date('d/m/Y', strtotime($r['purchase_date'])),
            $r['supplier_name'],
            $r['supplier_phone'] ?: '—',
            $r['tx_type'],
            '$' . number_format(floatval($r['subtotal']), 2),
            '$' . number_format(floatval($r['discount']), 2),
            '$' . number_format(floatval($r['net_price']), 2),
            '$' . number_format(floatval($r['additionals']), 2),
            '$' . number_format(floatval($r['paid_amount']), 2),
            '$' . number_format(floatval($r['balance']), 2),
            $r['payment_method'],
            $r['purchased_by'],
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Purchase Payment Report',
        'report_title' => 'PURCHASE PAYMENT REPORT',
        'back_label'   => 'Back to Purchase Payment Report',
        'back_url'     => $backUrl,
        'start_date'   => $startDate,
        'end_date'     => $endDate,
        'user_display' => $userDisplay,
        'compact'      => true,
        'empty_text'   => 'No records found',
        'columns'      => [
            ['label' => 'Date',         'align' => 'text-center'],
            ['label' => 'Supplier',     'align' => 'text-left'],
            ['label' => 'Phone',        'align' => 'text-center'],
            ['label' => 'Type',         'align' => 'text-center'],
            ['label' => 'Sub Total',    'align' => 'text-left'],
            ['label' => 'Discount',     'align' => 'text-left'],
            ['label' => 'Net Price',    'align' => 'text-left', 'bold' => true],
            ['label' => 'Additionals',  'align' => 'text-left'],
            ['label' => 'Paid Amount',  'align' => 'text-left', 'bold' => true],
            ['label' => 'Balance',      'align' => 'text-left', 'bold' => true],
            ['label' => 'Pay Method',   'align' => 'text-center'],
            ['label' => 'Purchased By', 'align' => 'text-left'],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 4, 'align' => 'text-right', 'text' => 'Grand Totals:'],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumSubtotal, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumDiscount, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumNet, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumAdditional, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumPaid, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumBalance, 2)],
            ['colspan' => 2, 'text' => ''],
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
            <h1 class="text-base font-black text-slate-800 tracking-tight">Purchase Payments Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Purchases Payment Statement</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openPurPayPrint(event)" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </a>
            <a href="purchases_list.php?branch=<?= urlencode($currentBranch) ?>" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="list" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Purchases List</span>
            </a>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">
        <div class="flex items-center justify-between no-print">
            <button type="button" onclick="document.getElementById('purpay-filter-box').classList.toggle('hidden')"
                    class="w-9 h-9 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shadow-xs transition-colors cursor-pointer"
                    title="Toggle Filters">
                <i data-lucide="filter" class="w-4 h-4"></i>
            </button>
        </div>

        <form method="GET" id="purpay-filter-box" class="<?= $hasFilters ? '' : 'hidden' ?> bg-slate-50 rounded-xl border border-slate-200 p-4 text-xs no-print">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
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
                    <label class="block font-bold text-slate-700 mb-1">Payment Status</label>
                    <select name="payment_status" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                        <option value="">All Statuses</option>
                        <option value="paid" <?= $payStatus === 'paid' ? 'selected' : '' ?>>Paid</option>
                        <option value="partial" <?= $payStatus === 'partial' ? 'selected' : '' ?>>Partial</option>
                        <option value="unpaid" <?= $payStatus === 'unpaid' ? 'selected' : '' ?>>Unpaid / Credit</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Search</label>
                    <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Purchase #, supplier..." class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer">Filter</button>
                    <a href="purchase_payment_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold">Reset</a>
                </div>
            </div>
        </form>

        <!-- 4 Gradient KPI Cards matching Screenshot 5 -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="rounded-xl bg-gradient-to-r from-blue-600 to-blue-500 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-blue-100 block">Total Net Purchases</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($sumNet, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="shopping-bag" class="w-5 h-5 text-white"></i>
                </div>
            </div>
            <div class="rounded-xl bg-gradient-to-r from-[#0f766e] to-[#10b981] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-emerald-100 block">Total Paid Amount</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($sumPaid, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="check-circle" class="w-5 h-5 text-white"></i>
                </div>
            </div>
            <div class="rounded-xl bg-gradient-to-r from-[#dc2626] to-[#ef4444] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-red-100 block">Total Payables Balance</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($sumBalance, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="hand-coins" class="w-5 h-5 text-white"></i>
                </div>
            </div>
            <div class="rounded-xl bg-gradient-to-r from-cyan-500 to-sky-400 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-cyan-50 block">Total Transactions</span>
                    <span class="text-2xl font-black mt-1 block"><?= number_format($totalTx) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="file-text" class="w-5 h-5 text-white"></i>
                </div>
            </div>
        </div>

        <?php renderReportLetterhead('PURCHASE PAYMENT REPORT'); ?>

        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Supplier</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Phone</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Type</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Sub Total</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Discount</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Net Price</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Additionals</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Paid Amount</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Balance</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Pay Method</th>
                        <th class="py-2.5 px-3 text-left">Purchased By</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="12" class="py-6 text-center text-slate-400 italic">No purchase payment transactions found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2 px-3 text-center font-mono text-slate-600 border-r border-slate-200"><?= htmlspecialchars(date('d/m/Y', strtotime($r['purchase_date']))) ?></td>
                                <td class="py-2 px-3 font-bold text-slate-800 border-r border-slate-200"><?= htmlspecialchars($r['supplier_name']) ?></td>
                                <td class="py-2 px-3 text-center font-mono text-slate-500 border-r border-slate-200"><?= htmlspecialchars($r['supplier_phone'] ?: '—') ?></td>
                                <td class="py-2 px-3 text-center text-slate-600 border-r border-slate-200"><?= htmlspecialchars($r['tx_type']) ?></td>
                                <td class="py-2 px-3 text-right font-mono border-r border-slate-200">$<?= number_format(floatval($r['subtotal']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-slate-500 border-r border-slate-200">$<?= number_format(floatval($r['discount']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-blue-600 border-r border-slate-200">$<?= number_format(floatval($r['net_price']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-slate-500 border-r border-slate-200">$<?= number_format(floatval($r['additionals']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-emerald-600 border-r border-slate-200">$<?= number_format(floatval($r['paid_amount']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-red-600 border-r border-slate-200">$<?= number_format(floatval($r['balance']), 2) ?></td>
                                <td class="py-2 px-3 text-center text-slate-600 border-r border-slate-200"><?= htmlspecialchars($r['payment_method']) ?></td>
                                <td class="py-2 px-3 text-slate-600"><?= htmlspecialchars($r['purchased_by']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="4" class="py-2.5 px-3 text-right text-slate-800 border-r border-slate-300">Grand Totals:</td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-300">$<?= number_format($sumSubtotal, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-300">$<?= number_format($sumDiscount, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-blue-600 border-r border-slate-300">$<?= number_format($sumNet, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono border-r border-slate-300">$<?= number_format($sumAdditional, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-emerald-700 border-r border-slate-300">$<?= number_format($sumPaid, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-red-600 border-r border-slate-300">$<?= number_format($sumBalance, 2) ?></td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php renderReportFooterStrip($userDisplay); ?>
    </div>
</main>

<script>
function openPurPayPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('purpay-filter-box');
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
    window.open('purchase_payment_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
