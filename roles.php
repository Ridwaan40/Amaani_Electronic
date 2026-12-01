<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

$currentUser = ErpAuth::requireUser();
$db = erp_db();
$userId = (int) $currentUser['id'];
$isSuperAdmin = !empty($currentUser['is_super_admin']);

function rolesPageEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rolesPageRenderPermissionGroups(
    array $permissionsByModule,
    array $selectedIds,
    bool $isSuperAdmin,
    bool $readOnly = false,
    array $preservedIds = []
): string {
    $selectedLookup = array_fill_keys(array_map('intval', $selectedIds), true);
    $preservedLookup = array_fill_keys(array_map('intval', $preservedIds), true);
    ob_start();
    ?>
    <div class="grid gap-4 xl:grid-cols-2">
        <?php foreach ($permissionsByModule as $module => $modulePermissions): ?>
        <?php
        $editableCount = 0;
        $selectedCount = 0;
        foreach ($modulePermissions as $permission) {
            $permissionId = (int) $permission['id'];
            $restricted = !$isSuperAdmin
                && (strncmp((string) $permission['code'], 'users.', 6) === 0
                    || strncmp((string) $permission['code'], 'roles.', 6) === 0);
            if (!$restricted && !$readOnly) {
                $editableCount++;
            }
            if (isset($selectedLookup[$permissionId])) {
                $selectedCount++;
            }
        }
        ?>
        <fieldset data-permission-module class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <legend class="px-2">
                <span class="text-sm font-extrabold capitalize text-slate-800"><?= rolesPageEscape(str_replace('_', ' ', (string) $module)) ?></span>
            </legend>
            <div class="mb-3 flex items-center justify-between gap-3 border-b border-slate-200 pb-3">
                <span data-module-count class="text-xs font-bold <?= $readOnly ? 'text-emerald-800' : 'text-slate-600' ?>"><?= $selectedCount ?> of <?= count($modulePermissions) ?> selected</span>
                <?php if (!$readOnly && $editableCount > 0): ?>
                <button type="button" data-permission-toggle class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-[11px] font-bold text-slate-700 transition hover:border-red-300 hover:bg-red-50 hover:text-red-800">
                    Select all
                </button>
                <?php endif; ?>
            </div>
            <div class="grid gap-2 sm:grid-cols-2">
                <?php foreach ($modulePermissions as $permission): ?>
                <?php
                $permissionId = (int) $permission['id'];
                $restricted = !$isSuperAdmin
                    && (strncmp((string) $permission['code'], 'users.', 6) === 0
                        || strncmp((string) $permission['code'], 'roles.', 6) === 0);
                $checked = isset($selectedLookup[$permissionId]);
                $disabled = $readOnly || $restricted;
                $actionLabel = ucwords(str_replace('_', ' ', (string) $permission['action']));
                ?>
                <label class="flex min-w-0 items-start gap-3 rounded-xl border px-3 py-2.5 transition <?= $checked ? 'border-emerald-500 bg-emerald-100 ring-1 ring-emerald-300' : 'border-slate-300 bg-white hover:border-slate-400' ?> <?= $disabled ? 'cursor-not-allowed' : 'cursor-pointer' ?>">
                    <?php if (!$readOnly && $restricted && isset($preservedLookup[$permissionId])): ?>
                    <input type="hidden" name="permission_ids[]" value="<?= $permissionId ?>">
                    <?php endif; ?>
                    <?php if ($readOnly): ?>
                    <input
                        type="checkbox"
                        value="<?= $permissionId ?>"
                        <?= $checked ? 'checked' : '' ?>
                        disabled
                        class="sr-only"
                    >
                    <span aria-hidden="true" class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-md border-2 <?= $checked ? 'border-emerald-700 bg-emerald-700 text-white shadow-sm' : 'border-slate-400 bg-white text-transparent' ?>">
                        <?php if ($checked): ?>
                        <svg viewBox="0 0 20 20" fill="none" class="h-4 w-4"><path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                        <?php endif; ?>
                    </span>
                    <?php else: ?>
                    <input
                        type="checkbox"
                        name="permission_ids[]"
                        value="<?= $permissionId ?>"
                        <?= $checked ? 'checked' : '' ?>
                        <?= $disabled ? 'disabled' : '' ?>
                        data-permission-checkbox
                        class="mt-0.5 h-5 w-5 shrink-0 accent-emerald-700 disabled:opacity-100"
                    >
                    <?php endif; ?>
                    <span class="min-w-0">
                        <span class="block text-xs font-extrabold <?= $checked ? 'text-emerald-950' : 'text-slate-900' ?>"><?= rolesPageEscape($actionLabel) ?></span>
                        <span class="mt-0.5 block break-all font-mono text-[10px] font-semibold text-slate-700"><?= rolesPageEscape($permission['code']) ?></span>
                        <?php if (!empty($permission['description'])): ?>
                        <span class="mt-1 block text-[10px] leading-4 text-slate-700"><?= rolesPageEscape($permission['description']) ?></span>
                        <?php endif; ?>
                    </span>
                </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php endforeach; ?>
    </div>
    <?php
    return (string) ob_get_clean();
}

