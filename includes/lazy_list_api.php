<?php
declare(strict_types=1);

require_once __DIR__ . '/../backend/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

ErpSecurity::startSession();
if (empty($_SESSION['user']['id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Sign in to load this list.']);
    exit;
}

$lazyListUser = ErpAuth::requireUser();
require_once __DIR__ . '/../config/db.php';
$lazyListPdo = getDB();

function lazyListRespond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function lazyListOffset(): int
{
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
    if ($offset === false || $offset < 0 || $offset > 1000000) {
        lazyListRespond(['success' => false, 'error' => 'Invalid list offset.'], 400);
    }

    return $offset;
}

function lazyListString(string $key, int $maxLength = 200): string
{
    $value = $_GET[$key] ?? '';
    if (!is_string($value)) {
        lazyListRespond(['success' => false, 'error' => 'Invalid list filter.'], 400);
    }

    $value = trim($value);
    if (strlen($value) > $maxLength) {
        lazyListRespond(['success' => false, 'error' => 'List filter is too long.'], 400);
    }

    return $value;
}

function lazyListDate(string $key): string
{
    $value = lazyListString($key, 10);
    if ($value !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        lazyListRespond(['success' => false, 'error' => 'Invalid date filter.'], 400);
    }

    return $value;
}

function lazyListRequireBranch(
    mysqli $db,
    array $user,
    string $permissionCode,
    bool $allowAll = true
): array {
    $requested = lazyListString('branch', 100);
    if ($requested === '') {
        $requested = (string) ($user['branch'] ?? '');
    }

    if ($allowAll && $requested === 'All Branches' && !empty($user['is_super_admin'])) {
        return ['id' => 0, 'name' => 'All Branches'];
    }

    $statement = $db->prepare("SELECT id, name FROM branches WHERE name = ? AND status = 'active' LIMIT 1");
    $statement->bind_param('s', $requested);
    $statement->execute();
    $branch = $statement->get_result()->fetch_assoc();
    $statement->close();

    if (
        $branch === null
        || !ErpAuth::canAccessBranch($db, (int) $user['id'], (int) $branch['id'])
        || !ErpAuth::hasPermission($db, (int) $user['id'], (int) $branch['id'], $permissionCode)
    ) {
        lazyListRespond(['success' => false, 'error' => 'You cannot view records for this branch.'], 403);
    }

    return ['id' => (int) $branch['id'], 'name' => (string) $branch['name']];
}
