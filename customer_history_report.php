<?php
$isCsvExport = (($_GET['export'] ?? '') === 'csv');
if ($isCsvExport) {
    require_once __DIR__ . '/backend/bootstrap.php';
    ErpSecurity::startSession();
    if (!isset($_SESSION['user'])) {
        header('Location: login.php');
        exit;
    }
    ErpAuth::requireUser();
    require_once __DIR__ . '/config/db.php';
    $pdo = getDB();
} else {
    require_once __DIR__ . '/includes/header.php';
}
require_once __DIR__ . '/includes/customer_history_data.php';

$data = loadCustomerHistoryData($pdo, $_GET, $isCsvExport);
$isErp                = $data['isErp'];
$customerId           = $data['customerId'];
$searchQuery          = $data['searchQuery'];
$deptFilter           = $data['deptFilter'];
$invoiceStatus        = $data['invoiceStatus'];
$startDate            = $data['startDate'];
$endDate              = $data['endDate'];
$customerOptions      = $data['customerOptions'];
$branchesList         = $data['branchesList'];
$hasSelection         = $data['hasSelection'];
$invoices             = $data['invoices'];
$settlements          = $data['settlements'];
$totalInvoices        = $data['totalInvoices'];
$totalSettlements     = $data['totalSettlements'];
$totalProductsQty     = $data['totalProductsQty'];
$totalInvoiced        = $data['totalInvoiced'];
$invoicePayments      = $data['invoicePayments'];
$invoiceDues          = $data['invoiceDues'];
$debtSettlements      = $data['debtSettlements'];
$netBalanceDue        = $data['netBalanceDue'];
$selectedCustomerInfo = $data['selectedCustomerInfo'];

