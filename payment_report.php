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
$customerId = intval($_GET['customer_id'] ?? 0);
$purpose    = trim((string) ($_GET['purpose'] ?? ''));
$pmId       = intval($_GET['payment_method_id'] ?? 0);
$searchKey  = trim((string) ($_GET['search'] ?? ''));
$isPrint    = (($_GET['print'] ?? '') === '1');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $customerId > 0 || $purpose !== '' || $pmId > 0 || $searchKey !== '');

$rows = [];
$totalCollected = 0.00;

if ($isErp) {
    $where  = ["cp.status = 'posted'", "cp.direction = 'in'"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "b.name = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "cp.payment_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "cp.payment_date <= ?";
        $params[] = $endDate;
    }
    if ($customerId > 0) {
        $where[] = "cp.customer_id = ?";
        $params[] = $customerId;
    }
    if ($purpose !== '') {
        $where[] = "cp.purpose = ?";
        $params[] = $purpose;
    }
    if ($pmId > 0) {
        $where[] = "cp.payment_method_id = ?";
        $params[] = $pmId;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $where[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR cp.payment_no LIKE ? OR COALESCE(cp.notes, '') LIKE ?)";
        array_push($params, $kw, $kw, $kw, $kw);
    }

    $stmt = $pdo->prepare("
        SELECT cp.id,
               cp.payment_no,
               cp.payment_date AS tx_date,
               COALESCE(c.name, 'Walk-In Customer') AS customer_name,
               COALESCE(c.phone, '—') AS customer_phone,
               cp.amount,
               CASE cp.purpose
                   WHEN 'debt_collection' THEN 'Debt Collection'
                   WHEN 'sale' THEN 'Sale Payment'
                   WHEN 'repair_deposit' THEN 'Repair Payment'
                   WHEN 'trade_in_credit' THEN 'Trade-In Credit'
                   ELSE CONCAT(UCASE(LEFT(cp.purpose, 1)), SUBSTRING(REPLACE(cp.purpose, '_', ' '), 2))
               END AS transaction_type,
               COALESCE(pm.name, 'Cash On Hand') AS payment_method
        FROM customer_payments cp
        LEFT JOIN customers c ON c.id = cp.customer_id
        LEFT JOIN branches b ON b.id = cp.branch_id
        LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY cp.payment_date DESC, cp.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $where = ["1=1"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "p.department = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "DATE(p.paid_at) >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "DATE(p.paid_at) <= ?";
        $params[] = $endDate;
    }
    $stmt = $pdo->prepare("
        SELECT p.id, DATE(p.paid_at) AS tx_date,
               COALESCE(p.customer_name, s.customer_name, 'Walk-In Customer') AS customer_name,
               COALESCE(p.customer_phone, s.phone, '—') AS customer_phone,
               p.amount,
               COALESCE(p.transaction_type, 'Payment') AS transaction_type,
               COALESCE(p.payment_method, 'Cash On Hand') AS payment_method
        FROM payments p
        LEFT JOIN sales s ON s.id = p.sale_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY p.paid_at DESC, p.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($rows as $r) {
    $totalCollected += floatval($r['amount']);
}
$totalTransactions = count($rows);
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'            => $currentBranch,
    'start_date'        => $startDate !== '' ? $startDate : null,
    'end_date'          => $endDate !== '' ? $endDate : null,
    'customer_id'       => $customerId > 0 ? $customerId : null,
    'purpose'           => $purpose !== '' ? $purpose : null,
    'payment_method_id' => $pmId > 0 ? $pmId : null,
    'search'            => $searchKey !== '' ? $searchKey : null,
]);
$backUrl  = 'payment_report.php?' . http_build_query($baseParams);
$printUrl = 'payment_report.php?' . http_build_query($baseParams + ['print' => '1']);

if ($isPrint) {
    $printRows = [];
    foreach ($rows as $r) {
        $printRows[] = [
            date('d/m/Y', strtotime($r['tx_date'])),
            $r['customer_name'],
            $r['customer_phone'] ?: '—',
            '$' . number_format(floatval($r['amount']), 2),
            $r['transaction_type'] . ' (' . $r['payment_method'] . ')',
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Payment Report',
        'report_title' => 'PAYMENT REPORT',
        'back_label'   => 'Back to Payment Report',
        'back_url'     => $backUrl,
        'start_date'   => $startDate,
        'end_date'     => $endDate,
        'user_display' => $userDisplay,
        'columns'      => [
            ['label' => 'Date',             'width' => '12%', 'align' => 'text-center'],
            ['label' => 'Customer',         'width' => '24%', 'align' => 'text-left'],
            ['label' => 'Phone',            'width' => '14%', 'align' => 'text-center'],
            ['label' => 'Amount',           'width' => '16%', 'align' => 'text-left', 'bold' => true],
            ['label' => 'Transaction Type', 'width' => '34%', 'align' => 'text-center'],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 3, 'align' => 'text-right', 'text' => 'Total Amount:'],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($totalCollected, 2)],
            ['colspan' => 1, 'text' => ''],
        ],
    ]);
}

