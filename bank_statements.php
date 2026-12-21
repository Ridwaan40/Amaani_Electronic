<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

ErpSecurity::startSession();
$currentUser = ErpAuth::requireUser();
$db = erp_db();
$userId = (int) $currentUser['id'];
$isSuperAdmin = !empty($currentUser['is_super_admin']);
$defaultBranchId = (int) ($currentUser['branch_id'] ?? 0);

$branchQuery = $db->query("SELECT id, name FROM branches WHERE status = 'active' ORDER BY name");
$activeBranches = $branchQuery->fetch_all(MYSQLI_ASSOC);

$requestedBranch = $_GET['branch'] ?? ($currentUser['branch'] ?? '');
if (!is_string($requestedBranch)) {
    http_response_code(400);
    exit('Invalid branch.');
}

$allBranches = $requestedBranch === 'All Branches' && $isSuperAdmin;
$selectedBranchId = 0;
$currentBranch = 'All Branches';
if (!$allBranches) {
    if ($requestedBranch === 'All Branches') {
        http_response_code(403);
        exit('Forbidden');
    }

    $branchStatement = ctype_digit($requestedBranch)
        ? $db->prepare("SELECT id, name FROM branches WHERE id = ? AND status = 'active'")
        : $db->prepare("SELECT id, name FROM branches WHERE name = ? AND status = 'active'");
    $branchStatement->execute([ctype_digit($requestedBranch) ? (int) $requestedBranch : $requestedBranch]);
    $selectedBranch = $branchStatement->get_result()->fetch_assoc();
    $branchStatement->close();
    if (!$selectedBranch) {
        http_response_code(404);
        exit('Branch not found.');
    }

    $selectedBranchId = (int) $selectedBranch['id'];
    if (!$isSuperAdmin && !ErpAuth::canAccessBranch($db, $userId, $selectedBranchId)) {
        http_response_code(403);
        exit('Forbidden');
    }
    $currentBranch = (string) $selectedBranch['name'];
}

$permissionBranchId = $selectedBranchId > 0 ? $selectedBranchId : $defaultBranchId;
if ($permissionBranchId <= 0) {
    http_response_code(403);
    exit('A branch must be assigned before viewing bank statements.');
}
ErpAuth::requirePermission($db, 'banking.view', $permissionBranchId);
$_GET['branch'] = $currentBranch;

foreach (['account_id', 'tx_type', 'start_date', 'end_date', 'date_from', 'date_to'] as $queryKey) {
    if (isset($_GET[$queryKey]) && !is_string($_GET[$queryKey])) {
        http_response_code(400);
        exit('Invalid bank statement filter.');
    }
}

function bankStatementEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bankStatementValidDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

$rawStart = $_GET['start_date'] ?? ($_GET['date_from'] ?? date('Y-m-01'));
$rawEnd   = $_GET['end_date'] ?? ($_GET['date_to'] ?? date('Y-m-d'));
$rawType  = trim((string) ($_GET['tx_type'] ?? ''));
if (!in_array($rawType, ['', 'deposit', 'withdrawal'], true)) {
    $rawType = '';
}

$filters = [
    'account_id' => isset($_GET['account_id']) ? trim((string) $_GET['account_id']) : '',
    'tx_type'    => $rawType,
    'start_date' => trim((string) $rawStart),
    'end_date'   => trim((string) $rawEnd),
];

foreach (['start_date', 'end_date'] as $dateKey) {
    if ($filters[$dateKey] !== '' && !bankStatementValidDate($filters[$dateKey])) {
        http_response_code(400);
        exit('Invalid statement date.');
    }
}
if ($filters['start_date'] !== '' && $filters['end_date'] !== '' && $filters['start_date'] > $filters['end_date']) {
    [$filters['start_date'], $filters['end_date']] = [$filters['end_date'], $filters['start_date']];
}
if ($filters['account_id'] !== '' && !ctype_digit($filters['account_id'])) {
    http_response_code(400);
    exit('Invalid bank account.');
}

$accountSql = "SELECT fa.id, fa.branch_id, fa.name, fa.bank_name, fa.account_no, fa.account_name, "
    . "fa.opening_balance, fa.current_balance, COALESCE(pm.name, 'Bank') AS method_name, b.name AS branch_name "
    . "FROM financial_accounts fa "
    . "LEFT JOIN payment_methods pm ON pm.id = fa.payment_method_id "
    . "LEFT JOIN branches b ON b.id = fa.branch_id "
    . "WHERE fa.account_type = 'bank' AND fa.status != 'closed'";
