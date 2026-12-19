<?php
require_once __DIR__ . '/backend/bootstrap.php';
ErpSecurity::csrfToken();
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/includes/pagination_controls.php';

// ── Filter parameters ────────────────────────────────────────────────────────
$filterCustomer  = trim($_GET['customer']   ?? '');
$filterPhone     = trim($_GET['phone']      ?? '');
$filterProduct   = trim($_GET['product']    ?? '');
$filterMethod    = trim($_GET['method']     ?? '');
$filterCashier   = trim($_GET['cashier']    ?? '');
$filterStartDate = trim($_GET['start_date'] ?? '');
$filterEndDate   = trim($_GET['end_date']   ?? '');
$perPage         = intval($_GET['per_page'] ?? 10);
$viewMode        = trim($_GET['view']       ?? 'item'); // 'item' | 'invoice'
if ($perPage <= 0) $perPage = 10;
$pageNum         = max(1, intval($_GET['page'] ?? 1));

// ── Build query ──────────────────────────────────────────────────────────────
$where  = ["s.status <> 'cancelled'"];
$params = [];

if ($currentBranch !== 'All Branches') {
    $where[]  = "(b.name = ? OR b.name LIKE ?)";
    $params[] = $currentBranch;
    $params[] = "%$currentBranch%";
}
if (!empty($filterProduct)) {
    $where[]  = "COALESCE(NULLIF(si.description, ''), p.name, '') LIKE ?";
    $params[] = "%$filterProduct%";
}
if (!empty($filterCustomer)) {
    $where[]  = "c.name LIKE ?";
    $params[] = "%$filterCustomer%";
}
if (!empty($filterPhone)) {
    $where[]  = "c.phone LIKE ?";
    $params[] = "%$filterPhone%";
}
if (!empty($filterMethod)) {
    if ($filterMethod === 'Credit') {
        $where[] = "s.paid_amount <= 0";
    } else {
        $paymentMethodCodes = [
            'Cash' => 'cash',
            'Cash On Hand' => 'cash',
            'ZAAD' => 'zaad',
            'eDahab' => 'edahab',
            'Cheque' => 'cheque',
        ];
        $where[] = "EXISTS ("
            . "SELECT 1 FROM customer_payments cp "
            . "JOIN payment_methods pm ON pm.id = cp.payment_method_id "
            . "WHERE cp.sale_id = s.id AND cp.direction = 'in' "
            . "AND cp.purpose = 'sale' AND cp.status = 'posted' AND pm.code = ?"
            . ")";
        $params[] = $paymentMethodCodes[$filterMethod] ?? $filterMethod;
    }
}
if (!empty($filterCashier)) {
    $where[]  = "u.full_name = ?";
    $params[] = $filterCashier;
}
if (!empty($filterStartDate)) {
    $where[]  = "s.sale_datetime >= ?";
    $params[] = $filterStartDate . ' 00:00:00';
}
if (!empty($filterEndDate)) {
    $where[]  = "s.sale_datetime <= ?";
    $params[] = $filterEndDate . ' 23:59:59';
}

$whereClause = implode(" AND ", $where);

$fromJoinSql = "FROM sale_items si
        JOIN sales s ON s.id = si.sale_id
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN products p ON p.id = si.product_id
        LEFT JOIN branches b ON b.id = s.branch_id
        LEFT JOIN users u ON u.id = s.created_by
        WHERE $whereClause";

$countStmt = $pdo->prepare("SELECT COUNT(*) $fromJoinSql");
$countStmt->execute($params);
$totalItemsCount = (int) $countStmt->fetchColumn();
$totalPages      = max(1, (int) ceil($totalItemsCount / $perPage));
$pageNum         = max(1, min($totalPages, $pageNum));
$offset          = ($pageNum - 1) * $perPage;
$showingFrom     = $totalItemsCount > 0 ? ($offset + 1) : 0;
$showingTo       = min($totalItemsCount, $offset + $perPage);

$buildInvoicesUrl = static function (array $overrides) use (
    $currentBranch,
    $filterCustomer,
    $filterPhone,
    $filterProduct,
    $filterMethod,
    $filterCashier,
    $filterStartDate,
    $filterEndDate,
    $perPage,
    $viewMode,
    $pageNum
): string {
    $q = array_merge([
        'branch'     => $currentBranch,
        'customer'   => $filterCustomer,
        'phone'      => $filterPhone,
        'product'    => $filterProduct,
        'method'     => $filterMethod,
        'cashier'    => $filterCashier,
        'start_date' => $filterStartDate,
        'end_date'   => $filterEndDate,
        'per_page'   => $perPage,
        'view'       => $viewMode !== 'item' ? $viewMode : '',
        'page'       => $pageNum,
    ], $overrides);
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
    return 'invoices.php?' . http_build_query($q);
};

$sql = "SELECT si.id,
               s.id             AS sale_id,
               s.sale_no        AS transaction_id,
               COALESCE(NULLIF(si.description, ''), p.name, 'Service') AS product_name,
               CASE WHEN si.item_kind = 'service' THEN 'Service' ELSE COALESCE(p.unit, 'Pcs') END AS unit,
               si.qty,
               si.returned_qty,
               si.unit_price    AS sold_price,
               si.line_total    AS total_price,
               si.item_kind     AS sale_type,
               u.full_name      AS created_by,
               b.name           AS branch,
               c.name           AS customer_name,
               c.phone          AS customer_phone,
               s.subtotal,
               s.discount_amount AS discount,
               s.net_total      AS total_sale,
               s.paid_amount,
               s.balance_amount AS balance,
               COALESCE(
                   (SELECT GROUP_CONCAT(DISTINCT pm.name ORDER BY pm.sort_order SEPARATOR ', ')
                    FROM customer_payments cp
                    JOIN payment_methods pm ON pm.id = cp.payment_method_id
                    WHERE cp.sale_id = s.id AND cp.direction = 'in'
                      AND cp.purpose = 'sale' AND cp.status = 'posted'),
                   CASE WHEN s.paid_amount <= 0 THEN 'Credit' ELSE 'Unspecified' END
               ) AS payment_method,
               s.notes          AS sale_notes,
               s.sale_date,
               (SELECT MAX(sr.return_date) FROM sales_returns sr WHERE sr.sale_id = s.id) AS return_date,
               s.return_status AS return_status,
               s.status         AS sale_status,
               s.sale_datetime  AS created_at
        $fromJoinSql
        ORDER BY si.id DESC
        LIMIT $perPage OFFSET $offset";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Cashiers list for filter dropdown
$cashierRows = $pdo->query(
    "SELECT DISTINCT u.full_name FROM sales s "
    . "JOIN users u ON u.id = s.created_by "
    . "ORDER BY u.full_name"
)->fetchAll(PDO::FETCH_COLUMN);

