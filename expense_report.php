<?php
require_once __DIR__ . '/backend/bootstrap.php';
ErpSecurity::startSession();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}
ErpAuth::requireUser();
require_once __DIR__ . '/config/db.php';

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
$typeFilter = intval($_GET['category_id'] ?? 0);
$searchKey  = trim((string) ($_GET['search'] ?? ''));
$isPrint    = (($_GET['print'] ?? '') === '1');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $typeFilter > 0 || $searchKey !== '');

$categories  = [];
$rows        = [];
$totalAmount = 0.00;

if ($isErp) {
    $categories = $pdo->query("SELECT id, name FROM expense_categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $where  = ["e.status = 'posted'"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[]  = "b.name = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[]  = "e.expense_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[]  = "e.expense_date <= ?";
        $params[] = $endDate;
    }
    if ($typeFilter > 0) {
        $where[]  = "e.expense_category_id = ?";
        $params[] = $typeFilter;
    }
    if ($searchKey !== '') {
        $kw       = '%' . $searchKey . '%';
        $where[]  = "(ec.name LIKE ? OR e.description LIKE ? OR COALESCE(e.payee, '') LIKE ? OR e.expense_no LIKE ?)";
        array_push($params, $kw, $kw, $kw, $kw);
    }

    $stmt = $pdo->prepare("
        SELECT e.id,
               e.expense_no,
               e.expense_date,
               COALESCE(ec.name, 'General Expense') AS expense_type,
               e.amount,
               e.payee,
               e.description,
               COALESCE(pm.name, '') AS payment_method
        FROM expenses e
        LEFT JOIN expense_categories ec ON ec.id = e.expense_category_id
        LEFT JOIN branches b ON b.id = e.branch_id
        LEFT JOIN payment_methods pm ON pm.id = e.payment_method_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY e.expense_date DESC, e.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $totalAmount += floatval($r['amount']);
    }
} else {
    $chk = $pdo->query("SHOW TABLES LIKE 'expenses'");
    if ($chk && $chk->rowCount() > 0) {
        $where  = ["1=1"];
        $params = [];
        if ($startDate !== '') {
            $where[]  = "expense_date >= ?";
            $params[] = $startDate;
        }
        if ($endDate !== '') {
            $where[]  = "expense_date <= ?";
            $params[] = $endDate;
        }
        if ($searchKey !== '') {
            $kw       = '%' . $searchKey . '%';
            $where[]  = "(COALESCE(category, '') LIKE ? OR COALESCE(description, '') LIKE ?)";
            array_push($params, $kw, $kw);
        }
        $stmt = $pdo->prepare("
            SELECT id, expense_date, COALESCE(category, 'General') AS expense_type, amount, '' AS payee, description
            FROM expenses
            WHERE " . implode(' AND ', $where) . "
            ORDER BY expense_date DESC, id DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $totalAmount += floatval($r['amount']);
        }
    }
}

$totalTransactions = count($rows);
$userDisplay       = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$baseParams = array_filter([
    'branch'      => $currentBranch,
    'start_date'  => $startDate !== '' ? $startDate : null,
    'end_date'    => $endDate !== '' ? $endDate : null,
    'category_id' => $typeFilter > 0 ? $typeFilter : null,
    'search'      => $searchKey !== '' ? $searchKey : null,
]);
$backUrl  = 'expense_report.php?' . http_build_query($baseParams);
$printUrl = 'expense_report.php?' . http_build_query($baseParams + ['print' => '1']);

