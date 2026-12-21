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
$payStatus  = trim((string) ($_GET['payment_status'] ?? ''));
$searchKey  = trim((string) ($_GET['search'] ?? ''));
$isPrint    = (($_GET['print'] ?? '') === '1');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $customerId > 0 || $payStatus !== '' || $searchKey !== '');

$rows = [];
$sumSubtotal = 0.00;
$sumDiscount = 0.00;
$sumNet      = 0.00;
$sumPaid     = 0.00;
$sumBalance  = 0.00;
$methodBreakdown = [];

if ($isErp) {
    $where  = ["s.status != 'cancelled'"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "b.name = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "s.sale_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "s.sale_date <= ?";
        $params[] = $endDate;
    }
    if ($customerId > 0) {
        $where[] = "s.customer_id = ?";
        $params[] = $customerId;
    }
    if ($payStatus !== '' && in_array($payStatus, ['paid', 'partial', 'unpaid'], true)) {
        $where[] = "s.payment_status = ?";
        $params[] = $payStatus;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $where[] = "(s.sale_no LIKE ? OR COALESCE(c.name, '') LIKE ? OR COALESCE(c.phone, '') LIKE ?)";
        array_push($params, $kw, $kw, $kw);
    }

    $stmt = $pdo->prepare("
        SELECT s.id,
               s.sale_no,
               s.sale_date,
               COALESCE(c.name, 'Walk-In Customer') AS customer_name,
               COALESCE(c.phone, '—') AS customer_phone,
               CASE
                   WHEN s.balance_amount <= 0.001 THEN 'Cash'
                   WHEN s.paid_amount > 0 THEN 'Cash & Credit'
                   ELSE 'Credit'
               END AS tx_type,
               s.subtotal,
               s.discount_amount AS discount,
               s.net_total AS net_price,
               s.paid_amount,
               s.balance_amount AS balance,
               COALESCE((
                   SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ')
                   FROM customer_payments cp
                   JOIN payment_methods pm ON pm.id = cp.payment_method_id
                   WHERE cp.sale_id = s.id AND cp.status = 'posted'
               ), CASE WHEN s.balance_amount > 0 THEN 'Credit' ELSE 'Cash On Hand' END) AS payment_method,
               COALESCE(u.full_name, u.username, 'Admin') AS seller_name
        FROM sales s
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN branches b ON b.id = s.branch_id
        LEFT JOIN users u ON u.id = s.created_by
        WHERE " . implode(' AND ', $where) . "
        ORDER BY s.sale_date DESC, s.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Breakdown by payment method from posted sale customer_payments
    $mbStmt = $pdo->prepare("
        SELECT COALESCE(pm.name, 'Cash On Hand') AS method_name,
               COUNT(*) AS tx_count,
               COALESCE(SUM(cp.amount), 0) AS total_amt
        FROM customer_payments cp
        INNER JOIN sales s ON s.id = cp.sale_id
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN branches b ON b.id = s.branch_id
        LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
        WHERE cp.status = 'posted'
          AND cp.direction = 'in'
          AND " . implode(' AND ', $where) . "
        GROUP BY method_name
        ORDER BY total_amt DESC
    ");
    $mbStmt->execute($params);
    $methodBreakdown = $mbStmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $where  = ["1=1"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "branch = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "sale_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "sale_date <= ?";
        $params[] = $endDate;
    }
    $stmt = $pdo->prepare("
        SELECT id, invoice_number AS sale_no, sale_date, customer_name, COALESCE(phone, '—') AS customer_phone,
               status AS tx_type, subtotal, discount, total_sale AS net_price, paid_amount,
               GREATEST(0, total_sale - paid_amount) AS balance, payment_method, 'Admin' AS seller_name
        FROM sales
        WHERE " . implode(' AND ', $where) . "
        ORDER BY sale_date DESC, id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($rows as $r) {
    $sumSubtotal += floatval($r['subtotal']);
    $sumDiscount += floatval($r['discount']);
    $sumNet      += floatval($r['net_price']);
    $sumPaid     += floatval($r['paid_amount']);
    $sumBalance  += floatval($r['balance']);
}
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'         => $currentBranch,
    'start_date'     => $startDate !== '' ? $startDate : null,
    'end_date'       => $endDate !== '' ? $endDate : null,
    'customer_id'    => $customerId > 0 ? $customerId : null,
    'payment_status' => $payStatus !== '' ? $payStatus : null,
    'search'         => $searchKey !== '' ? $searchKey : null,
]);
$backUrl  = 'sales_payment_report.php?' . http_build_query($baseParams);
$printUrl = 'sales_payment_report.php?' . http_build_query($baseParams + ['print' => '1']);

if ($isPrint) {
    $printRows = [];
    foreach ($rows as $r) {
        $printRows[] = [
            date('d/m/Y', strtotime($r['sale_date'])),
            $r['customer_name'],
            $r['customer_phone'] ?: '—',
            $r['tx_type'],
            '$' . number_format(floatval($r['subtotal']), 2),
            '$' . number_format(floatval($r['discount']), 2),
            '$' . number_format(floatval($r['net_price']), 2),
            '$' . number_format(floatval($r['paid_amount']), 2),
            '$' . number_format(floatval($r['balance']), 2),
            $r['payment_method'],
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Invoices Report',
        'report_title' => 'INVOICES REPORT',
        'back_label'   => 'Back to Sales Payment Report',
        'back_url'     => $backUrl,
        'start_date'   => $startDate,
        'end_date'     => $endDate,
        'user_display' => $userDisplay,
        'compact'      => true,
        'columns'      => [
            ['label' => 'Date',      'align' => 'text-center'],
            ['label' => 'Customer',  'align' => 'text-left'],
            ['label' => 'Phone',     'align' => 'text-center'],
            ['label' => 'Type',      'align' => 'text-center'],
            ['label' => 'Sub Total', 'align' => 'text-left'],
            ['label' => 'Discount',  'align' => 'text-left'],
            ['label' => 'Net Price', 'align' => 'text-left', 'bold' => true],
            ['label' => 'Amount',    'align' => 'text-left', 'bold' => true],
            ['label' => 'Balance',   'align' => 'text-left', 'bold' => true],
            ['label' => 'Method',    'align' => 'text-center'],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 4, 'align' => 'text-right', 'text' => 'Grand Totals:'],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumSubtotal, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumDiscount, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumNet, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumPaid, 2)],
            ['colspan' => 1, 'align' => 'text-left',  'text' => '$' . number_format($sumBalance, 2)],
            ['colspan' => 1, 'text' => ''],
        ],
    ]);
}

