<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

$currentUser = ErpAuth::requireUser();
$db = erp_db();
$userId = (int) $currentUser['id'];
$isSuperAdmin = !empty($currentUser['is_super_admin']);

function branchesPageEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function branchesPageAudit(
    mysqli $db,
    int $actorId,
    int $branchId,
    string $action,
    int $entityId,
    ?array $oldValues,
    ?array $newValues
): void {
    $entityType = 'branches';
    $oldJson = $oldValues === null ? null : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $newJson = $newValues === null ? null : json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $statement = $db->prepare(
        'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->bind_param(
        'iississss',
        $actorId,
        $branchId,
        $action,
        $entityType,
        $entityId,
        $oldJson,
        $newJson,
        $ipAddress,
        $userAgent
    );
    $statement->execute();
    $statement->close();
}

function branchesPageValidateDate(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException('Choose a valid branch opening date.');
    }
    return $value;
}

$activeBranchResult = $db->query("SELECT id, name FROM branches WHERE status = 'active' ORDER BY name");
$activeBranches = $activeBranchResult->fetch_all(MYSQLI_ASSOC);
$requestedContextBranchRaw = $_GET['branch_id'] ?? (string) ($currentUser['branch_id'] ?? '');
$requestedContextBranchId = is_string($requestedContextBranchRaw) || is_int($requestedContextBranchRaw)
    ? filter_var($requestedContextBranchRaw, FILTER_VALIDATE_INT)
    : false;
$contextBranch = null;
foreach ($activeBranches as $branch) {
    if ((int) $branch['id'] === (int) $requestedContextBranchId) {
        $contextBranch = $branch;
        break;
    }
}
if ($contextBranch === null || (!$isSuperAdmin && !ErpAuth::canAccessBranch($db, $userId, (int) $contextBranch['id']))) {
    http_response_code(403);
    exit('You cannot manage branches in this context.');
}
$contextBranchId = (int) $contextBranch['id'];
ErpAuth::requirePermission($db, 'branches.view', $contextBranchId);
$hasGlobalBranchAccess = ErpAuth::hasPermission($db, $userId, $contextBranchId, 'branches.access_all');
$canCreate = ErpAuth::hasPermission($db, $userId, $contextBranchId, 'branches.create')
    && $hasGlobalBranchAccess;
$canEditInContext = ErpAuth::hasPermission($db, $userId, $contextBranchId, 'branches.edit');

$allBranchQuery = $db->query(
    'SELECT b.id, b.code, b.name, b.address, b.city, b.phone, b.phone2, b.zaad_merchant_no, b.edahab_merchant_no, '
    . 'b.receipt_header, b.receipt_footer, b.is_head_office, b.status, b.opened_on, b.created_at, '
    . '(SELECT COUNT(*) FROM warehouses w WHERE w.branch_id = b.id) AS warehouse_count, '
    . '(SELECT COUNT(*) FROM user_branch_roles ubr WHERE ubr.branch_id = b.id) AS user_count '
    . 'FROM branches b ORDER BY b.is_head_office DESC, b.name'
);
$allBranches = $allBranchQuery->fetch_all(MYSQLI_ASSOC);
$visibleBranches = $hasGlobalBranchAccess
    ? $allBranches
    : array_values(array_filter(
        $allBranches,
        static fn(array $branch): bool => $branch['status'] === 'active'
            && ErpAuth::canAccessBranch($db, $userId, (int) $branch['id'])
            && ErpAuth::hasPermission($db, $userId, (int) $branch['id'], 'branches.view')
    ));