function rolesPagePostString(string $key): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        throw new InvalidArgumentException('Invalid role form value.');
    }
    return $value;
}

function rolesPagePostedValue(string $key, string $fallback = ''): string
{
    $value = $_POST[$key] ?? null;
    return is_string($value) ? $value : $fallback;
}

function rolesPagePostedArray(string $key, array $fallback = []): array
{
    $value = $_POST[$key] ?? null;
    if (!is_array($value)) {
        return $fallback;
    }
    return array_values(array_filter(
        $value,
        static fn(mixed $item): bool => is_string($item) || is_int($item)
    ));
}

function rolesPageAudit(
    mysqli $db,
    int $actorId,
    int $branchId,
    string $action,
    int $roleId,
    ?array $oldValues,
    ?array $newValues
): void {
    $entityType = 'roles';
    $oldJson = $oldValues === null ? null : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $newJson = $newValues === null ? null : json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $statement = $db->prepare(
        'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->bind_param('iississss', $actorId, $branchId, $action, $entityType, $roleId, $oldJson, $newJson, $ipAddress, $userAgent);
    $statement->execute();
    $statement->close();
}

function rolesPagePostPermissionIds(): array
{
    $rawIds = $_POST['permission_ids'] ?? [];
    if (!is_array($rawIds)) {
        throw new InvalidArgumentException('Choose valid permissions.');
    }
    if (count($rawIds) > 500) {
        throw new InvalidArgumentException('Too many permissions were submitted.');
    }

    $permissionIds = [];
    foreach ($rawIds as $rawId) {
        if (!is_string($rawId) && !is_int($rawId)) {
            throw new InvalidArgumentException('Choose valid permissions.');
        }
        $permissionId = filter_var((string) $rawId, FILTER_VALIDATE_INT);
        if (!$permissionId || $permissionId < 1) {
            throw new InvalidArgumentException('Choose valid permissions.');
        }
        $permissionIds[] = (int) $permissionId;
    }
    return array_values(array_unique($permissionIds));
}

function rolesPageValidatePermissions(
    mysqli $db,
    array $permissionIds,
    bool $isSuperAdmin,
    array $protectedExistingIds = []
): void
{
    $statement = $db->prepare('SELECT code FROM permissions WHERE id = ? LIMIT 1');
    foreach ($permissionIds as $permissionId) {
        $statement->bind_param('i', $permissionId);
        $statement->execute();
        $permission = $statement->get_result()->fetch_assoc();
        if ($permission === null) {
            $statement->close();
            throw new InvalidArgumentException('One or more selected permissions do not exist.');
        }
        $code = (string) $permission['code'];
        if (
            !$isSuperAdmin
            && (strncmp($code, 'users.', 6) === 0 || strncmp($code, 'roles.', 6) === 0)
            && !in_array($permissionId, $protectedExistingIds, true)
        ) {
            $statement->close();
            throw new InvalidArgumentException('Only a super administrator can grant user- or role-management permissions.');
        }
    }
    $statement->close();
}

function rolesPageFetchPermissionIds(mysqli $db, int $roleId): array
{
    $statement = $db->prepare('SELECT permission_id FROM role_permissions WHERE role_id = ? ORDER BY permission_id');
    $statement->bind_param('i', $roleId);
    $statement->execute();
    $result = $statement->get_result();
    $permissionIds = [];
    while ($row = $result->fetch_assoc()) {
        $permissionIds[] = (int) $row['permission_id'];
    }
    $statement->close();
    return $permissionIds;
}

function rolesPageProtectedPermissionIds(mysqli $db, array $permissionIds): array
{
    $protected = [];
    $statement = $db->prepare('SELECT code FROM permissions WHERE id = ? LIMIT 1');
    foreach ($permissionIds as $permissionId) {
        $statement->bind_param('i', $permissionId);
        $statement->execute();
        $permission = $statement->get_result()->fetch_assoc();
        if ($permission !== null) {
            $code = (string) $permission['code'];
            if (strncmp($code, 'users.', 6) === 0 || strncmp($code, 'roles.', 6) === 0) {
                $protected[] = (int) $permissionId;
            }
        }
    }
    $statement->close();
    sort($protected);
    return $protected;
}

function rolesPageCanManageAcrossAssignments(
    mysqli $db,
    int $actorId,
    int $roleId,
    string $permissionCode,
    bool $isSuperAdmin
): bool {
    if ($isSuperAdmin) {
        return true;
    }

    $limitStatement = $db->prepare('SELECT COUNT(*) AS limit_count FROM role_limits WHERE role_id = ?');
    $limitStatement->bind_param('i', $roleId);
    $limitStatement->execute();
    $hasLimits = (int) $limitStatement->get_result()->fetch_assoc()['limit_count'] > 0;
    $limitStatement->close();
    if ($hasLimits) {
        return false;
    }

    $statement = $db->prepare('SELECT DISTINCT branch_id FROM user_branch_roles WHERE role_id = ?');
    $statement->bind_param('i', $roleId);
    $statement->execute();
    $result = $statement->get_result();
    $branchIds = [];
    while ($row = $result->fetch_assoc()) {
        if ($row['branch_id'] === null) {
            $statement->close();
            return false;
        }
        $branchIds[] = (int) $row['branch_id'];
    }
    $statement->close();
    foreach ($branchIds as $branchId) {
        if (
            !ErpAuth::canAccessBranch($db, $actorId, $branchId)
            || !ErpAuth::hasPermission($db, $actorId, $branchId, $permissionCode)
        ) {
            return false;
        }
    }
    return true;
}

$branchResult = $db->query("SELECT id, name FROM branches WHERE status = 'active' ORDER BY name");
$allBranches = $branchResult->fetch_all(MYSQLI_ASSOC);
$accessibleBranches = $isSuperAdmin
    ? $allBranches
    : array_values(array_filter(
        $allBranches,
        static fn(array $branch): bool => ErpAuth::canAccessBranch($db, $userId, (int) $branch['id'])
    ));
if (!$accessibleBranches) {
    http_response_code(403);
    exit('No accessible branches are available.');
}

$requestedBranchId = filter_var($_GET['branch_id'] ?? (string) ($currentUser['branch_id'] ?? ''), FILTER_VALIDATE_INT);
$selectedBranch = null;
foreach ($accessibleBranches as $branch) {
    if ((int) $branch['id'] === (int) $requestedBranchId) {
        $selectedBranch = $branch;
        break;
    }
}
if ($selectedBranch === null) {
    http_response_code(403);
    exit('You cannot manage roles for this branch.');
}
$branchId = (int) $selectedBranch['id'];
$_GET['branch'] = (string) $selectedBranch['name'];
ErpAuth::requirePermission($db, 'roles.view', $branchId);
$canCreate = ErpAuth::hasPermission($db, $userId, $branchId, 'roles.create');
$canEdit = ErpAuth::hasPermission($db, $userId, $branchId, 'roles.edit');
$canDelete = ErpAuth::hasPermission($db, $userId, $branchId, 'roles.delete');

$successMessage = (string) ($_SESSION['roles_page_flash'] ?? '');
unset($_SESSION['roles_page_flash']);
$errorMessage = '';
$transactionStarted = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        $action = $_POST['action'] ?? '';
        if (!is_string($action)) {
            throw new InvalidArgumentException('Invalid role-management action.');
        }

        if ($action === 'create' || $action === 'update') {
            ErpAuth::requirePermission($db, $action === 'create' ? 'roles.create' : 'roles.edit', $branchId);
            $name = trim(rolesPagePostString('name'));
            $code = strtoupper(trim(rolesPagePostString('code')));
            $description = trim(rolesPagePostString('description'));
            $permissionIds = rolesPagePostPermissionIds();
            if ($name === '' || strlen($name) > 80) {
                throw new InvalidArgumentException('Role name must be between 1 and 80 characters.');
            }
            if (!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $code)) {
                throw new InvalidArgumentException('Role code must be 2–40 characters, starting with a letter and using only letters, numbers or underscores.');
            }
            if (strlen($description) > 255) {
                throw new InvalidArgumentException('Description must be no more than 255 characters.');
            }
            $db->begin_transaction();
            $transactionStarted = true;
            $roleId = 0;
            $oldRole = null;
            $oldPermissionIds = [];
            if ($action === 'create') {
                rolesPageValidatePermissions($db, $permissionIds, $isSuperAdmin);
                $check = $db->prepare('SELECT id FROM roles WHERE code = ? LIMIT 1');
                $check->bind_param('s', $code);
                $check->execute();
                $exists = $check->get_result()->num_rows === 1;
                $check->close();
                if ($exists) {
                    throw new InvalidArgumentException('That role code is already in use.');
                }
                $createdBy = $userId;
                $insert = $db->prepare(
                    'INSERT INTO roles (code, name, description, is_system, created_by) VALUES (?, ?, ?, 0, ?)'
                );
                $insert->bind_param('sssi', $code, $name, $description, $createdBy);
                $insert->execute();
                $roleId = (int) $db->insert_id;
                $insert->close();
            } else {
                $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$roleId || $roleId < 1) {
                    throw new InvalidArgumentException('Select a valid role.');
                }
                $roleStatement = $db->prepare(
                    'SELECT id, code, name, description, is_system FROM roles WHERE id = ? FOR UPDATE'
                );
                $roleStatement->bind_param('i', $roleId);
                $roleStatement->execute();
                $oldRole = $roleStatement->get_result()->fetch_assoc();
                $roleStatement->close();
                if ($oldRole === null || (bool) $oldRole['is_system']) {
                    throw new InvalidArgumentException('System roles cannot be changed here.');
                }
                if (!rolesPageCanManageAcrossAssignments($db, $userId, $roleId, 'roles.edit', $isSuperAdmin)) {
                    throw new InvalidArgumentException('You need role-edit permission for every branch using this role.');
                }
                $check = $db->prepare('SELECT id FROM roles WHERE code = ? AND id <> ? LIMIT 1');
                $check->bind_param('si', $code, $roleId);
                $check->execute();
                $exists = $check->get_result()->num_rows === 1;
                $check->close();
                if ($exists) {
                    throw new InvalidArgumentException('That role code is already in use.');
                }
                $oldPermissionIds = rolesPageFetchPermissionIds($db, $roleId);
                $oldProtectedIds = rolesPageProtectedPermissionIds($db, $oldPermissionIds);
                $submittedProtectedIds = rolesPageProtectedPermissionIds($db, $permissionIds);
                if (!$isSuperAdmin && $submittedProtectedIds !== $oldProtectedIds) {
                    throw new InvalidArgumentException('Only a super administrator can change user- or role-management permissions.');
                }
                rolesPageValidatePermissions(
                    $db,
                    $permissionIds,
                    $isSuperAdmin,
                    $oldProtectedIds
                );
                $updatedBy = $userId;
                $update = $db->prepare(
                    'UPDATE roles SET code = ?, name = ?, description = ?, updated_by = ? WHERE id = ?'
                );
                $update->bind_param('sssii', $code, $name, $description, $updatedBy, $roleId);
                $update->execute();
                $update->close();
                $remove = $db->prepare('DELETE FROM role_permissions WHERE role_id = ?');
                $remove->bind_param('i', $roleId);
                $remove->execute();
                $remove->close();
            }

            if ($permissionIds) {
                $mapping = $db->prepare('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
                foreach ($permissionIds as $permissionId) {
                    $mapping->bind_param('ii', $roleId, $permissionId);
                    $mapping->execute();
                }
                $mapping->close();
            }
            rolesPageAudit(
                $db,
                $userId,
                $branchId,
                $action,
                $roleId,
                $oldRole === null ? null : [
                    'code' => $oldRole['code'],
                    'name' => $oldRole['name'],
                    'description' => $oldRole['description'],
                    'permission_ids' => $oldPermissionIds,
                ],
                ['code' => $code, 'name' => $name, 'description' => $description, 'permission_ids' => $permissionIds]
            );
            $db->commit();
            $transactionStarted = false;
            $_SESSION['roles_page_flash'] = $action === 'create' ? 'Role created.' : 'Role and permission matrix updated.';
            header('Location: roles.php?branch_id=' . $branchId);
            exit;
        }

        if ($action === 'delete') {
            ErpAuth::requirePermission($db, 'roles.delete', $branchId);
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$roleId || $roleId < 1) {
                throw new InvalidArgumentException('Select a valid role.');
            }
            $db->begin_transaction();
            $transactionStarted = true;
            $roleStatement = $db->prepare(
                'SELECT id, code, name, description, is_system FROM roles WHERE id = ? FOR UPDATE'
            );
            $roleStatement->bind_param('i', $roleId);
            $roleStatement->execute();
            $role = $roleStatement->get_result()->fetch_assoc();
            $roleStatement->close();
            if ($role === null || (bool) $role['is_system']) {
                throw new InvalidArgumentException('System roles cannot be deleted.');
            }
            if (!rolesPageCanManageAcrossAssignments($db, $userId, (int) $roleId, 'roles.delete', $isSuperAdmin)) {
                throw new InvalidArgumentException('You need role-delete permission for every branch using this role.');
            }
            $usage = $db->prepare('SELECT COUNT(*) AS assignment_count FROM user_branch_roles WHERE role_id = ?');
            $usage->bind_param('i', $roleId);
            $usage->execute();
            $assignmentCount = (int) $usage->get_result()->fetch_assoc()['assignment_count'];
            $usage->close();
            $limitUsage = $db->prepare('SELECT COUNT(*) AS limit_count FROM role_limits WHERE role_id = ?');
            $limitUsage->bind_param('i', $roleId);
            $limitUsage->execute();
            $limitCount = (int) $limitUsage->get_result()->fetch_assoc()['limit_count'];
            $limitUsage->close();
            if ($assignmentCount > 0 || $limitCount > 0) {
                throw new InvalidArgumentException('This role is still assigned to users or has role limits. Remove those references before deletion.');
            }
            $permissionIds = rolesPageFetchPermissionIds($db, $roleId);
            rolesPageAudit(
                $db,
                $userId,
                $branchId,
                'delete',
                $roleId,
                [
                    'code' => $role['code'],
                    'name' => $role['name'],
                    'description' => $role['description'],
                    'permission_ids' => $permissionIds,
                ],
                null
            );
            $delete = $db->prepare('DELETE FROM roles WHERE id = ?');
            $delete->bind_param('i', $roleId);
            $delete->execute();
            $delete->close();
            $db->commit();
            $transactionStarted = false;
            $_SESSION['roles_page_flash'] = 'Role deleted.';
            header('Location: roles.php?branch_id=' . $branchId);
            exit;
        }

        throw new InvalidArgumentException('Unsupported role-management action.');
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        if (!$exception instanceof InvalidArgumentException) {
            error_log('Role management failure: ' . $exception->getMessage());
        }
        $errorMessage = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'The request could not be completed. Check for duplicate values and try again.';
    }
}