$customersList = $pdo->query("SELECT id, name FROM customers " . ($isErp ? "WHERE deleted_at IS NULL " : "") . "ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$methodsList   = $isErp ? $pdo->query("SELECT id, name FROM payment_methods ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC) : [];

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Credits Transactions Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Credit Transactions</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openPaymentPrint(event)" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </a>
            <a href="payments.php?branch=<?= urlencode($currentBranch) ?>" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="credit-card" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Payments List</span>
            </a>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 no-print">
            <button type="button" onclick="document.getElementById('payment-filter-box').classList.toggle('hidden')"
                    class="w-9 h-9 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shadow-xs transition-colors cursor-pointer"
                    title="Toggle Filters">
                <i data-lucide="filter" class="w-4 h-4"></i>
            </button>
        </div>

        <form method="GET" id="payment-filter-box" class="<?= $hasFilters ? '' : 'hidden' ?> bg-slate-50 rounded-xl border border-slate-200 p-4 text-xs no-print">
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
                    <label class="block font-bold text-slate-700 mb-1">Customer</label>
                    <select name="customer_id" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                        <option value="0">All Customers</option>
                        <?php foreach ($customersList as $cl): ?>
                            <option value="<?= intval($cl['id']) ?>" <?= $customerId === intval($cl['id']) ? 'selected' : '' ?>><?= htmlspecialchars($cl['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Transaction Type</label>
                    <select name="purpose" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                        <option value="">All Types</option>
                        <option value="debt_collection" <?= $purpose === 'debt_collection' ? 'selected' : '' ?>>Debt Collection</option>
                        <option value="sale" <?= $purpose === 'sale' ? 'selected' : '' ?>>Sale Payment</option>
                        <option value="repair_deposit" <?= $purpose === 'repair_deposit' ? 'selected' : '' ?>>Repair Payment</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Search</label>
                    <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Name, phone, ref..." class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer">Filter</button>
                    <a href="payment_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold">Reset</a>
                </div>
            </div>
        </form>

        <!-- 2 KPI Gradient Cards matching Screenshots 2 & 4 (Green left, Blue right) -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <div class="rounded-xl bg-gradient-to-r from-[#0f766e] to-[#10b981] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-emerald-100 block">Total Payments Collected</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($totalCollected, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="hand-coins" class="w-5 h-5 text-white"></i>
                </div>
            </div>

            <div class="rounded-xl bg-gradient-to-r from-blue-600 to-blue-500 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-blue-100 block">Total Transactions</span>
                    <span class="text-2xl font-black mt-1 block"><?= number_format($totalTransactions) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="file-text" class="w-5 h-5 text-white"></i>
                </div>
            </div>
        </div>

        <!-- Table matching Screenshots 2 & 4 -->
        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Customer</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Phone</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Amount</th>
                        <th class="py-2.5 px-4 text-center">Transaction Type</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="5" class="py-6 text-center text-slate-400 italic">No credit/payment transactions recorded.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 text-center font-mono text-slate-600 border-r border-slate-200">
                                    <?= htmlspecialchars(date('d/m/Y', strtotime($r['tx_date']))) ?>
                                </td>
                                <td class="py-2.5 px-4 font-bold text-slate-800 border-r border-slate-200">
                                    <?= htmlspecialchars($r['customer_name']) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center font-mono text-slate-500 border-r border-slate-200">
                                    <?= htmlspecialchars($r['customer_phone'] ?: '—') ?>
                                </td>
                                <td class="py-2.5 px-4 text-center font-mono font-bold text-emerald-700 border-r border-slate-200">
                                    $<?= number_format(floatval($r['amount']), 2) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center text-slate-600">
                                    <?= htmlspecialchars($r['transaction_type']) ?> (<?= htmlspecialchars($r['payment_method']) ?>)
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="3" class="py-2.5 px-4 text-right text-slate-800 border-r border-slate-300">Total Amount:</td>
                        <td class="py-2.5 px-4 text-left font-mono text-emerald-700 border-r border-slate-300">$<?= number_format($totalCollected, 2) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php renderReportFooterStrip($userDisplay); ?>
    </div>
</main>

<script>
function openPaymentPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('payment-filter-box');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !((k === 'customer_id' || k === 'payment_method_id') && val === '0')) {
                params.set(k, val);
            }
        }
    }
    params.set('print', '1');
    window.open('payment_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