// ── Build Transaction Master Map for JavaScript ──────────────────────────────
$transMap = [];
$pageSaleIds = array_values(array_unique(array_filter(array_map(static fn($r) => intval($r['sale_id'] ?? 0), $items))));
$mapItems = $items;
if (!empty($pageSaleIds)) {
    $ph = implode(',', array_fill(0, count($pageSaleIds), '?'));
    $mapStmt = $pdo->prepare("
        SELECT si.id,
               s.id             AS sale_id,
               s.sale_no        AS transaction_id,
               COALESCE(NULLIF(si.description, ''), p.name, 'Service') AS product_name,
               CASE WHEN si.item_kind = 'service' THEN 'Service' ELSE COALESCE(p.unit, 'Pcs') END AS unit,
               si.qty,
               si.returned_qty,
               si.unit_price    AS sold_price,
               si.line_total    AS total_price,
               si.item_kind     AS sale_type,
               u.full_name      AS created_by,
               b.name           AS branch,
               c.name           AS customer_name,
               c.phone          AS customer_phone,
               s.subtotal,
               s.discount_amount AS discount,
               s.net_total      AS total_sale,
               s.paid_amount,
               s.balance_amount AS balance,
               COALESCE(
                   (SELECT GROUP_CONCAT(DISTINCT pm.name ORDER BY pm.sort_order SEPARATOR ', ')
                    FROM customer_payments cp
                    JOIN payment_methods pm ON pm.id = cp.payment_method_id
                    WHERE cp.sale_id = s.id AND cp.direction = 'in'
                      AND cp.purpose = 'sale' AND cp.status = 'posted'),
                   CASE WHEN s.paid_amount <= 0 THEN 'Credit' ELSE 'Unspecified' END
               ) AS payment_method,
               s.notes          AS sale_notes,
               s.sale_date,
               (SELECT MAX(sr.return_date) FROM sales_returns sr WHERE sr.sale_id = s.id) AS return_date,
               s.return_status AS return_status,
               s.status         AS sale_status,
               s.sale_datetime  AS created_at
        FROM sale_items si
        JOIN sales s ON s.id = si.sale_id
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN products p ON p.id = si.product_id
        LEFT JOIN branches b ON b.id = s.branch_id
        LEFT JOIN users u ON u.id = s.created_by
        WHERE s.id IN ($ph)
        ORDER BY si.id ASC
    ");
    $mapStmt->execute($pageSaleIds);
    $mapItems = $mapStmt->fetchAll(PDO::FETCH_ASSOC);
}
foreach ($mapItems as $it) {
    $txId = $it['transaction_id'] ?? ('#' . $it['id']);
    $txKey = str_replace('#', '', $txId);

    if (!isset($transMap[$txKey])) {
        $transMap[$txKey] = [
            'txId'          => $txId,
            'cleanTx'       => $txKey,
            'customerName'  => $it['customer_name']  ?? 'Walk-In Customer',
            'customerPhone' => $it['customer_phone'] ?? 'N/A',
            'cashier'       => $it['created_by']      ?? 'Admin',
            'branch'        => $it['branch']          ?? 'Boorama Branch',
            'date'          => !empty($it['sale_date']) ? $it['sale_date'] : (!empty($it['created_at']) ? substr($it['created_at'], 0, 10) : date('Y-m-d')),
            'createdAt'     => $it['created_at']      ?? date('Y-m-d H:i:s'),
            'returnDate'    => $it['return_date']    ?? '',
            'returnStatus'  => $it['return_status']  ?? 'none',
            'paymentMethod' => $it['payment_method'] ?? 'Cash On Hand',
            'subtotal'      => floatval($it['subtotal']   ?? $it['total_price']),
            'discount'      => floatval($it['discount']   ?? 0),
            'totalSale'     => floatval($it['total_sale'] ?? $it['total_price']),
            'paidAmount'    => floatval($it['paid_amount'] ?? $it['total_price']),
            'balance'       => floatval($it['balance']    ?? 0),
            'notes'         => $it['sale_notes'] ?? '',
            'items'         => []
        ];
    }

    $transMap[$txKey]['items'][] = [
        'id'         => $it['id'],
        'name'       => $it['product_name'] ?? 'Product',
        'unit'       => $it['unit']         ?? 'Pcs',
        'qty'        => intval($it['qty']   ?? 1),
        'soldPrice'  => floatval($it['sold_price']  ?? 0),
        'totalPrice' => floatval($it['total_price'] ?? 0),
        'saleType'   => $it['sale_type']    ?? 'Retail',
        'txId'       => $txId
    ];
}
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- ── 1. PAGE HEADER ────────────────────────────────────────────── -->
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <div>
            <h2 class="text-xl font-black text-[#c00000] flex items-center gap-2">
                <span class="w-7 h-7 rounded-lg bg-blue-100 flex items-center justify-center shrink-0">
                    <i data-lucide="receipt" class="w-4 h-4 text-blue-600"></i>
                </span>
                <span>Sales Payment Transaction List</span>
            </h2>
            <p class="text-xs text-slate-500 mt-1">
                Detailed ledger of customer checkout payments, credit settlements, refunds, and invoice traceability.
            </p>
        </div>

        <a href="create_sales.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-black shadow-sm transition-all active:scale-95 shrink-0 cursor-pointer">
            <i data-lucide="shopping-cart" class="w-4 h-4"></i>
            <span>Create New Sale</span>
        </a>
    </div>

    <!-- ── 2. FILTER SALES TRANSACTIONS CARD (Matching Screenshot 2) ─── -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4">
        <div class="flex items-center justify-between mb-3">
            <div class="flex items-center gap-2 text-xs font-black text-slate-900">
                <i data-lucide="filter" class="w-4 h-4 text-blue-600"></i>
                <span>Filter Sales Transactions</span>
            </div>
            <a href="invoices.php?branch=<?= urlencode($currentBranch) ?>" class="flex items-center gap-1 text-[11px] font-bold text-slate-400 hover:text-slate-600 transition-colors">
                <i data-lucide="x-circle" class="w-3.5 h-3.5"></i>
                <span>Clear Filters</span>
            </a>
        </div>

        <form id="invoices-filter-form" method="GET" action="invoices.php" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end text-xs">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <input type="hidden" name="per_page" value="<?= $perPage ?>">

            <!-- Filter By Customer -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">FILTER BY CUSTOMER</label>
                <div class="relative">
                    <i data-lucide="user" class="w-4 h-4 absolute left-3 top-2.5 text-slate-400"></i>
                    <input type="text" name="customer" value="<?= htmlspecialchars($filterCustomer) ?>" placeholder="Customer name..." class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 placeholder-slate-400 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none">
                </div>
            </div>

            <!-- Filter By Phone -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">FILTER BY PHONE</label>
                <div class="relative">
                    <i data-lucide="phone" class="w-4 h-4 absolute left-3 top-2.5 text-slate-400"></i>
                    <input type="text" name="phone" value="<?= htmlspecialchars($filterPhone) ?>" placeholder="Phone number..." class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 placeholder-slate-400 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none">
                </div>
            </div>

            <!-- Filter By Product -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">FILTER BY PRODUCT</label>
                <div class="relative">
                    <i data-lucide="package" class="w-4 h-4 absolute left-3 top-2.5 text-slate-400"></i>
                    <input type="text" name="product" value="<?= htmlspecialchars($filterProduct) ?>" placeholder="Product name or keyword..." class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 placeholder-slate-400 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none">
                </div>
            </div>

            <!-- Payment Method -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">PAYMENT METHOD</label>
                <div class="relative">
                    <i data-lucide="credit-card" class="w-4 h-4 absolute left-3 top-2.5 text-slate-400"></i>
                    <select name="method" class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none appearance-none cursor-pointer">
                        <option value="">All Methods</option>
                        <?php foreach (['Cash', 'Cash On Hand', 'ZAAD', 'eDahab', 'Cheque', 'Credit'] as $m): ?>
                        <option value="<?= $m ?>" <?= $filterMethod === $m ? 'selected' : '' ?>><?= $m ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Cashier / Staff -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">CASHIER / STAFF</label>
                <div class="relative">
                    <i data-lucide="user-check" class="w-4 h-4 absolute left-3 top-2.5 text-slate-400"></i>
                    <select name="cashier" class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none appearance-none cursor-pointer">
                        <option value="">All Cashiers</option>
                        <?php foreach ($cashierRows as $c): ?>
                        <option value="<?= htmlspecialchars($c) ?>" <?= $filterCashier === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Start Date -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">START DATE</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($filterStartDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none cursor-pointer">
            </div>

            <!-- End Date -->
            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">END DATE</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($filterEndDate) ?>" class="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs text-slate-800 focus:border-[#c00000] focus:ring-1 focus:ring-[#c00000] outline-none cursor-pointer">
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center gap-2">
                <button type="submit" class="flex-1 inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-black text-xs shadow-xs transition-colors cursor-pointer">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                    <span>Search</span>
                </button>
                <a href="invoices.php?branch=<?= urlencode($currentBranch) ?>" class="p-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 transition-colors shrink-0 cursor-pointer" title="Reset Filters">
                    <i data-lucide="rotate-ccw" class="w-4 h-4"></i>
                </a>
            </div>
        </form>
    </div>

    <!-- ── 3. SOLD ITEMS & TRANSACTIONS LEDGER TABLE CARD ─────────────── -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden flex flex-col">
        <!-- Card Header -->
        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
            <div>
                <div class="flex items-center gap-2 text-xs font-black text-slate-900">
                    <i data-lucide="table" class="w-4 h-4 text-blue-600"></i>
                    <span>Sold Items &amp; Transactions Ledger</span>
                </div>
                <p class="text-[11px] text-slate-400 font-medium mt-0.5">
                    Displaying every sold product on its own row. Click transaction # to inspect invoice details.
                </p>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <!-- Per Item Sold / Per Invoice toggle -->
                <button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-[#c00000] text-white text-xs font-bold shadow-xs">
                    <i data-lucide="users" class="w-3.5 h-3.5"></i>
                    <span>Per Item Sold</span>
                </button>
                <a href="sales_items.php?branch=<?= urlencode($currentBranch) ?>" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 text-xs font-bold transition-colors">
                    <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                    <span>Per Invoice</span>
                </a>

                <!-- Quick Search Input -->
                <input type="text" id="ledgerQuickSearch" placeholder="Quick search records..." oninput="filterLedgerTable(this.value)" class="px-3 py-1.5 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-800 placeholder-slate-400 outline-none focus:bg-white focus:border-[#c00000] w-44">
            </div>
        </div>

        <div class="px-4 py-2 bg-white border-b border-slate-100 text-xs text-slate-600 flex items-center gap-1.5 font-medium">
            <span>Show per page : Show</span>
            <select onchange="location.href=this.value" class="px-2 py-0.5 rounded-lg border border-slate-200 bg-white text-xs font-bold text-slate-800 outline-none cursor-pointer">
                <?php foreach ([10, 25, 50, 100] as $ppOpt): ?>
                <option value="<?= htmlspecialchars($buildInvoicesUrl(['per_page' => $ppOpt, 'page' => 1])) ?>" <?= $perPage === $ppOpt ? 'selected' : '' ?>><?= $ppOpt ?></option>
                <?php endforeach; ?>
            </select>
            <span>records</span>
        </div>

        <!-- Table Container -->
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap" id="invoices-ledger-table">
                <!-- Red text sortable headers (Matching Screenshot 2) -->
                <thead class="bg-white text-[#c00000] uppercase font-black text-[10px] tracking-wider border-b border-slate-200 select-none">
                    <tr>
                        <th class="py-3 px-3 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(0)">REF ⇅</th>
                        <th class="py-3 px-4 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(1)">CUSTOMER NAME ⇅</th>
                        <th class="py-3 px-3 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(2)">PHONE ⇅</th>
                        <th class="py-3 px-4 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(3)">PRODUCT SOLD ⇅</th>
                        <th class="py-3 px-3 text-center cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(4)">QTY ⇅</th>
                        <th class="py-3 px-3 text-right cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(5)">UNIT PRICE ⇅</th>
                        <th class="py-3 px-4 text-right cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(6)">ITEM TOTAL ⇅</th>
                        <th class="py-3 px-3 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(7)">METHOD ⇅</th>
                        <th class="py-3 px-4 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(8)">CASHIER ⇅</th>
                        <th class="py-3 px-3 cursor-pointer hover:bg-slate-50" onclick="sortInvoicesTable(9)">DATE ⇅</th>
                        <th class="py-3 px-4 text-center">ACTIONS</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 font-medium" id="invoices-tbody">
                    <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="11" class="py-12 text-center text-slate-400 font-bold">
                            No sales transactions matching your search criteria.
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($items as $it): 
                        $id = $it['id'];
                        $name = $it['product_name'] ?? 'Product';
                        $unit = $it['unit'] ?? 'Pcs';
                        $qty = intval($it['qty'] ?? 1);
                        $availableQty = max(0, (float) ($it['qty'] ?? 0) - (float) ($it['returned_qty'] ?? 0));
                        $availableQtyLabel = rtrim(rtrim(number_format($availableQty, 3, '.', ''), '0'), '.');
                        $soldPrice = floatval($it['sold_price'] ?? $it['unit_price'] ?? 0);
                        $totalPrice = floatval($it['total_price'] ?? ($soldPrice * $qty));
                        $txId = $it['transaction_id'] ?? ('#' . $id);
                        $cleanTx = str_replace('#', '', $txId);
                        $createdBy = $it['created_by'] ?? 'Ridwaan';
                        $createdAt = $it['created_at'] ?? '';
                        $displayDate = $createdAt ? date('d-m-Y H:i', strtotime($createdAt)) : date('d-m-Y');
                        $custName = $it['customer_name'] ?? 'Walk-In-Customer';
                        $custPhone = $it['customer_phone'] ?? 'N/A';
                        $payMethod = $it['payment_method'] ?? 'Cash On Hand';
                        $notes = $it['sale_notes'] ?? '';
                        $returnStatus = strtolower((string) ($it['return_status'] ?? 'none'));
                        $paidAmt  = floatval($it['paid_amount'] ?? 0);
                        $totalSale = floatval($it['total_sale'] ?? $totalPrice);
                        $balanceAmt = floatval($it['balance'] ?? ($totalSale - $paidAmt));
                        // Determine pay status
                        if ($paidAmt <= 0) {
                            $payStatusClass = 'bg-red-100 text-red-700 border-red-200';
                            $payStatusLabel = 'CREDIT';
                            $payStatusDot   = 'bg-red-500';
                        } elseif ($balanceAmt > 0.009) {
                            $payStatusClass = 'bg-orange-100 text-orange-700 border-orange-200';
                            $payStatusLabel = htmlspecialchars($payMethod);
                            $payStatusDot   = 'bg-orange-500';
                        } else {
                            $payStatusClass = 'bg-slate-100 text-slate-700 border-slate-200';
                            $payStatusLabel = htmlspecialchars($payMethod);
                            $payStatusDot   = 'bg-emerald-500';
                        }
                    ?>
                    <tr class="hover:bg-slate-50/80 transition-colors" id="sale-row-<?= $id ?>">
                        <!-- REF -->
                        <td class="py-3 px-3 font-semibold">
                            <div class="flex flex-col items-start gap-1">
                                <span class="inline-block bg-slate-100 text-slate-800 px-2 py-0.5 rounded text-[11px] font-mono font-bold border border-slate-200 cursor-pointer hover:bg-red-50 hover:text-red-700" onclick="openSoldProductsModal('<?= htmlspecialchars($cleanTx, ENT_QUOTES) ?>')">
                                    <?= htmlspecialchars($txId) ?>
                                </span>
                                <?php if ($returnStatus === 'full'): ?>
                                    <span class="inline-flex bg-red-100 text-red-700 px-2 py-0.5 rounded text-[9px] font-black border border-red-200">RETURNED</span>
                                <?php elseif ($returnStatus === 'partial'): ?>
                                    <span class="inline-flex bg-amber-100 text-amber-700 px-2 py-0.5 rounded text-[9px] font-black border border-amber-200">PARTIALLY RETURNED</span>
                                <?php endif; ?>
                            </div>
                        </td>

                        <!-- CUSTOMER NAME -->
                        <td class="py-3 px-4 font-bold text-slate-900">
                            <?= htmlspecialchars($custName) ?>
                        </td>

                        <!-- PHONE -->
                        <td class="py-3 px-3 font-mono text-slate-600 text-[11px]">
                            <?php if ($custPhone && $custPhone !== 'N/A'): ?>
                                <span class="flex items-center gap-1"><i data-lucide="phone" class="w-3 h-3 text-slate-400"></i><?= htmlspecialchars($custPhone) ?></span>
                            <?php else: ?>
                                <span class="text-slate-400">N/A</span>
                            <?php endif; ?>
                        </td>

                        <!-- PRODUCT SOLD -->
                        <td class="py-3 px-4">
                            <div class="flex items-center gap-2">
                                <span class="w-6 h-6 rounded-md bg-blue-50 text-blue-600 flex items-center justify-center shrink-0 border border-blue-100 shadow-2xs">
                                    <i data-lucide="package" class="w-3.5 h-3.5"></i>
                                </span>
                                <div>
                                    <span class="font-bold text-slate-900 block"><?= htmlspecialchars($name) ?></span>
                                    <?php if (!empty($notes)): ?>
                                        <span class="text-[10px] text-slate-400 block"><?= htmlspecialchars(substr($notes, 0, 30)) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>

                        <!-- QTY -->
                        <td class="py-3 px-3 text-center">
                            <span class="inline-block bg-slate-100 text-slate-700 px-2 py-0.5 rounded text-[11px] font-bold border border-slate-200">
                                <?= $qty ?> <?= htmlspecialchars($unit) ?>
                            </span>
                        </td>

                        <!-- UNIT PRICE -->
                        <td class="py-3 px-3 text-right font-bold text-slate-800">
                            $<?= number_format($soldPrice, 2) ?>
                        </td>

                        <!-- ITEM TOTAL -->
                        <td class="py-3 px-4 text-right font-black text-blue-600">
                            $<?= number_format($totalPrice, 2) ?>
                        </td>

                        <!-- METHOD -->
                        <td class="py-3 px-3">
                            <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-bold border <?= $payStatusClass ?>">
                                <span class="w-1.5 h-1.5 rounded-full <?= $payStatusDot ?>"></span>
                                <?= $payStatusLabel ?>
                            </span>
                            <?php if ($balanceAmt > 0.009): ?>
                            <span class="block text-[10px] text-orange-500 font-semibold mt-0.5">
                                Due: $<?= number_format($balanceAmt, 2) ?>
                            </span>
                            <?php endif; ?>
                        </td>

                        <!-- CASHIER -->
                        <td class="py-3 px-4 text-slate-700 text-[11px]">
                            <span class="inline-flex items-center gap-1 font-semibold text-blue-600">
                                <i data-lucide="user-check" class="w-3 h-3"></i>
                                <?= htmlspecialchars($createdBy) ?>
                            </span>
                        </td>

                        <!-- DATE -->
                        <td class="py-3 px-3 text-slate-500 text-[11px]">
                            <span class="inline-flex items-center gap-1">
                                <i data-lucide="clock" class="w-3 h-3 text-slate-400"></i>
                                <?= htmlspecialchars($displayDate) ?>
                            </span>
                        </td>

                        <!-- ACTIONS: 5 ICONS (Matching Screenshot 2) -->
                        <td class="py-3 px-4 text-center">
                            <div class="inline-flex items-center gap-1">
                                <!-- 1. View Sold Product -->
                                <button type="button" onclick="openSoldProductsModal('<?= htmlspecialchars($cleanTx, ENT_QUOTES) ?>')" class="p-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-600 border border-blue-200 transition-all active:scale-95 cursor-pointer" title="View Sold Products">
                                    <i data-lucide="package-search" class="w-3.5 h-3.5"></i>
                                </button>

                                <!-- 2. View / Print Invoice -->
                                <button type="button" onclick="printInvoiceDirect('<?= htmlspecialchars($cleanTx, ENT_QUOTES) ?>')" class="p-1.5 rounded-lg bg-slate-50 hover:bg-slate-100 text-slate-600 border border-slate-200 transition-all active:scale-95 cursor-pointer" title="Print Invoice">
                                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                                </button>

                                <!-- 3. Edit -->
                                <button type="button" onclick="openEditSaleModal(<?= $id ?>, '<?= htmlspecialchars(addslashes($name), ENT_QUOTES) ?>', <?= $qty ?>, <?= $soldPrice ?>)" class="p-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-600 border border-amber-200 transition-all active:scale-95 cursor-pointer" title="Edit Sale Item">
                                    <i data-lucide="pencil" class="w-3.5 h-3.5"></i>
                                </button>

                                <!-- 4. Return Sales Items -->
                                <?php if (($it['sale_type'] ?? '') === 'product' && $availableQty > 0): ?>
                                    <button type="button" onclick="returnSaleItemRow(<?= (int) $id ?>, <?= htmlspecialchars(json_encode($name, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8') ?>, <?= number_format($availableQty, 3, '.', '') ?>)" class="p-1.5 rounded-lg bg-orange-50 hover:bg-orange-100 text-orange-600 border border-orange-200 transition-all active:scale-95 cursor-pointer" title="Return Sales Item">
                                        <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                                    </button>
                                <?php endif; ?>

                                <!-- 5. Delete -->
                                <button type="button" onclick="deleteSaleItemRow(<?= $id ?>, '<?= htmlspecialchars(addslashes($name), ENT_QUOTES) ?>')" class="p-1.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 border border-red-200 transition-all active:scale-95 cursor-pointer" title="Delete">
                                    <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- ── 4. TABLE FOOTER & PAGINATION ────────────────────────── -->
        <div id="invoices-pag-footer" class="px-4 py-3 bg-white border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-3">
            <span class="text-xs text-slate-500 font-medium">
                Showing <?= $showingFrom ?> to <?= $showingTo ?> of <?= $totalItemsCount ?> records
            </span>

            <?php renderSalesPagination($pageNum, $totalPages, $buildInvoicesUrl); ?>
        </div>
        <div id="invoices-search-footer" class="hidden px-4 py-3 bg-white border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-3">
            <span id="invoices-list-info" class="text-xs text-slate-500 font-medium" aria-live="polite"></span>
            <button id="invoices-load-more" type="button" hidden
                class="px-4 py-2 rounded-lg bg-[#c00000] text-white text-xs font-bold hover:bg-red-700 disabled:opacity-50">
                Load more
            </button>
        </div>
    </div>
</main>


<!-- ═══════════════════════════════════════════════════════════════════════════
     MODAL 1: SOLD PRODUCTS MODAL (Exact match to Screenshot 3)
     ═══════════════════════════════════════════════════════════════════════════ -->
<div id="sold-products-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4" style="background:rgba(15,23,42,0.65); backdrop-filter:blur(2px)">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl overflow-hidden animate-scale-in">
        <!-- Red Header -->
        <div class="bg-[#c00000] px-5 py-3.5 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <span class="w-6 h-6 rounded-md bg-white/20 text-white flex items-center justify-center font-bold text-xs">
                    M
                </span>
                <h2 id="sp-modal-title" class="text-sm font-black text-white">Sold Products • Transaction #1</h2>
            </div>
            <button type="button" onclick="closeSoldProductsModal()" class="text-white/80 hover:text-white p-1 rounded-lg transition-colors cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>

        <!-- 4 Info Pills Row -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 p-4 border-b border-slate-100 bg-slate-50/50">
            <!-- Customer -->
            <div class="bg-white rounded-xl p-2.5 border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block flex items-center gap-1 mb-0.5">
                    <i data-lucide="user" class="w-3 h-3 text-slate-400"></i> CUSTOMER
                </span>
                <span id="sp-cust-name" class="font-black text-slate-900 text-xs uppercase block truncate">DAAHIR CADUUR</span>
            </div>

            <!-- Phone -->
            <div class="bg-white rounded-xl p-2.5 border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block flex items-center gap-1 mb-0.5">
                    <i data-lucide="phone" class="w-3 h-3 text-slate-400"></i> PHONE
                </span>
                <span id="sp-cust-phone" class="font-mono text-slate-700 text-xs block">N/A</span>
            </div>

            <!-- Date & Time -->
            <div class="bg-white rounded-xl p-2.5 border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block flex items-center gap-1 mb-0.5">
                    <i data-lucide="clock" class="w-3 h-3 text-slate-400"></i> DATE &amp; TIME
                </span>
                <span id="sp-date-time" class="font-bold text-slate-700 text-xs block">10 Oct, 2026 08:35 AM</span>
            </div>

            <!-- Total Items -->
            <div class="bg-white rounded-xl p-2.5 border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block flex items-center gap-1 mb-0.5">
                    <i data-lucide="package" class="w-3 h-3 text-slate-400"></i> TOTAL ITEMS
                </span>
                <span id="sp-total-items-badge" class="font-black text-blue-600 text-xs block">1 items (1 pcs)</span>
            </div>
        </div>

        <!-- Line Items Table -->
        <div class="overflow-x-auto px-4 py-3">
            <table class="w-full text-left text-xs">
                <thead class="text-slate-400 uppercase font-black text-[10px] border-b border-slate-200">
                    <tr>
                        <th class="pb-2 px-2 w-8">#</th>
                        <th class="pb-2 px-2">Product Description</th>
                        <th class="pb-2 px-2 text-center">Quantity Sold</th>
                        <th class="pb-2 px-2 text-right">Unit Price</th>
                        <th class="pb-2 px-2 text-right">Line Total</th>
                    </tr>
                </thead>
                <tbody id="sp-items-tbody" class="divide-y divide-slate-100 font-medium">
                    <!-- Populated dynamically -->
                </tbody>
            </table>
        </div>

        <!-- Financial Summary Bar (5 Columns) -->
        <div class="grid grid-cols-5 gap-2 px-4 py-3 bg-slate-50 border-t border-slate-200 text-center text-xs">
            <div class="bg-white p-2 rounded-xl border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">SUBTOTAL</span>
                <span id="sp-sum-subtotal" class="font-black text-slate-800 text-xs block mt-0.5">$14.00</span>
            </div>
            <div class="bg-white p-2 rounded-xl border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">DISCOUNT</span>
                <span id="sp-sum-discount" class="font-black text-emerald-600 text-xs block mt-0.5">$0.00</span>
            </div>
            <div class="bg-white p-2 rounded-xl border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">NET AMOUNT</span>
                <span id="sp-sum-net" class="font-black text-blue-600 text-xs block mt-0.5">$14.00</span>
            </div>
            <div class="bg-white p-2 rounded-xl border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">PAID</span>
                <span id="sp-sum-paid" class="font-black text-emerald-600 text-xs block mt-0.5">$14.00</span>
            </div>
            <div class="bg-white p-2 rounded-xl border border-slate-200 shadow-2xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">BALANCE</span>
                <span id="sp-sum-balance" class="font-black text-slate-700 text-xs block mt-0.5">$0.00</span>
            </div>
        </div>

        <!-- Footer Buttons -->
        <div class="px-5 py-3 border-t border-slate-200 flex items-center justify-between bg-white">
            <button type="button" id="sp-print-btn" onclick="printInvoiceFromCurrentModal()" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-black text-xs shadow-xs transition-all active:scale-95 cursor-pointer">
                <i data-lucide="printer" class="w-4 h-4"></i>
                <span>Print / View Invoice</span>
            </button>

            <button type="button" onclick="closeSoldProductsModal()" class="px-4 py-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs transition-colors cursor-pointer">
                Close
            </button>
        </div>
    </div>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     MODAL 2: EDIT SALE ITEM MODAL
     ═══════════════════════════════════════════════════════════════════════════ -->
<div id="edit-sale-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4" style="background:rgba(15,23,42,0.65); backdrop-filter:blur(2px)">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden animate-scale-in">
        <div class="bg-amber-500 text-white px-5 py-3.5 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <i data-lucide="pencil" class="w-4 h-4"></i>
                <h3 class="text-sm font-black">Edit Sale Item</h3>
            </div>
            <button type="button" onclick="closeEditSaleModal()" class="text-white/80 hover:text-white cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>

        <form id="edit-sale-form" onsubmit="submitEditSaleForm(event)" class="p-5 space-y-3 text-xs">
            <input type="hidden" id="edit-item-id">

            <div>
                <label class="block text-[11px] font-bold text-slate-700 mb-1">Product Name</label>
                <input type="text" id="edit-product-name" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-800 outline-none focus:border-amber-500">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Quantity</label>
                    <input type="number" id="edit-qty" min="1" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-800 outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">Unit Price ($)</label>
                    <input type="number" step="0.01" min="0" id="edit-price" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-800 outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="pt-2 flex items-center justify-end gap-2">
                <button type="button" onclick="closeEditSaleModal()" class="px-4 py-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs cursor-pointer">
                    Cancel
                </button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-black text-xs shadow-xs cursor-pointer">
                    Save Changes
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     PRINTABLE INVOICE TEMPLATE (Exact match to design image)
     ═══════════════════════════════════════════════════════════════════════════ -->
<div id="invoice-print-container" class="hidden">
    <div id="invoice-sheet" style="padding:32px; max-width:680px; margin:0 auto; background:#fff; font-family:'Segoe UI',Arial,sans-serif; color:#1e293b;">

        <!-- ── HEADER ── -->
        <div style="display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:12px;">
            <!-- Left: Logo + Company -->
            <div style="display:flex; align-items:flex-start; gap:12px;">
                <img src="assets/images/amaani-logo.jpg" alt="Logo" style="height:52px; width:auto; object-fit:contain;">
                <div>
                    <div style="font-size:17px; font-weight:900; color:#c00000; letter-spacing:1px; text-transform:uppercase; line-height:1.2;">AMAANI ELECTRONICS</div>
                    <div style="font-size:11px; color:#475569; font-weight:500; margin-top:2px;">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</div>
                    <div style="font-size:10px; color:#64748b; margin-top:1px;">Sisibta, Borama, Somaliland</div>
                    <div style="font-size:10px; color:#64748b; margin-top:1px;">Tel: 634547497</div>
                </div>
            </div>
            <!-- Right: INVOICE title + details -->
            <div style="text-align:right;">
                <div style="font-size:28px; font-weight:900; color:#c00000; letter-spacing:4px; text-transform:uppercase; line-height:1; font-style:italic;">INVOICE</div>
                <div style="font-size:11px; color:#475569; margin-top:6px; line-height:1.7;">
                    <div><span style="font-weight:700;">Invoice #:</span> <span id="print-inv-num">1</span></div>
                    <div><span style="font-weight:700;">Date:</span> <span id="print-inv-date">10/10/2026</span></div>
                    <div><span style="font-weight:700;">Payment:</span> <span id="print-inv-method">Cash</span></div>
                </div>
            </div>
        </div>

        <!-- Red Divider -->
        <div style="height:2px; background:#c00000; width:100%; margin-bottom:14px;"></div>

        <!-- ── INVOICE TO / CASHIER BOX ── -->
        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 16px; display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:16px;">
            <div>
                <div style="font-size:9px; font-weight:800; color:#94a3b8; text-transform:uppercase; letter-spacing:1px; margin-bottom:3px;">INVOICE TO:</div>
                <div id="print-inv-customer" style="font-size:15px; font-weight:900; color:#0f172a; text-transform:uppercase; letter-spacing:0.5px;">DAAHIR CADUUR</div>
            </div>
            <div style="text-align:right;">
                <div style="font-size:9px; font-weight:800; color:#94a3b8; text-transform:uppercase; letter-spacing:1px; margin-bottom:3px;">CASHIER / STAFF:</div>
                <div id="print-inv-cashier" style="font-size:12px; font-weight:900; color:#0f172a;">A/rahman Ismail Ali</div>
                <div id="print-inv-branch" style="font-size:11px; color:#64748b; margin-top:1px;">Boorama Branch</div>
            </div>
        </div>

        <!-- ── ITEMS TABLE ── -->
        <table style="width:100%; border-collapse:collapse; font-size:12px; margin-bottom:16px;">
            <thead>
                <tr style="background:#c00000; color:#fff;">
                    <th style="padding:8px 10px; text-align:center; font-weight:800; font-size:10px; text-transform:uppercase; width:36px;">#</th>
                    <th style="padding:8px 10px; text-align:left; font-weight:800; font-size:10px; text-transform:uppercase;">ITEM DESCRIPTION</th>
                    <th style="padding:8px 10px; text-align:center; font-weight:800; font-size:10px; text-transform:uppercase; width:70px;">QTY</th>
                    <th style="padding:8px 10px; text-align:right; font-weight:800; font-size:10px; text-transform:uppercase; width:80px;">PRICE</th>
                    <th style="padding:8px 10px; text-align:right; font-weight:800; font-size:10px; text-transform:uppercase; width:80px;">TOTAL</th>
                </tr>
            </thead>
            <tbody id="print-inv-items-body" style="border-bottom:1px solid #e2e8f0;">
                <!-- Injected via JS -->
            </tbody>
        </table>

        <!-- ── STAMP + TOTALS ROW ── -->
        <div style="display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:28px;">
            <!-- Left: Stamp + Note -->
            <div>
                <div id="print-stamp-box" style="margin-bottom:12px;">
                    <!-- Injected via JS -->
                </div>
                <div id="print-inv-note" style="font-size:11px; color:#64748b; max-width:260px; line-height:1.5;"></div>
            </div>

            <!-- Right: Financial Summary -->
            <div style="width:200px;">
                <div style="display:flex; justify-content:space-between; font-size:12px; color:#475569; margin-bottom:4px;">
                    <span>Subtotal</span>
                    <span id="print-subtotal" style="font-weight:700; color:#1e293b;">$14.00</span>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; background:#c00000; color:#fff; padding:7px 12px; border-radius:6px; font-weight:900; font-size:14px; margin-bottom:5px;">
                    <span>Total</span>
                    <span id="print-total">$14.00</span>
                </div>
                <div style="display:flex; justify-content:space-between; font-size:12px; color:#059669; font-weight:700; margin-bottom:4px;">
                    <span>Paid</span>
                    <span id="print-paid">$14.00</span>
                </div>
                <div style="display:flex; justify-content:space-between; font-size:12px; font-weight:700;">
                    <span style="color:#1e293b;">Balance</span>
                    <span id="print-balance" style="color:#059669;">$0.00</span>
                </div>
            </div>
        </div>

        <!-- ── SIGNATURES ── -->
        <div style="display:flex; justify-content:space-between; align-items:flex-end; padding-top:36px; border-top:1px solid #cbd5e1;">
            <div style="text-align:center; width:180px;">
                <div style="border-top:1px solid #94a3b8; padding-top:5px; font-size:9px; font-weight:800; color:#64748b; text-transform:uppercase; letter-spacing:1px;">CUSTOMER SIGNATURE</div>
            </div>
            <div style="text-align:center; width:180px;">
                <div style="border-top:1px solid #94a3b8; padding-top:5px; font-size:9px; font-weight:800; color:#64748b; text-transform:uppercase; letter-spacing:1px;">AUTHORIZED SIGNATURE</div>
            </div>
        </div>

        <!-- ── FOOTER ── -->
        <div style="border-top:2px solid #c00000; margin-top:20px; padding-top:10px; text-align:center; font-size:10px; color:#64748b; line-height:1.8;">
            <div>
                <span style="font-weight:900; color:#c00000;">AMAANI ELECTRONICS</span>
                &nbsp;•&nbsp;
                <em>Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</em>
            </div>
            <div>
                Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span style="font-weight:700; color:#059669;">ZAAD: 509900</span>
                &nbsp;|&nbsp;
                <span style="font-weight:700; color:#d97706;">eDahab: 721118</span>
            </div>
            <div style="color:#94a3b8; font-size:9px; margin-top:2px;">
                Mahadsanid &nbsp;•&nbsp; Powered By Taam Solutions
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    body * {
        visibility: hidden !important;
    }
    #invoice-print-container, #invoice-print-container * {
        visibility: visible !important;
    }
    #invoice-print-container {
        display: block !important;
        position: absolute !important;
        left: 0 !important;
        top: 0 !important;
        width: 100% !important;
    }
    @page {
        size: A4 portrait;
        margin: 10mm;
    }
}
</style>

