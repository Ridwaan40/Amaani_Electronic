<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

$currentUser = ErpAuth::requireUser();
$db = erp_db();
$userId = (int) $currentUser['id'];
$isSuperAdmin = !empty($currentUser['is_super_admin']);

function usersPageEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function usersPagePostString(string $key): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        throw new InvalidArgumentException('Invalid user form value.');
    }
    return $value;
}

function usersPagePostedValue(string $key, string $fallback = ''): string
{
    $value = $_POST[$key] ?? null;
    return is_string($value) ? $value : $fallback;
}

function usersPageAudit(
    mysqli $db,
    int $actorId,
    int $branchId,
    string $action,
    int $entityId,
    ?array $oldValues,
    ?array $newValues
): void {
    $entityType = 'users';
    $oldJson = $oldValues === null ? null : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $newJson = $newValues === null ? null : json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $statement = $db->prepare(
        'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->bind_param('iississss', $actorId, $branchId, $action, $entityType, $entityId, $oldJson, $newJson, $ipAddress, $userAgent);
    $statement->execute();
    $statement->close();
}

function usersPagePostRoleIds(): array
{
    $rawIds = $_POST['role_ids'] ?? [];
    if (!is_array($rawIds)) {
        throw new InvalidArgumentException('Choose valid role assignments.');
    }
    if (count($rawIds) > 200) {
        throw new InvalidArgumentException('Too many role assignments were submitted.');
    }

    $roleIds = [];
    foreach ($rawIds as $rawId) {
        if (!is_string($rawId) && !is_int($rawId)) {
            throw new InvalidArgumentException('Choose valid role assignments.');
        }
        $roleId = filter_var((string) $rawId, FILTER_VALIDATE_INT);
        if (!$roleId || $roleId < 1) {
            throw new InvalidArgumentException('Choose valid role assignments.');
        }
        $roleIds[] = (int) $roleId;
    }

    return array_values(array_unique($roleIds));
}

function usersPageValidateRoles(
    mysqli $db,
    array $roleIds,
    bool $isSuperAdmin,
    int $actorId,
    int $branchId
): void
{
    $statement = $db->prepare('SELECT id FROM roles WHERE id = ? LIMIT 1');
    $permissionStatement = $db->prepare(
        'SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id '
        . "WHERE rp.role_id = ? AND (p.code LIKE 'users.%' OR p.code LIKE 'roles.%')"
    );
    foreach ($roleIds as $roleId) {
        $statement->bind_param('i', $roleId);
        $statement->execute();
        $role = $statement->get_result()->fetch_assoc();
        if ($role === null) {
            $statement->close();
            $permissionStatement->close();
            throw new InvalidArgumentException('One or more selected roles do not exist.');
        }
        if (!$isSuperAdmin) {
            $permissionStatement->bind_param('i', $roleId);
            $permissionStatement->execute();
            $permissionResult = $permissionStatement->get_result();
            while ($permission = $permissionResult->fetch_assoc()) {
                if (!ErpAuth::hasPermission($db, $actorId, $branchId, (string) $permission['code'])) {
                    $statement->close();
                    $permissionStatement->close();
                    throw new InvalidArgumentException(
                        'You cannot assign a role that grants user- or role-management permissions you do not have.'
                    );
                }
            }
        }
    }
    $statement->close();
    $permissionStatement->close();
}

function usersPageHasBranchMembership(mysqli $db, int $targetId, int $branchId): bool
{
    $statement = $db->prepare(
        'SELECT 1 FROM user_branch_roles WHERE user_id = ? AND (branch_id = ? OR branch_id IS NULL) LIMIT 1'
    );
    $statement->bind_param('ii', $targetId, $branchId);
    $statement->execute();
    $allowed = $statement->get_result()->num_rows === 1;
    $statement->close();
    return $allowed;
}

function usersPageCanManageAcrossBranches(
    mysqli $db,
    int $actorId,
    int $targetId,
    string $permissionCode,
    bool $isSuperAdmin
): bool {
    if ($isSuperAdmin) {
        return true;
    }

    $statement = $db->prepare('SELECT DISTINCT branch_id FROM user_branch_roles WHERE user_id = ?');
    $statement->bind_param('i', $targetId);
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
    if (!$branchIds) {
        return false;
    }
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

function usersPageCanSeeTarget(mysqli $db, int $targetId, array $accessibleBranchIds): bool
{
    $branchSql = implode(',', array_map('intval', $accessibleBranchIds));
    if ($branchSql === '') {
        return false;
    }
    $statement = $db->prepare(
        'SELECT 1 FROM users u WHERE u.id = ? AND u.is_super_admin = 0 AND ('
        . "u.default_branch_id IN ({$branchSql}) OR EXISTS (SELECT 1 FROM user_branch_roles ubr "
        . "WHERE ubr.user_id = u.id AND (ubr.branch_id IN ({$branchSql}) OR ubr.branch_id IS NULL))) LIMIT 1"
    );
    $statement->bind_param('i', $targetId);
    $statement->execute();
    $visible = $statement->get_result()->num_rows === 1;
    $statement->close();
    return $visible;
}

$branchResult = $db->query("SELECT id, name FROM branches WHERE status = 'active' ORDER BY name");
$allBranches = $branchResult->fetch_all(MYSQLI_ASSOC);
$accessibleBranches = $isSuperAdmin
    ? $allBranches
    : array_values(array_filter(
        $allBranches,
        static fn(array $branch): bool => ErpAuth::canAccessBranch($db, $userId, (int) $branch['id'])
    ));
$accessibleBranchIds = array_map(static fn(array $branch): int => (int) $branch['id'], $accessibleBranches);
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
    exit('You cannot manage users for this branch.');
}
$branchId = (int) $selectedBranch['id'];
$_GET['branch'] = (string) $selectedBranch['name'];
ErpAuth::requirePermission($db, 'users.view', $branchId);

$canCreate = ErpAuth::hasPermission($db, $userId, $branchId, 'users.create')
    && ErpAuth::hasPermission($db, $userId, $branchId, 'users.assign_roles');
$canEdit = ErpAuth::hasPermission($db, $userId, $branchId, 'users.edit');
$canDeactivate = ErpAuth::hasPermission($db, $userId, $branchId, 'users.delete');
$canResetPassword = ErpAuth::hasPermission($db, $userId, $branchId, 'users.reset_password');
$canAssignRoles = ErpAuth::hasPermission($db, $userId, $branchId, 'users.assign_roles');

$successMessage = '';
$temporaryPassword = '';
$flash = $_SESSION['users_page_flash'] ?? [];
unset($_SESSION['users_page_flash']);
if (is_array($flash)) {
    $successMessage = (string) ($flash['message'] ?? '');
    $temporaryPassword = (string) ($flash['temporary_password'] ?? '');
}
$errorMessage = '';
$transactionStarted = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        $action = $_POST['action'] ?? '';
        if (!is_string($action)) {
            throw new InvalidArgumentException('Invalid user-management action.');
        }

        if ($action === 'create') {
            ErpAuth::requirePermission($db, 'users.create', $branchId);
            ErpAuth::requirePermission($db, 'users.assign_roles', $branchId);
            $fullName = trim(usersPagePostString('full_name'));
            $username = trim(usersPagePostString('username'));
            $phone = trim(usersPagePostString('phone'));
            $roleIds = usersPagePostRoleIds();
            if ($fullName === '' || strlen($fullName) > 120) {
                throw new InvalidArgumentException('Enter a name of 1–120 characters.');
            }
            if (strlen($phone) > 30) {
                throw new InvalidArgumentException('Phone must be no more than 30 characters.');
            }
            if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
                throw new InvalidArgumentException('Username must be 3–60 characters using letters, numbers, dot, underscore or hyphen.');
            }
            if (!$roleIds) {
                throw new InvalidArgumentException('Assign at least one role for this branch.');
            }
            usersPageValidateRoles($db, $roleIds, $isSuperAdmin, $userId, $branchId);

            $db->begin_transaction();
            $transactionStarted = true;
            $check = $db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $check->bind_param('s', $username);
            $check->execute();
            $exists = $check->get_result()->num_rows === 1;
            $check->close();
            if ($exists) {
                throw new InvalidArgumentException('That username is already in use.');
            }

            $temporaryPassword = bin2hex(random_bytes(8));
            $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
            $createdBy = $userId;
            $phoneValue = $phone === '' ? null : $phone;
            $insert = $db->prepare(
                "INSERT INTO users (full_name, username, phone, password_hash, default_branch_id, is_super_admin, status, "
                . 'must_change_password, created_by) VALUES (?, ?, ?, ?, ?, 0, \'active\', 1, ?)'
            );
            $insert->bind_param('ssssii', $fullName, $username, $phoneValue, $passwordHash, $branchId, $createdBy);
            $insert->execute();
            $targetId = (int) $db->insert_id;
            $insert->close();

            $assignment = $db->prepare(
                'INSERT INTO user_branch_roles (user_id, branch_id, role_id, created_by) VALUES (?, ?, ?, ?)'
            );
            foreach ($roleIds as $roleId) {
                $assignment->bind_param('iiii', $targetId, $branchId, $roleId, $createdBy);
                $assignment->execute();
            }
            $assignment->close();
            usersPageAudit(
                $db,
                $userId,
                $branchId,
                'create',
                $targetId,
                null,
                ['full_name' => $fullName, 'username' => $username, 'branch_id' => $branchId, 'role_ids' => $roleIds]
            );
            $db->commit();
            $transactionStarted = false;
            $_SESSION['users_page_flash'] = [
                'message' => 'User created. Share the temporary password securely.',
                'temporary_password' => $temporaryPassword,
            ];
            header('Location: users.php?branch_id=' . $branchId);
            exit;
        }

        if (in_array($action, ['update_profile', 'activate', 'deactivate', 'reset_password', 'save_assignments'], true)) {
            $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetId || $targetId < 1 || $targetId === $userId) {
                throw new InvalidArgumentException('Select a different valid user.');
            }

            if ($action === 'update_profile') {
                ErpAuth::requirePermission($db, 'users.edit', $branchId);
                if (!usersPageCanManageAcrossBranches($db, $userId, (int) $targetId, 'users.edit', $isSuperAdmin)) {
                    throw new InvalidArgumentException('You need user-edit permission for every branch assigned to this account.');
                }
            } elseif ($action === 'deactivate') {
                ErpAuth::requirePermission($db, 'users.delete', $branchId);
                if (!usersPageCanManageAcrossBranches($db, $userId, (int) $targetId, 'users.delete', $isSuperAdmin)) {
                    throw new InvalidArgumentException('You need user-deactivation permission for every branch assigned to this account.');
                }
            } elseif ($action === 'activate') {
                ErpAuth::requirePermission($db, 'users.edit', $branchId);
                if (!usersPageCanManageAcrossBranches($db, $userId, (int) $targetId, 'users.edit', $isSuperAdmin)) {
                    throw new InvalidArgumentException('You need user-edit permission for every branch assigned to this account.');
                }
            } elseif ($action === 'reset_password') {
                ErpAuth::requirePermission($db, 'users.reset_password', $branchId);
                if (!usersPageCanManageAcrossBranches($db, $userId, (int) $targetId, 'users.reset_password', $isSuperAdmin)) {
                    throw new InvalidArgumentException('You need password-reset permission for every branch assigned to this account.');
                }
            } else {
                ErpAuth::requirePermission($db, 'users.assign_roles', $branchId);
            }

            $db->begin_transaction();
            $transactionStarted = true;
            $targetStatement = $db->prepare(
                'SELECT id, full_name, username, status, default_branch_id, must_change_password, is_super_admin '
                . 'FROM users WHERE id = ? FOR UPDATE'
            );
            $targetStatement->bind_param('i', $targetId);
            $targetStatement->execute();
            $target = $targetStatement->get_result()->fetch_assoc();
            $targetStatement->close();
            if ($target === null || (bool) $target['is_super_admin']) {
                throw new InvalidArgumentException('Super-admin accounts cannot be changed here.');
            }

            if ($action === 'save_assignments') {
                if (!usersPageCanSeeTarget($db, $targetId, $accessibleBranchIds)) {
                    throw new InvalidArgumentException('The selected user is outside your accessible branch scope.');
                }
                if ($target['status'] !== 'active') {
                    throw new InvalidArgumentException('Reactivate the user before changing branch roles.');
                }
                $roleIds = usersPagePostRoleIds();
                usersPageValidateRoles($db, $roleIds, $isSuperAdmin, $userId, $branchId);

                $oldRoleIds = [];
                $oldStatement = $db->prepare(
                    'SELECT role_id FROM user_branch_roles WHERE user_id = ? AND branch_id = ? ORDER BY role_id'
                );
                $oldStatement->bind_param('ii', $targetId, $branchId);
                $oldStatement->execute();
                $oldResult = $oldStatement->get_result();
                while ($row = $oldResult->fetch_assoc()) {
                    $oldRoleIds[] = (int) $row['role_id'];
                }
                $oldStatement->close();
                if (!$roleIds) {
                    $otherAssignments = $db->prepare(
                        'SELECT COUNT(*) AS assignment_count FROM user_branch_roles '
                        . 'WHERE user_id = ? AND (branch_id IS NULL OR branch_id <> ?)'
                    );
                    $otherAssignments->bind_param('ii', $targetId, $branchId);
                    $otherAssignments->execute();
                    $otherCount = (int) $otherAssignments->get_result()->fetch_assoc()['assignment_count'];
                    $otherAssignments->close();
                    if ($otherCount === 0) {
                        throw new InvalidArgumentException('An active user must retain at least one branch role.');
                    }
                }

                $delete = $db->prepare(
                    'DELETE FROM user_branch_roles WHERE user_id = ? AND branch_id = ?'
                );
                $delete->bind_param('ii', $targetId, $branchId);
                $delete->execute();
                $delete->close();

                $createdBy = $userId;
                $assignment = $db->prepare(
                    'INSERT INTO user_branch_roles (user_id, branch_id, role_id, created_by, updated_by) '
                    . 'VALUES (?, ?, ?, ?, ?)'
                );
                foreach ($roleIds as $roleId) {
                    $assignment->bind_param('iiiii', $targetId, $branchId, $roleId, $createdBy, $createdBy);
                    $assignment->execute();
                }
                $assignment->close();
                usersPageAudit(
                    $db,
                    $userId,
                    $branchId,
                    'assign_roles',
                    $targetId,
                    ['role_ids' => $oldRoleIds],
                    ['role_ids' => $roleIds]
                );
                $db->commit();
                $transactionStarted = false;
                $_SESSION['users_page_flash'] = ['message' => 'Branch role assignments saved.'];
                header('Location: users.php?branch_id=' . $branchId);
                exit;
            }

            if (!usersPageHasBranchMembership($db, $targetId, $branchId)) {
                throw new InvalidArgumentException('The user has no role assignment in the selected branch.');
            }

            if ($action === 'update_profile') {
                $fullName = trim(usersPagePostString('full_name'));
                $username = trim(usersPagePostString('username'));
                $phone = trim(usersPagePostString('phone'));
                if ($fullName === '' || strlen($fullName) > 120) {
                    throw new InvalidArgumentException('Enter a name of 1–120 characters.');
                }
                if (strlen($phone) > 30) {
                    throw new InvalidArgumentException('Phone must be no more than 30 characters.');
                }
                if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
                    throw new InvalidArgumentException('Username must be 3–60 characters using letters, numbers, dot, underscore or hyphen.');
                }
                $check = $db->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
                $check->bind_param('si', $username, $targetId);
                $check->execute();
                $exists = $check->get_result()->num_rows === 1;
                $check->close();
                if ($exists) {
                    throw new InvalidArgumentException('That username is already in use.');
                }
                $phoneValue = $phone === '' ? null : $phone;
                $update = $db->prepare(
                    'UPDATE users SET full_name = ?, username = ?, phone = ?, updated_by = ? WHERE id = ?'
                );
                $update->bind_param('sssii', $fullName, $username, $phoneValue, $userId, $targetId);
                $update->execute();
                $update->close();
                usersPageAudit(
                    $db,
                    $userId,
                    $branchId,
                    'update',
                    $targetId,
                    [
                        'full_name' => $target['full_name'],
                        'username' => $target['username'],
                        'phone' => $target['phone'],
                    ],
                    ['full_name' => $fullName, 'username' => $username, 'phone' => $phoneValue]
                );
                $db->commit();
                $transactionStarted = false;
                $_SESSION['users_page_flash'] = ['message' => 'User details updated.'];
                header('Location: users.php?branch_id=' . $branchId);
                exit;
            }

            if ($action === 'deactivate') {
                if (!in_array($target['status'], ['active', 'locked'], true)) {
                    throw new InvalidArgumentException('This user is already inactive.');
                }
                $update = $db->prepare(
                    "UPDATE users SET status = 'inactive', failed_login_count = 0, locked_until = NULL, updated_by = ? "
                    . 'WHERE id = ?'
                );
                $update->bind_param('ii', $userId, $targetId);
                $update->execute();
                $update->close();
                usersPageAudit(
                    $db,
                    $userId,
                    $branchId,
                    'deactivate',
                    $targetId,
                    ['status' => $target['status']],
                    ['status' => 'inactive']
                );
                $db->commit();
                $transactionStarted = false;
                $_SESSION['users_page_flash'] = ['message' => 'User deactivated. Existing roles were retained for audit history.'];
                header('Location: users.php?branch_id=' . $branchId);
                exit;
            }

            if ($action === 'activate') {
                if ($target['status'] !== 'inactive') {
                    throw new InvalidArgumentException('This user is already active or locked.');
                }
                $update = $db->prepare(
                    "UPDATE users SET status = 'active', failed_login_count = 0, locked_until = NULL, updated_by = ? "
                    . 'WHERE id = ?'
                );
                $update->bind_param('ii', $userId, $targetId);
                $update->execute();
                $update->close();
                usersPageAudit(
                    $db,
                    $userId,
                    $branchId,
                    'activate',
                    $targetId,
                    ['status' => 'inactive'],
                    ['status' => 'active']
                );
                $db->commit();
                $transactionStarted = false;
                $_SESSION['users_page_flash'] = ['message' => 'User reactivated.'];
                header('Location: users.php?branch_id=' . $branchId);
                exit;
            }

            if ($action === 'reset_password') {
                if (!in_array($target['status'], ['active', 'locked'], true)) {
                    throw new InvalidArgumentException('Only active or locked accounts can have a password reset.');
                }
                $temporaryPassword = bin2hex(random_bytes(8));
                $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
                $update = $db->prepare(
                    "UPDATE users SET password_hash = ?, must_change_password = 1, password_changed_at = NULL, "
                    . "failed_login_count = 0, locked_until = NULL, status = 'active', updated_by = ? "
                    . 'WHERE id = ?'
                );
                $update->bind_param('sii', $passwordHash, $userId, $targetId);
                $update->execute();
                $update->close();
                usersPageAudit(
                    $db,
                    $userId,
                    $branchId,
                    'reset_password',
                    $targetId,
                    [
                        'status' => $target['status'],
                        'must_change_password' => (bool) $target['must_change_password'],
                    ],
                    ['must_change_password' => true, 'status' => 'active']
                );
                $db->commit();
                $transactionStarted = false;
                $_SESSION['users_page_flash'] = [
                    'message' => 'Password reset. The user must change it at next sign-in.',
                    'temporary_password' => $temporaryPassword,
                ];
                header('Location: users.php?branch_id=' . $branchId);
                exit;
            }
        }

        throw new InvalidArgumentException('Unsupported user-management action.');
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        if (!$exception instanceof InvalidArgumentException) {
            error_log('User management failure: ' . $exception->getMessage());
        }
        $errorMessage = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'The request could not be completed. Check for duplicate values and try again.';
    }
}

