<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';
require_once __DIR__ . '/backend/ExpenseService.php';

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
    exit('A branch must be assigned before managing expenses.');
}
ErpAuth::requirePermission($db, 'expenses.view', $permissionBranchId);
$_GET['branch'] = $currentBranch;

function expensePageEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function expensePageRequireRowPermission(
    mysqli $db,
    array $expense,
    string $permissionCode,
    bool $allBranches,
    int $selectedBranchId
): int {
    $branchId = (int) $expense['branch_id'];
    if ($branchId <= 0 || (!$allBranches && $branchId !== $selectedBranchId)) {
        http_response_code(404);
        exit('Expense not found.');
    }
    ErpAuth::requirePermission($db, $permissionCode, $branchId);
    return $branchId;
}

$filterValues = [
    'search' => '',
    'status' => '',
    'category_id' => '',
    'date_from' => '',
    'date_to' => '',
];
foreach (array_keys($filterValues) as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key])) {
        $filterValues[$key] = trim($_GET[$key]);
    }
}
if (!in_array($filterValues['status'], ['', 'posted', 'pending_approval', 'rejected', 'voided'], true)) {
    $filterValues['status'] = '';
}
if ($filterValues['category_id'] !== '' && !ctype_digit($filterValues['category_id'])) {
    $filterValues['category_id'] = '';
}
foreach (['date_from', 'date_to'] as $dateKey) {
    if ($filterValues[$dateKey] !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $filterValues[$dateKey]);
        if ($date === false || $date->format('Y-m-d') !== $filterValues[$dateKey]) {
            $filterValues[$dateKey] = '';
        }
    }
}
if (strlen($filterValues['search']) > 100) {
    $filterValues['search'] = substr($filterValues['search'], 0, 100);
}

$returnQuery = ['branch' => $currentBranch];
foreach ($filterValues as $key => $value) {
    if ($value !== '') {
        $returnQuery[$key] = $value;
    }
}
$returnUrl = 'expenses.php?' . http_build_query($returnQuery);

$successMsg = (string) ($_SESSION['expense_success'] ?? '');
unset($_SESSION['expense_success']);
$errorMsg = '';
$editId = 0;
$formValues = [
    'expense_category_id' => '',
    'expense_date' => date('Y-m-d'),
    'amount' => '',
    'financial_account_id' => '',
    'payee' => '',
    'description' => '',
];
foreach (array_keys($formValues) as $key) {
    if (isset($_POST[$key]) && is_string($_POST[$key])) {
        $formValues[$key] = trim($_POST[$key]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        try {
            ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException($exception->getMessage());
        }

        $action = $_POST['action'] ?? '';
        if (!is_string($action)) {
            throw new InvalidArgumentException('Invalid expense action.');
        }

        if ($action === 'create') {
            if ($isSuperAdmin) {
                $branchInput = $_POST['expense_branch_id'] ?? '';
                if (!is_string($branchInput) || !ctype_digit($branchInput)) {
                    throw new InvalidArgumentException('Select a valid expense branch.');
                }
                $expenseBranchId = (int) $branchInput;
            } else {
                $expenseBranchId = $selectedBranchId;
            }
            if ($expenseBranchId <= 0) {
                throw new InvalidArgumentException('Select a valid expense branch.');
            }
            ErpAuth::requirePermission($db, 'expenses.create', $expenseBranchId);
            $createBranch = $db->prepare("SELECT id, name FROM branches WHERE id = ? AND status = 'active' LIMIT 1");
            $createBranch->execute([$expenseBranchId]);
            $activeExpenseBranch = $createBranch->get_result()->fetch_assoc();
            $createBranch->close();
            if (!$activeExpenseBranch) {
                throw new InvalidArgumentException('The selected expense branch is not active.');
            }

            $created = ExpenseService::create($db, $userId, $expenseBranchId, $_POST);
            $_SESSION['expense_success'] = 'Expense ' . $created['expense_no'] . ' posted successfully.';
            $redirectBranch = $allBranches
                ? 'All Branches'
                : (string) $activeExpenseBranch['name'];
            header('Location: expenses.php?' . http_build_query(['branch' => $redirectBranch]));
            exit;
        }

        if ($action === 'update' || $action === 'delete') {
            $expenseId = filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            if ($expenseId <= 0) {
                throw new InvalidArgumentException('Select a valid expense.');
            }
            $expenseBranchStatement = $db->prepare('SELECT id, branch_id FROM expenses WHERE id = ?');
            $expenseBranchStatement->execute([$expenseId]);
            $expenseIdentity = $expenseBranchStatement->get_result()->fetch_assoc();
            $expenseBranchStatement->close();
            if (!$expenseIdentity) {
                throw new InvalidArgumentException('The expense was not found.');
            }

            $permissionCode = $action === 'update' ? 'expenses.edit' : 'expenses.delete';
            $expenseBranchId = expensePageRequireRowPermission(
                $db,
                $expenseIdentity,
                $permissionCode,
                $allBranches,
                $selectedBranchId
            );
            if ($action === 'update') {
                $updated = ExpenseService::update($db, $userId, $expenseBranchId, $expenseId, $_POST);
                $_SESSION['expense_success'] = 'Expense ' . $updated['expense_no'] . ' updated successfully.';
            } else {
                $message = ExpenseService::delete(
                    $db,
                    $userId,
                    $expenseBranchId,
                    $expenseId,
                    $_POST['void_reason'] ?? ''
                );
                $_SESSION['expense_success'] = $message;
            }
            header('Location: ' . $returnUrl);
            exit;
        }

        throw new InvalidArgumentException('Unsupported expense action.');
    } catch (InvalidArgumentException $exception) {
        $errorMsg = $exception->getMessage();
        $editId = ($_POST['action'] ?? '') === 'update'
            ? (filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT) ?: 0)
            : 0;
    } catch (Throwable $exception) {
        error_log('Expense page operation failed: ' . $exception->getMessage());
        $errorMsg = 'The expense operation failed. No changes were saved.';
        $editId = ($_POST['action'] ?? '') === 'update'
            ? (filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT) ?: 0)
            : 0;
    }
}

