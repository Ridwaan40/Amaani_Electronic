<?php
require_once __DIR__ . '/includes/header.php';

$isErp         = defined('DB_NAME') && DB_NAME === 'erp';
$customerId    = intval($_GET['customer_id'] ?? 0);
$searchQuery   = trim($_GET['q'] ?? '');
$deptFilter    = trim($_GET['dept'] ?? 'All Departments');
$invoiceStatus = trim($_GET['inv_status'] ?? 'All Invoices');
$startDate     = trim($_GET['start_date'] ?? '');
$endDate       = trim($_GET['end_date'] ?? '');
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$balCol  = $isErp ? 'current_balance' : 'balance';
$delCond = $isErp ? 'WHERE deleted_at IS NULL' : '';

// Dropdown options
$customerOptions = $pdo->query("
    SELECT id, name, COALESCE(phone, '') AS phone, {$balCol} AS balance
    FROM customers
    {$delCond}
    ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$branchesList = $pdo->query("SELECT name FROM branches ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
if (empty($branchesList)) {
    $branchesList = ['Boorama Branch'];
}

$hasSelection = ($customerId > 0 || $searchQuery !== '');
$invoices = [];
$settlements = [];
$matchedCustomerIds = [];

$totalInvoices    = 0;
$totalProductsQty = 0;
$totalInvoiced    = 0.00;
$invoicePayments  = 0.00;
$invoiceDues      = 0.00;
$debtSettlements  = 0.00;
$netBalanceDue    = 0.00;

if ($hasSelection) {
    if ($isErp) {
        // Resolve matching customer(s)
        if ($customerId > 0) {
            $cStmt = $pdo->prepare("SELECT id, name, phone, current_balance FROM customers WHERE id = ? AND deleted_at IS NULL");
            $cStmt->execute([$customerId]);
            $cRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $kw = '%' . $searchQuery . '%';
            $cStmt = $pdo->prepare("
                SELECT DISTINCT c.id, c.name, c.phone, c.current_balance
                FROM customers c
                LEFT JOIN sales s ON s.customer_id = c.id
                WHERE c.deleted_at IS NULL
                  AND (c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(s.sale_no, '') LIKE ?)
            ");
            $cStmt->execute([$kw, $kw, $kw]);
            $cRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($cRows as $cr) {
            $matchedCustomerIds[] = intval($cr['id']);
            $netBalanceDue += floatval($cr['current_balance']);
        }

        // Fetch sales matching customer(s) or invoice search
        $sWhere = ["s.status != 'cancelled'"];
        $sParams = [];
        if ($customerId > 0) {
            $sWhere[] = "s.customer_id = ?";
            $sParams[] = $customerId;
        } else {
            $kw = '%' . $searchQuery . '%';
            $sWhere[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR s.sale_no LIKE ?)";
            array_push($sParams, $kw, $kw, $kw);
        }
        if ($deptFilter !== 'All Departments' && $deptFilter !== '') {
            $sWhere[] = "b.name = ?";
            $sParams[] = $deptFilter;
        }
        if ($invoiceStatus === 'Paid') {
            $sWhere[] = "s.balance_amount <= 0.001";
        } elseif ($invoiceStatus === 'Partial') {
            $sWhere[] = "s.paid_amount > 0 AND s.balance_amount > 0.001";
        } elseif ($invoiceStatus === 'Unpaid / Due') {
            $sWhere[] = "s.balance_amount > 0.001";
        }
        if ($startDate !== '') {
            $sWhere[] = "s.sale_date >= ?";
            $sParams[] = $startDate;
        }
        if ($endDate !== '') {
            $sWhere[] = "s.sale_date <= ?";
            $sParams[] = $endDate;
        }

        $invStmt = $pdo->prepare("
            SELECT s.id,
                   s.sale_no AS invoice_number,
                   s.sale_date,
                   COALESCE(b.name, 'Boorama Branch') AS branch_name,
                   COALESCE(c.name, 'Walk-In Customer') AS customer_name,
                   COALESCE(c.phone, '') AS customer_phone,
                   s.subtotal,
                   s.discount_amount AS discount,
                   s.net_total,
                   s.paid_amount,
                   s.balance_amount,
                   s.payment_status,
                   COALESCE((
                       SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ')
                       FROM customer_payments cp
                       JOIN payment_methods pm ON pm.id = cp.payment_method_id
                       WHERE cp.sale_id = s.id AND cp.status = 'posted'
                   ), CASE WHEN s.balance_amount > 0 THEN 'Credit' ELSE 'Cash On Hand' END) AS payment_method
            FROM sales s
            LEFT JOIN customers c ON c.id = s.customer_id
            LEFT JOIN branches b ON b.id = s.branch_id
            WHERE " . implode(' AND ', $sWhere) . "
            ORDER BY s.sale_date DESC, s.id DESC
        ");
        $invStmt->execute($sParams);
        $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($invoices)) {
            $saleIds = array_map(static fn($r) => intval($r['id']), $invoices);
            $placeholders = implode(',', array_fill(0, count($saleIds), '?'));
            $itStmt = $pdo->prepare("
                SELECT si.sale_id,
                       COALESCE(p.name, si.description) AS product_name,
                       COALESCE(u.code, 'Pcs') AS unit,
                       si.qty,
                       si.unit_price,
                       si.line_total,
                       si.returned_qty
                FROM sale_items si
                LEFT JOIN products p ON p.id = si.product_id
                LEFT JOIN units u ON u.id = p.unit_id
                WHERE si.sale_id IN ($placeholders)
                ORDER BY si.id ASC
            ");
            $itStmt->execute($saleIds);
            $itemsGrouped = [];
            foreach ($itStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $itemsGrouped[intval($it['sale_id'])][] = $it;
            }
            foreach ($invoices as &$inv) {
                $inv['items'] = $itemsGrouped[intval($inv['id'])] ?? [];
                foreach ($inv['items'] as $it) {
                    $totalProductsQty += floatval($it['qty']) - floatval($it['returned_qty']);
                }
                $totalInvoices++;
                $totalInvoiced   += floatval($inv['net_total']);
                $invoicePayments += floatval($inv['paid_amount']);
                $invoiceDues     += floatval($inv['balance_amount']);
            }
            unset($inv);
        }

        // Debt settlements from customer_payments
        if (!empty($matchedCustomerIds)) {
            $cPh = implode(',', array_fill(0, count($matchedCustomerIds), '?'));
            $pWhere = ["cp.customer_id IN ($cPh)", "cp.status = 'posted'", "cp.direction = 'in'", "cp.purpose IN ('debt_collection', 'repair_deposit')"];
            $pParams = $matchedCustomerIds;
            if ($deptFilter !== 'All Departments' && $deptFilter !== '') {
                $pWhere[] = "b.name = ?";
                $pParams[] = $deptFilter;
            }
            if ($startDate !== '') {
                $pWhere[] = "cp.payment_date >= ?";
                $pParams[] = $startDate;
            }
            if ($endDate !== '') {
                $pWhere[] = "cp.payment_date <= ?";
                $pParams[] = $endDate;
            }
            $payStmt = $pdo->prepare("
                SELECT cp.payment_no,
                       cp.payment_date,
                       cp.purpose,
                       cp.amount,
                       cp.discount_amount,
                       cp.balance_after,
                       cp.reference_no,
                       cp.notes,
                       c.name AS customer_name,
                       COALESCE(pm.name, 'Cash On Hand') AS payment_method,
                       COALESCE(fa.name, '') AS account_name
                FROM customer_payments cp
                LEFT JOIN customers c ON c.id = cp.customer_id
                LEFT JOIN branches b ON b.id = cp.branch_id
                LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
                LEFT JOIN financial_accounts fa ON fa.id = cp.financial_account_id
                WHERE " . implode(' AND ', $pWhere) . "
                ORDER BY cp.payment_date DESC, cp.id DESC
            ");
            $payStmt->execute($pParams);
            $settlements = $payStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($settlements as $st) {
                $debtSettlements += floatval($st['amount']);
            }
        }
    } else {
        $kw = '%' . $searchQuery . '%';
        $cTargetName = '';
        if ($customerId > 0) {
            $cRow = $pdo->prepare("SELECT name, balance FROM customers WHERE id = ?");
            $cRow->execute([$customerId]);
            $cr = $cRow->fetch(PDO::FETCH_ASSOC);
            if ($cr) {
                $cTargetName = $cr['name'];
                $netBalanceDue = floatval($cr['balance']);
            }
        }
        $sWhere = ["1=1"];
        $sParams = [];
        if ($cTargetName !== '') {
            $sWhere[] = "s.customer_name = ?";
            $sParams[] = $cTargetName;
        } else {
            $sWhere[] = "(s.customer_name LIKE ? OR s.phone LIKE ? OR s.invoice_number LIKE ?)";
            array_push($sParams, $kw, $kw, $kw);
        }
        if ($startDate !== '') {
            $sWhere[] = "s.sale_date >= ?";
            $sParams[] = $startDate;
        }
        if ($endDate !== '') {
            $sWhere[] = "s.sale_date <= ?";
            $sParams[] = $endDate;
        }
        $invStmt = $pdo->prepare("SELECT id, invoice_number, sale_date, branch AS branch_name, customer_name, phone AS customer_phone, subtotal, discount, total_sale AS net_total, paid_amount, GREATEST(0, total_sale - paid_amount) AS balance_amount, status AS payment_status, payment_method FROM sales s WHERE " . implode(' AND ', $sWhere) . " ORDER BY s.sale_date DESC, s.id DESC");
        $invStmt->execute($sParams);
        $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($invoices as &$inv) {
            $it = $pdo->prepare("SELECT product_name, unit, qty, unit_price, total_price AS line_total, 0 AS returned_qty FROM sale_items WHERE sale_id = ?");
            $it->execute([intval($inv['id'])]);
            $inv['items'] = $it->fetchAll(PDO::FETCH_ASSOC);
            $totalInvoices++;
            $totalInvoiced   += floatval($inv['net_total']);
            $invoicePayments += floatval($inv['paid_amount']);
            $invoiceDues     += floatval($inv['balance_amount']);
            foreach ($inv['items'] as $ii) {
                $totalProductsQty += floatval($ii['qty']);
            }
        }
        unset($inv);
    }
}

// Export Excel CSV
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="customer_history_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Invoice #', 'Date', 'Customer', 'Branch', 'Product', 'Qty', 'Unit Price', 'Line Total', 'Invoice Total', 'Paid', 'Balance']);
    foreach ($invoices as $inv) {
        if (empty($inv['items'])) {
            fputcsv($out, [$inv['invoice_number'], $inv['sale_date'], $inv['customer_name'], $inv['branch_name'], '', 0, 0, 0, $inv['net_total'], $inv['paid_amount'], $inv['balance_amount']]);
        } else {
            foreach ($inv['items'] as $it) {
                fputcsv($out, [$inv['invoice_number'], $inv['sale_date'], $inv['customer_name'], $inv['branch_name'], $it['product_name'], $it['qty'], $it['unit_price'], $it['line_total'], $inv['net_total'], $inv['paid_amount'], $inv['balance_amount']]);
            }
        }
    }
    fclose($out);
    exit;
}

require_once __DIR__ . '/includes/sidebar.php';

$exportUrl = 'customer_history_report.php?' . http_build_query(array_filter([
    'branch'      => $currentBranch,
    'customer_id' => $customerId ?: null,
    'q'           => $searchQuery !== '' ? $searchQuery : null,
    'dept'        => $deptFilter !== 'All Departments' ? $deptFilter : null,
    'inv_status'  => $invoiceStatus !== 'All Invoices' ? $invoiceStatus : null,
    'start_date'  => $startDate !== '' ? $startDate : null,
    'end_date'    => $endDate !== '' ? $endDate : null,
    'export'      => 'csv',
]));
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Heading matching Screenshot 1 -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Customer History Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Detailed Sales, Products Taken, Payments Made &amp; Dues per Invoice</p>
        </div>
        <a href="customer_balance_report.php?branch=<?= urlencode($currentBranch) ?>"
           class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
            <i data-lucide="wallet" class="w-3.5 h-3.5 text-slate-500"></i>
            <span>Customer Balances</span>
        </a>
    </div>

    <!-- Filter Card matching Screenshot 1 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-4 no-print">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-100">
            <div class="flex items-center gap-2 text-xs font-black text-[#c00000]">
                <i data-lucide="sliders-horizontal" class="w-4 h-4"></i>
                <span>Customer History &amp; Sales Statement Filter</span>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                <a href="customer_history_report.php?branch=<?= urlencode($currentBranch) ?>"
                   class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold flex items-center gap-1">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                    <span>Reset</span>
                </a>
                <button type="button" onclick="window.print()"
                        class="px-3 py-1.5 rounded-lg border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold flex items-center gap-1 cursor-pointer">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print</span>
                </button>
                <a href="<?= htmlspecialchars($exportUrl) ?>"
                   class="px-3 py-1.5 rounded-lg border border-emerald-600/30 bg-white hover:bg-emerald-50 text-emerald-700 font-bold flex items-center gap-1">
                    <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                    <span>Excel</span>
                </a>
                <button type="button" onclick="window.print()"
                        class="px-3 py-1.5 rounded-lg border border-red-200 bg-red-50 hover:bg-red-100 text-red-700 font-bold flex items-center gap-1 cursor-pointer">
                    <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                    <span>PDF</span>
                </button>
            </div>
        </div>

        <form method="GET" class="space-y-3 text-xs">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">

            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                <div class="md:col-span-5">
                    <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1.5">
                        <i data-lucide="users" class="w-3.5 h-3.5 text-blue-600"></i>
                        <span>Select Customer From List</span>
                    </label>
                    <select name="customer_id" class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium text-slate-700">
                        <option value="0">-- Choose Customer --</option>
                        <?php foreach ($customerOptions as $co): ?>
                            <option value="<?= intval($co['id']) ?>" <?= $customerId === intval($co['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($co['name']) ?><?= $co['phone'] !== '' ? ' (' . htmlspecialchars($co['phone']) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="md:col-span-1 flex items-center justify-center pb-2">
                    <span class="px-2 py-0.5 rounded bg-slate-100 border border-slate-200 text-[10px] font-black text-slate-500">OR</span>
                </div>

                <div class="md:col-span-4">
                    <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1.5">
                        <i data-lucide="search" class="w-3.5 h-3.5 text-blue-600"></i>
                        <span>Search Name / Phone / Invoice #</span>
                    </label>
                    <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search customer name, phone..."
                           class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium">
                </div>

                <div class="md:col-span-2">
                    <button type="submit" class="w-full py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs shadow-xs flex items-center justify-center gap-1.5 cursor-pointer">
                        <i data-lucide="search" class="w-3.5 h-3.5"></i>
                        <span>Search</span>
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-2 border-t border-slate-100">
                <div>
                    <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1">
                        <i data-lucide="building-2" class="w-3 h-3 text-slate-500"></i>
                        <span>Department</span>
                    </label>
                    <select name="dept" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium">
                        <option value="All Departments">All Departments</option>
                        <?php foreach ($branchesList as $bn): ?>
                            <option value="<?= htmlspecialchars($bn) ?>" <?= $deptFilter === $bn ? 'selected' : '' ?>><?= htmlspecialchars($bn) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1">
                        <i data-lucide="tag" class="w-3 h-3 text-amber-500"></i>
                        <span>Invoice Status</span>
                    </label>
                    <select name="inv_status" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium">
                        <?php foreach (['All Invoices', 'Paid', 'Partial', 'Unpaid / Due'] as $ist): ?>
                            <option value="<?= $ist ?>" <?= $invoiceStatus === $ist ? 'selected' : '' ?>><?= $ist ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1">
                        <i data-lucide="calendar" class="w-3 h-3 text-slate-500"></i>
                        <span>Start Date</span>
                    </label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                </div>
                <div>
                    <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1">
                        <i data-lucide="calendar" class="w-3 h-3 text-slate-500"></i>
                        <span>End Date</span>
                    </label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                </div>
            </div>
        </form>
    </div>

    <!-- 6 KPI Summary Cards matching Screenshot 1 -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Total Invoices</span>
            <span class="text-xl font-black text-blue-600 mt-1 block"><?= number_format($totalInvoices) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5"><?= number_format($totalProductsQty) ?> Products Taken</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Total Invoiced</span>
            <span class="text-xl font-black text-slate-800 mt-1 block">$<?= number_format($totalInvoiced, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Gross Sales Value</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Invoice Payments</span>
            <span class="text-xl font-black text-emerald-600 mt-1 block">$<?= number_format($invoicePayments, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Paid at Sale</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Invoice Dues</span>
            <span class="text-xl font-black text-red-600 mt-1 block">$<?= number_format($invoiceDues, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Unpaid on Invoices</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Debt Settlements</span>
            <span class="text-xl font-black text-cyan-600 mt-1 block">$<?= number_format($debtSettlements, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Account Payments</span>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
            <span class="text-[10px] font-black uppercase text-slate-500 tracking-wider block">Net Balance Due</span>
            <span class="text-xl font-black text-red-600 mt-1 block">$<?= number_format($netBalanceDue, 2) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Active Customer Debt</span>
        </div>
    </div>

    <!-- Tabs Container matching Screenshot 1 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="px-5 pt-3 border-b border-slate-200 flex items-center gap-6 text-xs">
            <button type="button" id="tab-btn-invoices" onclick="switchHistoryTab('invoices')"
                    class="pb-3 border-b-2 border-[#c00000] text-[#c00000] font-black flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                <span>Sales Invoices &amp; Products Taken (<?= count($invoices) ?>)</span>
            </button>
            <button type="button" id="tab-btn-settlements" onclick="switchHistoryTab('settlements')"
                    class="pb-3 border-b-2 border-transparent text-slate-500 hover:text-slate-700 font-bold flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="receipt" class="w-3.5 h-3.5"></i>
                <span>Account Debt Settlements (<?= count($settlements) ?>)</span>
            </button>
        </div>

        <!-- Tab 1: Invoices & Products Taken -->
        <div id="tab-panel-invoices" class="p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-xs font-black text-slate-800 flex items-center gap-1.5">
                    <i data-lucide="shopping-bag" class="w-4 h-4 text-blue-600"></i>
                    <span>Invoices &amp; Products Taken</span>
                </h3>
                <span class="text-[10px] text-slate-400 font-medium">Each invoice is displayed as its own table</span>
            </div>

            <?php if (!$hasSelection): ?>
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-6 text-center text-xs text-slate-500 font-medium">
                    <i data-lucide="search" class="w-4 h-4 inline-block mr-1 text-slate-400"></i>
                    Please select a customer from the dropdown or search by name / phone to view history.
                </div>
            <?php elseif (empty($invoices)): ?>
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-6 text-center text-xs text-slate-400 italic">
                    No sales invoices matched the selected customer or filters.
                </div>
            <?php else: ?>
                <?php foreach ($invoices as $inv): ?>
                    <div class="border border-slate-200 rounded-xl overflow-hidden">
                        <div class="bg-slate-50 px-4 py-2.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="font-black text-[#c00000] font-mono"><?= htmlspecialchars($inv['invoice_number']) ?></span>
                                <span class="text-slate-500 font-mono"><?= htmlspecialchars($inv['sale_date']) ?></span>
                                <span class="font-bold text-slate-700"><?= htmlspecialchars($inv['customer_name']) ?></span>
                                <span class="px-2 py-0.5 rounded bg-slate-200/70 text-slate-600 text-[10px] font-bold"><?= htmlspecialchars($inv['branch_name']) ?></span>
                            </div>
                            <div class="flex flex-wrap items-center gap-3 font-mono text-[11px]">
                                <span>Total: <strong class="text-slate-900">$<?= number_format(floatval($inv['net_total']), 2) ?></strong></span>
                                <span>Paid: <strong class="text-emerald-600">$<?= number_format(floatval($inv['paid_amount']), 2) ?></strong></span>
                                <span>Due: <strong class="<?= floatval($inv['balance_amount']) > 0.001 ? 'text-red-600' : 'text-slate-500' ?>">$<?= number_format(floatval($inv['balance_amount']), 2) ?></strong></span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= floatval($inv['balance_amount']) <= 0.001 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' ?>">
                                    <?= htmlspecialchars(ucfirst($inv['payment_status'])) ?>
                                </span>
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-xs border-collapse">
                                <thead class="bg-white text-slate-500 font-black text-[10px] uppercase border-b border-slate-100">
                                    <tr>
                                        <th class="py-2 px-4 text-left">Product</th>
                                        <th class="py-2 px-4 text-center">Unit</th>
                                        <th class="py-2 px-4 text-right">Qty</th>
                                        <th class="py-2 px-4 text-right">Returned</th>
                                        <th class="py-2 px-4 text-right">Unit Price</th>
                                        <th class="py-2 px-4 text-right">Line Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <?php foreach ($inv['items'] as $it): ?>
                                        <tr>
                                            <td class="py-2 px-4 font-bold text-slate-800"><?= htmlspecialchars($it['product_name']) ?></td>
                                            <td class="py-2 px-4 text-center text-slate-500"><?= htmlspecialchars($it['unit']) ?></td>
                                            <td class="py-2 px-4 text-right font-bold"><?= number_format(floatval($it['qty']), 2) ?></td>
                                            <td class="py-2 px-4 text-right text-red-500"><?= number_format(floatval($it['returned_qty']), 2) ?></td>
                                            <td class="py-2 px-4 text-right font-mono">$<?= number_format(floatval($it['unit_price']), 2) ?></td>
                                            <td class="py-2 px-4 text-right font-mono font-bold text-slate-900">$<?= number_format(floatval($it['line_total']), 2) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Tab 2: Account Debt Settlements -->
        <div id="tab-panel-settlements" class="p-5 space-y-4 hidden">
            <h3 class="text-xs font-black text-slate-800">Account Debt Settlements &amp; Repair Deposits</h3>
            <div class="overflow-x-auto border border-slate-200 rounded-lg">
                <table class="w-full text-xs border-collapse">
                    <thead class="bg-slate-50 text-[#c00000] font-black text-[10px] uppercase border-b border-slate-200">
                        <tr>
                            <th class="py-2.5 px-4 text-left">Date</th>
                            <th class="py-2.5 px-4 text-left">Receipt #</th>
                            <th class="py-2.5 px-4 text-left">Customer</th>
                            <th class="py-2.5 px-4 text-left">Method</th>
                            <th class="py-2.5 px-4 text-right">Amount</th>
                            <th class="py-2.5 px-4 text-right">Discount</th>
                            <th class="py-2.5 px-4 text-right">Balance After</th>
                            <th class="py-2.5 px-4 text-left">Notes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($settlements)): ?>
                            <tr>
                                <td colspan="8" class="py-6 text-center text-slate-400 italic">No account debt settlement payments found.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($settlements as $st): ?>
                                <tr class="hover:bg-slate-50/70">
                                    <td class="py-2.5 px-4 font-mono text-slate-500"><?= htmlspecialchars($st['payment_date']) ?></td>
                                    <td class="py-2.5 px-4 font-mono font-bold text-slate-800"><?= htmlspecialchars($st['payment_no']) ?></td>
                                    <td class="py-2.5 px-4 font-bold text-slate-700"><?= htmlspecialchars($st['customer_name']) ?></td>
                                    <td class="py-2.5 px-4 text-slate-600"><?= htmlspecialchars($st['payment_method']) ?></td>
                                    <td class="py-2.5 px-4 text-right font-mono font-bold text-emerald-600">$<?= number_format(floatval($st['amount']), 2) ?></td>
                                    <td class="py-2.5 px-4 text-right font-mono text-slate-500">$<?= number_format(floatval($st['discount_amount']), 2) ?></td>
                                    <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800">$<?= number_format(floatval($st['balance_after']), 2) ?></td>
                                    <td class="py-2.5 px-4 text-slate-500"><?= htmlspecialchars($st['notes'] ?: '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<script>
function switchHistoryTab(tab) {
    const invBtn = document.getElementById('tab-btn-invoices');
    const setBtn = document.getElementById('tab-btn-settlements');
    const invPanel = document.getElementById('tab-panel-invoices');
    const setPanel = document.getElementById('tab-panel-settlements');
    if (tab === 'settlements') {
        invPanel.classList.add('hidden');
        setPanel.classList.remove('hidden');
        invBtn.className = 'pb-3 border-b-2 border-transparent text-slate-500 hover:text-slate-700 font-bold flex items-center gap-1.5 cursor-pointer';
        setBtn.className = 'pb-3 border-b-2 border-[#c00000] text-[#c00000] font-black flex items-center gap-1.5 cursor-pointer';
    } else {
        setPanel.classList.add('hidden');
        invPanel.classList.remove('hidden');
        setBtn.className = 'pb-3 border-b-2 border-transparent text-slate-500 hover:text-slate-700 font-bold flex items-center gap-1.5 cursor-pointer';
        invBtn.className = 'pb-3 border-b-2 border-[#c00000] text-[#c00000] font-black flex items-center gap-1.5 cursor-pointer';
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