<script src="includes/lazy_list.js?v=2"></script>
<script>
// Transaction registry passed from PHP
const transMap = <?= json_encode($transMap, JSON_UNESCAPED_UNICODE) ?>;
let activeTxKey = null;
let invoicesLoader = null;
let invoiceSearchTimer = null;

function invoicesEscape(value) {
    return String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function addInvoiceItemToRegistry(item) {
    const txId = item.transaction_id || `#${item.id}`;
    const txKey = String(txId).replaceAll('#', '');
    if (!transMap[txKey]) {
        transMap[txKey] = {
            txId,
            cleanTx: txKey,
            customerName: item.customer_name || 'Walk-In-Customer',
            customerPhone: item.customer_phone || 'N/A',
            cashier: item.created_by || 'Admin',
            branch: item.branch || 'Boorama Branch',
            date: item.sale_date || (item.created_at || '').slice(0, 10),
            createdAt: item.created_at || '',
            returnDate: item.return_date || '',
            returnStatus: item.return_status || 'none',
            paymentMethod: item.payment_method || 'Cash On Hand',
            subtotal: Number(item.subtotal ?? item.total_price ?? 0),
            discount: Number(item.discount ?? 0),
            totalSale: Number(item.total_sale ?? item.total_price ?? 0),
            paidAmount: Number(item.paid_amount ?? 0),
            balance: Number(item.balance ?? 0),
            notes: item.sale_notes || '',
            items: [],
        };
    }
    if (!transMap[txKey].items.some((current) => Number(current.id) === Number(item.id))) {
        transMap[txKey].items.push({
            id: item.id,
            name: item.product_name || 'Product',
            unit: item.unit || 'Pcs',
            qty: Number(item.qty || 1),
            soldPrice: Number(item.sold_price || 0),
            totalPrice: Number(item.total_price || 0),
            saleType: item.sale_type || 'product',
        });
    }
}

function renderInvoiceRow(item) {
    addInvoiceItemToRegistry(item);
    const id = Number(item.id);
    const txId = item.transaction_id || `#${id}`;
    const txKey = String(txId).replaceAll('#', '');
    const name = item.product_name || 'Product';
    const qty = Number(item.qty || 0);
    const availableQty = Math.max(0, qty - Number(item.returned_qty || 0));
    const soldPrice = Number(item.sold_price || 0);
    const totalPrice = Number(item.total_price ?? soldPrice * qty);
    const paidAmount = Number(item.paid_amount || 0);
    const balance = Number(item.balance ?? Math.max(0, Number(item.total_sale || 0) - paidAmount));
    const method = item.payment_method || 'Cash On Hand';
    const statusClass = paidAmount <= 0
        ? 'bg-red-100 text-red-700 border-red-200'
        : (balance > 0.009 ? 'bg-orange-100 text-orange-700 border-orange-200' : 'bg-slate-100 text-slate-700 border-slate-200');
    const statusLabel = paidAmount <= 0 ? 'CREDIT' : method;
    const statusDot = paidAmount <= 0 ? 'bg-red-500' : (balance > 0.009 ? 'bg-orange-500' : 'bg-emerald-500');
    const returnStatus = String(item.return_status || 'none').toLowerCase();
    const createdAt = item.created_at ? new Date(String(item.created_at).replace(' ', 'T')) : null;
    const dateLabel = createdAt && !Number.isNaN(createdAt.getTime())
        ? createdAt.toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
        : '';
    const row = document.createElement('tr');
    row.id = `sale-row-${id}`;
    row.className = 'hover:bg-slate-50/80 transition-colors';
    row.innerHTML = `
        <td class="py-3 px-3 font-semibold"><span class="font-mono font-bold">${invoicesEscape(txId)}</span>
            ${returnStatus === 'full' ? '<span class="block text-[9px] font-black text-red-700">RETURNED</span>' : (returnStatus === 'partial' ? '<span class="block text-[9px] font-black text-amber-700">PARTIALLY RETURNED</span>' : '')}</td>
        <td class="py-3 px-4 font-bold text-slate-900">${invoicesEscape(item.customer_name || 'Walk-In-Customer')}</td>
        <td class="py-3 px-3 font-mono text-slate-600">${invoicesEscape(item.customer_phone || 'N/A')}</td>
        <td class="py-3 px-4 font-bold text-slate-900">${invoicesEscape(name)}</td>
        <td class="py-3 px-3 text-center">${qty} ${invoicesEscape(item.unit || 'Pcs')}</td>
        <td class="py-3 px-3 text-right font-bold">$${soldPrice.toFixed(2)}</td>
        <td class="py-3 px-4 text-right font-black text-blue-600">$${totalPrice.toFixed(2)}</td>
        <td class="py-3 px-3"><span class="inline-flex items-center gap-1.5 ${statusClass}">${invoicesEscape(statusLabel)}</span>
            ${balance > 0.009 ? `<span class="block text-[10px] text-orange-500 font-semibold">Due: $${balance.toFixed(2)}</span>` : ''}</td>
        <td class="py-3 px-4 text-slate-700">${invoicesEscape(item.created_by || 'Admin')}</td>
        <td class="py-3 px-3 text-slate-500">${invoicesEscape(dateLabel)}</td>
        <td class="py-3 px-4 text-center"><div class="inline-flex items-center gap-1">
            <button type="button" data-lazy-action="view" data-tx="${invoicesEscape(txKey)}" class="p-1.5 rounded-lg bg-blue-50 text-blue-600" title="View Sold Products">View</button>
            <button type="button" data-lazy-action="print" data-tx="${invoicesEscape(txKey)}" class="p-1.5 rounded-lg bg-slate-50 text-slate-600" title="Print Invoice">Print</button>
            <button type="button" data-lazy-action="edit" data-id="${id}" data-name="${invoicesEscape(name)}" data-qty="${qty}" data-price="${soldPrice}" class="p-1.5 rounded-lg bg-amber-50 text-amber-600" title="Edit Sale Item">Edit</button>
            ${item.sale_type === 'product' && availableQty > 0 ? `<button type="button" data-lazy-action="return" data-id="${id}" data-name="${invoicesEscape(name)}" data-qty="${availableQty}" class="p-1.5 rounded-lg bg-orange-50 text-orange-600" title="Return Sales Item">Return</button>` : ''}
            <button type="button" data-lazy-action="delete" data-id="${id}" data-name="${invoicesEscape(name)}" class="p-1.5 rounded-lg bg-red-50 text-red-600" title="Delete">Delete</button>
        </div></td>`;
    return row;
}

document.getElementById('invoices-tbody')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-lazy-action]');
    if (!button) return;
    const { lazyAction, tx, id, name, qty, price } = button.dataset;
    if (lazyAction === 'view') openSoldProductsModal(tx);
    if (lazyAction === 'print') printInvoiceDirect(tx);
    if (lazyAction === 'edit') openEditSaleModal(Number(id), name, Number(qty), Number(price));
    if (lazyAction === 'return') returnSaleItemRow(Number(id), name, Number(qty));
    if (lazyAction === 'delete') deleteSaleItemRow(Number(id), name);
});

