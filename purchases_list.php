<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$successMsg = '';
$errorMsg = '';

// Handle Delete Purchase
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'delete_purchase') {
        $pId = intval($_POST['purchase_id'] ?? 0);
        if ($pId > 0) {
            $stmt = $pdo->prepare("DELETE FROM purchases WHERE id = ?");
            $stmt->execute([$pId]);
            $successMsg = "Purchase transaction deleted successfully.";
        }
    }
}

// Search and filter parameters
$getString = static function (string $key, string $default = ''): string {
    return isset($_GET[$key]) && is_string($_GET[$key]) ? trim($_GET[$key]) : $default;
};
$supplierQ = $getString('supplier');
$phoneQ = $getString('phone');
$typeQ = $getString('type', 'All');
$methodQ = $getString('method', 'All');
$startDate = $getString('start_date');
$endDate = $getString('end_date');
$quickSearch = $getString('q');

$purchaseTypeExpression = "CASE "
    . "WHEN p.paid_amount > 0 AND p.balance_amount > 0 THEN 'Cash & Credit' "
    . "WHEN p.paid_amount > 0 THEN 'Cash' ELSE 'Credit' END";
$fromSql = 'FROM purchases p '
    . 'LEFT JOIN suppliers s ON s.id = p.supplier_id '
    . 'LEFT JOIN users creator ON creator.id = p.created_by';
$where = 'WHERE 1 = 1';
$queryParams = [];

if ($supplierQ !== '') {
    $where .= ' AND s.name LIKE ?';
    $queryParams[] = '%' . $supplierQ . '%';
}
if ($phoneQ !== '') {
    $where .= ' AND s.phone LIKE ?';
    $queryParams[] = '%' . $phoneQ . '%';
}
if ($typeQ !== 'All' && $typeQ !== '') {
    $where .= ' AND ' . $purchaseTypeExpression . ' = ?';
    $queryParams[] = $typeQ;
}
if ($methodQ !== 'All' && $methodQ !== '') {
    $paymentMethodCodes = [
        'ZAAD' => 'zaad',
        'e-Dahab' => 'edahab',
        'Cash On Hand' => 'cash',
        'Bank Transfer' => 'bank',
    ];
    $where .= " AND EXISTS (SELECT 1 FROM supplier_payments payment_filter "
        . 'JOIN payment_methods method_filter ON method_filter.id = payment_filter.payment_method_id '
        . "WHERE payment_filter.purchase_id = p.id AND payment_filter.purpose = 'purchase' "
        . "AND payment_filter.status = 'posted' AND method_filter.code = ?)";
    $queryParams[] = $paymentMethodCodes[$methodQ] ?? $methodQ;
}
if ($startDate !== '') {
    $where .= ' AND p.purchase_date >= ?';
    $queryParams[] = $startDate;
}
if ($endDate !== '') {
    $where .= ' AND p.purchase_date <= ?';
    $queryParams[] = $endDate;
}
if ($quickSearch !== '') {
    $searchTerm = '%' . $quickSearch . '%';
    $where .= " AND (COALESCE(p.purchase_no, CONCAT('#', p.id)) LIKE ? "
        . "OR COALESCE(s.name, 'INVENTORY STORE') LIKE ? OR COALESCE(s.phone, 'N/A') LIKE ? "
        . 'OR ' . $purchaseTypeExpression . ' LIKE ? '
        . 'OR CAST(p.subtotal AS CHAR) LIKE ? OR CAST(p.discount_amount AS CHAR) LIKE ? '
        . 'OR CAST(p.net_total AS CHAR) LIKE ? OR CAST(p.additional_cost AS CHAR) LIKE ? '
        . 'OR CAST(p.paid_amount AS CHAR) LIKE ? OR CAST(p.balance_amount AS CHAR) LIKE ? '
        . 'OR COALESCE(return_summary.returned_qty, 0) LIKE ? '
        . 'OR COALESCE(return_summary.return_value, 0) LIKE ? '
        . "OR COALESCE(payment_summary.payment_method, '—') LIKE ? "
        . 'OR p.purchase_date LIKE ? OR creator.full_name LIKE ?)';
    array_push(
        $queryParams,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm
    );
}

