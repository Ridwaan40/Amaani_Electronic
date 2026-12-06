<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$startDate  = trim($_GET['start_date'] ?? date('Y-m-01'));
$endDate    = trim($_GET['end_date'] ?? date('Y-m-d'));
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$techFilter = intval($_GET['technician'] ?? 0);
$jobStatus  = trim($_GET['status'] ?? 'All Statuses');
$searchKey  = trim($_GET['search'] ?? '');

$isErp = defined('DB_NAME') && DB_NAME === 'erp';
$isAllBranches = ($currentBranch === 'All Branches');

$techniciansList = [];
$jobRows         = [];
$techSummary     = [];
$ledgerRows      = [];

$totalJobs        = 0;
$totalTechCost    = 0.00;
$totalServiceRev  = 0.00;
$totalPayouts     = 0.00;
$totalBalances    = 0.00;

if ($isErp) {
    // 1. Fetch Technicians (respecting branch unless All Branches)
    $tWhere = ["1=1"];
    $tParams = [];
    if (!$isAllBranches) {
        $tWhere[] = "b.name = ?";
        $tParams[] = $currentBranch;
    }
    $tStmt = $pdo->prepare("
        SELECT t.id, t.full_name AS name, COALESCE(t.phone, '') AS phone,
               t.current_balance AS balance, t.status, COALESCE(b.name, '') AS branch_name
        FROM technicians t
        LEFT JOIN branches b ON b.id = t.branch_id
        WHERE " . implode(' AND ', $tWhere) . "
        ORDER BY t.full_name ASC
    ");
    $tStmt->execute($tParams);
    $techniciansList = $tStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($techniciansList as $tech) {
        $tid = intval($tech['id']);
        if ($techFilter > 0 && $tid !== $techFilter) {
            continue;
        }
        $totalBalances += floatval($tech['balance']);
        $techSummary[$tid] = [
            'id'           => $tid,
            'name'         => $tech['name'],
            'phone'        => $tech['phone'],
            'status'       => $tech['status'],
            'balance'      => floatval($tech['balance']),
            'jobs_count'   => 0,
            'service_rev'  => 0.00,
            'tech_cost'    => 0.00,
            'payouts'      => 0.00,
        ];
    }

    // 2. Fetch Repair Jobs & Technician Costs for period
    $jWhere = ["r.status != 'cancelled'"];
    $jParams = [];
    $statusMap = [
        'Received'    => 'received',
        'In Progress' => 'in_progress',
        'Ready'       => 'ready_for_pickup',
        'Delivered'   => 'delivered',
        'Cancelled'   => 'cancelled',
    ];
    if ($jobStatus === 'Cancelled') {
        $jWhere = ["r.status = 'cancelled'"];
    } elseif ($jobStatus !== 'All Statuses' && isset($statusMap[$jobStatus])) {
        $jWhere[] = "r.status = ?";
        $jParams[] = $statusMap[$jobStatus];
    }
    if (!$isAllBranches) {
        $jWhere[] = "b.name = ?";
        $jParams[] = $currentBranch;
    }
    if ($startDate !== '') {
        $jWhere[] = "DATE(r.intake_date) >= ?";
        $jParams[] = $startDate;
    }
    if ($endDate !== '') {
        $jWhere[] = "DATE(r.intake_date) <= ?";
        $jParams[] = $endDate;
    }
    if ($techFilter > 0) {
        $jWhere[] = "r.technician_id = ?";
        $jParams[] = $techFilter;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $jWhere[] = "(r.job_no LIKE ? OR COALESCE(c.name, '') LIKE ? OR r.device_name LIKE ? OR COALESCE(r.service_description, '') LIKE ? OR COALESCE(t.full_name, '') LIKE ?)";
        array_push($jParams, $kw, $kw, $kw, $kw, $kw);
    }

    $jStmt = $pdo->prepare("
        SELECT r.id,
               r.job_no,
               r.intake_date,
               r.technician_id,
               COALESCE(t.full_name, 'Unassigned') AS technician_name,
               COALESCE(c.name, 'Walk-In Customer') AS customer_name,
               COALESCE(c.phone, '') AS customer_phone,
               r.device_name,
               COALESCE(r.service_description, '') AS service_description,
               r.service_price,
               r.technician_cost,
               r.discount_amount,
               CASE r.status
                   WHEN 'received' THEN 'Received'
                   WHEN 'in_progress' THEN 'In Progress'
                   WHEN 'ready_for_pickup' THEN 'Ready'
                   WHEN 'delivered' THEN 'Delivered'
                   WHEN 'cancelled' THEN 'Cancelled'
                   ELSE 'Received'
               END AS status_label
        FROM repair_jobs r
        LEFT JOIN branches b ON b.id = r.branch_id
        LEFT JOIN technicians t ON t.id = r.technician_id
        LEFT JOIN customers c ON c.id = r.customer_id
        WHERE " . implode(' AND ', $jWhere) . "
        ORDER BY r.intake_date DESC, r.id DESC
    ");
    $jStmt->execute($jParams);
    $jobRows = $jStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($jobRows as $jr) {
        $totalJobs++;
        $svc = floatval($jr['service_price']);
        $tc  = floatval($jr['technician_cost']);
        $totalServiceRev += $svc;
        $totalTechCost   += $tc;

        $tid = intval($jr['technician_id'] ?? 0);
        if (!isset($techSummary[$tid])) {
            $techSummary[$tid] = [
                'id'           => $tid,
                'name'         => $tid > 0 ? $jr['technician_name'] : 'Unassigned Jobs',
                'phone'        => '',
                'status'       => $tid > 0 ? 'active' : 'inactive',
                'balance'      => 0.00,
                'jobs_count'   => 0,
                'service_rev'  => 0.00,
                'tech_cost'    => 0.00,
                'payouts'      => 0.00,
            ];
        }
        $techSummary[$tid]['jobs_count']++;
        $techSummary[$tid]['service_rev'] += $svc;
        $techSummary[$tid]['tech_cost']   += $tc;
    }

    // 3. Fetch Technician Ledger entries (payouts, earned, adjustments)
    $lWhere = ["1=1"];
    $lParams = [];
    if (!$isAllBranches) {
        $lWhere[] = "b.name = ?";
        $lParams[] = $currentBranch;
    }
    if ($startDate !== '') {
        $lWhere[] = "tl.entry_date >= ?";
        $lParams[] = $startDate;
    }
    if ($endDate !== '') {
        $lWhere[] = "tl.entry_date <= ?";
        $lParams[] = $endDate;
    }
    if ($techFilter > 0) {
        $lWhere[] = "tl.technician_id = ?";
        $lParams[] = $techFilter;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $lWhere[] = "(t.full_name LIKE ? OR COALESCE(tl.notes, '') LIKE ? OR COALESCE(r.job_no, '') LIKE ?)";
        array_push($lParams, $kw, $kw, $kw);
    }

    $lStmt = $pdo->prepare("
        SELECT tl.*,
               COALESCE(t.full_name, 'Technician') AS technician_name,
               COALESCE(r.job_no, '') AS job_no,
               COALESCE(fa.name, '') AS account_name
        FROM technician_ledger tl
        LEFT JOIN technicians t ON t.id = tl.technician_id
        LEFT JOIN branches b ON b.id = tl.branch_id
        LEFT JOIN repair_jobs r ON r.id = tl.repair_job_id
        LEFT JOIN financial_accounts fa ON fa.id = tl.financial_account_id
        WHERE " . implode(' AND ', $lWhere) . "
        ORDER BY tl.entry_date DESC, tl.id DESC
    ");
    $lStmt->execute($lParams);
    $ledgerRows = $lStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($ledgerRows as $lr) {
        if (($lr['entry_type'] ?? '') === 'payout') {
            $amt = abs(floatval($lr['amount']));
            $totalPayouts += $amt;
            $tid = intval($lr['technician_id'] ?? 0);
            if (isset($techSummary[$tid])) {
                $techSummary[$tid]['payouts'] += $amt;
            }
        }
    }
} else {
    $techniciansList = $pdo->query("SELECT id, name, COALESCE(phone, '') AS phone, balance, status FROM technicians ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($techniciansList as $tech) {
        $tid = intval($tech['id']);
        if ($techFilter > 0 && $tid !== $techFilter) {
            continue;
        }
        $totalBalances += floatval($tech['balance']);
        $techSummary[$tid] = [
            'id'           => $tid,
            'name'         => $tech['name'],
            'phone'        => $tech['phone'],
            'status'       => strtolower($tech['status'] ?? 'active'),
            'balance'      => floatval($tech['balance']),
            'jobs_count'   => 0,
            'service_rev'  => 0.00,
            'tech_cost'    => 0.00,
            'payouts'      => 0.00,
        ];
    }

    $jWhere = ["r.status != 'Cancelled'"];
    $jParams = [];
    if ($jobStatus === 'Cancelled') {
        $jWhere = ["r.status = 'Cancelled'"];
    } elseif ($jobStatus !== 'All Statuses' && $jobStatus !== '') {
        $jWhere[] = "r.status = ?";
        $jParams[] = $jobStatus;
    }
    if (!$isAllBranches) {
        $jWhere[] = "r.branch = ?";
        $jParams[] = $currentBranch;
    }
    if ($startDate !== '') {
        $jWhere[] = "DATE(COALESCE(r.intake_date, DATE(r.created_at))) >= ?";
        $jParams[] = $startDate;
    }
    if ($endDate !== '') {
        $jWhere[] = "DATE(COALESCE(r.intake_date, DATE(r.created_at))) <= ?";
        $jParams[] = $endDate;
    }
    if ($techFilter > 0) {
        $jWhere[] = "r.technician_id = ?";
        $jParams[] = $techFilter;
    }
    if ($searchKey !== '') {
        $kw = '%' . $searchKey . '%';
        $jWhere[] = "(r.job_number LIKE ? OR r.customer_name LIKE ? OR r.device_model LIKE ? OR r.service_name LIKE ? OR COALESCE(t.name, '') LIKE ?)";
        array_push($jParams, $kw, $kw, $kw, $kw, $kw);
    }

    $jStmt = $pdo->prepare("
        SELECT r.id,
               r.job_number AS job_no,
               COALESCE(r.intake_date, DATE(r.created_at)) AS intake_date,
               r.technician_id,
               COALESCE(t.name, 'Unassigned') AS technician_name,
               r.customer_name,
               r.customer_phone,
               r.device_model AS device_name,
               r.service_name AS service_description,
               r.service_cost AS service_price,
               r.technician_cost,
               r.discount AS discount_amount,
               r.status AS status_label
        FROM repair_jobs r
        LEFT JOIN technicians t ON t.id = r.technician_id
        WHERE " . implode(' AND ', $jWhere) . "
        ORDER BY intake_date DESC, r.id DESC
    ");
    $jStmt->execute($jParams);
    $jobRows = $jStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($jobRows as $jr) {
        $totalJobs++;
        $svc = floatval($jr['service_price']);
        $tc  = floatval($jr['technician_cost']);
        $totalServiceRev += $svc;
        $totalTechCost   += $tc;

        $tid = intval($jr['technician_id'] ?? 0);
        if (!isset($techSummary[$tid])) {
            $techSummary[$tid] = [
                'id'           => $tid,
                'name'         => $tid > 0 ? $jr['technician_name'] : 'Unassigned Jobs',
                'phone'        => '',
                'status'       => $tid > 0 ? 'active' : 'inactive',
                'balance'      => 0.00,
                'jobs_count'   => 0,
                'service_rev'  => 0.00,
                'tech_cost'    => 0.00,
                'payouts'      => 0.00,
            ];
        }
        $techSummary[$tid]['jobs_count']++;
        $techSummary[$tid]['service_rev'] += $svc;
        $techSummary[$tid]['tech_cost']   += $tc;
    }
}

$netLaborMargin = $totalServiceRev - $totalTechCost;
?>

<main class="flex-1 min-w-0 space-y-5">

    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-xl bg-amber-500/10 text-amber-600 flex items-center justify-center shrink-0">
                <i data-lucide="user-cog" class="w-5 h-5"></i>
            </div>
            <div>
                <h1 class="text-lg font-black text-red-600 tracking-tight">Technician Costs Report</h1>
                <p class="text-xs text-slate-400 font-medium">Analyze technician labor commissions, repair job costs, payouts, and outstanding balances</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <button type="button" onclick="window.print()" class="px-4 py-2 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-bold text-xs shadow-sm flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                <span>Print Report</span>
            </button>
            <a href="technicians.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 font-bold text-xs shadow-xs flex items-center gap-1.5">
                <i data-lucide="users" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Manage Technicians</span>
            </a>
            <a href="repair_report.php?branch=<?= urlencode($currentBranch) ?>" class="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold text-xs shadow-sm flex items-center gap-1.5">
                <i data-lucide="wrench" class="w-3.5 h-3.5"></i>
                <span>Repair Report</span>
            </a>
        </div>
    </div>

    <!-- Filters -->
    <form method="GET" class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4 space-y-3 text-xs no-print">
        <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <div>
                <label class="block font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>"
                       class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-medium">
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>"
                       class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-medium">
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Technician</label>
                <select name="technician" class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-medium bg-white">
                    <option value="0">All Technicians</option>
                    <?php foreach ($techniciansList as $tl): ?>
                        <option value="<?= intval($tl['id']) ?>" <?= $techFilter === intval($tl['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($tl['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Job Status</label>
                <select name="status" class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-medium bg-white">
                    <option value="All Statuses" <?= $jobStatus === 'All Statuses' ? 'selected' : '' ?>>All Statuses</option>
                    <?php foreach (['Received', 'In Progress', 'Ready', 'Delivered', 'Cancelled'] as $st): ?>
                        <option value="<?= $st ?>" <?= $jobStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">Search</label>
                <input type="text" name="search" value="<?= htmlspecialchars($searchKey) ?>" placeholder="Job #, customer, device, tech..."
                       class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-medium">
            </div>
        </div>
        <div class="flex items-center justify-end gap-2 pt-1">
            <a href="technician_costs_report.php?branch=<?= urlencode($currentBranch) ?>"
               class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 font-bold text-xs">
                Reset
            </a>
            <button type="submit" class="px-5 py-2 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-bold text-xs shadow-sm cursor-pointer">
                Apply Filters
            </button>
        </div>
    </form>

    <!-- 4 Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 border-l-4 border-l-red-600">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-extrabold uppercase text-slate-400 tracking-wider block">Total Technician Cost</span>
                    <span class="text-2xl font-black text-red-600 mt-1 block">$<?= number_format($totalTechCost, 2) ?></span>
                    <span class="text-[11px] text-slate-400 font-medium block mt-1"><?= number_format($totalJobs) ?> repair jobs in period</span>
                </div>
                <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center">
                    <i data-lucide="dollar-sign" class="w-5 h-5"></i>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 border-l-4 border-l-blue-600">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-extrabold uppercase text-slate-400 tracking-wider block">Service Labor Billed</span>
                    <span class="text-2xl font-black text-slate-800 mt-1 block">$<?= number_format($totalServiceRev, 2) ?></span>
                    <span class="text-[11px] <?= $netLaborMargin >= 0 ? 'text-emerald-600' : 'text-red-500' ?> font-bold block mt-1">
                        Net margin: $<?= number_format($netLaborMargin, 2) ?>
                    </span>
                </div>
                <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center">
                    <i data-lucide="wrench" class="w-5 h-5"></i>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 border-l-4 border-l-amber-500">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-extrabold uppercase text-slate-400 tracking-wider block">Period Payouts</span>
                    <span class="text-2xl font-black text-amber-600 mt-1 block">$<?= number_format($totalPayouts, 2) ?></span>
                    <span class="text-[11px] text-slate-400 font-medium block mt-1">Paid to technicians in range</span>
                </div>
                <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center">
                    <i data-lucide="banknote" class="w-5 h-5"></i>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-5 border-l-4 border-l-emerald-500">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[11px] font-extrabold uppercase text-slate-400 tracking-wider block">Payable Balances</span>
                    <span class="text-2xl font-black text-emerald-600 mt-1 block">$<?= number_format($totalBalances, 2) ?></span>
                    <span class="text-[11px] text-slate-400 font-medium block mt-1">Current accumulated balance due</span>
                </div>
                <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center">
                    <i data-lucide="wallet" class="w-5 h-5"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Table 1: Technician Summary -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-black text-slate-800">Costs Summary by Technician</h3>
                <p class="text-[11px] text-slate-400">Aggregated jobs, service fees billed, technician costs, and current payable balances</p>
            </div>
            <span class="text-[11px] text-slate-400 font-medium">
                <?= date('M d, Y', strtotime($startDate)) ?> &ndash; <?= date('M d, Y', strtotime($endDate)) ?>
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-slate-50 text-slate-600 font-black text-[10px] uppercase border-b border-slate-200">
                    <tr>
                        <th class="py-2.5 px-4">#</th>
                        <th class="py-2.5 px-4">Technician</th>
                        <th class="py-2.5 px-4">Phone</th>
                        <th class="py-2.5 px-4 text-center">Jobs</th>
                        <th class="py-2.5 px-4 text-right">Service Revenue</th>
                        <th class="py-2.5 px-4 text-right">Technician Cost</th>
                        <th class="py-2.5 px-4 text-right">Labor Margin</th>
                        <th class="py-2.5 px-4 text-right">Period Payouts</th>
                        <th class="py-2.5 px-4 text-right">Payable Balance</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($techSummary)): ?>
                        <tr>
                            <td colspan="9" class="py-6 text-center text-slate-400 italic">No technician cost records matched your filters.</td>
                        </tr>
                    <?php else: ?>
                        <?php $idx = 0; foreach ($techSummary as $ts):
                            $idx++;
                            $margin = $ts['service_rev'] - $ts['tech_cost'];
                        ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 text-slate-400 font-bold"><?= $idx ?></td>
                                <td class="py-2.5 px-4 font-bold text-slate-800"><?= htmlspecialchars($ts['name']) ?></td>
                                <td class="py-2.5 px-4 text-slate-500"><?= $ts['phone'] !== '' ? htmlspecialchars($ts['phone']) : '—' ?></td>
                                <td class="py-2.5 px-4 text-center font-bold">
                                    <?php if ($ts['id'] > 0): ?>
                                        <a href="repairs.php?technician=<?= intval($ts['id']) ?>" class="px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200 text-[10px] font-bold">
                                            <?= intval($ts['jobs_count']) ?> Jobs
                                        </a>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[10px] font-bold"><?= intval($ts['jobs_count']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800">$<?= number_format($ts['service_rev'], 2) ?></td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-red-600">$<?= number_format($ts['tech_cost'], 2) ?></td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold <?= $margin >= 0 ? 'text-emerald-600' : 'text-red-600' ?>">
                                    $<?= number_format($margin, 2) ?>
                                </td>
                                <td class="py-2.5 px-4 text-right font-mono text-amber-600 font-bold">$<?= number_format($ts['payouts'], 2) ?></td>
                                <td class="py-2.5 px-4 text-right font-mono font-black text-emerald-700">$<?= number_format($ts['balance'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot class="bg-slate-100 border-t-2 border-red-600 font-black text-xs">
                    <tr>
                        <td colspan="3" class="py-2.5 px-4 text-right text-slate-700">Totals:</td>
                        <td class="py-2.5 px-4 text-center text-slate-800"><?= number_format($totalJobs) ?></td>
                        <td class="py-2.5 px-4 text-right font-mono text-slate-900">$<?= number_format($totalServiceRev, 2) ?></td>
                        <td class="py-2.5 px-4 text-right font-mono text-red-700">$<?= number_format($totalTechCost, 2) ?></td>
                        <td class="py-2.5 px-4 text-right font-mono text-emerald-700">$<?= number_format($netLaborMargin, 2) ?></td>
                        <td class="py-2.5 px-4 text-right font-mono text-amber-700">$<?= number_format($totalPayouts, 2) ?></td>
                        <td class="py-2.5 px-4 text-right font-mono text-emerald-800">$<?= number_format($totalBalances, 2) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <!-- Table 2: Detailed Job Cost Breakdown -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-black text-slate-800">Detailed Repair Job Costs</h3>
                <p class="text-[11px] text-slate-400">Itemized repair tickets showing assigned technician, service charge, and technician labor cost</p>
            </div>
            <span class="text-[11px] text-slate-400 font-medium"><?= count($jobRows) ?> jobs</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-slate-50 text-slate-600 font-black text-[10px] uppercase border-b border-slate-200">
                    <tr>
                        <th class="py-2.5 px-4">Intake Date</th>
                        <th class="py-2.5 px-4">Job #</th>
                        <th class="py-2.5 px-4">Technician</th>
                        <th class="py-2.5 px-4">Customer</th>
                        <th class="py-2.5 px-4">Device / Service</th>
                        <th class="py-2.5 px-4 text-center">Status</th>
                        <th class="py-2.5 px-4 text-right">Service Charge</th>
                        <th class="py-2.5 px-4 text-right">Tech Cost</th>
                        <th class="py-2.5 px-4 text-right">Labor Margin</th>
                        <th class="py-2.5 px-4 text-center no-print">Ticket</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($jobRows)): ?>
                        <tr>
                            <td colspan="10" class="py-6 text-center text-slate-400 italic">No repair jobs found for this period.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($jobRows as $jr):
                            $svc    = floatval($jr['service_price']);
                            $tc     = floatval($jr['technician_cost']);
                            $margin = $svc - $tc;
                        ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 font-mono text-slate-500 text-[11px]"><?= htmlspecialchars($jr['intake_date']) ?></td>
                                <td class="py-2.5 px-4 font-mono font-bold text-slate-800"><?= htmlspecialchars($jr['job_no']) ?></td>
                                <td class="py-2.5 px-4 font-bold text-slate-700"><?= htmlspecialchars($jr['technician_name']) ?></td>
                                <td class="py-2.5 px-4">
                                    <span class="font-bold text-slate-700 block"><?= htmlspecialchars($jr['customer_name']) ?></span>
                                    <?php if (!empty($jr['customer_phone'])): ?>
                                        <span class="text-[10px] text-slate-400"><?= htmlspecialchars($jr['customer_phone']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2.5 px-4">
                                    <span class="font-semibold text-slate-800 block"><?= htmlspecialchars($jr['device_name']) ?></span>
                                    <?php if (!empty($jr['service_description'])): ?>
                                        <span class="text-[10px] text-slate-400"><?= htmlspecialchars($jr['service_description']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2.5 px-4 text-center">
                                    <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 font-bold text-[10px]">
                                        <?= htmlspecialchars($jr['status_label']) ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-4 text-right font-mono">$<?= number_format($svc, 2) ?></td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-red-600">$<?= number_format($tc, 2) ?></td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold <?= $margin >= 0 ? 'text-emerald-600' : 'text-red-600' ?>">
                                    $<?= number_format($margin, 2) ?>
                                </td>
                                <td class="py-2.5 px-4 text-center no-print">
                                    <a href="repair_ticket.php?id=<?= intval($jr['id']) ?>" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[10px]">
                                        <i data-lucide="file-text" class="w-3 h-3"></i>
                                        <span>View</span>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($isErp): ?>
    <!-- Table 3: Technician Ledger & Payout History -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="px-5 py-3.5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-black text-slate-800">Technician Ledger &amp; Payouts</h3>
                <p class="text-[11px] text-slate-400">Recorded technician earnings, payouts, and balance adjustments</p>
            </div>
            <span class="text-[11px] text-slate-400 font-medium"><?= count($ledgerRows) ?> entries</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs whitespace-nowrap">
                <thead class="bg-slate-50 text-slate-600 font-black text-[10px] uppercase border-b border-slate-200">
                    <tr>
                        <th class="py-2.5 px-4">Date</th>
                        <th class="py-2.5 px-4">Technician</th>
                        <th class="py-2.5 px-4">Type</th>
                        <th class="py-2.5 px-4">Repair Job</th>
                        <th class="py-2.5 px-4">Account / Notes</th>
                        <th class="py-2.5 px-4 text-right">Amount</th>
                        <th class="py-2.5 px-4 text-right">Balance After</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($ledgerRows)): ?>
                        <tr>
                            <td colspan="7" class="py-6 text-center text-slate-400 italic">No technician ledger entries in this date range.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($ledgerRows as $lr): ?>
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-4 font-mono text-slate-500 text-[11px]"><?= htmlspecialchars($lr['entry_date']) ?></td>
                                <td class="py-2.5 px-4 font-bold text-slate-800"><?= htmlspecialchars($lr['technician_name']) ?></td>
                                <td class="py-2.5 px-4">
                                    <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 font-bold text-[10px] uppercase">
                                        <?= htmlspecialchars($lr['entry_type']) ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-4 font-mono text-slate-600"><?= $lr['job_no'] !== '' ? htmlspecialchars($lr['job_no']) : '—' ?></td>
                                <td class="py-2.5 px-4 text-slate-500">
                                    <?= htmlspecialchars(trim(($lr['account_name'] ? $lr['account_name'] . ' — ' : '') . ($lr['notes'] ?? '')) ?: '—') ?>
                                </td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-slate-800">$<?= number_format(floatval($lr['amount']), 2) ?></td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-emerald-700">$<?= number_format(floatval($lr['balance_after']), 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
