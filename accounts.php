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
    exit('A branch must be assigned before managing financial accounts.');
}
ErpAuth::requirePermission($db, 'banking.view', $permissionBranchId);

$_GET['branch'] = $currentBranch;
$typeFilter = $_GET['type'] ?? '';
if (!is_string($typeFilter) || !in_array($typeFilter, ['', 'cash', 'bank', 'mobile_wallet'], true)) {
    $typeFilter = '';
}
$_GET['type'] = $typeFilter;

function accountPageEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function accountPageValue(string $key, int $maxLength, bool $required = false): ?string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        throw new InvalidArgumentException('Invalid account form value.');
    }
    $value = trim($value);
    if ($required && $value === '') {
        throw new InvalidArgumentException('Account name is required.');
    }
    if (strlen($value) > $maxLength) {
        throw new InvalidArgumentException('An account field exceeds its maximum length.');
    }
    return $value === '' ? null : $value;
}

function accountPageValidateReferences(
    mysqli $db,
    int $paymentMethodId,
    int $glAccountId,
    string $accountType
): void
{
    $methodCodesByType = [
        'cash' => ['cash'],
        'bank' => ['bank'],
        'mobile_wallet' => ['zaad', 'edahab'],
    ];
    $glCodesByType = [
        'cash' => '1010',
        'bank' => '1020',
        'mobile_wallet' => '1030',
    ];
    if (!isset($methodCodesByType[$accountType], $glCodesByType[$accountType])) {
        throw new InvalidArgumentException('Select a valid account type.');
    }

    $methodStatement = $db->prepare(
        "SELECT code FROM payment_methods WHERE id = ? AND status = 'active' LIMIT 1"
    );
    $methodStatement->execute([$paymentMethodId]);
    $method = $methodStatement->get_result()->fetch_assoc();
    $methodStatement->close();
    if (!$method || !in_array($method['code'], $methodCodesByType[$accountType], true)) {
        throw new InvalidArgumentException('Select an active payment method for this account type.');
    }

    $glStatement = $db->prepare(
        "SELECT id FROM gl_accounts WHERE id = ? AND code = ? AND account_type = 'asset' "
        . "AND status = 'active' AND is_postable = 1 LIMIT 1"
    );
    $glStatement->execute([$glAccountId, $glCodesByType[$accountType]]);
    $glExists = $glStatement->get_result()->num_rows === 1;
    $glStatement->close();
    if (!$glExists) {
        throw new InvalidArgumentException('Select an active, postable asset account.');
    }
}

function accountPageRequireManagePermission(
    mysqli $db,
    array $account,
    bool $isSuperAdmin,
    bool $allBranches,
    int $selectedBranchId,
    int $fallbackBranchId,
    string $action
): void {
    $accountBranchId = $account['branch_id'] === null ? 0 : (int) $account['branch_id'];
    if ($accountBranchId === 0 && !$isSuperAdmin) {
        http_response_code(403);
        exit('Forbidden');
    }
    if (!$allBranches && $accountBranchId > 0 && $accountBranchId !== $selectedBranchId) {
        http_response_code(404);
        exit('Financial account not found.');
    }

    ErpAuth::requirePermission(
        $db,
        'banking.' . $action,
        $accountBranchId > 0 ? $accountBranchId : $fallbackBranchId
    );
}

$successMsg = (string) ($_SESSION['account_success'] ?? '');
unset($_SESSION['account_success']);
$errorMsg = '';
$transactionStarted = false;
$editId = 0;
$formValues = [
    'name' => '',
    'account_type' => $typeFilter !== '' ? $typeFilter : 'cash',
    'payment_method_id' => '',
    'gl_account_id' => '',
    'bank_name' => '',
    'account_no' => '',
    'account_name' => '',
    'merchant_no' => '',
    'status' => 'active',
    'is_main' => '0',
];

