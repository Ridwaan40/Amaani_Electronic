<?php
require_once __DIR__ . '/backend/bootstrap.php';
ErpSecurity::startSession();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}
ErpAuth::requireUser();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/report_chrome.php';

$pdo            = getDB();
$currentBranch  = trim((string) ($_GET['branch'] ?? ($_SESSION['user']['branch'] ?? 'Boorama Branch')));
if ($currentBranch === '') {
    $currentBranch = 'Boorama Branch';
}

$isErp          = defined('DB_NAME') && DB_NAME === 'erp';
$selectedCustId = intval($_GET['customer_id'] ?? 0);
$searchQuery    = trim((string) ($_GET['q'] ?? ''));
$tableSearch    = trim((string) ($_GET['table_search'] ?? ''));
$perPageRaw     = $_GET['per_page'] ?? '10';
$perPage        = ($perPageRaw === 'all') ? 10000 : max(10, intval($perPageRaw));
$page           = max(1, intval($_GET['page'] ?? 1));
$sortCol        = $_GET['sort'] ?? 'balance';
$sortDir        = (($_GET['dir'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';
$isPrint        = (($_GET['print'] ?? '') === '1');
$isExport       = (($_GET['export'] ?? '') === 'csv');

$allowedSorts = [
    'name'    => 'c.name',
    'phone'   => 'c.phone',
    'address' => 'c.address',
    'balance' => $isErp ? 'c.current_balance' : 'c.balance',
];
$orderExpr = ($allowedSorts[$sortCol] ?? ($isErp ? 'c.current_balance' : 'c.balance')) . ' ' . $sortDir . ', c.name ASC';

$balCol  = $isErp ? 'c.current_balance' : 'c.balance';
$delCond = $isErp ? 'c.deleted_at IS NULL' : '1=1';

// Build filtered query
$where  = [$delCond];
$params = [];
if ($currentBranch !== 'All Branches') {
    if ($isErp) {
        $where[] = "(b.name = ? OR c.home_branch_id IS NULL)";
        $params[] = $currentBranch;
    } else {
        $where[] = "c.branch = ?";
        $params[] = $currentBranch;
    }
}
if ($selectedCustId > 0) {
    $where[] = "c.id = ?";
    $params[] = $selectedCustId;
} elseif ($searchQuery !== '') {
    $kw = '%' . $searchQuery . '%';
    $where[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(c.address, '') LIKE ?)";
    array_push($params, $kw, $kw, $kw);
} else {
    $where[] = "{$balCol} > 0";
}
if ($tableSearch !== '') {
    $tkw = '%' . $tableSearch . '%';
    $where[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(c.address, '') LIKE ? OR CAST({$balCol} AS CHAR) LIKE ?)";
    array_push($params, $tkw, $tkw, $tkw, $tkw);
}

$joinSql = $isErp ? "LEFT JOIN branches b ON b.id = c.home_branch_id" : "";
$fromSql = "FROM customers c {$joinSql}";
$whereSql = implode(' AND ', $where);
$countStmt = $pdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
$countStmt->execute($params);
$totalCount = (int) $countStmt->fetchColumn();

$balanceStmt = $pdo->prepare("SELECT COALESCE(SUM({$balCol}), 0) {$fromSql} WHERE {$whereSql}");
$balanceStmt->execute($params);
$totalBalance = (float) $balanceStmt->fetchColumn();

$selectSql = "SELECT c.id, c.code, c.name, COALESCE(c.phone, '0') AS phone, "
    . "COALESCE(c.address, 'Boorama') AS address, {$balCol} AS balance "
    . "{$fromSql} WHERE {$whereSql} ORDER BY {$orderExpr}";

$userDisplay = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$buildUrl = static function (array $overrides) use ($currentBranch, $selectedCustId, $searchQuery, $tableSearch, $perPageRaw, $sortCol, $sortDir, $page): string {
    $q = array_merge([
        'branch'       => $currentBranch,
        'customer_id'  => $selectedCustId ?: '',
        'q'            => $searchQuery,
        'table_search' => $tableSearch,
        'per_page'     => $perPageRaw,
        'sort'         => $sortCol,
        'dir'          => strtolower($sortDir),
        'page'         => $page,
    ], $overrides);
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'customer_balance_report.php?' . http_build_query($q);
};

// Handle Excel/CSV download before rendering layout
if ($isExport) {
    $exportStmt = $pdo->prepare($selectSql);
    $exportStmt->execute($params);
    $allCustomers = $exportStmt->fetchAll(PDO::FETCH_ASSOC);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="customer_balances_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Customer Name', 'Phone', 'Address', 'Balance']);
    foreach ($allCustomers as $c) {
        fputcsv($out, [
            $c['name'],
            $c['phone'] !== '' ? $c['phone'] : '0',
            $c['address'] !== '' ? $c['address'] : 'Boorama',
            number_format(floatval($c['balance']), 2, '.', ''),
        ]);
    }
    fputcsv($out, ['Total:', '', '', number_format($totalBalance, 2, '.', '')]);
    fclose($out);
    exit;
}

// Standalone printable A4 layout (matches expense_report.php / liability_report.php print sheet)
if ($isPrint) {
    $printStmt = $pdo->prepare($selectSql);
    $printStmt->execute($params);
    $allPrintRows = $printStmt->fetchAll(PDO::FETCH_ASSOC);
    $printRows = [];
    foreach ($allPrintRows as $r) {
        $printRows[] = [
            $r['name'],
            $r['phone'] !== '' ? $r['phone'] : '0',
            $r['address'] !== '' ? $r['address'] : 'Boorama',
            '$' . number_format(floatval($r['balance']), 2),
        ];
    }
    renderStandaloneReportPrintPage([
        'page_title'   => 'Customer Balances Report',
        'report_title' => 'CUSTOMER BALANCES REPORT',
        'back_label'   => 'Back to Customer Balances',
        'back_url'     => $buildUrl(['print' => null, 'page' => null]),
        'start_date'   => '',
        'end_date'     => '',
        'user_display' => $userDisplay,
        'columns'      => [
            ['label' => 'Customer Name', 'width' => '40%', 'align' => 'text-left'],
            ['label' => 'Phone',         'width' => '22%', 'align' => 'text-left'],
            ['label' => 'Address',       'width' => '20%', 'align' => 'text-left'],
            ['label' => 'Balance',       'width' => '18%', 'align' => 'text-left', 'bold' => true],
        ],
        'rows'         => $printRows,
        'footer_cells' => [
            ['colspan' => 3, 'align' => 'text-left', 'text' => 'Total:'],
            ['colspan' => 1, 'align' => 'text-left', 'text' => '$' . number_format($totalBalance, 2)],
        ],
    ]);
}

// Customer selector list (customers with positive balance first, matching "-- All Customers with Balance --")
$custOptionsStmt = $pdo->query("
    SELECT c.id, c.name, COALESCE(c.phone, '') AS phone, {$balCol} AS balance
    FROM customers c
    WHERE {$delCond} AND {$balCol} > 0
    ORDER BY {$balCol} DESC, c.name ASC
");
$customerOptions = $custOptionsStmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$page = 1;
$initialStmt = $pdo->prepare($selectSql . ' LIMIT 80');
$initialStmt->execute($params);
$pagedRows = $initialStmt->fetchAll(PDO::FETCH_ASSOC);
$printUrl  = $buildUrl(['print' => '1', 'page' => null]);
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Page Heading matching Screenshot 3 -->
    <div class="no-print">
        <h1 class="text-base font-black text-slate-800 tracking-tight">Balances Report</h1>
        <p class="text-[11px] text-slate-500 font-medium">Manage Your Customer Balances Report</p>
    </div>

    <!-- Top Filter Card matching Screenshot 3 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-4 no-print">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-slate-100">
            <div class="flex items-center gap-2 text-xs font-black text-[#c00000]">
                <i data-lucide="sliders-horizontal" class="w-4 h-4"></i>
                <span>Customer Balances Filter</span>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                <a href="customer_balance_report.php?branch=<?= urlencode($currentBranch) ?>"
                   class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold flex items-center gap-1">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                    <span>Reset</span>
                </a>
                <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openCustomerBalancePrint(event)"
                   class="px-3 py-1.5 rounded-lg border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold flex items-center gap-1 cursor-pointer">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print</span>
                </a>
                <a href="<?= htmlspecialchars($buildUrl(['export' => 'csv', 'page' => null])) ?>"
                   class="px-3 py-1.5 rounded-lg border border-emerald-600/30 bg-white hover:bg-emerald-50 text-emerald-700 font-bold flex items-center gap-1">
                    <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                    <span>Excel</span>
                </a>
                <a href="<?= htmlspecialchars($printUrl) ?>" target="_blank" onclick="return openCustomerBalancePrint(event)"
                   class="px-3 py-1.5 rounded-lg border border-red-200 bg-red-50 hover:bg-red-100 text-red-700 font-bold flex items-center gap-1 cursor-pointer">
                    <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                    <span>PDF</span>
                </a>
            </div>
        </div>

        <form method="GET" id="customer-balance-filter-form" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end text-xs">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <input type="hidden" name="per_page" value="<?= htmlspecialchars($perPageRaw) ?>">

            <div class="md:col-span-5">
                <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1.5">
                    <i data-lucide="users" class="w-3.5 h-3.5 text-blue-600"></i>
                    <span>Select Customer From List</span>
                </label>
                <select name="customer_id" onchange="if (parseInt(this.value, 10) > 0) { window.location.href = 'customer_history_report.php?customer_id=' + encodeURIComponent(this.value) + '&branch=<?= urlencode($currentBranch) ?>'; } else { this.form.submit(); }"
                        class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium text-slate-700">
                    <option value="0">-- All Customers with Balance --</option>
                    <?php foreach ($customerOptions as $co): ?>
                        <option value="<?= intval($co['id']) ?>" <?= $selectedCustId === intval($co['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($co['name']) ?> ($<?= number_format(floatval($co['balance']), 2) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:col-span-1 flex items-center justify-center pb-2">
                <span class="px-2 py-0.5 rounded bg-slate-100 border border-slate-200 text-[10px] font-black text-slate-500">OR</span>
            </div>

            <div class="md:col-span-4">
                <label class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 mb-1.5">
                    <i data-lucide="search" class="w-3.5 h-3.5 text-blue-600"></i>
                    <span>Search By Name Or Phone</span>
                </label>
                <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Type customer name or phone..."
                       class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-white focus:border-emerald-600 outline-none font-medium">
            </div>

            <div class="md:col-span-2">
                <button type="submit"
                        class="w-full py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs shadow-xs flex items-center justify-center gap-1.5 cursor-pointer">
                    <i data-lucide="search" class="w-3.5 h-3.5"></i>
                    <span>Search</span>
                </button>
            </div>
        </form>
    </div>

    <!-- Balances Table Card matching Screenshot 3 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 space-y-4">

        <!-- Table Top Controls -->
        <div class="flex flex-wrap items-center justify-between gap-3 text-xs no-print">
            <span class="text-slate-500 font-medium">Customer balances matching the selected filters</span>
            <div>
                <input type="text" id="live-balance-search" placeholder="Search in table..."
                       class="px-3.5 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:border-emerald-600 w-56">
            </div>
        </div>

        <!-- Data Table -->
        <div class="overflow-x-auto border border-slate-200 rounded-lg">
            <table class="w-full text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-[#c00000] font-black text-[11px] border-b border-slate-200">
                        <?php
                        $cols = [
                            'name'    => ['label' => 'Customer Name', 'align' => 'text-left'],
                            'phone'   => ['label' => 'Phone', 'align' => 'text-left'],
                            'address' => ['label' => 'Address', 'align' => 'text-left'],
                            'balance' => ['label' => 'Balance', 'align' => 'text-left'],
                        ];
                        foreach ($cols as $ck => $cm):
                            $nextDir = ($sortCol === $ck && $sortDir === 'DESC') ? 'asc' : 'desc';
                        ?>
                            <th class="py-2.5 px-4 <?= $cm['align'] ?> border-r last:border-r-0 border-slate-200">
                                <a href="<?= htmlspecialchars($buildUrl(['sort' => $ck, 'dir' => $nextDir, 'page' => 1])) ?>"
                                   class="flex items-center justify-between gap-2 hover:text-red-800">
                                    <span><?= $cm['label'] ?></span>
                                    <span class="text-slate-300 text-[10px]">&#8597;</span>
                                </a>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody id="balance-report-tbody" class="divide-y divide-slate-200">
                    <?php if (empty($pagedRows)): ?>
                        <tr>
                            <td colspan="4" class="py-8 text-center text-slate-400 italic">No customers found with matching balance criteria.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($pagedRows as $row): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 border-r border-slate-200">
                                    <a href="customer_history_report.php?customer_id=<?= intval($row['id']) ?>&branch=<?= urlencode($currentBranch) ?>"
                                       title="View Customer History Report"
                                       class="inline-flex items-center gap-1.5 font-bold text-blue-600 hover:text-blue-800 hover:underline">
                                        <span><?= htmlspecialchars($row['name']) ?></span>
                                        <i data-lucide="rotate-ccw" class="w-3 h-3 text-cyan-600"></i>
                                    </a>
                                </td>
                                <td class="py-2.5 px-4 text-slate-600 font-mono border-r border-slate-200">
                                    <?= htmlspecialchars($row['phone'] !== '' ? $row['phone'] : '0') ?>
                                </td>
                                <td class="py-2.5 px-4 text-slate-600 border-r border-slate-200">
                                    <?= htmlspecialchars($row['address'] !== '' ? $row['address'] : 'Boorama') ?>
                                </td>
                                <td class="py-2.5 px-4 font-mono font-bold text-slate-900">
                                    $<?= number_format(floatval($row['balance']), 2) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-200/90 border-t-2 border-b-2 border-[#c00000] font-black text-xs">
                        <td colspan="3" class="py-2.5 px-4 text-left text-slate-800 border-r border-slate-300">Total:</td>
                        <td class="py-2.5 px-4 font-mono text-slate-900">$<?= number_format($totalBalance, 2) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- Pagination Row -->
        <div class="flex flex-wrap items-center justify-between gap-3 text-[11px] text-slate-500 font-medium no-print">
            <span id="balance-report-list-info"></span>
            <button type="button" id="balance-report-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">Load more</button>
        </div>

        <!-- Bottom Report Footer Strip -->
        <div class="pt-4 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2 text-[9px] text-slate-400">
            <div>
                <span class="font-black text-[#c00000]">AMAANI ELECTRONICS</span>
                <span class="mx-1">&bull;</span>
                <span class="italic">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</span>
            </div>
            <div class="font-semibold text-slate-500">
                Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="text-emerald-600 font-bold">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="text-amber-600 font-bold">eDahab: 721118</span>
            </div>
            <div>
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
            </div>
        </div>

    </div>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
function escapeBalanceReportValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function renderBalanceReportRow(customer) {
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50/70';
    row.innerHTML = `
        <td class="py-2.5 px-4 border-r border-slate-200"><a href="customer_history_report.php?customer_id=${Number(customer.id)}&branch=${encodeURIComponent(<?= json_encode($currentBranch, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)}" title="View Customer History Report" class="inline-flex items-center gap-1.5 font-bold text-blue-600 hover:text-blue-800 hover:underline"><span>${escapeBalanceReportValue(customer.name)}</span><i data-lucide="rotate-ccw" class="w-3 h-3 text-cyan-600"></i></a></td>
        <td class="py-2.5 px-4 text-slate-600 font-mono border-r border-slate-200">${escapeBalanceReportValue(customer.phone || '0')}</td>
        <td class="py-2.5 px-4 text-slate-600 border-r border-slate-200">${escapeBalanceReportValue(customer.address || 'Boorama')}</td>
        <td class="py-2.5 px-4 font-mono font-bold text-slate-900">$${Number(customer.balance || 0).toFixed(2)}</td>`;
    return row;
}

const balanceReportList = window.initLazyList({
    endpoint: 'api/list_customer_balances.php',
    cacheNamespace: 'customer_balance_report',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'balance-report-tbody',
    infoId: 'balance-report-list-info',
    buttonId: 'balance-report-load-more',
    initialCount: <?= count($pagedRows) ?>,
    total: <?= $totalCount ?>,
    hasMore: <?= $totalCount > count($pagedRows) ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'branch' => $currentBranch,
        'customer_id' => $selectedCustId,
        'q' => $searchQuery,
        'sort' => $sortCol,
        'dir' => strtolower($sortDir),
        'table_search' => '',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: renderBalanceReportRow,
    onRows: () => window.lucide?.createIcons(),
    onError: (error) => alert(`Could not load more customer balances: ${error.message}`),
});

let balanceSearchTimer;
document.getElementById('live-balance-search')?.addEventListener('input', (event) => {
    window.clearTimeout(balanceSearchTimer);
    balanceSearchTimer = window.setTimeout(() => {
        const params = {
            branch: <?= json_encode($currentBranch, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            customer_id: <?= $selectedCustId ?>,
            q: <?= json_encode($searchQuery, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            sort: <?= json_encode($sortCol, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            dir: <?= json_encode(strtolower($sortDir), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            table_search: event.target.value,
        };
        balanceReportList?.reset(params);
    }, 250);
});

function openCustomerBalancePrint(e) {
    if (e) e.preventDefault();
    const form = document.getElementById('customer-balance-filter-form');
    const params = new URLSearchParams();
    if (form) {
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !(k === 'customer_id' && val === '0')) {
                params.set(k, val);
            }
        }
    }
    const tableSearchInput = document.getElementById('live-balance-search');
    if (tableSearchInput && tableSearchInput.value.trim() !== '') {
        params.set('table_search', tableSearchInput.value.trim());
    }
    params.set('sort', <?= json_encode($sortCol, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
    params.set('dir', <?= json_encode(strtolower($sortDir), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
    params.set('print', '1');
    window.open('customer_balance_report.php?' + params.toString(), '_blank');
    return false;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