$branchSql = implode(',', array_map('intval', $accessibleBranchIds));
$listStatement = $db->prepare(
    'SELECT u.id, u.full_name, u.username, u.phone, u.status, u.created_at, u.last_login_at, u.must_change_password, '
    . 'u.default_branch_id, '
    . '(SELECT GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR \', \') FROM user_branch_roles ubr '
    . 'JOIN roles r ON r.id = ubr.role_id WHERE ubr.user_id = u.id AND (ubr.branch_id = ? OR ubr.branch_id IS NULL)) AS branch_roles, '
    . '(SELECT COUNT(*) FROM user_branch_roles ubr WHERE ubr.user_id = u.id '
    . 'AND (ubr.branch_id = ? OR ubr.branch_id IS NULL)) AS has_branch_assignment '
    . 'FROM users u WHERE u.is_super_admin = 0 AND ('
    . "u.default_branch_id IN ({$branchSql}) OR EXISTS (SELECT 1 FROM user_branch_roles visible "
    . "WHERE visible.user_id = u.id AND (visible.branch_id IN ({$branchSql}) OR visible.branch_id IS NULL))) "
    . 'ORDER BY u.full_name, u.username'
);
$listStatement->bind_param('ii', $branchId, $branchId);
$listStatement->execute();
$users = $listStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$listStatement->close();