foreach (array_keys($formValues) as $key) {
    if (isset($_POST[$key]) && is_string($_POST[$key])) {
        $formValues[$key] = trim($_POST[$key]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        $action = $_POST['action'] ?? '';
        if (!is_string($action)) {
            throw new InvalidArgumentException('Invalid account action.');
        }

        if ($action === 'create') {
            if ($isSuperAdmin) {
                $branchInput = $_POST['branch_id'] ?? '';
                if (!is_string($branchInput) || ($branchInput !== '' && !ctype_digit($branchInput))) {
                    throw new InvalidArgumentException('Select a valid branch.');
                }
                $accountBranchId = $branchInput === '' ? null : (int) $branchInput;
            } else {
                $accountBranchId = $selectedBranchId;
            }

            if ($accountBranchId === null && !$isSuperAdmin) {
                http_response_code(403);
                exit('Forbidden');
            }
            if ($accountBranchId !== null) {
                ErpAuth::requirePermission($db, 'banking.create', $accountBranchId);
                $activeBranchStatement = $db->prepare(
                    "SELECT id FROM branches WHERE id = ? AND status = 'active' LIMIT 1"
                );
                $activeBranchStatement->execute([$accountBranchId]);
                $branchExists = $activeBranchStatement->get_result()->num_rows === 1;
                $activeBranchStatement->close();
                if (!$branchExists) {
                    throw new InvalidArgumentException('Select an active branch.');
                }
            } else {
                ErpAuth::requirePermission($db, 'banking.create', $permissionBranchId);
            }

            $accountType = accountPageValue('account_type', 20, true);
            if (!in_array($accountType, ['cash', 'bank', 'mobile_wallet'], true)) {
                throw new InvalidArgumentException('Select a valid account type.');
            }
            $name = accountPageValue('name', 100, true);
            $paymentMethodId = filter_var($_POST['payment_method_id'] ?? null, FILTER_VALIDATE_INT);
            $glAccountId = filter_var($_POST['gl_account_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$paymentMethodId || !$glAccountId) {
                throw new InvalidArgumentException('Select a payment method and general-ledger account.');
            }
            accountPageValidateReferences($db, $paymentMethodId, $glAccountId, $accountType);

            $bankName = accountPageValue('bank_name', 100);
            $accountNo = accountPageValue('account_no', 50);
            $accountName = accountPageValue('account_name', 100);
            $merchantNo = accountPageValue('merchant_no', 30);
            $isMain = isset($_POST['is_main']) ? 1 : 0;
            if ($isMain) {
                $db->begin_transaction();
                $transactionStarted = true;
                $methodLock = $db->prepare('SELECT id FROM payment_methods WHERE id = ? FOR UPDATE');
                $methodLock->execute([$paymentMethodId]);
                $methodLock->get_result()->fetch_assoc();
                $methodLock->close();
                $clearMain = $db->prepare(
                    'UPDATE financial_accounts SET is_main = 0, updated_by = ? '
                    . 'WHERE payment_method_id = ? AND branch_id <=> ?'
                );
                $clearMain->execute([$userId, $paymentMethodId, $accountBranchId]);
            } else {
                $db->begin_transaction();
                $transactionStarted = true;
            }

            $insert = $db->prepare(
                "INSERT INTO financial_accounts "
                . "(branch_id, payment_method_id, account_type, name, bank_name, account_no, account_name, "
                . "merchant_no, gl_account_id, opening_balance, current_balance, is_main, status, created_by) "
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 0.00, ?, 'active', ?)"
            );
            $insert->execute([
                $accountBranchId,
                $paymentMethodId,
                $accountType,
                $name,
                $bankName,
                $accountNo,
                $accountName,
                $merchantNo,
                $glAccountId,
                $isMain,
                $userId,
            ]);
            $insert->close();
            $db->commit();
            $transactionStarted = false;
            $_SESSION['account_success'] = 'Financial account created.';
            header('Location: accounts.php?branch=' . urlencode($currentBranch) . '&type=' . urlencode($typeFilter));
            exit;
        }

        if ($action === 'update') {
            $editId = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            if ($editId <= 0) {
                throw new InvalidArgumentException('Select a valid account to update.');
            }
            $existingStatement = $db->prepare('SELECT id, branch_id FROM financial_accounts WHERE id = ?');
            $existingStatement->execute([$editId]);
            $existing = $existingStatement->get_result()->fetch_assoc();
            $existingStatement->close();
            if (!$existing) {
                throw new InvalidArgumentException('The financial account was not found.');
            }
            accountPageRequireManagePermission(
                $db,
                $existing,
                $isSuperAdmin,
                $allBranches,
                $selectedBranchId,
                $permissionBranchId,
                'edit'
            );

            $accountType = accountPageValue('account_type', 20, true);
            if (!in_array($accountType, ['cash', 'bank', 'mobile_wallet'], true)) {
                throw new InvalidArgumentException('Select a valid account type.');
            }
            $name = accountPageValue('name', 100, true);
            $paymentMethodId = filter_var($_POST['payment_method_id'] ?? null, FILTER_VALIDATE_INT);
            $glAccountId = filter_var($_POST['gl_account_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$paymentMethodId || !$glAccountId) {
                throw new InvalidArgumentException('Select a payment method and general-ledger account.');
            }
            accountPageValidateReferences($db, $paymentMethodId, $glAccountId, $accountType);

            $bankName = accountPageValue('bank_name', 100);
            $accountNo = accountPageValue('account_no', 50);
            $accountName = accountPageValue('account_name', 100);
            $merchantNo = accountPageValue('merchant_no', 30);
            $status = accountPageValue('status', 10, true);
            if (!in_array($status, ['active', 'inactive', 'closed'], true)) {
                throw new InvalidArgumentException('Select a valid account status.');
            }
            $isMain = isset($_POST['is_main']) ? 1 : 0;
            if ($isMain && $status !== 'active') {
                throw new InvalidArgumentException('Only an active account can be marked as the main account.');
            }

            $db->begin_transaction();
            $transactionStarted = true;
            $lock = $db->prepare('SELECT id, branch_id FROM financial_accounts WHERE id = ? FOR UPDATE');
            $lock->execute([$editId]);
            $lockedAccount = $lock->get_result()->fetch_assoc();
            $lock->close();
            if (
                !$lockedAccount
                || (string) ($lockedAccount['branch_id'] ?? '') !== (string) ($existing['branch_id'] ?? '')
            ) {
                throw new RuntimeException('The financial account changed while it was being edited.');
            }

            if ($isMain) {
                $methodLock = $db->prepare('SELECT id FROM payment_methods WHERE id = ? FOR UPDATE');
                $methodLock->execute([$paymentMethodId]);
                $methodLock->get_result()->fetch_assoc();
                $methodLock->close();
                $clearMain = $db->prepare(
                    'UPDATE financial_accounts SET is_main = 0, updated_by = ? '
                    . 'WHERE payment_method_id = ? AND branch_id <=> ?'
                );
                $clearMain->execute([$userId, $paymentMethodId, $existing['branch_id']]);
            }

            $update = $db->prepare(
                'UPDATE financial_accounts SET payment_method_id = ?, account_type = ?, name = ?, bank_name = ?, '
                . 'account_no = ?, account_name = ?, merchant_no = ?, gl_account_id = ?, is_main = ?, status = ?, '
                . 'updated_by = ? WHERE id = ?'
            );
            $update->execute([
                $paymentMethodId,
                $accountType,
                $name,
                $bankName,
                $accountNo,
                $accountName,
                $merchantNo,
                $glAccountId,
                $isMain,
                $status,
                $userId,
                $editId,
            ]);
            $update->close();
            $db->commit();
            $transactionStarted = false;
            $_SESSION['account_success'] = 'Financial account updated.';
            header('Location: accounts.php?branch=' . urlencode($currentBranch) . '&type=' . urlencode($typeFilter));
            exit;
        }

        if ($action === 'delete') {
            $accountId = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            if ($accountId <= 0) {
                throw new InvalidArgumentException('Select a valid account to delete.');
            }
            $existingStatement = $db->prepare('SELECT id, branch_id FROM financial_accounts WHERE id = ?');
            $existingStatement->execute([$accountId]);
            $existing = $existingStatement->get_result()->fetch_assoc();
            $existingStatement->close();
            if (!$existing) {
                throw new InvalidArgumentException('The financial account was not found.');
            }
            accountPageRequireManagePermission(
                $db,
                $existing,
                $isSuperAdmin,
                $allBranches,
                $selectedBranchId,
                $permissionBranchId,
                'delete'
            );

            $db->begin_transaction();
            $transactionStarted = true;
            $lock = $db->prepare(
                'SELECT id, current_balance, opening_balance FROM financial_accounts WHERE id = ? FOR UPDATE'
            );
            $lock->execute([$accountId]);
            $lockedAccount = $lock->get_result()->fetch_assoc();
            $lock->close();
            if (!$lockedAccount) {
                throw new InvalidArgumentException('The financial account was not found.');
            }
            if ((float) $lockedAccount['current_balance'] !== 0.0 || (float) $lockedAccount['opening_balance'] !== 0.0) {
                throw new InvalidArgumentException(
                    'This account has a balance and cannot be deleted. Mark it inactive instead.'
                );
            }

            $references = [
                ['customer_payments', 'financial_account_id'],
                ['day_closings', 'financial_account_id'],
                ['device_intakes', 'financial_account_id'],
                ['expenses', 'financial_account_id'],
                ['fund_transfers', 'from_account_id'],
                ['fund_transfers', 'to_account_id'],
                ['journal_lines', 'financial_account_id'],
                ['supplier_payments', 'financial_account_id'],
                ['technician_ledger', 'financial_account_id'],
            ];
            $referenceCount = 0;
            foreach ($references as [$table, $column]) {
                $referenceStatement = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = ?");
                $referenceStatement->execute([$accountId]);
                $referenceCount += (int) $referenceStatement->get_result()->fetch_row()[0];
                $referenceStatement->close();
            }
            if ($referenceCount > 0) {
                throw new InvalidArgumentException(
                    'This account has financial history and cannot be deleted. Mark it inactive instead.'
                );
            }

            $delete = $db->prepare('DELETE FROM financial_accounts WHERE id = ?');
            $delete->execute([$accountId]);
            $delete->close();
            $db->commit();
            $transactionStarted = false;
            $_SESSION['account_success'] = 'Financial account deleted.';
            header('Location: accounts.php?branch=' . urlencode($currentBranch) . '&type=' . urlencode($typeFilter));
            exit;
        }

        throw new InvalidArgumentException('Unsupported financial-account action.');
    } catch (InvalidArgumentException $exception) {
        if ($transactionStarted) {
            try {
                $db->rollback();
            } catch (Throwable $rollbackException) {
                error_log('Financial account rollback failed: ' . $rollbackException->getMessage());
            }
        }
        $errorMsg = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            try {
                $db->rollback();
            } catch (Throwable $rollbackException) {
                error_log('Financial account rollback failed: ' . $rollbackException->getMessage());
            }
        }
        error_log('Financial account operation failed: ' . $exception->getMessage());
        $errorMsg = 'The financial account operation failed. No changes were saved.';
    }
}

$csrfToken = ErpSecurity::csrfToken();
$canCreate = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'banking.create');
$canEdit = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'banking.edit');
$canDelete = ErpAuth::hasPermission($db, $userId, $permissionBranchId, 'banking.delete');
$openCreateModal = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? null) === 'create'
    && $errorMsg !== ''
    && $canCreate;