$rolesResult = $db->query(
    'SELECT r.id, r.code, r.name, r.description, r.is_system, '
    . '(SELECT COUNT(*) FROM user_branch_roles ubr WHERE ubr.role_id = r.id) AS assignment_count, '
    . '(SELECT COUNT(*) FROM role_limits rl WHERE rl.role_id = r.id) AS limit_count, '
    . '(SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS permission_count '
    . 'FROM roles r ORDER BY r.is_system DESC, r.name'
);
$roles = $rolesResult->fetch_all(MYSQLI_ASSOC);
$roleManagement = [];
foreach ($roles as $role) {
    if ((bool) $role['is_system']) {
        continue;
    }
    $roleManagement[(int) $role['id']] = [
        'edit' => $canEdit && rolesPageCanManageAcrossAssignments($db, $userId, (int) $role['id'], 'roles.edit', $isSuperAdmin),
        'delete' => $canDelete && (int) $role['limit_count'] === 0
            && rolesPageCanManageAcrossAssignments($db, $userId, (int) $role['id'], 'roles.delete', $isSuperAdmin),
    ];
}
$permissionResult = $db->query('SELECT id, code, module, action, description FROM permissions ORDER BY module, action, code');
$permissions = $permissionResult->fetch_all(MYSQLI_ASSOC);
$permissionsByModule = [];
foreach ($permissions as $permission) {
    $module = (string) $permission['module'];
    $permissionsByModule[$module][] = $permission;
}