$accountParams = [];
if (!$allBranches) {
    $accountSql .= ' AND fa.branch_id = ?';
    $accountParams[] = $selectedBranchId;
}
$accountSql .= ' ORDER BY (fa.branch_id IS NULL), b.name, fa.name';
$accountStatement = $db->prepare($accountSql);
$accountStatement->execute($accountParams);
$accounts = $accountStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$accountStatement->close();

$accountsById = [];
foreach ($accounts as $account) {
    $accountsById[(int) $account['id']] = $account;
}

$selectedAccount = null;
if ($filters['account_id'] !== '') {
    $requestedAccId = (int) $filters['account_id'];
    if (!isset($accountsById[$requestedAccId])) {
        http_response_code(404);
        exit('Bank account not found.');
    }
    $selectedAccount = $accountsById[$requestedAccId];
}

$targetAccountIds = $selectedAccount !== null
    ? [(int) $selectedAccount['id']]
    : array_keys($accountsById);

$transactions = [];
$depositTotal = 0.0;
$depositCount = 0;
$withdrawalTotal = 0.0;
$withdrawalCount = 0;
$rowLimit = 10000;

if (!empty($targetAccountIds)) {
    // Compute opening balance per target bank account before start_date so running balances stay accurate
    $runningByAccount = [];
    foreach ($targetAccountIds as $accId) {
        $runningByAccount[$accId] = (float) ($accountsById[$accId]['opening_balance'] ?? 0.0);
    }

    if ($filters['start_date'] !== '') {
        $placeholders = implode(',', array_fill(0, count($targetAccountIds), '?'));
        $openSql = "SELECT jl.financial_account_id, COALESCE(SUM(jl.debit - jl.credit), 0) AS net_before "
            . "FROM journal_lines jl "
            . "JOIN journal_entries je ON je.id = jl.journal_entry_id "
            . "WHERE jl.financial_account_id IN ({$placeholders}) AND je.entry_date < ? "
            . "GROUP BY jl.financial_account_id";
        $openStmt = $db->prepare($openSql);
        $openParams = array_merge($targetAccountIds, [$filters['start_date']]);
        $openStmt->execute($openParams);
        $openRows = $openStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $openStmt->close();
        foreach ($openRows as $or) {
            $aid = (int) $or['financial_account_id'];
            if (isset($runningByAccount[$aid])) {
                $runningByAccount[$aid] += (float) $or['net_before'];
            }
        }
    }

    $placeholders = implode(',', array_fill(0, count($targetAccountIds), '?'));
    $movementWhere = ["jl.financial_account_id IN ({$placeholders})"];
    $movementParams = $targetAccountIds;
    if ($filters['start_date'] !== '') {
        $movementWhere[] = 'je.entry_date >= ?';
        $movementParams[] = $filters['start_date'];
    }
    if ($filters['end_date'] !== '') {
        $movementWhere[] = 'je.entry_date <= ?';
        $movementParams[] = $filters['end_date'];
    }

    $movementSql = 'SELECT jl.id, jl.financial_account_id, jl.line_no, jl.debit, jl.credit, jl.memo, '
        . 'je.id AS journal_entry_id, je.entry_no, je.entry_date, je.source_type, je.source_id, je.description, je.status AS journal_status '
        . 'FROM journal_lines jl '
        . 'JOIN journal_entries je ON je.id = jl.journal_entry_id '
        . 'WHERE ' . implode(' AND ', $movementWhere)
        . ' ORDER BY je.entry_date ASC, je.id ASC, jl.line_no ASC LIMIT ' . $rowLimit;
    $movementStmt = $db->prepare($movementSql);
    $movementStmt->execute($movementParams);
    $rawTransactions = $movementStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $movementStmt->close();

    foreach ($rawTransactions as $tx) {
        $aid = (int) $tx['financial_account_id'];
        $deposit = (float) $tx['debit'];      // GL debit increases bank asset -> Deposit / Credit (+)
        $withdrawal = (float) $tx['credit'];  // GL credit decreases bank asset -> Withdrawal / Debit (-)

        $runningByAccount[$aid] = ($runningByAccount[$aid] ?? 0.0) + $deposit - $withdrawal;

        if ($filters['tx_type'] === 'deposit' && $deposit <= 0.0) {
            continue;
        }
        if ($filters['tx_type'] === 'withdrawal' && $withdrawal <= 0.0) {
            continue;
        }

        if ($deposit > 0.0) {
            $depositTotal += $deposit;
            $depositCount++;
        }
        if ($withdrawal > 0.0) {
            $withdrawalTotal += $withdrawal;
            $withdrawalCount++;
        }

        $accInfo = $accountsById[$aid] ?? [];
        $tx['bank_label'] = (string) ($accInfo['name'] ?? 'Bank Account');
        $tx['method_label'] = (string) ($accInfo['method_name'] ?? 'Bank');
        $tx['deposit_amount'] = $deposit;
        $tx['withdrawal_amount'] = $withdrawal;
        $tx['running_balance'] = $runningByAccount[$aid];
        $transactions[] = $tx;
    }
}

