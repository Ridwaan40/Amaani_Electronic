<?php
declare(strict_types=1);

final class ErpAuth
{
    private const MAX_FAILED_LOGINS = 5;
    private const LOCK_MINUTES = 15;

    public static function authenticate(mysqli $db, string $username, string $password): ?array
    {
        $db->begin_transaction();

        try {
            $statement = $db->prepare(
                'SELECT id, full_name, username, password_hash, default_branch_id, is_super_admin, status, '
                . 'failed_login_count, locked_until, must_change_password '
                . 'FROM users WHERE username = ? LIMIT 1 FOR UPDATE'
            );
            $statement->bind_param('s', $username);
            $statement->execute();
            $user = $statement->get_result()->fetch_assoc();
            $statement->close();

            if ($user === null) {
                $db->commit();
                return null;
            }

            $isTemporarilyLocked = $user['locked_until'] !== null
                && strtotime($user['locked_until']) > time();
            $lockExpired = $user['status'] === 'locked'
                && $user['locked_until'] !== null
                && strtotime($user['locked_until']) <= time();
            $activeStatus = $user['status'] === 'active' || $lockExpired;
            $passwordValid = password_verify($password, $user['password_hash']);

            if (!$activeStatus || $isTemporarilyLocked || !$passwordValid) {
                if ($user['status'] === 'active' || $lockExpired) {
                    $failedCount = min(self::MAX_FAILED_LOGINS, (int) $user['failed_login_count'] + 1);
                    $lockUntil = $failedCount >= self::MAX_FAILED_LOGINS
                        ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60)
                        : null;
                    $newStatus = $lockUntil === null ? 'active' : 'locked';
                    $update = $db->prepare(
                        'UPDATE users SET failed_login_count = ?, status = ?, locked_until = ? WHERE id = ?'
                    );
                    $update->bind_param('issi', $failedCount, $newStatus, $lockUntil, $user['id']);
                    $update->execute();
                    $update->close();
                }

                $db->commit();
                return null;
            }

            $branch = self::resolveBranch($db, $user);
            if ($branch === null) {
                $db->commit();
                return null;
            }

            $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
            $update = $db->prepare(
                "UPDATE users SET failed_login_count = 0, locked_until = NULL, status = 'active', "
                . 'last_login_at = NOW(), last_login_ip = ? WHERE id = ?'
            );
            $update->bind_param('si', $ipAddress, $user['id']);
            $update->execute();
            $update->close();
            $db->commit();

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => (int) $user['id'],
                'username' => $user['username'],
                'name' => $user['full_name'],
                'role' => $branch['role_name'] ?? 'User',
                'branch' => $branch['name'],
                'branch_id' => (int) $branch['id'],
                'is_super_admin' => (bool) $user['is_super_admin'],
                'must_change_password' => (bool) $user['must_change_password'],
            ];