$accountManagement = [];
foreach ($users as $row) {
    $targetId = (int) $row['id'];
    if ((int) $row['has_branch_assignment'] === 0 || $targetId === $userId) {
        continue;
    }
    $accountManagement[$targetId] = [
        'edit' => $canEdit && usersPageCanManageAcrossBranches($db, $userId, $targetId, 'users.edit', $isSuperAdmin),
        'deactivate' => $canDeactivate && usersPageCanManageAcrossBranches($db, $userId, $targetId, 'users.delete', $isSuperAdmin),
        'reset_password' => $canResetPassword && usersPageCanManageAcrossBranches($db, $userId, $targetId, 'users.reset_password', $isSuperAdmin),
    ];
}

$rolesResult = $db->query('SELECT id, code, name, is_system FROM roles ORDER BY is_system DESC, name, code');
$assignableRoles = $rolesResult->fetch_all(MYSQLI_ASSOC);
$editUser = null;
$editMode = '';
$editRoleIds = [];
$requestedUserId = filter_var($_GET['edit'] ?? $_GET['assign'] ?? null, FILTER_VALIDATE_INT);
if ($requestedUserId && $requestedUserId > 0) {
    $editMode = isset($_GET['assign']) ? 'assign' : 'edit';
    if ($editMode === 'assign' && $canAssignRoles && usersPageCanSeeTarget($db, (int) $requestedUserId, $accessibleBranchIds)) {
        $targetStatement = $db->prepare(
            'SELECT id, full_name, username, phone, status FROM users WHERE id = ? AND is_super_admin = 0 LIMIT 1'
        );
        $targetStatement->bind_param('i', $requestedUserId);
        $targetStatement->execute();
        $editUser = $targetStatement->get_result()->fetch_assoc();
        $targetStatement->close();
        if ($editUser !== null) {
            $assignedStatement = $db->prepare(
                'SELECT role_id FROM user_branch_roles WHERE user_id = ? AND branch_id = ? ORDER BY role_id'
            );
            $assignedStatement->bind_param('ii', $requestedUserId, $branchId);
            $assignedStatement->execute();
            $assignedResult = $assignedStatement->get_result();
            while ($row = $assignedResult->fetch_assoc()) {
                $editRoleIds[] = (int) $row['role_id'];
            }
            $assignedStatement->close();
        }
    } elseif ($editMode === 'edit' && $canEdit && usersPageHasBranchMembership($db, (int) $requestedUserId, $branchId)) {
        $targetStatement = $db->prepare(
            'SELECT id, full_name, username, phone, status FROM users WHERE id = ? AND is_super_admin = 0 LIMIT 1'
        );
        $targetStatement->bind_param('i', $requestedUserId);
        $targetStatement->execute();
        $editUser = $targetStatement->get_result()->fetch_assoc();
        $targetStatement->close();
    }
}

