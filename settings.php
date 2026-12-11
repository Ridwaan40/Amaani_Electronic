<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';

$currentUser = ErpAuth::requireUser();
$db = erp_db();
$userId = (int) $currentUser['id'];
$isSuperAdmin = !empty($currentUser['is_super_admin']);

function settingsPageEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function settingsPageAudit(
    mysqli $db,
    int $actorId,
    int $branchId,
    string $action,
    ?array $oldValues,
    array $newValues
): void {
    $entityType = 'company_settings';
    $entityId = 1;
    $oldJson = $oldValues === null ? null : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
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

$requestedBranchRaw = $_GET['branch_id'] ?? (string) ($currentUser['branch_id'] ?? '');
$requestedBranchId = is_string($requestedBranchRaw) || is_int($requestedBranchRaw)
    ? filter_var($requestedBranchRaw, FILTER_VALIDATE_INT)
    : false;
$selectedBranch = null;
foreach ($accessibleBranches as $branch) {
    if ((int) $branch['id'] === (int) $requestedBranchId) {
        $selectedBranch = $branch;
        break;
    }
}
if ($selectedBranch === null) {
    http_response_code(403);
    exit('You cannot view company settings for this branch.');
}
$branchId = (int) $selectedBranch['id'];
ErpAuth::requirePermission($db, 'settings.view', $branchId);
$canEdit = ErpAuth::hasPermission($db, $userId, $branchId, 'settings.edit')
    && ErpAuth::hasPermission($db, $userId, $branchId, 'branches.access_all');

$settingsStatement = $db->prepare(
    'SELECT id, company_name, legal_name, tagline, logo_path, primary_phone, secondary_phone, '
    . 'base_currency, timezone, technician_cost_mode, allow_negative_stock, walk_in_customer_id, receipt_footer '
    . 'FROM company_settings WHERE id = 1 LIMIT 1'
);
$settingsStatement->execute();
$settings = $settingsStatement->get_result()->fetch_assoc();
$settingsStatement->close();
if ($settings === null) {
    http_response_code(500);
    exit('Company settings are not initialized. Restore the company_settings record before editing settings.');
}

$walkInCustomers = $db->query(
    "SELECT id, name FROM customers WHERE is_walk_in = 1 AND status = 'active' AND deleted_at IS NULL ORDER BY name"
)->fetch_all(MYSQLI_ASSOC);

$successMessage = (string) ($_SESSION['settings_page_flash'] ?? '');
unset($_SESSION['settings_page_flash']);
$errorMessage = '';
$formValues = $settings;
$transactionStarted = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        if (!$canEdit) {
            http_response_code(403);
            throw new DomainException('Company-wide settings require global branch access and settings-edit permission.');
        }
        $textFields = [
            'company_name' => 150,
            'legal_name' => 150,
            'tagline' => 200,
            'logo_path' => 255,
            'primary_phone' => 30,
            'secondary_phone' => 30,
            'base_currency' => 3,
            'timezone' => 40,
            'technician_cost_mode' => 20,
            'receipt_footer' => 300,
        ];
        $values = [];
        foreach ($textFields as $field => $maxLength) {
            $raw = $_POST[$field] ?? '';
            if (!is_string($raw)) {
                throw new InvalidArgumentException('Invalid settings form value.');
            }
            $value = trim($raw);
            if (strlen($value) > $maxLength) {
                throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $field)) . ' is too long.');
            }
            $values[$field] = $value;
            $formValues[$field] = $value;
        }
        $values['company_name'] = trim($values['company_name']);
        $values['base_currency'] = strtoupper($values['base_currency']);
        if ($values['company_name'] === '') {
            throw new InvalidArgumentException('Company name is required.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $values['base_currency'])) {
            throw new InvalidArgumentException('Currency must be a three-letter code, such as USD.');
        }
        if (!in_array($values['timezone'], DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Choose a valid timezone.');
        }
        if (!in_array($values['technician_cost_mode'], ['accrue', 'off_books'], true)) {
            throw new InvalidArgumentException('Choose a valid technician cost mode.');
        }
        if (
            $values['logo_path'] !== ''
            && preg_match('/^\s*(javascript|data|vbscript):/i', $values['logo_path'])
        ) {
            throw new InvalidArgumentException('Logo URL or path is invalid.');
        }
        $negativeStock = $_POST['allow_negative_stock'] ?? null;
        if (!in_array($negativeStock, ['0', '1'], true)) {
            throw new InvalidArgumentException('Choose whether negative stock is allowed.');
        }
        $values['allow_negative_stock'] = (int) $negativeStock;
        $formValues['allow_negative_stock'] = $values['allow_negative_stock'];
        $walkInIdRaw = $_POST['walk_in_customer_id'] ?? '';
        if (!is_string($walkInIdRaw) && !is_int($walkInIdRaw)) {
            throw new InvalidArgumentException('Choose a valid walk-in customer.');
        }
        $walkInIdRaw = trim((string) $walkInIdRaw);
        $walkInId = null;
        if ($walkInIdRaw !== '') {
            $walkInId = filter_var($walkInIdRaw, FILTER_VALIDATE_INT);
            if (!$walkInId || $walkInId < 1) {
                throw new InvalidArgumentException('Choose a valid walk-in customer.');
            }
            $walkInCheck = $db->prepare(
                "SELECT id FROM customers WHERE id = ? AND is_walk_in = 1 AND status = 'active' AND deleted_at IS NULL LIMIT 1"
            );
            $walkInCheck->bind_param('i', $walkInId);
            $walkInCheck->execute();
            $validWalkIn = $walkInCheck->get_result()->num_rows === 1;
            $walkInCheck->close();
            if (!$validWalkIn) {
                throw new InvalidArgumentException('The selected walk-in customer is not active.');
            }
        }
        $values['walk_in_customer_id'] = $walkInId;
        $formValues['walk_in_customer_id'] = $walkInId;
        $formValues = array_merge($formValues, $values);

        $db->begin_transaction();
        $transactionStarted = true;
        $lock = $db->query('SELECT * FROM company_settings WHERE id = 1 FOR UPDATE');
        $oldSettings = $lock->fetch_assoc();
        if ($oldSettings === null) {
            throw new RuntimeException('Company settings are not initialized.');
        }
        $statement = $db->prepare(
            'UPDATE company_settings SET company_name = ?, legal_name = ?, tagline = ?, logo_path = ?, '
            . 'primary_phone = ?, secondary_phone = ?, base_currency = ?, timezone = ?, technician_cost_mode = ?, '
            . 'allow_negative_stock = ?, walk_in_customer_id = ?, receipt_footer = ?, updated_by = ? WHERE id = 1'
        );
        $updatedBy = $userId;
        $statement->bind_param(
            'sssssssssiisi',
            $values['company_name'],
            $values['legal_name'],
            $values['tagline'],
            $values['logo_path'],
            $values['primary_phone'],
            $values['secondary_phone'],
            $values['base_currency'],
            $values['timezone'],
            $values['technician_cost_mode'],
            $values['allow_negative_stock'],
            $values['walk_in_customer_id'],
            $values['receipt_footer'],
            $updatedBy
        );
        $statement->execute();
        $statement->close();
        settingsPageAudit($db, $userId, $branchId, 'update', $oldSettings, $values);
        $db->commit();
        $transactionStarted = false;
        $_SESSION['settings_page_flash'] = 'Company settings saved.';
        header('Location: settings.php?branch_id=' . $branchId);
        exit;
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        if (!$exception instanceof InvalidArgumentException && !$exception instanceof DomainException) {
            error_log('Company settings failure: ' . $exception->getMessage());
        }
        $errorMessage = $exception instanceof InvalidArgumentException || $exception instanceof DomainException
            ? $exception->getMessage()
            : 'Settings could not be saved. Please try again.';
    }
}