// Export Excel CSV
if ($isCsvExport) {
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

$baseQueryParams = array_filter([
    'branch'      => $currentBranch,
    'customer_id' => $customerId ?: null,
    'q'           => $searchQuery !== '' ? $searchQuery : null,
    'dept'        => $deptFilter !== 'All Departments' ? $deptFilter : null,
    'inv_status'  => $invoiceStatus !== 'All Invoices' ? $invoiceStatus : null,
    'start_date'  => $startDate !== '' ? $startDate : null,
    'end_date'    => $endDate !== '' ? $endDate : null,
]);
$exportUrl = 'customer_history_report.php?' . http_build_query($baseQueryParams + ['export' => 'csv']);
$printUrl  = 'customer_history_print.php?' . http_build_query($baseQueryParams);
$pdfUrl    = 'customer_history_print.php?' . http_build_query($baseQueryParams + ['autoprint' => '1']);
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');
?>

<style>
@page {
    size: A4 portrait;
    margin: 10mm;
}
@media print {
    #main-sidebar,
    header,
    .no-print,
    .screen-only {
        display: none !important;
    }
    html, body {
        background: #ffffff !important;
        zoom: 1 !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    main {
        padding: 0 !important;
        margin: 0 !important;
    }
    .print-statement {
        display: block !important;
        width: 100% !important;
        color: #0f172a !important;
    }
}
</style>

<main class="flex-1 min-w-0 space-y-4">
<div class="screen-only space-y-4">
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
                <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank"
                   class="px-3 py-1.5 rounded-lg border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold flex items-center gap-1">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print</span>
                </a>
                <a href="<?= htmlspecialchars($exportUrl) ?>"
                   class="px-3 py-1.5 rounded-lg border border-emerald-600/30 bg-white hover:bg-emerald-50 text-emerald-700 font-bold flex items-center gap-1">
                    <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                    <span>Excel</span>
                </a>
                <a href="<?= htmlspecialchars($pdfUrl) ?>" target="_blank"
                   class="px-3 py-1.5 rounded-lg border border-red-200 bg-red-50 hover:bg-red-100 text-red-700 font-bold flex items-center gap-1">
                    <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                    <span>PDF</span>
                </a>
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
                <span>Sales Invoices &amp; Products Taken (<?= $totalInvoices ?>)</span>
            </button>
            <button type="button" id="tab-btn-settlements" onclick="switchHistoryTab('settlements')"
                    class="pb-3 border-b-2 border-transparent text-slate-500 hover:text-slate-700 font-bold flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="receipt" class="w-3.5 h-3.5"></i>
                <span>Account Debt Settlements (<?= $totalSettlements ?>)</span>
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
            <?php elseif ($totalInvoices === 0): ?>
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-6 text-center text-xs text-slate-400 italic">
                    No sales invoices matched the selected customer or filters.
                </div>
            <?php else: ?>
                <div id="customer-history-invoices-list" class="space-y-4"></div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <span id="customer-history-invoices-info" class="text-slate-500 font-medium"></span>
                    <button type="button" id="customer-history-invoices-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more invoices</button>
                </div>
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
                    <tbody id="customer-history-settlements-tbody" class="divide-y divide-slate-100">
                        <?php if ($totalSettlements === 0): ?>
                            <tr>
                                <td colspan="8" class="py-6 text-center text-slate-400 italic">No account debt settlement payments found.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                <span id="customer-history-settlements-info" class="text-slate-500 font-medium"></span>
                <button type="button" id="customer-history-settlements-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more settlements</button>
            </div>
        </div>
    </div>
</div>

<!-- ═════════════ DEDICATED PRINTABLE A4 STATEMENT ═════════════ -->
<div class="print-statement hidden bg-white text-slate-900 text-[11px] leading-snug space-y-4">
    <!-- Statement Header -->
    <div class="text-center space-y-1 pb-2.5 border-b-2 border-[#c00000]">
        <h1 class="text-xl font-black text-[#c00000] tracking-wide uppercase">AMAANI ELECTRONICS</h1>
        <p class="text-[11px] italic text-slate-600">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
        <p class="text-[10px] font-semibold text-slate-700">
            <span class="text-amber-500">&#9742;</span> Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
            <span class="text-emerald-600 font-bold">ZAAD: 509900</span> &nbsp;|&nbsp;
            <span class="text-amber-600 font-bold">eDahab: 721118</span>
        </p>
    </div>

    <div class="text-center">
        <h2 class="text-sm font-black text-[#c00000] uppercase tracking-wider">CUSTOMER HISTORY &amp; SALES INVOICE STATEMENT</h2>
    </div>

    <!-- Customer Details Box -->
    <div class="border border-[#c00000]/70 rounded-lg px-4 py-2.5 flex items-start justify-between gap-4">
        <div class="space-y-1">
            <p class="text-xs"><span class="font-bold">Customer Name:</span> <?= htmlspecialchars($selectedCustomerInfo['name']) ?></p>
            <p class="text-[11px] text-slate-700">
                <span class="font-bold">Phone:</span> <?= htmlspecialchars($selectedCustomerInfo['phone']) ?>
                &nbsp;|&nbsp;
                <span class="font-bold">Address:</span> <?= htmlspecialchars($selectedCustomerInfo['address']) ?>
            </p>
        </div>
        <div class="text-right space-y-1">
            <p class="text-xs">
                <span class="font-bold">Current Outstanding Balance:</span>
                <span class="font-black text-[#c00000]">$<?= number_format($netBalanceDue, 2) ?></span>
            </p>
            <p class="text-[11px] text-slate-600">
                <span class="font-bold text-slate-800">Report Generated:</span> <?= date('d M Y, h:i A') ?>
            </p>
        </div>
    </div>

    <!-- 6-Column Bordered Summary Bar -->
    <table class="w-full border-collapse border border-black text-center text-[11px]">
        <thead>
            <tr class="font-black bg-white border-b border-black">
                <th class="py-1.5 px-2 border-r border-black">Total Invoices</th>
                <th class="py-1.5 px-2 border-r border-black">Total Invoiced</th>
                <th class="py-1.5 px-2 border-r border-black">Total Payment Made</th>
                <th class="py-1.5 px-2 border-r border-black">Total Invoice Due</th>
                <th class="py-1.5 px-2 border-r border-black">Debt Settlements</th>
                <th class="py-1.5 px-2">Net Balance Due</th>
            </tr>
        </thead>
        <tbody>
            <tr class="font-black">
                <td class="py-1.5 px-2 border-r border-black"><?= number_format($totalInvoices) ?></td>
                <td class="py-1.5 px-2 border-r border-black">$<?= number_format($totalInvoiced, 2) ?></td>
                <td class="py-1.5 px-2 border-r border-black">$<?= number_format($invoicePayments, 2) ?></td>
                <td class="py-1.5 px-2 border-r border-black">$<?= number_format($invoiceDues, 2) ?></td>
                <td class="py-1.5 px-2 border-r border-black">$<?= number_format($debtSettlements, 2) ?></td>
                <td class="py-1.5 px-2">$<?= number_format($netBalanceDue, 2) ?></td>
            </tr>
        </tbody>
    </table>

    <!-- Section 1: Detailed Invoices & Products Taken -->
    <div class="space-y-2.5 pt-1">
        <h3 class="text-xs font-black text-[#c00000]">Detailed Invoices &amp; Products Taken</h3>

        <?php if ($totalInvoices === 0): ?>
            <div class="border border-slate-300 rounded px-3 py-3 text-center text-slate-500 italic">
                No sales invoices recorded for the selected criteria.
            </div>
        <?php elseif (empty($invoices)): ?>
            <div class="border border-slate-300 rounded px-3 py-3 text-center text-slate-500 italic">
                Use the Print or PDF action above to generate the complete statement.
            </div>
        <?php else: ?>
            <?php foreach ($invoices as $inv):
                $invNet   = floatval($inv['net_total']);
                $invPaid  = floatval($inv['paid_amount']);
                $invDue   = floatval($inv['balance_amount']);
                $itemCnt  = count($inv['items']);
                $dtFmt    = !empty($inv['sale_datetime']) ? date('Y-m-d H:i', strtotime($inv['sale_datetime'])) : $inv['sale_date'];
                $stUpper  = ($invDue <= 0.001) ? 'PAID' : (($invPaid > 0) ? 'PARTIAL' : 'DUE');
            ?>
                <div class="space-y-1" style="page-break-inside: avoid;">
                    <div class="border border-red-300 bg-red-50/40 px-3 py-1.5 flex items-center justify-between text-[11px]">
                        <div>
                            <span class="font-black text-[#c00000]">Invoice Number: <?= htmlspecialchars($inv['invoice_number']) ?></span>
                            <span class="mx-2 text-slate-400">|</span>
                            <span><strong class="text-slate-700">Date:</strong> <?= htmlspecialchars($dtFmt) ?></span>
                        </div>
                        <div>
                            <span><strong class="text-slate-700">Seller:</strong> <?= htmlspecialchars($inv['seller_name'] ?? 'Admin') ?></span>
                            <span class="mx-2 text-slate-400">|</span>
                            <span class="font-black <?= $invDue <= 0.001 ? 'text-emerald-700' : 'text-[#c00000]' ?>">Status: <?= $stUpper ?></span>
                        </div>
                    </div>

                    <table class="w-full border-collapse border border-black text-[11px]">
                        <thead>
                            <tr class="font-black bg-white border-b border-black">
                                <th class="py-1.5 px-2.5 text-center border-r border-black">Product Name</th>
                                <th class="py-1.5 px-2.5 text-center border-r border-black w-20">Quantity</th>
                                <th class="py-1.5 px-2.5 text-center border-r border-black w-24">Price</th>
                                <th class="py-1.5 px-2.5 text-center border-r border-black w-24">Total</th>
                                <th class="py-1.5 px-2.5 text-center border-r border-black w-24">Payment</th>
                                <th class="py-1.5 px-2.5 text-center w-24">Due</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($inv['items'])): ?>
                                <tr class="border-b border-black">
                                    <td colspan="6" class="py-1.5 px-2.5 text-center text-slate-500 italic">No itemized lines recorded.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($inv['items'] as $idx => $it):
                                    $rowTotal = floatval($it['line_total']);
                                    if ($itemCnt === 1) {
                                        $rowPay = '$' . number_format($invPaid, 2);
                                        $rowDue = '$' . number_format($invDue, 2);
                                    } else {
                                        $rowPay = ($invNet > 0) ? '$' . number_format($invPaid * ($rowTotal / $invNet), 2) : '$0.00';
                                        $rowDue = ($invNet > 0) ? '$' . number_format($invDue * ($rowTotal / $invNet), 2) : '$0.00';
                                    }
                                ?>
                                    <tr class="border-b border-black">
                                        <td class="py-1.5 px-2.5 border-r border-black"><?= htmlspecialchars($it['product_name']) ?></td>
                                        <td class="py-1.5 px-2.5 text-center border-r border-black"><?= rtrim(rtrim(number_format(floatval($it['qty']), 2, '.', ''), '0'), '.') ?></td>
                                        <td class="py-1.5 px-2.5 text-right border-r border-black">$<?= number_format(floatval($it['unit_price']), 2) ?></td>
                                        <td class="py-1.5 px-2.5 text-right font-bold border-r border-black">$<?= number_format($rowTotal, 2) ?></td>
                                        <td class="py-1.5 px-2.5 text-right font-bold border-r border-black"><?= $rowPay ?></td>
                                        <td class="py-1.5 px-2.5 text-right font-bold"><?= $rowDue ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <tr class="bg-slate-100 font-black">
                                <td colspan="3" class="py-1.5 px-2.5 text-right border-r border-black">Invoice Total:</td>
                                <td class="py-1.5 px-2.5 text-right border-r border-black">$<?= number_format($invNet, 2) ?></td>
                                <td class="py-1.5 px-2.5 text-right border-r border-black">$<?= number_format($invPaid, 2) ?></td>
                                <td class="py-1.5 px-2.5 text-right">$<?= number_format($invDue, 2) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>

            <!-- Grand Totals Bar -->
            <table class="w-full border-collapse border border-black text-[11px] mt-2">
                <tr class="font-black bg-white">
                    <td class="py-1.5 px-3 text-right border-r border-black">Grand Totals (All Invoices):</td>
                    <td class="py-1.5 px-2.5 text-right border-r border-black w-24">$<?= number_format($totalInvoiced, 2) ?></td>
                    <td class="py-1.5 px-2.5 text-right border-r border-black w-24">$<?= number_format($invoicePayments, 2) ?></td>
                    <td class="py-1.5 px-2.5 text-right w-24">$<?= number_format($invoiceDues, 2) ?></td>
                </tr>
            </table>
        <?php endif; ?>
    </div>

    <!-- Section 2: Account Debt Settlements / Credit Clearance Payments -->
    <div class="space-y-2 pt-2" style="page-break-inside: avoid;">
        <h3 class="text-xs font-black text-[#c00000]">Account Debt Settlements / Credit Clearance Payments</h3>
        <table class="w-full border-collapse border border-black text-[11px]">
            <thead>
                <tr class="font-black bg-white border-b border-black">
                    <th class="py-1.5 px-2 text-left border-r border-black">Receipt #</th>
                    <th class="py-1.5 px-2 text-center border-r border-black">Date</th>
                    <th class="py-1.5 px-2 text-left border-r border-black">Payment Method</th>
                    <th class="py-1.5 px-2 text-right border-r border-black">Previous Balance</th>
                    <th class="py-1.5 px-2 text-right border-r border-black">Amount Paid</th>
                    <th class="py-1.5 px-2 text-right border-r border-black">Balance After</th>
                    <th class="py-1.5 px-2 text-left">Received By</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($totalSettlements === 0): ?>
                    <tr>
                        <td colspan="7" class="py-3 px-2 text-center text-slate-500 italic">No account debt settlements recorded.</td>
                    </tr>
                <?php elseif (empty($settlements)): ?>
                    <tr>
                        <td colspan="7" class="py-3 px-2 text-center text-slate-500 italic">Use the Print or PDF action above to include the complete settlement history.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($settlements as $st): ?>
                        <tr class="border-b border-black last:border-b-0">
                            <td class="py-1.5 px-2 font-semibold border-r border-black"><?= htmlspecialchars($st['payment_no']) ?></td>
                            <td class="py-1.5 px-2 text-center border-r border-black"><?= htmlspecialchars($st['payment_date']) ?></td>
                            <td class="py-1.5 px-2 border-r border-black"><?= htmlspecialchars($st['payment_method']) ?></td>
                            <td class="py-1.5 px-2 text-right border-r border-black">$<?= number_format(floatval($st['previous_balance'] ?? 0), 2) ?></td>
                            <td class="py-1.5 px-2 text-right font-bold border-r border-black">$<?= number_format(floatval($st['amount']), 2) ?></td>
                            <td class="py-1.5 px-2 text-right font-bold border-r border-black">$<?= number_format(floatval($st['balance_after']), 2) ?></td>
                            <td class="py-1.5 px-2"><?= htmlspecialchars($st['received_by'] ?? 'Admin') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Bottom Statement Footer -->
    <div class="pt-3 border-t border-slate-300 flex items-center justify-between text-[9px] text-slate-500">
        <div>
            <span class="font-black text-[#c00000]">AMAANI ELECTRONICS</span>
            &bull; <span class="italic">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</span>
            <div class="mt-0.5 text-slate-600 font-semibold">
                Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="text-emerald-600 font-bold">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="text-amber-600 font-bold">eDahab: 721118</span>
            </div>
        </div>
        <div class="text-right">
            Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
        </div>
    </div>
</div>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function escapeCustomerHistoryValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderCustomerHistoryInvoice(invoice) {
    const balance = Number(invoice.balance_amount || 0);
    const statusClass = balance <= 0.001 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700';
    const items = Array.isArray(invoice.items) ? invoice.items : [];
    const itemRows = items.length
        ? items.map((item) => `
            <tr>
                <td class="py-2 px-4 font-bold text-slate-800">${escapeCustomerHistoryValue(item.product_name)}</td>
                <td class="py-2 px-4 text-center text-slate-500">${escapeCustomerHistoryValue(item.unit)}</td>
                <td class="py-2 px-4 text-right font-bold">${Number(item.qty || 0).toFixed(2)}</td>
                <td class="py-2 px-4 text-right text-red-500">${Number(item.returned_qty || 0).toFixed(2)}</td>
                <td class="py-2 px-4 text-right font-mono">$${Number(item.unit_price || 0).toFixed(2)}</td>
                <td class="py-2 px-4 text-right font-mono font-bold text-slate-900">$${Number(item.line_total || 0).toFixed(2)}</td>
            </tr>`).join('')
        : '<tr><td colspan="6" class="py-4 text-center text-slate-400 italic">No itemized lines recorded.</td></tr>';
    const card = document.createElement('div');
    card.className = 'border border-slate-200 rounded-xl overflow-hidden';
    card.innerHTML = `
        <div class="bg-slate-50 px-4 py-2.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
            <div class="flex flex-wrap items-center gap-3">
                <span class="font-black text-[#c00000] font-mono">${escapeCustomerHistoryValue(invoice.invoice_number)}</span>
                <span class="text-slate-500 font-mono">${escapeCustomerHistoryValue(invoice.sale_date)}</span>
                <span class="font-bold text-slate-700">${escapeCustomerHistoryValue(invoice.customer_name)}</span>
                <span class="px-2 py-0.5 rounded bg-slate-200/70 text-slate-600 text-[10px] font-bold">${escapeCustomerHistoryValue(invoice.branch_name)}</span>
            </div>
            <div class="flex flex-wrap items-center gap-3 font-mono text-[11px]">
                <span>Total: <strong class="text-slate-900">$${Number(invoice.net_total || 0).toFixed(2)}</strong></span>
                <span>Paid: <strong class="text-emerald-600">$${Number(invoice.paid_amount || 0).toFixed(2)}</strong></span>
                <span>Due: <strong class="${balance > 0.001 ? 'text-red-600' : 'text-slate-500'}">$${balance.toFixed(2)}</strong></span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold ${statusClass}">${escapeCustomerHistoryValue(String(invoice.payment_status || '').charAt(0).toUpperCase() + String(invoice.payment_status || '').slice(1))}</span>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-xs border-collapse">
                <thead class="bg-white text-slate-500 font-black text-[10px] uppercase border-b border-slate-100">
                    <tr><th class="py-2 px-4 text-left">Product</th><th class="py-2 px-4 text-center">Unit</th><th class="py-2 px-4 text-right">Qty</th><th class="py-2 px-4 text-right">Returned</th><th class="py-2 px-4 text-right">Unit Price</th><th class="py-2 px-4 text-right">Line Total</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">${itemRows}</tbody>
            </table>
        </div>`;
    return card;
}

function renderCustomerHistorySettlement(settlement) {
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50/70';
    row.innerHTML = `
        <td class="py-2.5 px-4 font-mono text-slate-500">${escapeCustomerHistoryValue(settlement.payment_date)}</td>
        <td class="py-2.5 px-4 font-mono font-bold text-slate-800">${escapeCustomerHistoryValue(settlement.payment_no)}</td>
        <td class="py-2.5 px-4 font-bold text-slate-700">${escapeCustomerHistoryValue(settlement.customer_name)}</td>
        <td class="py-2.5 px-4 text-slate-600">${escapeCustomerHistoryValue(settlement.payment_method)}</td>
        <td class="py-2.5 px-4 text-right font-mono font-bold text-emerald-600">$${Number(settlement.amount || 0).toFixed(2)}</td>
        <td class="py-2.5 px-4 text-right font-mono text-slate-500">$${Number(settlement.discount_amount || 0).toFixed(2)}</td>
        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800">$${Number(settlement.balance_after || 0).toFixed(2)}</td>
        <td class="py-2.5 px-4 text-slate-500">${escapeCustomerHistoryValue(settlement.notes || '—')}</td>`;
    return row;
}

<?php if ($hasSelection): ?>
window.initLazyList({
    endpoint: 'api/list_customer_history_invoices.php',
    cacheNamespace: 'customer_history_invoices',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'customer-history-invoices-list',
    infoId: 'customer-history-invoices-info',
    buttonId: 'customer-history-invoices-load-more',
    initialCount: 0,
    total: <?= $totalInvoices ?>,
    hasMore: <?= $totalInvoices > 0 ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'customer_id' => $customerId,
        'q' => $searchQuery,
        'dept' => $deptFilter,
        'inv_status' => $invoiceStatus,
        'start_date' => $startDate,
        'end_date' => $endDate,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderCustomerHistoryInvoice,
    onError: (error) => alert(`Could not load customer invoices: ${error.message}`),
});

window.initLazyList({
    endpoint: 'api/list_customer_history_settlements.php',
    cacheNamespace: 'customer_history_settlements',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'customer-history-settlements-tbody',
    infoId: 'customer-history-settlements-info',
    buttonId: 'customer-history-settlements-load-more',
    initialCount: 0,
    total: <?= $totalSettlements ?>,
    hasMore: <?= $totalSettlements > 0 ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'customer_id' => $customerId,
        'q' => $searchQuery,
        'dept' => $deptFilter,
        'start_date' => $startDate,
        'end_date' => $endDate,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderCustomerHistorySettlement,
    onError: (error) => alert(`Could not load customer settlements: ${error.message}`),
});
<?php endif; ?>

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