$csrfToken = ErpSecurity::csrfToken();
$canCreate = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'expenses.create');
$canEdit = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'expenses.edit');
$canDelete = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'expenses.delete');
$openCreateModal = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? null) === 'create'
    && $errorMsg !== ''
    && $canCreate;

$editingExpense = null;
$editId = $editId > 0 ? $editId : (int) ($_GET['edit'] ?? 0);
if ($editId > 0) {
    $editStatement = $db->prepare(
        'SELECT e.*, b.name AS branch_name, ec.name AS category_name, fa.name AS account_name '
        . 'FROM expenses e JOIN branches b ON b.id = e.branch_id '
        . 'JOIN expense_categories ec ON ec.id = e.expense_category_id '
        . 'JOIN financial_accounts fa ON fa.id = e.financial_account_id WHERE e.id = ?'
    );
    $editStatement->execute([$editId]);
    $editingExpense = $editStatement->get_result()->fetch_assoc();
    $editStatement->close();
    if (!$editingExpense) {
        $errorMsg = 'The expense was not found.';
        $editId = 0;
    } else {
        expensePageRequireRowPermission(
            $db,
            $editingExpense,
            'expenses.edit',
            $allBranches,
            $selectedBranchId
        );
        if ($editingExpense['status'] !== 'posted') {
            $errorMsg = 'Only posted expenses can be edited.';
            $editId = 0;
            $editingExpense = null;
        } elseif ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $formValues = [
                'expense_category_id' => (string) $editingExpense['expense_category_id'],
                'expense_date' => (string) $editingExpense['expense_date'],
                'amount' => (string) $editingExpense['amount'],
                'financial_account_id' => (string) $editingExpense['financial_account_id'],
                'payee' => (string) ($editingExpense['payee'] ?? ''),
                'description' => (string) $editingExpense['description'],
            ];
        }
    }
}

$categories = $db->query(
    "SELECT ec.id, ec.name, ec.classification, ga.code AS gl_code, ga.name AS gl_name "
    . "FROM expense_categories ec JOIN gl_accounts ga ON ga.id = ec.gl_account_id "
    . "WHERE ec.status = 'active' AND ga.status = 'active' AND ga.is_postable = 1 "
    . 'ORDER BY ec.name'
)->fetch_all(MYSQLI_ASSOC);

$accountSql = 'SELECT fa.id, fa.branch_id, fa.name, fa.account_type, fa.current_balance, fa.is_main, '
    . 'fa.status, pm.name AS payment_method_name, pm.status AS payment_method_status, '
    . 'ga.status AS gl_status, ga.is_postable, b.name AS branch_name '
    . 'FROM financial_accounts fa JOIN payment_methods pm ON pm.id = fa.payment_method_id '
    . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id '
    . 'LEFT JOIN branches b ON b.id = fa.branch_id';