$csrfToken = ErpSecurity::csrfToken();
$createFullName = usersPagePostedValue('full_name');
$createUsername = usersPagePostedValue('username');
$createRoleIds = [];
if (isset($_POST['role_ids']) && is_array($_POST['role_ids'])) {
    foreach ($_POST['role_ids'] as $postedRoleId) {
        if ((is_string($postedRoleId) || is_int($postedRoleId)) && ctype_digit((string) $postedRoleId)) {
            $createRoleIds[] = (int) $postedRoleId;
        }
    }
}
$openCreateModal = $_SERVER['REQUEST_METHOD'] === 'POST'
    && is_string($_POST['action'] ?? null)
    && $_POST['action'] === 'create'
    && $errorMessage !== '';

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black text-[#c00000]">User Management</h1>
            <p class="mt-1 text-xs text-slate-500">Manage user accounts and role access for <?= usersPageEscape($selectedBranch['name']) ?>.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="get" class="flex items-center gap-2">
                <label for="branch_id" class="text-xs font-bold text-slate-600">Branch</label>
                <select id="branch_id" name="branch_id" onchange="this.form.submit()" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold">
                    <?php foreach ($accessibleBranches as $branch): ?>
                    <option value="<?= (int) $branch['id'] ?>" <?= (int) $branch['id'] === $branchId ? 'selected' : '' ?>><?= usersPageEscape($branch['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php if ($canCreate): ?>
            <button type="button" aria-haspopup="dialog" aria-controls="create-user-modal" onclick="openCreateUserModal()" class="inline-flex items-center gap-2 rounded-xl bg-[#c00000] px-4 py-2 text-xs font-bold text-white hover:bg-red-700">
                <i data-lucide="plus" class="h-4 w-4"></i>
                Create user
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== ''): ?>
    <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-800"><?= usersPageEscape($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($temporaryPassword !== ''): ?>
    <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-900">
        <strong>Temporary password (shown once):</strong>
        <code class="ml-2 select-all rounded bg-white px-2 py-1 font-mono font-black"><?= usersPageEscape($temporaryPassword) ?></code>
        <span class="ml-2">Share it privately; it is not stored in the audit log.</span>
    </div>
    <?php endif; ?>
    <?php if ($errorMessage !== '' && !$openCreateModal): ?>
    <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-bold text-red-700"><?= usersPageEscape($errorMessage) ?></div>
    <?php endif; ?>

    <?php if ($canCreate): ?>
    <div id="create-user-modal" class="fixed inset-0 z-50 <?= $openCreateModal ? 'flex' : 'hidden' ?> items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs" onclick="if (event.target === this) closeCreateUserModal()">
        <div role="dialog" aria-modal="true" aria-labelledby="create-user-title" class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-2xl">
            <div class="mb-4 flex items-center justify-between gap-3">
                <div>
                    <h2 id="create-user-title" class="text-sm font-black text-slate-800">Create user</h2>
                    <p class="mt-1 text-[11px] text-slate-500">A temporary password is generated; the new user must change it before using the ERP.</p>
                </div>
                <button type="button" aria-label="Close dialog" onclick="closeCreateUserModal()" class="h-8 w-8 rounded-lg text-xl leading-none text-slate-400 hover:bg-slate-100 hover:text-slate-700">×</button>
            </div>
            <?php if ($openCreateModal): ?>
            <div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-bold text-red-700"><?= usersPageEscape($errorMessage) ?></div>
            <?php endif; ?>
            <form method="post" class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <input type="hidden" name="csrf_token" value="<?= usersPageEscape($csrfToken) ?>">
                <input type="hidden" name="action" value="create">
                <div>
                    <label class="mb-1 block text-xs font-bold text-slate-600" for="new_full_name">Full name</label>
                    <input id="new_full_name" name="full_name" maxlength="120" required value="<?= usersPageEscape($createFullName) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-bold text-slate-600" for="new_username">Username</label>
                    <input id="new_username" name="username" maxlength="60" pattern="[A-Za-z0-9._\-]{3,60}" required value="<?= usersPageEscape($createUsername) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-bold text-slate-600" for="new_phone">Phone</label>
                    <input id="new_phone" name="phone" maxlength="30" value="<?= usersPageEscape(usersPagePostedValue('phone')) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                </div>
                <div class="md:col-span-2">
                    <span class="mb-2 block text-xs font-bold text-slate-600">Roles in <?= usersPageEscape($selectedBranch['name']) ?></span>
                    <div class="flex flex-wrap gap-2">
                        <?php foreach ($assignableRoles as $role): ?>
                        <label class="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-xs">
                            <input type="checkbox" name="role_ids[]" value="<?= (int) $role['id'] ?>" <?= in_array((int) $role['id'], $createRoleIds, true) ? 'checked' : '' ?>>
                            <span><?= usersPageEscape($role['name']) ?></span>
                            <?php if ($role['is_system']): ?><span class="text-[9px] font-black uppercase text-slate-400">System</span><?php endif; ?>
                        </label>
                        <?php endforeach; ?>
                        <?php if (!$assignableRoles): ?>
                        <span class="text-xs text-amber-700">No roles are available to assign.</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="flex justify-end gap-2 pt-2 md:col-span-2">
                    <button type="button" onclick="closeCreateUserModal()" class="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Cancel</button>
                    <button type="submit" class="rounded-xl bg-[#c00000] px-4 py-2.5 text-xs font-black text-white hover:bg-red-700">Create user</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($editUser !== null && $editMode === 'edit' && $canEdit): ?>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="mb-4 flex items-center justify-between">
            <h2 class="text-sm font-black text-slate-800">Edit <?= usersPageEscape($editUser['full_name']) ?></h2>
            <a class="text-xs font-bold text-slate-500 hover:text-red-700" href="users.php?branch_id=<?= $branchId ?>">Close</a>
        </div>
        <form method="post" class="grid grid-cols-1 gap-3 md:grid-cols-2">
            <input type="hidden" name="csrf_token" value="<?= usersPageEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="update_profile">
            <input type="hidden" name="user_id" value="<?= (int) $editUser['id'] ?>">
            <div>
                <label class="mb-1 block text-xs font-bold text-slate-600" for="edit_full_name">Full name</label>
                <input id="edit_full_name" name="full_name" maxlength="120" required value="<?= usersPageEscape(usersPagePostedValue('full_name', (string) $editUser['full_name'])) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
            </div>
            <div>
                <label class="mb-1 block text-xs font-bold text-slate-600" for="edit_username">Username</label>
                <input id="edit_username" name="username" maxlength="60" pattern="[A-Za-z0-9._-]{3,60}" required value="<?= usersPageEscape(usersPagePostedValue('username', (string) $editUser['username'])) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
            </div>
            <div>
                <label class="mb-1 block text-xs font-bold text-slate-600" for="edit_phone">Phone</label>
                <input id="edit_phone" name="phone" maxlength="30" value="<?= usersPageEscape(usersPagePostedValue('phone', (string) ($editUser['phone'] ?? ''))) ?>" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
            </div>
            <div class="md:col-span-2">
                <button type="submit" class="rounded-xl bg-[#c00000] px-4 py-2.5 text-xs font-black text-white hover:bg-red-700">Save details</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($editUser !== null && $editMode === 'assign' && $canAssignRoles): ?>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h2 class="text-sm font-black text-slate-800">Branch roles: <?= usersPageEscape($editUser['full_name']) ?></h2>
                <p class="mt-1 text-[11px] text-slate-500">This replaces only custom role assignments for <?= usersPageEscape($selectedBranch['name']) ?>. System roles and roles at other branches remain unchanged.</p>
            </div>
            <a class="text-xs font-bold text-slate-500 hover:text-red-700" href="users.php?branch_id=<?= $branchId ?>">Close</a>
        </div>
        <form method="post" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= usersPageEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="save_assignments">
            <input type="hidden" name="user_id" value="<?= (int) $editUser['id'] ?>">
            <div class="flex flex-wrap gap-2">
                <?php foreach ($assignableRoles as $role): ?>
                <label class="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-xs">
                    <input type="checkbox" name="role_ids[]" value="<?= (int) $role['id'] ?>" <?= in_array((int) $role['id'], $editRoleIds, true) ? 'checked' : '' ?>>
                    <span><?= usersPageEscape($role['name']) ?></span>
                    <?php if ($role['is_system']): ?><span class="text-[9px] font-black uppercase text-slate-400">System</span><?php endif; ?>
                </label>
                <?php endforeach; ?>
            </div>
            <button type="submit" class="rounded-xl bg-[#c00000] px-4 py-2.5 text-xs font-black text-white hover:bg-red-700">Save branch assignments</button>
        </form>
    </section>
    <?php endif; ?>

    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-5 py-4">
            <h2 class="text-sm font-black text-slate-800">Users available to your branches</h2>
            <p class="mt-1 text-[11px] text-slate-500">Super-admin accounts are intentionally excluded. Branch role assignment changes never alter other branches.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[980px] text-left text-xs">
                <thead class="bg-slate-50 text-[10px] uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-4 py-3">User</th>
                        <th class="px-4 py-3">Selected branch roles</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Last login</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($users as $row): ?>
                    <?php $inSelectedBranch = (int) $row['has_branch_assignment'] > 0; ?>
                    <tr>
                        <td class="px-4 py-3">
                            <div class="font-bold text-slate-800"><?= usersPageEscape($row['full_name']) ?></div>
                            <div class="mt-0.5 text-[11px] text-slate-500">@<?= usersPageEscape($row['username']) ?></div>
                            <?php if (!empty($row['phone'])): ?>
                            <div class="mt-0.5 text-[11px] text-slate-500"><?= usersPageEscape($row['phone']) ?></div>
                            <?php endif; ?>
                            <?php if ((bool) $row['must_change_password']): ?>
                            <span class="mt-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-bold text-amber-800">Password change required</span>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 text-slate-600"><?= usersPageEscape($row['branch_roles'] ?: 'No assignment in this branch') ?></td>
                        <td class="px-4 py-3">
                            <span class="rounded-full px-2 py-1 text-[10px] font-black <?= $row['status'] === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?>">
                                <?= usersPageEscape(ucfirst((string) $row['status'])) ?>
                            </span>
                        </td>
                        <td class="px-4 py-3 text-slate-500"><?= usersPageEscape($row['last_login_at'] ?: 'Never') ?></td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap justify-end gap-2">
                                <?php if ($canAssignRoles && $row['status'] === 'active'): ?>
                                <a href="users.php?branch_id=<?= $branchId ?>&assign=<?= (int) $row['id'] ?>" class="rounded-lg border border-slate-200 px-2.5 py-1.5 font-bold text-slate-700 hover:bg-slate-50">Branch roles</a>
                                <?php endif; ?>
                                <?php if ($inSelectedBranch && !empty($accountManagement[(int) $row['id']]['edit'])): ?>
                                <a href="users.php?branch_id=<?= $branchId ?>&edit=<?= (int) $row['id'] ?>" class="rounded-lg border border-slate-200 px-2.5 py-1.5 font-bold text-slate-700 hover:bg-slate-50">Edit</a>
                                <?php endif; ?>
                                <?php if ($inSelectedBranch && !empty($accountManagement[(int) $row['id']]['reset_password']) && in_array($row['status'], ['active', 'locked'], true)): ?>
                                <form method="post" onsubmit="return confirm('Reset this user password and require a change at next sign-in?')">
                                    <input type="hidden" name="csrf_token" value="<?= usersPageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="reset_password">
                                    <input type="hidden" name="user_id" value="<?= (int) $row['id'] ?>">
                                    <button type="submit" class="rounded-lg border border-amber-200 px-2.5 py-1.5 font-bold text-amber-800 hover:bg-amber-50">Reset password</button>
                                </form>
                                <?php endif; ?>
                                <?php if ($inSelectedBranch && !empty($accountManagement[(int) $row['id']]['deactivate']) && in_array($row['status'], ['active', 'locked'], true)): ?>
                                <form method="post" onsubmit="return confirm('Deactivate this user? Their history and role assignments will remain.')">
                                    <input type="hidden" name="csrf_token" value="<?= usersPageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="deactivate">
                                    <input type="hidden" name="user_id" value="<?= (int) $row['id'] ?>">
                                    <button type="submit" class="rounded-lg border border-red-200 px-2.5 py-1.5 font-bold text-red-700 hover:bg-red-50">Deactivate</button>
                                </form>
                                <?php endif; ?>
                                <?php if ($inSelectedBranch && !empty($accountManagement[(int) $row['id']]['edit']) && $row['status'] === 'inactive'): ?>
                                <form method="post" onsubmit="return confirm('Reactivate this user account?')">
                                    <input type="hidden" name="csrf_token" value="<?= usersPageEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="activate">
                                    <input type="hidden" name="user_id" value="<?= (int) $row['id'] ?>">
                                    <button type="submit" class="rounded-lg border border-emerald-200 px-2.5 py-1.5 font-bold text-emerald-700 hover:bg-emerald-50">Reactivate</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$users): ?>
                    <tr><td colspan="5" class="px-4 py-10 text-center text-xs text-slate-500">No users are assigned to your accessible branches.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
function openCreateUserModal() {
    const modal = document.getElementById('create-user-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    modal.querySelector('[name="full_name"]')?.focus();
}

function closeCreateUserModal() {
    const modal = document.getElementById('create-user-modal');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
    document.querySelector('[aria-controls="create-user-modal"]')?.focus();
}

document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closeCreateUserModal();
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