$customersList = $pdo->query("SELECT id, name FROM customers " . ($isErp ? "WHERE deleted_at IS NULL " : "") . "ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Sales Payments Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Sales Payment Statement</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openSalesPayPrint(event)" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </a>
            <a href="invoices.php?branch=<?= urlencode($currentBranch) ?>" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="file-text" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Invoices</span>
            </a>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">
        <div class="flex items-center justify-between no-print">
            <button type="button" onclick="document.getElementById('salepay-filter-box').classList.toggle('hidden')"
                    class="w-9 h-9 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shadow-xs transition-colors cursor-pointer"
                    title="Toggle Filters">
                <i data-lucide="filter" class="w-4 h-4"></i>
            </button>
        </div>

        <form method="GET" id="salepay-filter-box" class="<?= $hasFilters ? '' : 'hidden' ?> bg-slate-50 rounded-xl border border-slate-200 p-4 text-xs no-print">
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
                    <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Invoice #, customer..." class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer">Filter</button>
                    <a href="sales_payment_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold">Reset</a>
                </div>
            </div>
        </form>

        <!-- Sales Payments Table matching Screenshot 6 -->
        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse whitespace-nowrap">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-3 text-left border-r border-slate-200">Customer</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Phone</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Type</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Sub Total</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Discount</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Net Price</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Paid Amount</th>
                        <th class="py-2.5 px-3 text-right border-r border-slate-200">Balance</th>
                        <th class="py-2.5 px-3 text-center border-r border-slate-200">Pay Method</th>
                        <th class="py-2.5 px-3 text-left">Seller</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="11" class="py-6 text-center text-slate-400 italic">No sales payment transactions found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2 px-3 text-center font-mono text-slate-600 border-r border-slate-200"><?= htmlspecialchars(date('d/m/Y', strtotime($r['sale_date']))) ?></td>
                                <td class="py-2 px-3 font-bold text-slate-800 border-r border-slate-200"><?= htmlspecialchars($r['customer_name']) ?></td>
                                <td class="py-2 px-3 text-center font-mono text-slate-500 border-r border-slate-200"><?= htmlspecialchars($r['customer_phone'] ?: '—') ?></td>
                                <td class="py-2 px-3 text-center text-slate-600 border-r border-slate-200"><?= htmlspecialchars($r['tx_type']) ?></td>
                                <td class="py-2 px-3 text-right font-mono border-r border-slate-200">$<?= number_format(floatval($r['subtotal']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono text-slate-500 border-r border-slate-200">$<?= number_format(floatval($r['discount']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-blue-600 border-r border-slate-200">$<?= number_format(floatval($r['net_price']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-emerald-600 border-r border-slate-200">$<?= number_format(floatval($r['paid_amount']), 2) ?></td>
                                <td class="py-2 px-3 text-right font-mono font-bold text-red-600 border-r border-slate-200">$<?= number_format(floatval($r['balance']), 2) ?></td>
                                <td class="py-2 px-3 text-center text-slate-600 border-r border-slate-200"><?= htmlspecialchars($r['payment_method']) ?></td>
                                <td class="py-2 px-3 text-slate-600"><?= htmlspecialchars($r['seller_name']) ?></td>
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
                        <td class="py-2.5 px-3 text-right font-mono text-emerald-700 border-r border-slate-300">$<?= number_format($sumPaid, 2) ?></td>
                        <td class="py-2.5 px-3 text-right font-mono text-red-600 border-r border-slate-300">$<?= number_format($sumBalance, 2) ?></td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- Payment Methods Breakdown Box matching Screenshot 6 -->
        <div class="rounded-xl border border-slate-200 p-4 space-y-3">
            <h3 class="text-xs font-black text-slate-800">Payment Methods Breakdown</h3>
            <?php if (empty($methodBreakdown) && $sumBalance <= 0.001): ?>
                <p class="text-xs text-slate-400 italic">No payment method transactions recorded for this filter.</p>
            <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                    <?php foreach ($methodBreakdown as $mb): ?>
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 flex items-center justify-between">
                            <div>
                                <span class="font-bold text-slate-700 block"><?= htmlspecialchars($mb['method_name']) ?></span>
                                <span class="text-[10px] text-slate-400"><?= intval($mb['tx_count']) ?> payments</span>
                            </div>
                            <span class="font-mono font-black text-emerald-600">$<?= number_format(floatval($mb['total_amt']), 2) ?></span>
                        </div>
                    <?php endforeach; ?>
                    <div class="rounded-xl border border-red-200 bg-red-50/50 px-4 py-3 flex items-center justify-between">
                        <div>
                            <span class="font-bold text-red-700 block">Credit / Unpaid Balance</span>
                            <span class="text-[10px] text-red-400">Outstanding receivable</span>
                        </div>
                        <span class="font-mono font-black text-red-600">$<?= number_format($sumBalance, 2) ?></span>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php renderReportFooterStrip($userDisplay); ?>
    </div>
</main>

<script>
function openSalesPayPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('salepay-filter-box');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !(k === 'customer_id' && val === '0')) {
                params.set(k, val);
            }
        }
    }
    params.set('print', '1');
    window.open('sales_payment_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