$accountWhere = ["(fa.status = 'active' AND pm.status = 'active' AND ga.status = 'active' AND ga.is_postable = 1)"];
$accountParams = [];
if (!$isSuperAdmin) {
    $accountWhere[] = '(fa.branch_id = ? OR fa.branch_id IS NULL)';
    $accountParams[] = $selectedBranchId;
}
$accountScope = '(' . implode(' AND ', $accountWhere) . ')';
if ($editId > 0 && $editingExpense) {
    $accountSql .= ' WHERE ' . $accountScope . ' OR fa.id = ?';
    $accountParams[] = (int) $editingExpense['financial_account_id'];
} else {
    $accountSql .= ' WHERE ' . $accountScope;
}
$accountSql .= ' ORDER BY (fa.branch_id IS NULL), fa.is_main DESC, fa.name';
$accountStatement = $db->prepare($accountSql);
$accountStatement->execute($accountParams);
$financialAccounts = $accountStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$accountStatement->close();

$filterWhere = [];
$filterParams = [];
if (!$allBranches) {
    $filterWhere[] = 'e.branch_id = ?';
    $filterParams[] = $selectedBranchId;
}
if ($filterValues['status'] !== '') {
    $filterWhere[] = 'e.status = ?';
    $filterParams[] = $filterValues['status'];
}
if ($filterValues['category_id'] !== '') {
    $filterWhere[] = 'e.expense_category_id = ?';
    $filterParams[] = (int) $filterValues['category_id'];
}
if ($filterValues['date_from'] !== '') {
    $filterWhere[] = 'e.expense_date >= ?';
    $filterParams[] = $filterValues['date_from'];
}
if ($filterValues['date_to'] !== '') {
    $filterWhere[] = 'e.expense_date <= ?';
    $filterParams[] = $filterValues['date_to'];
}
if ($filterValues['search'] !== '') {
    $filterWhere[] = '(e.expense_no LIKE ? OR e.payee LIKE ? OR e.description LIKE ?)';
    $searchPattern = '%' . $filterValues['search'] . '%';
    array_push($filterParams, $searchPattern, $searchPattern, $searchPattern);
}
$filterSql = $filterWhere ? ' WHERE ' . implode(' AND ', $filterWhere) : '';

$summaryStatement = $db->prepare(
    'SELECT COUNT(*) AS expense_count, '
    . "COALESCE(SUM(CASE WHEN e.status = 'posted' THEN e.amount ELSE 0 END), 0) AS posted_total, "
    . "SUM(CASE WHEN e.status = 'pending_approval' THEN 1 ELSE 0 END) AS pending_count "
    . 'FROM expenses e' . $filterSql
);
$summaryStatement->execute($filterParams);
$summary = $summaryStatement->get_result()->fetch_assoc();
$summaryStatement->close();

$expenseFromSql = 'FROM expenses e JOIN expense_categories ec ON ec.id = e.expense_category_id '
    . 'JOIN financial_accounts fa ON fa.id = e.financial_account_id '
    . 'JOIN payment_methods pm ON pm.id = e.payment_method_id '
    . 'JOIN branches b ON b.id = e.branch_id '
    . 'LEFT JOIN journal_entries je ON je.id = e.journal_entry_id '
    . "LEFT JOIN journal_entries reversal ON reversal.reversal_of_id = e.journal_entry_id "
    . "AND reversal.source_type = 'expense_reversal'";
$expenseListCountStatement = $db->prepare("SELECT COUNT(*) {$expenseFromSql}{$filterSql}");
$expenseListCountStatement->execute($filterParams);
$expenseListTotal = (int) $expenseListCountStatement->get_result()->fetch_row()[0];
$expenseListCountStatement->close();

$expenseSql = 'SELECT e.id, e.expense_no, e.branch_id, e.expense_category_id, e.expense_date, e.amount, '
    . 'e.payment_method_id, e.financial_account_id, e.payee, e.description, e.status, '
    . 'e.journal_entry_id, ec.name AS category_name, ec.classification, '
    . 'fa.name AS account_name, pm.name AS payment_method_name, b.name AS branch_name, '
    . 'je.entry_no AS journal_no, reversal.entry_no AS reversal_journal_no '
    . $expenseFromSql . $filterSql
    . ' ORDER BY e.expense_date DESC, e.id DESC LIMIT 80';
