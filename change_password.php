<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

$currentUser = ErpAuth::requireUser();
$db = erp_db();
$userId = (int) $currentUser['id'];
$successMessage = (string) ($_SESSION['password_change_success'] ?? '');
unset($_SESSION['password_change_success']);
$errorMessage = '';
$transactionStarted = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        foreach (['current_password', 'new_password', 'confirm_password'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                throw new InvalidArgumentException('Invalid password form value.');
            }
        }
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        if ($currentPassword === '') {
            throw new InvalidArgumentException('Enter your current password.');
        }
        if (mb_strlen($newPassword, 'UTF-8') < 6) {
            throw new InvalidArgumentException('Your new password must be at least 6 characters long.');
        }
        if ($newPassword !== $confirmPassword) {
            throw new InvalidArgumentException('The new passwords do not match.');
        }

        $db->begin_transaction();
        $transactionStarted = true;
        $accountStatement = $db->prepare(
            "SELECT password_hash, must_change_password FROM users WHERE id = ? AND status = 'active' FOR UPDATE"
        );
        $accountStatement->bind_param('i', $userId);
        $accountStatement->execute();
        $account = $accountStatement->get_result()->fetch_assoc();
        $accountStatement->close();
        if ($account === null || !password_verify($currentPassword, (string) $account['password_hash'])) {
            throw new InvalidArgumentException('Your current password is incorrect.');
        }
        if (password_verify($newPassword, (string) $account['password_hash'])) {
            throw new InvalidArgumentException('Choose a new password that differs from your current password.');
        }

        if (!defined('PASSWORD_ARGON2ID')) {
            throw new RuntimeException('This server does not support Argon2id password hashing.');
        }
        $passwordHash = password_hash($newPassword, PASSWORD_ARGON2ID);
        $update = $db->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW(), updated_by = ? '
            . 'WHERE id = ?'
        );
        $update->bind_param('sii', $passwordHash, $userId, $userId);
        $update->execute();
        $update->close();

        $branchId = (int) ($currentUser['branch_id'] ?? 0);
        $action = 'change_password';
        $entityType = 'users';
        $oldValues = json_encode(
            ['must_change_password' => (bool) $account['must_change_password']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $newValues = json_encode(['must_change_password' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $audit = $db->prepare(
            'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $audit->bind_param('iississss', $userId, $branchId, $action, $entityType, $userId, $oldValues, $newValues, $ipAddress, $userAgent);
        $audit->execute();
        $audit->close();
        $db->commit();
        $transactionStarted = false;

        $_SESSION['user']['must_change_password'] = false;
        $_SESSION['password_change_success'] = 'Your password has been updated.';
        header('Location: index.php');
        exit;
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        if (!$exception instanceof InvalidArgumentException) {
            error_log('Password change failure: ' . $exception->getMessage());
        }
        $errorMessage = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'Your password could not be changed. Please try again.';
    }
}

$csrfToken = ErpSecurity::csrfToken();
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0">
    <section class="mx-auto max-w-2xl rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <div class="mb-6 flex items-start gap-3">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                <i data-lucide="key-round" class="h-5 w-5"></i>
            </div>
            <div>
                <h1 class="text-xl font-black text-[#c00000]">Change password</h1>
                <p class="mt-1 text-xs leading-relaxed text-slate-500">
                    <?= !empty($currentUser['must_change_password'])
                        ? 'Change your temporary password to continue using the ERP.'
                        : 'Use a new password of at least 6 characters. There is no maximum length. Your current password is required.' ?>
                </p>
            </div>
        </div>

        <?php if ($successMessage !== ''): ?>
        <div
            class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-800">
            <?= htmlspecialchars($successMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-bold text-red-700">
            <?= htmlspecialchars($errorMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
        <?php endif; ?>

        <form method="post" class="space-y-4">
            <input type="hidden" name="csrf_token"
                value="<?= htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <div>
                <label for="current_password" class="mb-1 block text-xs font-bold text-slate-600">Current
                    password</label>
                <input id="current_password" type="password" name="current_password" autocomplete="current-password"
                    required
                    class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
            </div>
            <div>
                <label for="new_password" class="mb-1 block text-xs font-bold text-slate-600">New password</label>
                <input id="new_password" type="password" name="new_password" minlength="6" autocomplete="new-password"
                    required
                    class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                <p class="mt-1 text-[10px] text-slate-500">At least 6 characters. No maximum length.</p>
            </div>
            <div>
                <label for="confirm_password" class="mb-1 block text-xs font-bold text-slate-600">Confirm new
                    password</label>
                <input id="confirm_password" type="password" name="confirm_password" minlength="6"
                    autocomplete="new-password" required
                    class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
            </div>
            <button type="submit"
                class="inline-flex items-center gap-2 rounded-xl bg-[#c00000] px-5 py-3 text-xs font-black text-white hover:bg-red-700">
                <i data-lucide="lock-keyhole" class="h-4 w-4"></i>
                Update password
            </button>
        </form>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>