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
$branchOptions = $isSuperAdmin
    ? $activeBranches
    : array_values(array_filter(
        $activeBranches,
        static fn(array $branch): bool => ErpAuth::canAccessBranch($db, $userId, (int) $branch['id'])
    ));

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

foreach (['account_id', 'date_from', 'date_to', 'search'] as $queryKey) {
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

$filters = [
    'account_id' => isset($_GET['account_id']) && is_string($_GET['account_id']) ? trim($_GET['account_id']) : '',
    'date_from' => isset($_GET['date_from']) && is_string($_GET['date_from'])
        ? trim($_GET['date_from'])
        : date('Y-m-01'),
    'date_to' => isset($_GET['date_to']) && is_string($_GET['date_to'])
        ? trim($_GET['date_to'])
        : date('Y-m-d'),
    'search' => isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '',
];
foreach (['date_from', 'date_to'] as $dateKey) {
    if ($filters[$dateKey] !== '' && !bankStatementValidDate($filters[$dateKey])) {
        http_response_code(400);
        exit('Invalid statement date.');
    }
}
if ($filters['date_from'] !== '' && $filters['date_to'] !== '' && $filters['date_from'] > $filters['date_to']) {
    http_response_code(400);
    exit('The statement start date cannot be after its end date.');
}
if (strlen($filters['search']) > 100) {
    $filters['search'] = substr($filters['search'], 0, 100);
}
if ($filters['account_id'] !== '' && !ctype_digit($filters['account_id'])) {
    http_response_code(400);
    exit('Invalid bank account.');
}

$accountSql = "SELECT fa.id, fa.branch_id, fa.name, fa.bank_name, fa.account_no, fa.account_name, "
    . "fa.opening_balance, fa.current_balance, b.name AS branch_name "
    . "FROM financial_accounts fa LEFT JOIN branches b ON b.id = fa.branch_id "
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

if ($filters['account_id'] === '' && $accounts) {
    $filters['account_id'] = (string) $accounts[0]['id'];
}
$selectedAccount = null;
foreach ($accounts as $account) {
    if ((string) $account['id'] === $filters['account_id']) {
        $selectedAccount = $account;
        break;
    }
}
if ($filters['account_id'] !== '' && $selectedAccount === null) {
    http_response_code(404);
    exit('Bank account not found.');
}

$transactions = [];
$openingBalance = 0.0;
$debitTotal = 0.0;
$creditTotal = 0.0;
$closingBalance = 0.0;
$runningBalance = 0.0;
$transactionCount = 0;
$rowLimit = 10000;

if ($selectedAccount !== null) {
    $accountId = (int) $selectedAccount['id'];
    $openingSql = "SELECT fa.opening_balance + COALESCE(SUM("
        . 'CASE WHEN je.id IS NOT NULL THEN jl.debit - jl.credit ELSE 0 END), 0) '
        . 'FROM financial_accounts fa '
        . 'LEFT JOIN journal_lines jl ON jl.financial_account_id = fa.id '
        . 'LEFT JOIN journal_entries je ON je.id = jl.journal_entry_id';
    $openingParams = [];
    if ($filters['date_from'] !== '') {
        $openingSql .= ' AND je.entry_date < ?';
        $openingParams[] = $filters['date_from'];
    }
    $openingSql .= ' WHERE fa.id = ?';
    $openingParams[] = $accountId;
    $openingStatement = $db->prepare($openingSql);
    $openingStatement->execute($openingParams);
    $openingBalance = (float) $openingStatement->get_result()->fetch_row()[0];
    $openingStatement->close();

    $movementWhere = ['jl.financial_account_id = ?'];
    $movementParams = [$accountId];
    if ($filters['date_from'] !== '') {
        $movementWhere[] = 'je.entry_date >= ?';
        $movementParams[] = $filters['date_from'];
    }
    if ($filters['date_to'] !== '') {
        $movementWhere[] = 'je.entry_date <= ?';
        $movementParams[] = $filters['date_to'];
    }
    $movementSql = 'SELECT jl.id, jl.line_no, jl.debit, jl.credit, jl.memo, je.id AS journal_entry_id, '
        . 'je.entry_no, je.entry_date, je.source_type, je.source_id, je.description, je.status AS journal_status '
        . 'FROM journal_lines jl JOIN journal_entries je ON je.id = jl.journal_entry_id '
        . 'WHERE ' . implode(' AND ', $movementWhere)
        . ' ORDER BY je.entry_date, je.id, jl.line_no LIMIT ' . $rowLimit;
    $movementStatement = $db->prepare($movementSql);
    $movementStatement->execute($movementParams);
    $transactions = $movementStatement->get_result()->fetch_all(MYSQLI_ASSOC);
    $movementStatement->close();

    $runningBalance = $openingBalance;
    foreach ($transactions as &$transaction) {
        $transaction['running_balance'] = $runningBalance + (float) $transaction['debit'] - (float) $transaction['credit'];
        $runningBalance = $transaction['running_balance'];
        $debitTotal += (float) $transaction['debit'];
        $creditTotal += (float) $transaction['credit'];
    }
    unset($transaction);
    $transactionCount = count($transactions);
    $closingBalance = $runningBalance;

    if ($filters['search'] !== '') {
        $search = $filters['search'];
        $transactions = array_values(array_filter(
            $transactions,
            static function (array $transaction) use ($search): bool {
                $haystack = implode(' ', [
                    (string) $transaction['entry_no'],
                    (string) $transaction['source_type'],
                    (string) $transaction['description'],
                    (string) ($transaction['memo'] ?? ''),
                ]);
                return stripos($haystack, $search) !== false;
            }
        ));
    }
}

$returnQuery = ['branch' => $currentBranch];
foreach ($filters as $key => $value) {
    if ($value !== '') {
        $returnQuery[$key] = $value;
    }
}
$pageUrl = 'bank_statements.php?' . http_build_query($returnQuery);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!$selectedAccount) {
        http_response_code(400);
        exit('Select a bank account before exporting.');
    }
    ErpAuth::requirePermission($db, 'banking.export', $permissionBranchId);
    if ($transactionCount === $rowLimit) {
        http_response_code(413);
        exit('The statement exceeds the export limit. Narrow the date range or search.');
    }
    $filename = 'bank-statement-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $selectedAccount['name'])
        . '-' . ($filters['date_from'] ?: 'start') . '-to-' . ($filters['date_to'] ?: 'today') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to open statement export stream.');
    }
    fwrite($output, "\xEF\xBB\xBF");
    $csvText = static function (string $value): string {
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'" . $value : $value;
    };
    $writeCsvRow = static function (array $row) use ($output): void {
        if (fputcsv($output, $row, ',', '"', '') === false) {
            throw new RuntimeException('Unable to write bank statement CSV data.');
        }
    };
    $writeCsvRow(['Bank statement (ERP journal ledger)', $csvText((string) $selectedAccount['name'])]);
    $writeCsvRow(['Branch', $csvText((string) ($selectedAccount['branch_name'] ?? 'Company-wide'))]);
    $writeCsvRow(['Period from', $filters['date_from'] ?: 'All dates']);
    $writeCsvRow(['Period to', $filters['date_to'] ?: 'All dates']);
    $writeCsvRow(['Search filter', $csvText($filters['search'])]);
    $writeCsvRow(['Opening balance', number_format($openingBalance, 2, '.', '')]);
    $writeCsvRow(['Period debits', number_format($debitTotal, 2, '.', '')]);
    $writeCsvRow(['Period credits', number_format($creditTotal, 2, '.', '')]);
    $writeCsvRow(['Date', 'Journal no.', 'Journal status', 'Source', 'Description', 'Debit', 'Credit', 'Running balance']);
    foreach ($transactions as $transaction) {
        $writeCsvRow([
            $transaction['entry_date'],
            $csvText((string) $transaction['entry_no']),
            $csvText((string) $transaction['journal_status']),
            $csvText((string) $transaction['source_type']),
            $csvText((string) ($transaction['memo'] ?: $transaction['description'])),
            number_format((float) $transaction['debit'], 2, '.', ''),
            number_format((float) $transaction['credit'], 2, '.', ''),
            number_format((float) $transaction['running_balance'], 2, '.', ''),
        ]);
    }
    $writeCsvRow(['Closing balance', number_format($closingBalance, 2, '.', '')]);
    fclose($output);
    exit;
}