$expenseStatement = $db->prepare($expenseSql);
$expenseStatement->execute($filterParams);
$expenses = $expenseStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$expenseStatement->close();

$selectedFormBranchId = $selectedBranchId > 0 ? $selectedBranchId : $defaultBranchId;
if ($isSuperAdmin && isset($_POST['expense_branch_id']) && is_string($_POST['expense_branch_id'])) {
    $postedFormBranchId = filter_var($_POST['expense_branch_id'], FILTER_VALIDATE_INT);
    if ($postedFormBranchId !== false && $postedFormBranchId > 0) {
        $selectedFormBranchId = $postedFormBranchId;
    }
} elseif ($editId > 0 && $editingExpense) {
    $selectedFormBranchId = (int) $editingExpense['branch_id'];
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black text-[#c00000]">Expenses</h1>
            <p class="text-xs text-slate-500 mt-1">Record and manage branch expenses with balanced journal entries.</p>
        </div>
        <?php if ($canCreate): ?>
        <button type="button" aria-haspopup="dialog" aria-controls="create-expense-modal" onclick="openExpenseModal()" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#c00000] text-white text-xs font-bold hover:bg-red-700">
            <i data-lucide="plus" class="w-4 h-4"></i>
            Create Expense
        </button>
        <?php endif; ?>
    </div>

    <?php if ($successMsg !== ''): ?>
    <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 px-4 py-3 rounded-xl text-xs font-bold">
        <?= expensePageEscape($successMsg) ?>
    </div>
    <?php endif; ?>
    <?php if ($errorMsg !== '' && !$openCreateModal): ?>
    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl text-xs font-bold">
        <?= expensePageEscape($errorMsg) ?>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
            <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Expenses in view</p>
            <p class="text-xl font-black text-slate-900 mt-1"><?= (int) ($summary['expense_count'] ?? 0) ?></p>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
            <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Posted expense total</p>
            <p class="text-xl font-black text-slate-900 mt-1">$<?= number_format((float) ($summary['posted_total'] ?? 0), 2) ?></p>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
            <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Pending approval</p>
            <p class="text-xl font-black text-slate-900 mt-1"><?= (int) ($summary['pending_count'] ?? 0) ?></p>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5">
        <form method="GET" action="expenses.php" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 text-xs">
            <label class="font-bold text-slate-700">Branch
                <select name="branch" onchange="this.form.submit()" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <?php if ($isSuperAdmin): ?>
                    <option value="All Branches" <?= $allBranches ? 'selected' : '' ?>>All branches</option>
                    <?php endif; ?>
                    <?php foreach ($branchOptions as $branch): ?>
                    <option value="<?= expensePageEscape($branch['name']) ?>" <?= $currentBranch === $branch['name'] ? 'selected' : '' ?>>
                        <?= expensePageEscape($branch['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="font-bold text-slate-700">Search
                <input type="search" name="search" maxlength="100" value="<?= expensePageEscape($filterValues['search']) ?>" placeholder="No., payee, description" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Category
                <select name="category_id" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">All categories</option>
                    <?php foreach ($categories as $category): ?>
                    <option value="<?= (int) $category['id'] ?>" <?= $filterValues['category_id'] === (string) $category['id'] ? 'selected' : '' ?>>
                        <?= expensePageEscape($category['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="font-bold text-slate-700">Status
                <select name="status" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">All statuses</option>
                    <option value="posted" <?= $filterValues['status'] === 'posted' ? 'selected' : '' ?>>Posted</option>
                    <option value="pending_approval" <?= $filterValues['status'] === 'pending_approval' ? 'selected' : '' ?>>Pending approval</option>
                    <option value="rejected" <?= $filterValues['status'] === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="voided" <?= $filterValues['status'] === 'voided' ? 'selected' : '' ?>>Voided</option>
                </select>
            </label>
            <label class="font-bold text-slate-700">From
                <input type="date" name="date_from" value="<?= expensePageEscape($filterValues['date_from']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">To
                <input type="date" name="date_to" value="<?= expensePageEscape($filterValues['date_to']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <div class="sm:col-span-2 lg:col-span-6 flex items-center justify-end gap-2">
                <a href="expenses.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2.5 rounded-xl border border-slate-200 font-bold text-slate-600">Clear filters</a>
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-slate-800 text-white font-black hover:bg-slate-700">Apply filters</button>
            </div>
        </form>
    </div>

    <?php if (($editId === 0 && $canCreate) || ($editId > 0 && $canEdit)): ?>
    <div id="<?= $editId > 0 ? 'expense-form' : 'create-expense-modal' ?>"
         class="<?= $editId > 0
             ? 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5'
             : 'fixed inset-0 z-50 ' . ($openCreateModal ? 'flex' : 'hidden') . ' items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs' ?>"
         <?= $editId > 0 ? '' : 'onclick="if (event.target === this) closeExpenseModal()"' ?>>
        <div class="<?= $editId > 0 ? '' : 'bg-white rounded-2xl max-w-3xl w-full max-h-[90vh] overflow-y-auto p-5 shadow-2xl' ?>"
             <?= $editId > 0 ? '' : 'role="dialog" aria-modal="true" aria-labelledby="expense-form-title"' ?>>
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <h2 id="expense-form-title" class="text-sm font-black text-slate-900"><?= $editId > 0 ? 'Edit Expense' : 'Create Expense' ?></h2>
            <?php if ($editId > 0 && $editingExpense): ?>
            <span class="text-xs font-bold text-slate-500"><?= expensePageEscape($editingExpense['expense_no']) ?> · <?= expensePageEscape($editingExpense['status']) ?></span>
            <?php elseif ($editId === 0): ?>
            <button type="button" aria-label="Close dialog" onclick="closeExpenseModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 text-xl leading-none">×</button>
            <?php endif; ?>
        </div>
        <?php if ($openCreateModal): ?>
        <div role="alert" class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl text-xs font-bold">
            <?= expensePageEscape($errorMsg) ?>
        </div>
        <?php endif; ?>
        <form method="POST" action="<?= expensePageEscape($returnUrl . ($editId > 0 ? '&edit=' . $editId : '')) ?>" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
            <input type="hidden" name="csrf_token" value="<?= expensePageEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="<?= $editId > 0 ? 'update' : 'create' ?>">
            <?php if ($editId > 0): ?>
            <input type="hidden" name="expense_id" value="<?= $editId ?>">
            <?php endif; ?>

            <?php if ($isSuperAdmin && $editId === 0): ?>
            <label class="font-bold text-slate-700">Branch *
                <select name="expense_branch_id" required onchange="filterExpenseAccounts()" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <?php foreach ($activeBranches as $branch): ?>
                    <option value="<?= (int) $branch['id'] ?>" <?= $selectedFormBranchId === (int) $branch['id'] ? 'selected' : '' ?>>
                        <?= expensePageEscape($branch['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php else: ?>
            <input type="hidden" name="expense_branch_id" value="<?= $editId > 0 && $editingExpense ? (int) $editingExpense['branch_id'] : $selectedBranchId ?>">
            <div class="font-bold text-slate-700">Branch
                <div class="mt-1 px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 font-normal">
                    <?= expensePageEscape($editId > 0 && $editingExpense ? $editingExpense['branch_name'] : $currentBranch) ?>
                </div>
            </div>
            <?php endif; ?>

            <label class="font-bold text-slate-700">Expense date *
                <input type="date" name="expense_date" required max="<?= date('Y-m-d') ?>" value="<?= expensePageEscape($formValues['expense_date']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Category *
                <select name="expense_category_id" required class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">Select category</option>
                    <?php foreach ($categories as $category): ?>
                    <option value="<?= (int) $category['id'] ?>" <?= $formValues['expense_category_id'] === (string) $category['id'] ? 'selected' : '' ?>>
                        <?= expensePageEscape($category['name'] . ' · ' . ucwords(str_replace('_', ' ', $category['classification']))) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="font-bold text-slate-700">Amount *
                <input type="number" name="amount" min="0.01" step="0.01" required value="<?= expensePageEscape($formValues['amount']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Pay from account *
                <select name="financial_account_id" required class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">Select account</option>
                    <?php foreach ($financialAccounts as $account): ?>
                    <option
                        value="<?= (int) $account['id'] ?>"
                        data-branch-id="<?= $account['branch_id'] === null ? '' : (int) $account['branch_id'] ?>"
                        data-inactive="<?= $account['status'] !== 'active' || $account['payment_method_status'] !== 'active' || $account['gl_status'] !== 'active' || !(bool) $account['is_postable'] ? '1' : '0' ?>"
                        <?= $formValues['financial_account_id'] === (string) $account['id'] ? 'selected' : '' ?>
                        <?= $account['status'] !== 'active' || $account['payment_method_status'] !== 'active' || $account['gl_status'] !== 'active' || !(bool) $account['is_postable'] ? 'disabled' : '' ?>
                    >
                        <?= expensePageEscape(
                            $account['name'] . ' · ' . ucwords(str_replace('_', ' ', $account['account_type']))
                            . ' · Available $' . number_format((float) $account['current_balance'], 2)
                            . ($isSuperAdmin && $account['branch_id'] !== null ? ' · ' . ($account['branch_name'] ?? 'Branch') : '')
                        ) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <span class="block mt-1 font-normal text-slate-500">The payment method is taken from the selected account.</span>
            </label>
            <label class="font-bold text-slate-700">Payee
                <input type="text" name="payee" maxlength="120" value="<?= expensePageEscape($formValues['payee']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700 sm:col-span-2 lg:col-span-3">Description *
                <textarea name="description" rows="2" maxlength="500" required class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal"><?= expensePageEscape($formValues['description']) ?></textarea>
            </label>
            <div class="sm:col-span-2 lg:col-span-3 flex flex-wrap items-center gap-2 pt-1">
                <p class="text-[11px] text-slate-500 mr-auto">Posting updates the selected account balance and creates a journal entry in one transaction.</p>
                <?php if ($editId === 0): ?>
                <button type="button" onclick="closeExpenseModal()" class="px-4 py-2.5 rounded-xl border border-slate-200 font-bold text-slate-600">Cancel</button>
                <?php endif; ?>
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-[#c00000] text-white font-black hover:bg-red-700">
                    <?= $editId > 0 ? 'Save Changes' : 'Post Expense' ?>
                </button>
                <?php if ($editId > 0): ?>
                <a href="<?= expensePageEscape($returnUrl) ?>" class="px-4 py-2.5 rounded-xl border border-slate-200 font-bold text-slate-600">Cancel</a>
                <?php endif; ?>
            </div>
        </form>
        </div>
    </div>
    <?php elseif (!$canCreate && !$canEdit): ?>
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 text-xs text-slate-500">
        You do not have permission to create or edit expenses.
    </div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs min-w-[1050px]">
                <thead class="bg-[#c00000] text-white font-extrabold text-[10px] uppercase">
                    <tr>
                        <th class="py-3 px-4">Expense</th>
                        <th class="py-3 px-4">Date</th>
                        <?php if ($allBranches): ?><th class="py-3 px-4">Branch</th><?php endif; ?>
                        <th class="py-3 px-4">Category / payee</th>
                        <th class="py-3 px-4">Account</th>
                        <th class="py-3 px-4 text-right">Amount</th>
                        <th class="py-3 px-4">Status</th>
                        <th class="py-3 px-4">Journal</th>
                        <th class="py-3 px-4 text-center">Actions</th>
                    </tr>
                </thead>
                <tbody id="expenses-tbody" class="divide-y divide-slate-100">
                    <?php if (!$expenses): ?>
                    <tr>
                        <td colspan="<?= $allBranches ? 9 : 8 ?>" class="py-10 px-4 text-center text-slate-400 font-bold">
                            No expenses match the selected filters.
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($expenses as $expense): ?>
                    <?php
                    $rowBranchId = (int) $expense['branch_id'];
                    $rowCanEdit = $canEdit || ErpAuth::hasPermission($db, $userId, $rowBranchId, 'expenses.edit');
                    $rowCanDelete = $canDelete || ErpAuth::hasPermission($db, $userId, $rowBranchId, 'expenses.delete');
                    $statusStyle = match ($expense['status']) {
                        'posted' => 'bg-emerald-50 text-emerald-700',
                        'pending_approval' => 'bg-amber-50 text-amber-700',
                        'rejected' => 'bg-red-50 text-red-700',
                        default => 'bg-slate-100 text-slate-600',
                    };
                    ?>
                    <tr class="hover:bg-slate-50/70">
                        <td class="py-3 px-4">
                            <span class="font-black text-slate-800"><?= expensePageEscape($expense['expense_no']) ?></span>
                        </td>
                        <td class="py-3 px-4 text-slate-600"><?= expensePageEscape($expense['expense_date']) ?></td>
                        <?php if ($allBranches): ?><td class="py-3 px-4 text-slate-600"><?= expensePageEscape($expense['branch_name']) ?></td><?php endif; ?>
                        <td class="py-3 px-4">
                            <span class="font-bold text-slate-800"><?= expensePageEscape($expense['category_name']) ?></span>
                            <span class="block mt-1 text-[10px] text-slate-500"><?= expensePageEscape($expense['payee'] ?: $expense['description']) ?></span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="font-bold text-slate-700"><?= expensePageEscape($expense['account_name']) ?></span>
                            <span class="block mt-1 text-[10px] text-slate-500"><?= expensePageEscape($expense['payment_method_name']) ?></span>
                        </td>
                        <td class="py-3 px-4 text-right font-black text-slate-900">$<?= number_format((float) $expense['amount'], 2) ?></td>
                        <td class="py-3 px-4">
                            <span class="px-2 py-1 rounded-full text-[10px] font-black <?= $statusStyle ?>"><?= expensePageEscape(str_replace('_', ' ', $expense['status'])) ?></span>
                        </td>
                        <td class="py-3 px-4 text-slate-600">
                            <?= expensePageEscape($expense['journal_no'] ?? '-') ?>
                            <?php if ($expense['reversal_journal_no']): ?>
                            <span class="block mt-1 text-[10px] text-amber-700">Reversal <?= expensePageEscape($expense['reversal_journal_no']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-4">
                            <div class="flex flex-col items-center gap-1">
                                <?php if ($rowCanEdit && $expense['status'] === 'posted'): ?>
                                <a href="<?= expensePageEscape($returnUrl . '&edit=' . (int) $expense['id']) ?>" class="text-blue-700 hover:underline font-bold">Edit</a>
                                <?php endif; ?>
                                <?php if ($rowCanDelete && $expense['status'] === 'posted'): ?>
                                <form method="POST" action="<?= expensePageEscape($returnUrl) ?>" class="flex flex-col items-center gap-1" onsubmit="return confirm('Void this expense and reverse its journal entry?');">
                                    <input type="hidden" name="csrf_token" value="<?= expensePageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="expense_id" value="<?= (int) $expense['id'] ?>">
                                    <input type="text" name="void_reason" required maxlength="255" placeholder="Reason for voiding" class="w-36 px-2 py-1 rounded-lg border border-slate-200 text-[10px]">
                                    <button type="submit" class="text-red-700 hover:underline font-bold">Void</button>
                                </form>
                                <?php elseif ($rowCanDelete && in_array($expense['status'], ['pending_approval', 'rejected'], true)): ?>
                                <form method="POST" action="<?= expensePageEscape($returnUrl) ?>" onsubmit="return confirm('Delete this unposted expense?');">
                                    <input type="hidden" name="csrf_token" value="<?= expensePageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="expense_id" value="<?= (int) $expense['id'] ?>">
                                    <button type="submit" class="text-red-700 hover:underline font-bold">Delete</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs">
            <span id="expenses-list-info" class="text-slate-500 font-medium"></span>
            <button type="button" id="expenses-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more</button>
        </div>
    </div>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
const expenseReturnUrl = <?= json_encode($returnUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const expenseCsrfToken = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function escapeExpenseValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderExpenseRow(expense) {
    const statusStyles = {
        posted: 'bg-emerald-50 text-emerald-700',
        pending_approval: 'bg-amber-50 text-amber-700',
        rejected: 'bg-red-50 text-red-700',
    };
    const status = String(expense.status || '');
    const statusClass = statusStyles[status] || 'bg-slate-100 text-slate-600';
    const statusLabel = status.replace(/_/g, ' ');
    const branchCell = <?= $allBranches ? 'true' : 'false' ?>
        ? `<td class="py-3 px-4 text-slate-600">${escapeExpenseValue(expense.branch_name)}</td>`
        : '';
    let actions = '';
    if (status === 'posted' && expense.can_edit) {
        actions += `<a href="${escapeExpenseValue(expenseReturnUrl)}&edit=${Number(expense.id)}" class="text-blue-700 hover:underline font-bold">Edit</a>`;
    }
    if (expense.can_delete && status === 'posted') {
        actions += `<form method="POST" action="${escapeExpenseValue(expenseReturnUrl)}" class="flex flex-col items-center gap-1" onsubmit="return confirm('Void this expense and reverse its journal entry?');"><input type="hidden" name="csrf_token" value="${escapeExpenseValue(expenseCsrfToken)}"><input type="hidden" name="action" value="delete"><input type="hidden" name="expense_id" value="${Number(expense.id)}"><input type="text" name="void_reason" required maxlength="255" placeholder="Reason for voiding" class="w-36 px-2 py-1 rounded-lg border border-slate-200 text-[10px]"><button type="submit" class="text-red-700 hover:underline font-bold">Void</button></form>`;
    } else if (expense.can_delete && ['pending_approval', 'rejected'].includes(status)) {
        actions += `<form method="POST" action="${escapeExpenseValue(expenseReturnUrl)}" onsubmit="return confirm('Delete this unposted expense?');"><input type="hidden" name="csrf_token" value="${escapeExpenseValue(expenseCsrfToken)}"><input type="hidden" name="action" value="delete"><input type="hidden" name="expense_id" value="${Number(expense.id)}"><button type="submit" class="text-red-700 hover:underline font-bold">Delete</button></form>`;
    }
    if (!actions) actions = '<span class="text-slate-400">—</span>';

    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50/70';
    row.innerHTML = `
        <td class="py-3 px-4"><span class="font-black text-slate-800">${escapeExpenseValue(expense.expense_no)}</span></td>
        <td class="py-3 px-4 text-slate-600">${escapeExpenseValue(expense.expense_date)}</td>
        ${branchCell}
        <td class="py-3 px-4"><span class="font-bold text-slate-800">${escapeExpenseValue(expense.category_name)}</span><span class="block mt-1 text-[10px] text-slate-500">${escapeExpenseValue(expense.payee || expense.description)}</span></td>
        <td class="py-3 px-4"><span class="font-bold text-slate-700">${escapeExpenseValue(expense.account_name)}</span><span class="block mt-1 text-[10px] text-slate-500">${escapeExpenseValue(expense.payment_method_name)}</span></td>
        <td class="py-3 px-4 text-right font-black text-slate-900">$${Number(expense.amount || 0).toFixed(2)}</td>
        <td class="py-3 px-4"><span class="px-2 py-1 rounded-full text-[10px] font-black ${statusClass}">${escapeExpenseValue(statusLabel)}</span></td>
        <td class="py-3 px-4 text-slate-600">${escapeExpenseValue(expense.journal_no || '-')}${expense.reversal_journal_no ? `<span class="block mt-1 text-[10px] text-amber-700">Reversal ${escapeExpenseValue(expense.reversal_journal_no)}</span>` : ''}</td>
        <td class="py-3 px-4"><div class="flex flex-col items-center gap-1">${actions}</div></td>`;
    return row;
}

window.initLazyList({
    endpoint: 'api/list_expenses.php',
    cacheNamespace: 'expenses',
    userId: <?= (int) $userId ?>,
    tbodyId: 'expenses-tbody',
    infoId: 'expenses-list-info',
    buttonId: 'expenses-load-more',
    initialCount: <?= count($expenses) ?>,
    total: <?= $expenseListTotal ?>,
    hasMore: <?= $expenseListTotal > count($expenses) ? 'true' : 'false' ?>,
    params: <?= json_encode(array_merge(['branch' => $currentBranch], $filterValues), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderExpenseRow,
    onRows: () => window.lucide?.createIcons(),
    onError: (error) => alert(`Could not load more expenses: ${error.message}`),
});

document.querySelectorAll('form[method="POST"]').forEach((form) => {
    form.addEventListener('submit', () => {
        window.clearLazyListCache('expenses');
        window.clearLazyListCache('financial_accounts');
        window.clearLazyListCache('bank_statements');
    });
});

function filterExpenseAccounts() {
    const branchSelect = document.querySelector('[name="expense_branch_id"]');
    const accountSelect = document.querySelector('[name="financial_account_id"]');
    if (!branchSelect || !accountSelect) return;

    const branchId = branchSelect.value;
    let firstMatch = '';
    let selectionMatches = false;
    Array.from(accountSelect.options).forEach(function(option) {
        if (!option.value) return;
        const accountBranchId = option.dataset.branchId || '';
        const matches = accountBranchId === '' || accountBranchId === branchId;
        const active = option.dataset.inactive !== '1';
        option.hidden = !matches;
        option.disabled = !matches || !active;
        if (matches && active && firstMatch === '') firstMatch = option.value;
        if (matches && active && option.selected) selectionMatches = true;
    });
    if (!selectionMatches && firstMatch !== '') accountSelect.value = firstMatch;
}

function openExpenseModal() {
    const modal = document.getElementById('create-expense-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    modal.querySelector('[name="expense_date"]')?.focus();
}

function closeExpenseModal() {
    const modal = document.getElementById('create-expense-modal');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') closeExpenseModal();
});

document.addEventListener('DOMContentLoaded', filterExpenseAccounts);
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
