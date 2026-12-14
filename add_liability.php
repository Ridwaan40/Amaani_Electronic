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

// Handle Quick-Add Supplier AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_add_supplier'])) {
    header('Content-Type: application/json');
    $sName  = trim($_POST['s_name'] ?? '');
    $sPhone = trim($_POST['s_phone'] ?? '');
    $sBal   = floatval($_POST['s_balance'] ?? 0);
    if ($sName === '') {
        echo json_encode(['success' => false, 'error' => 'Supplier name is required.']);
        exit;
    }
    try {
        $chk = $pdo->prepare("SELECT id, name, phone, balance FROM suppliers WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
        $chk->execute([$sName]);
        $existing = $chk->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            echo json_encode(['success' => true, 'supplier' => $existing]);
            exit;
        }
        $ins = $pdo->prepare("INSERT INTO suppliers (name, phone, balance, created_at) VALUES (?, ?, ?, NOW())");
        $ins->execute([$sName, $sPhone, $sBal]);
        $newId = $pdo->lastInsertId();
        echo json_encode(['success' => true, 'supplier' => ['id' => $newId, 'name' => $sName, 'phone' => $sPhone, 'balance' => number_format($sBal, 2, '.', '')]]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$errorMsg = '';
$preselectSupplierId = intval($_GET['supplier_id'] ?? 0);

// Handle Save Liability Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_liability'])) {
    $supplierId   = intval($_POST['supplier_id'] ?? 0);
    $supplierName = trim($_POST['supplier_name'] ?? '');
    $payDate      = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $txType       = ($_POST['transaction_type'] ?? 'Debit') === 'Credit' ? 'Credit' : 'Debit';
    $term         = trim($_POST['liability_term'] ?? 'Short Term Liability');
    $payAccount   = trim($_POST['payment_account'] ?? 'Cash & Cash Equivalent');
    $discount     = max(0.00, floatval($_POST['discount'] ?? 0));
    $paidAmount   = max(0.00, floatval($_POST['paid_amount'] ?? 0));
    $description  = trim($_POST['description'] ?? '');

    if ($supplierId <= 0 && $supplierName !== '') {
        $findSup = $pdo->prepare("SELECT id, name, balance FROM suppliers WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
        $findSup->execute([$supplierName]);
        $found = $findSup->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $supplierId   = intval($found['id']);
            $supplierName = $found['name'];
        }
    } elseif ($supplierId > 0) {
        $findSup = $pdo->prepare("SELECT id, name, balance FROM suppliers WHERE id = ? LIMIT 1");
        $findSup->execute([$supplierId]);
        $found = $findSup->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $supplierName = $found['name'];
        }
    }

    if ($supplierName === '') {
        $errorMsg = 'Please select a valid Supplier / Vendor.';
    } elseif ($paidAmount <= 0 && $discount <= 0) {
        $errorMsg = 'Payment Amount must be greater than $0.00.';
    } else {
        try {
            $pdo->beginTransaction();

            $prevBalance = 0.00;
            if ($supplierId > 0) {
                $balStmt = $pdo->prepare("SELECT balance FROM suppliers WHERE id = ? FOR UPDATE");
                $balStmt->execute([$supplierId]);
                $prevBalance = floatval($balStmt->fetchColumn() ?: 0);
            }

            if ($txType === 'Debit') {
                $remBalance = max(0.00, $prevBalance - $discount - $paidAmount);
                $newSupBal  = max(0.00, $prevBalance - $discount - $paidAmount);
            } else {
                $remBalance = $prevBalance + $paidAmount;
                $newSupBal  = $prevBalance + $paidAmount;
            }

            if ($supplierId > 0) {
                $pdo->prepare("UPDATE suppliers SET balance = ? WHERE id = ?")->execute([$newSupBal, $supplierId]);
            }

            $branch = $_GET['branch'] ?? 'Boorama Branch';
            if ($branch === 'All Branches' || $branch === '') $branch = 'Boorama Branch';
            $createdUser = $_SESSION['user_name'] ?? ($_SESSION['username'] ?? 'Ridwaan');

            $ins = $pdo->prepare("INSERT INTO liabilities
                (supplier_id, supplier_name, paid_amount, discount, previous_balance, remaining_balance, transaction_type, liability_term, payment_account, payment_date, description, branch, created_user)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([
                $supplierId > 0 ? $supplierId : null,
                $supplierName,
                $paidAmount,
                $discount,
                $prevBalance,
                $remBalance,
                $txType,
                $term,
                $payAccount,
                $payDate ?: date('Y-m-d'),
                $description,
                $branch,
                $createdUser
            ]);

            $pdo->commit();
            $redirectBranch = urlencode($_GET['branch'] ?? 'All Branches');
            header("Location: liabilities.php?branch={$redirectBranch}&msg=saved");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errorMsg = 'Error saving liability payment: ' . $e->getMessage();
        }
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

// Fetch real suppliers list
$suppliers = $pdo->query(
    "SELECT id, name, phone, current_balance AS balance FROM suppliers ORDER BY name ASC"
)->fetchAll(PDO::FETCH_ASSOC);

// Use the posted balances of active cash and mobile-wallet accounts.
$cashBalanceSql = "SELECT COALESCE(SUM(current_balance), 0) FROM financial_accounts "
    . "WHERE status = 'active' AND account_type IN ('cash', 'mobile_wallet')";
$cashBalanceParams = [];
if ($currentBranch !== 'All Branches') {
    $cashBalanceSql .= " AND (branch_id = (SELECT id FROM branches WHERE name = ? LIMIT 1) OR branch_id IS NULL)";
    $cashBalanceParams[] = $currentBranch;
}
$cashBalanceStmt = $pdo->prepare($cashBalanceSql);
$cashBalanceStmt->execute($cashBalanceParams);
$availableCash = (float) $cashBalanceStmt->fetchColumn();
?>

<main class="flex-1 min-w-0 space-y-5">
    <!-- Top Header -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black text-[#c00000] flex items-center gap-2">
                <span class="w-8 h-8 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center shrink-0">
                    <i data-lucide="coins" class="w-4 h-4"></i>
                </span>
                <span>Add Liability / Debt Payment</span>
            </h1>
            <p class="text-xs text-slate-500 mt-1">Record debt payment to suppliers &mdash; minimizes supplier debt, liability account, and cash account</p>
        </div>

        <a href="liabilities.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold shadow-2xs transition-colors">
            <i data-lucide="arrow-left" class="w-3.5 h-3.5"></i>
            <span>Back to Liabilities</span>
        </a>
    </div>

    <?php if ($errorMsg): ?>
    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl text-xs font-bold flex items-center gap-2">
        <i data-lucide="alert-circle" class="w-4 h-4 shrink-0"></i>
        <span><?= htmlspecialchars($errorMsg) ?></span>
    </div>
    <?php endif; ?>

    <!-- Cash Account Banner (Matching Screenshot 1) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs px-5 py-4 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
        <div class="flex items-center gap-3.5">
            <div class="w-11 h-11 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0 border border-blue-100">
                <i data-lucide="wallet" class="w-5 h-5"></i>
            </div>
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400 block">PAYMENT SOURCE (CASH ACCOUNT)</span>
                <span class="text-sm font-black text-slate-800 block">Cash &amp; Cash Equivalent</span>
                <span class="text-xs font-bold text-emerald-600 block">Available: $<?= number_format($availableCash, 2) ?></span>
            </div>
        </div>

        <div id="impact-pill" class="px-4 py-1.5 rounded-full bg-blue-50 border border-blue-100 text-blue-600 text-[11px] font-bold flex items-center gap-1.5">
            <i data-lucide="arrow-down" class="w-3.5 h-3.5"></i>
            <span id="impact-pill-text">Payment will minimize Liability and Cash Account</span>
        </div>

        <div class="text-left md:text-right">
            <span class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400 block">POST-PAYMENT PROJECTED CASH</span>
            <span id="projected-cash" class="text-lg font-black text-slate-900 font-mono">$<?= number_format($availableCash, 2) ?></span>
        </div>
    </div>

    <!-- Main Form Card -->
    <form method="POST" action="add_liability.php?branch=<?= urlencode($currentBranch) ?>" class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 sm:p-6 space-y-5">
        <input type="hidden" name="save_liability" value="1">
        <input type="hidden" name="supplier_id" id="supplier-id-input" value="<?= $preselectSupplierId > 0 ? $preselectSupplierId : '' ?>">

        <!-- Row 1: Supplier / Date / Previous Debt Balance -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="relative">
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Supplier / Vendor <span class="text-red-600">*</span></label>
                <div class="flex items-stretch">
                    <div class="relative flex-1">
                        <input type="text" id="supplier-search-input" name="supplier_name" autocomplete="off" required
                               placeholder="Search supplier by name..."
                               class="w-full px-3.5 py-2.5 rounded-l-xl border border-r-0 border-slate-200 text-xs font-medium text-slate-800 focus:border-[#c00000] outline-none">
                        <!-- Dropdown suggestions -->
                        <div id="supplier-dropdown" class="hidden absolute left-0 right-0 top-full mt-1 bg-white border border-slate-200 rounded-xl shadow-lg z-30 max-h-56 overflow-y-auto divide-y divide-slate-100"></div>
                    </div>
                    <button type="button" onclick="openQuickSupplierModal()" class="px-3.5 bg-[#c00000] hover:bg-red-700 text-white rounded-r-xl font-black text-sm flex items-center justify-center transition-colors cursor-pointer" title="Add New Supplier">
                        <i data-lucide="plus" class="w-4 h-4"></i>
                    </button>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Date <span class="text-red-600">*</span></label>
                <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" required
                       class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs font-medium text-slate-800 focus:border-[#c00000] outline-none">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Previous Debt Balance ($)</label>
                <input type="text" id="prev-balance-input" readonly value="0.00"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-xs font-mono font-bold text-slate-700 outline-none">
            </div>
        </div>

        <!-- Row 2: Transaction Type / Liability Term / Payment Account / Discount Received -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Transaction Type <span class="text-red-600">*</span></label>
                <select name="transaction_type" id="tx-type-select" onchange="recalcBalances()"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-800 focus:border-[#c00000] outline-none cursor-pointer">
                    <option value="Debit">Debit (Pay Debt / Reduce Balance)</option>
                    <option value="Credit">Credit (Add Debt / Increase Balance)</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Liability Term</label>
                <select name="liability_term"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-800 focus:border-[#c00000] outline-none cursor-pointer">
                    <option value="Short Term Liability">Short Term Liability</option>
                    <option value="Long Term Liability">Long Term Liability</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Payment Account</label>
                <select name="payment_account"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-800 focus:border-[#c00000] outline-none cursor-pointer">
                    <option value="Cash & Cash Equivalent">Cash &amp; Cash Equivalent</option>
                    <option value="ZAAD">ZAAD</option>
                    <option value="eDahab">eDahab</option>
                    <option value="Bank Transfer">Bank Transfer</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Discount Received ($)</label>
                <input type="number" step="0.01" min="0" name="discount" id="discount-input" value="0.00" oninput="recalcBalances()"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs font-mono font-bold text-slate-800 focus:border-[#c00000] outline-none">
            </div>
        </div>

        <!-- Row 3: Payment Amount / Remaining Balance -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Payment Amount ($) <span class="text-red-600">*</span></label>
                <input type="number" step="0.01" min="0" name="paid_amount" id="paid-amount-input" value="0.00" required oninput="recalcBalances()"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs font-mono font-bold text-slate-800 focus:border-[#c00000] outline-none">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Remaining Balance ($)</label>
                <input type="text" id="rem-balance-input" readonly value="0.00"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-xs font-mono font-bold text-slate-700 outline-none">
            </div>
        </div>

        <!-- Row 4: Description / Notes -->
        <div>
            <label class="block text-xs font-bold text-slate-700 mb-1.5">Description / Notes</label>
            <textarea name="description" rows="3" placeholder="Enter optional notes, voucher or payment reference"
                      class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs font-medium text-slate-800 focus:border-[#c00000] outline-none resize-y"></textarea>
        </div>

        <!-- Submit Buttons -->
        <div class="flex items-center gap-3 pt-2">
            <button type="submit" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#c00000] hover:bg-red-700 text-white text-xs font-black shadow-sm transition-all active:scale-95 cursor-pointer">
                <i data-lucide="save" class="w-4 h-4"></i>
                <span>Save Liability Payment</span>
            </button>
            <a href="liabilities.php?branch=<?= urlencode($currentBranch) ?>" class="px-5 py-2.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold transition-colors">
                Cancel
            </a>
        </div>
    </form>
</main>

<!-- Quick Add Supplier Modal -->
<div id="quick-supplier-modal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
    <div class="bg-white rounded-2xl max-w-md w-full border border-slate-200 shadow-2xl overflow-hidden">
        <div class="px-5 py-4 bg-[#c00000] text-white flex items-center justify-between">
            <h3 class="text-sm font-black">Quick Add Supplier</h3>
            <button type="button" onclick="closeQuickSupplierModal()" class="text-white/80 hover:text-white cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
        <div class="p-5 space-y-3">
            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Supplier Name *</label>
                <input type="text" id="qs-name" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:border-[#c00000]">
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Phone</label>
                <input type="text" id="qs-phone" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:border-[#c00000]">
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Opening Debt Balance ($)</label>
                <input type="number" step="0.01" min="0" id="qs-balance" value="0.00" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono outline-none focus:border-[#c00000]">
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeQuickSupplierModal()" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold text-slate-600 hover:bg-slate-50 cursor-pointer">Cancel</button>
                <button type="button" onclick="saveQuickSupplier()" class="px-4 py-2 rounded-xl bg-[#c00000] text-white text-xs font-black hover:bg-red-700 cursor-pointer">Save Supplier</button>
            </div>
        </div>
    </div>
</div>

<script src="includes/lazy_list.js?v=2"></script>
<script>
const suppliersList = <?= json_encode($suppliers, JSON_UNESCAPED_UNICODE) ?>;
const availableCash = <?= json_encode($availableCash) ?>;
const preselectId = <?= json_encode($preselectSupplierId) ?>;

const searchInput = document.getElementById('supplier-search-input');
const supIdInput  = document.getElementById('supplier-id-input');
const dropdown    = document.getElementById('supplier-dropdown');
const prevBalEl   = document.getElementById('prev-balance-input');
const remBalEl    = document.getElementById('rem-balance-input');
const paidEl      = document.getElementById('paid-amount-input');
const discEl      = document.getElementById('discount-input');
const txTypeEl    = document.getElementById('tx-type-select');
const projCashEl  = document.getElementById('projected-cash');
const pillTextEl  = document.getElementById('impact-pill-text');

function renderDropdown(filterText = '') {
    const q = filterText.trim().toLowerCase();
    const matches = suppliersList.filter(s => !q || s.name.toLowerCase().includes(q) || (s.phone && s.phone.includes(q)));
    if (matches.length === 0) {
        dropdown.innerHTML = '<div class="px-3.5 py-2.5 text-xs text-slate-400">No matching supplier found. Click + to add.</div>';
    } else {
        dropdown.innerHTML = matches.map(s => {
            const bal = parseFloat(s.balance || 0);
            const balBadge = bal > 0
                ? `<span class="text-red-600 font-mono font-bold">$${bal.toFixed(2)}</span>`
                : `<span class="text-emerald-600 font-mono font-bold">$0.00</span>`;
            return `<button type="button" onclick="selectSupplier(${s.id})" class="w-full text-left px-3.5 py-2.5 hover:bg-slate-50 flex items-center justify-between text-xs cursor-pointer">
                <div>
                    <span class="font-bold text-slate-800 block">${escHtml(s.name)}</span>
                    <span class="text-[10px] text-slate-400">${escHtml(s.phone || 'No phone')}</span>
                </div>
                <div class="text-right">
                    <span class="text-[10px] text-slate-400 block">Debt</span>
                    ${balBadge}
                </div>
            </button>`;
        }).join('');
    }
    dropdown.classList.remove('hidden');
}

function selectSupplier(id) {
    const sup = suppliersList.find(s => Number(s.id) === Number(id));
    if (!sup) return;
    supIdInput.value  = sup.id;
    searchInput.value = sup.name;
    prevBalEl.value   = parseFloat(sup.balance || 0).toFixed(2);
    dropdown.classList.add('hidden');
    recalcBalances();
}

function recalcBalances() {
    const prev = parseFloat(prevBalEl.value || 0);
    const paid = Math.max(0, parseFloat(paidEl.value || 0));
    const disc = Math.max(0, parseFloat(discEl.value || 0));
    const type = txTypeEl.value;

    let rem = 0;
    let projCash = availableCash;
    if (type === 'Debit') {
        rem = Math.max(0, prev - disc - paid);
        projCash = Math.max(0, availableCash - paid);
        pillTextEl.textContent = 'Payment will minimize Liability and Cash Account';
    } else {
        rem = prev + paid;
        projCash = availableCash;
        pillTextEl.textContent = 'Credit entry will increase Supplier Debt Liability';
    }
    remBalEl.value = rem.toFixed(2);
    projCashEl.textContent = '$' + projCash.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

searchInput.addEventListener('focus', () => renderDropdown(searchInput.value));
searchInput.addEventListener('input', () => {
    supIdInput.value = '';
    renderDropdown(searchInput.value);
});
document.addEventListener('click', (e) => {
    if (!e.target.closest('#supplier-search-input') && !e.target.closest('#supplier-dropdown')) {
        dropdown.classList.add('hidden');
    }
});

document.querySelectorAll('form[method="POST"]').forEach((form) => {
    form.addEventListener('submit', () => {
        window.clearLazyListCache('liabilities');
        window.clearLazyListCache('suppliers');
    });
});

if (preselectId > 0) {
    selectSupplier(preselectId);
}

function openQuickSupplierModal() {
    document.getElementById('quick-supplier-modal').classList.remove('hidden');
    document.getElementById('quick-supplier-modal').classList.add('flex');
    document.getElementById('qs-name').focus();
}
function closeQuickSupplierModal() {
    document.getElementById('quick-supplier-modal').classList.add('hidden');
    document.getElementById('quick-supplier-modal').classList.remove('flex');
}
function saveQuickSupplier() {
    const name = document.getElementById('qs-name').value.trim();
    const phone = document.getElementById('qs-phone').value.trim();
    const balance = document.getElementById('qs-balance').value || 0;
    if (!name) { alert('Supplier name is required.'); return; }

    const fd = new FormData();
    fd.append('quick_add_supplier', '1');
    fd.append('s_name', name);
    fd.append('s_phone', phone);
    fd.append('s_balance', balance);

    fetch('add_liability.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success && res.supplier) {
                window.clearLazyListCache('suppliers');
                window.clearLazyListCache('liabilities');
                suppliersList.push(res.supplier);
                selectSupplier(res.supplier.id);
                closeQuickSupplierModal();
                document.getElementById('qs-name').value = '';
                document.getElementById('qs-phone').value = '';
                document.getElementById('qs-balance').value = '0.00';
            } else {
                alert(res.error || 'Could not add supplier.');
            }
        })
        .catch(() => alert('Network error adding supplier.'));
}

function escHtml(str) {
    const d = document.createElement('div');
    d.textContent = str || '';
    return d.innerHTML;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