$paymentMethods = $db->query(
    'SELECT id, code, name, status FROM payment_methods ORDER BY sort_order, name'
)->fetch_all(MYSQLI_ASSOC);
$glAccounts = $db->query(
    "SELECT id, code, name FROM gl_accounts "
    . "WHERE code IN ('1010', '1020', '1030') AND account_type = 'asset' "
    . "AND status = 'active' AND is_postable = 1 ORDER BY code"
)->fetch_all(MYSQLI_ASSOC);
$glCodeTypes = ['1010' => 'cash', '1020' => 'bank', '1030' => 'mobile_wallet'];
$methodCodeTypes = [
    'cash' => 'cash',
    'bank' => 'bank',
    'zaad' => 'mobile_wallet',
    'edahab' => 'mobile_wallet',
];

$editingId = $editId > 0 ? $editId : (int) ($_GET['edit'] ?? 0);
$editingAccount = null;
if ($editingId > 0) {
    $editStatement = $db->prepare(
        'SELECT fa.*, b.name AS branch_name FROM financial_accounts fa '
        . 'LEFT JOIN branches b ON b.id = fa.branch_id WHERE fa.id = ?'
    );
    $editStatement->execute([$editingId]);
    $editingAccount = $editStatement->get_result()->fetch_assoc();
    $editStatement->close();
    if (!$editingAccount) {
        $errorMsg = 'The financial account was not found.';
        $editingId = 0;
    } else {
        $accountBranchId = $editingAccount['branch_id'] === null ? 0 : (int) $editingAccount['branch_id'];
        if (
            ($allBranches || $accountBranchId === 0 || $accountBranchId === $selectedBranchId)
            && ($accountBranchId > 0 || $isSuperAdmin)
        ) {
            accountPageRequireManagePermission(
                $db,
                $editingAccount,
                $isSuperAdmin,
                $allBranches,
                $selectedBranchId,
                $permissionBranchId,
                'edit'
            );
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                foreach (array_keys($formValues) as $key) {
                    if (array_key_exists($key, $editingAccount)) {
                        $formValues[$key] = (string) ($editingAccount[$key] ?? '');
                    }
                }
            }
        } else {
            http_response_code(404);
            exit('Financial account not found.');
        }
    }
}