$visibleTransactionTotal = count($transactions);
$statementRows = array_slice($transactions, 0, 80);

$canExport = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'banking.export');
$currentBalance = $selectedAccount === null ? 0.0 : (float) $selectedAccount['current_balance'];
$ledgerBalanceStatement = null;
if ($selectedAccount !== null) {
    $ledgerBalanceStatement = $db->prepare(
        "SELECT fa.opening_balance + COALESCE(SUM("
        . 'CASE WHEN je.id IS NOT NULL THEN jl.debit - jl.credit ELSE 0 END), 0) '
        . 'FROM financial_accounts fa '
        . 'LEFT JOIN journal_lines jl ON jl.financial_account_id = fa.id '
        . 'LEFT JOIN journal_entries je ON je.id = jl.journal_entry_id '
        . 'WHERE fa.id = ?'
    );
    $ledgerBalanceStatement->execute([(int) $selectedAccount['id']]);
    $ledgerBalance = (float) $ledgerBalanceStatement->get_result()->fetch_row()[0];
    $ledgerBalanceStatement->close();
} else {
    $ledgerBalance = 0.0;
}
$balanceDifference = $currentBalance - $ledgerBalance;

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black text-[#c00000]">Bank Statements</h1>
            <p class="text-xs text-slate-500 mt-1">Review bank-account ledger activity, including journal reversals.</p>
        </div>
        <?php if ($canExport && $selectedAccount !== null): ?>
        <a href="<?= bankStatementEscape($pageUrl . '&export=csv') ?>" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-slate-200 bg-white text-slate-700 text-xs font-bold hover:bg-slate-50">
            Export CSV
        </a>
        <?php endif; ?>
    </div>

    <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-xs text-blue-800">
        This report includes ERP journal entries linked to bank accounts, including reversed entries and their correcting journals. It does not import external bank files or mark items as reconciled.
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5">
        <form method="GET" action="bank_statements.php" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 text-xs">
            <?php if ($isSuperAdmin): ?>
            <label class="font-bold text-slate-700">Branch
                <select name="branch" onchange="changeBankStatementBranch(this)" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="All Branches" <?= $allBranches ? 'selected' : '' ?>>All branches</option>
                    <?php foreach ($activeBranches as $branch): ?>
                    <option value="<?= bankStatementEscape($branch['name']) ?>" <?= $currentBranch === $branch['name'] ? 'selected' : '' ?>>
                        <?= bankStatementEscape($branch['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php else: ?>
            <input type="hidden" name="branch" value="<?= bankStatementEscape($currentBranch) ?>">
            <?php endif; ?>
            <label class="font-bold text-slate-700">Bank account
                <select name="account_id" required class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">Select a bank account</option>
                    <?php foreach ($accounts as $account): ?>
                    <option value="<?= (int) $account['id'] ?>" <?= (string) $account['id'] === $filters['account_id'] ? 'selected' : '' ?>>
                        <?= bankStatementEscape($account['name'] . ($account['branch_name'] ? ' · ' . $account['branch_name'] : ' · Company-wide')) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="font-bold text-slate-700">From
                <input type="date" name="date_from" value="<?= bankStatementEscape($filters['date_from']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">To
                <input type="date" name="date_to" value="<?= bankStatementEscape($filters['date_to']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Search
                <input type="search" name="search" maxlength="100" value="<?= bankStatementEscape($filters['search']) ?>" placeholder="Journal, source, description" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
                <span class="mt-1 block font-normal text-slate-500">Filters visible rows; balances cover the full period.</span>
            </label>
            <div class="flex items-end gap-2">
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-slate-800 text-white font-black hover:bg-slate-700">View statement</button>
                <a href="bank_statements.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2.5 rounded-xl border border-slate-200 font-bold text-slate-600">Reset</a>
            </div>
        </form>
    </div>

    <?php if ($selectedAccount !== null): ?>
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
            <div>
                <h2 class="text-sm font-black text-slate-900"><?= bankStatementEscape($selectedAccount['name']) ?></h2>
                <p class="mt-1 text-[11px] text-slate-500">
                    <?= bankStatementEscape($selectedAccount['bank_name'] ?: 'Bank account') ?>
                    <?= $selectedAccount['account_no'] ? ' · ' . bankStatementEscape($selectedAccount['account_no']) : '' ?>
                    <?= $selectedAccount['branch_name'] ? ' · ' . bankStatementEscape($selectedAccount['branch_name']) : ' · Company-wide' ?>
                </p>
            </div>
            <p class="text-[11px] text-slate-500"><?= bankStatementEscape($filters['date_from'] ?: 'All dates') ?> through <?= bankStatementEscape($filters['date_to'] ?: 'All dates') ?></p>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
            <div class="rounded-xl bg-slate-50 p-3">
                <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Opening balance</p>
                <p class="mt-1 text-sm font-black text-slate-900">$<?= number_format($openingBalance, 2) ?></p>
            </div>
            <div class="rounded-xl bg-emerald-50 p-3">
                <p class="text-[10px] font-extrabold uppercase tracking-wider text-emerald-700">Credits</p>
                <p class="mt-1 text-sm font-black text-emerald-800">$<?= number_format($creditTotal, 2) ?></p>
            </div>
            <div class="rounded-xl bg-red-50 p-3">
                <p class="text-[10px] font-extrabold uppercase tracking-wider text-red-700">Debits</p>
                <p class="mt-1 text-sm font-black text-red-800">$<?= number_format($debitTotal, 2) ?></p>
            </div>
            <div class="rounded-xl bg-slate-50 p-3">
                <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Statement closing balance</p>
                <p class="mt-1 text-sm font-black text-slate-900">$<?= number_format($closingBalance, 2) ?></p>
            </div>
            <div class="rounded-xl bg-slate-50 p-3">
                <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Account balance now</p>
                <p class="mt-1 text-sm font-black text-slate-900">$<?= number_format($currentBalance, 2) ?></p>
            </div>
            <div class="rounded-xl <?= abs($balanceDifference) < 0.005 ? 'bg-emerald-50' : 'bg-amber-50' ?> p-3">
                <p class="text-[10px] font-extrabold uppercase tracking-wider <?= abs($balanceDifference) < 0.005 ? 'text-emerald-700' : 'text-amber-700' ?>">Account-to-ledger variance</p>
                <p class="mt-1 text-sm font-black <?= abs($balanceDifference) < 0.005 ? 'text-emerald-800' : 'text-amber-800' ?>">$<?= number_format($balanceDifference, 2) ?></p>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs min-w-[900px]">
                <thead class="bg-[#c00000] text-white font-extrabold text-[10px] uppercase">
                    <tr>
                        <th class="py-3 px-4">Date</th>
                        <th class="py-3 px-4">Journal</th>
                        <th class="py-3 px-4">Journal status</th>
                        <th class="py-3 px-4">Source</th>
                        <th class="py-3 px-4">Description</th>
                        <th class="py-3 px-4 text-right">Debit</th>
                        <th class="py-3 px-4 text-right">Credit</th>
                        <th class="py-3 px-4 text-right">Running balance</th>
                    </tr>
                </thead>
                <tbody id="bank-statement-tbody" class="divide-y divide-slate-100">
                    <?php if (!$statementRows): ?>
                    <tr><td colspan="8" class="py-10 px-4 text-center text-slate-400 font-bold">No bank-account transactions match this statement period.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($statementRows as $transaction): ?>
                    <tr class="hover:bg-slate-50/70">
                        <td class="py-3 px-4 text-slate-600"><?= bankStatementEscape($transaction['entry_date']) ?></td>
                        <td class="py-3 px-4 font-bold text-slate-800"><?= bankStatementEscape($transaction['entry_no']) ?></td>
                        <td class="py-3 px-4 text-slate-600"><?= bankStatementEscape($transaction['journal_status']) ?></td>
                        <td class="py-3 px-4 text-slate-600"><?= bankStatementEscape(str_replace('_', ' ', $transaction['source_type'])) ?></td>
                        <td class="py-3 px-4">
                            <span class="font-medium text-slate-700"><?= bankStatementEscape($transaction['memo'] ?: $transaction['description']) ?></span>
                            <?php if ($transaction['memo'] && $transaction['memo'] !== $transaction['description']): ?>
                            <span class="block mt-1 text-[10px] text-slate-400"><?= bankStatementEscape($transaction['description']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-4 text-right text-red-700"><?= (float) $transaction['debit'] > 0 ? '$' . number_format((float) $transaction['debit'], 2) : '—' ?></td>
                        <td class="py-3 px-4 text-right text-emerald-700"><?= (float) $transaction['credit'] > 0 ? '$' . number_format((float) $transaction['credit'], 2) : '—' ?></td>
                        <td class="py-3 px-4 text-right font-black text-slate-900">$<?= number_format((float) $transaction['running_balance'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs">
            <span id="bank-statement-list-info" class="text-slate-500 font-medium"></span>
            <button type="button" id="bank-statement-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more</button>
        </div>
        <?php if ($transactionCount === $rowLimit): ?>
        <p class="px-4 py-3 border-t border-slate-100 text-[11px] text-amber-700">The report reached its 10,000-row limit. Narrow the date range or search to view/export the full period.</p>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-10 text-center text-sm font-bold text-slate-500">
        No bank accounts are available for this branch.
    </div>
    <?php endif; ?>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function escapeBankStatementValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderBankStatementRow(transaction) {
    const debit = Number(transaction.debit || 0);
    const credit = Number(transaction.credit || 0);
    const memo = transaction.memo || transaction.description || '';
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50/70';
    row.innerHTML = `
        <td class="py-3 px-4 text-slate-600">${escapeBankStatementValue(transaction.entry_date)}</td>
        <td class="py-3 px-4 font-bold text-slate-800">${escapeBankStatementValue(transaction.entry_no)}</td>
        <td class="py-3 px-4 text-slate-600">${escapeBankStatementValue(transaction.journal_status)}</td>
        <td class="py-3 px-4 text-slate-600">${escapeBankStatementValue(String(transaction.source_type || '').replace(/_/g, ' '))}</td>
        <td class="py-3 px-4"><span class="font-medium text-slate-700">${escapeBankStatementValue(memo)}</span>${transaction.memo && transaction.memo !== transaction.description ? `<span class="block mt-1 text-[10px] text-slate-400">${escapeBankStatementValue(transaction.description)}</span>` : ''}</td>
        <td class="py-3 px-4 text-right text-red-700">${debit > 0 ? `$${debit.toFixed(2)}` : '—'}</td>
        <td class="py-3 px-4 text-right text-emerald-700">${credit > 0 ? `$${credit.toFixed(2)}` : '—'}</td>
        <td class="py-3 px-4 text-right font-black text-slate-900">$${Number(transaction.running_balance || 0).toFixed(2)}</td>`;
    return row;
}

<?php if ($selectedAccount !== null): ?>
window.initLazyList({
    endpoint: 'api/list_bank_statement.php',
    cacheNamespace: 'bank_statements',
    userId: <?= (int) $userId ?>,
    tbodyId: 'bank-statement-tbody',
    infoId: 'bank-statement-list-info',
    buttonId: 'bank-statement-load-more',
    initialCount: <?= count($statementRows) ?>,
    total: <?= $visibleTransactionTotal ?>,
    hasMore: <?= $visibleTransactionTotal > count($statementRows) ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'branch' => $currentBranch,
        'account_id' => $filters['account_id'],
        'date_from' => $filters['date_from'],
        'date_to' => $filters['date_to'],
        'search' => $filters['search'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderBankStatementRow,
    onError: (error) => alert(`Could not load more bank statement rows: ${error.message}`),
});
<?php endif; ?>

function changeBankStatementBranch(branchSelect) {
    const accountSelect = branchSelect.form.querySelector('[name="account_id"]');
    if (accountSelect) accountSelect.value = '';
    branchSelect.form.submit();
}
</script>