document.getElementById('invoices-filter-form')?.addEventListener('submit', () => {
    window.clearLazyListCache('invoices');
});

// ── 1. MODAL: SOLD PRODUCTS (Screenshot 3) ──────────────────────────────────
function openSoldProductsModal(txKey) {
    activeTxKey = txKey;
    const data = transMap[txKey];
    if (!data) {
        alert("Transaction record #" + txKey + " not found.");
        return;
    }

    // Set Modal Header & Pills
    const returnStatusLabel = data.returnStatus === 'full'
        ? 'RETURNED'
        : (data.returnStatus === 'partial' ? 'PARTIALLY RETURNED' : '');
    document.getElementById('sp-modal-title').textContent =
        "Sold Products • Transaction " + data.txId + (returnStatusLabel ? " • " + returnStatusLabel : "");
    document.getElementById('sp-cust-name').textContent = data.customerName || 'Walk-In Customer';
    document.getElementById('sp-cust-phone').textContent = data.customerPhone || 'N/A';
    
    // Format Date & Time
    let dateStr = data.createdAt || data.date;
    try {
        const d = new Date(dateStr);
        if (!isNaN(d.getTime())) {
            dateStr = d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' + d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
        }
    } catch(e) {}
    document.getElementById('sp-date-time').textContent = dateStr;

    // Total Items count
    let totalPcs = 0;
    const tbody = document.getElementById('sp-items-tbody');
    tbody.innerHTML = '';

    if (data.items && data.items.length > 0) {
        data.items.forEach((item, idx) => {
            totalPcs += item.qty;
            const tr = document.createElement('tr');
            tr.className = 'hover:bg-slate-50/70 transition-colors';
            tr.innerHTML = `
                <td class="py-2.5 px-2 text-slate-500 font-bold">${idx + 1}</td>
                <td class="py-2.5 px-2">
                    <span class="font-bold text-slate-900 block">${esc(item.name)}</span>
                    <span class="text-[10px] text-slate-400 block">Item Ref: ${esc(item.txId)}</span>
                </td>
                <td class="py-2.5 px-2 text-center">
                    <span class="inline-block bg-slate-100 text-slate-700 px-2 py-0.5 rounded text-[11px] font-bold border border-slate-200">
                        ${item.qty} ${esc(item.unit)}
                    </span>
                </td>
                <td class="py-2.5 px-2 text-right font-bold text-slate-700">$${parseFloat(item.soldPrice).toFixed(2)}</td>
                <td class="py-2.5 px-2 text-right font-black text-blue-600">$${parseFloat(item.totalPrice).toFixed(2)}</td>
            `;
            tbody.appendChild(tr);
        });
    }

    document.getElementById('sp-total-items-badge').textContent = `${data.items.length} items (${totalPcs} pcs)`;

    // Summary Totals
    document.getElementById('sp-sum-subtotal').textContent = '$' + parseFloat(data.subtotal).toFixed(2);
    document.getElementById('sp-sum-discount').textContent = '$' + parseFloat(data.discount).toFixed(2);
    document.getElementById('sp-sum-net').textContent = '$' + parseFloat(data.totalSale).toFixed(2);
    document.getElementById('sp-sum-paid').textContent = '$' + parseFloat(data.paidAmount).toFixed(2);
    document.getElementById('sp-sum-balance').textContent = '$' + parseFloat(data.balance).toFixed(2);

    // Unhide modal
    document.getElementById('sold-products-modal').classList.remove('hidden');
    lucide.createIcons();
}

