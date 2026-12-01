<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/erp_mysqli.php';

$username = trim((string) ($argv[1] ?? ''));
$fullName = trim((string) ($argv[2] ?? ''));
$password = (string) (getenv('ERP_ADMIN_PASSWORD') ?: '');

if ($username === '' || $fullName === '' || strlen($password) < 12) {
    fwrite(STDERR, "Usage: set ERP_ADMIN_PASSWORD to a 12+ character password, then run:\n");
    fwrite(STDERR, "php setup/create_admin.php <username> <full-name>\n");
    exit(2);
}

$db = erp_db();
$db->begin_transaction();

try {
    $roleStatement = $db->prepare("SELECT id FROM roles WHERE code = 'SUPER_ADMIN' LIMIT 1 FOR UPDATE");
    $roleStatement->execute();
    $role = $roleStatement->get_result()->fetch_assoc();
    $roleStatement->close();
    if ($role === null) {
        throw new RuntimeException('SUPER_ADMIN role is missing; import erp.sql first.');
    }

    $check = $db->query("SELECT id FROM users WHERE is_super_admin = 1 LIMIT 1");
    if ($check->num_rows > 0) {
        throw new RuntimeException('A super administrator already exists.');
    }

    $branchResult = $db->query("SELECT id FROM branches WHERE status = 'active' ORDER BY is_head_office DESC, id LIMIT 1");
    $branch = $branchResult->fetch_assoc();
    if ($branch === null) {
        throw new RuntimeException('At least one active branch is required.');
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $statement = $db->prepare(
        "INSERT INTO users (full_name, username, password_hash, default_branch_id, is_super_admin, status, "
        . 'password_changed_at) VALUES (?, ?, ?, ?, 1, \'active\', NOW())'
    );
    $branchId = (int) $branch['id'];
    $statement->bind_param('sssi', $fullName, $username, $passwordHash, $branchId);
    $statement->execute();
    $userId = (int) $db->insert_id;
    $statement->close();

    $statement = $db->prepare(
        'INSERT INTO user_branch_roles (user_id, branch_id, role_id, created_by) VALUES (?, NULL, ?, ?)'
    );
    $roleId = (int) $role['id'];
    $statement->bind_param('iii', $userId, $roleId, $userId);
    $statement->execute();
    $statement->close();
    $db->commit();

    fwrite(STDOUT, "Initial super administrator created.\n");
} catch (Throwable $exception) {
    $db->rollback();
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