$accountWhere = [];
$accountParams = [];
if (!$allBranches) {
    $accountWhere[] = '(fa.branch_id = ? OR fa.branch_id IS NULL)';
    $accountParams[] = $selectedBranchId;
}
if ($typeFilter !== '') {
    $accountWhere[] = 'fa.account_type = ?';
    $accountParams[] = $typeFilter;
}
$accountFromSql = 'FROM financial_accounts fa LEFT JOIN branches b ON b.id = fa.branch_id '
    . 'JOIN payment_methods pm ON pm.id = fa.payment_method_id '
    . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id';
$accountWhereSql = $accountWhere ? ' WHERE ' . implode(' AND ', $accountWhere) : '';
$accountSql = 'SELECT fa.id, fa.branch_id, fa.payment_method_id, fa.account_type, fa.name, fa.bank_name, '
    . 'fa.account_no, fa.account_name, fa.merchant_no, fa.gl_account_id, fa.opening_balance, fa.current_balance, '
    . 'fa.is_main, fa.status, b.name AS branch_name, pm.name AS payment_method_name, '
    . 'ga.code AS gl_code, ga.name AS gl_name '
    . $accountFromSql . $accountWhereSql
    . ' ORDER BY (fa.branch_id IS NULL) DESC, b.name, fa.account_type, fa.name, fa.id LIMIT 80';
$accountStatement = $db->prepare($accountSql);
$accountStatement->execute($accountParams);
$accounts = $accountStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$accountStatement->close();