function closeSoldProductsModal() {
    document.getElementById('sold-products-modal').classList.add('hidden');
}

function printInvoiceFromCurrentModal() {
    if (!activeTxKey) return;
    closeSoldProductsModal();
    printInvoiceDirect(activeTxKey);
}


// ── 2. VIEW / PRINT INVOICE ──────────────────────────────────────────────────
function printInvoiceDirect(txKey) {
    const data = transMap[txKey];
    if (!data) {
        alert("Transaction record #" + txKey + " not found.");
        return;
    }

    const paid    = parseFloat(data.paidAmount) || 0;
    const total   = parseFloat(data.totalSale)  || 0;
    const balance = parseFloat(data.balance)    || 0;

    // Format date nicely  e.g. 10/10/2026
    let dateStr = data.date || '';
    try {
        const d = new Date(dateStr);
        if (!isNaN(d.getTime())) {
            dateStr = d.toLocaleDateString('en-GB', { day:'2-digit', month:'2-digit', year:'numeric' });
        }
    } catch(e) {}

    document.getElementById('print-inv-num').textContent      = data.cleanTx;
    document.getElementById('print-inv-date').textContent     = dateStr;
    document.getElementById('print-inv-method').textContent   = data.paymentMethod || 'Cash';
    document.getElementById('print-inv-customer').textContent = (data.customerName || 'Walk-In Customer').toUpperCase();
    document.getElementById('print-inv-cashier').textContent  = data.cashier || 'Admin';
    document.getElementById('print-inv-branch').textContent   = data.branch  || 'Boorama Branch';

    // ── Populate items ──
    const tbody = document.getElementById('print-inv-items-body');
    tbody.innerHTML = '';
    if (data.items && data.items.length > 0) {
        data.items.forEach((item, idx) => {
            const tr = document.createElement('tr');
            tr.style.cssText = 'border-bottom:1px solid #f1f5f9;';
            tr.innerHTML = `
                <td style="padding:8px 10px; text-align:center; color:#94a3b8; font-weight:700;">${idx + 1}</td>
                <td style="padding:8px 10px; font-weight:700; color:#0f172a;">${esc(item.name)}</td>
                <td style="padding:8px 10px; text-align:center; color:#334155;">${item.qty} ${esc(item.unit)}</td>
                <td style="padding:8px 10px; text-align:right; font-weight:700; color:#334155;">$${parseFloat(item.soldPrice).toFixed(2)}</td>
                <td style="padding:8px 10px; text-align:right; font-weight:900; color:#1e293b;">$${parseFloat(item.totalPrice).toFixed(2)}</td>
            `;
            tbody.appendChild(tr);
        });
    } else {
        const tr = document.createElement('tr');
        tr.innerHTML = `<td colspan="5" style="padding:16px; text-align:center; color:#94a3b8; font-style:italic;">No items recorded.</td>`;
        tbody.appendChild(tr);
    }

    // ── Payment Status Stamp (3 tiers) ──
    const stampBox = document.getElementById('print-stamp-box');
    if (data.returnStatus === 'full') {
        stampBox.innerHTML = `
            <div style="display:inline-flex; align-items:center; gap:6px; border:2px dashed #dc2626; color:#b91c1c; background:rgba(254,226,226,0.65); border-radius:12px; padding:8px 20px; font-weight:900; font-size:13px; text-transform:uppercase; letter-spacing:2px; transform:rotate(-3deg);">
                RETURNED
            </div>`;
    } else if (data.returnStatus === 'partial') {
        stampBox.innerHTML = `
            <div style="display:inline-flex; align-items:center; gap:6px; border:2px dashed #f97316; color:#c2410c; background:rgba(255,237,213,0.65); border-radius:12px; padding:8px 20px; font-weight:900; font-size:13px; text-transform:uppercase; letter-spacing:2px; transform:rotate(-3deg);">
                PARTIALLY RETURNED
            </div>`;
    } else if (paid <= 0) {
        // NOT PAID — red
        stampBox.innerHTML = `
            <div style="display:inline-flex; align-items:center; gap:6px; border:2px dashed #dc2626; color:#dc2626; background:rgba(254,226,226,0.5); border-radius:12px; padding:8px 20px; font-weight:900; font-size:13px; text-transform:uppercase; letter-spacing:2px; transform:rotate(-3deg);">
                ✕ NOT PAID
            </div>`;
    } else if (paid > 0 && balance > 0) {
        // PARTIAL — orange
        stampBox.innerHTML = `
            <div style="display:inline-flex; align-items:center; gap:6px; border:2px dashed #f97316; color:#ea580c; background:rgba(255,237,213,0.5); border-radius:12px; padding:8px 20px; font-weight:900; font-size:13px; text-transform:uppercase; letter-spacing:2px; transform:rotate(-3deg);">
                ⏳ PARTIAL
            </div>`;
    } else {
        // PAID — green
        stampBox.innerHTML = `
            <div style="display:inline-flex; align-items:center; gap:6px; border:2px dashed #059669; color:#059669; background:rgba(209,250,229,0.5); border-radius:12px; padding:8px 20px; font-weight:900; font-size:13px; text-transform:uppercase; letter-spacing:2px; transform:rotate(-3deg);">
                ✓ PAID
            </div>`;
    }

    // ── Note ──
    document.getElementById('print-inv-note').textContent =
        data.notes ? ('Note: ' + data.notes) : '';

    // ── Totals ──
    document.getElementById('print-subtotal').textContent = '$' + parseFloat(data.subtotal).toFixed(2);
    document.getElementById('print-total').textContent    = '$' + total.toFixed(2);
    document.getElementById('print-paid').textContent     = '$' + paid.toFixed(2);

    // Balance color: green if zero, red if owing
    const balanceEl = document.getElementById('print-balance');
    balanceEl.textContent = '$' + balance.toFixed(2);
    balanceEl.style.color = balance <= 0 ? '#059669' : '#dc2626';

    // ── Show and print ──
    const printContainer = document.getElementById('invoice-print-container');
    printContainer.classList.remove('hidden');
    window.print();
    setTimeout(() => { printContainer.classList.add('hidden'); }, 1000);
}