            return $_SESSION['user'];
        } catch (Throwable $exception) {
            $db->rollback();
            throw $exception;
        }
    }

    public static function requireUser(): array
    {
        if (empty($_SESSION['user']['id'])) {
            header('Location: login.php');
            exit;
        }

        $userId = (int) $_SESSION['user']['id'];
        $statement = erp_db()->prepare('SELECT status, must_change_password FROM users WHERE id = ? LIMIT 1');
        $statement->bind_param('i', $userId);
        $statement->execute();
        $account = $statement->get_result()->fetch_assoc();
        $statement->close();

        if ($account === null || $account['status'] !== 'active') {
            self::logout();
            header('Location: login.php');
            exit;
        }

        $_SESSION['user']['must_change_password'] = (bool) $account['must_change_password'];
        if (
            $_SESSION['user']['must_change_password']
            && basename((string) ($_SERVER['PHP_SELF'] ?? '')) !== 'change_password.php'
        ) {
            header('Location: change_password.php');
            exit;
        }

        return $_SESSION['user'];
    }

    public static function canAccessBranch(mysqli $db, int $userId, int $branchId): bool
    {
        $statement = $db->prepare(
            'SELECT is_super_admin, must_change_password FROM users WHERE id = ? AND status = \'active\''
        );
        $statement->bind_param('i', $userId);
        $statement->execute();
        $user = $statement->get_result()->fetch_assoc();
        $statement->close();

        if ($user === null || (bool) $user['must_change_password']) {
            return false;
        }
        if ((bool) $user['is_super_admin']) {
            return true;
        }

        $statement = $db->prepare(
            "SELECT 1 FROM user_branch_roles ubr "
            . "JOIN branches b ON b.id = ? AND b.status = 'active' "
            . 'WHERE ubr.user_id = ? AND (ubr.branch_id = ? OR ubr.branch_id IS NULL) LIMIT 1'
        );
        $statement->bind_param('iii', $branchId, $userId, $branchId);
        $statement->execute();
        $allowed = $statement->get_result()->num_rows === 1;
        $statement->close();

        return $allowed;
    }

    public static function hasPermission(mysqli $db, int $userId, int $branchId, string $permissionCode): bool
    {
        $statement = $db->prepare(
            'SELECT is_super_admin, must_change_password FROM users WHERE id = ? AND status = \'active\''
        );
        $statement->bind_param('i', $userId);
        $statement->execute();
        $user = $statement->get_result()->fetch_assoc();
        $statement->close();

        if ($user === null || (bool) $user['must_change_password']) {
            return false;
        }
        if ((bool) $user['is_super_admin']) {
            return true;
        }

        $statement = $db->prepare(
            "SELECT 1 FROM user_branch_roles ubr "
            . 'JOIN role_permissions rp ON rp.role_id = ubr.role_id '
            . 'JOIN permissions p ON p.id = rp.permission_id '
            . "JOIN branches b ON b.id = ? AND b.status = 'active' "
            . 'WHERE ubr.user_id = ? AND (ubr.branch_id = ? OR ubr.branch_id IS NULL) '
            . 'AND p.code = ? LIMIT 1'
        );
        $statement->bind_param('iiis', $branchId, $userId, $branchId, $permissionCode);
        $statement->execute();
        $allowed = $statement->get_result()->num_rows === 1;
        $statement->close();

        return $allowed;
    }

    public static function requirePermission(mysqli $db, string $permissionCode, ?int $branchId = null): void
    {
        $user = self::requireUser();
        $branchId = $branchId ?? (int) ($user['branch_id'] ?? 0);

        if (
            $branchId <= 0
            || !self::canAccessBranch($db, (int) $user['id'], $branchId)
            || !self::hasPermission($db, (int) $user['id'], $branchId, $permissionCode)
        ) {
            http_response_code(403);
            exit('Forbidden');
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $parameters = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $parameters['path'],
                'domain' => $parameters['domain'],
                'secure' => $parameters['secure'],
                'httponly' => $parameters['httponly'],
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
    }

    private static function resolveBranch(mysqli $db, array $user): ?array
    {
        $userId = (int) $user['id'];
        $defaultBranchId = $user['default_branch_id'] === null ? 0 : (int) $user['default_branch_id'];

        if ((bool) $user['is_super_admin']) {
            $statement = $db->prepare(
                "SELECT id, name, 'Super Admin' AS role_name FROM branches "
                . "WHERE status = 'active' AND (? = 0 OR id = ?) "
                . 'ORDER BY (id = ?) DESC, id LIMIT 1'
            );
            $statement->bind_param('iii', $defaultBranchId, $defaultBranchId, $defaultBranchId);
        } else {
            $statement = $db->prepare(
                "SELECT b.id, b.name, r.name AS role_name FROM user_branch_roles ubr "
                . 'JOIN roles r ON r.id = ubr.role_id '
                . "JOIN branches b ON b.status = 'active' "
                . 'AND (ubr.branch_id = b.id OR ubr.branch_id IS NULL) '
                . 'WHERE ubr.user_id = ? AND (? = 0 OR b.id = ?) '
                . 'ORDER BY (b.id = ?) DESC, b.id, r.id LIMIT 1'
            );
            $statement->bind_param('iiii', $userId, $defaultBranchId, $defaultBranchId, $defaultBranchId);
        }

        $statement->execute();
        $branch = $statement->get_result()->fetch_assoc();
        $statement->close();

        if ($branch !== null) {
            return $branch;
        }

        if ((bool) $user['is_super_admin']) {
            $statement = $db->prepare(
                "SELECT id, name, 'Super Admin' AS role_name FROM branches "
                . "WHERE status = 'active' ORDER BY is_head_office DESC, id LIMIT 1"
            );
            $statement->execute();
            $branch = $statement->get_result()->fetch_assoc();
            $statement->close();
            if ($branch !== null) {
                return $branch;
            }
            return null;
        }

        $statement = $db->prepare(
            "SELECT b.id, b.name, r.name AS role_name FROM user_branch_roles ubr "
            . 'JOIN roles r ON r.id = ubr.role_id '
            . "JOIN branches b ON b.status = 'active' "
            . 'AND (ubr.branch_id = b.id OR ubr.branch_id IS NULL) '
            . 'WHERE ubr.user_id = ? ORDER BY b.id, r.id LIMIT 1'
        );
        $statement->bind_param('i', $userId);
        $statement->execute();
        $branch = $statement->get_result()->fetch_assoc();
        $statement->close();

        return $branch ?: null;
    }
}