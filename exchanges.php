<?php
require_once __DIR__ . '/backend/bootstrap.php';
require_once __DIR__ . '/backend/ExchangeService.php';

$db = erp_db();
$user = ErpAuth::requireUser();
$requestedBranch = trim((string) ($_GET['branch'] ?? $user['branch']));
$allBranches = !empty($user['is_super_admin']) && $requestedBranch === 'All Branches';

if ($allBranches) {
    $branchId = (int) $user['branch_id'];
    $currentBranch = 'All Branches';
} else {
    $branchStatement = $db->prepare(
        "SELECT id, name FROM branches WHERE name = ? AND status = 'active' LIMIT 1"
    );
    $branchStatement->bind_param('s', $requestedBranch);
    $branchStatement->execute();
    $selectedBranch = $branchStatement->get_result()->fetch_assoc();
    $branchStatement->close();

    if (
        $selectedBranch === null
        || !ErpAuth::canAccessBranch($db, (int) $user['id'], (int) $selectedBranch['id'])
    ) {
        http_response_code(403);
        exit('Forbidden');
    }

    $branchId = (int) $selectedBranch['id'];
    $currentBranch = (string) $selectedBranch['name'];
}

ErpAuth::requirePermission($db, 'exchanges.view', $branchId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        if (isset($_POST['record_exchange'])) {
            $requestToken = $_POST['request_token'] ?? null;
            if (
                !is_string($requestToken)
                || empty($_SESSION['exchange_form_token'])
                || !hash_equals((string) $_SESSION['exchange_form_token'], $requestToken)
            ) {
                throw new InvalidArgumentException('This exchange form was already submitted or has expired. Reload it and try again.');
            }
            unset($_SESSION['exchange_form_token']);
            if ($allBranches) {
                throw new InvalidArgumentException('Select a specific branch before registering an exchange.');
            }
            ErpAuth::requirePermission($db, 'exchanges.create', $branchId);
            $created = ExchangeService::create($db, (int) $user['id'], $branchId, $_POST);
            $_SESSION['exchange_flash'] = [
                'success' => 'Exchange ' . $created['exchange_no'] . ' was recorded. Settlement: '
                    . str_replace('_', ' ', $created['settlement']) . '.',
            ];
        } elseif (isset($_POST['cancel_exchange_id'])) {
            $exchangeId = filter_var($_POST['cancel_exchange_id'], FILTER_VALIDATE_INT);
            if ($exchangeId === false || $exchangeId <= 0) {
                throw new InvalidArgumentException('Choose a valid exchange to cancel.');
            }
            $exchangeBranchStatement = $db->prepare('SELECT branch_id FROM exchanges WHERE id = ?');
            $exchangeBranchStatement->bind_param('i', $exchangeId);
            $exchangeBranchStatement->execute();
            $exchangeBranch = $exchangeBranchStatement->get_result()->fetch_assoc();
            $exchangeBranchStatement->close();
            if ($exchangeBranch === null) {
                throw new InvalidArgumentException('The selected exchange no longer exists.');
            }
            $exchangeBranchId = (int) $exchangeBranch['branch_id'];
            ErpAuth::requirePermission($db, 'exchanges.cancel', $exchangeBranchId);
            $cancelled = ExchangeService::cancel(
                $db,
                (int) $user['id'],
                $exchangeBranchId,
                $_POST
            );
            $_SESSION['exchange_flash'] = [
                'success' => 'Exchange ' . $cancelled['exchange_no'] . ' was cancelled and reversed.',
            ];
        } else {
            throw new InvalidArgumentException('The submitted exchange action is not supported.');
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('Exchange database request failed: ' . $exception);
        $_SESSION['exchange_flash'] = [
            'error' => 'The exchange could not be processed because of a database error. No changes were committed.',
        ];
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $_SESSION['exchange_flash'] = ['error' => $exception->getMessage()];
    } catch (Throwable $exception) {
        error_log('Exchange request failed: ' . $exception);
        $_SESSION['exchange_flash'] = [
            'error' => 'The exchange could not be processed. No changes were committed.',
        ];
    }

    header('Location: exchanges.php?branch=' . rawurlencode($requestedBranch));
    exit;
}

$flash = $_SESSION['exchange_flash'] ?? [];
unset($_SESSION['exchange_flash']);
$successMsg = $flash['success'] ?? null;
$errorMsg = $flash['error'] ?? null;