$paymentMethodLabelSql = "CASE method_summary.code "
    . "WHEN 'zaad' THEN 'ZAAD' WHEN 'edahab' THEN 'e-Dahab' "
    . "WHEN 'cash' THEN 'Cash On Hand' WHEN 'bank' THEN 'Bank Transfer' "
    . "WHEN 'trade_in' THEN 'Trade-in Credit' ELSE method_summary.name END";
$paymentSummarySql = 'LEFT JOIN ('
    . 'SELECT payment.purchase_id, GROUP_CONCAT(DISTINCT ' . $paymentMethodLabelSql
    . " ORDER BY method_summary.code SEPARATOR ', ') AS payment_method "
    . 'FROM supplier_payments payment '
    . 'JOIN payment_methods method_summary ON method_summary.id = payment.payment_method_id '
    . "WHERE payment.purpose = 'purchase' AND payment.status = 'posted' "
    . 'GROUP BY payment.purchase_id'
    . ') payment_summary ON payment_summary.purchase_id = p.id';
$returnSummarySql = 'LEFT JOIN ('
    . 'SELECT pr.purchase_id, SUM(pr.total_amount) AS return_value, '
    . 'SUM(COALESCE(return_items.returned_qty, 0)) AS returned_qty '
    . 'FROM purchase_returns pr '
    . 'LEFT JOIN (SELECT return_id, SUM(qty) AS returned_qty '
    . 'FROM purchase_return_items GROUP BY return_id) return_items '
    . 'ON return_items.return_id = pr.id '
    . "WHERE pr.status = 'completed' AND pr.purchase_id IS NOT NULL "
    . 'GROUP BY pr.purchase_id'
    . ') return_summary ON return_summary.purchase_id = p.id';
$selectSql = 'SELECT p.*, '
    . "COALESCE(s.name, 'INVENTORY STORE') AS supplier_name, "
    . "COALESCE(s.phone, 'N/A') AS phone, "
    . $purchaseTypeExpression . ' AS type, '
    . 'p.discount_amount AS discount, p.net_total AS net_price, '
    . 'p.additional_cost AS additionals, p.balance_amount AS balance, '
    . 'COALESCE(return_summary.returned_qty, 0) AS returned_qty, '
    . 'COALESCE(return_summary.return_value, 0) AS return_value, '
    . "COALESCE(payment_summary.payment_method, '—') AS payment_method, "
    . "COALESCE(creator.full_name, 'N/A') AS created_user "
    . $fromSql . ' ' . $paymentSummarySql . ' ' . $returnSummarySql . ' ' . $where;
$purchasesStatement = $pdo->prepare($selectSql . ' ORDER BY p.id DESC LIMIT 80');
$purchasesStatement->execute($queryParams);
$purchases = $purchasesStatement->fetchAll(PDO::FETCH_ASSOC);

$countStatement = $pdo->prepare(
    'SELECT COUNT(*) ' . $fromSql . ' ' . $paymentSummarySql . ' ' . $returnSummarySql . ' ' . $where
);
$countStatement->execute($queryParams);
$totalRecords = (int) $countStatement->fetchColumn();

// Load receipt details only for the initially visible purchase chunk.
$allPurchaseItems = [];
$purchaseIds = array_map(static fn(array $purchase): int => (int) $purchase['id'], $purchases);
if ($purchaseIds !== []) {
    $placeholders = implode(',', array_fill(0, count($purchaseIds), '?'));
    $itemsStatement = $pdo->prepare(
    'SELECT pi.purchase_id, p.name AS product_name, pi.qty, pi.unit_cost, pi.line_total '
        . 'FROM purchase_items pi LEFT JOIN products p ON p.id = pi.product_id '
        . "WHERE pi.purchase_id IN ({$placeholders}) ORDER BY pi.id ASC"
    );
    $itemsStatement->execute($purchaseIds);
    $piRows = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);
} else {
    $piRows = [];
}
foreach ($piRows as $pi) {
    $allPurchaseItems[$pi['purchase_id']][] = [
        'name'  => ($pi['product_name'] ?? '') ?: 'N/A',
        'qty'   => floatval($pi['qty']),
        'cost'  => floatval($pi['unit_cost'] ?? 0),
        'total' => floatval($pi['line_total'] ?? 0)
    ];
}
?>

