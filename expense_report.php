<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$startDate = trim($_GET['start_date'] ?? '');
$endDate   = trim($_GET['end_date'] ?? '');
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$typeFilter = intval($_GET['category_id'] ?? 0);
$searchKey  = trim($_GET['search'] ?? '');
$isErp      = defined('DB_NAME') && DB_NAME === 'erp';
$hasFilters = ($startDate !== '' || $endDate !== '' || $typeFilter > 0 || $searchKey !== '');

$categories = [];
$rows = [];
$totalAmount = 0.00;

if ($isErp) {
    $categories = $pdo->query("SELECT id, name FROM expense_categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $where = ["e.status = 'posted'"];
    $params = [];
    if ($currentBranch !== 'All Branches') {
        $where[] = "b.name = ?";
        $params[] = $currentBranch;
    }
    if ($startDate !== '') {
        $where[] = "e.expense_date >= ?";
        $params[] = $startDate;
    }
    if ($endDate !== '') {
        $where[] = "e.expense_date <= ?";
        $params[] = $endDate;
    }
    if ($typeFilter > 0) {
        $where[] = "e.expense_category_id = ?";
        $params[] = $typeFilter;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $where[] = "(ec.name LIKE ? OR e.description LIKE ? OR COALESCE(e.payee, '') LIKE ? OR e.expense_no LIKE ?)";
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
        $rows = $pdo->query("SELECT id, expense_date, COALESCE(category, 'General') AS expense_type, amount, description FROM expenses ORDER BY expense_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $totalAmount += floatval($r['amount']);
        }
    }
}

$totalTransactions = count($rows);
$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Heading -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-slate-800 tracking-tight">Expense Transactions Report</h1>
            <p class="text-[11px] text-slate-500 font-medium">Manage Your Expense Transactions</p>
        </div>
        <div class="flex items-center gap-2">
            <button type="button" onclick="window.print()" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </button>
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

<?php require_once __DIR__ . '/includes/footer.php'; ?>