$editRole = null;
$editPermissionIds = [];
$requestedRoleId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);
if ($requestedRoleId && $requestedRoleId > 0) {
    $roleStatement = $db->prepare(
        'SELECT id, code, name, description, is_system FROM roles WHERE id = ? LIMIT 1'
    );
    $roleStatement->bind_param('i', $requestedRoleId);
    $roleStatement->execute();
    $editRole = $roleStatement->get_result()->fetch_assoc();
    $roleStatement->close();
    if ($editRole !== null && !(bool) $editRole['is_system'] && $canEdit) {
        $editPermissionIds = rolesPageFetchPermissionIds($db, (int) $requestedRoleId);
    } elseif ($editRole !== null && (bool) $editRole['is_system']) {
        $editPermissionIds = rolesPageFetchPermissionIds($db, (int) $requestedRoleId);
    } else {
        $editRole = null;
    }
}

$csrfToken = ErpSecurity::csrfToken();
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <section class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-5 bg-gradient-to-r from-white via-white to-red-50/70 px-5 py-5 sm:px-7">
            <div class="flex items-start gap-4">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-red-100 text-red-700">
                    <i data-lucide="shield-check" class="h-6 w-6"></i>
                </div>
                <div>
                    <p class="text-[11px] font-black uppercase tracking-[0.16em] text-red-700">Access control</p>
                    <h1 class="mt-1 text-2xl font-black tracking-tight text-slate-900">Roles &amp; Permissions</h1>
                    <p class="mt-1 max-w-2xl text-sm text-slate-500">Create custom roles and assign clear, module-based access rights.</p>
                </div>
            </div>
            <form method="get" class="flex items-center gap-3 rounded-2xl border border-slate-200 bg-white p-3">
                <label for="branch_id" class="text-xs font-bold text-slate-600">Branch scope</label>
                <select id="branch_id" name="branch_id" onchange="this.form.submit()" class="min-w-40 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-800 focus:border-red-400 focus:outline-none focus:ring-2 focus:ring-red-100">
                    <?php foreach ($accessibleBranches as $branch): ?>
                    <option value="<?= (int) $branch['id'] ?>" <?= (int) $branch['id'] === $branchId ? 'selected' : '' ?>><?= rolesPageEscape($branch['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <div class="grid gap-px border-t border-slate-200 bg-slate-200 sm:grid-cols-3">
            <div class="bg-white px-5 py-4">
                <p class="text-xs font-semibold text-slate-500">Defined roles</p>
                <p class="mt-1 text-2xl font-black text-slate-900"><?= count($roles) ?></p>
            </div>
            <div class="bg-white px-5 py-4">
                <p class="text-xs font-semibold text-slate-500">Available permissions</p>
                <p class="mt-1 text-2xl font-black text-slate-900"><?= count($permissions) ?></p>
            </div>
            <div class="bg-white px-5 py-4">
                <p class="text-xs font-semibold text-slate-500">Branch</p>
                <p class="mt-1 truncate text-base font-extrabold text-slate-900"><?= rolesPageEscape($selectedBranch['name']) ?></p>
            </div>
        </div>
    </section>

    <?php if ($successMessage !== ''): ?>
    <div role="status" class="flex items-center gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">
        <i data-lucide="circle-check" class="h-5 w-5 shrink-0"></i>
        <?= rolesPageEscape($successMessage) ?>
    </div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
    <div role="alert" class="flex items-center gap-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700">
        <i data-lucide="circle-alert" class="h-5 w-5 shrink-0"></i>
        <?= rolesPageEscape($errorMessage) ?>
    </div>
    <?php endif; ?>

    <?php if ($canCreate): ?>
    <?php $createFormSubmitted = is_string($_POST['action'] ?? null) && $_POST['action'] === 'create'; ?>
    <?php $postedCreatePermissionIds = $createFormSubmitted ? rolesPagePostedArray('permission_ids') : []; ?>
    <details class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm" <?= $createFormSubmitted ? 'open' : '' ?>>
        <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-4 px-5 py-4 transition hover:bg-slate-50 sm:px-6">
            <div class="flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-red-100 text-red-700"><i data-lucide="user-round-plus" class="h-5 w-5"></i></span>
                <span>
                    <span class="block text-base font-black text-slate-900">Create a custom role</span>
                    <span class="mt-0.5 block text-xs text-slate-500">Set role details, then choose its module permissions.</span>
                </span>
            </div>
            <span class="rounded-xl bg-slate-100 px-3 py-2 text-xs font-bold text-slate-600">Open / close</span>
        </summary>
        <div class="border-t border-slate-200 p-5 sm:p-6">
            <form method="post" class="space-y-6">
                <input type="hidden" name="csrf_token" value="<?= rolesPageEscape($csrfToken) ?>">
                <input type="hidden" name="action" value="create">
                <div class="grid gap-4 rounded-2xl bg-slate-50 p-4 md:grid-cols-2">
                    <div>
                        <label class="mb-1.5 block text-xs font-bold text-slate-700" for="new_role_name">Role name</label>
                        <input id="new_role_name" name="name" maxlength="80" required value="<?= rolesPageEscape($createFormSubmitted ? rolesPagePostedValue('name') : '') ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm focus:border-red-400 focus:outline-none focus:ring-2 focus:ring-red-100">
                    </div>
                    <div>
                        <label class="mb-1.5 block text-xs font-bold text-slate-700" for="new_role_code">Role code</label>
                        <input id="new_role_code" name="code" maxlength="40" pattern="[A-Za-z][A-Za-z0-9_]{1,39}" required value="<?= rolesPageEscape($createFormSubmitted ? rolesPagePostedValue('code') : '') ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm uppercase focus:border-red-400 focus:outline-none focus:ring-2 focus:ring-red-100">
                        <p class="mt-1 text-[11px] text-slate-500">Use 2–40 letters, numbers, or underscores; start with a letter.</p>
                    </div>
                    <div class="md:col-span-2">
                        <label class="mb-1.5 block text-xs font-bold text-slate-700" for="new_role_description">Description <span class="font-normal text-slate-400">(optional)</span></label>
                        <input id="new_role_description" name="description" maxlength="255" value="<?= rolesPageEscape($createFormSubmitted ? rolesPagePostedValue('description') : '') ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm focus:border-red-400 focus:outline-none focus:ring-2 focus:ring-red-100">
                    </div>
                </div>
                <div>
                    <div class="mb-4 flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-black text-slate-900">Choose permissions</h3>
                            <p class="mt-1 text-xs text-slate-500">Permissions are grouped by module. Check individual actions or select an entire module.</p>
                        </div>
                        <span class="rounded-full bg-slate-100 px-3 py-1 text-[11px] font-bold text-slate-600"><?= count($permissions) ?> available</span>
                    </div>
                    <?= rolesPageRenderPermissionGroups($permissionsByModule, $postedCreatePermissionIds, $isSuperAdmin) ?>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                    <p class="text-xs text-slate-500">System roles remain read-only and cannot be changed or deleted here.</p>
                    <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-[#c00000] px-5 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-red-300 focus:ring-offset-2">
                        <i data-lucide="plus" class="h-4 w-4"></i>
                        Create role
                    </button>
                </div>
            </form>
        </div>
    </details>
    <?php endif; ?>

    <?php if ($editRole !== null && !$editRole['is_system'] && !empty($roleManagement[(int) $editRole['id']]['edit'])): ?>
    <section id="role-editor" class="overflow-hidden rounded-3xl border border-blue-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-blue-100 bg-blue-50/70 px-5 py-4 sm:px-6">
            <div>
                <p class="text-[11px] font-black uppercase tracking-wider text-blue-700">Custom role editor</p>
                <h2 class="mt-1 text-lg font-black text-slate-900"><?= rolesPageEscape($editRole['name']) ?></h2>
            </div>
            <a href="roles.php?branch_id=<?= $branchId ?>" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-600 transition hover:border-red-200 hover:text-red-700">
                <i data-lucide="x" class="h-4 w-4"></i>
                Close editor
            </a>
        </div>
        <form method="post" class="space-y-6 p-5 sm:p-6">
            <input type="hidden" name="csrf_token" value="<?= rolesPageEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="role_id" value="<?= (int) $editRole['id'] ?>">
            <div class="grid gap-4 rounded-2xl bg-slate-50 p-4 md:grid-cols-2">
                <div>
                    <label class="mb-1.5 block text-xs font-bold text-slate-700" for="edit_role_name">Role name</label>
                    <input id="edit_role_name" name="name" maxlength="80" required value="<?= rolesPageEscape(($_POST['action'] ?? '') === 'update' ? rolesPagePostedValue('name', (string) $editRole['name']) : $editRole['name']) ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100">
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-bold text-slate-700" for="edit_role_code">Role code</label>
                    <input id="edit_role_code" name="code" maxlength="40" pattern="[A-Za-z][A-Za-z0-9_]{1,39}" required value="<?= rolesPageEscape(($_POST['action'] ?? '') === 'update' ? rolesPagePostedValue('code', (string) $editRole['code']) : $editRole['code']) ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100">
                </div>
                <div class="md:col-span-2">
                    <label class="mb-1.5 block text-xs font-bold text-slate-700" for="edit_role_description">Description <span class="font-normal text-slate-400">(optional)</span></label>
                    <input id="edit_role_description" name="description" maxlength="255" value="<?= rolesPageEscape(($_POST['action'] ?? '') === 'update' ? rolesPagePostedValue('description', (string) $editRole['description']) : $editRole['description']) ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100">
                </div>
            </div>
            <?php $updateFormSubmitted = is_string($_POST['action'] ?? null) && $_POST['action'] === 'update'; ?>
            <?php $postedEditPermissionIds = $updateFormSubmitted
                ? array_map('strval', rolesPagePostedArray('permission_ids'))
                : array_map('strval', $editPermissionIds); ?>
            <div>
                <div class="mb-4">
                    <h3 class="text-sm font-black text-slate-900">Role permissions</h3>
                    <p class="mt-1 text-xs text-slate-500">Review checked actions by module. Changes apply anywhere this role is assigned.</p>
                </div>
                <?= rolesPageRenderPermissionGroups($permissionsByModule, $postedEditPermissionIds, $isSuperAdmin, false, $editPermissionIds) ?>
            </div>
            <div class="flex justify-end border-t border-slate-100 pt-4">
                <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-blue-700 px-5 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-blue-800 focus:outline-none focus:ring-2 focus:ring-blue-300 focus:ring-offset-2">
                    <i data-lucide="save" class="h-4 w-4"></i>
                    Save role changes
                </button>
            </div>
        </form>
    </section>
    <?php elseif ($editRole !== null && $editRole['is_system']): ?>
    <div id="assigned-permissions-modal" data-close-url="roles.php?branch_id=<?= $branchId ?>" class="fixed inset-0 z-[100] flex items-center justify-center p-3 sm:p-6" role="dialog" aria-modal="true" aria-labelledby="assigned-permissions-title" tabindex="-1">
        <a href="roles.php?branch_id=<?= $branchId ?>" class="absolute inset-0 bg-slate-950/80 backdrop-blur-sm" aria-label="Close assigned permissions"></a>
        <div class="relative z-10 flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl ring-1 ring-white/30">
            <header class="flex items-start justify-between gap-4 bg-slate-900 px-5 py-4 text-white sm:px-7">
                <div class="flex min-w-0 items-start gap-3">
                    <span class="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-500 text-white"><i data-lucide="shield-check" class="h-5 w-5"></i></span>
                    <div class="min-w-0">
                        <p class="text-[10px] font-black uppercase tracking-[0.16em] text-emerald-300">Assigned permissions</p>
                        <h2 id="assigned-permissions-title" class="mt-1 truncate text-xl font-black"><?= rolesPageEscape($editRole['name']) ?></h2>
                        <p class="mt-1 text-xs text-slate-300">This system role is read-only. System roles cannot be edited or deleted from this page.</p>
                    </div>
                </div>
                <a href="roles.php?branch_id=<?= $branchId ?>" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 text-white transition hover:bg-white/20" aria-label="Close assigned permissions">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </a>
            </header>
            <div class="overflow-y-auto bg-slate-50 p-4 sm:p-6">
                <div class="mb-5 flex items-start gap-3 rounded-2xl border border-emerald-300 bg-emerald-100 p-4 text-sm text-emerald-950">
                    <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md bg-emerald-700 text-white">
                        <svg viewBox="0 0 20 20" fill="none" class="h-4 w-4"><path d="m4 10 4 4 8-8" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                    </span>
                    <p><strong>Checked in green = granted.</strong> Unchecked permissions are not assigned. All controls in this system-role view are read-only.</p>
                </div>
                <?= rolesPageRenderPermissionGroups($permissionsByModule, $editPermissionIds, $isSuperAdmin, true) ?>
            </div>
            <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 bg-white px-5 py-4 sm:px-7">
                <p class="text-xs font-semibold text-slate-600"><span class="font-black text-emerald-800"><?= count($editPermissionIds) ?></span> permissions granted to this role</p>
                <a href="roles.php?branch_id=<?= $branchId ?>" class="inline-flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-slate-700">
                    <i data-lucide="x" class="h-4 w-4"></i>
                    Close
                </a>
            </footer>
        </div>
    </div>
    <?php endif; ?>

    <section class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-end justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
            <div>
                <p class="text-[11px] font-black uppercase tracking-wider text-slate-400">Role directory</p>
                <h2 class="mt-1 text-lg font-black text-slate-900">Defined roles</h2>
                <p class="mt-1 text-xs text-slate-500">Role definitions are global; changes apply anywhere a role is assigned.</p>
            </div>
            <span class="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-600"><?= count($roles) ?> total</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[760px] text-left text-sm">
                <thead class="bg-slate-50 text-[10px] uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-5 py-3">Role</th>
                        <th class="px-4 py-3">Code</th>
                        <th class="px-4 py-3 text-center">Access</th>
                        <th class="px-4 py-3 text-center">Users</th>
                        <th class="px-4 py-3">Type</th>
                        <th class="px-5 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($roles as $role): ?>
                    <tr class="transition hover:bg-slate-50/80">
                        <td class="px-5 py-4">
                            <div class="font-extrabold text-slate-900"><?= rolesPageEscape($role['name']) ?></div>
                            <?php if ($role['description']): ?><div class="mt-1 max-w-sm text-xs text-slate-500"><?= rolesPageEscape($role['description']) ?></div><?php endif; ?>
                        </td>
                        <td class="px-4 py-4 font-mono text-xs font-semibold text-slate-600"><?= rolesPageEscape($role['code']) ?></td>
                        <td class="px-4 py-4 text-center">
                            <span class="inline-flex min-w-9 justify-center rounded-lg bg-violet-50 px-2.5 py-1.5 text-xs font-black text-violet-700"><?= (int) $role['permission_count'] ?></span>
                        </td>
                        <td class="px-4 py-4 text-center">
                            <span class="inline-flex min-w-9 justify-center rounded-lg bg-slate-100 px-2.5 py-1.5 text-xs font-black text-slate-700"><?= (int) $role['assignment_count'] ?></span>
                        </td>
                        <td class="px-4 py-4">
                            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[10px] font-black <?= $role['is_system'] ? 'bg-amber-50 text-amber-800' : 'bg-blue-50 text-blue-700' ?>">
                                <span class="h-1.5 w-1.5 rounded-full <?= $role['is_system'] ? 'bg-amber-500' : 'bg-blue-500' ?>"></span>
                                <?= $role['is_system'] ? 'System' : 'Custom' ?>
                            </span>
                        </td>
                        <td class="px-5 py-4">
                            <div class="flex justify-end gap-2">
                                <?php if ($role['is_system']): ?>
                                <a href="roles.php?branch_id=<?= $branchId ?>&edit=<?= (int) $role['id'] ?>" class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-600 transition hover:border-amber-300 hover:bg-amber-50 hover:text-amber-800">
                                    <i data-lucide="list-checks" class="h-4 w-4"></i> View permissions
                                </a>
                                <?php else: ?>
                                <?php if (!empty($roleManagement[(int) $role['id']]['edit'])): ?>
                                <a href="roles.php?branch_id=<?= $branchId ?>&edit=<?= (int) $role['id'] ?>" class="inline-flex items-center gap-1.5 rounded-xl border border-blue-200 bg-white px-3 py-2 text-xs font-bold text-blue-700 transition hover:bg-blue-50">
                                    <i data-lucide="pencil" class="h-4 w-4"></i> Edit
                                </a>
                                <?php endif; ?>
                                <?php if (!empty($roleManagement[(int) $role['id']]['delete']) && (int) $role['assignment_count'] === 0 && (int) $role['limit_count'] === 0): ?>
                                <form method="post" onsubmit="return confirm('Permanently delete this unused custom role?')">
                                    <input type="hidden" name="csrf_token" value="<?= rolesPageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="role_id" value="<?= (int) $role['id'] ?>">
                                    <button type="submit" class="inline-flex items-center gap-1.5 rounded-xl border border-red-200 bg-white px-3 py-2 text-xs font-bold text-red-700 transition hover:bg-red-50">
                                        <i data-lucide="trash-2" class="h-4 w-4"></i> Delete
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$roles): ?>
                    <tr><td colspan="6" class="px-5 py-12 text-center">
                        <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-100 text-slate-400"><i data-lucide="shield-off" class="h-6 w-6"></i></span>
                        <span class="mt-3 block text-sm font-bold text-slate-700">No roles are defined</span>
                        <span class="mt-1 block text-xs text-slate-500">Create a custom role to get started.</span>
                    </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
var assignedPermissionsModal = document.getElementById('assigned-permissions-modal');
if (assignedPermissionsModal) {
    var closeAssignedPermissionsUrl = assignedPermissionsModal.getAttribute('data-close-url');
    document.body.classList.add('overflow-hidden');
    assignedPermissionsModal.focus();
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && closeAssignedPermissionsUrl) {
            window.location.href = closeAssignedPermissionsUrl;
        }
    });
}

