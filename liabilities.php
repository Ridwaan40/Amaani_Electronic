<?php
require_once __DIR__ . '/config/db.php';
$pdo = getDB();

// Ensure liabilities table exists
$pdo->exec("CREATE TABLE IF NOT EXISTS liabilities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT NULL,
    supplier_name VARCHAR(150) NOT NULL,
    paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    previous_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    remaining_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    transaction_type ENUM('Debit','Credit') NOT NULL DEFAULT 'Debit',
    liability_term VARCHAR(60) NOT NULL DEFAULT 'Short Term Liability',
    payment_account VARCHAR(100) NOT NULL DEFAULT 'Cash & Cash Equivalent',
    payment_date DATE NOT NULL,
    description TEXT NULL,
    branch VARCHAR(100) NOT NULL DEFAULT 'Boorama Branch',
    created_user VARCHAR(100) NOT NULL DEFAULT 'Ridwaan',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$successMsg = '';
$errorMsg   = '';
if (($_GET['msg'] ?? '') === 'saved') {
    $successMsg = 'Liability payment recorded and supplier balance updated.';
}

// Handle Delete Liability Record (reverses supplier balance)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_liability_id'])) {
    $delId = intval($_POST['delete_liability_id']);
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM liabilities WHERE id = ? FOR UPDATE");
        $stmt->execute([$delId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $supId = intval($row['supplier_id'] ?? 0);
            if ($supId > 0) {
                $delta = $row['transaction_type'] === 'Debit'
                    ? (floatval($row['paid_amount']) + floatval($row['discount']))
                    : -floatval($row['paid_amount']);
                $pdo->prepare("UPDATE suppliers SET balance = GREATEST(0, balance + ?) WHERE id = ?")->execute([$delta, $supId]);
            }
            $pdo->prepare("DELETE FROM liabilities WHERE id = ?")->execute([$delId]);
            $pdo->commit();
            $successMsg = "Liability record #$delId deleted and supplier balance restored.";
        } else {
            $pdo->rollBack();
            $errorMsg = 'Liability record not found.';
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errorMsg = 'Error deleting record: ' . $e->getMessage();
    }
}

// Handle Edit Liability Record
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_liability_id'])) {
    $editId   = intval($_POST['edit_liability_id']);
    $newPaid  = max(0.00, floatval($_POST['edit_paid_amount'] ?? 0));
    $newDisc  = max(0.00, floatval($_POST['edit_discount'] ?? 0));
    $newDate  = trim($_POST['edit_date'] ?? date('Y-m-d'));
    $newTerm  = trim($_POST['edit_term'] ?? 'Short Term Liability');
    $newDesc  = trim($_POST['edit_description'] ?? '');

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM liabilities WHERE id = ? FOR UPDATE");
        $stmt->execute([$editId]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($old) {
            $prevBal = floatval($old['previous_balance']);
            $txType  = $old['transaction_type'];
            $newRem  = $txType === 'Debit'
                ? max(0.00, $prevBal - $newDisc - $newPaid)
                : ($prevBal + $newPaid);

            $supId = intval($old['supplier_id'] ?? 0);
            if ($supId > 0) {
                if ($txType === 'Debit') {
                    $oldEffect = floatval($old['paid_amount']) + floatval($old['discount']);
                    $newEffect = $newPaid + $newDisc;
                    $diff      = $oldEffect - $newEffect; // positive means restore, negative means reduce more
                } else {
                    $diff = $newPaid - floatval($old['paid_amount']);
                }
                $pdo->prepare("UPDATE suppliers SET balance = GREATEST(0, balance + ?) WHERE id = ?")->execute([$diff, $supId]);
            }

            $upd = $pdo->prepare("UPDATE liabilities SET paid_amount = ?, discount = ?, remaining_balance = ?, liability_term = ?, payment_date = ?, description = ? WHERE id = ?");
            $upd->execute([$newPaid, $newDisc, $newRem, $newTerm, $newDate, $newDesc, $editId]);
            $pdo->commit();
            $successMsg = "Liability record #$editId updated.";
        } else {
            $pdo->rollBack();
            $errorMsg = 'Liability record not found.';
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errorMsg = 'Error updating record: ' . $e->getMessage();
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

// Filters & Pagination
$filterSupplier  = trim($_GET['supplier'] ?? '');
$filterTx        = trim($_GET['tx'] ?? '');
$filterTerm      = trim($_GET['term'] ?? '');
$filterStartDate = trim($_GET['start_date'] ?? '');
$filterEndDate   = trim($_GET['end_date'] ?? '');
$search          = trim($_GET['search'] ?? '');
$where  = ["1=1"];
$params = [];

if ($filterSupplier !== '') {
    $where[]  = "supplier_name = ?";
    $params[] = $filterSupplier;
}
if ($filterTx !== '') {
    $where[]  = "transaction_type = ?";
    $params[] = $filterTx;
}
if ($filterTerm !== '') {
    $where[]  = "liability_term = ?";
    $params[] = $filterTerm;
}
if ($filterStartDate !== '') {
    $where[]  = "payment_date >= ?";
    $params[] = $filterStartDate;
}
if ($filterEndDate !== '') {
    $where[]  = "payment_date <= ?";
    $params[] = $filterEndDate;
}
if ($search !== '') {
    $where[]  = "(supplier_name LIKE ? OR description LIKE ? OR created_user LIKE ?)";
    $kw       = "%$search%";
    array_push($params, $kw, $kw, $kw);
}

$whereSql = implode(' AND ', $where);

$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM liabilities WHERE $whereSql");
$cntStmt->execute($params);
$totalRecords = intval($cntStmt->fetchColumn());
$offset = 0;

$dataStmt = $pdo->prepare("SELECT * FROM liabilities WHERE $whereSql ORDER BY payment_date DESC, id DESC LIMIT 80");
$dataStmt->execute($params);
$rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

// Suppliers with debt + all supplier names for dropdown
$supplierNames = $pdo->query("SELECT name FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
$debtSuppliers = $pdo->query(
    "SELECT id, name, phone, current_balance AS balance "
    . "FROM suppliers WHERE current_balance > 0 ORDER BY current_balance DESC"
)->fetchAll(PDO::FETCH_ASSOC);
$totalSupplierDebt = array_sum(array_column($debtSuppliers, 'balance'));
?>

<main class="flex-1 min-w-0 space-y-5">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black text-[#c00000]">Account Payables &amp; Liabilities</h1>
            <p class="text-xs text-slate-500 mt-0.5">Manage supplier debts, debt repayments, and liability ledgers</p>
        </div>

        <a href="add_liability.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-[#c00000] hover:bg-red-700 text-white text-xs font-black shadow-sm transition-all active:scale-95">
            <i data-lucide="plus" class="w-4 h-4"></i>
            <span>Add Liability Payment</span>
        </a>
    </div>

    <?php if ($successMsg): ?>
    <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 px-4 py-3 rounded-xl text-xs font-bold flex items-center gap-2">
        <i data-lucide="check-circle" class="w-4 h-4 shrink-0"></i>
        <span><?= htmlspecialchars($successMsg) ?></span>
    </div>
    <?php endif; ?>

    <?php if ($errorMsg): ?>
    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl text-xs font-bold flex items-center gap-2">
        <i data-lucide="alert-circle" class="w-4 h-4 shrink-0"></i>
        <span><?= htmlspecialchars($errorMsg) ?></span>
    </div>
    <?php endif; ?>

    <?php if (!empty($debtSuppliers)): ?>
    <!-- Outstanding Supplier Debts Summary Strip -->
    <div class="bg-white rounded-2xl border border-red-200/80 shadow-xs overflow-hidden">
        <div class="px-4 py-2.5 bg-red-50/70 border-b border-red-100 flex items-center justify-between">
            <div class="flex items-center gap-2 text-xs font-black text-[#c00000]">
                <i data-lucide="alert-circle" class="w-4 h-4"></i>
                <span>SUPPLIERS WITH OUTSTANDING DEBT</span>
                <span class="px-2 py-0.5 rounded-full bg-[#c00000] text-white text-[10px] font-black"><?= count($debtSuppliers) ?></span>
            </div>
            <span class="text-xs font-black text-[#c00000]">Total Payable: $<?= number_format($totalSupplierDebt, 2) ?></span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="text-[10px] font-extrabold uppercase text-slate-400 border-b border-slate-100">
                    <tr>
                        <th class="py-2 px-4">#</th>
                        <th class="py-2 px-4">Supplier Name</th>
                        <th class="py-2 px-4">Phone</th>
                        <th class="py-2 px-4 text-right">Outstanding Debt ($)</th>
                        <th class="py-2 px-4 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php foreach ($debtSuppliers as $idx => $ds): ?>
                    <tr class="hover:bg-slate-50/80">
                        <td class="py-2 px-4 text-slate-400 font-bold"><?= $idx + 1 ?></td>
                        <td class="py-2 px-4 font-bold text-slate-800"><?= htmlspecialchars($ds['name']) ?></td>
                        <td class="py-2 px-4 font-mono text-slate-500"><?= htmlspecialchars($ds['phone'] ?: '—') ?></td>
                        <td class="py-2 px-4 text-right font-mono font-black text-[#c00000]">$<?= number_format($ds['balance'], 2) ?></td>
                        <td class="py-2 px-4 text-right">
                            <a href="add_liability.php?branch=<?= urlencode($currentBranch) ?>&supplier_id=<?= $ds['id'] ?>" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-[#c00000] hover:bg-red-700 text-white text-[11px] font-black transition-colors">
                                <i data-lucide="credit-card" class="w-3 h-3"></i>
                                <span>Pay Now</span>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Filter Bar (Matching Screenshot 2) -->
    <form method="GET" action="liabilities.php" class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
        <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Supplier</label>
                <select name="supplier" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 outline-none focus:border-[#c00000]">
                    <option value="">All Suppliers</option>
                    <?php foreach ($supplierNames as $sn): ?>
                        <option value="<?= htmlspecialchars($sn) ?>" <?= $filterSupplier === $sn ? 'selected' : '' ?>><?= htmlspecialchars($sn) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Transaction</label>
                <select name="tx" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 outline-none focus:border-[#c00000]">
                    <option value="">All Transactions</option>
                    <option value="Debit" <?= $filterTx === 'Debit' ? 'selected' : '' ?>>Debit</option>
                    <option value="Credit" <?= $filterTx === 'Credit' ? 'selected' : '' ?>>Credit</option>
                </select>
            </div>

            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Term</label>
                <select name="term" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 outline-none focus:border-[#c00000]">
                    <option value="">All Terms</option>
                    <option value="Short Term Liability" <?= $filterTerm === 'Short Term Liability' ? 'selected' : '' ?>>Short Term Liability</option>
                    <option value="Long Term Liability" <?= $filterTerm === 'Long Term Liability' ? 'selected' : '' ?>>Long Term Liability</option>
                </select>
            </div>

            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($filterStartDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 outline-none focus:border-[#c00000]">
            </div>

            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($filterEndDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 outline-none focus:border-[#c00000]">
            </div>

            <div>
                <button type="submit" class="w-full py-2 px-4 rounded-xl bg-[#c00000] hover:bg-red-700 text-white text-xs font-black shadow-xs transition-colors cursor-pointer">
                    Filter
                </button>
            </div>
        </div>
    </form>

    <!-- Liabilities Table Card (Matching Screenshot 2) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <!-- Toolbar: chunk information and search -->
        <div class="p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 border-b border-slate-100 text-xs">
            <span class="text-slate-600">Records load in chunks of 80</span>
            <form method="GET" action="liabilities.php" class="flex items-center gap-2">
                <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
                <input type="hidden" name="supplier" value="<?= htmlspecialchars($filterSupplier) ?>">
                <input type="hidden" name="tx" value="<?= htmlspecialchars($filterTx) ?>">
                <input type="hidden" name="term" value="<?= htmlspecialchars($filterTerm) ?>">
                <input type="hidden" name="start_date" value="<?= htmlspecialchars($filterStartDate) ?>">
                <input type="hidden" name="end_date" value="<?= htmlspecialchars($filterEndDate) ?>">
                <label class="text-slate-600 font-medium">Search:</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search..." class="px-3 py-1.5 rounded-lg border border-slate-300 text-xs outline-none focus:border-[#c00000]">
            </form>
        </div>

        <!-- Table -->
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-[#c00000] text-white font-extrabold text-[11px]">
                    <tr>
                        <th class="py-3 px-3.5">#</th>
                        <th class="py-3 px-3.5">Supplier</th>
                        <th class="py-3 px-3.5">Paid Amount</th>
                        <th class="py-3 px-3.5">Discount</th>
                        <th class="py-3 px-3.5">Prev Balance</th>
                        <th class="py-3 px-3.5">Remaining</th>
                        <th class="py-3 px-3.5">Transaction</th>
                        <th class="py-3 px-3.5">Date</th>
                        <th class="py-3 px-3.5">Description</th>
                        <th class="py-3 px-3.5">Created User</th>
                        <th class="py-3 px-3.5 text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="liabilities-tbody" class="divide-y divide-slate-100">
                    <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="11" class="py-12 text-center text-slate-400 font-medium">
                            <i data-lucide="scale" class="w-8 h-8 mx-auto text-slate-300 mb-2"></i>
                            <p>No liability payments recorded yet. Click <strong>Add Liability Payment</strong> to record one.</p>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($rows as $r): ?>
                    <tr class="hover:bg-slate-50/80 transition-colors">
                        <td class="py-3 px-3.5 font-mono font-black text-[#c00000]">#<?= $r['id'] ?></td>
                        <td class="py-3 px-3.5 font-bold text-slate-800"><?= htmlspecialchars($r['supplier_name']) ?></td>
                        <td class="py-3 px-3.5 font-mono font-black text-[#c00000]">$<?= number_format($r['paid_amount'], 2) ?></td>
                        <td class="py-3 px-3.5 font-mono text-slate-600">$<?= number_format($r['discount'], 2) ?></td>
                        <td class="py-3 px-3.5 font-mono font-bold text-slate-800">$<?= number_format($r['previous_balance'], 2) ?></td>
                        <td class="py-3 px-3.5 font-mono font-black <?= floatval($r['remaining_balance']) > 0 ? 'text-[#c00000]' : 'text-emerald-600' ?>">
                            $<?= number_format($r['remaining_balance'], 2) ?>
                        </td>
                        <td class="py-3 px-3.5">
                            <?php if ($r['transaction_type'] === 'Debit'): ?>
                                <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 font-bold text-[10px]">Debit</span>
                            <?php else: ?>
                                <span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 font-bold text-[10px]">Credit</span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-3.5 font-mono text-slate-600"><?= htmlspecialchars($r['payment_date']) ?></td>
                        <td class="py-3 px-3.5 text-slate-600 max-w-[200px] truncate" title="<?= htmlspecialchars($r['description'] ?? '') ?>">
                            <?= htmlspecialchars($r['description'] ?: '-') ?>
                        </td>
                        <td class="py-3 px-3.5 text-slate-600">
                            <span class="inline-flex items-center gap-1">
                                <i data-lucide="user-circle" class="w-3.5 h-3.5 text-blue-600"></i>
                                <span><?= htmlspecialchars($r['created_user'] ?: 'Admin') ?></span>
                            </span>
                        </td>
                        <td class="py-3 px-3.5 text-center">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" data-liability-action="edit" data-liability="<?= htmlspecialchars(json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8') ?>"
                                        class="px-2.5 py-1 rounded-lg bg-[#c00000] hover:bg-red-700 text-white text-[11px] font-bold transition-colors cursor-pointer">
                                    Edit
                                </button>
                                <button type="button" data-liability-action="delete" data-id="<?= (int) $r['id'] ?>" data-supplier="<?= htmlspecialchars($r['supplier_name'], ENT_QUOTES, 'UTF-8') ?>"
                                        class="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-red-50 text-red-600 text-[11px] font-bold transition-colors cursor-pointer">
                                    Delete
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="p-4 flex flex-col sm:flex-row items-center justify-between gap-3 border-t border-slate-100 text-xs">
            <span id="liabilities-list-info" class="text-slate-500"></span>
            <button type="button" id="liabilities-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more</button>
        </div>
    </div>
</main>

<!-- Edit Liability Modal -->
<div id="edit-liability-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
    <form method="POST" action="liabilities.php?branch=<?= urlencode($currentBranch) ?>" class="bg-white rounded-2xl max-w-md w-full border border-slate-200 shadow-2xl overflow-hidden">
        <input type="hidden" name="edit_liability_id" id="edit-liab-id">
        <div class="px-5 py-4 bg-[#c00000] text-white flex items-center justify-between">
            <h3 class="text-sm font-black">Edit Liability Record</h3>
            <button type="button" onclick="closeEditModal()" class="text-white/80 hover:text-white cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
        <div class="p-5 space-y-3 text-xs">
            <div>
                <label class="block font-bold text-slate-700 mb-1">Supplier</label>
                <input type="text" id="edit-liab-supplier" readonly class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50 font-bold text-slate-700">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Paid Amount ($)</label>
                    <input type="number" step="0.01" min="0" name="edit_paid_amount" id="edit-liab-paid" required class="w-full px-3 py-2 rounded-xl border border-slate-200 font-mono font-bold outline-none focus:border-[#c00000]">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Discount ($)</label>
                    <input type="number" step="0.01" min="0" name="edit_discount" id="edit-liab-disc" class="w-full px-3 py-2 rounded-xl border border-slate-200 font-mono font-bold outline-none focus:border-[#c00000]">
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Date</label>
                    <input type="date" name="edit_date" id="edit-liab-date" required class="w-full px-3 py-2 rounded-xl border border-slate-200 outline-none focus:border-[#c00000]">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Term</label>
                    <select name="edit_term" id="edit-liab-term" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white outline-none focus:border-[#c00000]">
                        <option value="Short Term Liability">Short Term Liability</option>
                        <option value="Long Term Liability">Long Term Liability</option>
                    </select>
                </div>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Description</label>
                <textarea name="edit_description" id="edit-liab-desc" rows="2" class="w-full px-3 py-2 rounded-xl border border-slate-200 outline-none focus:border-[#c00000]"></textarea>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeEditModal()" class="px-4 py-2 rounded-xl border border-slate-200 font-bold text-slate-600 hover:bg-slate-50 cursor-pointer">Cancel</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-[#c00000] text-white font-black hover:bg-red-700 cursor-pointer">Save Changes</button>
            </div>
        </div>
    </form>
</div>

<!-- Delete Confirmation Modal -->
<div id="delete-liability-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
    <form method="POST" action="liabilities.php?branch=<?= urlencode($currentBranch) ?>" class="bg-white rounded-2xl max-w-sm w-full p-6 text-center shadow-2xl border border-slate-200 space-y-4">
        <input type="hidden" name="delete_liability_id" id="delete-liab-id">
        <div class="w-14 h-14 rounded-full border-2 border-amber-300 text-amber-500 flex items-center justify-center mx-auto">
            <i data-lucide="alert-circle" class="w-7 h-7"></i>
        </div>
        <div>
            <h3 class="text-base font-black text-slate-900">Delete Liability Record?</h3>
            <p id="delete-liab-msg" class="text-xs text-slate-500 mt-1">This action will reverse the supplier balance adjustment.</p>
        </div>
        <div class="flex items-center justify-center gap-3 pt-1">
            <button type="submit" class="px-5 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-black cursor-pointer">Yes, Delete</button>
            <button type="button" onclick="closeDeleteModal()" class="px-5 py-2 rounded-xl bg-slate-500 hover:bg-slate-600 text-white text-xs font-bold cursor-pointer">Cancel</button>
        </div>
    </form>
</div>

<script src="includes/lazy_list.js?v=2"></script>
<script>
document.querySelectorAll('form[method="POST"]').forEach((form) => {
    form.addEventListener('submit', () => {
        window.clearLazyListCache('suppliers');
        window.clearLazyListCache('liabilities');
    });
});

function escapeLiabilityValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderLiabilityRow(row) {
    const balanceClass = Number(row.remaining_balance || 0) > 0 ? 'text-[#c00000]' : 'text-emerald-600';
    const transactionClass = row.transaction_type === 'Debit'
        ? 'bg-emerald-50 text-emerald-700'
        : 'bg-amber-50 text-amber-700';
    const payload = escapeLiabilityValue(JSON.stringify(row));
    const element = document.createElement('tr');
    element.className = 'hover:bg-slate-50/80 transition-colors';
    element.innerHTML = `
        <td class="py-3 px-3.5 font-mono font-black text-[#c00000]">#${Number(row.id)}</td>
        <td class="py-3 px-3.5 font-bold text-slate-800">${escapeLiabilityValue(row.supplier_name)}</td>
        <td class="py-3 px-3.5 font-mono font-black text-[#c00000]">$${Number(row.paid_amount || 0).toFixed(2)}</td>
        <td class="py-3 px-3.5 font-mono text-slate-600">$${Number(row.discount || 0).toFixed(2)}</td>
        <td class="py-3 px-3.5 font-mono font-bold text-slate-800">$${Number(row.previous_balance || 0).toFixed(2)}</td>
        <td class="py-3 px-3.5 font-mono font-black ${balanceClass}">$${Number(row.remaining_balance || 0).toFixed(2)}</td>
        <td class="py-3 px-3.5"><span class="px-2.5 py-0.5 rounded-full ${transactionClass} font-bold text-[10px]">${escapeLiabilityValue(row.transaction_type)}</span></td>
        <td class="py-3 px-3.5 font-mono text-slate-600">${escapeLiabilityValue(row.payment_date)}</td>
        <td class="py-3 px-3.5 text-slate-600 max-w-[200px] truncate" title="${escapeLiabilityValue(row.description || '')}">${escapeLiabilityValue(row.description || '-')}</td>
        <td class="py-3 px-3.5 text-slate-600"><span class="inline-flex items-center gap-1"><i data-lucide="user-circle" class="w-3.5 h-3.5 text-blue-600"></i><span>${escapeLiabilityValue(row.created_user || 'Admin')}</span></span></td>
        <td class="py-3 px-3.5 text-center"><div class="inline-flex items-center gap-1.5">
            <button type="button" data-liability-action="edit" data-liability="${payload}" class="px-2.5 py-1 rounded-lg bg-[#c00000] hover:bg-red-700 text-white text-[11px] font-bold transition-colors cursor-pointer">Edit</button>
            <button type="button" data-liability-action="delete" data-id="${Number(row.id)}" data-supplier="${escapeLiabilityValue(row.supplier_name)}" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-red-50 text-red-600 text-[11px] font-bold transition-colors cursor-pointer">Delete</button>
        </div></td>`;
    return element;
}

document.getElementById('liabilities-tbody')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-liability-action]');
    if (!button) return;
    if (button.dataset.liabilityAction === 'edit') {
        openEditModal(JSON.parse(button.dataset.liability));
    } else {
        openDeleteModal(Number(button.dataset.id), button.dataset.supplier);
    }
});

window.initLazyList({
    endpoint: 'api/list_liabilities.php',
    cacheNamespace: 'liabilities',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'liabilities-tbody',
    infoId: 'liabilities-list-info',
    buttonId: 'liabilities-load-more',
    initialCount: <?= count($rows) ?>,
    total: <?= $totalRecords ?>,
    hasMore: <?= $totalRecords > count($rows) ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'supplier' => $filterSupplier,
        'tx' => $filterTx,
        'term' => $filterTerm,
        'start_date' => $filterStartDate,
        'end_date' => $filterEndDate,
        'search' => $search,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderLiabilityRow,
    onRows: () => window.lucide?.createIcons(),
    onError: (error) => alert(`Could not load more liabilities: ${error.message}`),
});

function openEditModal(row) {
    document.getElementById('edit-liab-id').value       = row.id;
    document.getElementById('edit-liab-supplier').value = row.supplier_name;
    document.getElementById('edit-liab-paid').value     = parseFloat(row.paid_amount || 0).toFixed(2);
    document.getElementById('edit-liab-disc').value     = parseFloat(row.discount || 0).toFixed(2);
    document.getElementById('edit-liab-date').value     = row.payment_date;
    document.getElementById('edit-liab-term').value     = row.liability_term || 'Short Term Liability';
    document.getElementById('edit-liab-desc').value     = row.description || '';
    const m = document.getElementById('edit-liability-modal');
    m.classList.remove('hidden');
    m.classList.add('flex');
}
function closeEditModal() {
    const m = document.getElementById('edit-liability-modal');
    m.classList.add('hidden');
    m.classList.remove('flex');
}
function openDeleteModal(id, supplier) {
    document.getElementById('delete-liab-id').value = id;
    document.getElementById('delete-liab-msg').textContent = `Delete record #${id} for "${supplier}"? This will reverse the supplier balance.`;
    const m = document.getElementById('delete-liability-modal');
    m.classList.remove('hidden');
    m.classList.add('flex');
}
function closeDeleteModal() {
    const m = document.getElementById('delete-liability-modal');
    m.classList.add('hidden');
    m.classList.remove('flex');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
