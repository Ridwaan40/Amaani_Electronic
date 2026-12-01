<?php
require_once __DIR__ . '/backend/bootstrap.php';
require_once __DIR__ . '/backend/QuotationService.php';
ErpSecurity::startSession();
$currentUser = ErpAuth::requireUser();
require_once __DIR__ . '/config/db.php';
$pdo = getDB();
$currentBranch = isset($_GET['branch']) ? $_GET['branch'] : 'Boorama Branch';

$successMsg = '';
$errorMsg = '';
$userId = (int) $currentUser['id'];
$sessionBranchId = (int) $currentUser['branch_id'];
$selectedBranchId = $sessionBranchId;
$showAllBranches = !empty($currentUser['is_super_admin']) && $currentBranch === 'All Branches';

if (!$showAllBranches && $currentBranch !== '') {
    $branchLookup = $pdo->prepare("SELECT id FROM branches WHERE name = ? AND status = 'active' LIMIT 1");
    $branchLookup->execute([$currentBranch]);
    $candidateBranchId = (int) $branchLookup->fetchColumn();
    if (
        $candidateBranchId > 0
        && ErpAuth::canAccessBranch(erp_db(), $userId, $candidateBranchId)
        && ErpAuth::hasPermission(erp_db(), $userId, $candidateBranchId, 'quotations.view')
    ) {
        $selectedBranchId = $candidateBranchId;
    }
}

if (!ErpAuth::hasPermission(erp_db(), $userId, $selectedBranchId, 'quotations.view')) {
    http_response_code(403);
    exit('Forbidden');
}

$selectableBranches = [];
$branchCapabilities = [];
$canCreateAny = false;
$branchRows = $pdo->query("SELECT id, name, code FROM branches WHERE status = 'active' ORDER BY name")
    ->fetchAll(PDO::FETCH_ASSOC);
foreach ($branchRows as $branchRow) {
    $branchId = (int) $branchRow['id'];
    $canAccess = ErpAuth::canAccessBranch(erp_db(), $userId, $branchId);
    $canView = $canAccess && ErpAuth::hasPermission(erp_db(), $userId, $branchId, 'quotations.view');
    $canCreate = $canView && ErpAuth::hasPermission(erp_db(), $userId, $branchId, 'quotations.create');
    $canEdit = $canView && ErpAuth::hasPermission(erp_db(), $userId, $branchId, 'quotations.edit');
    if ($canCreate || $canEdit) {
        $selectableBranches[] = $branchRow;
        $branchCapabilities[$branchId] = ['create' => $canCreate, 'edit' => $canEdit];
    }
    if ($canCreate) {
        $canCreateAny = true;
    }
}

$productsByBranch = [];
$catalogQuery = $pdo->prepare(
    "SELECT p.id, p.name, p.sku, p.is_serialized, u.code AS unit_code, "
    . "COALESCE(bp.retail_price_override, p.retail_price) AS unit_price, "
    . 'COALESCE(sb.qty_on_hand, 0) AS available_qty '
    . 'FROM products p '
    . 'JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = ? AND bp.is_active = 1 '
    . 'JOIN units u ON u.id = p.unit_id '
    . 'LEFT JOIN stock_balances sb ON sb.product_id = p.id AND sb.branch_id = bp.branch_id AND sb.warehouse_id = ? '
    . "WHERE p.status = 'active' AND p.product_kind = 'stock' ORDER BY p.name, p.id"
);
foreach ($selectableBranches as $branchRow) {
    $branchId = (int) $branchRow['id'];
    $warehouseQuery = $pdo->prepare(
        "SELECT id FROM warehouses WHERE branch_id = ? AND status = 'active' "
        . 'ORDER BY is_default DESC, id LIMIT 1'
    );
    $warehouseQuery->execute([$branchId]);
    $warehouseId = (int) $warehouseQuery->fetchColumn();
    $catalogQuery->execute([$branchId, $warehouseId]);
    $productsByBranch[$branchId] = $catalogQuery->fetchAll(PDO::FETCH_ASSOC);
}