$csrfToken = ErpSecurity::csrfToken();
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>
<main class="flex-1 min-w-0 space-y-5">
    <section class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-5 bg-gradient-to-r from-white via-white to-blue-50 px-5 py-5 sm:px-7">
            <div class="flex items-start gap-4">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-blue-100 text-blue-800"><i data-lucide="settings-2" class="h-6 w-6"></i></span>
                <div>
                    <p class="text-[11px] font-black uppercase tracking-[0.16em] text-blue-700">Company administration</p>
                    <h1 class="mt-1 text-2xl font-black tracking-tight text-slate-900">Company settings</h1>
                    <p class="mt-1 text-sm text-slate-500">Manage company identity, receipts, and shared ERP policies.</p>
                </div>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-3">
                <p class="text-[10px] font-black uppercase tracking-wider text-slate-400">Permission scope</p>
                <p class="mt-1 text-sm font-bold text-slate-800"><?= settingsPageEscape($selectedBranch['name']) ?></p>
            </div>
        </div>
    </section>

    <?php if ($successMessage !== ''): ?>
    <div role="status" class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800"><?= settingsPageEscape($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
    <div role="alert" class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-800"><?= settingsPageEscape($errorMessage) ?></div>
    <?php endif; ?>

    <form method="post" class="space-y-5">
        <input type="hidden" name="csrf_token" value="<?= settingsPageEscape(ErpSecurity::csrfToken()) ?>">
        <section class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            <div class="mb-5">
                <h2 class="text-base font-black text-slate-900">Company identity</h2>
                <p class="mt-1 text-xs text-slate-500">These details identify your organization and can be used on business documents.</p>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                <?php
                $identityFields = [
                    'company_name' => ['Company name', true],
                    'legal_name' => ['Legal name', false],
                    'tagline' => ['Tagline', false],
                    'logo_path' => ['Logo URL or path', false],
                    'primary_phone' => ['Primary phone', false],
                    'secondary_phone' => ['Secondary phone', false],
                ];
                foreach ($identityFields as $field => [$label, $required]):
                ?>
                <div>
                    <label for="<?= settingsPageEscape($field) ?>" class="mb-1.5 block text-xs font-bold text-slate-700"><?= settingsPageEscape($label) ?></label>
                    <input id="<?= settingsPageEscape($field) ?>" name="<?= settingsPageEscape($field) ?>" maxlength="<?= $field === 'company_name' || $field === 'legal_name' ? 150 : ($field === 'tagline' ? 200 : ($field === 'logo_path' ? 255 : 30)) ?>" value="<?= settingsPageEscape($formValues[$field] ?? '') ?>" <?= $required ? 'required' : '' ?> <?= $field === 'primary_phone' || $field === 'secondary_phone' ? 'type="tel"' : 'type="text"' ?> class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            <div class="mb-5">
                <h2 class="text-base font-black text-slate-900">Regional and operating policy</h2>
                <p class="mt-1 text-xs text-slate-500">These settings apply across the organization; review policy changes with your finance and inventory teams.</p>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="base_currency" class="mb-1.5 block text-xs font-bold text-slate-700">Base currency</label>
                    <input id="base_currency" name="base_currency" maxlength="3" pattern="[A-Za-z]{3}" required value="<?= settingsPageEscape($formValues['base_currency'] ?? 'USD') ?>" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm uppercase focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                    <p class="mt-1 text-[11px] text-slate-500">Three-letter currency code, for example USD.</p>
                </div>
                <div>
                    <label for="timezone" class="mb-1.5 block text-xs font-bold text-slate-700">Timezone</label>
                    <select id="timezone" name="timezone" required class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                        <?php foreach (DateTimeZone::listIdentifiers() as $timezone): ?>
                        <option value="<?= settingsPageEscape($timezone) ?>" <?= ($formValues['timezone'] ?? 'Africa/Mogadishu') === $timezone ? 'selected' : '' ?>><?= settingsPageEscape($timezone) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="technician_cost_mode" class="mb-1.5 block text-xs font-bold text-slate-700">Technician cost policy</label>
                    <select id="technician_cost_mode" name="technician_cost_mode" required class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                        <option value="accrue" <?= ($formValues['technician_cost_mode'] ?? '') === 'accrue' ? 'selected' : '' ?>>Accrue as a business cost</option>
                        <option value="off_books" <?= ($formValues['technician_cost_mode'] ?? '') === 'off_books' ? 'selected' : '' ?>>Off books</option>
                    </select>
                </div>
                <div>
                    <label for="walk_in_customer_id" class="mb-1.5 block text-xs font-bold text-slate-700">Walk-in customer</label>
                    <select id="walk_in_customer_id" name="walk_in_customer_id" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                        <option value="">Not configured</option>
                        <?php foreach ($walkInCustomers as $customer): ?>
                        <option value="<?= (int) $customer['id'] ?>" <?= (int) ($formValues['walk_in_customer_id'] ?? 0) === (int) $customer['id'] ? 'selected' : '' ?>><?= settingsPageEscape($customer['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="allow_negative_stock" class="mb-1.5 block text-xs font-bold text-slate-700">Negative inventory</label>
                    <select id="allow_negative_stock" name="allow_negative_stock" required class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                        <option value="0" <?= (int) ($formValues['allow_negative_stock'] ?? 0) === 0 ? 'selected' : '' ?>>Block stock going below zero</option>
                        <option value="1" <?= (int) ($formValues['allow_negative_stock'] ?? 0) === 1 ? 'selected' : '' ?>>Allow negative stock</option>
                    </select>
                </div>
                <div class="md:col-span-2">
                    <label for="receipt_footer" class="mb-1.5 block text-xs font-bold text-slate-700">Receipt footer</label>
                    <textarea id="receipt_footer" name="receipt_footer" maxlength="300" rows="3" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100"><?= settingsPageEscape($formValues['receipt_footer'] ?? '') ?></textarea>
                </div>
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-xs text-slate-500">Settings are organization-wide, not branch-specific.</p>
            <?php if ($canEdit): ?>
            <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-blue-700 px-5 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-blue-800 focus:outline-none focus:ring-2 focus:ring-blue-300 focus:ring-offset-2">
                <i data-lucide="save" class="h-4 w-4"></i> Save settings
            </button>
            <?php else: ?>
            <span class="rounded-xl bg-slate-100 px-4 py-2.5 text-xs font-bold text-slate-500">View only</span>
            <?php endif; ?>
        </div>
    </form>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
