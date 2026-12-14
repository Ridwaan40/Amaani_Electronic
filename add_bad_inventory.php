<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/bootstrap.php';
require_once __DIR__ . '/backend/InventoryWriteOffService.php';
ErpSecurity::startSession();
$currentUser = ErpAuth::requireUser();
$db = erp_db();
$isSuperAdmin = !empty($currentUser['is_super_admin']);
$selectedBranchId = (int) $currentUser['branch_id'];
$selectedBranchName = (string) $currentUser['branch'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isSuperAdmin) {
        $selectedBranchId = isset($_POST['branch_id']) && is_scalar($_POST['branch_id'])
            ? (int) $_POST['branch_id']
            : 0;
    }
} else {
    $requestedBranch = isset($_GET['branch']) && is_string($_GET['branch'])
        ? trim($_GET['branch'])
        : $selectedBranchName;
    if ($isSuperAdmin && $requestedBranch === 'All Branches') {
        $selectedBranchId = 0;
        $selectedBranchName = 'All Branches';
    } elseif ($requestedBranch !== '') {
        $branchStatement = $db->prepare(
            "SELECT id, name FROM branches WHERE name = ? AND status = 'active' LIMIT 1"
        );
        $branchStatement->bind_param('s', $requestedBranch);
        $branchStatement->execute();
        $requestedBranchRow = $branchStatement->get_result()->fetch_assoc();
        $branchStatement->close();
        if (
            $requestedBranchRow !== null
            && ErpAuth::canAccessBranch($db, (int) $currentUser['id'], (int) $requestedBranchRow['id'])
        ) {
            $selectedBranchId = (int) $requestedBranchRow['id'];
            $selectedBranchName = (string) $requestedBranchRow['name'];
        }
    }
}

$branches = [];
if ($isSuperAdmin) {
    $branches = $db->query("SELECT id, name FROM branches WHERE status = 'active' ORDER BY name")
        ->fetch_all(MYSQLI_ASSOC);
}

if ($selectedBranchId > 0) {
    if (!ErpAuth::canAccessBranch($db, (int) $currentUser['id'], $selectedBranchId)) {
        http_response_code(403);
        exit('Forbidden');
    }
    $branchNameStatement = $db->prepare(
        "SELECT name FROM branches WHERE id = ? AND status = 'active' LIMIT 1"
    );
    $branchNameStatement->bind_param('i', $selectedBranchId);
    $branchNameStatement->execute();
    $branchRow = $branchNameStatement->get_result()->fetch_assoc();
    $branchNameStatement->close();
    if ($branchRow === null) {
        http_response_code(404);
        exit('Branch not found.');
    }
    $selectedBranchName = (string) $branchRow['name'];
    ErpAuth::requirePermission($db, 'inventory.adjust', $selectedBranchId);
}

$errorMessage = '';
$savedAdjustment = null;
$formValues = [];
foreach (['product_id', 'quantity', 'adjustment_type', 'reason', 'notes'] as $formField) {
    $formValue = $_POST[$formField] ?? '';
    $formValues[$formField] = is_scalar($formValue) ? (string) $formValue : '';
}
if (isset($_GET['saved']) && is_string($_GET['saved']) && $_GET['saved'] !== '') {
    $savedAdjustment = substr(trim($_GET['saved']), 0, 30);
}