// ── 3. EDIT SALE ITEM ───────────────────────────────────────────────────────
function openEditSaleModal(id, name, qty, price) {
    document.getElementById('edit-item-id').value = id;
    document.getElementById('edit-product-name').value = name;
    document.getElementById('edit-qty').value = qty;
    document.getElementById('edit-price').value = price;

    document.getElementById('edit-sale-modal').classList.remove('hidden');
    lucide.createIcons();
}

function closeEditSaleModal() {
    document.getElementById('edit-sale-modal').classList.add('hidden');
}

function submitEditSaleForm(e) {
    e.preventDefault();
    const id = document.getElementById('edit-item-id').value;
    const productName = document.getElementById('edit-product-name').value.trim();
    const qty = parseInt(document.getElementById('edit-qty').value);
    const soldPrice = parseFloat(document.getElementById('edit-price').value);

    fetch('api/edit_sale_item.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            id,
            product_name: productName,
            qty,
            sold_price: soldPrice,
            csrf_token: <?= json_encode(ErpSecurity::csrfToken()) ?>
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            window.clearLazyListCache('invoices');
            window.clearLazyListCache('dashboard_recent_sales');
            window.clearLazyListCache('customer_balance_report');
            window.clearLazyListCache('customer_history_invoices');
            window.clearLazyListCache('inventory');
            window.clearLazyListCache('low_inventory');
            window.clearLazyListCache('customers');
            closeEditSaleModal();
            location.reload();
        } else {
            alert('Error updating sale item: ' + (res.error || 'Unknown error'));
        }
    })
    .catch(() => alert('Network error while updating sale item.'));
}


