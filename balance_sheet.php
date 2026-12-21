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

$startDate = trim((string) ($_GET['start_date'] ?? ''));
$endDate   = trim((string) ($_GET['end_date'] ?? ''));
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$isPrint  = (($_GET['print'] ?? '') === '1');
$isExport = (($_GET['export'] ?? '') === 'csv');
$isErp    = defined('DB_NAME') && DB_NAME === 'erp';
$isAllBranches = ($currentBranch === 'All Branches');

$cashOnHand         = 0.00;
$cashAtBank         = 0.00;
$accountsReceivable = 0.00;
$inventoryValue     = 0.00;
$fixedAssets        = 0.00;

$shortTermLiabilities = 0.00;
$longTermLiabilities  = 0.00;

$ownersCapital    = 0.00;
$retainedEarnings = 0.00;

if ($isErp) {
    $branchWhereFa = $isAllBranches ? '1=1' : 'b.name = ?';

    // 1A. Liquid Cash (Cash On Hand + Mobile Wallets) & Bank Balances
    $cashStmt = $pdo->prepare("
        SELECT COALESCE(SUM(fa.current_balance), 0)
        FROM financial_accounts fa
        LEFT JOIN branches b ON b.id = fa.branch_id
        WHERE fa.status != 'closed'
          AND fa.account_type IN ('cash', 'mobile_wallet')
          AND {$branchWhereFa}
    ");
    $cashStmt->execute($isAllBranches ? [] : [$currentBranch]);
    $cashOnHand = (float) ($cashStmt->fetchColumn() ?: 0);

    $bankStmt = $pdo->prepare("
        SELECT COALESCE(SUM(fa.current_balance), 0)
        FROM financial_accounts fa
        LEFT JOIN branches b ON b.id = fa.branch_id
        WHERE fa.status != 'closed'
          AND fa.account_type = 'bank'
          AND {$branchWhereFa}
    ");
    $bankStmt->execute($isAllBranches ? [] : [$currentBranch]);
    $cashAtBank = (float) ($bankStmt->fetchColumn() ?: 0);

    // 1B. Accounts Receivable (Customers with positive balance)
    $arWhere = $isAllBranches ? '1=1' : '(b.name = ? OR c.home_branch_id IS NULL)';
    $arStmt  = $pdo->prepare("
        SELECT COALESCE(SUM(GREATEST(0, c.current_balance)), 0)
        FROM customers c
        LEFT JOIN branches b ON b.id = c.home_branch_id
        WHERE c.deleted_at IS NULL
          AND {$arWhere}
    ");
    $arStmt->execute($isAllBranches ? [] : [$currentBranch]);
    $accountsReceivable = (float) ($arStmt->fetchColumn() ?: 0);

    // 1C. Inventory Valuation (qty_on_hand * effective unit cost)
    $invWhere = $isAllBranches ? '1=1' : 'b.name = ?';
    $invStmt  = $pdo->prepare("
        SELECT COALESCE(SUM(sb.qty_on_hand * COALESCE(NULLIF(sb.avg_cost, 0), p.last_cost, 0)), 0)
        FROM stock_balances sb
        INNER JOIN products p ON p.id = sb.product_id
        LEFT JOIN branches b ON b.id = sb.branch_id
        WHERE sb.qty_on_hand > 0
          AND {$invWhere}
    ");
    $invStmt->execute($isAllBranches ? [] : [$currentBranch]);
    $inventoryValue = (float) ($invStmt->fetchColumn() ?: 0);

    // 2. Short-Term & Long-Term Liabilities
    $supDue = (float) ($pdo->query("SELECT COALESCE(SUM(GREATEST(0, current_balance)), 0) FROM suppliers WHERE deleted_at IS NULL")->fetchColumn() ?: 0);
    $liabBranch = $isAllBranches ? '1=1' : 'branch = ?';
    $liabStmt   = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN COALESCE(liability_term, '') NOT LIKE '%Long%' THEN GREATEST(0, remaining_balance) ELSE 0 END), 0) AS short_term,
            COALESCE(SUM(CASE WHEN liability_term LIKE '%Long%' THEN GREATEST(0, remaining_balance) ELSE 0 END), 0) AS long_term
        FROM liabilities
        WHERE {$liabBranch}
    ");
    $liabStmt->execute($isAllBranches ? [] : [$currentBranch]);
    $liabRow = $liabStmt->fetch(PDO::FETCH_ASSOC);

    if ($isAllBranches) {
        $shortTermLiabilities = max($supDue, (float) ($liabRow['short_term'] ?? 0));
    } else {
        $purStmt = $pdo->prepare("
            SELECT COALESCE(SUM(GREATEST(0, pu.balance_amount)), 0)
            FROM purchases pu
            LEFT JOIN branches b ON b.id = pu.branch_id
            WHERE pu.status != 'cancelled' AND b.name = ?
        ");
        $purStmt->execute([$currentBranch]);
        $branchPurDue = (float) ($purStmt->fetchColumn() ?: 0);
        $shortTermLiabilities = max($supDue > 0 && $branchPurDue == 0 ? $supDue : $branchPurDue, (float) ($liabRow['short_term'] ?? 0));
    }
    $longTermLiabilities = (float) ($liabRow['long_term'] ?? 0);

    // 3A. Owner's Capital from GL 3010 (if posted)
    $capSql = "SELECT COALESCE(SUM(jl.credit - jl.debit), 0)
               FROM journal_lines jl
               JOIN journal_entries je ON je.id = jl.journal_entry_id
               JOIN gl_accounts ga ON ga.id = jl.gl_account_id
               LEFT JOIN branches b ON b.id = je.branch_id
               WHERE ga.code = '3010' AND je.status = 'posted'";
    $capParams = [];
    if (!$isAllBranches) {
        $capSql .= " AND b.name = ?";
        $capParams[] = $currentBranch;
    }
    if ($endDate !== '') {
        $capSql .= " AND je.entry_date <= ?";
        $capParams[] = $endDate;
    }
    $capStmt = $pdo->prepare($capSql);
    $capStmt->execute($capParams);
    $ownersCapital = (float) ($capStmt->fetchColumn() ?: 0);

    // 3B. Retained Earnings (Net Profit / Income for selected period or all-time up to endDate)
    $bCond = $isAllBranches ? '1=1' : 'b.name = ?';
    $buildDateCond = static function (string $col) use ($startDate, $endDate, &$dateParams, $isAllBranches, $currentBranch): string {
        $dateParams = [];
        $parts = [];
        if (!$isAllBranches) {
            $dateParams[] = $currentBranch;
        }
        if ($startDate !== '') {
            $parts[] = "DATE({$col}) >= ?";
            $dateParams[] = $startDate;
        }
        if ($endDate !== '') {
            $parts[] = "DATE({$col}) <= ?";
            $dateParams[] = $endDate;
        }
        return empty($parts) ? '1=1' : implode(' AND ', $parts);
    };

    $dParams = [];
    $sDateCond = $buildDateCond('s.sale_date');
    $dParams = $dateParams;
    $siStmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(GREATEST(0, si.qty - si.returned_qty) * si.unit_price), 0) AS rev,
            COALESCE(SUM(GREATEST(0, si.qty - si.returned_qty) * COALESCE(NULLIF(si.unit_cost, 0), NULLIF(p.last_cost, 0), 0)), 0) AS cogs
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        LEFT JOIN branches b ON b.id = s.branch_id
        LEFT JOIN products p ON p.id = si.product_id
        WHERE {$bCond} AND s.status != 'cancelled' AND (si.qty - si.returned_qty) > 0 AND {$sDateCond}
    ");
    $siStmt->execute($dParams);
    $siRow = $siStmt->fetch(PDO::FETCH_ASSOC);
    $salesRev  = (float) ($siRow['rev'] ?? 0);
    $salesCogs = (float) ($siRow['cogs'] ?? 0);

    $sdStmt = $pdo->prepare("
        SELECT COALESCE(SUM(s.discount_amount), 0)
        FROM sales s
        LEFT JOIN branches b ON b.id = s.branch_id
        WHERE {$bCond} AND s.status != 'cancelled' AND {$sDateCond}
    ");
    $sdStmt->execute($dParams);
    $salesDisc = (float) ($sdStmt->fetchColumn() ?: 0);

    $rDateCond = $buildDateCond('r.intake_date');
    $rParams = $dateParams;
    $rStmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(r.service_price), 0) AS svc_rev,
            COALESCE(SUM(r.discount_amount), 0) AS rep_disc,
            COALESCE(SUM(r.technician_cost), 0) AS tech_cost
        FROM repair_jobs r
        LEFT JOIN branches b ON b.id = r.branch_id
        WHERE {$bCond} AND r.status != 'cancelled' AND {$rDateCond}
    ");
    $rStmt->execute($rParams);
    $rRow = $rStmt->fetch(PDO::FETCH_ASSOC);

    $rpStmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN rjp.charge_mode = 'billed' THEN rjp.line_total ELSE 0 END), 0) AS parts_rev,
            COALESCE(SUM(rjp.qty * COALESCE(NULLIF(rjp.unit_cost, 0), NULLIF(p.last_cost, 0), 0)), 0) AS parts_cogs
        FROM repair_job_parts rjp
        INNER JOIN repair_jobs r ON r.id = rjp.repair_job_id
        LEFT JOIN branches b ON b.id = r.branch_id
        LEFT JOIN products p ON p.id = rjp.product_id
        WHERE {$bCond} AND r.status != 'cancelled' AND rjp.status = 'attached' AND {$rDateCond}
    ");
    $rpStmt->execute($rParams);
    $rpRow = $rpStmt->fetch(PDO::FETCH_ASSOC);

    $eDateCond = $buildDateCond('e.expense_date');
    $eParams = $dateParams;
    $eStmt = $pdo->prepare("
        SELECT COALESCE(SUM(e.amount), 0)
        FROM expenses e
        LEFT JOIN branches b ON b.id = e.branch_id
        WHERE {$bCond} AND e.status = 'posted' AND {$eDateCond}
    ");
    $eStmt->execute($eParams);
    $otherExp = (float) ($eStmt->fetchColumn() ?: 0);

    $grossRev  = $salesRev + (float) ($rRow['svc_rev'] ?? 0) + (float) ($rpRow['parts_rev'] ?? 0);
    $totDisc   = $salesDisc + (float) ($rRow['rep_disc'] ?? 0);
    $totCogs   = $salesCogs + (float) ($rpRow['parts_cogs'] ?? 0);
    $totOpEx   = (float) ($rRow['tech_cost'] ?? 0) + $otherExp;
    $retainedEarnings = ($grossRev - $totDisc - $totCogs) - $totOpEx;
} else {
    $cashOnHand         = (float) ($pdo->query("SELECT COALESCE(SUM(paid_amount), 0) FROM sales")->fetchColumn() ?: 0);
    $accountsReceivable = (float) ($pdo->query("SELECT COALESCE(SUM(GREATEST(0, balance)), 0) FROM customers")->fetchColumn() ?: 0);
    $inventoryValue     = (float) ($pdo->query("SELECT COALESCE(SUM(qty * COALESCE(last_price, wholesale_price, 0)), 0) FROM products WHERE qty > 0")->fetchColumn() ?: 0);
    $shortTermLiabilities = (float) ($pdo->query("SELECT COALESCE(SUM(GREATEST(0, balance)), 0) FROM suppliers")->fetchColumn() ?: 0);
}

$totalAssets      = $cashOnHand + $cashAtBank + $accountsReceivable + $inventoryValue + $fixedAssets;
$totalLiabilities = $shortTermLiabilities + $longTermLiabilities;
$totalEquity      = $ownersCapital + $retainedEarnings;
$liabilitiesPlusEquity = $totalLiabilities + $totalEquity;
$balanceDiff      = $totalAssets - $liabilitiesPlusEquity;
$isBalanced       = abs($balanceDiff) < 0.01;

$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$fmtMoney = static function (float $val): string {
    return ($val < 0 ? '$-' : '$') . number_format(abs($val), 2);
};

$baseParams = array_filter([
    'branch'     => $currentBranch,
    'start_date' => $startDate !== '' ? $startDate : null,
    'end_date'   => $endDate !== '' ? $endDate : null,
]);
$backUrl  = 'balance_sheet.php?' . http_build_query($baseParams);
$printUrl = 'balance_sheet.php?' . http_build_query($baseParams + ['print' => '1']);
$excelUrl = 'balance_sheet.php?' . http_build_query($baseParams + ['export' => 'csv']);

if ($isExport) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="balance_sheet_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Account / Category Description', 'Amount (USD $)']);
    fputcsv($out, ['1. ASSETS (CURRENT & FIXED)', '']);
    fputcsv($out, ['Cash on Hand (Liquid Cash Accounts)', number_format($cashOnHand, 2, '.', '')]);
    fputcsv($out, ['Cash at Bank (Bank Balances & Accounts)', number_format($cashAtBank, 2, '.', '')]);
    fputcsv($out, ['Accounts Receivable (Customer Outstanding Balances)', number_format($accountsReceivable, 2, '.', '')]);
    fputcsv($out, ['Inventory (Merchandise Stock Valuation)', number_format($inventoryValue, 2, '.', '')]);
    fputcsv($out, ['Fixed Assets & Equipment (Property & Assets)', number_format($fixedAssets, 2, '.', '')]);
    fputcsv($out, ['TOTAL ASSETS', number_format($totalAssets, 2, '.', '')]);
    fputcsv($out, ['2. LIABILITIES (OBLIGATIONS & PAYABLES)', '']);
    fputcsv($out, ['Short-Term Liabilities & Accounts Payable (Suppliers)', number_format($shortTermLiabilities, 2, '.', '')]);
    fputcsv($out, ['Long-Term Liabilities (Notes & Loans Payable)', number_format($longTermLiabilities, 2, '.', '')]);
    fputcsv($out, ['TOTAL LIABILITIES', number_format($totalLiabilities, 2, '.', '')]);
    fputcsv($out, ["3. OWNER'S EQUITY & RETAINED EARNINGS", '']);
    fputcsv($out, ["Owner's Capital Investment", number_format($ownersCapital, 2, '.', '')]);
    fputcsv($out, ['Retained Earnings (Period Net Profit / Income)', number_format($retainedEarnings, 2, '.', '')]);
    fputcsv($out, ["TOTAL OWNER'S EQUITY", number_format($totalEquity, 2, '.', '')]);
    fputcsv($out, ['4. BALANCE SHEET EQUILIBRIUM (ASSETS = LIABILITIES + EQUITY)', '']);
    fputcsv($out, ['A. Total Assets', number_format($totalAssets, 2, '.', '')]);
    fputcsv($out, ["B. Total Liabilities + Owner's Equity", number_format($liabilitiesPlusEquity, 2, '.', '')]);
    fputcsv($out, ['Balance Check / Net Difference (A - B)', number_format(abs($balanceDiff), 2, '.', '')]);
    fclose($out);
    exit;
}