$warehouses = [];
$warehouseId = 0;
$products = [];
if ($selectedBranchId > 0) {
    $warehouseStatement = $db->prepare(
        "SELECT id, code, name, is_default FROM warehouses "
        . "WHERE branch_id = ? AND status = 'active' ORDER BY is_default DESC, name"
    );
    $warehouseStatement->bind_param('i', $selectedBranchId);
    $warehouseStatement->execute();
    $warehouses = $warehouseStatement->get_result()->fetch_all(MYSQLI_ASSOC);
    $warehouseStatement->close();

    $requestedWarehouse = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? ($_POST['warehouse_id'] ?? 0)
        : ($_GET['warehouse_id'] ?? 0);
    $requestedWarehouseId = is_scalar($requestedWarehouse) ? (int) $requestedWarehouse : 0;
    foreach ($warehouses as $warehouse) {
        if ((int) $warehouse['id'] === $requestedWarehouseId) {
            $warehouseId = $requestedWarehouseId;
            break;
        }
    }
    if ($warehouseId === 0 && $warehouses !== []) {
        $warehouseId = (int) $warehouses[0]['id'];
    }

    if ($warehouseId > 0) {
        $productStatement = $db->prepare(
            "SELECT p.id, p.sku, p.name, u.code AS unit_code, sb.qty_on_hand "
            . 'FROM stock_balances sb '
            . 'JOIN products p ON p.id = sb.product_id '
            . 'JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = sb.branch_id '
            . "LEFT JOIN units u ON u.id = p.unit_id "
            . "WHERE sb.branch_id = ? AND sb.warehouse_id = ? AND sb.qty_on_hand > 0 "
            . "AND bp.is_active = 1 AND p.status = 'active' AND p.product_kind = 'stock' "
            . 'AND p.is_serialized = 0 ORDER BY p.name, p.sku'
        );
        $productStatement->bind_param('ii', $selectedBranchId, $warehouseId);
        $productStatement->execute();
        $products = $productStatement->get_result()->fetch_all(MYSQLI_ASSOC);
        $productStatement->close();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        ErpSecurity::assertSameOrigin();
        if ($selectedBranchId <= 0) {
            throw new InvalidArgumentException('Select a branch before recording a write-off.');
        }
        $result = InventoryWriteOffService::create(
            $db,
            (int) $currentUser['id'],
            $selectedBranchId,
            $_POST
        );
        header(
            'Location: add_bad_inventory.php?branch=' . urlencode($selectedBranchName)
            . '&saved=' . urlencode((string) $result['adjustment_no'])
        );
        exit;
    } catch (mysqli_sql_exception $exception) {
        error_log('Inventory write-off database error: ' . $exception->getMessage());
        $errorMessage = 'The write-off could not be completed. No stock was changed; please retry or contact an administrator.';
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $errorMessage = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Inventory write-off failed: ' . $exception->getMessage());
        $errorMessage = 'The write-off could not be completed. No stock was changed; please retry or contact an administrator.';
    }
}

$requestUuid = $_SERVER['REQUEST_METHOD'] === 'POST'
    && is_string($_POST['request_uuid'] ?? null)
    && preg_match('/^[0-9a-f-]{36}$/i', $_POST['request_uuid'])
        ? $_POST['request_uuid']
        : InventoryWriteOffService::newRequestUuid();