$netMovement = $depositTotal - $withdrawalTotal;

$baseParams = array_filter([
    'branch'     => $currentBranch,
    'account_id' => $filters['account_id'] !== '' ? $filters['account_id'] : null,
    'tx_type'    => $filters['tx_type'] !== '' ? $filters['tx_type'] : null,
    'start_date' => $filters['start_date'] !== '' ? $filters['start_date'] : null,
    'end_date'   => $filters['end_date'] !== '' ? $filters['end_date'] : null,
]);
$backUrl  = 'bank_statements.php?' . http_build_query($baseParams);
$printUrl = 'bank_statements.php?' . http_build_query($baseParams + ['print' => '1']);

$isPrint = (($_GET['print'] ?? '') === '1');
if ($isPrint) {
    require_once __DIR__ . '/includes/report_chrome.php';
    $userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');
    $bankSubtitle = $selectedAccount !== null
        ? $selectedAccount['name']
        : 'All Banks';
    if ($filters['start_date'] !== '' || $filters['end_date'] !== '') {
        $fromFmt = $filters['start_date'] !== '' ? date('d/m/Y', strtotime($filters['start_date'])) : 'Start';
        $toFmt   = $filters['end_date'] !== '' ? date('d/m/Y', strtotime($filters['end_date'])) : 'Today';
        $bankSubtitle .= " | Period: {$fromFmt} to {$toFmt}";
    }

    $printRows = [];
    foreach ($transactions as $tx) {
        $particulars = trim((string) ($tx['memo'] ?: $tx['description']));
        $printRows[] = [
            date('d/m/Y', strtotime((string) $tx['entry_date'])),
            (string) $tx['entry_no'],
            (string) $tx['bank_label'],
            $particulars !== '' ? $particulars : '—',
            ucwords(str_replace('_', ' ', (string) $tx['source_type'])),
            $tx['withdrawal_amount'] > 0 ? '-$' . number_format((float) $tx['withdrawal_amount'], 2) : '—',
            $tx['deposit_amount'] > 0 ? '+$' . number_format((float) $tx['deposit_amount'], 2) : '—',
            '$' . number_format((float) $tx['running_balance'], 2),
        ];
    }

    renderStandaloneReportPrintPage([
        'page_title'   => 'Bank Statement & Ledger Report',
        'report_title' => 'BANK STATEMENT & LEDGER REPORT',
        'subtitle'     => $bankSubtitle,
        'back_label'   => 'Back to Bank Statement',
        'back_url'     => $backUrl,
        'start_date'   => $filters['start_date'],
        'end_date'     => $filters['end_date'],
        'user_display' => (string) $userDisplay,
        'compact'      => true,
        'empty_text'   => 'No bank transactions found matching the selected filter criteria.',
        'columns'      => [
            ['label' => 'Date',                      'align' => 'text-center'],
            ['label' => 'Voucher / Ref',             'align' => 'text-left', 'bold' => true],
            ['label' => 'Bank Account',              'align' => 'text-left'],
            ['label' => 'Particulars / Party / Note','align' => 'text-left'],
            ['label' => 'Method',                    'align' => 'text-center'],
            ['label' => 'Debit (-)',                 'align' => 'text-right', 'color' => '#dc2626'],
            ['label' => 'Credit (+)',                'align' => 'text-right', 'color' => '#059669'],
            ['label' => 'Running Balance',           'align' => 'text-right', 'bold' => true],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 5, 'align' => 'text-right', 'text' => 'Period Totals:'],
            ['colspan' => 1, 'align' => 'text-right', 'text' => '-$' . number_format($withdrawalTotal, 2), 'style' => 'color:#dc2626;'],
            ['colspan' => 1, 'align' => 'text-right', 'text' => '+$' . number_format($depositTotal, 2), 'style' => 'color:#059669;'],
            ['colspan' => 1, 'align' => 'text-right', 'text' => ($netMovement < 0 ? '-$' : '$') . number_format(abs($netMovement), 2)],
        ],
    ]);
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$periodFromFmt = $filters['start_date'] !== '' ? date('d/m/Y', strtotime($filters['start_date'])) : 'Start';
$periodToFmt   = $filters['end_date'] !== '' ? date('d/m/Y', strtotime($filters['end_date'])) : 'Today';
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Heading -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div>
            <h1 class="text-base font-black text-[#dc2626] tracking-tight flex items-center gap-2">
                <i data-lucide="trending-up" class="w-4 h-4"></i>
                <span>Bank Statement &amp; Ledger Report</span>
            </h1>
            <p class="text-[11px] text-slate-500 font-medium mt-0.5">
                View running balance statements, transaction history, and export official bank reports
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= bankStatementEscape($printUrl) ?>" target="_blank" onclick="return openBankStatementPrint(event)"
               class="px-3.5 py-2 rounded-lg bg-[#dc2626] hover:bg-red-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 transition-colors cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Statement</span>
            </a>
            <a href="accounts.php?branch=<?= urlencode($currentBranch) ?>&amp;type=bank"
               class="px-3.5 py-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs flex items-center gap-1.5 transition-colors">
                <i data-lucide="landmark" class="w-3.5 h-3.5 text-[#dc2626]"></i>
                <span>Bank List</span>
            </a>
        </div>
    </div>

    <!-- Filter Bar Card -->
    <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 no-print">
        <form method="GET" action="bank_statements.php" id="bank-statement-filter-form" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end text-xs">
            <input type="hidden" name="branch" value="<?= bankStatementEscape($currentBranch) ?>">

            <div class="lg:col-span-3">
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Bank Account</label>
                <select name="account_id" class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 outline-none focus:border-[#dc2626]">
                    <option value="">All Banks</option>
                    <?php foreach ($accounts as $account): ?>
                        <option value="<?= (int) $account['id'] ?>" <?= (string) $account['id'] === $filters['account_id'] ? 'selected' : '' ?>>
                            <?= bankStatementEscape($account['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="lg:col-span-2">
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Type</label>
                <select name="tx_type" class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 outline-none focus:border-[#dc2626]">
                    <option value="" <?= $filters['tx_type'] === '' ? 'selected' : '' ?>>All Types</option>
                    <option value="deposit" <?= $filters['tx_type'] === 'deposit' ? 'selected' : '' ?>>Deposits (+)</option>
                    <option value="withdrawal" <?= $filters['tx_type'] === 'withdrawal' ? 'selected' : '' ?>>Withdrawals (-)</option>
                </select>
            </div>

            <div class="lg:col-span-2">
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= bankStatementEscape($filters['start_date']) ?>"
                       class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 outline-none focus:border-[#dc2626]">
            </div>

            <div class="lg:col-span-2">
                <label class="block text-[11px] font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= bankStatementEscape($filters['end_date']) ?>"
                       class="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 outline-none focus:border-[#dc2626]">
            </div>

            <div class="lg:col-span-3 flex items-center gap-2">
                <button type="submit"
                        class="flex-1 py-2 px-4 rounded-lg bg-[#dc2626] hover:bg-red-700 text-white font-bold text-xs shadow-xs flex items-center justify-center gap-1.5 cursor-pointer transition-colors">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                    <span>Generate</span>
                </button>
                <a href="bank_statements.php?branch=<?= urlencode($currentBranch) ?>"
                   class="flex-1 py-2 px-4 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 font-bold text-xs flex items-center justify-center gap-1.5 transition-colors">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                    <span>Reset</span>
                </a>
            </div>
        </form>
    </div>

    <!-- 3 Summary KPI Cards -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-5">
            <span class="block text-[10px] font-extrabold uppercase tracking-wider text-emerald-600">PERIOD DEPOSITS</span>
            <span class="block text-xl font-black text-emerald-600 mt-1">+$<?= number_format($depositTotal, 2) ?></span>
            <span class="inline-flex items-center gap-1 text-[10px] font-semibold text-emerald-600 mt-1.5">
                <i data-lucide="arrow-down" class="w-3 h-3"></i>
                <span><?= number_format($depositCount) ?> transactions</span>
            </span>
        </div>

        <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-5">
            <span class="block text-[10px] font-extrabold uppercase tracking-wider text-[#dc2626]">PERIOD WITHDRAWALS</span>
            <span class="block text-xl font-black text-[#dc2626] mt-1">-$<?= number_format($withdrawalTotal, 2) ?></span>
            <span class="inline-flex items-center gap-1 text-[10px] font-semibold text-[#dc2626] mt-1.5">
                <i data-lucide="arrow-up" class="w-3 h-3"></i>
                <span><?= number_format($withdrawalCount) ?> transactions</span>
            </span>
        </div>

        <div class="rounded-xl shadow-sm p-5 text-white bg-gradient-to-r from-[#dc2626] via-[#881337] to-[#0f294a]">
            <span class="block text-[10px] font-extrabold uppercase tracking-wider text-white/80">NET PERIOD MOVEMENT</span>
            <span class="block text-xl font-black text-white mt-1">
                <?= $netMovement < 0 ? '-$' : '$' ?><?= number_format(abs($netMovement), 2) ?>
            </span>
            <span class="block text-[10px] font-semibold text-white/85 mt-1.5">
                <?= $netMovement >= 0 ? 'Net Positive Inflow' : 'Net Negative Outflow' ?>
            </span>
        </div>
    </div>

    <!-- Transaction Ledger Statement Table Card -->
    <div class="bg-white rounded-xl border border-slate-200/90 shadow-xs p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-1">
            <h2 class="text-xs font-black text-[#dc2626] flex items-center gap-1.5">
                <i data-lucide="table" class="w-3.5 h-3.5"></i>
                <span>Transaction Ledger Statement</span>
            </h2>
            <span class="text-[11px] text-slate-500 font-medium">
                Period: <strong class="text-slate-700"><?= bankStatementEscape($periodFromFmt) ?></strong> to <strong class="text-slate-700"><?= bankStatementEscape($periodToFmt) ?></strong>
            </span>
        </div>

        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-left text-xs border-collapse">
                <thead>
                    <tr class="bg-[#dc2626] text-white font-bold text-[11px]">
                        <th class="py-2.5 px-3">Date</th>
                        <th class="py-2.5 px-3">Voucher / Ref</th>
                        <th class="py-2.5 px-3">Bank Account</th>
                        <th class="py-2.5 px-3">Particulars / Party / Note</th>
                        <th class="py-2.5 px-3">Method</th>
                        <th class="py-2.5 px-3 text-right">Debit (-)</th>
                        <th class="py-2.5 px-3 text-right">Credit (+)</th>
                        <th class="py-2.5 px-3 text-right">Running Balance</th>
                        <th class="py-2.5 px-3 text-center">Slip</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($transactions)): ?>
                        <tr>
                            <td colspan="9" class="py-6 px-4 text-center text-slate-500 font-medium">
                                <span class="inline-flex items-center justify-center gap-1.5">
                                    <i data-lucide="info" class="w-3.5 h-3.5 text-slate-400"></i>
                                    <span>No bank transactions found matching the selected filter criteria.</span>
                                </span>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($transactions as $tx):
                            $particulars = trim((string) ($tx['memo'] ?: $tx['description']));
                            $sourceLabel = ucwords(str_replace('_', ' ', (string) $tx['source_type']));
                        ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-3 text-slate-600 font-mono whitespace-nowrap">
                                    <?= bankStatementEscape(date('d/m/Y', strtotime((string) $tx['entry_date']))) ?>
                                </td>
                                <td class="py-2.5 px-3 font-bold text-slate-800 whitespace-nowrap">
                                    <?= bankStatementEscape($tx['entry_no']) ?>
                                </td>
                                <td class="py-2.5 px-3 font-semibold text-slate-700 whitespace-nowrap">
                                    <?= bankStatementEscape($tx['bank_label']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-slate-700">
                                    <span class="font-medium"><?= bankStatementEscape($particulars !== '' ? $particulars : '—') ?></span>
                                    <?php if ($tx['memo'] && $tx['description'] && $tx['memo'] !== $tx['description']): ?>
                                        <span class="block text-[10px] text-slate-400"><?= bankStatementEscape($tx['description']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2.5 px-3 text-slate-600 whitespace-nowrap">
                                    <?= bankStatementEscape($sourceLabel) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right font-mono font-bold text-[#dc2626] whitespace-nowrap">
                                    <?= $tx['withdrawal_amount'] > 0 ? '-$' . number_format((float) $tx['withdrawal_amount'], 2) : '—' ?>
                                </td>
                                <td class="py-2.5 px-3 text-right font-mono font-bold text-emerald-600 whitespace-nowrap">
                                    <?= $tx['deposit_amount'] > 0 ? '+$' . number_format((float) $tx['deposit_amount'], 2) : '—' ?>
                                </td>
                                <td class="py-2.5 px-3 text-right font-mono font-black text-slate-900 whitespace-nowrap">
                                    $<?= number_format((float) $tx['running_balance'], 2) ?>
                                </td>
                                <td class="py-2.5 px-3 text-center whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-600 font-mono text-[10px]">
                                        #<?= (int) $tx['journal_entry_id'] ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<script>
function openBankStatementPrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('bank-statement-filter-form');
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
    window.open('bank_statements.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