// ── 4. RETURN SALE ITEM ─────────────────────────────────────────────────────
function returnSaleItemRow(id, name, qty) {
    if (!confirm(`Return ${qty} qty of "${name}"?\nThis will restore the product stock into inventory.`)) {
        return;
    }

    fetch('api/return_sale_item.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, qty, csrf_token: <?= json_encode(ErpSecurity::csrfToken()) ?> })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            window.clearLazyListCache('invoices');
            window.clearLazyListCache('dashboard_recent_sales');
            window.clearLazyListCache('customer_balance_report');
            window.clearLazyListCache('customer_history_invoices');
            window.clearLazyListCache('inventory');
            window.clearLazyListCache('low_inventory');
            window.clearLazyListCache('customers');
            // Remove row from DOM immediately — no page reload needed
            const row = document.getElementById('sale-row-' + id);
            if (row) {
                row.style.transition = 'opacity 0.3s';
                row.style.opacity = '0';
                setTimeout(() => row.remove(), 300);
            }
            // Show brief toast/alert
            const toast = document.createElement('div');
            toast.className = 'fixed bottom-5 right-5 z-50 bg-emerald-600 text-white text-sm font-bold px-5 py-3 rounded-xl shadow-lg';
            toast.textContent = `Return ${res.return_no} posted. $${res.balance_applied} applied to invoice balance; $${res.refund_paid} refunded. Stock restored.`;
            document.body.appendChild(toast);
            setTimeout(() => toast.remove(), 3500);
            setTimeout(() => location.reload(), 900);
        } else {
            alert('Error returning item: ' + (res.error || 'Failed to return.'));
        }
    })
    .catch(() => alert('Network error while returning item.'));
}