$successMessage = (string) ($_SESSION['branches_page_flash'] ?? '');
unset($_SESSION['branches_page_flash']);
$errorMessage = '';
$transactionStarted = false;
$createFormSubmitted = false;
$postedBranch = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $createFormSubmitted = $action === 'create';
    $postedBranch = is_array($_POST) ? $_POST : [];
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        if (!is_string($action)) {
            throw new InvalidArgumentException('Invalid branch action.');
        }
        $rawBranchId = $_POST['managed_branch_id'] ?? '0';
        $managedBranchId = is_string($rawBranchId) || is_int($rawBranchId)
            ? filter_var($rawBranchId, FILTER_VALIDATE_INT)
            : false;
        if ($action === 'create') {
            if (!$canCreate) {
                throw new DomainException('You need global branch access and branch-create permission.');
            }
            $managedBranchId = 0;
        } elseif ($action === 'update') {
            if (!$managedBranchId || $managedBranchId < 1) {
                throw new InvalidArgumentException('Select a valid branch.');
            }
            $targetIsAccessible = $hasGlobalBranchAccess
                || ErpAuth::canAccessBranch($db, $userId, (int) $managedBranchId);
            if (!$canEditInContext || !$targetIsAccessible) {
                throw new DomainException('You cannot edit this branch.');
            }
        } else {
            throw new InvalidArgumentException('Unsupported branch action.');
        }

        $textFields = [
            'code' => 10,
            'name' => 120,
            'address' => 255,
            'city' => 80,
            'phone' => 30,
            'phone2' => 30,
            'zaad_merchant_no' => 30,
            'edahab_merchant_no' => 30,
            'receipt_header' => 300,
            'receipt_footer' => 300,
        ];
        $values = [];
        foreach ($textFields as $field => $maxLength) {
            $raw = $_POST[$field] ?? '';
            if (!is_string($raw)) {
                throw new InvalidArgumentException('Invalid branch form value.');
            }
            $value = trim($raw);
            if (strlen($value) > $maxLength) {
                throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $field)) . ' is too long.');
            }
            $values[$field] = $value;
        }
        $values['code'] = strtoupper($values['code']);
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,9}$/', $values['code'])) {
            throw new InvalidArgumentException('Branch code must be 2–10 letters, numbers, underscores, or hyphens.');
        }
        if ($values['name'] === '') {
            throw new InvalidArgumentException('Branch name is required.');
        }
        $openedOnRaw = $_POST['opened_on'] ?? '';
        if (!is_string($openedOnRaw)) {
            throw new InvalidArgumentException('Choose a valid branch opening date.');
        }
        $values['opened_on'] = branchesPageValidateDate(trim($openedOnRaw));
        $values['status'] = $_POST['status'] ?? 'active';
        if (!in_array($values['status'], ['active', 'inactive'], true)) {
            throw new InvalidArgumentException('Choose a valid branch status.');
        }
        $values['is_head_office'] = isset($_POST['is_head_office']) && $_POST['is_head_office'] === '1' ? 1 : 0;
        if ($action === 'create' && $values['status'] !== 'active') {
            throw new InvalidArgumentException('A new branch must be created active. Deactivate it after setup if needed.');
        }
        if ($values['status'] === 'inactive' && $values['is_head_office'] === 1) {
            throw new InvalidArgumentException('An inactive branch cannot be the head office.');
        }

        $db->begin_transaction();
        $transactionStarted = true;
        $oldBranch = null;
        if ($action === 'update') {
            $oldStatement = $db->prepare('SELECT * FROM branches WHERE id = ? FOR UPDATE');
            $oldStatement->bind_param('i', $managedBranchId);
            $oldStatement->execute();
            $oldBranch = $oldStatement->get_result()->fetch_assoc();
            $oldStatement->close();
            if ($oldBranch === null) {
                throw new InvalidArgumentException('The selected branch no longer exists.');
            }
            if (
                (int) $oldBranch['is_head_office'] !== $values['is_head_office']
                && !$hasGlobalBranchAccess
            ) {
                throw new DomainException('Global branch access is required to change the head office.');
            }
            if ($oldBranch['status'] !== $values['status']) {
                if (!$hasGlobalBranchAccess) {
                    throw new DomainException('Global branch access is required to activate or deactivate a branch.');
                }
                if ($values['status'] === 'inactive') {
                    $activeBranchLock = $db->query("SELECT id FROM branches WHERE status = 'active' FOR UPDATE");
                    $activeBranchCount = $activeBranchLock->num_rows;
                    if ($activeBranchCount <= 1) {
                        throw new InvalidArgumentException('The last active branch cannot be deactivated.');
                    }
                    $activeUserCount = $db->prepare(
                        "SELECT COUNT(*) AS user_count FROM users WHERE default_branch_id = ? AND status IN ('active', 'locked')"
                    );
                    $activeUserCount->bind_param('i', $managedBranchId);
                    $activeUserCount->execute();
                    $hasDefaultUsers = (int) $activeUserCount->get_result()->fetch_assoc()['user_count'] > 0;
                    $activeUserCount->close();
                    if ($hasDefaultUsers) {
                        throw new InvalidArgumentException('Move active users to another default branch before deactivating this branch.');
                    }
                }
            }
            if ((bool) $oldBranch['is_head_office'] && $values['is_head_office'] === 0) {
                $otherHeadOffice = $db->prepare(
                    "SELECT id FROM branches WHERE is_head_office = 1 AND status = 'active' AND id <> ? LIMIT 1 FOR UPDATE"
                );
                $otherHeadOffice->bind_param('i', $managedBranchId);
                $otherHeadOffice->execute();
                $hasReplacement = $otherHeadOffice->get_result()->num_rows === 1;
                $otherHeadOffice->close();
                if (!$hasReplacement) {
                    throw new InvalidArgumentException('Assign head-office status to another active branch first.');
                }
            }
            $codeCheck = $db->prepare('SELECT id FROM branches WHERE code = ? AND id <> ? LIMIT 1');
            $codeCheck->bind_param('si', $values['code'], $managedBranchId);
        } else {
            $codeCheck = $db->prepare('SELECT id FROM branches WHERE code = ? LIMIT 1');
            $codeCheck->bind_param('s', $values['code']);
        }
        $codeCheck->execute();
        $duplicateCode = $codeCheck->get_result()->num_rows > 0;
        $codeCheck->close();
        if ($duplicateCode) {
            throw new InvalidArgumentException('That branch code is already in use.');
        }

        if ($values['is_head_office'] === 1) {
            $formerHeadOfficeQuery = $db->query(
                'SELECT * FROM branches WHERE is_head_office = 1 '
                . ($action === 'update' ? 'AND id <> ' . (int) $managedBranchId . ' ' : '')
                . 'FOR UPDATE'
            );
            while ($formerHeadOffice = $formerHeadOfficeQuery->fetch_assoc()) {
                $formerId = (int) $formerHeadOffice['id'];
                $unsetHeadOffice = $db->prepare('UPDATE branches SET is_head_office = 0, updated_by = ? WHERE id = ?');
                $unsetHeadOffice->bind_param('ii', $userId, $formerId);
                $unsetHeadOffice->execute();
                $unsetHeadOffice->close();
                branchesPageAudit(
                    $db,
                    $userId,
                    $formerId,
                    'head_office_changed',
                    $formerId,
                    ['is_head_office' => (int) $formerHeadOffice['is_head_office']],
                    ['is_head_office' => 0]
                );
            }
        }

        if ($action === 'create') {
            $createdBy = $userId;
            $insert = $db->prepare(
                'INSERT INTO branches (code, name, address, city, phone, phone2, zaad_merchant_no, edahab_merchant_no, '
                . 'receipt_header, receipt_footer, is_head_office, status, opened_on, created_by, updated_by) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->bind_param(
                'ssssssssssissii',
                $values['code'],
                $values['name'],
                $values['address'],
                $values['city'],
                $values['phone'],
                $values['phone2'],
                $values['zaad_merchant_no'],
                $values['edahab_merchant_no'],
                $values['receipt_header'],
                $values['receipt_footer'],
                $values['is_head_office'],
                $values['status'],
                $values['opened_on'],
                $createdBy,
                $createdBy
            );
            $insert->execute();
            $managedBranchId = (int) $db->insert_id;
            $insert->close();
            branchesPageAudit($db, $userId, (int) $managedBranchId, 'create', (int) $managedBranchId, null, $values);
        } else {
            $updatedBy = $userId;
            $update = $db->prepare(
                'UPDATE branches SET code = ?, name = ?, address = ?, city = ?, phone = ?, phone2 = ?, '
                . 'zaad_merchant_no = ?, edahab_merchant_no = ?, receipt_header = ?, receipt_footer = ?, '
                . 'is_head_office = ?, status = ?, opened_on = ?, updated_by = ? WHERE id = ?'
            );
            $update->bind_param(
                'ssssssssssissii',
                $values['code'],
                $values['name'],
                $values['address'],
                $values['city'],
                $values['phone'],
                $values['phone2'],
                $values['zaad_merchant_no'],
                $values['edahab_merchant_no'],
                $values['receipt_header'],
                $values['receipt_footer'],
                $values['is_head_office'],
                $values['status'],
                $values['opened_on'],
                $updatedBy,
                $managedBranchId
            );
            $update->execute();
            $update->close();
            branchesPageAudit(
                $db,
                $userId,
                (int) $managedBranchId,
                'update',
                (int) $managedBranchId,
                $oldBranch,
                $values
            );
        }

        $db->commit();
        $transactionStarted = false;
        $_SESSION['branches_page_flash'] = $action === 'create' ? 'Branch created.' : 'Branch updated.';
        header('Location: branches.php?branch_id=' . $contextBranchId);
        exit;
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        if (!$exception instanceof InvalidArgumentException && !$exception instanceof DomainException) {
            error_log('Branch management failure: ' . $exception->getMessage());
        }
        $errorMessage = $exception instanceof InvalidArgumentException || $exception instanceof DomainException
            ? $exception->getMessage()
            : 'The branch could not be saved. Check the branch code and try again.';
    }
}