$currentBranch = $selectedBranchName;
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-5">
    <div
        class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div>
            <h1 class="text-lg font-black text-slate-900 tracking-tight">Add Bad Inventory</h1>
            <p class="text-xs text-slate-500 font-medium">
                Write off damaged, expired, lost, or unusable
                stock<?= $selectedBranchId > 0 ? ' for ' . htmlspecialchars($selectedBranchName) : '' ?>.
            </p>
        </div>
        <a href="bad_inventory_list.php?branch=<?= urlencode($currentBranch) ?>"
            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs">
            <i data-lucide="arrow-left" class="w-4 h-4"></i>
            <span>Bad Inventory Report</span>
        </a>
    </div>

    <?php if ($savedAdjustment !== null): ?>
    <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-800">
        Inventory write-off <?= htmlspecialchars($savedAdjustment) ?> was posted successfully.
    </div>
    <?php endif; ?>

    <?php if ($errorMessage !== ''): ?>
    <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-800">
        <?= htmlspecialchars($errorMessage) ?>
    </div>
    <?php endif; ?>

    <?php if ($isSuperAdmin): ?>
    <form method="GET"
        class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs flex flex-col sm:flex-row sm:items-end gap-3">
        <div class="flex-1">
            <label for="writeoff-branch" class="block mb-1.5 text-xs font-bold text-slate-700">Branch</label>
            <select id="writeoff-branch" name="branch" required
                class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600">
                <option value="All Branches" <?= $selectedBranchId === 0 ? 'selected' : '' ?>>Select a branch</option>
                <?php foreach ($branches as $branch): ?>
                <option value="<?= htmlspecialchars((string) $branch['name']) ?>"
                    <?= $selectedBranchId === (int) $branch['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars((string) $branch['name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit"
            class="inline-flex items-center justify-center px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-900 text-white font-bold text-xs">Select
            Branch</button>
    </form>
    <?php endif; ?>

    <?php if ($selectedBranchId <= 0): ?>
    <div class="bg-white rounded-2xl border border-slate-200/80 p-8 text-center text-sm text-slate-500 shadow-xs">
        Select a branch to load its warehouses and available stock.
    </div>
    <?php elseif ($warehouses === []): ?>
    <div class="bg-white rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm font-semibold text-amber-800">
        This branch has no active warehouse. Create or activate a warehouse before writing off stock.
    </div>
    <?php else: ?>
    <form method="GET"
        class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs flex flex-col sm:flex-row sm:items-end gap-3">
        <input type="hidden" name="branch" value="<?= htmlspecialchars($selectedBranchName) ?>">
        <div class="flex-1">
            <label for="writeoff-warehouse" class="block mb-1.5 text-xs font-bold text-slate-700">Warehouse</label>
            <select id="writeoff-warehouse" name="warehouse_id" required
                class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600">
                <?php foreach ($warehouses as $warehouse): ?>
                <option value="<?= (int) $warehouse['id'] ?>"
                    <?= $warehouseId === (int) $warehouse['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars((string) $warehouse['name']) ?><?= !empty($warehouse['is_default']) ? ' (Default)' : '' ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit"
            class="inline-flex items-center justify-center px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-900 text-white font-bold text-xs">Load
            Stock</button>
    </form>

    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 sm:p-6 shadow-xs">
        <h2 class="text-sm font-black text-slate-900">Record stock write-off</h2>
        <p class="mt-1 text-xs text-slate-500">
            On-hand stock is reduced immediately. The inventory value is posted to Other Expenses and the appropriate
            inventory asset account.
        </p>

        <?php if ($products === []): ?>
        <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">
            No un-serialized stock is currently available in this warehouse.
        </div>
        <?php else: ?>
        <form method="POST" id="writeoff-form" class="mt-5 grid grid-cols-1 md:grid-cols-2 gap-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ErpSecurity::csrfToken()) ?>">
            <input type="hidden" name="request_uuid" value="<?= htmlspecialchars($requestUuid) ?>">
            <input type="hidden" name="branch_id" value="<?= $selectedBranchId ?>">
            <input type="hidden" name="warehouse_id" value="<?= $warehouseId ?>">

            <div class="md:col-span-2">
                <label for="writeoff-product" class="block mb-1.5 text-xs font-bold text-slate-700">Product and
                    available quantity</label>
                <select id="writeoff-product" name="product_id" required
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600">
                    <option value="">Select product</option>
                    <?php foreach ($products as $product): ?>
                    <option value="<?= (int) $product['id'] ?>"
                        <?= (int) $formValues['product_id'] === (int) $product['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars((string) $product['sku'] . ' - ' . (string) $product['name']) ?>
                        (<?= number_format((float) $product['qty_on_hand'], 3) ?>
                        <?= htmlspecialchars((string) ($product['unit_code'] ?? '')) ?> available)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="writeoff-quantity" class="block mb-1.5 text-xs font-bold text-slate-700">Quantity to write
                    off</label>
                <input id="writeoff-quantity" type="number" name="quantity" min="0.001" step="0.001"
                    value="<?= htmlspecialchars($formValues['quantity']) ?>" required
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600">
            </div>

            <div>
                <label for="writeoff-type" class="block mb-1.5 text-xs font-bold text-slate-700">Reason category</label>
                <select id="writeoff-type" name="adjustment_type" required
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600">
                    <option value="damaged" <?= $formValues['adjustment_type'] === 'damaged' ? 'selected' : '' ?>>
                        Damaged</option>
                    <option value="expired" <?= $formValues['adjustment_type'] === 'expired' ? 'selected' : '' ?>>
                        Expired</option>
                    <option value="lost" <?= $formValues['adjustment_type'] === 'lost' ? 'selected' : '' ?>>Lost
                    </option>
                    <option value="other" <?= $formValues['adjustment_type'] === 'other' ? 'selected' : '' ?>>Other
                    </option>
                </select>
            </div>

            <div class="md:col-span-2">
                <label for="writeoff-reason" class="block mb-1.5 text-xs font-bold text-slate-700">Explanation</label>
                <input id="writeoff-reason" type="text" name="reason" maxlength="220"
                    value="<?= htmlspecialchars($formValues['reason']) ?>" required
                    placeholder="Describe why this stock cannot be sold or used"
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600">
            </div>

            <div class="md:col-span-2">
                <label for="writeoff-notes" class="block mb-1.5 text-xs font-bold text-slate-700">Notes
                    (optional)</label>
                <textarea id="writeoff-notes" name="notes" rows="3" maxlength="500"
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm outline-none focus:border-red-600"><?= htmlspecialchars($formValues['notes']) ?></textarea>
            </div>

            <div class="md:col-span-2 flex flex-wrap items-center gap-2">
                <button type="submit"
                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-xs">
                    <i data-lucide="minus-circle" class="w-4 h-4"></i>
                    <span>Post Write-Off</span>
                </button>
                <a href="bad_inventory_list.php?branch=<?= urlencode($selectedBranchName) ?>"
                    class="px-3 py-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs">Cancel</a>
            </div>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
document.getElementById('writeoff-form')?.addEventListener('submit', () => {
    window.clearLazyListCache('inventory');
    window.clearLazyListCache('low_inventory');
    window.clearLazyListCache('bad_inventory');
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>