<main class="space-y-4 animate-fade-in">
    <!-- Header (Image 5) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
        <div>
            <h1 class="text-lg font-black text-slate-900 tracking-tight">Purchases Payment Transactions</h1>
            <p class="text-xs text-slate-500 font-medium">Manage and monitor purchase transaction records and supplier payments</p>
        </div>
        <a href="create_purchase.php" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs shadow-md transition-all active:scale-95 cursor-pointer">
            <i data-lucide="plus" class="w-4 h-4"></i>
            <span>New Purchase</span>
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

    <!-- Filter Form Card (Image 5) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-xs">
        <form method="GET" class="space-y-3">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <!-- Supplier Name -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Supplier Name</label>
                    <input type="text" name="supplier" value="<?= htmlspecialchars($supplierQ) ?>" placeholder="Search Supplier" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
                </div>

                <!-- Phone Number -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Phone Number</label>
                    <input type="text" name="phone" value="<?= htmlspecialchars($phoneQ) ?>" placeholder="Search Phone" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none focus:border-red-600">
                </div>

                <!-- Type -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Type</label>
                    <select name="type" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 outline-none bg-white">
                        <option value="All" <?= $typeQ === 'All' ? 'selected' : '' ?>>All Types</option>
                        <option value="Cash" <?= $typeQ === 'Cash' ? 'selected' : '' ?>>Cash</option>
                        <option value="Credit" <?= $typeQ === 'Credit' ? 'selected' : '' ?>>Credit</option>
                        <option value="Cash & Credit" <?= $typeQ === 'Cash & Credit' ? 'selected' : '' ?>>Cash &amp; Credit</option>
                    </select>
                </div>

                <!-- Payment Method -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Payment Method</label>
                    <select name="method" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 outline-none bg-white">
                        <option value="All" <?= $methodQ === 'All' ? 'selected' : '' ?>>All Methods</option>
                        <option value="ZAAD" <?= $methodQ === 'ZAAD' ? 'selected' : '' ?>>ZAAD</option>
                        <option value="e-Dahab" <?= $methodQ === 'e-Dahab' ? 'selected' : '' ?>>e-Dahab</option>
                        <option value="Cash On Hand" <?= $methodQ === 'Cash On Hand' ? 'selected' : '' ?>>Cash On Hand</option>
                        <option value="Bank Transfer" <?= $methodQ === 'Bank Transfer' ? 'selected' : '' ?>>Bank Transfer</option>
                    </select>
                </div>

                <!-- Start Date -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Start Date</label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
                <!-- End Date -->
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">End Date</label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="w-full px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-medium outline-none">
                </div>

                <!-- Filter & Reset Buttons -->
                <div class="flex items-center gap-2">
                    <button type="submit" class="px-5 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs shadow-md transition-colors cursor-pointer">
                        Filter
                    </button>
                    <a href="purchases_list.php" class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs transition-colors">
                        Reset
                    </a>
                </div>
            </div>
        </form>
    </div>

    <!-- Purchases Table (Image 5) -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-3 border-b border-slate-100 flex items-center justify-between text-xs">
            <span class="text-slate-600 font-medium">Records load in chunks of 80</span>
            <div class="flex items-center gap-1.5">
                <span class="text-slate-500 font-bold text-xs">Search:</span>
                <input type="text" id="table-filter-input" value="<?= htmlspecialchars($quickSearch, ENT_QUOTES, 'UTF-8') ?>"
                    oninput="filterTable(this.value)" class="px-3 py-1 rounded-xl border border-slate-200 text-xs outline-none">
            </div>
        </div>

        <div class="overflow-x-auto">
            <table id="purchases-table" class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-red-600 text-white font-black text-[11px] tracking-tight">
                    <tr>
                        <th class="py-3 px-3"># ⇅</th>
                        <th class="py-3 px-3">Supplier ⇅</th>
                        <th class="py-3 px-3">Phone ⇅</th>
                        <th class="py-3 px-3">Type ⇅</th>
                        <th class="py-3 px-3 text-right">Sub Total ⇅</th>
                        <th class="py-3 px-3 text-right">Discount ⇅</th>
                        <th class="py-3 px-3 text-right">Net Price ⇅</th>
                        <th class="py-3 px-3 text-right">Additionals ⇅</th>
                        <th class="py-3 px-3 text-right">Paid Amount ⇅</th>
                        <th class="py-3 px-3 text-right">Balance ⇅</th>
                        <th class="py-3 px-3 text-right">Returns (Qty / Value) ⇅</th>
                        <th class="py-3 px-3 text-center">Paid Date ⇅</th>
                        <th class="py-3 px-3 text-center">Method ⇅</th>
                        <th class="py-3 px-3 text-center">Created User ⇅</th>
                        <th class="py-3 px-3 text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="purchases-tbody" class="divide-y divide-slate-100">
                    <?php if (empty($purchases)): ?>
                    <tr>
                        <td colspan="15" class="py-12 text-center text-slate-400 font-medium">
                            No purchase transaction records found.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($purchases as $p): 
                        $purchaseNo = !empty($p['purchase_no']) ? $p['purchase_no'] : '#' . $p['id'];
                        $supplierName = (string) ($p['supplier_name'] ?? 'INVENTORY STORE');
                        $supplierPhone = (string) ($p['phone'] ?? 'N/A');
                        $pData = [
                            'id'            => $p['id'],
                            'purchase_no'   => $purchaseNo,
                            'supplier_name' => $supplierName,
                            'phone'         => $supplierPhone,
                            'purchase_date' => $p['purchase_date'] ?? date('Y-m-d'),
                            'subtotal'      => floatval($p['subtotal'] ?? 0),
                            'discount'      => floatval($p['discount'] ?? 0),
                            'net_price'     => floatval($p['net_price'] ?? 0),
                            'additionals'   => floatval($p['additionals'] ?? 0),
                            'paid_amount'   => floatval($p['paid_amount'] ?? 0),
                            'balance'       => floatval($p['balance'] ?? 0),
                            'items'         => $allPurchaseItems[$p['id']] ?? []
                        ];
                        $pJson = htmlspecialchars(json_encode($pData, JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                    ?>
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="py-3 px-3 font-mono font-black text-slate-900"><?= htmlspecialchars($purchaseNo) ?></td>
                        <td class="py-3 px-3 font-black text-slate-900 uppercase"><?= htmlspecialchars($supplierName) ?></td>
                        <td class="py-3 px-3 font-mono text-slate-600 font-medium"><?= htmlspecialchars($supplierPhone) ?></td>
                        <td class="py-3 px-3">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-red-50 text-red-700 border border-red-200">
                                <?= htmlspecialchars($p['type']) ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-right font-black text-slate-900 font-mono">$<?= number_format($p['subtotal'], 2) ?></td>
                        <td class="py-3 px-3 text-right text-slate-400 font-mono">$<?= number_format($p['discount'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-black text-slate-900 font-mono">$<?= number_format($p['net_price'], 2) ?></td>
                        <td class="py-3 px-3 text-right text-slate-400 font-mono">$<?= number_format($p['additionals'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-black text-red-600 font-mono">$<?= number_format($p['paid_amount'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-black text-red-600 font-mono">$<?= number_format($p['balance'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-mono">
                            <?php if ((float) $p['returned_qty'] > 0): ?>
                                <span class="font-bold text-amber-700"><?= number_format((float) $p['returned_qty'], 3) ?> qty</span>
                                <span class="block text-slate-600">$<?= number_format((float) $p['return_value'], 2) ?></span>
                            <?php else: ?>
                                <span class="text-slate-400">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-3 text-center text-slate-600 font-mono text-[11px]"><?= htmlspecialchars($p['purchase_date']) ?></td>
                        <td class="py-3 px-3 text-center font-bold text-slate-700"><?= htmlspecialchars($p['payment_method']) ?></td>
                        <td class="py-3 px-3 text-center text-slate-600 font-medium">
                            <span class="inline-flex items-center gap-1 text-[11px]">
                                <i data-lucide="user" class="w-3 h-3 text-blue-500"></i>
                                <span><?= htmlspecialchars($p['created_user']) ?></span>
                            </span>
                        </td>
                        <!-- Actions (Image 5: Edit, Return, Print, Delete) -->
                        <td class="py-3 px-3 text-center">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="create_purchase.php?edit_id=<?= $p['id'] ?>" class="px-2 py-1 rounded-md bg-blue-600 hover:bg-blue-700 text-white text-[11px] font-bold shadow-xs transition-colors flex items-center gap-1">
                                    <i data-lucide="edit" class="w-3 h-3"></i>
                                    <span>Edit</span>
                                </a>
                                <a href="create_purchase_return.php?purchase_id=<?= $p['id'] ?>" class="px-2 py-1 rounded-md bg-amber-500 hover:bg-amber-600 text-white text-[11px] font-bold shadow-xs transition-colors flex items-center gap-1">
                                    <i data-lucide="rotate-ccw" class="w-3 h-3"></i>
                                    <span>Return</span>
                                </a>
                                <button type="button" onclick='openPurchaseReceipt(<?= $pJson ?>)' class="px-2 py-1 rounded-md bg-red-600 hover:bg-red-700 text-white text-[11px] font-bold shadow-xs transition-colors flex items-center gap-1 cursor-pointer" title="Print Purchases Receipt">
                                    <i data-lucide="printer" class="w-3 h-3"></i>
                                    <span>Print</span>
                                </button>
                                <button type="button" onclick="confirmDeletePurchase(<?= $p['id'] ?>)" class="px-2 py-1 rounded-md border border-slate-300 hover:bg-red-50 hover:text-red-600 text-slate-600 text-[11px] font-bold transition-colors cursor-pointer">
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

        <!-- Pagination Bar (Image 5) -->
        <div class="p-3.5 bg-slate-50 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-slate-600 font-medium">
            <span id="purchases-list-info" aria-live="polite"></span>
            <button id="purchases-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </div>
</main>

<!-- Delete Form -->
<form id="delete-purchase-form" method="POST" class="hidden">
    <input type="hidden" name="action" value="delete_purchase">
    <input type="hidden" name="purchase_id" id="delete-p-id">
</form>

<!-- ═══════════════════════════════════════════════════════════════════════════
     PURCHASES RECEIPT MODAL & PRINT CONTAINER (Exact match to Screenshot 2)
     ═══════════════════════════════════════════════════════════════════════════ -->
<div id="purchase-receipt-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs no-print">
    <div class="bg-white rounded-2xl shadow-2xl max-w-2xl w-full max-h-[90vh] overflow-y-auto animate-scale-in">
        <!-- Top Action Bar (Buttons to Print or Close) -->
        <div class="p-3 bg-slate-100 border-b border-slate-200 flex items-center justify-between no-print">
            <span class="text-xs font-bold text-slate-700 flex items-center gap-1.5">
                <i data-lucide="receipt" class="w-4 h-4 text-red-600"></i> Purchases Receipt Preview
            </span>
            <div class="flex items-center gap-2">
                <button type="button" onclick="printReceiptNow()" class="px-4 py-1.5 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-black shadow-xs transition-colors flex items-center gap-1.5 cursor-pointer">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print Receipt</span>
                </button>
                <button type="button" onclick="closePurchaseReceipt()" class="px-3 py-1.5 rounded-xl border border-slate-300 hover:bg-slate-200 text-slate-700 text-xs font-bold transition-colors cursor-pointer">
                    Close
                </button>
            </div>
        </div>

        <!-- Printable Receipt Body (Exact match to Screenshot 2) -->
        <div id="purchase-receipt-sheet" class="p-8 bg-white text-slate-900 font-sans space-y-4">
            <!-- Header -->
            <div class="flex items-start justify-between">
                <div class="flex items-start gap-3">
                    <img src="assets/images/amaani-logo.jpg" alt="Amaani Electronics" class="h-12 w-auto object-contain shrink-0">
                    <div>
                        <h1 class="text-base font-black text-[#c00000] uppercase tracking-wide">AMAANI ELECTRONICS</h1>
                        <p class="text-[11px] text-slate-600 font-medium">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
                        <p class="text-[10px] text-slate-400">Sisibta, Borama, Somaliland</p>
                        <p class="text-[10px] text-slate-400">Tel: 634547497 / 0634515815 | Zaad: 509900 | eDahab: 721118</p>
                    </div>
                </div>

                <div class="text-right">
                    <h2 class="text-xl font-black text-slate-900 uppercase tracking-wider">INVOICE</h2>
                    <div class="text-xs text-slate-700 font-black" id="pr-invoice-num">#4</div>
                    <div class="text-[11px] text-slate-500 mt-1">Date: <span id="pr-invoice-date" class="font-bold text-slate-800">2026-11-17</span></div>
                </div>
            </div>

            <!-- Title Bar enclosed by double border lines -->
            <div class="border-t-2 border-b-2 border-slate-400 py-1 text-center font-black tracking-widest text-xs uppercase text-slate-900">
                PURCHASES RECEIPT
            </div>

            <!-- Info Box: Invoice To & Phone No -->
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs space-y-0.5">
                <div><span class="font-bold text-slate-700">Invoice To :</span> <span id="pr-supplier-name" class="font-black text-slate-900 uppercase">INVENTORY STORE</span></div>
                <div><span class="font-bold text-slate-700">Phone No :</span> <span id="pr-supplier-phone" class="font-mono text-slate-800">0634531454</span></div>
            </div>

            <!-- Table with dark header -->
            <table class="w-full text-left text-xs border border-slate-200">
                <thead class="bg-[#2f3237] text-white uppercase font-black text-[10px]">
                    <tr>
                        <th class="py-2.5 px-3">ITEM DESCRIPTION</th>
                        <th class="py-2.5 px-3 text-center w-24">QTY</th>
                        <th class="py-2.5 px-3 text-right w-28">UNIT COST</th>
                        <th class="py-2.5 px-3 text-right w-28">TOTAL COST</th>
                    </tr>
                </thead>
                <tbody id="pr-items-tbody" class="divide-y divide-slate-200 font-medium text-slate-800">
                    <!-- Populated dynamically -->
                </tbody>
            </table>

            <!-- Totals Summary -->
            <div class="flex justify-end pt-2">
                <div class="w-64 space-y-1 text-xs">
                    <div class="flex justify-between text-slate-600"><span>Sub Total:</span><span id="pr-subtotal" class="font-bold text-slate-900 font-mono">$0.00</span></div>
                    <div class="flex justify-between text-slate-600"><span>Discount:</span><span id="pr-discount" class="font-bold text-amber-600 font-mono">-$0.00</span></div>
                    <div class="flex justify-between items-center bg-[#2f3237] text-white px-2.5 py-1.5 rounded-lg font-black text-xs"><span>Total Cost:</span><span id="pr-total" class="font-mono">$0.00</span></div>
                    <div class="flex justify-between text-emerald-600 font-bold"><span>Paid Amount:</span><span id="pr-paid" class="font-mono">$0.00</span></div>
                    <div class="flex justify-between text-red-600 font-black"><span>Balance Due:</span><span id="pr-balance" class="font-mono">$0.00</span></div>
                </div>
            </div>

            <!-- Signatures -->
            <div class="flex items-center justify-between pt-10 border-t border-slate-200 text-center">
                <div class="w-48">
                    <div class="border-t border-slate-400 pt-1 text-[10px] uppercase font-bold text-slate-500">SUPPLIER SIGNATURE</div>
                </div>
                <div class="w-48">
                    <div class="border-t border-slate-400 pt-1 text-[10px] uppercase font-bold text-slate-500">AUTHORIZED SIGNATURE</div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
@media print {
    body {
        background: #fff !important;
    }
    aside, header, #main-sidebar, nav, .no-print, main {
        display: none !important;
    }
    #purchase-receipt-modal, #purchase-receipt-sheet, #purchase-receipt-sheet * {
        visibility: visible !important;
        display: block !important;
    }
    #purchase-receipt-sheet table {
        display: table !important;
        width: 100% !important;
    }
    #purchase-receipt-sheet thead {
        display: table-header-group !important;
    }
    #purchase-receipt-sheet tbody {
        display: table-row-group !important;
    }
    #purchase-receipt-sheet tr {
        display: table-row !important;
    }
    #purchase-receipt-sheet th, #purchase-receipt-sheet td {
        display: table-cell !important;
    }
    #purchase-receipt-sheet .flex {
        display: flex !important;
    }
    #purchase-receipt-modal {
        position: absolute !important;
        left: 0 !important;
        top: 0 !important;
        width: 100% !important;
        background: transparent !important;
        padding: 0 !important;
        overflow: visible !important;
    }
    #purchase-receipt-sheet {
        padding: 10mm !important;
        box-shadow: none !important;
        border: none !important;
        max-width: 100% !important;
    }
    @page {
        size: A4 portrait;
        margin: 10mm;
    }
}
</style>