$editBranch = null;
$editBranchRaw = $_GET['edit'] ?? null;
$editBranchId = is_string($editBranchRaw) || is_int($editBranchRaw)
    ? filter_var($editBranchRaw, FILTER_VALIDATE_INT)
    : false;
if ($editBranchId && $editBranchId > 0) {
    foreach ($visibleBranches as $branch) {
        if ((int) $branch['id'] === (int) $editBranchId) {
            $editBranch = $branch;
            break;
        }
    }
}
$canEditTarget = $editBranch !== null
    && $canEditInContext
    && ($hasGlobalBranchAccess || ErpAuth::canAccessBranch($db, $userId, (int) $editBranch['id']));
$csrfToken = ErpSecurity::csrfToken();
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>
<main class="flex-1 min-w-0 space-y-5">
    <section class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-5 bg-gradient-to-r from-white via-white to-indigo-50 px-5 py-5 sm:px-7">
            <div class="flex items-start gap-4">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-indigo-100 text-indigo-800"><i data-lucide="git-branch" class="h-6 w-6"></i></span>
                <div>
                    <p class="text-[11px] font-black uppercase tracking-[0.16em] text-indigo-700">Company administration</p>
                    <h1 class="mt-1 text-2xl font-black tracking-tight text-slate-900">Branches</h1>
                    <p class="mt-1 text-sm text-slate-500">Manage branch identity, receipts, and operational status.</p>
                </div>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-3">
                <p class="text-[10px] font-black uppercase tracking-wider text-slate-400">Access context</p>
                <p class="mt-1 text-sm font-bold text-slate-800"><?= branchesPageEscape($contextBranch['name']) ?></p>
            </div>
        </div>
        <div class="grid gap-px border-t border-slate-200 bg-slate-200 sm:grid-cols-3">
            <div class="bg-white px-5 py-4"><p class="text-xs font-semibold text-slate-500">Visible branches</p><p class="mt-1 text-2xl font-black text-slate-900"><?= count($visibleBranches) ?></p></div>
            <div class="bg-white px-5 py-4"><p class="text-xs font-semibold text-slate-500">Active</p><p class="mt-1 text-2xl font-black text-emerald-700"><?= count(array_filter($visibleBranches, static fn(array $branch): bool => $branch['status'] === 'active')) ?></p></div>
            <div class="bg-white px-5 py-4"><p class="text-xs font-semibold text-slate-500">Inactive</p><p class="mt-1 text-2xl font-black text-slate-600"><?= count(array_filter($visibleBranches, static fn(array $branch): bool => $branch['status'] === 'inactive')) ?></p></div>
        </div>
    </section>

    <?php if ($successMessage !== ''): ?>
    <div role="status" class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800"><?= branchesPageEscape($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
    <div role="alert" class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-800"><?= branchesPageEscape($errorMessage) ?></div>
    <?php endif; ?>

    <?php if ($canCreate): ?>
    <details class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm" <?= $createFormSubmitted ? 'open' : '' ?>>
        <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-4 px-5 py-4 transition hover:bg-slate-50 sm:px-6">
            <span class="flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-100 text-indigo-800"><i data-lucide="plus" class="h-5 w-5"></i></span>
                <span><span class="block text-base font-black text-slate-900">Create a branch</span><span class="mt-0.5 block text-xs text-slate-500">Add branch identity and receipt details.</span></span>
            </span>
            <span class="rounded-xl bg-slate-100 px-3 py-2 text-xs font-bold text-slate-600">Open / close</span>
        </summary>
        <div class="border-t border-slate-200 p-5 sm:p-6">
            <?php
            $createValues = $createFormSubmitted ? $postedBranch : [];
            $branchFieldNames = [
                'code' => ['Branch code', '10', 'text'],
                'name' => ['Branch name', '120', 'text'],
                'city' => ['City', '80', 'text'],
                'address' => ['Address', '255', 'text'],
                'phone' => ['Primary phone', '30', 'tel'],
                'phone2' => ['Secondary phone', '30', 'tel'],
                'zaad_merchant_no' => ['ZAAD merchant number', '30', 'text'],
                'edahab_merchant_no' => ['eDahab merchant number', '30', 'text'],
            ];
            ?>
            <form method="post" class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= branchesPageEscape($csrfToken) ?>">
                <input type="hidden" name="action" value="create">
                <div class="grid gap-4 rounded-2xl bg-slate-50 p-4 md:grid-cols-2 lg:grid-cols-3">
                    <?php foreach ($branchFieldNames as $field => [$label, $maxLength, $type]): ?>
                    <div class="<?= $field === 'address' ? 'lg:col-span-2' : '' ?>">
                        <label for="create_<?= branchesPageEscape($field) ?>" class="mb-1.5 block text-xs font-bold text-slate-700"><?= branchesPageEscape($label) ?><?= $field === 'code' || $field === 'name' ? ' *' : '' ?></label>
                        <input id="create_<?= branchesPageEscape($field) ?>" name="<?= branchesPageEscape($field) ?>" type="<?= branchesPageEscape($type) ?>" maxlength="<?= branchesPageEscape($maxLength) ?>" value="<?= branchesPageEscape($createValues[$field] ?? '') ?>" <?= $field === 'code' || $field === 'name' ? 'required' : '' ?> class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100">
                    </div>
                    <?php endforeach; ?>
                    <div>
                        <label for="create_opened_on" class="mb-1.5 block text-xs font-bold text-slate-700">Opening date</label>
                        <input id="create_opened_on" name="opened_on" type="date" value="<?= branchesPageEscape($createValues['opened_on'] ?? '') ?>" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100">
                    </div>
                    <div class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5">
                        <input id="create_is_head_office" name="is_head_office" type="checkbox" value="1" <?= !empty($createValues['is_head_office']) ? 'checked' : '' ?> class="h-4 w-4 accent-indigo-700">
                        <label for="create_is_head_office" class="text-xs font-bold text-slate-700">Set as head office</label>
                    </div>
                    <div class="md:col-span-2 lg:col-span-3">
                        <label for="create_receipt_header" class="mb-1.5 block text-xs font-bold text-slate-700">Receipt header</label>
                        <textarea id="create_receipt_header" name="receipt_header" maxlength="300" rows="2" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100"><?= branchesPageEscape($createValues['receipt_header'] ?? '') ?></textarea>
                    </div>
                    <div class="md:col-span-2 lg:col-span-3">
                        <label for="create_receipt_footer" class="mb-1.5 block text-xs font-bold text-slate-700">Receipt footer</label>
                        <textarea id="create_receipt_footer" name="receipt_footer" maxlength="300" rows="2" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100"><?= branchesPageEscape($createValues['receipt_footer'] ?? '') ?></textarea>
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-xs text-slate-500">A new branch record is created only. Configure its warehouse and accounts separately.</p>
                    <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-indigo-700 px-5 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-indigo-800"><i data-lucide="plus" class="h-4 w-4"></i>Create branch</button>
                </div>
            </form>
        </div>
    </details>
    <?php endif; ?>

    <?php if ($editBranch !== null && $canEditTarget): ?>
    <?php $editValues = ($_POST['action'] ?? '') === 'update' ? $postedBranch : $editBranch; ?>
    <section class="overflow-hidden rounded-3xl border border-indigo-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-indigo-100 bg-indigo-50 px-5 py-4 sm:px-6">
            <div><p class="text-[11px] font-black uppercase tracking-wider text-indigo-700">Branch editor</p><h2 class="mt-1 text-lg font-black text-slate-900"><?= branchesPageEscape($editBranch['name']) ?></h2></div>
            <a href="branches.php?branch_id=<?= $contextBranchId ?>" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-600 hover:text-red-700">Close editor</a>
        </div>
        <form method="post" class="space-y-5 p-5 sm:p-6">
            <input type="hidden" name="csrf_token" value="<?= branchesPageEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="managed_branch_id" value="<?= (int) $editBranch['id'] ?>">
            <div class="grid gap-4 rounded-2xl bg-slate-50 p-4 md:grid-cols-2 lg:grid-cols-3">
                <?php foreach ($branchFieldNames as $field => [$label, $maxLength, $type]): ?>
                <div class="<?= $field === 'address' ? 'lg:col-span-2' : '' ?>">
                    <label for="edit_<?= branchesPageEscape($field) ?>" class="mb-1.5 block text-xs font-bold text-slate-700"><?= branchesPageEscape($label) ?><?= $field === 'code' || $field === 'name' ? ' *' : '' ?></label>
                    <input id="edit_<?= branchesPageEscape($field) ?>" name="<?= branchesPageEscape($field) ?>" type="<?= branchesPageEscape($type) ?>" maxlength="<?= branchesPageEscape($maxLength) ?>" value="<?= branchesPageEscape($editValues[$field] ?? '') ?>" <?= $field === 'code' || $field === 'name' ? 'required' : '' ?> class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100">
                </div>
                <?php endforeach; ?>
                <div>
                    <label for="edit_opened_on" class="mb-1.5 block text-xs font-bold text-slate-700">Opening date</label>
                    <input id="edit_opened_on" name="opened_on" type="date" value="<?= branchesPageEscape($editValues['opened_on'] ?? '') ?>" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100">
                </div>
                <div>
                    <label for="edit_status" class="mb-1.5 block text-xs font-bold text-slate-700">Status</label>
                    <select id="edit_status" name="status" <?= !$hasGlobalBranchAccess ? 'disabled' : '' ?> class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100">
                        <option value="active" <?= ($editValues['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= ($editValues['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <?php if (!$hasGlobalBranchAccess): ?><input type="hidden" name="status" value="<?= branchesPageEscape($editBranch['status']) ?>"><p class="mt-1 text-[11px] text-slate-500">Global branch access is required to change status.</p><?php endif; ?>
                </div>
                <div class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5">
                    <input id="edit_is_head_office" name="is_head_office" type="checkbox" value="1" <?= !empty($editValues['is_head_office']) ? 'checked' : '' ?> class="h-4 w-4 accent-indigo-700">
                    <label for="edit_is_head_office" class="text-xs font-bold text-slate-700">Head office</label>
                </div>
                <div class="md:col-span-2 lg:col-span-3">
                    <label for="edit_receipt_header" class="mb-1.5 block text-xs font-bold text-slate-700">Receipt header</label>
                    <textarea id="edit_receipt_header" name="receipt_header" maxlength="300" rows="2" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100"><?= branchesPageEscape($editValues['receipt_header'] ?? '') ?></textarea>
                </div>
                <div class="md:col-span-2 lg:col-span-3">
                    <label for="edit_receipt_footer" class="mb-1.5 block text-xs font-bold text-slate-700">Receipt footer</label>
                    <textarea id="edit_receipt_footer" name="receipt_footer" maxlength="300" rows="2" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-100"><?= branchesPageEscape($editValues['receipt_footer'] ?? '') ?></textarea>
                </div>
            </div>
            <div class="flex justify-end"><button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-indigo-700 px-5 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-indigo-800"><i data-lucide="save" class="h-4 w-4"></i>Save branch</button></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-end justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
            <div><p class="text-[11px] font-black uppercase tracking-wider text-slate-400">Organization structure</p><h2 class="mt-1 text-lg font-black text-slate-900">Branch directory</h2><p class="mt-1 text-xs text-slate-500">Branches cannot be deleted; deactivate unused branches to preserve business history.</p></div>
            <span class="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-600"><?= count($visibleBranches) ?> branches</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[850px] text-left text-sm">
                <thead class="bg-slate-50 text-[10px] uppercase tracking-wider text-slate-500">
                    <tr><th class="px-5 py-3">Branch</th><th class="px-4 py-3">Code</th><th class="px-4 py-3 text-center">Users</th><th class="px-4 py-3 text-center">Warehouses</th><th class="px-4 py-3">Status</th><th class="px-5 py-3 text-right">Actions</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($visibleBranches as $branch): ?>
                    <?php
                    $canEditRow = $canEditInContext && ($hasGlobalBranchAccess || ErpAuth::canAccessBranch($db, $userId, (int) $branch['id']));
                    ?>
                    <tr class="transition hover:bg-slate-50/80">
                        <td class="px-5 py-4">
                            <div class="flex items-center gap-2 font-extrabold text-slate-900"><?= branchesPageEscape($branch['name']) ?><?php if ($branch['is_head_office']): ?><span class="rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-black uppercase text-amber-800">Head office</span><?php endif; ?></div>
                            <p class="mt-1 text-xs text-slate-500"><?= branchesPageEscape($branch['city'] ?: 'City not set') ?><?= $branch['phone'] ? ' · ' . branchesPageEscape($branch['phone']) : '' ?></p>
                        </td>
                        <td class="px-4 py-4 font-mono text-xs font-semibold text-slate-600"><?= branchesPageEscape($branch['code']) ?></td>
                        <td class="px-4 py-4 text-center"><span class="rounded-lg bg-slate-100 px-2.5 py-1.5 text-xs font-black text-slate-700"><?= (int) $branch['user_count'] ?></span></td>
                        <td class="px-4 py-4 text-center"><span class="rounded-lg bg-indigo-50 px-2.5 py-1.5 text-xs font-black text-indigo-700"><?= (int) $branch['warehouse_count'] ?></span></td>
                        <td class="px-4 py-4"><span class="rounded-full px-2.5 py-1 text-[10px] font-black <?= $branch['status'] === 'active' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700' ?>"><?= ucfirst(branchesPageEscape($branch['status'])) ?></span></td>
                        <td class="px-5 py-4 text-right"><?php if ($canEditRow): ?><a href="branches.php?branch_id=<?= $contextBranchId ?>&edit=<?= (int) $branch['id'] ?>" class="inline-flex items-center gap-1.5 rounded-xl border border-indigo-200 bg-white px-3 py-2 text-xs font-bold text-indigo-700 transition hover:bg-indigo-50"><i data-lucide="pencil" class="h-4 w-4"></i>Edit</a><?php else: ?><span class="text-xs text-slate-400">View only</span><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$visibleBranches): ?><tr><td colspan="6" class="px-5 py-12 text-center text-sm text-slate-500">No branches are available in your access scope.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
