<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$successMsg = '';
$errorMsg = '';

// Handle Delete or Edit Supplier
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'delete_supplier') {
        $sId = intval($_POST['supplier_id'] ?? 0);
        if ($sId > 0) {
            $stmt = $pdo->prepare("DELETE FROM suppliers WHERE id = ?");
            $stmt->execute([$sId]);
            $successMsg = "Supplier record deleted successfully.";
        }
    } elseif ($_POST['action'] === 'edit_supplier') {
        $sId = intval($_POST['supplier_id'] ?? 0);
        $name = trim($_POST['supplier_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $balance = floatval($_POST['balance'] ?? 0);

        if ($sId > 0 && !empty($name)) {
            $stmt = $pdo->prepare("UPDATE suppliers SET name = ?, phone = ?, address = ?, balance = ? WHERE id = ?");
            $stmt->execute([$name, $phone, $address, $balance, $sId]);
            $successMsg = "Supplier '$name' updated successfully!";
        } else {
            $errorMsg = "Supplier name is required.";
        }
    }
}

// Search filters
$nameQ = trim($_GET['supplier_name'] ?? '');
$phoneQ = trim($_GET['phone'] ?? '');
$addressQ = trim($_GET['address'] ?? '');
$limit = 80;
$offset = 0;

$where = "WHERE s.deleted_at IS NULL";
if ($nameQ) {
    $where .= " AND s.name LIKE " . $pdo->quote("%$nameQ%");
}
if ($phoneQ) {
    $where .= " AND s.phone LIKE " . $pdo->quote("%$phoneQ%");
}
if ($addressQ) {
    $where .= " AND s.address LIKE " . $pdo->quote("%$addressQ%");
}

$totalRecords = (int) $pdo->query("SELECT COUNT(*) FROM suppliers s $where")->fetchColumn();
$sql = "SELECT s.*, s.current_balance AS balance, "
    . "COALESCE(u.full_name, 'N/A') AS created_user, DATE(s.created_at) AS joined_at "
    . "FROM suppliers s LEFT JOIN users u ON u.id = s.created_by $where "
    . "ORDER BY s.id ASC LIMIT $limit OFFSET $offset";
$suppliers = $pdo->query($sql)->fetchAll();
?>

<main class="space-y-4 animate-fade-in">
    <!-- Header (Image 3) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div>
            <h1 class="text-lg font-black text-red-600 tracking-tight">Supplier Management</h1>
            <p class="text-xs text-slate-500 font-medium">Manage company vendors, suppliers, and debt balances</p>
        </div>
        <a href="add_supplier.php" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs shadow-md transition-all active:scale-95 cursor-pointer">
            <i data-lucide="plus" class="w-4 h-4"></i>
            <span>Add Supplier</span>
        </a>
    </div>

    <!-- Feedback Alerts -->
    <?php if ($successMsg): ?>
        <div class="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-xs font-bold flex items-center justify-between shadow-xs">
            <span class="flex items-center gap-2">
                <i data-lucide="check-circle" class="w-4 h-4 text-emerald-600"></i>
                <?= htmlspecialchars($successMsg) ?>
            </span>
            <button type="button" onclick="this.parentElement.remove()" class="text-emerald-700 hover:text-emerald-950 font-black cursor-pointer">✕</button>
        </div>
    <?php endif; ?>

    <?php if ($errorMsg): ?>
        <div class="p-3.5 rounded-2xl bg-red-50 border border-red-200 text-red-900 text-xs font-bold flex items-center justify-between shadow-xs">
            <span class="flex items-center gap-2">
                <i data-lucide="alert-circle" class="w-4 h-4 text-red-600"></i>
                <?= htmlspecialchars($errorMsg) ?>
            </span>
            <button type="button" onclick="this.parentElement.remove()" class="text-red-700 hover:text-red-950 font-black cursor-pointer">✕</button>
        </div>
    <?php endif; ?>

    <!-- Filter Bar Card (Image 3) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs">
        <form method="GET" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
            <!-- Supplier Name -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Supplier Name</label>
                <input type="text" name="supplier_name" value="<?= htmlspecialchars($nameQ) ?>" placeholder="Search Supplier Name" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
            </div>

            <!-- Phone Number -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Phone Number</label>
                <input type="text" name="phone" value="<?= htmlspecialchars($phoneQ) ?>" placeholder="Search Phone" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
            </div>

            <!-- Address -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Address</label>
                <input type="text" name="address" value="<?= htmlspecialchars($addressQ) ?>" placeholder="Search Address" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
            </div>

            <!-- Filter & Reset Buttons -->
            <div class="flex items-center gap-2">
                <button type="submit" class="flex-1 px-5 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs shadow-md transition-colors cursor-pointer">
                    Filter
                </button>
                <a href="suppliers.php" class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs transition-colors">
                    Reset
                </a>
            </div>
        </form>
    </div>

    <!-- Suppliers Table (Image 3) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-3 border-b border-slate-100 flex items-center justify-between text-xs">
            <span class="text-slate-600 font-medium">Records load in chunks of 80</span>
            <div class="flex items-center gap-1.5">
                <span class="text-slate-500 font-bold text-xs">Search:</span>
                <input type="text" id="supplier-table-search" onkeyup="filterSupplierTable(this.value)" class="px-3 py-1 rounded-xl border border-slate-200 text-xs outline-none">
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-red-600 text-white font-black text-[11px] tracking-tight uppercase">
                    <tr>
                        <th class="py-3 px-4"># ⇅</th>
                        <th class="py-3 px-4">Supplier Name ⇅</th>
                        <th class="py-3 px-4">Phone ⇅</th>
                        <th class="py-3 px-4">Address ⇅</th>
                        <th class="py-3 px-4 text-right">Balance ⇅</th>
                        <th class="py-3 px-4 text-center">Created User ⇅</th>
                        <th class="py-3 px-4 text-center">Joined At ⇅</th>
                        <th class="py-3 px-4 text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="suppliers-tbody" class="divide-y divide-slate-100">
                    <?php if (empty($suppliers)): ?>
                    <tr>
                        <td colspan="8" class="py-12 text-center text-slate-400 font-medium">
                            No supplier records found.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($suppliers as $s): 
                        $balance = floatval($s['balance']);
                        $sJson = htmlspecialchars(json_encode([
                            'id' => $s['id'],
                            'name' => $s['name'],
                            'phone' => $s['phone'],
                            'address' => $s['address'],
                            'balance' => $balance,
                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                    ?>
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="py-3 px-4 font-mono font-black text-red-600">#<?= $s['id'] ?></td>
                        <td class="py-3 px-4 font-black text-slate-900 uppercase"><?= htmlspecialchars($s['name']) ?></td>
                        <td class="py-3 px-4 font-mono text-slate-700 font-semibold"><?= htmlspecialchars($s['phone'] ?: '-') ?></td>
                        <td class="py-3 px-4 font-bold text-slate-600 uppercase"><?= htmlspecialchars($s['address'] ?: 'BOORAMA') ?></td>
                        <td class="py-3 px-4 text-right font-mono font-black <?= $balance > 0 ? 'text-red-600' : 'text-emerald-600' ?>">
                            $<?= number_format($balance, 2) ?>
                        </td>
                        <td class="py-3 px-4 text-center text-slate-600">
                            <span class="inline-flex items-center gap-1 text-[11px] font-medium">
                                <i data-lucide="user" class="w-3 h-3 text-blue-500"></i>
                                <span><?= htmlspecialchars($s['created_user'] ?: 'N/A') ?></span>
                            </span>
                        </td>
                        <td class="py-3 px-4 text-center font-mono text-slate-500 text-[11px]">
                            <?= htmlspecialchars($s['joined_at'] ?: '2026-02-21') ?>
                        </td>
                        <!-- Actions (Edit, Delete) -->
                        <td class="py-3 px-4 text-center">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" data-supplier-action="edit" data-supplier="<?= $sJson ?>" class="px-2.5 py-1 rounded-md bg-red-600 hover:bg-red-700 text-white font-bold text-[11px] shadow-xs transition-colors cursor-pointer">
                                    Edit
                                </button>
                                <button type="button" data-supplier-action="delete" data-id="<?= (int) $s['id'] ?>" data-name="<?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?>" class="px-2.5 py-1 rounded-md border border-red-200 text-red-600 hover:bg-red-50 font-bold text-[11px] transition-colors cursor-pointer">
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

        <div class="p-3.5 bg-slate-50 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-slate-600 font-medium">
            <span id="suppliers-list-info" aria-live="polite"></span>
            <button id="suppliers-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-red-600 text-white font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </div>
</main>

<!-- Edit Supplier Modal -->
<div id="edit-supplier-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
    <div class="bg-white rounded-2xl max-w-lg w-full border border-slate-200 shadow-2xl overflow-hidden flex flex-col animate-scale-in">
        <div class="bg-red-600 text-white px-5 py-3.5 flex items-center justify-between">
            <h3 class="text-sm font-black text-white">Edit Supplier Details</h3>
            <button type="button" onclick="closeEditSupplierModal()" class="w-7 h-7 rounded-lg text-white/80 hover:text-white hover:bg-white/10 flex items-center justify-center cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>

        <form method="POST" id="edit-supplier-form" class="p-5 space-y-4 text-xs">
            <input type="hidden" name="action" value="edit_supplier">
            <input type="hidden" name="supplier_id" id="edit-sup-id">

            <div>
                <label class="block font-bold text-slate-700 mb-1">Supplier Name *</label>
                <input type="text" name="supplier_name" id="edit-sup-name" required class="w-full px-3 py-2 rounded-xl border border-slate-200 font-bold text-slate-900 outline-none focus:border-red-600">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Phone Number</label>
                    <input type="text" name="phone" id="edit-sup-phone" class="w-full px-3 py-2 rounded-xl border border-slate-200 font-medium outline-none focus:border-red-600">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Opening Debt Balance ($)</label>
                    <input type="number" step="0.01" name="balance" id="edit-sup-balance" class="w-full px-3 py-2 rounded-xl border border-slate-200 font-bold text-red-600 outline-none focus:border-red-600">
                </div>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Address / Location</label>
                <input type="text" name="address" id="edit-sup-address" class="w-full px-3 py-2 rounded-xl border border-slate-200 font-medium outline-none focus:border-red-600">
            </div>

            <div class="pt-3 border-t border-slate-100 flex items-center justify-end gap-2">
                <button type="button" onclick="closeEditSupplierModal()" class="px-4 py-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-600 font-bold cursor-pointer">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-black shadow-md transition-colors cursor-pointer">
                    Save Changes
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Hidden Delete Form -->
<form id="delete-sup-form" method="POST" class="hidden">
    <input type="hidden" name="action" value="delete_supplier">
    <input type="hidden" name="supplier_id" id="delete-sup-id">
</form>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function openEditSupplierModal(s) {
    document.getElementById('edit-sup-id').value = s.id;
    document.getElementById('edit-sup-name').value = s.name;
    document.getElementById('edit-sup-phone').value = s.phone || '';
    document.getElementById('edit-sup-address').value = s.address || 'BOORAMA';
    document.getElementById('edit-sup-balance').value = s.balance.toFixed(2);
    document.getElementById('edit-supplier-modal').classList.remove('hidden');
}

function closeEditSupplierModal() {
    document.getElementById('edit-supplier-modal').classList.add('hidden');
}

function confirmDeleteSupplier(id, name) {
    if (confirm(`Are you sure you want to delete supplier "${name}"?`)) {
        clearSupplierListCache();
        document.getElementById('delete-sup-id').value = id;
        document.getElementById('delete-sup-form').submit();
    }
}

function escapeSupplierValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderSupplierRow(supplier) {
    const balance = Number(supplier.balance || supplier.current_balance || 0);
    const data = Object.assign({}, supplier, { balance });
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50 transition-colors';
    row.innerHTML = `
        <td class="py-3 px-4 font-mono font-black text-red-600">#${Number(supplier.id)}</td>
        <td class="py-3 px-4 font-black text-slate-900 uppercase">${escapeSupplierValue(supplier.name)}</td>
        <td class="py-3 px-4 font-mono text-slate-700 font-semibold">${escapeSupplierValue(supplier.phone || '-')}</td>
        <td class="py-3 px-4 font-bold text-slate-600 uppercase">${escapeSupplierValue(supplier.address || 'BOORAMA')}</td>
        <td class="py-3 px-4 text-right font-mono font-black ${balance > 0 ? 'text-red-600' : 'text-emerald-600'}">$${balance.toFixed(2)}</td>
        <td class="py-3 px-4 text-center text-slate-600">${escapeSupplierValue(supplier.created_user || 'N/A')}</td>
        <td class="py-3 px-4 text-center font-mono text-slate-500 text-[11px]">${escapeSupplierValue(supplier.joined_at || '2026-02-21')}</td>
        <td class="py-3 px-4 text-center">
            <div class="inline-flex items-center gap-1.5">
                <button type="button" data-supplier-action="edit" data-supplier="${escapeSupplierValue(JSON.stringify(data))}" class="px-2.5 py-1 rounded-md bg-red-600 hover:bg-red-700 text-white font-bold text-[11px]">Edit</button>
                <button type="button" data-supplier-action="delete" data-id="${Number(supplier.id)}" data-name="${escapeSupplierValue(supplier.name)}" class="px-2.5 py-1 rounded-md border border-red-200 text-red-600 hover:bg-red-50 font-bold text-[11px]">Delete</button>
            </div>
        </td>`;
    return row;
}

function clearSupplierListCache() {
    window.clearLazyListCache('suppliers');
}

document.getElementById('suppliers-tbody')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-supplier-action]');
    if (!button) return;
    if (button.dataset.supplierAction === 'edit') {
        openEditSupplierModal(JSON.parse(button.dataset.supplier));
    } else {
        confirmDeleteSupplier(Number(button.dataset.id), button.dataset.name);
    }
});

document.getElementById('edit-supplier-form')?.addEventListener('submit', clearSupplierListCache);

function filterSupplierTable(val) {
    const q = val.toLowerCase();
    const rows = document.querySelectorAll('#suppliers-tbody tr');
    rows.forEach(r => {
        const text = r.textContent.toLowerCase();
        r.style.display = text.includes(q) ? '' : 'none';
    });
}

window.initLazyList({
    endpoint: 'api/list_suppliers.php',
    cacheNamespace: 'suppliers',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'suppliers-tbody',
    infoId: 'suppliers-list-info',
    buttonId: 'suppliers-load-more',
    initialCount: <?= count($suppliers) ?>,
    total: <?= $totalRecords ?>,
    hasMore: <?= $totalRecords > count($suppliers) ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'supplier_name' => $nameQ,
        'phone' => $phoneQ,
        'address' => $addressQ,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderSupplierRow,
    onRows: () => filterSupplierTable(document.getElementById('supplier-table-search').value),
    onError: (error) => alert(`Could not load more suppliers: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
