<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/lazy_list_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    lazyListRespond(['success' => false, 'error' => 'GET is required.'], 405);
}

$offset = lazyListOffset();
$db = erp_db();
$branch = lazyListRequireBranch($db, $lazyListUser, 'banking.view');
$accountId = lazyListString('account_id', 20);
$dateFrom = lazyListDate('date_from');
$dateTo = lazyListDate('date_to');
$search = lazyListString('search', 100);
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    lazyListRespond(['success' => false, 'error' => 'Statement start date cannot be after its end date.'], 400);
}
if ($accountId === '' || !ctype_digit($accountId) || (int) $accountId <= 0) {
    lazyListRespond(['success' => false, 'error' => 'Select a valid bank account.'], 400);
}

$accountQuery = "SELECT fa.id FROM financial_accounts fa "
    . "WHERE fa.account_type = 'bank' AND fa.status != 'closed'";
$accountParams = [];
if ($branch['id'] > 0) {
    $accountQuery .= ' AND fa.branch_id = ?';
    $accountParams[] = $branch['id'];
}
$accountQuery .= ' AND fa.id = ? LIMIT 1';
$accountParams[] = (int) $accountId;
$accountStatement = $db->prepare($accountQuery);
$accountStatement->execute($accountParams);
$selectedAccountId = (int) ($accountStatement->get_result()->fetch_column() ?: 0);
$accountStatement->close();
if ($selectedAccountId <= 0) {
    lazyListRespond(['success' => false, 'error' => 'Bank account not found.'], 404);
}

$openingSql = 'SELECT fa.opening_balance + COALESCE(SUM('
    . 'CASE WHEN je.id IS NOT NULL THEN jl.debit - jl.credit ELSE 0 END), 0) '
    . 'FROM financial_accounts fa '
    . 'LEFT JOIN journal_lines jl ON jl.financial_account_id = fa.id '
    . 'LEFT JOIN journal_entries je ON je.id = jl.journal_entry_id';
$openingParams = [];
if ($dateFrom !== '') {
    $openingSql .= ' AND je.entry_date < ?';
    $openingParams[] = $dateFrom;
}
$openingSql .= ' WHERE fa.id = ?';
$openingParams[] = $selectedAccountId;
$openingStatement = $db->prepare($openingSql);
$openingStatement->execute($openingParams);
$runningBalance = (float) $openingStatement->get_result()->fetch_row()[0];
$openingStatement->close();

$movementWhere = ['jl.financial_account_id = ?'];
$movementParams = [$selectedAccountId];
if ($dateFrom !== '') {
    $movementWhere[] = 'je.entry_date >= ?';
    $movementParams[] = $dateFrom;
}
if ($dateTo !== '') {
    $movementWhere[] = 'je.entry_date <= ?';
    $movementParams[] = $dateTo;
}
$movementSql = 'SELECT jl.id, jl.line_no, jl.debit, jl.credit, jl.memo, je.id AS journal_entry_id, '
    . 'je.entry_no, je.entry_date, je.source_type, je.source_id, je.description, je.status AS journal_status '
    . 'FROM journal_lines jl JOIN journal_entries je ON je.id = jl.journal_entry_id '
    . 'WHERE ' . implode(' AND ', $movementWhere)
    . ' ORDER BY je.entry_date, je.id, jl.line_no LIMIT 10000';
$movementStatement = $db->prepare($movementSql);
$movementStatement->execute($movementParams);
$transactions = $movementStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$movementStatement->close();

foreach ($transactions as &$transaction) {
    $runningBalance += (float) $transaction['debit'] - (float) $transaction['credit'];
    $transaction['running_balance'] = $runningBalance;
}
unset($transaction);

if ($search !== '') {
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

$total = count($transactions);
$rows = array_slice($transactions, $offset, 80);

lazyListRespond([
    'success' => true,
    'rows' => $rows,
    'total' => $total,
    'has_more' => $offset + count($rows) < $total,
]);