if ($isPrint) {
    $periodSubtitle = ($startDate !== '' || $endDate !== '')
        ? 'Period: ' . ($startDate !== '' ? date('d/m/Y', strtotime($startDate)) : 'Start') . ' – ' . ($endDate !== '' ? date('d/m/Y', strtotime($endDate)) : 'Today')
        : '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Balance Sheet Statement | AMAANI ELECTRONICS</title>
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            background: #f1f5f9;
            color: #111827;
            margin: 0;
            padding: 20px 14px;
            font-size: 11px;
            line-height: 1.4;
        }
        .no-print-bar {
            max-width: 820px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid #d1d5db;
            background: #ffffff;
            color: #374151;
        }
        .btn-print { background: #059669; border-color: #059669; color: #ffffff; }
        .sheet {
            max-width: 820px;
            min-height: 1040px;
            margin: 0 auto;
            background: #ffffff;
            padding: 28px 34px 22px;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08);
            display: flex;
            flex-direction: column;
        }
        .header-block { text-align: center; padding-bottom: 10px; border-bottom: 2px solid #dc2626; }
        .brand-title { margin: 0; font-size: 20px; font-weight: 900; color: #dc2626; text-transform: uppercase; }
        .brand-tagline { margin: 4px 0; font-size: 11px; font-style: italic; color: #374151; }
        .brand-contact { margin: 0; font-size: 10.5px; color: #4b5563; font-weight: 600; }
        .zaad { color: #059669; font-weight: 800; }
        .edahab { color: #d97706; font-weight: 800; }
        .doc-title { text-align: center; margin: 14px 0 6px; font-size: 13.5px; font-weight: 900; color: #dc2626; text-transform: uppercase; }
        .filter-meta { text-align: center; margin-bottom: 12px; font-size: 10px; color: #6b7280; font-weight: 600; }
        table.bs-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 11px; }
        table.bs-table th, table.bs-table td { border: 1px solid #cbd5e1; padding: 7px 10px; }
        table.bs-table thead th { background: #f8fafc; color: #dc2626; font-weight: 800; }
        .sec-assets td { background: #eff6ff; color: #1d4ed8; font-weight: 800; }
        .sec-liab td { background: #fef2f2; color: #dc2626; font-weight: 800; }
        .sec-equity td { background: #ecfdf5; color: #059669; font-weight: 800; }
        .sec-eq td { background: #f1f5f9; color: #1e40af; font-weight: 800; }
        .tot-row td { background: #f1f5f9; font-weight: 800; }
        .amt { text-align: right; font-family: Consolas, monospace; font-weight: 700; width: 180px; }
        .footer-strip {
            margin-top: auto;
            padding-top: 8px;
            border-top: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            font-size: 9px;
            color: #6b7280;
        }
        .footer-brand { color: #dc2626; font-weight: 900; }
        @media print {
            body { background: #ffffff; padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .no-print-bar { display: none !important; }
            .sheet { border: none; border-radius: 0; box-shadow: none; padding: 0; max-width: 100%; width: 100%; min-height: 271mm; }
        }
    </style>
</head>
<body>
    <div class="no-print-bar">
        <a href="<?= htmlspecialchars($backUrl) ?>" class="btn">&larr; Back to Balance Sheet</a>
        <button type="button" onclick="window.print()" class="btn btn-print">&#128424; Print Report</button>
    </div>
    <div class="sheet">
        <div class="header-block">
            <h1 class="brand-title">AMAANI ELECTRONICS</h1>
            <p class="brand-tagline">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <p class="brand-contact">&#128222; Tel: 634547497 / 0634515815 &nbsp;|&nbsp; <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp; <span class="edahab">eDahab: 721118</span></p>
        </div>
        <h2 class="doc-title">BALANCE SHEET STATEMENT</h2>
        <?php if ($periodSubtitle !== ''): ?>
            <div class="filter-meta"><?= htmlspecialchars($periodSubtitle) ?></div>
        <?php endif; ?>

        <table class="bs-table">
            <thead>
                <tr>
                    <th style="text-align:center;">Account / Category Description</th>
                    <th style="text-align:right;">Amount (USD $)</th>
                </tr>
            </thead>
            <tbody>
                <tr class="sec-assets"><td colspan="2">1. ASSETS (CURRENT &amp; FIXED)</td></tr>
                <tr><td>Cash on Hand (Liquid Cash Accounts)</td><td class="amt"><?= htmlspecialchars($fmtMoney($cashOnHand)) ?></td></tr>
                <tr><td>Cash at Bank (Bank Balances &amp; Accounts)</td><td class="amt"><?= htmlspecialchars($fmtMoney($cashAtBank)) ?></td></tr>
                <tr><td>Accounts Receivable (Customer Outstanding Balances)</td><td class="amt"><?= htmlspecialchars($fmtMoney($accountsReceivable)) ?></td></tr>
                <tr><td>Inventory (Merchandise Stock Valuation)</td><td class="amt"><?= htmlspecialchars($fmtMoney($inventoryValue)) ?></td></tr>
                <tr><td>Fixed Assets &amp; Equipment (Property &amp; Assets)</td><td class="amt"><?= htmlspecialchars($fmtMoney($fixedAssets)) ?></td></tr>
                <tr class="tot-row"><td>TOTAL ASSETS</td><td class="amt" style="color:#1d4ed8;"><?= htmlspecialchars($fmtMoney($totalAssets)) ?></td></tr>

                <tr class="sec-liab"><td colspan="2">2. LIABILITIES (OBLIGATIONS &amp; PAYABLES)</td></tr>
                <tr><td>Short-Term Liabilities &amp; Accounts Payable (Suppliers)</td><td class="amt"><?= htmlspecialchars($fmtMoney($shortTermLiabilities)) ?></td></tr>
                <tr><td>Long-Term Liabilities (Notes &amp; Loans Payable)</td><td class="amt"><?= htmlspecialchars($fmtMoney($longTermLiabilities)) ?></td></tr>
                <tr class="tot-row"><td>TOTAL LIABILITIES</td><td class="amt" style="color:#dc2626;"><?= htmlspecialchars($fmtMoney($totalLiabilities)) ?></td></tr>

                <tr class="sec-equity"><td colspan="2">3. OWNER'S EQUITY &amp; RETAINED EARNINGS</td></tr>
                <tr><td>Owner's Capital Investment</td><td class="amt"><?= htmlspecialchars($fmtMoney($ownersCapital)) ?></td></tr>
                <tr><td>Retained Earnings (Period Net Profit / Income)</td><td class="amt"><?= htmlspecialchars($fmtMoney($retainedEarnings)) ?></td></tr>
                <tr class="tot-row"><td>TOTAL OWNER'S EQUITY</td><td class="amt" style="color:#059669;"><?= htmlspecialchars($fmtMoney($totalEquity)) ?></td></tr>

                <tr class="sec-eq"><td colspan="2">4. BALANCE SHEET EQUILIBRIUM (ASSETS = LIABILITIES + EQUITY)</td></tr>
                <tr><td><strong>A. Total Assets</strong></td><td class="amt"><?= htmlspecialchars($fmtMoney($totalAssets)) ?></td></tr>
                <tr><td><strong>B. Total Liabilities + Owner's Equity</strong></td><td class="amt"><?= htmlspecialchars($fmtMoney($liabilitiesPlusEquity)) ?></td></tr>
                <tr>
                    <td><strong>Balance Check / Net Difference (A - B):</strong>
                        <span style="margin-left:8px; display:inline-block; padding:2px 10px; border-radius:999px; font-size:10px; font-weight:800; background:<?= $isBalanced ? '#ecfdf5' : '#fef2f2' ?>; border:1px solid <?= $isBalanced ? '#a7f3d0' : '#fecaca' ?>; color:<?= $isBalanced ? '#059669' : '#dc2626' ?>;">
                            <?= $isBalanced ? 'Balanced ($0.00)' : ('&#9888; Difference: ' . htmlspecialchars($fmtMoney(abs($balanceDiff)))) ?>
                        </span>
                    </td>
                    <td class="amt" style="color:<?= $isBalanced ? '#059669' : '#dc2626' ?>;"><?= htmlspecialchars($fmtMoney(abs($balanceDiff))) ?></td>
                </tr>
            </tbody>
        </table>

        <div class="footer-strip">
            <div><span class="footer-brand">AMAANI ELECTRONICS</span> &bull; <em>Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</em></div>
            <div>Tel: 634547497 / 0634515815 &nbsp;|&nbsp; <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp; <span class="edahab">eDahab: 721118</span></div>
            <div>Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?></div>
        </div>
    </div>
</body>
</html>
<?php
    exit;
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Header -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-[#dc2626] tracking-tight flex items-center gap-2">
                <i data-lucide="scale" class="w-4 h-4 text-amber-500"></i>
                <span>Financial Balance Sheet</span>
            </h1>
            <p class="text-[11px] text-slate-500 font-medium mt-0.5">
                Summary of Assets, Liabilities, and Owner's Equity position
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openBalanceSheetPrint(event)"
               class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold flex items-center gap-1.5 shadow-xs cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Print</span>
            </a>
            <a href="<?= htmlspecialchars($excelUrl) ?>"
               class="px-3 py-1.5 rounded-lg bg-[#059669] hover:bg-emerald-700 text-white font-bold flex items-center gap-1.5 shadow-xs">
                <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                <span>Excel</span>
            </a>
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openBalanceSheetPrint(event)"
               class="px-3 py-1.5 rounded-lg bg-[#dc2626] hover:bg-red-700 text-white font-bold flex items-center gap-1.5 shadow-xs cursor-pointer">
                <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                <span>PDF</span>
            </a>
        </div>
    </div>

    <!-- Date Filter Bar Card -->
    <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 no-print">
        <form method="GET" action="balance_sheet.php" id="balance-sheet-filter-form" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end text-xs">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">

            <div class="lg:col-span-4">
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>"
                       class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 outline-none focus:border-emerald-600">
            </div>

            <div class="lg:col-span-4">
                <label class="block text-[11px] font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>"
                       class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 outline-none focus:border-emerald-600">
            </div>

            <div class="lg:col-span-4 flex items-center gap-2">
                <button type="submit"
                        class="flex-1 py-2 px-4 rounded-lg bg-[#16a34a] hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center justify-center gap-1.5 cursor-pointer transition-colors">
                    <i data-lucide="refresh-cw" class="w-3.5 h-3.5"></i>
                    <span>Generate Statement</span>
                </button>
                <a href="balance_sheet.php?branch=<?= urlencode($currentBranch) ?>"
                   class="w-9 h-9 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 flex items-center justify-center shadow-xs transition-colors"
                   title="Reset Filters">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                </a>
            </div>
        </form>
    </div>

    <!-- 4 KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 flex items-center justify-between">
            <div>
                <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">TOTAL ASSETS</span>
                <span class="block text-xl font-black text-blue-600 mt-1"><?= htmlspecialchars($fmtMoney($totalAssets)) ?></span>
            </div>
            <div class="w-9 h-9 rounded-full bg-blue-50 text-blue-600 flex items-center justify-center shrink-0">
                <i data-lucide="building-2" class="w-4 h-4"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 flex items-center justify-between">
            <div>
                <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">TOTAL LIABILITIES</span>
                <span class="block text-xl font-black text-[#dc2626] mt-1"><?= htmlspecialchars($fmtMoney($totalLiabilities)) ?></span>
            </div>
            <div class="w-9 h-9 rounded-full bg-red-50 text-[#dc2626] flex items-center justify-center shrink-0">
                <i data-lucide="file-text" class="w-4 h-4"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 flex items-center justify-between">
            <div>
                <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">TOTAL OWNER'S EQUITY</span>
                <span class="block text-xl font-black text-emerald-600 mt-1"><?= htmlspecialchars($fmtMoney($totalEquity)) ?></span>
            </div>
            <div class="w-9 h-9 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                <i data-lucide="coins" class="w-4 h-4"></i>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 flex items-center justify-between">
            <div>
                <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">BALANCE CHECK</span>
                <span class="inline-flex items-center gap-1 mt-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold <?= $isBalanced ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-[#dc2626] border border-red-200' ?>">
                    <i data-lucide="<?= $isBalanced ? 'check-circle' : 'alert-triangle' ?>" class="w-3 h-3"></i>
                    <span><?= $isBalanced ? 'Balanced ($0.00)' : ('Diff: ' . htmlspecialchars($fmtMoney(abs($balanceDiff)))) ?></span>
                </span>
            </div>
            <div class="w-9 h-9 rounded-full bg-amber-50 text-amber-500 flex items-center justify-center shrink-0">
                <i data-lucide="scale" class="w-4 h-4"></i>
            </div>
        </div>
    </div>

    <!-- Official Balance Sheet Statement Card -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">
        <?php
        $stmtSubtitle = ($startDate !== '' || $endDate !== '')
            ? 'Period: ' . ($startDate !== '' ? date('d/m/Y', strtotime($startDate)) : 'Start') . ' to ' . ($endDate !== '' ? date('d/m/Y', strtotime($endDate)) : 'Today')
            : '';
        renderReportLetterhead('BALANCE SHEET STATEMENT', $stmtSubtitle);
        ?>

        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-[#dc2626] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Account / Category Description</th>
                        <th class="py-2.5 px-4 text-right w-56">Amount (USD $)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <!-- 1. ASSETS -->
                    <tr class="bg-blue-50/70">
                        <td colspan="2" class="py-2.5 px-4 font-black text-blue-700 text-[11px] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="wallet" class="w-3.5 h-3.5"></i>
                                <span>1. ASSETS (CURRENT &amp; FIXED)</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="banknote" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>Cash on Hand (Liquid Cash Accounts)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($cashOnHand)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="landmark" class="w-3.5 h-3.5 text-sky-600"></i>
                                <span>Cash at Bank (Bank Balances &amp; Accounts)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($cashAtBank)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="users" class="w-3.5 h-3.5 text-blue-600"></i>
                                <span>Accounts Receivable (Customer Outstanding Balances)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($accountsReceivable)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="package" class="w-3.5 h-3.5 text-amber-600"></i>
                                <span>Inventory (Merchandise Stock Valuation)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($inventoryValue)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="monitor" class="w-3.5 h-3.5 text-slate-500"></i>
                                <span>Fixed Assets &amp; Equipment (Property &amp; Assets)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($fixedAssets)) ?></td>
                    </tr>
                    <tr class="bg-slate-100/90 font-black">
                        <td class="py-2.5 px-4 text-slate-800 border-r border-slate-200">TOTAL ASSETS</td>
                        <td class="py-2.5 px-4 text-right font-mono text-blue-700"><?= htmlspecialchars($fmtMoney($totalAssets)) ?></td>
                    </tr>

                    <!-- 2. LIABILITIES -->
                    <tr class="bg-red-50/70">
                        <td colspan="2" class="py-2.5 px-4 font-black text-[#dc2626] text-[11px] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                                <span>2. LIABILITIES (OBLIGATIONS &amp; PAYABLES)</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="receipt" class="w-3.5 h-3.5 text-red-500"></i>
                                <span>Short-Term Liabilities &amp; Accounts Payable (Suppliers)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($shortTermLiabilities)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="clock" class="w-3.5 h-3.5 text-slate-500"></i>
                                <span>Long-Term Liabilities (Notes &amp; Loans Payable)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($longTermLiabilities)) ?></td>
                    </tr>
                    <tr class="bg-slate-100/90 font-black">
                        <td class="py-2.5 px-4 text-slate-800 border-r border-slate-200">TOTAL LIABILITIES</td>
                        <td class="py-2.5 px-4 text-right font-mono text-[#dc2626]"><?= htmlspecialchars($fmtMoney($totalLiabilities)) ?></td>
                    </tr>

                    <!-- 3. OWNER'S EQUITY -->
                    <tr class="bg-emerald-50/70">
                        <td colspan="2" class="py-2.5 px-4 font-black text-emerald-700 text-[11px] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="shield-check" class="w-3.5 h-3.5"></i>
                                <span>3. OWNER'S EQUITY &amp; RETAINED EARNINGS</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="briefcase" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>Owner's Capital Investment</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($ownersCapital)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-2">
                                <i data-lucide="trending-up" class="w-3.5 h-3.5 text-blue-600"></i>
                                <span>Retained Earnings (Period Net Profit / Income)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($retainedEarnings)) ?></td>
                    </tr>
                    <tr class="bg-slate-100/90 font-black">
                        <td class="py-2.5 px-4 text-slate-800 border-r border-slate-200">TOTAL OWNER'S EQUITY</td>
                        <td class="py-2.5 px-4 text-right font-mono text-emerald-700"><?= htmlspecialchars($fmtMoney($totalEquity)) ?></td>
                    </tr>

                    <!-- 4. EQUILIBRIUM CHECK -->
                    <tr class="bg-slate-100">
                        <td colspan="2" class="py-2.5 px-4 font-black text-blue-800 text-[11px] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="scale" class="w-3.5 h-3.5"></i>
                                <span>4. BALANCE SHEET EQUILIBRIUM (ASSETS = LIABILITIES + EQUITY)</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 font-bold text-slate-800 border-r border-slate-200">A. Total Assets</td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($totalAssets)) ?></td>
                    </tr>
                    <tr class="hover:bg-slate-50/60">
                        <td class="py-2.5 px-4 font-bold text-slate-800 border-r border-slate-200">B. Total Liabilities + Owner's Equity</td>
                        <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800"><?= htmlspecialchars($fmtMoney($liabilitiesPlusEquity)) ?></td>
                    </tr>
                    <tr class="bg-slate-50">
                        <td class="py-3 px-4 font-bold text-slate-800 border-r border-slate-200">
                            <span>Balance Check / Net Difference (A - B):</span>
                            <span class="inline-flex items-center gap-1 ml-2 px-2.5 py-0.5 rounded-full text-[10px] font-bold <?= $isBalanced ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-[#dc2626] border border-red-200' ?>">
                                <i data-lucide="<?= $isBalanced ? 'check-circle' : 'alert-triangle' ?>" class="w-3 h-3"></i>
                                <span><?= $isBalanced ? 'Balanced ($0.00)' : ('Difference: ' . htmlspecialchars($fmtMoney(abs($balanceDiff)))) ?></span>
                            </span>
                        </td>
                        <td class="py-3 px-4 text-right font-mono font-black <?= $isBalanced ? 'text-emerald-600' : 'text-[#dc2626]' ?>">
                            <?= htmlspecialchars($fmtMoney(abs($balanceDiff))) ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <?php renderReportFooterStrip($userDisplay); ?>
    </div>
</main>

<script>
function openBalanceSheetPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('balance-sheet-filter-form');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '') {
                params.set(k, val);
            }
        }
    }
    params.set('print', '1');
    window.open('balance_sheet.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