$customerResult = $db->query(
    "SELECT id, name, phone FROM customers WHERE status = 'active' AND deleted_at IS NULL ORDER BY name, id"
);
$customers = $customerResult->fetch_all(MYSQLI_ASSOC);

$categoryResult = $db->query(
    "SELECT id, name FROM categories WHERE status = 'active' ORDER BY sort_order, name"
);
$categories = $categoryResult->fetch_all(MYSQLI_ASSOC);

$productStatement = $db->prepare(
    "SELECT p.id, p.name, p.item_condition, p.is_serialized, "
    . 'COALESCE(bp.retail_price_override, p.retail_price) AS selling_price, '
    . 'SUM(sb.qty_on_hand) AS qty_on_hand '
    . 'FROM products p JOIN stock_balances sb ON sb.product_id = p.id AND sb.branch_id = ? '
    . 'AND sb.warehouse_id = (SELECT w.id FROM warehouses w WHERE w.branch_id = ? '
    . "AND w.status = 'active' ORDER BY w.is_default DESC, w.id LIMIT 1) "
    . 'LEFT JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = ? '
    . "WHERE p.status = 'active' AND p.product_kind = 'stock' "
    . 'AND (bp.is_active IS NULL OR bp.is_active = 1) '
    . "AND (p.is_serialized = 0 OR EXISTS (SELECT 1 FROM inventory_units iu "
    . "WHERE iu.product_id = p.id AND iu.branch_id = sb.branch_id AND iu.warehouse_id = sb.warehouse_id "
    . "AND iu.status = 'in_stock')) "
    . 'GROUP BY p.id, p.name, p.item_condition, p.is_serialized, bp.retail_price_override, p.retail_price '
    . 'HAVING SUM(sb.qty_on_hand) >= 1 AND COALESCE(bp.retail_price_override, p.retail_price) > 0 '
    . 'ORDER BY p.name, p.id'
);
$productStatement->bind_param('iii', $branchId, $branchId, $branchId);
$productStatement->execute();
$products = $productStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$productStatement->close();

$accountStatement = $db->prepare(
    "SELECT fa.id, fa.name, pm.name AS payment_method, pm.requires_reference "
    . 'FROM financial_accounts fa JOIN payment_methods pm ON pm.id = fa.payment_method_id '
    . "WHERE fa.status = 'active' AND pm.status = 'active' "
    . 'AND (fa.branch_id = ? OR fa.branch_id IS NULL) ORDER BY fa.is_main DESC, fa.name'
);
$accountStatement->bind_param('i', $branchId);
$accountStatement->execute();
$accounts = $accountStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$accountStatement->close();

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$exchangeSql = "SELECT e.id, e.exchange_no AS exchange_number, e.exchange_date, c.name AS customer_name, "
    . "b.name AS branch_name, "
    . "CONCAT(old_product.name, CASE WHEN di.condition_notes IS NULL OR di.condition_notes = '' "
    . "THEN '' ELSE CONCAT(' (', di.condition_notes, ')') END) AS returned_item, "
    . "COALESCE((SELECT COALESCE(si.description, new_product.name) FROM sale_items si "
    . "LEFT JOIN products new_product ON new_product.id = si.product_id "
    . "WHERE si.sale_id = e.sale_id ORDER BY si.line_no LIMIT 1), '') AS new_item, "
    . "e.difference_amount AS price_diff, e.notes, e.status, e.branch_id, "
    . "(SELECT cp.financial_account_id FROM customer_payments cp "
    . "WHERE cp.exchange_id = e.id AND cp.direction = 'out' AND cp.purpose = 'refund' "
    . 'ORDER BY cp.id LIMIT 1) AS refund_account_id '
    . "FROM exchanges e JOIN branches b ON b.id = e.branch_id "
    . "JOIN customers c ON c.id = e.customer_id "
    . "JOIN device_intakes di ON di.id = e.intake_id "
    . "JOIN products old_product ON old_product.id = di.product_id "
    . "WHERE e.status IN ('completed', 'cancelled') "
    . ($allBranches ? '' : 'AND e.branch_id = ? ')
    . 'ORDER BY e.id DESC LIMIT 80';

$exchangeCountSql = "SELECT COUNT(*) FROM exchanges e WHERE e.status IN ('completed', 'cancelled') "
    . ($allBranches ? '' : 'AND e.branch_id = ?');