document.querySelectorAll('[data-permission-module]').forEach(function (module) {
    var checkboxes = Array.from(module.querySelectorAll('input[type="checkbox"]'));
    var editableCheckboxes = checkboxes.filter(function (checkbox) {
        return !checkbox.disabled;
    });
    var count = module.querySelector('[data-module-count]');
    var toggle = module.querySelector('[data-permission-toggle]');

    function updateModuleState() {
        var selectedCount = checkboxes.filter(function (checkbox) {
            return checkbox.checked;
        }).length;
        if (count) {
            count.textContent = selectedCount + ' of ' + checkboxes.length + ' selected';
        }
        if (toggle) {
            var allSelected = editableCheckboxes.length > 0 && editableCheckboxes.every(function (checkbox) {
                return checkbox.checked;
            });
            toggle.textContent = allSelected ? 'Clear selection' : 'Select all';
        }
    }

    editableCheckboxes.forEach(function (checkbox) {
        checkbox.addEventListener('change', updateModuleState);
    });
    if (toggle) {
        toggle.addEventListener('click', function () {
            var allSelected = editableCheckboxes.length > 0 && editableCheckboxes.every(function (checkbox) {
                return checkbox.checked;
            });
            editableCheckboxes.forEach(function (checkbox) {
                checkbox.checked = !allSelected;
            });
            updateModuleState();
        });
    }
    updateModuleState();
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