$editFormData = null;
if (isset($_GET['edit_quote_id'])) {
    $editQuoteId = filter_var($_GET['edit_quote_id'], FILTER_VALIDATE_INT);
    if ($editQuoteId) {
        $editQuery = $pdo->prepare(
            'SELECT q.id, q.branch_id, q.quotation_no, q.status, q.terms, '
            . 'COALESCE(NULLIF(q.contact_name, \'\'), c.name) AS customer_name '
            . 'FROM quotations q JOIN customers c ON c.id = q.customer_id WHERE q.id = ?'
        );
        $editQuery->execute([$editQuoteId]);
        $editQuote = $editQuery->fetch(PDO::FETCH_ASSOC);
        $editBranchId = $editQuote === false ? 0 : (int) $editQuote['branch_id'];

        if (
            $editQuote === false
            || $editQuote['status'] !== 'draft'
            || !isset($branchCapabilities[$editBranchId])
            || !$branchCapabilities[$editBranchId]['edit']
            || !$showAllBranches && $editBranchId !== $selectedBranchId
        ) {
            http_response_code(403);
            $errorMsg = 'Only accessible draft quotations can be edited.';
        } else {
            $editItemsQuery = $pdo->prepare(
                'SELECT product_id, qty FROM quotation_items WHERE quotation_id = ? ORDER BY line_no'
            );
            $editItemsQuery->execute([$editQuoteId]);
            $editFormData = [
                'id' => (int) $editQuote['id'],
                'branch_id' => $editBranchId,
                'quotation_no' => (string) $editQuote['quotation_no'],
                'customer_name' => (string) $editQuote['customer_name'],
                'terms' => (string) ($editQuote['terms'] ?? ''),
                'items' => $editItemsQuery->fetchAll(PDO::FETCH_ASSOC),
            ];
            $selectedBranchId = $editBranchId;
        }
    } else {
        http_response_code(400);
        $errorMsg = 'Choose a valid quotation to edit.';
    }
}

if (isset($_POST['convert_quote_id'])) {
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
    } catch (Throwable $exception) {
        http_response_code(400);
        $errorMsg = 'Your form session expired or could not be verified. Reload the page and try again.';
    }

    if ($errorMsg === '') {
        $quoteId = filter_var($_POST['convert_quote_id'], FILTER_VALIDATE_INT);
        $quoteBranchId = 0;

        if (!$quoteId) {
            http_response_code(400);
            $errorMsg = 'Choose a valid quotation.';
        } else {
            $quoteBranchQuery = $pdo->prepare('SELECT branch_id FROM quotations WHERE id = ?');
            $quoteBranchQuery->execute([$quoteId]);
            $quoteBranchId = (int) $quoteBranchQuery->fetchColumn();
        }

        if ($errorMsg === '') {
            if (
                $quoteBranchId <= 0
                || !ErpAuth::canAccessBranch(erp_db(), $userId, $quoteBranchId)
                || !ErpAuth::hasPermission(erp_db(), $userId, $quoteBranchId, 'quotations.convert')
                || !ErpAuth::hasPermission(erp_db(), $userId, $quoteBranchId, 'sales.create')
                || !$showAllBranches && $quoteBranchId !== $selectedBranchId
            ) {
                http_response_code(403);
                $errorMsg = 'You do not have permission to convert this quotation into a sales invoice.';
            }
        }

        if ($errorMsg === '') {
            try {
                $conversion = QuotationService::convert($pdo, $userId, (int) $quoteId);
                $branchQuery = http_build_query(['branch' => $currentBranch, 'converted' => $conversion['sale_no']]);
                header('Location: quotations.php?' . $branchQuery);
                exit;
            } catch (InvalidArgumentException $exception) {
                $errorMsg = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('Quotation conversion failed: ' . $exception->getMessage());
                $errorMsg = 'The quotation could not be converted. No invoice or stock changes were saved.';
            }
        }
    }
}