if ($isPrint):
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Expenses Report | AMAANI ELECTRONICS</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 12mm 12mm 12mm;
        }
        * {
            box-sizing: border-box;
        }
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
        .btn:hover { background: #f9fafb; }
        .btn-print {
            background: #059669;
            border-color: #059669;
            color: #ffffff;
        }
        .btn-print:hover { background: #047857; }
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
        .header-block {
            text-align: center;
            padding-bottom: 10px;
            border-bottom: 2px solid #dc2626;
        }
        .brand-title {
            margin: 0;
            font-size: 20px;
            font-weight: 900;
            color: #dc2626;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .brand-tagline {
            margin: 4px 0;
            font-size: 11px;
            font-style: italic;
            color: #374151;
        }
        .brand-contact {
            margin: 0;
            font-size: 10.5px;
            color: #4b5563;
            font-weight: 600;
        }
        .zaad { color: #059669; font-weight: 800; }
        .edahab { color: #d97706; font-weight: 800; }
        .doc-title {
            text-align: center;
            margin: 14px 0 16px;
            font-size: 13.5px;
            font-weight: 900;
            color: #dc2626;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .filter-meta {
            text-align: center;
            margin: -10px 0 14px;
            font-size: 10px;
            color: #6b7280;
            font-weight: 600;
        }
        table.report-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }
        table.report-table th,
        table.report-table td {
            border: 1.5px solid #111827;
            padding: 7px 10px;
        }
        table.report-table thead th {
            background: #e5e9f0;
            color: #111827;
            font-weight: 800;
            text-align: center;
        }
        table.report-table tfoot td {
            background: #e5e9f0;
            font-weight: 800;
            color: #111827;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-left { text-align: left; }
        .footer-strip {
            margin-top: auto;
            padding-top: 8px;
            border-top: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            font-size: 9px;
            color: #6b7280;
        }
        .footer-brand {
            color: #dc2626;
            font-weight: 900;
        }
        @media print {
            body {
                background: #ffffff;
                padding: 0;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .no-print-bar { display: none !important; }
            .sheet {
                border: none;
                border-radius: 0;
                box-shadow: none;
                padding: 0;
                max-width: 100%;
                width: 100%;
                min-height: 271mm;
            }
        }
    </style>
</head>
<body>
    <div class="no-print-bar">
        <a href="<?= htmlspecialchars($backUrl) ?>" class="btn">&larr; Back to Expense Report</a>
        <button type="button" onclick="window.print()" class="btn btn-print">&#128424; Print Report</button>
    </div>

    <div class="sheet">
        <div class="header-block">
            <h1 class="brand-title">AMAANI ELECTRONICS</h1>
            <p class="brand-tagline">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <p class="brand-contact">
                &#128222; Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="edahab">eDahab: 721118</span>
            </p>
        </div>

        <h2 class="doc-title">EXPENSES REPORT</h2>
        <?php if ($startDate !== '' || $endDate !== ''): ?>
            <div class="filter-meta">
                Period: <?= $startDate !== '' ? htmlspecialchars(date('d/m/Y', strtotime($startDate))) : 'Start' ?>
                &ndash;
                <?= $endDate !== '' ? htmlspecialchars(date('d/m/Y', strtotime($endDate))) : 'Today' ?>
            </div>
        <?php endif; ?>

        <table class="report-table">
            <thead>
                <tr>
                    <th style="width: 18%;">Date</th>
                    <th style="width: 21%;">Type</th>
                    <th style="width: 23%;">Amount</th>
                    <th style="width: 38%;">Description</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="text-center"><?= htmlspecialchars(date('d/m/Y', strtotime($r['expense_date']))) ?></td>
                        <td class="text-center"><?= htmlspecialchars($r['expense_type']) ?></td>
                        <td class="text-left" style="font-weight:700;">$<?= number_format(floatval($r['amount']), 2) ?></td>
                        <td class="text-left"><?= htmlspecialchars(trim(($r['payee'] ? $r['payee'] . ' — ' : '') . ($r['description'] ?? '')) ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2" class="text-right">Total Expenses:</td>
                    <td class="text-left">$<?= number_format($totalAmount, 2) ?></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>

        <div class="footer-strip">
            <div>
                <div><span class="footer-brand">AMAANI ELECTRONICS</span> &bull; <em>Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</em></div>
                <div style="margin-top:2px;">Tel: 634547497 / 0634515815 &nbsp;|&nbsp; <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp; <span class="edahab">eDahab: 721118</span></div>
            </div>
            <div>
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
            </div>
        </div>
    </div>
</body>
</html>
<?php
exit;
endif;

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Heading -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Expense Transactions Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Expense Transactions</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openExpensePrint(event)"
               class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </a>
            <a href="expenses.php?branch=<?= urlencode($currentBranch) ?>" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="receipt" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Manage Expenses</span>
            </a>
        </div>
    </div>

    <!-- Main Report Container Card -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-5">

        <!-- Filter Toggle Button (Green button matching screenshot) -->
        <div class="flex flex-wrap items-center justify-between gap-3 no-print">
            <button type="button" onclick="document.getElementById('expense-filter-box').classList.toggle('hidden')"
                    class="w-9 h-9 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shadow-xs transition-colors cursor-pointer"
                    title="Toggle Filters">
                <i data-lucide="filter" class="w-4 h-4"></i>
            </button>
        </div>

        <!-- Collapsible Filter Form -->
        <form method="GET" id="expense-filter-box" class="<?= $hasFilters ? '' : 'hidden' ?> bg-slate-50 rounded-xl border border-slate-200 p-4 text-xs no-print">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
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
                    <label class="block font-bold text-slate-700 mb-1">Expense Type</label>
                    <select name="category_id" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                        <option value="0">All Expense Types</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= intval($cat['id']) ?>" <?= $typeFilter === intval($cat['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cat['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Search</label>
                    <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Type, payee, description..."
                           class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold cursor-pointer">
                        Filter
                    </button>
                    <a href="expense_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold">
                        Reset
                    </a>
                </div>
            </div>
        </form>

        <!-- 2 Summary KPI Gradient Cards matching Screenshot 1 -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <div class="rounded-xl bg-gradient-to-r from-blue-600 to-blue-500 text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-blue-100 block">Total Expense Transactions</span>
                    <span class="text-2xl font-black mt-1 block"><?= number_format($totalTransactions) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0">
                    <i data-lucide="file-text" class="w-5 h-5 text-white"></i>
                </div>
            </div>

            <div class="rounded-xl bg-gradient-to-r from-[#dc2626] to-[#ef4444] text-white p-5 shadow-sm flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-semibold text-red-100 block">Total Expenses Amount</span>
                    <span class="text-2xl font-black mt-1 block">$<?= number_format($totalAmount, 2) ?></span>
                </div>
                <div class="w-10 h-10 rounded-full bg-white/20 flex items-center justify-center shrink-0 font-black text-base">
                    $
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
                <h3 class="text-sm font-black text-[#c00000] uppercase tracking-wider">EXPENSES REPORT</h3>
            </div>
        </div>

        <!-- Expenses Table -->
        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Date</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Type</th>
                        <th class="py-2.5 px-4 text-center border-r border-slate-200">Amount</th>
                        <th class="py-2.5 px-4 text-center">Description</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="4" class="py-6 text-center text-slate-400 italic">No expense transactions recorded.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 text-center font-mono text-slate-600 border-r border-slate-200">
                                    <?= htmlspecialchars(date('d/m/Y', strtotime($r['expense_date']))) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center font-bold text-slate-800 border-r border-slate-200">
                                    <?= htmlspecialchars($r['expense_type']) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center font-mono font-bold text-slate-900 border-r border-slate-200">
                                    $<?= number_format(floatval($r['amount']), 2) ?>
                                </td>
                                <td class="py-2.5 px-4 text-slate-600">
                                    <?= htmlspecialchars(trim(($r['payee'] ? $r['payee'] . ' — ' : '') . ($r['description'] ?? '')) ?: '—') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="2" class="py-2.5 px-4 text-right text-slate-800 border-r border-slate-300">Total Expenses:</td>
                        <td class="py-2.5 px-4 text-left font-mono text-[#c00000] border-r border-slate-300">$<?= number_format($totalAmount, 2) ?></td>
                        <td></td>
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
function openExpensePrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('expense-filter-box');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !(k === 'category_id' && val === '0')) {
                params.set(k, val);
            }
        }
    }
    params.set('print', '1');
    window.open('expense_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