$exchangeCountStatement = $db->prepare($exchangeCountSql);
if (!$allBranches) {
    $exchangeCountStatement->bind_param('i', $branchId);
}
$exchangeCountStatement->execute();
$exchangeTotal = (int) $exchangeCountStatement->get_result()->fetch_row()[0];
$exchangeCountStatement->close();
$exchangeStatement = $db->prepare($exchangeSql);
if (!$allBranches) {
    $exchangeStatement->bind_param('i', $branchId);
}
$exchangeStatement->execute();
$exchanges = $exchangeStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$exchangeStatement->close();
$exchangeHasMore = $exchangeTotal > count($exchanges);
$csrfToken = ErpSecurity::csrfToken();
if (empty($_SESSION['exchange_form_token'])) {
    $_SESSION['exchange_form_token'] = bin2hex(random_bytes(32));
}
$exchangeFormToken = (string) $_SESSION['exchange_form_token'];
$canCreateExchange = !$allBranches
    && ErpAuth::hasPermission($db, (int) $user['id'], $branchId, 'exchanges.create');
?>

<main class="flex-1 min-w-0 space-y-4">
    <div
        class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center font-bold">
                <i data-lucide="repeat" class="w-5 h-5"></i>
            </div>
            <div>
                <h2 class="text-base font-black text-slate-900">Product Exchanges &amp; Warranty Returns</h2>
                <p class="text-xs text-slate-500">Record customer electronics device swaps, warranty claims &amp; price
                    upgrades.</p>
            </div>
        </div>
        <?php if ($canCreateExchange): ?>
        <button type="button" onclick="document.getElementById('new-exc-modal').classList.remove('hidden')"
            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#c00000] hover:bg-red-700 text-white text-xs font-bold shadow-xs cursor-pointer">
            <i data-lucide="plus" class="w-4 h-4"></i>
            <span>Register Exchange</span>
        </button>
        <?php endif; ?>
    </div>

    <?php if (!empty($successMsg)): ?>
    <div
        class="bg-emerald-50 border border-emerald-200 rounded-xl p-3 text-xs font-bold text-emerald-800 flex items-center gap-2">
        <i data-lucide="check-circle" class="w-4 h-4 text-emerald-600"></i>
        <span><?= htmlspecialchars($successMsg) ?></span>
    </div>
    <?php endif; ?>

    <?php if (!empty($errorMsg)): ?>
    <div class="bg-red-50 border border-red-200 rounded-xl p-3 text-xs font-bold text-red-800 flex items-center gap-2">
        <i data-lucide="alert-circle" class="w-4 h-4 text-red-600"></i>
        <span><?= htmlspecialchars($errorMsg) ?></span>
    </div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-4 flex items-center justify-between gap-3 border-b border-slate-100 text-xs">
            <span id="exchange-table-info" class="text-slate-500 font-medium" aria-live="polite"></span>
            <button id="exchange-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-amber-600 text-white text-xs font-bold hover:bg-amber-700 disabled:opacity-50">
                Load more
            </button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead
                    class="bg-slate-50 text-slate-500 uppercase font-black text-[10px] tracking-wider border-b border-slate-100">
                    <tr>
                        <th class="py-3 px-4">Exchange #</th>
                        <th class="py-3 px-4">Date</th>
                        <th class="py-3 px-4">Customer</th>
                        <th class="py-3 px-4">Returned Item</th>
                        <th class="py-3 px-4">Replacement / New Device</th>
                        <th class="py-3 px-4 text-right">Price Difference</th>
                        <th class="py-3 px-4">Technician Notes</th>
                        <th class="py-3 px-4">Status / Actions</th>
                    </tr>
                </thead>
                <tbody id="exchange-list-body" class="divide-y divide-slate-100">
                    <?php if (empty($exchanges)): ?>
                    <tr>
                        <td colspan="8" class="py-10 text-center text-slate-400 font-bold">No product exchanges
                            recorded.</td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($exchanges as $exc): ?>
                    <tr class="hover:bg-slate-50/80 transition-colors">
                        <td class="py-3 px-4 font-mono font-bold text-[#0B2A5B]">
                            <?= htmlspecialchars($exc['exchange_number']) ?>
                            <?php if ($allBranches): ?>
                            <span
                                class="block text-[10px] font-normal text-slate-400"><?= htmlspecialchars($exc['branch_name']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-4 font-mono text-slate-600"><?= htmlspecialchars($exc['exchange_date']) ?>
                        </td>
                        <td class="py-3 px-4 font-bold text-slate-900"><?= htmlspecialchars($exc['customer_name']) ?>
                        </td>
                        <td class="py-3 px-4 text-red-600 font-medium"><?= htmlspecialchars($exc['returned_item']) ?>
                        </td>
                        <td class="py-3 px-4 text-emerald-700 font-bold"><?= htmlspecialchars($exc['new_item']) ?></td>
                        <td class="py-3 px-4 text-right font-black text-slate-900">
                            <?= $exc['price_diff'] > 0
                                ? '+$' . number_format($exc['price_diff'], 2)
                                : ($exc['price_diff'] < 0 ? '-$' . number_format(abs($exc['price_diff']), 2) : '$0.00') ?>
                        </td>
                        <td class="py-3 px-4 text-slate-500"><?= htmlspecialchars((string) $exc['notes']) ?></td>
                        <td class="py-3 px-4">
                            <?php if ($exc['status'] === 'cancelled'): ?>
                            <span
                                class="inline-flex px-2 py-1 rounded-lg bg-slate-100 text-slate-600 font-bold">Cancelled</span>
                            <?php else: ?>
                            <span
                                class="inline-flex px-2 py-1 rounded-lg bg-emerald-50 text-emerald-700 font-bold">Completed</span>
                            <?php if (ErpAuth::hasPermission($db, (int) $user['id'], (int) $exc['branch_id'], 'exchanges.cancel')): ?>
                            <details class="mt-2">
                                <summary class="cursor-pointer text-red-600 font-bold">Cancel exchange</summary>
                                <form method="POST" data-exchange-mutation class="mt-2 space-y-2 min-w-56">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="cancel_exchange_id" value="<?= (int) $exc['id'] ?>">
                                    <label class="block text-[10px] text-slate-600">
                                        <input type="checkbox" name="replacement_returned" value="1" required
                                            class="mr-1">
                                        Both items are physically available for return.
                                    </label>
                                    <?php if ((float) $exc['price_diff'] < 0): ?>
                                    <input type="hidden" name="refund_account_id"
                                        value="<?= (int) $exc['refund_account_id'] ?>">
                                    <label class="block text-[10px] text-slate-600">
                                        <input type="checkbox" name="refund_received" value="1" required class="mr-1">
                                        Customer repaid the original refund.
                                    </label>
                                    <input type="text" name="refund_reference_no" maxlength="60"
                                        placeholder="Reimbursement reference"
                                        class="w-full px-2 py-1.5 rounded-lg border border-slate-200">
                                    <?php endif; ?>
                                    <input type="text" name="cancel_reason" maxlength="255" required
                                        placeholder="Cancellation reason"
                                        class="w-full px-2 py-1.5 rounded-lg border border-slate-200">
                                    <button type="submit"
                                        class="px-2.5 py-1.5 rounded-lg bg-red-600 text-white font-bold">Confirm
                                        cancellation</button>
                                </form>
                            </details>
                            <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<!-- Modal -->
<?php if ($canCreateExchange): ?>
<div id="new-exc-modal"
    class="fixed inset-0 z-50 hidden flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
    <div class="bg-white rounded-2xl max-w-3xl w-full border border-slate-200 shadow-2xl overflow-hidden p-5 space-y-4">
        <div class="flex items-center justify-between border-b pb-3">
            <h3 class="text-sm font-black text-slate-900">Register Device Exchange</h3>
            <button onclick="document.getElementById('new-exc-modal').classList.add('hidden')"
                class="text-slate-400 hover:text-slate-700 cursor-pointer">×</button>
        </div>
        <form method="POST" data-exchange-mutation class="space-y-3 text-xs">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="request_token" value="<?= htmlspecialchars($exchangeFormToken) ?>">
            <input type="hidden" name="record_exchange" value="1">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Customer Name</label>
                    <select name="customer_id" required class="w-full px-3 py-2 rounded-xl border border-slate-200">
                        <option value="">Select customer</option>
                        <?php foreach ($customers as $customer): ?>
                        <option value="<?= (int) $customer['id'] ?>">
                            <?= htmlspecialchars($customer['name'] . ($customer['phone'] ? ' · ' . $customer['phone'] : '')) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Trade-in Category</label>
                    <select name="trade_in_category_id" required
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                        <option value="">Select category</option>
                        <?php foreach ($categories as $category): ?>
                        <option value="<?= (int) $category['id'] ?>"><?= htmlspecialchars($category['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Returned / Defective Device</label>
                    <input type="text" name="trade_in_description" required maxlength="200"
                        placeholder="Device model and identifying details"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Condition / Appraisal Notes</label>
                    <input type="text" name="condition" required maxlength="300"
                        placeholder="Condition, defects, and appraisal basis"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Serial Number / IMEI (if applicable)</label>
                    <input type="text" name="serial_no" maxlength="40" placeholder="Optional unique serial or IMEI"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Trade-in Appraisal Value ($ USD)</label>
                    <input type="number" min="0.01" step="0.01" name="trade_in_value" required
                        class="w-full px-3 py-2 rounded-xl border border-slate-200 font-bold">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Replacement Item (available in this
                        branch)</label>
                    <select name="replacement_product_id" id="exchange-replacement" required
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                        <option value="">Select stocked product</option>
                        <?php foreach ($products as $product): ?>
                        <option value="<?= (int) $product['id'] ?>"
                            data-price="<?= htmlspecialchars((string) $product['selling_price']) ?>">
                            <?= htmlspecialchars($product['name'] . ' · ' . ucfirst($product['item_condition']) . ' · $' . number_format((float) $product['selling_price'], 2) . ' · stock ' . $product['qty_on_hand']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="mt-1 text-[10px] text-slate-500">Current branch selling price: $<span
                            id="exchange-price">0.00</span></p>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Calculated Difference</label>
                    <p id="exchange-difference" class="font-black text-slate-900 py-2">$0.00 · Equal-value exchange</p>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Settlement Account (required if values
                        differ)</label>
                    <select name="financial_account_id" id="exchange-account"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                        <option value="">Select account</option>
                        <?php foreach ($accounts as $account): ?>
                        <option value="<?= (int) $account['id'] ?>"
                            data-reference="<?= (int) $account['requires_reference'] ?>">
                            <?= htmlspecialchars($account['name'] . ' · ' . $account['payment_method']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Payment Reference (when required)</label>
                    <input type="text" name="reference_no" maxlength="60" placeholder="Transaction or receipt reference"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                </div>
                <div class="md:col-span-2">
                    <label class="block font-bold text-slate-700 mb-1">Notes</label>
                    <input type="text" name="notes" maxlength="500" placeholder="Additional exchange notes"
                        class="w-full px-3 py-2 rounded-xl border border-slate-200">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="document.getElementById('new-exc-modal').classList.add('hidden')"
                    class="px-3 py-1.5 rounded-xl bg-slate-100 text-slate-700 font-bold cursor-pointer">Cancel</button>
                <button type="submit"
                    class="px-4 py-1.5 rounded-xl bg-[#c00000] text-white font-bold cursor-pointer">Confirm
                    Exchange</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(() => {
    const form = document.querySelector('#new-exc-modal form');
    if (!form) return;
    const product = form.querySelector('#exchange-replacement');
    const appraisal = form.querySelector('[name="trade_in_value"]');
    const price = form.querySelector('#exchange-price');
    const difference = form.querySelector('#exchange-difference');
    const account = form.querySelector('#exchange-account');
    const reference = form.querySelector('[name="reference_no"]');

    const updateExchangeAmounts = () => {
        const selectedOption = product.selectedOptions[0];
        const accountOption = account.selectedOptions[0];
        const selectedPrice = Number(selectedOption ? selectedOption.dataset.price : 0);
        const appraisedValue = Number(appraisal.value || 0);
        const delta = selectedPrice - appraisedValue;
        price.textContent = selectedPrice.toFixed(2);
        if (!product.value) {
            difference.textContent = 'Select a replacement item to calculate settlement.';
            account.required = false;
            reference.required = false;
            return;
        }
        difference.textContent = delta > 0 ?
            `+$${delta.toFixed(2)} · Customer pays` :
            delta < 0 ?
            `-$${Math.abs(delta).toFixed(2)} · Store refunds` :
            '$0.00 · Equal-value exchange';
        account.required = selectedPrice > 0 && delta !== 0;
        reference.required = account.required && accountOption && accountOption.dataset.reference === '1';
    };

    product.addEventListener('change', updateExchangeAmounts);
    appraisal.addEventListener('input', updateExchangeAmounts);
    account.addEventListener('change', updateExchangeAmounts);
})();
</script>

<script src="includes/lazy_list.js?v=2"></script>
<script>
(() => {
    const csrfToken = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const showAllBranches = <?= $allBranches ? 'true' : 'false' ?>;
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);

    const renderRow = (exchange) => {
        const difference = Number(exchange.price_diff || 0);
        const amount = difference > 0
            ? `+$${difference.toFixed(2)}`
            : (difference < 0 ? `-$${Math.abs(difference).toFixed(2)}` : '$0.00');
        let status = '<span class="inline-flex px-2 py-1 rounded-lg bg-emerald-50 text-emerald-700 font-bold">Completed</span>';
        if (exchange.status === 'cancelled') {
            status = '<span class="inline-flex px-2 py-1 rounded-lg bg-slate-100 text-slate-600 font-bold">Cancelled</span>';
        } else if (exchange.can_cancel) {
            const refundFields = difference < 0
                ? `<input type="hidden" name="refund_account_id" value="${Number(exchange.refund_account_id || 0)}">
                    <label class="block text-[10px] text-slate-600">
                        <input type="checkbox" name="refund_received" value="1" required class="mr-1">
                        Customer repaid the original refund.
                    </label>
                    <input type="text" name="refund_reference_no" maxlength="60" placeholder="Reimbursement reference"
                        class="w-full px-2 py-1.5 rounded-lg border border-slate-200">`
                : '';
            status += `<details class="mt-2">
                <summary class="cursor-pointer text-red-600 font-bold">Cancel exchange</summary>
                <form method="POST" data-exchange-mutation class="mt-2 space-y-2 min-w-56">
                    <input type="hidden" name="csrf_token" value="${escapeHtml(csrfToken)}">
                    <input type="hidden" name="cancel_exchange_id" value="${Number(exchange.id)}">
                    <label class="block text-[10px] text-slate-600">
                        <input type="checkbox" name="replacement_returned" value="1" required class="mr-1">
                        Both items are physically available for return.
                    </label>
                    ${refundFields}
                    <input type="text" name="cancel_reason" maxlength="255" required placeholder="Cancellation reason"
                        class="w-full px-2 py-1.5 rounded-lg border border-slate-200">
                    <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-red-600 text-white font-bold">
                        Confirm cancellation
                    </button>
                </form>
            </details>`;
        }

        const row = document.createElement('tr');
        row.className = 'hover:bg-slate-50/80 transition-colors';
        row.innerHTML = `
            <td class="py-3 px-4 font-mono font-bold text-[#0B2A5B]">
                ${escapeHtml(exchange.exchange_number)}
                ${showAllBranches ? `<span class="block text-[10px] font-normal text-slate-400">${escapeHtml(exchange.branch_name)}</span>` : ''}
            </td>
            <td class="py-3 px-4 font-mono text-slate-600">${escapeHtml(exchange.exchange_date)}</td>
            <td class="py-3 px-4 font-bold text-slate-900">${escapeHtml(exchange.customer_name)}</td>
            <td class="py-3 px-4 text-red-600 font-medium">${escapeHtml(exchange.returned_item)}</td>
            <td class="py-3 px-4 text-emerald-700 font-bold">${escapeHtml(exchange.new_item)}</td>
            <td class="py-3 px-4 text-right font-black text-slate-900">${amount}</td>
            <td class="py-3 px-4 text-slate-500">${escapeHtml(exchange.notes)}</td>
            <td class="py-3 px-4">${status}</td>`;
        return row;
    };

    window.initLazyList({
        endpoint: 'api/list_exchanges.php',
        cacheNamespace: 'exchanges',
        userId: <?= (int) $user['id'] ?>,
        tbodyId: 'exchange-list-body',
        infoId: 'exchange-table-info',
        buttonId: 'exchange-load-more',
        initialCount: <?= count($exchanges) ?>,
        total: <?= $exchangeTotal ?>,
        hasMore: <?= $exchangeHasMore ? 'true' : 'false' ?>,
        params: {
            branch: <?= json_encode($currentBranch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        },
        renderRow,
        onError: (error) => alert(`Could not load more exchanges: ${error.message}`),
    });

    document.addEventListener('submit', (event) => {
        if (event.target.matches('[data-exchange-mutation]')) {
            window.clearLazyListCache('exchanges');
            window.clearLazyListCache('inventory');
            window.clearLazyListCache('low_inventory');
        }
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>