if (isset($_POST['create_quote']) || isset($_POST['update_quote'])) {
    try {
        ErpSecurity::assertSameOrigin();
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        $branchId = filter_var($_POST['branch_id'] ?? null, FILTER_VALIDATE_INT);
        $isUpdate = isset($_POST['update_quote']);
        $permissionCode = $isUpdate ? 'quotations.edit' : 'quotations.create';
        if (
            !$branchId
            || !ErpAuth::canAccessBranch(erp_db(), $userId, (int) $branchId)
            || !ErpAuth::hasPermission(erp_db(), $userId, (int) $branchId, $permissionCode)
        ) {
            http_response_code(403);
            throw new InvalidArgumentException('You do not have permission to save quotations for this branch.');
        }
        if ($isUpdate) {
            $editQuoteId = filter_var($_POST['edit_quote_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$editQuoteId) {
                throw new InvalidArgumentException('Choose a valid quotation to edit.');
            }
            $saved = QuotationService::update($pdo, $userId, (int) $editQuoteId, (int) $branchId, $_POST);
            $redirectQuery = http_build_query(['branch' => $currentBranch, 'updated' => $saved['quotation_no']]);
        } else {
            $saved = QuotationService::create($pdo, $userId, (int) $branchId, $_POST);
            $redirectQuery = http_build_query(['branch' => $currentBranch, 'created' => $saved['quotation_no']]);
        }
        header('Location: quotations.php?' . $redirectQuery);
        exit;
    } catch (InvalidArgumentException $exception) {
        $errorMsg = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Quotation creation failed: ' . $exception->getMessage());
        $errorMsg = 'The quotation could not be saved. Check the quotation details and try again.';
    }
}

$successMsg = !empty($_GET['created'])
    ? 'Quotation ' . (string) $_GET['created'] . ' created successfully.'
    : (!empty($_GET['updated'])
        ? 'Quotation ' . (string) $_GET['updated'] . ' updated successfully.'
        : (!empty($_GET['converted'])
            ? 'Quotation successfully converted to invoice ' . (string) $_GET['converted'] . '.'
            : ''));

$formIsEdit = $editFormData !== null || isset($_POST['update_quote']);
$formQuoteId = $editFormData['id'] ?? filter_var($_POST['edit_quote_id'] ?? null, FILTER_VALIDATE_INT);
$formBranchInput = $editFormData['branch_id'] ?? ($_POST['branch_id'] ?? $selectedBranchId);
$formBranchInput = filter_var($formBranchInput, FILTER_VALIDATE_INT);
$formBranchId = $formBranchInput ? (int) $formBranchInput : $selectedBranchId;
$formCustomerInput = $editFormData['customer_name'] ?? ($_POST['customer_name'] ?? '');
$formTermsInput = $editFormData['terms'] ?? ($_POST['terms'] ?? '');
$formCustomerName = is_string($formCustomerInput) ? $formCustomerInput : '';
$formTerms = is_string($formTermsInput) ? $formTermsInput : '';
$formItemsInput = $editFormData['items'] ?? ($_POST['items'] ?? []);
$formItems = is_array($formItemsInput)
    ? array_values(array_filter($formItemsInput, static fn($item): bool => is_array($item)))
    : [];
$shouldOpenModal = $editFormData !== null
    || $errorMsg !== '' && (isset($_POST['create_quote']) || isset($_POST['update_quote']));

$quoteSql = "SELECT q.id, q.branch_id, q.quotation_no AS quotation_number, q.status AS workflow_status,
                    (SELECT COUNT(*) FROM quotation_items qi WHERE qi.quotation_id = q.id) AS item_count,
                    COALESCE(NULLIF(q.contact_name, ''), c.name) AS customer_name,
                    b.name AS branch, q.quotation_date AS quote_date, q.valid_until,
                    COALESCE(
                        (SELECT GROUP_CONCAT(CONCAT(qi.qty, ' x ', p.name) ORDER BY qi.line_no SEPARATOR ', ')
                         FROM quotation_items qi JOIN products p ON p.id = qi.product_id
                         WHERE qi.quotation_id = q.id),
                        NULLIF(q.terms, ''),
                        ''
                    ) AS items_summary, q.net_total AS total_amount,
                    CASE
                        WHEN q.status = 'converted' THEN 'Converted'
                        WHEN q.status IN ('draft', 'sent', 'accepted') AND q.valid_until < CURRENT_DATE() THEN 'Expired'
                        WHEN q.status IN ('draft', 'sent', 'accepted') THEN 'Pending'
                        ELSE CONCAT(UPPER(LEFT(q.status, 1)), SUBSTRING(q.status, 2))
                    END AS status
             FROM quotations q
             JOIN customers c ON c.id = q.customer_id
             JOIN branches b ON b.id = q.branch_id";
if ($showAllBranches) {
    $quotes = $pdo->query($quoteSql . ' ORDER BY q.id DESC')->fetchAll(PDO::FETCH_ASSOC);
} else {
    $quoteSql .= ' WHERE q.branch_id = ? ORDER BY q.id DESC';
    $quoteQuery = $pdo->prepare($quoteSql);
    $quoteQuery->execute([$selectedBranchId]);
    $quotes = $quoteQuery->fetchAll(PDO::FETCH_ASSOC);
}
$csrfToken = ErpSecurity::csrfToken();
$quotationCatalogJson = json_encode(
    $productsByBranch,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
);
$quotationFormItemsJson = json_encode(
    $formItems,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
);
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Header -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center font-bold">
                <i data-lucide="file-text" class="w-5 h-5"></i>
            </div>
            <div>
                <h2 class="text-base font-black text-slate-900">Commercial Quotations</h2>
                <p class="text-xs text-slate-500">Create, review proposals and convert directly into live sales invoices.</p>
            </div>
        </div>
        <?php if ($canCreateAny): ?>
        <button type="button" onclick="document.getElementById('new-quote-modal').classList.remove('hidden')" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[#0B2A5B] hover:bg-blue-900 text-white text-xs font-bold shadow-xs cursor-pointer">
            <i data-lucide="plus" class="w-4 h-4 text-orange-400"></i>
            <span>New Quotation</span>
        </button>
        <?php endif; ?>
    </div>

    <?php if (!empty($successMsg)): ?>
    <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-3 text-xs font-bold text-emerald-800 flex items-center gap-2">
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

    <!-- Quotations Table Card -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-4 flex flex-col sm:flex-row items-center justify-between gap-3 border-b border-slate-100 text-xs">
            <label class="flex items-center gap-2 text-slate-600">
                <span>Show</span>
                <select id="quotation-page-size" class="px-2 py-1 rounded-lg border border-slate-200 text-slate-700 font-bold cursor-pointer">
                    <option value="10">10</option>
                    <option value="25" selected>25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                    <option value="all">All</option>
                </select>
                <span>entries</span>
            </label>
            <label class="flex items-center gap-2 text-slate-600">
                <span>Search:</span>
                <input id="quotation-search" type="search" placeholder="Search quotations..."
                       class="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs text-slate-800 outline-none focus:border-indigo-500">
            </label>
        </div>
        <div class="overflow-x-auto">
            <table id="quotations-table" class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-500 uppercase font-black text-[10px] tracking-wider border-b border-slate-100">
                    <tr>
                        <th class="py-3 px-4" aria-sort="none"><button type="button" data-sort-column="0" class="inline-flex items-center gap-1 text-left hover:text-indigo-700">Quote # <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4" aria-sort="none"><button type="button" data-sort-column="1" class="inline-flex items-center gap-1 text-left hover:text-indigo-700">Customer Name <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4" aria-sort="none"><button type="button" data-sort-column="2" class="inline-flex items-center gap-1 text-left hover:text-indigo-700">Branch <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4" aria-sort="none"><button type="button" data-sort-column="3" class="inline-flex items-center gap-1 text-left hover:text-indigo-700">Date Issued <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4" aria-sort="none"><button type="button" data-sort-column="4" class="inline-flex items-center gap-1 text-left hover:text-indigo-700">Valid Until <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4" aria-sort="none"><button type="button" data-sort-column="5" class="inline-flex items-center gap-1 text-left hover:text-indigo-700">Summary of Items <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4 text-right" aria-sort="none"><button type="button" data-sort-column="6" class="inline-flex items-center justify-end gap-1 hover:text-indigo-700">Estimated Total <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4 text-center" aria-sort="none"><button type="button" data-sort-column="7" class="inline-flex items-center justify-center gap-1 hover:text-indigo-700">Status <span data-sort-indicator aria-hidden="true">↕</span></button></th>
                        <th class="py-3 px-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($quotes)): ?>
                    <tr>
                        <td data-empty-state colspan="9" class="py-10 text-center text-slate-400 font-bold">No quotations on file.</td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($quotes as $q): ?>
                    <?php
                    $canConvertQuote = ErpAuth::hasPermission(
                        erp_db(),
                        $userId,
                        (int) $q['branch_id'],
                        'quotations.convert'
                    ) && ErpAuth::hasPermission(
                        erp_db(),
                        $userId,
                        (int) $q['branch_id'],
                        'sales.create'
                    );
                    $canEditQuote = $q['workflow_status'] === 'draft'
                        && ErpAuth::hasPermission(
                            erp_db(),
                            $userId,
                            (int) $q['branch_id'],
                            'quotations.edit'
                        );
                    $editUrl = 'quotations.php?' . http_build_query([
                        'branch' => $currentBranch,
                        'edit_quote_id' => (int) $q['id'],
                    ]);
                    ?>
                    <tr data-quotation-row class="hover:bg-slate-50/80 transition-colors">
                        <td data-sort-value="<?= htmlspecialchars((string) $q['quotation_number'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 font-mono font-bold text-slate-900"><?= htmlspecialchars($q['quotation_number']) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) $q['customer_name'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 font-bold text-slate-900"><?= htmlspecialchars($q['customer_name']) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) $q['branch'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 text-slate-500"><?= htmlspecialchars($q['branch']) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) $q['quote_date'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 font-mono text-slate-600"><?= htmlspecialchars($q['quote_date']) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) $q['valid_until'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 font-mono text-slate-600"><?= htmlspecialchars($q['valid_until']) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) $q['items_summary'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 text-slate-700 max-w-xs truncate"><?= htmlspecialchars($q['items_summary']) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) (float) $q['total_amount'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 text-right font-black text-slate-900">$<?= number_format($q['total_amount'], 2) ?></td>
                        <td data-sort-value="<?= htmlspecialchars((string) $q['status'], ENT_QUOTES, 'UTF-8') ?>" class="py-3 px-4 text-center">
                            <?php if ($q['status'] === 'Converted'): ?>
                                <span class="bg-emerald-100 text-emerald-800 text-[10px] font-extrabold px-2 py-0.5 rounded-full">CONVERTED</span>
                            <?php elseif ($q['status'] === 'Pending'): ?>
                                <span class="bg-blue-100 text-blue-800 text-[10px] font-extrabold px-2 py-0.5 rounded-full">PENDING</span>
                            <?php else: ?>
                                <span class="bg-slate-100 text-slate-700 text-[10px] font-extrabold px-2 py-0.5 rounded-full"><?= htmlspecialchars(strtoupper($q['status'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-4 text-right">
                            <?php if ($q['status'] === 'Pending'): ?>
                                <?php if ($canEditQuote): ?>
                                <a href="<?= htmlspecialchars($editUrl) ?>" class="inline-block px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px]">
                                    Edit
                                </a>
                                <?php endif; ?>
                                <?php if ((int) $q['item_count'] > 0 && $canConvertQuote): ?>
                                <form method="POST" onsubmit="return confirm('Convert this quotation to an active sales invoice?')" class="inline">
                                    <input type="hidden" name="convert_quote_id" value="<?= $q['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] shadow-xs cursor-pointer">
                                        Convert to Invoice
                                    </button>
                                </form>
                                <?php elseif ((int) $q['item_count'] === 0 && !$canEditQuote): ?>
                                <span class="text-[11px] text-slate-400 font-semibold">Product lines required</span>
                                <?php endif; ?>
                            <?php else: ?>
                            <span class="text-[11px] text-slate-400 font-semibold">Processed</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="p-4 flex flex-col sm:flex-row items-center justify-between gap-3 border-t border-slate-100 text-xs">
            <span id="quotation-table-info" class="text-slate-500 font-medium" aria-live="polite"></span>
            <nav id="quotation-pagination" class="inline-flex items-center gap-1" aria-label="Quotations table pagination"></nav>
        </div>
    </div>
</main>

<!-- New Quote Modal -->
<div id="new-quote-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
    <div class="bg-white rounded-2xl max-w-3xl w-full border border-slate-200 shadow-2xl overflow-hidden p-5 space-y-4">
        <div class="flex items-center justify-between border-b pb-3">
            <h3 id="quotation-modal-title" class="text-sm font-black text-slate-900"><?= $formIsEdit ? 'Edit Quotation' : 'Create New Quotation' ?></h3>
            <button onclick="document.getElementById('new-quote-modal').classList.add('hidden')" class="text-slate-400 hover:text-slate-700 cursor-pointer">×</button>
        </div>
        <form id="quotation-form" method="POST" class="space-y-3 text-xs">
            <?php if ($formIsEdit): ?>
            <input type="hidden" name="update_quote" value="1">
            <input type="hidden" name="edit_quote_id" value="<?= (int) $formQuoteId ?>">
            <?php else: ?>
            <input type="hidden" name="create_quote" value="1">
            <?php endif; ?>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <div>
                <label class="block font-bold text-slate-700 mb-1">Customer / Organization Name</label>
                <input type="text" name="customer_name" required maxlength="150" value="<?= htmlspecialchars($formCustomerName) ?>" placeholder="e.g. Amoud University IT Lab" class="w-full px-3 py-2 rounded-xl border border-slate-200">
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Branch</label>
                <?php if ($formIsEdit): ?>
                <select id="quotation-branch" disabled class="w-full px-3 py-2 rounded-xl border border-slate-200">
                    <?php foreach ($selectableBranches as $branchRow): ?>
                        <?php if ((int) $branchRow['id'] === $formBranchId): ?>
                        <option value="<?= (int) $branchRow['id'] ?>" selected><?= htmlspecialchars($branchRow['name']) ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="branch_id" value="<?= $formBranchId ?>">
                <?php else: ?>
                <select id="quotation-branch" name="branch_id" required class="w-full px-3 py-2 rounded-xl border border-slate-200">
                    <?php foreach ($selectableBranches as $branchRow): ?>
                    <?php if ($branchCapabilities[(int) $branchRow['id']]['create']): ?>
                    <option value="<?= (int) $branchRow['id'] ?>" <?= (int) $branchRow['id'] === $formBranchId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($branchRow['name']) ?>
                    </option>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
            </div>
            <div>
                <div class="flex items-center justify-between mb-1">
                    <label class="block font-bold text-slate-700">Products</label>
                    <button id="add-quotation-item" type="button" class="px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 font-bold">Add product</button>
                </div>
                <div class="hidden sm:grid sm:grid-cols-[minmax(0,2fr)_90px_100px_100px_32px] gap-2 px-2 text-[10px] font-bold uppercase text-slate-500">
                    <span>Product</span><span class="text-right">Qty</span><span class="text-right">Unit price</span><span class="text-right">Line total</span><span></span>
                </div>
                <div id="quotation-items" class="space-y-2"></div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Terms / Notes (optional)</label>
                    <textarea name="terms" rows="2" maxlength="10000" class="w-full px-3 py-2 rounded-xl border border-slate-200"><?= htmlspecialchars($formTerms) ?></textarea>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Estimated Total ($ USD)</label>
                    <input id="quotation-total" type="text" value="0.00" readonly class="w-full px-3 py-2 rounded-xl border border-slate-200 font-bold bg-slate-50">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="document.getElementById('new-quote-modal').classList.add('hidden')" class="px-3 py-1.5 rounded-xl bg-slate-100 text-slate-700 font-bold cursor-pointer">Cancel</button>
                <button id="quotation-submit" type="submit" class="px-4 py-1.5 rounded-xl bg-[#0B2A5B] text-white font-bold cursor-pointer"><?= $formIsEdit ? 'Update Quotation' : 'Create Quotation' ?></button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const table = document.getElementById('quotations-table');
    const tbody = table?.tBodies[0];
    const searchInput = document.getElementById('quotation-search');
    const pageSizeSelect = document.getElementById('quotation-page-size');
    const info = document.getElementById('quotation-table-info');
    const pagination = document.getElementById('quotation-pagination');
    if (!table || !tbody || !searchInput || !pageSizeSelect || !info || !pagination) {
        return;
    }

    const rows = Array.from(tbody.querySelectorAll('tr[data-quotation-row]'));
    const emptyState = tbody.querySelector('[data-empty-state]')?.closest('tr');
    const noResultsRow = document.createElement('tr');
    noResultsRow.hidden = true;
    noResultsRow.innerHTML = '<td colspan="9" class="py-10 text-center text-slate-400 font-bold">No quotations match your search.</td>';
    tbody.append(noResultsRow);

    let currentPage = 1;
    let sortColumn = -1;
    let sortDirection = 1;

    const getFilteredRows = () => {
        const query = searchInput.value.trim().toLocaleLowerCase();
        const filteredRows = rows.filter((row) => row.textContent.toLocaleLowerCase().includes(query));

        if (sortColumn >= 0) {
            filteredRows.sort((left, right) => {
                const leftValue = left.cells[sortColumn].dataset.sortValue || left.cells[sortColumn].textContent.trim();
                const rightValue = right.cells[sortColumn].dataset.sortValue || right.cells[sortColumn].textContent.trim();
                return leftValue.localeCompare(rightValue, undefined, { numeric: true, sensitivity: 'base' }) * sortDirection;
            });
        }

        return filteredRows;
    };

    const renderPagination = (pageCount) => {
        pagination.replaceChildren();

        const addButton = (label, page, disabled, active = false) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.disabled = disabled;
            button.setAttribute('aria-label', label === 'Previous' || label === 'Next' ? label + ' page' : 'Page ' + label);
            button.className = active
                ? 'px-3 py-1.5 rounded-lg bg-indigo-600 text-white font-bold shadow-xs disabled:opacity-50'
                : 'px-3 py-1.5 rounded-lg border border-slate-200 text-slate-600 font-bold hover:bg-slate-50 disabled:opacity-50';
            button.addEventListener('click', () => {
                currentPage = page;
                renderTable();
            });
            pagination.append(button);
        };

        const pageWindowStart = Math.max(1, Math.min(currentPage - 2, pageCount - 4));
        const pageWindowEnd = Math.min(pageCount, pageWindowStart + 4);
        addButton('Previous', Math.max(1, currentPage - 1), currentPage <= 1);
        for (let page = pageWindowStart; page <= pageWindowEnd; page += 1) {
            addButton(String(page), page, false, page === currentPage);
        }
        addButton('Next', Math.min(pageCount, currentPage + 1), currentPage >= pageCount);
    };

    const renderTable = () => {
        const filteredRows = getFilteredRows();
        const pageSize = pageSizeSelect.value === 'all' ? Math.max(filteredRows.length, 1) : Number(pageSizeSelect.value);
        const pageCount = Math.max(1, Math.ceil(filteredRows.length / pageSize));
        currentPage = Math.min(currentPage, pageCount);
        const startIndex = (currentPage - 1) * pageSize;
        const visibleRows = new Set(filteredRows.slice(startIndex, startIndex + pageSize));
        const filteredRowSet = new Set(filteredRows);
        const orderedRows = filteredRows.concat(rows.filter((row) => !filteredRowSet.has(row)));

        orderedRows.forEach((row) => {
            row.hidden = !visibleRows.has(row);
            tbody.append(row);
        });
        if (emptyState) {
            emptyState.hidden = rows.length > 0;
        }
        noResultsRow.hidden = rows.length === 0 || filteredRows.length > 0;
        tbody.append(noResultsRow);

        const visibleStart = filteredRows.length === 0 ? 0 : startIndex + 1;
        const visibleEnd = Math.min(startIndex + pageSize, filteredRows.length);
        info.textContent = `Showing ${visibleStart} to ${visibleEnd} of ${filteredRows.length} entries`;
        renderPagination(pageCount);
    };

    searchInput.addEventListener('input', () => {
        currentPage = 1;
        renderTable();
    });
    pageSizeSelect.addEventListener('change', () => {
        currentPage = 1;
        renderTable();
    });
    table.querySelectorAll('[data-sort-column]').forEach((button) => {
        button.addEventListener('click', () => {
            const column = Number(button.dataset.sortColumn);
            sortDirection = sortColumn === column ? sortDirection * -1 : 1;
            sortColumn = column;

            table.querySelectorAll('[data-sort-column]').forEach((sortButton) => {
                const header = sortButton.closest('th');
                const indicator = sortButton.querySelector('[data-sort-indicator]');
                const isActive = Number(sortButton.dataset.sortColumn) === sortColumn;
                header.setAttribute('aria-sort', isActive ? (sortDirection === 1 ? 'ascending' : 'descending') : 'none');
                indicator.textContent = isActive ? (sortDirection === 1 ? '↑' : '↓') : '↕';
            });

            currentPage = 1;
            renderTable();
        });
    });

    renderTable();
})();
</script>

<script>
(() => {
    const catalog = <?= $quotationCatalogJson ?>;
    const branchSelect = document.getElementById('quotation-branch');
    const itemContainer = document.getElementById('quotation-items');
    const totalInput = document.getElementById('quotation-total');
    const addButton = document.getElementById('add-quotation-item');

    const refreshTotals = () => {
        let total = 0;
        itemContainer.querySelectorAll('[data-line]').forEach((line) => {
            const product = line.querySelector('[data-product]');
            const quantity = line.querySelector('[data-quantity]');
            const price = Number(product.selectedOptions[0]?.dataset.price || 0);
            const qty = Number(quantity.value || 0);
            const lineTotal = Math.round(price * qty * 100) / 100;
            line.querySelector('[data-line-total]').textContent = lineTotal.toFixed(2);
            total += lineTotal;
        });
        totalInput.value = total.toFixed(2);
    };

    const updateNames = () => {
        itemContainer.querySelectorAll('[data-line]').forEach((line, index) => {
            line.querySelector('[data-product]').name = `items[${index}][product_id]`;
            line.querySelector('[data-quantity]').name = `items[${index}][qty]`;
        });
    };

    const populateProducts = (select, selectedId = '') => {
        select.replaceChildren(new Option('Select a product', ''));
        const products = catalog[branchSelect.value] || [];
        products.forEach((product) => {
            const option = new Option(
                `${product.name} (${product.sku}) - ${Number(product.available_qty).toFixed(3)} ${product.unit_code} available`,
                product.id
            );
            option.dataset.price = product.unit_price;
            option.dataset.wholeQuantity = product.is_serialized === '1'
                || ['pc', 'pcs', 'piece', 'pieces', 'unit', 'units'].includes(String(product.unit_code).toLowerCase())
                ? '1'
                : '0';
            if (String(product.id) === String(selectedId)) {
                option.selected = true;
            }
            select.add(option);
        });
        if (products.length === 0) {
            select.add(new Option('No active products for this branch', ''));
        }
    };

    const addLine = () => {
        if (itemContainer.children.length >= 50) {
            return;
        }
        const line = document.createElement('div');
        line.dataset.line = '1';
        line.className = 'grid grid-cols-1 sm:grid-cols-[minmax(0,2fr)_90px_100px_100px_32px] gap-2 items-center';
        line.innerHTML = `
            <select data-product required class="min-w-0 w-full px-2 py-2 rounded-lg border border-slate-200 text-xs"></select>
            <input data-quantity type="number" min="0.001" step="0.001" value="1" required class="w-full px-2 py-2 rounded-lg border border-slate-200 text-right">
            <div class="px-2 py-2 text-right text-slate-600">$<span data-unit-price>0.00</span></div>
            <div class="px-2 py-2 text-right font-bold">$<span data-line-total>0.00</span></div>
            <button type="button" data-remove aria-label="Remove product" class="text-red-600 font-bold">×</button>`;
        const productSelect = line.querySelector('[data-product]');
        populateProducts(productSelect);
        itemContainer.append(line);
        updateNames();
    };

    itemContainer.addEventListener('change', (event) => {
        if (event.target.matches('[data-product]')) {
            const line = event.target.closest('[data-line]');
            const selectedOption = event.target.selectedOptions[0];
            const wholeQuantity = selectedOption?.dataset.wholeQuantity === '1';
            const quantity = line.querySelector('[data-quantity]');
            quantity.step = wholeQuantity ? '1' : '0.001';
            quantity.min = wholeQuantity ? '1' : '0.001';
            quantity.value = wholeQuantity ? String(Math.max(1, Math.floor(Number(quantity.value) || 1))) : (quantity.value || '1');
            line.querySelector('[data-unit-price]').textContent = Number(selectedOption?.dataset.price || 0).toFixed(2);
        }
        refreshTotals();
    });
    itemContainer.addEventListener('input', (event) => {
        if (event.target.matches('[data-quantity]')) {
            refreshTotals();
        }
    });
    itemContainer.addEventListener('click', (event) => {
        if (event.target.matches('[data-remove]')) {
            event.target.closest('[data-line]').remove();
            if (itemContainer.children.length === 0) {
                addLine();
            }
            updateNames();
            refreshTotals();
        }
    });
    branchSelect.addEventListener('change', () => {
        itemContainer.querySelectorAll('[data-product]').forEach((select) => populateProducts(select));
        itemContainer.querySelectorAll('[data-unit-price]').forEach((price) => { price.textContent = '0.00'; });
        refreshTotals();
    });
    addButton.addEventListener('click', addLine);
    const initialItems = <?= $quotationFormItemsJson ?>;
    if (initialItems.length > 0) {
        initialItems.forEach((item) => {
            addLine();
            const line = itemContainer.lastElementChild;
            const product = line.querySelector('[data-product]');
            product.value = String(item.product_id || '');
            product.dispatchEvent(new Event('change', { bubbles: true }));
            line.querySelector('[data-quantity]').value = item.qty || '1';
        });
        refreshTotals();
    } else {
        addLine();
    }

    if (<?= $shouldOpenModal ? 'true' : 'false' ?>) {
        document.getElementById('new-quote-modal').classList.remove('hidden');
    }
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