<script src="includes/lazy_list.js?v=2"></script>
<script>
let purchasesLoader = null;
let purchasesSearchTimer = null;

function confirmDeletePurchase(id) {
    if (confirm('Are you sure you want to delete this purchase transaction?')) {
        document.getElementById('delete-p-id').value = id;
        document.getElementById('delete-purchase-form').submit();
    }
}

function filterTable(val) {
    clearTimeout(purchasesSearchTimer);
    purchasesSearchTimer = setTimeout(() => {
        if (!purchasesLoader) return;
        purchasesLoader.reset({ ...purchaseListParams, q: val.trim() });
    }, 250);
}

function purchaseListEscape(value) {
    return String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function purchaseMoney(value) {
    return Number(value || 0).toFixed(2);
}

function renderPurchaseRow(purchase) {
    const row = document.createElement('tr');
    const receipt = {
        id: Number(purchase.id),
        purchase_no: purchase.purchase_no,
        supplier_name: purchase.supplier_name,
        phone: purchase.phone,
        purchase_date: purchase.purchase_date,
        subtotal: Number(purchase.subtotal || 0),
        discount: Number(purchase.discount || 0),
        net_price: Number(purchase.net_price || 0),
        paid_amount: Number(purchase.paid_amount || 0),
        balance: Number(purchase.balance || 0),
        items: Array.isArray(purchase.items) ? purchase.items : [],
    };
    const returned = Number(purchase.returned_qty || 0) > 0
        ? `<span class="font-bold text-amber-700">${Number(purchase.returned_qty).toFixed(3)} qty</span>
           <span class="block text-slate-600">$${purchaseMoney(purchase.return_value)}</span>`
        : '<span class="text-slate-400">—</span>';
    row.className = 'hover:bg-slate-50 transition-colors';
    row.innerHTML = `
        <td class="py-3 px-3 font-mono font-black text-slate-900">${purchaseListEscape(purchase.purchase_no)}</td>
        <td class="py-3 px-3 font-black text-slate-900 uppercase">${purchaseListEscape(purchase.supplier_name)}</td>
        <td class="py-3 px-3 font-mono text-slate-600 font-medium">${purchaseListEscape(purchase.phone)}</td>
        <td class="py-3 px-3"><span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-red-50 text-red-700 border border-red-200">${purchaseListEscape(purchase.type)}</span></td>
        <td class="py-3 px-3 text-right font-black text-slate-900 font-mono">$${purchaseMoney(purchase.subtotal)}</td>
        <td class="py-3 px-3 text-right text-slate-400 font-mono">$${purchaseMoney(purchase.discount)}</td>
        <td class="py-3 px-3 text-right font-black text-slate-900 font-mono">$${purchaseMoney(purchase.net_price)}</td>
        <td class="py-3 px-3 text-right text-slate-400 font-mono">$${purchaseMoney(purchase.additionals)}</td>
        <td class="py-3 px-3 text-right font-black text-red-600 font-mono">$${purchaseMoney(purchase.paid_amount)}</td>
        <td class="py-3 px-3 text-right font-black text-red-600 font-mono">$${purchaseMoney(purchase.balance)}</td>
        <td class="py-3 px-3 text-right font-mono">${returned}</td>
        <td class="py-3 px-3 text-center text-slate-600 font-mono text-[11px]">${purchaseListEscape(purchase.purchase_date)}</td>
        <td class="py-3 px-3 text-center font-bold text-slate-700">${purchaseListEscape(purchase.payment_method)}</td>
        <td class="py-3 px-3 text-center text-slate-600 font-medium">${purchaseListEscape(purchase.created_user)}</td>
        <td class="py-3 px-3 text-center">
            <div class="inline-flex items-center gap-1.5">
                <a href="create_purchase.php?edit_id=${Number(purchase.id)}" class="px-2 py-1 rounded-md bg-blue-600 hover:bg-blue-700 text-white text-[11px] font-bold">Edit</a>
                <a href="create_purchase_return.php?purchase_id=${Number(purchase.id)}" class="px-2 py-1 rounded-md bg-amber-500 hover:bg-amber-600 text-white text-[11px] font-bold">Return</a>
                <button type="button" data-purchase-receipt="${purchaseListEscape(JSON.stringify(receipt))}"
                    class="px-2 py-1 rounded-md bg-red-600 hover:bg-red-700 text-white text-[11px] font-bold">Print</button>
                <button type="button" data-delete-purchase="${Number(purchase.id)}"
                    class="px-2 py-1 rounded-md border border-slate-300 hover:bg-red-50 hover:text-red-600 text-slate-600 text-[11px] font-bold">Delete</button>
            </div>
        </td>`;
    return row;
}

const purchaseListParams = <?= json_encode([
    'supplier' => $supplierQ,
    'phone' => $phoneQ,
    'type' => $typeQ,
    'method' => $methodQ,
    'start_date' => $startDate,
    'end_date' => $endDate,
    'q' => $quickSearch,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

document.getElementById('purchases-tbody')?.addEventListener('click', (event) => {
    const receiptButton = event.target.closest('[data-purchase-receipt]');
    if (receiptButton) {
        openPurchaseReceipt(JSON.parse(receiptButton.dataset.purchaseReceipt));
        return;
    }
    const deleteButton = event.target.closest('[data-delete-purchase]');
    if (deleteButton) {
        confirmDeletePurchase(Number(deleteButton.dataset.deletePurchase));
    }
});

document.getElementById('delete-purchase-form')?.addEventListener('submit', () => {
    window.clearLazyListCache('purchases');
    window.clearLazyListCache('purchase_items');
});

purchasesLoader = window.initLazyList({
    endpoint: 'api/list_purchases.php',
    cacheNamespace: 'purchases',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'purchases-tbody',
    infoId: 'purchases-list-info',
    buttonId: 'purchases-load-more',
    initialCount: <?= count($purchases) ?>,
    total: <?= $totalRecords ?>,
    hasMore: <?= $totalRecords > count($purchases) ? 'true' : 'false' ?>,
    params: purchaseListParams,
    renderRow: renderPurchaseRow,
    onError: (error) => alert(`Could not load more purchases: ${error.message}`),
});

function openPurchaseReceipt(p) {
    document.getElementById('pr-invoice-num').textContent = p.purchase_no || ('#' + p.id);
    document.getElementById('pr-invoice-date').textContent = p.purchase_date || '—';
    document.getElementById('pr-supplier-name').textContent = p.supplier_name || 'INVENTORY STORE';
    document.getElementById('pr-supplier-phone').textContent = p.phone || '0634531454';

    const tbody = document.getElementById('pr-items-tbody');
    tbody.innerHTML = '';

    if (p.items && p.items.length > 0) {
        p.items.forEach(it => {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="py-2 px-3 text-slate-800">${escHtml(it.name || 'N/A')}</td>
                <td class="py-2 px-3 text-center font-mono">${parseFloat(it.qty).toFixed(2)}</td>
                <td class="py-2 px-3 text-right font-mono">$${parseFloat(it.cost).toFixed(2)}</td>
                <td class="py-2 px-3 text-right font-mono font-bold">$${parseFloat(it.total).toFixed(2)}</td>
            `;
            tbody.appendChild(tr);
        });
    } else {
        // Fallback row if no specific items linked
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="py-2 px-3 text-slate-800">Inventory Stock Package</td>
            <td class="py-2 px-3 text-center font-mono">1.00</td>
            <td class="py-2 px-3 text-right font-mono">$${parseFloat(p.net_price).toFixed(2)}</td>
            <td class="py-2 px-3 text-right font-mono font-bold">$${parseFloat(p.net_price).toFixed(2)}</td>
        `;
        tbody.appendChild(tr);
    }

    document.getElementById('pr-subtotal').textContent = '$' + parseFloat(p.subtotal).toFixed(2);
    document.getElementById('pr-discount').textContent = '-$' + parseFloat(p.discount).toFixed(2);
    document.getElementById('pr-total').textContent = '$' + parseFloat(p.net_price).toFixed(2);
    document.getElementById('pr-paid').textContent = '$' + parseFloat(p.paid_amount).toFixed(2);
    document.getElementById('pr-balance').textContent = '$' + parseFloat(p.balance).toFixed(2);

    document.getElementById('purchase-receipt-modal').classList.remove('hidden');
    lucide.createIcons();
}

function closePurchaseReceipt() {
    document.getElementById('purchase-receipt-modal').classList.add('hidden');
}

function printReceiptNow() {
    window.print();
}

function escHtml(s) {
    if (!s) return '';
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