$accountSummaryStatement = $db->prepare(
    'SELECT COUNT(*) AS account_count, COALESCE(SUM(fa.current_balance), 0) AS balance_total '
    . $accountFromSql . $accountWhereSql
);
$accountSummaryStatement->execute($accountParams);
$accountSummary = $accountSummaryStatement->get_result()->fetch_assoc();
$accountSummaryStatement->close();
$accountCount = (int) $accountSummary['account_count'];
$accountBalanceTotal = (float) $accountSummary['balance_total'];
$formBranchId = $selectedBranchId > 0 ? $selectedBranchId : $defaultBranchId;
if ($isSuperAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['branch_id']) && is_string($_POST['branch_id'])) {
    $formBranchId = $_POST['branch_id'] === '' ? 0 : (int) $_POST['branch_id'];
}
if (!$isSuperAdmin && $selectedBranchId <= 0) {
    $formBranchId = $defaultBranchId;
}
$defaultMethodCode = [
    'cash' => 'cash',
    'bank' => 'bank',
    'mobile_wallet' => 'zaad',
][$formValues['account_type']] ?? 'cash';
if (!$editingId && $formValues['payment_method_id'] === '' && $paymentMethods) {
    foreach ($paymentMethods as $method) {
        if ($method['status'] === 'active' && $method['code'] === $defaultMethodCode) {
            $formValues['payment_method_id'] = (string) $method['id'];
            break;
        }
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black text-[#c00000]">Financial Accounts</h1>
            <p class="text-xs text-slate-500 mt-1">Manage branch cash, bank, and mobile-wallet accounts.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($canCreate && !$editingId): ?>
            <button type="button" aria-haspopup="dialog" aria-controls="create-account-modal" onclick="openCreateAccountModal()" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#c00000] text-white text-xs font-bold hover:bg-red-700">
                <i data-lucide="plus" class="w-4 h-4"></i>
                Create Financial Account
            </button>
            <?php endif; ?>
            <a href="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=bank" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-slate-200 bg-white text-slate-700 text-xs font-bold hover:bg-slate-50">
                Bank Management
            </a>
        </div>
    </div>

    <?php if ($successMsg !== ''): ?>
    <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 px-4 py-3 rounded-xl text-xs font-bold">
        <?= accountPageEscape($successMsg) ?>
    </div>
    <?php endif; ?>
    <?php if ($errorMsg !== '' && !$openCreateModal): ?>
    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl text-xs font-bold">
        <?= accountPageEscape($errorMsg) ?>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
            <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Accounts in view</p>
            <p class="text-xl font-black text-slate-900 mt-1"><?= $accountCount ?></p>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
            <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Current balance total</p>
            <p class="text-xl font-black text-slate-900 mt-1">$<?= number_format($accountBalanceTotal, 2) ?></p>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <h2 class="text-sm font-black text-slate-900">Financial Accounts</h2>
            <form method="GET" action="accounts.php" class="flex items-center gap-2">
                <input type="hidden" name="branch" value="<?= accountPageEscape($currentBranch) ?>">
                <label for="account-type-filter" class="text-xs font-bold text-slate-600">View</label>
                <select id="account-type-filter" name="type" onchange="this.form.submit()" class="px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs">
                    <option value="" <?= $typeFilter === '' ? 'selected' : '' ?>>All accounts</option>
                    <option value="cash" <?= $typeFilter === 'cash' ? 'selected' : '' ?>>Cash</option>
                    <option value="bank" <?= $typeFilter === 'bank' ? 'selected' : '' ?>>Bank</option>
                    <option value="mobile_wallet" <?= $typeFilter === 'mobile_wallet' ? 'selected' : '' ?>>Mobile wallet</option>
                </select>
            </form>
        </div>
    </div>

    <?php if (($editingId === 0 && $canCreate) || ($editingId > 0 && $canEdit)): ?>
    <div id="<?= $editingId ? 'edit-account-form' : 'create-account-modal' ?>"
         class="<?= $editingId
             ? 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5'
             : 'fixed inset-0 z-50 ' . ($openCreateModal ? 'flex' : 'hidden') . ' items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs' ?>"
         <?= $editingId ? '' : 'onclick="if (event.target === this) closeCreateAccountModal()"' ?>>
        <div class="<?= $editingId ? '' : 'bg-white rounded-2xl max-w-4xl w-full max-h-[90vh] overflow-y-auto p-5 shadow-2xl' ?>"
             <?= $editingId ? '' : 'role="dialog" aria-modal="true" aria-labelledby="account-form-title"' ?>>
            <div class="flex items-center justify-between gap-3 mb-4">
                <h2 id="account-form-title" class="text-sm font-black text-slate-900"><?= $editingId ? 'Edit Financial Account' : 'Create Financial Account' ?></h2>
                <?php if (!$editingId): ?>
                <button type="button" aria-label="Close dialog" onclick="closeCreateAccountModal()" class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 text-xl leading-none">×</button>
                <?php endif; ?>
            </div>
            <?php if ($openCreateModal): ?>
            <div role="alert" class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl text-xs font-bold">
                <?= accountPageEscape($errorMsg) ?>
            </div>
            <?php endif; ?>
        <form method="POST" action="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=<?= urlencode($typeFilter) ?><?= $editingId ? '&edit=' . $editingId : '' ?>" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
            <input type="hidden" name="csrf_token" value="<?= accountPageEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="<?= $editingId ? 'update' : 'create' ?>">
            <?php if ($editingId): ?>
                <input type="hidden" name="account_id" value="<?= $editingId ?>">
                <input type="hidden" name="branch_id" value="<?= accountPageEscape((string) ($editingAccount['branch_id'] ?? '')) ?>">
            <?php elseif (!$isSuperAdmin): ?>
                <input type="hidden" name="branch_id" value="<?= $selectedBranchId ?>">
            <?php endif; ?>

            <?php if ($isSuperAdmin && !$editingId): ?>
            <label class="font-bold text-slate-700">Branch
                <select name="branch_id" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <?php foreach ($branchOptions as $branch): ?>
                    <option value="<?= (int) $branch['id'] ?>" <?= $formBranchId === (int) $branch['id'] ? 'selected' : '' ?>><?= accountPageEscape($branch['name']) ?></option>
                    <?php endforeach; ?>
                    <option value="" <?= $formBranchId === 0 ? 'selected' : '' ?>>Company-wide</option>
                </select>
            </label>
            <?php else: ?>
            <div class="font-bold text-slate-700">Branch
                <div class="mt-1 px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 font-normal">
                    <?= accountPageEscape($editingId ? ($editingAccount['branch_name'] ?? 'Company-wide') : $currentBranch) ?>
                </div>
            </div>
            <?php endif; ?>

            <label class="font-bold text-slate-700">Account name *
                <input type="text" name="name" maxlength="100" required value="<?= accountPageEscape($formValues['name']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Account type *
                <select name="account_type" required onchange="filterAccountOptions()" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="cash" <?= $formValues['account_type'] === 'cash' ? 'selected' : '' ?>>Cash</option>
                    <option value="bank" <?= $formValues['account_type'] === 'bank' ? 'selected' : '' ?>>Bank</option>
                    <option value="mobile_wallet" <?= $formValues['account_type'] === 'mobile_wallet' ? 'selected' : '' ?>>Mobile wallet</option>
                </select>
            </label>
            <label class="font-bold text-slate-700">Payment method *
                <select name="payment_method_id" required onchange="filterAccountOptions()" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">Select a method</option>
                    <?php foreach ($paymentMethods as $method): ?>
                    <option value="<?= (int) $method['id'] ?>" data-account-type="<?= accountPageEscape($methodCodeTypes[$method['code']] ?? '') ?>" <?= (string) $formValues['payment_method_id'] === (string) $method['id'] ? 'selected' : '' ?> <?= $method['status'] !== 'active' || !isset($methodCodeTypes[$method['code']]) ? 'disabled' : '' ?>>
                        <?= accountPageEscape($method['name']) ?><?= $method['status'] !== 'active' ? ' (inactive)' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="font-bold text-slate-700">General-ledger asset account *
                <select name="gl_account_id" required onchange="filterAccountGlOptions()" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="">Select an account</option>
                    <?php foreach ($glAccounts as $glAccount): ?>
                    <option value="<?= (int) $glAccount['id'] ?>" data-account-type="<?= accountPageEscape($glCodeTypes[$glAccount['code']] ?? '') ?>" <?= (string) $formValues['gl_account_id'] === (string) $glAccount['id'] ? 'selected' : '' ?>>
                        <?= accountPageEscape($glAccount['code'] . ' — ' . $glAccount['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="font-bold text-slate-700">Bank name
                <input type="text" name="bank_name" maxlength="100" value="<?= accountPageEscape($formValues['bank_name']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Account number
                <input type="text" name="account_no" maxlength="50" value="<?= accountPageEscape($formValues['account_no']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Account holder
                <input type="text" name="account_name" maxlength="100" value="<?= accountPageEscape($formValues['account_name']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <label class="font-bold text-slate-700">Merchant number
                <input type="text" name="merchant_no" maxlength="30" value="<?= accountPageEscape($formValues['merchant_no']) ?>" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 font-normal">
            </label>
            <?php if ($editingId): ?>
            <label class="font-bold text-slate-700">Status
                <select name="status" class="mt-1 w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white font-normal">
                    <option value="active" <?= $formValues['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $formValues['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    <option value="closed" <?= $formValues['status'] === 'closed' ? 'selected' : '' ?>>Closed</option>
                </select>
            </label>
            <?php endif; ?>
            <label class="flex items-center gap-2 font-bold text-slate-700">
                <input type="checkbox" name="is_main" value="1" <?= $formValues['is_main'] === '1' ? 'checked' : '' ?>>
                Main account for this payment method and branch
            </label>
            <div class="sm:col-span-2 lg:col-span-3 flex flex-wrap items-center gap-2 pt-1">
                <p class="text-[11px] text-slate-500 mr-auto">Balances are updated by posted transactions; new accounts start at $0.00.</p>
                <?php if (!$editingId): ?>
                <button type="button" onclick="closeCreateAccountModal()" class="px-4 py-2.5 rounded-xl border border-slate-200 font-bold text-slate-600">Cancel</button>
                <?php endif; ?>
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-[#c00000] text-white font-black hover:bg-red-700">
                    <?= $editingId ? 'Save Changes' : 'Create Account' ?>
                </button>
                <?php if ($editingId): ?>
                <a href="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=<?= urlencode($typeFilter) ?>" class="px-4 py-2.5 rounded-xl border border-slate-200 font-bold text-slate-600">Cancel</a>
                <?php endif; ?>
            </div>
        </form>
        </div>
    </div>
    <?php elseif (!$canCreate && !$canEdit): ?>
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5">
        <p class="text-xs text-slate-500">You do not have permission to manage financial accounts.</p>
    </div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-[#c00000] text-white font-extrabold text-[10px] uppercase">
                    <tr>
                        <th class="py-3 px-4">Account</th>
                        <th class="py-3 px-4">Type</th>
                        <th class="py-3 px-4">Payment method</th>
                        <th class="py-3 px-4">Branch</th>
                        <th class="py-3 px-4">GL account</th>
                        <th class="py-3 px-4 text-right">Current balance</th>
                        <th class="py-3 px-4">Status</th>
                        <th class="py-3 px-4 text-center">Actions</th>
                    </tr>
                </thead>
                <tbody id="financial-accounts-tbody" class="divide-y divide-slate-100">
                    <?php if (!$accounts): ?>
                    <tr><td colspan="8" class="py-10 text-center text-slate-400 font-medium">No financial accounts found.</td></tr>
                    <?php else: foreach ($accounts as $account): ?>
                    <tr class="hover:bg-slate-50/80">
                        <td class="py-3 px-4">
                            <span class="block font-bold text-slate-900"><?= accountPageEscape($account['name']) ?></span>
                            <span class="block text-[10px] text-slate-500">
                                <?= accountPageEscape($account['bank_name'] ?: $account['account_type']) ?>
                                <?= $account['account_no'] ? ' · ' . accountPageEscape($account['account_no']) : '' ?>
                                <?= (int) $account['is_main'] === 1 ? ' · Main' : '' ?>
                            </span>
                        </td>
                        <td class="py-3 px-4"><?= accountPageEscape(ucwords(str_replace('_', ' ', $account['account_type']))) ?></td>
                        <td class="py-3 px-4"><?= accountPageEscape($account['payment_method_name']) ?></td>
                        <td class="py-3 px-4"><?= accountPageEscape($account['branch_name'] ?? 'Company-wide') ?></td>
                        <td class="py-3 px-4"><?= accountPageEscape($account['gl_code'] . ' · ' . $account['gl_name']) ?></td>
                        <td class="py-3 px-4 text-right font-mono font-bold">$<?= number_format((float) $account['current_balance'], 2) ?></td>
                        <td class="py-3 px-4"><?= accountPageEscape(ucfirst($account['status'])) ?></td>
                        <td class="py-3 px-4 text-center">
                            <?php
                            $rowBranchId = $account['branch_id'] === null ? 0 : (int) $account['branch_id'];
                            $rowCanManage = $rowBranchId === 0
                                ? $isSuperAdmin
                                : ($allBranches || $rowBranchId === $selectedBranchId);
                            ?>
                            <div class="inline-flex items-center gap-2">
                                <?php if ($canEdit && $rowCanManage): ?>
                                <a href="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=<?= urlencode($typeFilter) ?>&edit=<?= (int) $account['id'] ?>" class="px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 font-bold hover:bg-blue-100">Edit</a>
                                <?php endif; ?>
                                <?php if ($canDelete && $rowCanManage): ?>
                                <form method="POST" action="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=<?= urlencode($typeFilter) ?>" onsubmit="return confirm('Delete this financial account? Accounts with financial history cannot be deleted.');">
                                    <input type="hidden" name="csrf_token" value="<?= accountPageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg bg-red-50 text-red-700 font-bold hover:bg-red-100">Delete</button>
                                </form>
                                <?php endif; ?>
                                <?php if ((!$canEdit || !$rowCanManage) && (!$canDelete || !$rowCanManage)): ?>
                                <span class="text-slate-400">—</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs">
            <span id="financial-accounts-list-info" class="text-slate-500 font-medium"></span>
            <button type="button" id="financial-accounts-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more</button>
        </div>
    </div>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function escapeFinancialAccountValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderFinancialAccountRow(account) {
    const branchId = account.branch_id == null ? 0 : Number(account.branch_id);
    const rowCanManage = branchId === 0
        ? <?= $isSuperAdmin ? 'true' : 'false' ?>
        : <?= $allBranches ? 'true' : 'false' ?> || branchId === <?= $selectedBranchId ?>;
    const accountType = String(account.account_type || '');
    const accountDetails = `${account.bank_name || accountType}${account.account_no ? ` · ${account.account_no}` : ''}${Number(account.is_main) === 1 ? ' · Main' : ''}`;
    let actions = '<span class="text-slate-400">—</span>';
    if (rowCanManage && (<?= $canEdit ? 'true' : 'false' ?> || <?= $canDelete ? 'true' : 'false' ?>)) {
        const parts = [];
        if (<?= $canEdit ? 'true' : 'false' ?>) {
            parts.push(`<a href="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=<?= urlencode($typeFilter) ?>&edit=${Number(account.id)}" class="px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 font-bold hover:bg-blue-100">Edit</a>`);
        }
        if (<?= $canDelete ? 'true' : 'false' ?>) {
            parts.push(`<form method="POST" action="accounts.php?branch=<?= urlencode($currentBranch) ?>&type=<?= urlencode($typeFilter) ?>" onsubmit="return confirm('Delete this financial account? Accounts with financial history cannot be deleted.');"><input type="hidden" name="csrf_token" value="<?= accountPageEscape($csrfToken) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="account_id" value="${Number(account.id)}"><button type="submit" class="px-2.5 py-1 rounded-lg bg-red-50 text-red-700 font-bold hover:bg-red-100">Delete</button></form>`);
        }
        actions = `<div class="inline-flex items-center gap-2">${parts.join('')}</div>`;
    }

    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50/80';
    row.innerHTML = `
        <td class="py-3 px-4"><span class="block font-bold text-slate-900">${escapeFinancialAccountValue(account.name)}</span><span class="block text-[10px] text-slate-500">${escapeFinancialAccountValue(accountDetails)}</span></td>
        <td class="py-3 px-4">${escapeFinancialAccountValue(accountType.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase()))}</td>
        <td class="py-3 px-4">${escapeFinancialAccountValue(account.payment_method_name)}</td>
        <td class="py-3 px-4">${escapeFinancialAccountValue(account.branch_name || 'Company-wide')}</td>
        <td class="py-3 px-4">${escapeFinancialAccountValue(`${account.gl_code} · ${account.gl_name}`)}</td>
        <td class="py-3 px-4 text-right font-mono font-bold">$${Number(account.current_balance || 0).toFixed(2)}</td>
        <td class="py-3 px-4">${escapeFinancialAccountValue(String(account.status || '').charAt(0).toUpperCase() + String(account.status || '').slice(1))}</td>
        <td class="py-3 px-4 text-center">${actions}</td>`;
    return row;
}

document.querySelectorAll('form[method="POST"]').forEach((form) => {
    form.addEventListener('submit', () => {
        window.clearLazyListCache('financial_accounts');
        window.clearLazyListCache('bank_statements');
    });
});

window.initLazyList({
    endpoint: 'api/list_financial_accounts.php',
    cacheNamespace: 'financial_accounts',
    userId: <?= (int) $userId ?>,
    tbodyId: 'financial-accounts-tbody',
    infoId: 'financial-accounts-list-info',
    buttonId: 'financial-accounts-load-more',
    initialCount: <?= count($accounts) ?>,
    total: <?= $accountCount ?>,
    hasMore: <?= $accountCount > count($accounts) ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'branch' => $currentBranch,
        'type' => $typeFilter,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderFinancialAccountRow,
    onError: (error) => alert(`Could not load more financial accounts: ${error.message}`),
});

function filterAccountOptions() {
    const accountType = document.querySelector('[name="account_type"]');
    if (!accountType) return;

    ['payment_method_id', 'gl_account_id'].forEach(function(fieldName) {
        const select = document.querySelector('[name="' + fieldName + '"]');
        if (!select) return;
        const selected = select.options[select.selectedIndex];
        let keepSelection = selected && selected.dataset.accountType === accountType.value;
        let firstMatch = '';

        Array.from(select.options).forEach(function(option) {
            if (!option.value) return;
            const matches = option.dataset.accountType === accountType.value;
            option.hidden = !matches;
            option.disabled = !matches;
            if (matches && firstMatch === '') firstMatch = option.value;
        });

        if (!keepSelection && firstMatch !== '') select.value = firstMatch;
    });
}

function openCreateAccountModal() {
    const modal = document.getElementById('create-account-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    modal.querySelector('[name="name"]')?.focus();
}

function closeCreateAccountModal() {
    const modal = document.getElementById('create-account-modal');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') closeCreateAccountModal();
});

document.addEventListener('DOMContentLoaded', filterAccountOptions);
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