// ── 5. DELETE SALE ITEM ─────────────────────────────────────────────────────
function deleteSaleItemRow(id, name) {
    if (!confirm(`Are you sure you want to permanently delete "${name}" from this transaction?\nThis cannot be undone.`)) {
        return;
    }

    fetch('api/delete_sale_item.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            window.clearLazyListCache('invoices');
            window.clearLazyListCache('dashboard_recent_sales');
            window.clearLazyListCache('customer_balance_report');
            window.clearLazyListCache('customer_history_invoices');
            window.clearLazyListCache('inventory');
            window.clearLazyListCache('low_inventory');
            window.clearLazyListCache('customers');
            location.reload();
        } else {
            alert('Error deleting item: ' + (res.error || 'Failed to delete.'));
        }
    })
    .catch(() => alert('Network error while deleting item.'));
}


// ── Search all invoice rows through the chunk endpoint ───────────────────────
const initialInvoicesTbodyHtml = document.getElementById('invoices-tbody')?.innerHTML || '';
function filterLedgerTable(query) {
    clearTimeout(invoiceSearchTimer);
    const trimmed = query.trim();
    const pagFooter = document.getElementById('invoices-pag-footer');
    const searchFooter = document.getElementById('invoices-search-footer');
    if (trimmed === '') {
        const tbody = document.getElementById('invoices-tbody');
        if (tbody) tbody.innerHTML = initialInvoicesTbodyHtml;
        if (pagFooter) pagFooter.classList.remove('hidden');
        if (searchFooter) searchFooter.classList.add('hidden');
        window.lucide?.createIcons();
        return;
    }
    if (pagFooter) pagFooter.classList.add('hidden');
    if (searchFooter) searchFooter.classList.remove('hidden');
    invoiceSearchTimer = setTimeout(() => {
        if (!invoicesLoader) return;
        invoicesLoader.reset({
            ...invoiceListParams,
            q: trimmed,
        });
    }, 250);
}

// ── Client-side Table Sort ──────────────────────────────────────────────────
function sortInvoicesTable(colIdx) {
    const table = document.getElementById("invoices-ledger-table");
    let rows, switching, i, x, y, shouldSwitch, dir, switchcount = 0;
    switching = true;
    dir = "asc";
    while (switching) {
        switching = false;
        rows = table.rows;
        for (i = 1; i < (rows.length - 1); i++) {
            shouldSwitch = false;
            x = rows[i].getElementsByTagName("TD")[colIdx];
            y = rows[i + 1].getElementsByTagName("TD")[colIdx];
            if (!x || !y) continue;
            let xVal = x.textContent.trim().replace('$', '').replace('#', '');
            let yVal = y.textContent.trim().replace('$', '').replace('#', '');
            let xNum = parseFloat(xVal);
            let yNum = parseFloat(yVal);

            if (!isNaN(xNum) && !isNaN(yNum)) {
                if (dir == "asc" && xNum > yNum) { shouldSwitch = true; break; }
                if (dir == "desc" && xNum < yNum) { shouldSwitch = true; break; }
            } else {
                if (dir == "asc" && xVal.toLowerCase() > yVal.toLowerCase()) { shouldSwitch = true; break; }
                if (dir == "desc" && xVal.toLowerCase() < yVal.toLowerCase()) { shouldSwitch = true; break; }
            }
        }
        if (shouldSwitch) {
            rows[i].parentNode.insertBefore(rows[i + 1], rows[i]);
            switching = true;
            switchcount++;
        } else {
            if (switchcount == 0 && dir == "asc") {
                dir = "desc";
                switching = true;
            }
        }
    }
}

function esc(str) {
    if (!str) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
}

const invoiceListParams = <?= json_encode([
    'branch' => $currentBranch,
    'customer' => $filterCustomer,
    'phone' => $filterPhone,
    'product' => $filterProduct,
    'method' => $filterMethod,
    'cashier' => $filterCashier,
    'start_date' => $filterStartDate,
    'end_date' => $filterEndDate,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

invoicesLoader = window.initLazyList({
    endpoint: 'api/list_invoices.php',
    cacheNamespace: 'invoices',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'invoices-ledger-table',
    infoId: 'invoices-list-info',
    buttonId: 'invoices-load-more',
    initialCount: <?= count($items) ?>,
    total: <?= $totalItemsCount ?>,
    hasMore: false,
    params: invoiceListParams,
    renderRow: renderInvoiceRow,
    onError: (error) => alert(`Could not load more invoices: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
