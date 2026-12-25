<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/backend/RepairPaymentService.php';

function safeRedirect($url) {
    if (!headers_sent()) {
        header("Location: " . $url);
        exit;
    } else {
        echo "<script>window.location.href='" . addslashes($url) . "';</script>";
        echo "<noscript><meta http-equiv='refresh' content='0;url=" . htmlspecialchars($url) . "'></noscript>";
        exit;
    }
}

function repairPaymentCents(mixed $value, string $fieldLabel): int {
    $value = trim((string) $value);
    if ($value === '') {
        return 0;
    }
    if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException($fieldLabel . ' must be a non-negative amount with up to two decimals.');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
    return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
}

$successMsg = '';
$errorMsg = '';
$paidReceiptId = 0;
$paidReceiptNo = '';
$paidJobNo = '';
$csrfToken = ErpSecurity::csrfToken();

$statusMap = [
    'Received' => 'received',
    'In Progress' => 'in_progress',
    'Ready' => 'ready_for_pickup',
    'Delivered' => 'delivered',
    'Cancelled' => 'cancelled',
];
$statusLabels = array_flip($statusMap);

// Handle Repair Job Due Payment from Pay Modal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pay_repair_job'])) {
    try {
        ErpSecurity::verifyCsrfToken($_POST['csrf_token'] ?? null);
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        $jobId = intval($_POST['repair_job_id'] ?? 0);
        $payDate = trim((string) ($_POST['payment_date'] ?? date('Y-m-d')));
        $payMethodCode = trim((string) ($_POST['payment_method'] ?? ''));
        $referenceNo = trim((string) ($_POST['reference_no'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $paidCents = repairPaymentCents($_POST['paid_amount'] ?? '0', 'Paid amount');
        $discountCents = repairPaymentCents($_POST['discount'] ?? '0', 'Discount');

        if ($userId <= 0 || $jobId <= 0) {
            throw new InvalidArgumentException('Invalid repair job or user session.');
        }

        $jobBranchQuery = $pdo->prepare('SELECT branch_id FROM repair_jobs WHERE id = ? LIMIT 1');
        $jobBranchQuery->execute([$jobId]);
        $jobBranchId = (int) $jobBranchQuery->fetchColumn();
        if ($jobBranchId <= 0) {
            throw new InvalidArgumentException('The selected repair job was not found.');
        }

        $authDb = erp_db();
        if (
            !ErpAuth::canAccessBranch($authDb, $userId, $jobBranchId)
            || !ErpAuth::hasPermission($authDb, $userId, $jobBranchId, 'customer_payments.create')
        ) {
            throw new RuntimeException('You do not have permission to record customer payments for this branch.');
        }

        $pdo->beginTransaction();
        $result = RepairPaymentService::postDuePayment(
            $pdo,
            $jobId,
            $jobBranchId,
            $userId,
            $payDate,
            $payMethodCode,
            $referenceNo,
            $paidCents,
            $discountCents,
            $notes
        );
        $pdo->commit();

        safeRedirect(
            'repairs.php?branch=' . urlencode($currentBranch)
            . '&paid=1&payment_id=' . urlencode((string) $result['payment_id'])
            . '&payment_no=' . urlencode((string) $result['payment_no'])
            . '&job_no=' . urlencode((string) $result['job_no'])
        );
    } catch (InvalidArgumentException | RuntimeException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMsg = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Repair modal payment failed: ' . $exception->getMessage());
        $errorMsg = 'Payment could not be posted. No balances were changed.';
    }
}

// Handle Delete Repair Job
if (isset($_GET['delete_id'])) {
    $delId = intval($_GET['delete_id']);
    try {
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($delId <= 0 || $userId <= 0) {
            throw new InvalidArgumentException('Invalid repair job or user session.');
        }

        $jobBranchQuery = $pdo->prepare('SELECT branch_id FROM repair_jobs WHERE id = ? LIMIT 1');
        $jobBranchQuery->execute([$delId]);
        $jobBranchId = (int) $jobBranchQuery->fetchColumn();
        if ($jobBranchId <= 0) {
            throw new InvalidArgumentException('The repair job was not found.');
        }

        $authDb = erp_db();
        if (
            !ErpAuth::canAccessBranch($authDb, $userId, $jobBranchId)
            || !ErpAuth::hasPermission($authDb, $userId, $jobBranchId, 'repairs.cancel')
        ) {
            throw new RuntimeException('You do not have permission to delete repair jobs in this branch.');
        }

        $pdo->beginTransaction();
        $deletedJobNo = RepairPaymentService::deleteRepairJob($pdo, $delId, $userId);
        $pdo->commit();

        safeRedirect(
            'repairs.php?branch=' . urlencode($currentBranch)
            . '&deleted=1&job_no=' . urlencode($deletedJobNo)
        );
    } catch (InvalidArgumentException | RuntimeException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMsg = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Repair job delete failed: ' . $exception->getMessage());
        $errorMsg = 'The repair job could not be deleted. No records were changed.';
    }
}

// Handle Quick Status Change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_job_status'])) {
    $jobId = intval($_POST['job_id'] ?? 0);
    $newStatus = trim($_POST['new_status'] ?? '');
    $statusMap = [
        'Received' => 'received',
        'In Progress' => 'in_progress',
        'Ready' => 'ready_for_pickup',
        'Delivered' => 'delivered',
        'Cancelled' => 'cancelled',
    ];
    $statusLabels = array_flip($statusMap);
    if ($jobId > 0 && isset($statusMap[$newStatus])) {
        $stmt = $pdo->prepare("UPDATE repair_jobs SET status = ? WHERE id = ?");
        $stmt->execute([$statusMap[$newStatus], $jobId]);
        safeRedirect("repairs.php?status_updated=1");
    }
}

if (isset($_GET['created'])) $successMsg = "Job-ka cusub ee dayactirka si guul leh ayaa loo diiwaangeliyay (Repair ticket created successfully).";
if (isset($_GET['deleted'])) $successMsg = "Ticket-ka dayactirka waa la tirtiray (Repair job deleted successfully).";
if (isset($_GET['status_updated'])) $successMsg = "Xaaladda dayactirka si guul leh ayaa loo cusbooneysiiyay (Status updated successfully).";
if (isset($_GET['paid'])) {
    $paidReceiptId = intval($_GET['payment_id'] ?? 0);
    $paidReceiptNo = trim((string) ($_GET['payment_no'] ?? ''));
    $paidJobNo = trim((string) ($_GET['job_no'] ?? ''));
    $successMsg = 'Lacag-bixinta dayactirka si guul leh ayaa loo diiwaangeliyay'
        . ($paidJobNo !== '' ? ' (' . $paidJobNo . ')' : '')
        . ($paidReceiptNo !== '' ? ' — Receipt #' . $paidReceiptNo : '') . '.';
}

// Active payment methods mapped by branch ID (key '0' holds global branch_id IS NULL accounts)
$paymentMethodsByBranch = ['0' => []];
$pmStmt = $pdo->query(
    "SELECT fa.branch_id, pm.code, pm.name, pm.requires_reference "
    . "FROM financial_accounts fa "
    . "JOIN payment_methods pm ON pm.id = fa.payment_method_id "
    . "JOIN gl_accounts ga ON ga.id = fa.gl_account_id "
    . "WHERE pm.status = 'active' AND fa.status = 'active' "
    . "AND ga.status = 'active' AND ga.is_postable = 1 "
    . "ORDER BY pm.name ASC, fa.is_main DESC, fa.id ASC"
);
foreach ($pmStmt->fetchAll(PDO::FETCH_ASSOC) as $pmRow) {
    $bKey = $pmRow['branch_id'] === null ? '0' : (string) ((int) $pmRow['branch_id']);
    if (!isset($paymentMethodsByBranch[$bKey])) {
        $paymentMethodsByBranch[$bKey] = [];
    }
    $pmCode = (string) $pmRow['code'];
    $paymentMethodsByBranch[$bKey][$pmCode] = [
        'code' => $pmCode,
        'name' => (string) $pmRow['name'],
        'requires_reference' => (int) $pmRow['requires_reference'],
    ];
}
foreach ($paymentMethodsByBranch as $bKey => $methods) {
    $paymentMethodsByBranch[$bKey] = array_values($methods);
}

// Filtering inputs
$filterStatus = trim($_GET['status'] ?? 'All Statuses');
$filterTech = intval($_GET['technician'] ?? 0);
$filterStart = trim($_GET['start_date'] ?? '');
$filterEnd = trim($_GET['end_date'] ?? '');
$searchTerm = trim($_GET['search'] ?? '');

// Base SQL
$whereClauses = ["1=1"];
$params = [];

if (isset($statusMap[$filterStatus])) {
    $whereClauses[] = "j.status = ?";
    $params[] = $statusMap[$filterStatus];
}
if ($filterTech > 0) {
    $whereClauses[] = "j.technician_id = ?";
    $params[] = $filterTech;
}
if (!empty($filterStart)) {
    $whereClauses[] = "j.intake_date >= ?";
    $params[] = $filterStart;
}
if (!empty($filterEnd)) {
    $whereClauses[] = "j.intake_date <= ?";
    $params[] = $filterEnd;
}
if (!empty($searchTerm)) {
    $whereClauses[] = "(j.job_no LIKE ? OR c.name LIKE ? OR c.phone LIKE ? OR j.device_name LIKE ? OR j.reported_problem LIKE ?)";
    $like = "%$searchTerm%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$whereSql = implode(' AND ', $whereClauses);

// Stat card totals
$totalJobs = $pdo->query("SELECT COUNT(*) FROM repair_jobs")->fetchColumn();
$totalReceived = $pdo->query("SELECT COUNT(*) FROM repair_jobs WHERE status = 'received'")->fetchColumn();
$totalInProgress = $pdo->query("SELECT COUNT(*) FROM repair_jobs WHERE status = 'in_progress'")->fetchColumn();
$totalReady = $pdo->query("SELECT COUNT(*) FROM repair_jobs WHERE status = 'ready_for_pickup'")->fetchColumn();
$totalDelivered = $pdo->query("SELECT COUNT(*) FROM repair_jobs WHERE status = 'delivered'")->fetchColumn();
$totalCustomerDues = $pdo->query("
    SELECT COALESCE(SUM(GREATEST(
        0,
        GREATEST(0, j.service_price - j.discount_amount + COALESCE(parts.parts_amount, 0))
        - COALESCE(payments.paid_amount, 0)
    )), 0)
    FROM repair_jobs j
    LEFT JOIN (
        SELECT repair_job_id, SUM(line_total) AS parts_amount
        FROM repair_job_parts
        WHERE status = 'attached' AND charge_mode = 'billed'
        GROUP BY repair_job_id
    ) parts ON parts.repair_job_id = j.id
    LEFT JOIN (
        SELECT repair_job_id,
            SUM(CASE
                WHEN direction = 'in' THEN amount + discount_amount
                WHEN direction = 'out' THEN -amount
                ELSE 0
            END) AS paid_amount
        FROM customer_payments
        WHERE repair_job_id IS NOT NULL AND status = 'posted'
        GROUP BY repair_job_id
    ) payments ON payments.repair_job_id = j.id
    WHERE j.status <> 'cancelled'
")->fetchColumn();

// Fetch technicians for filter
$allTechnicians = $pdo->query("SELECT id, full_name AS name FROM technicians ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Count for the active filters
$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM repair_jobs j "
    . "LEFT JOIN customers c ON c.id = j.customer_id WHERE $whereSql"
);
$countStmt->execute($params);
$totalRows = (int) $countStmt->fetchColumn();
$offset = 0;

// Fetch jobs with spare parts count
$query = "
    SELECT j.*, j.job_no AS job_number, c.name AS customer_name, c.phone AS customer_phone,
    c.current_balance AS customer_balance,
    j.device_name AS device_model, t.full_name AS technician_name,
    j.service_description AS service_name,
    GREATEST(0, j.service_price - j.discount_amount + COALESCE(parts.parts_amount, 0)) AS total_amount,
    COALESCE(payments.paid_amount, 0) AS paid_amount,
    COALESCE(parts.parts_count, 0) AS parts_count
    FROM repair_jobs j
    LEFT JOIN customers c ON c.id = j.customer_id
    LEFT JOIN technicians t ON t.id = j.technician_id
    LEFT JOIN (
        SELECT repair_job_id, SUM(line_total) AS parts_amount, COUNT(*) AS parts_count
        FROM repair_job_parts
        WHERE status = 'attached' AND charge_mode = 'billed'
        GROUP BY repair_job_id
    ) parts ON parts.repair_job_id = j.id
    LEFT JOIN (
        SELECT repair_job_id,
            SUM(CASE
                WHEN direction = 'in' THEN amount + discount_amount
                WHEN direction = 'out' THEN -amount
                ELSE 0
            END) AS paid_amount
        FROM customer_payments
        WHERE repair_job_id IS NOT NULL AND status = 'posted'
        GROUP BY repair_job_id
    ) payments ON payments.repair_job_id = j.id
    WHERE $whereSql
    ORDER BY j.id DESC
    LIMIT 80
";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$repairJobs = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Header matching Screenshot 3 -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div class="flex items-center gap-2.5">
            <div class="w-8 h-8 rounded-xl bg-amber-500/10 text-amber-500 flex items-center justify-center shrink-0">
                <i data-lucide="wrench" class="w-5 h-5 text-amber-500"></i>
            </div>
            <div>
                <h1 class="text-lg font-black text-slate-800 tracking-tight">Repair &amp; Servicing Management</h1>
                <p class="text-xs text-slate-400 font-medium">Track device repairs, diagnostics, spare parts consumption, technician assignments, and job workflows</p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="technicians.php" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs shadow-2xs transition-colors flex items-center gap-1.5">
                <i data-lucide="users" class="w-3.5 h-3.5 text-blue-600"></i>
                <span>Technicians</span>
            </a>
            <a href="technicians.php?report=costs" class="px-3 py-1.5 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold text-xs shadow-2xs transition-colors flex items-center gap-1.5">
                <i data-lucide="trending-up" class="w-3.5 h-3.5 text-amber-600"></i>
                <span>Technician Costs</span>
            </a>
            <a href="repair_services.php" class="px-3 py-1.5 rounded-xl border border-red-200 bg-white hover:bg-red-50 text-red-600 font-bold text-xs shadow-2xs transition-colors flex items-center gap-1.5">
                <i data-lucide="settings" class="w-3.5 h-3.5 text-red-500"></i>
                <span>Repair Services</span>
            </a>
            <a href="create_repair.php" class="px-3.5 py-1.5 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-bold text-xs shadow-md shadow-red-900/20 transition-all flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                <span>New Repair Job</span>
            </a>
        </div>
    </div>

    <!-- Alert Messages -->
    <?php if (!empty($successMsg)): ?>
        <div class="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-bold flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <i data-lucide="check-circle" class="w-4 h-4 text-emerald-600 shrink-0"></i>
                <span><?= htmlspecialchars($successMsg) ?></span>
            </div>
            <?php if ($paidReceiptId > 0): ?>
                <div class="flex items-center gap-2">
                    <a href="payment_receipt.php?id=<?= $paidReceiptId ?>" target="_blank"
                       class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-bold transition-colors">
                        View Receipt
                    </a>
                    <a href="payments.php"
                       class="px-2.5 py-1 rounded-lg bg-white hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-[11px] font-bold transition-colors">
                        View Payments
                    </a>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($errorMsg)): ?>
        <div class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold flex items-center gap-2">
            <i data-lucide="alert-circle" class="w-4 h-4 text-red-500 shrink-0"></i>
            <span><?= htmlspecialchars($errorMsg) ?></span>
        </div>
    <?php endif; ?>

    <!-- 6 Stat Cards matching Screenshot 3 -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <!-- 1. TOTAL JOBS -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-3.5">
            <span class="text-[10px] font-extrabold uppercase text-slate-400 tracking-wider block">Total Jobs</span>
            <span class="text-xl font-black text-slate-800 mt-0.5 block"><?= number_format($totalJobs) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">All recorded repairs</span>
        </div>

        <!-- 2. RECEIVED -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-3.5">
            <span class="text-[10px] font-extrabold uppercase text-amber-500 tracking-wider block">Received</span>
            <span class="text-xl font-black text-slate-800 mt-0.5 block"><?= number_format($totalReceived) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Awaiting diagnostic</span>
        </div>

        <!-- 3. IN PROGRESS -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-3.5">
            <span class="text-[10px] font-extrabold uppercase text-blue-500 tracking-wider block">In Progress</span>
            <span class="text-xl font-black text-slate-800 mt-0.5 block"><?= number_format($totalInProgress) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Diagnosing &amp; Repairing</span>
        </div>

        <!-- 4. READY FOR PICKUP -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-3.5">
            <span class="text-[10px] font-extrabold uppercase text-emerald-600 tracking-wider block">Ready For Pickup</span>
            <span class="text-xl font-black text-slate-800 mt-0.5 block"><?= number_format($totalReady) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Repairs completed</span>
        </div>

        <!-- 5. DELIVERED -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-3.5">
            <span class="text-[10px] font-extrabold uppercase text-slate-500 tracking-wider block">Delivered</span>
            <span class="text-xl font-black text-slate-800 mt-0.5 block"><?= number_format($totalDelivered) ?></span>
            <span class="text-[10px] text-slate-400 font-medium block mt-0.5">Handed to customer</span>
        </div>

        <!-- 6. CUSTOMER DUES -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-3.5">
            <span class="text-[10px] font-extrabold uppercase text-red-500 tracking-wider block">Customer Dues</span>
            <span class="text-xl font-black text-slate-800 mt-0.5 block">$<?= number_format($totalCustomerDues, 2) ?></span>
            <span class="text-[10px] text-red-500 font-medium block mt-0.5 flex items-center gap-1">
                <span class="w-1.5 h-1.5 rounded-full bg-red-500 inline-block"></span> Unpaid balance
            </span>
        </div>
    </div>

    <!-- Filter Bar matching Screenshot 3 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-4">
        <form method="GET" action="repairs.php" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end text-xs">
            <input type="hidden" name="search" value="<?= htmlspecialchars($searchTerm) ?>">
            <!-- 1. Status Workflow -->
            <div>
                <label class="block font-bold text-slate-700 mb-1">Status Workflow</label>
                <select name="status" class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                    <option value="All Statuses" <?= $filterStatus === 'All Statuses' ? 'selected' : '' ?>>All Statuses</option>
                    <option value="Received" <?= $filterStatus === 'Received' ? 'selected' : '' ?>>Received</option>
                    <option value="In Progress" <?= $filterStatus === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                    <option value="Ready" <?= $filterStatus === 'Ready' ? 'selected' : '' ?>>Ready</option>
                    <option value="Delivered" <?= $filterStatus === 'Delivered' ? 'selected' : '' ?>>Delivered</option>
                    <option value="Cancelled" <?= $filterStatus === 'Cancelled' ? 'selected' : '' ?>>Cancelled</option>
                </select>
            </div>

            <!-- 2. Technician -->
            <div>
                <label class="block font-bold text-slate-700 mb-1">Technician</label>
                <select name="technician" class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                    <option value="0">All Technicians</option>
                    <?php foreach ($allTechnicians as $t): ?>
                        <option value="<?= $t['id'] ?>" <?= $filterTech == $t['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($t['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- 3. Start Date -->
            <div>
                <label class="block font-bold text-slate-700 mb-1">Start Date</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($filterStart) ?>"
                       class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
            </div>

            <!-- 4. End Date -->
            <div>
                <label class="block font-bold text-slate-700 mb-1">End Date</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($filterEnd) ?>"
                       class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
            </div>

            <!-- 5. Action Buttons -->
            <div class="flex items-center gap-2">
                <button type="submit" class="flex-1 py-2 px-4 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-bold text-xs shadow-md shadow-red-900/20 transition-all flex items-center justify-center gap-1.5 cursor-pointer">
                    <i data-lucide="filter" class="w-3.5 h-3.5"></i>
                    <span>Filter</span>
                </button>
                <a href="repairs.php" class="py-2 px-3.5 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-600 font-bold text-xs transition-colors flex items-center justify-center gap-1">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                    <span>Reset</span>
                </a>
            </div>
        </form>
    </div>

    <!-- Table Container matching Screenshot 3 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <!-- Sub-header with search -->
        <div class="p-3 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs">
            <div class="text-slate-500 font-medium">
                Records load in chunks of 80
            </div>
            <form method="GET" action="repairs.php" class="flex items-center gap-2">
                <input type="hidden" name="status" value="<?= htmlspecialchars($filterStatus) ?>">
                <input type="hidden" name="technician" value="<?= $filterTech ?>">
                <input type="hidden" name="start_date" value="<?= htmlspecialchars($filterStart) ?>">
                <input type="hidden" name="end_date" value="<?= htmlspecialchars($filterEnd) ?>">
                <label class="font-medium text-slate-500">Search:</label>
                <input type="text" name="search" value="<?= htmlspecialchars($searchTerm) ?>" placeholder="Search job, customer, device..."
                       class="px-3 py-1.5 rounded-xl border border-slate-200 text-xs focus:border-[#c00000] outline-none">
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="bg-[#c00000] text-white uppercase text-[10px] font-black tracking-wider">
                        <th class="py-3 px-3 w-10 text-center">#</th>
                        <th class="py-3 px-3">Job #</th>
                        <th class="py-3 px-3">Customer</th>
                        <th class="py-3 px-3">Device &amp; Model</th>
                        <th class="py-3 px-3">Problem Description</th>
                        <th class="py-3 px-3">Technician</th>
                        <th class="py-3 px-3 text-center">Status</th>
                        <th class="py-3 px-3 text-center">Total ($)</th>
                        <th class="py-3 px-3 text-center">Balance Due</th>
                        <th class="py-3 px-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="repairs-tbody" class="divide-y divide-slate-100">
                    <?php if (empty($repairJobs)): ?>
                        <tr>
                            <td colspan="10" class="py-10 text-center text-slate-400 font-medium">
                                Wax dayactir ah laguma helin xogtaan. Guji "New Repair Job" si aad u diiwaangeliso shaqo cusub.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($repairJobs as $idx => $job): ?>
                            <?php 
                            $balanceDue = max(0, floatval($job['total_amount']) - floatval($job['paid_amount']));
                            $status = $statusLabels[$job['status']] ?? $job['status'];
                            ?>
                            <tr class="hover:bg-slate-50/70 transition-colors">
                                <td class="py-3.5 px-3 text-center font-bold text-slate-400">
                                    <?= $offset + $idx + 1 ?>
                                </td>

                                <!-- Job # -->
                                <td class="py-3.5 px-3">
                                    <span class="font-bold text-red-600 block tracking-tight"><?= htmlspecialchars($job['job_number']) ?></span>
                                    <span class="text-[10px] text-slate-400 block font-mono">Rec: <?= date('d-m-Y', strtotime($job['intake_date'] ?? $job['created_at'])) ?></span>
                                </td>

                                <!-- Customer -->
                                <td class="py-3.5 px-3">
                                    <span class="font-bold text-slate-800 block"><?= htmlspecialchars($job['customer_name']) ?></span>
                                    <?php if (!empty($job['customer_phone'])): ?>
                                        <span class="text-[10px] text-slate-400 flex items-center gap-1">
                                            <i data-lucide="phone" class="w-3 h-3 text-slate-400"></i>
                                            <?= htmlspecialchars($job['customer_phone']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <!-- Device & Model -->
                                <td class="py-3.5 px-3">
                                    <span class="font-bold text-slate-700 block"><?= htmlspecialchars($job['device_model']) ?></span>
                                    <span class="text-[10px] text-slate-400 block">
                                        <?= !empty($job['brand']) ? '[' . htmlspecialchars($job['brand']) . ']' : '' ?>
                                        <?= !empty($job['serial_imei']) ? '(IMEI/SN: ' . htmlspecialchars($job['serial_imei']) . ')' : '' ?>
                                    </span>
                                </td>

                                <!-- Problem Description -->
                                <td class="py-3.5 px-3 max-w-[240px]">
                                    <p class="text-[11px] text-slate-600 line-clamp-2"><?= htmlspecialchars($job['reported_problem']) ?></p>
                                    <div class="flex items-center gap-1.5 mt-1">
                                        <?php if ($job['parts_count'] > 0): ?>
                                            <span class="inline-block px-1.5 py-0.2 rounded-md bg-blue-50 text-blue-700 font-bold text-[9px] border border-blue-200">
                                                <?= $job['parts_count'] ?> parts used
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($job['service_name'])): ?>
                                            <span class="inline-block px-1.5 py-0.2 rounded-md bg-amber-50 text-amber-700 font-bold text-[9px] border border-amber-200">
                                                <?= htmlspecialchars($job['service_name']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <!-- Technician -->
                                <td class="py-3.5 px-3">
                                    <?php if (!empty($job['technician_name']) && $job['technician_name'] !== 'Unassigned'): ?>
                                        <div class="flex items-center gap-1 text-slate-700 font-bold">
                                            <i data-lucide="user-check" class="w-3.5 h-3.5 text-blue-600 shrink-0"></i>
                                            <span><?= htmlspecialchars($job['technician_name']) ?></span>
                                        </div>
                                    <?php else: ?>
                                        <span class="inline-block px-2 py-0.5 rounded-md bg-slate-100 text-slate-500 font-bold text-[10px] border border-slate-200">
                                            Unassigned
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <!-- Status (Dropdown to update status easily) -->
                                <td class="py-3.5 px-3 text-center">
                                    <form method="POST" action="repairs.php" data-repair-status-form>
                                        <input type="hidden" name="update_job_status" value="1">
                                        <input type="hidden" name="job_id" value="<?= $job['id'] ?>">
                                        <select name="new_status" onchange="clearRepairListCaches(); this.form.submit()"
                                                class="px-2 py-1 rounded-full text-[10px] font-black cursor-pointer outline-none border transition-all
                                                <?= $status === 'Ready' ? 'bg-emerald-600 text-white border-emerald-600' : '' ?>
                                                <?= $status === 'Received' ? 'bg-amber-400 text-slate-900 border-amber-400' : '' ?>
                                                <?= $status === 'In Progress' ? 'bg-blue-600 text-white border-blue-600' : '' ?>
                                                <?= $status === 'Delivered' ? 'bg-slate-700 text-white border-slate-700' : '' ?>
                                                <?= $status === 'Cancelled' ? 'bg-red-600 text-white border-red-600' : '' ?>
                                                ">
                                            <option value="Received" <?= $status === 'Received' ? 'selected' : '' ?>>Received ▾</option>
                                            <option value="In Progress" <?= $status === 'In Progress' ? 'selected' : '' ?>>In Progress ▾</option>
                                            <option value="Ready" <?= $status === 'Ready' ? 'selected' : '' ?>>Ready ▾</option>
                                            <option value="Delivered" <?= $status === 'Delivered' ? 'selected' : '' ?>>Delivered ▾</option>
                                            <option value="Cancelled" <?= $status === 'Cancelled' ? 'selected' : '' ?>>Cancelled ▾</option>
                                        </select>
                                    </form>
                                </td>

                                <!-- Total ($) -->
                                <td class="py-3.5 px-3 text-center font-black text-red-600">
                                    $<?= number_format($job['total_amount'], 2) ?>
                                </td>

                                <!-- Balance Due -->
                                <td class="py-3.5 px-3 text-center">
                                    <?php $canPayJob = ($balanceDue > 0.001 && $job['status'] !== 'cancelled'); ?>
                                    <?php if ($balanceDue <= 0.001): ?>
                                        <span class="inline-flex items-center gap-1 text-emerald-600 font-extrabold text-[11px]">
                                            <i data-lucide="check" class="w-3.5 h-3.5"></i>
                                            <span>Paid</span>
                                        </span>
                                    <?php elseif ($canPayJob): ?>
                                        <button type="button"
                                                onclick="openRepairPayModal(this)"
                                                data-job-id="<?= (int) $job['id'] ?>"
                                                data-branch-id="<?= (int) $job['branch_id'] ?>"
                                                data-job-no="<?= htmlspecialchars($job['job_number'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-customer-name="<?= htmlspecialchars($job['customer_name'] ?? 'Customer', ENT_QUOTES, 'UTF-8') ?>"
                                                data-customer-balance="<?= number_format((float) ($job['customer_balance'] ?? 0), 2, '.', '') ?>"
                                                data-total="<?= number_format((float) $job['total_amount'], 2, '.', '') ?>"
                                                data-paid="<?= number_format((float) $job['paid_amount'], 2, '.', '') ?>"
                                                data-due="<?= number_format($balanceDue, 2, '.', '') ?>"
                                                class="inline-block px-2 py-0.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 font-black text-[10px] border border-red-200 cursor-pointer transition-colors"
                                                title="Click to record payment">
                                            $<?= number_format($balanceDue, 2) ?> Due
                                        </button>
                                    <?php else: ?>
                                        <span class="inline-block px-2 py-0.5 rounded-lg bg-slate-100 text-slate-500 font-bold text-[10px] border border-slate-200">
                                            Cancelled
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <!-- Actions -->
                                <td class="py-3.5 px-3 text-right">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <?php if ($canPayJob): ?>
                                            <button type="button"
                                                    onclick="openRepairPayModal(this)"
                                                    data-job-id="<?= (int) $job['id'] ?>"
                                                    data-branch-id="<?= (int) $job['branch_id'] ?>"
                                                    data-job-no="<?= htmlspecialchars($job['job_number'], ENT_QUOTES, 'UTF-8') ?>"
                                                    data-customer-name="<?= htmlspecialchars($job['customer_name'] ?? 'Customer', ENT_QUOTES, 'UTF-8') ?>"
                                                    data-customer-balance="<?= number_format((float) ($job['customer_balance'] ?? 0), 2, '.', '') ?>"
                                                    data-total="<?= number_format((float) $job['total_amount'], 2, '.', '') ?>"
                                                    data-paid="<?= number_format((float) $job['paid_amount'], 2, '.', '') ?>"
                                                    data-due="<?= number_format($balanceDue, 2, '.', '') ?>"
                                                    class="px-2.5 h-7 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] flex items-center gap-1 transition-colors cursor-pointer"
                                                    title="Pay Repair Balance">
                                                <i data-lucide="banknote" class="w-3.5 h-3.5"></i>
                                                <span>Pay</span>
                                            </button>
                                        <?php endif; ?>
                                        <!-- View / Print Ticket -->
                                        <a href="repair_ticket.php?id=<?= $job['id'] ?>" target="_blank"
                                           class="w-7 h-7 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 flex items-center justify-center transition-colors" title="Print Job Ticket">
                                            <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                                        </a>
                                        <!-- Edit -->
                                        <a href="create_repair.php?edit_id=<?= $job['id'] ?>" 
                                           class="w-7 h-7 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 flex items-center justify-center transition-colors" title="Edit Repair">
                                            <i data-lucide="edit-3" class="w-3.5 h-3.5"></i>
                                        </a>
                                        <!-- Delete -->
                                        <a href="repairs.php?delete_id=<?= $job['id'] ?>&amp;branch=<?= urlencode($currentBranch) ?>" 
                                           onclick="if (!confirm('Ma hubtaa inaad tirtirto ticket-kan? Dhammaan lacag-bixinnada, iibka la xidhiidha, iyo qalabka waa la celinayaa (Restore stock & delete linked payments/sales)?')) return false; clearRepairPaymentCaches();"
                                           class="w-7 h-7 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 flex items-center justify-center transition-colors" title="Delete">
                                            <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="p-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs">
            <span id="repairs-list-info" class="text-slate-500 font-medium"></span>
            <button type="button" id="repairs-load-more" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 font-bold hover:bg-slate-50">
                Load more
            </button>
        </div>
    </div>
</main>

<!-- Pay Repair Balance Modal -->
<div id="repairPayModal"
     class="hidden fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-[1px]"
     onclick="if (event.target === this) closeRepairPayModal()">
    <div class="bg-white rounded-2xl max-w-2xl w-full max-h-[85vh] my-auto flex flex-col border border-slate-200 shadow-2xl overflow-hidden">
        <div class="bg-[#c00000] text-white px-6 py-4 flex items-center justify-between shrink-0">
            <div class="flex items-center gap-2.5">
                <i data-lucide="banknote" class="w-5 h-5"></i>
                <div>
                    <h3 class="text-base font-black tracking-tight">Pay Repair Balance</h3>
                    <p class="text-[11px] text-white/80 font-mono" id="pay_modal_subtitle">REP-000</p>
                </div>
            </div>
            <button type="button" onclick="closeRepairPayModal()"
                    class="w-8 h-8 rounded-lg bg-white/15 hover:bg-white/25 text-white flex items-center justify-center cursor-pointer text-lg leading-none">
                ×
            </button>
        </div>

        <form method="POST" action="repairs.php?branch=<?= urlencode($currentBranch) ?>" id="repairPayForm" class="p-6 space-y-4 text-xs overflow-y-auto flex-1 min-h-0">
            <input type="hidden" name="pay_repair_job" value="1">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="repair_job_id" id="pay_repair_job_id" value="">

            <!-- Summary Card -->
            <div class="rounded-xl bg-slate-50 border border-slate-200 p-4 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2">
                <div class="flex justify-between gap-2">
                    <span class="text-slate-500 font-medium">Customer:</span>
                    <span class="font-bold text-slate-800 uppercase text-right" id="pay_modal_customer">-</span>
                </div>
                <div class="flex justify-between gap-2">
                    <span class="text-slate-500 font-medium">Repair Total / Paid:</span>
                    <span class="font-mono font-bold text-slate-700">
                        <span id="pay_modal_total">$0.00</span> / <span class="text-emerald-600" id="pay_modal_paid">$0.00</span>
                    </span>
                </div>
                <div class="flex justify-between gap-2 border-t border-slate-200 pt-2">
                    <span class="text-slate-700 font-bold">Repair Balance Due:</span>
                    <span class="font-mono font-black text-red-600" id="pay_modal_due">$0.00</span>
                </div>
                <div class="flex justify-between gap-2 border-t border-slate-200 pt-2">
                    <span class="text-slate-500 font-medium">Customer Account Balance:</span>
                    <span class="font-mono font-bold text-slate-700" id="pay_modal_cust_balance">$0.00</span>
                </div>
            </div>

            <div id="pay_modal_balance_warning" class="hidden p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-semibold">
                This customer's account balance is lower than the repair due amount (a previous payment may not have been linked to this repair). You can pay up to the customer account balance.
            </div>

            <!-- Row 1: Paid Amount & Discount -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="pay_modal_amount" class="block font-bold text-slate-700 mb-1.5">Paid Amount ($) <span class="text-red-500">*</span></label>
                    <input type="number" step="0.01" min="0.01" name="paid_amount" id="pay_modal_amount" required
                           oninput="recalculateRepairPayModal()"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-bold text-red-600 font-mono">
                </div>
                <div>
                    <label for="pay_modal_discount" class="block font-bold text-slate-700 mb-1.5">Discount ($)</label>
                    <input type="number" step="0.01" min="0" name="discount" id="pay_modal_discount" value="0.00"
                           oninput="recalculateRepairPayModal()"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none font-mono">
                </div>
            </div>

            <!-- Row 2: Payment Date & Payment Method -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="pay_modal_date" class="block font-bold text-slate-700 mb-1.5">Payment Date <span class="text-red-500">*</span></label>
                    <input type="date" name="payment_date" id="pay_modal_date" value="<?= date('Y-m-d') ?>" required
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none">
                </div>
                <div>
                    <label for="pay_modal_method" class="block font-bold text-slate-700 mb-1.5">Payment Method <span class="text-red-500">*</span></label>
                    <select name="payment_method" id="pay_modal_method" required
                            onchange="updateRepairPayReferenceField()"
                            class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none bg-white cursor-pointer">
                        <option value="">Select Method</option>
                    </select>
                </div>
            </div>

            <!-- Row 3: Transaction Reference (when required) & Notes -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div id="pay_modal_ref_wrap" class="hidden">
                    <label for="pay_modal_reference" class="block font-bold text-slate-700 mb-1.5">Transaction Reference <span class="text-red-500">*</span></label>
                    <input type="text" name="reference_no" id="pay_modal_reference" maxlength="60" autocomplete="off"
                           placeholder="Enter transaction ID"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none">
                </div>
                <div id="pay_modal_notes_wrap" class="sm:col-span-2">
                    <label for="pay_modal_notes" class="block font-bold text-slate-700 mb-1.5">Notes (Optional)</label>
                    <input type="text" name="notes" id="pay_modal_notes" maxlength="200"
                           placeholder="e.g. Paid on pickup"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none">
                </div>
            </div>

            <div class="flex items-center justify-between px-4 py-2.5 rounded-xl bg-slate-50 border border-slate-200">
                <span class="font-bold text-slate-600">Remaining Repair Due:</span>
                <span class="font-mono font-black text-emerald-600 text-sm" id="pay_modal_remaining">$0.00</span>
            </div>

            <div id="pay_modal_no_methods" class="hidden p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-[11px] font-bold">
                No active payment methods have a financial account configured for this repair's branch.
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-slate-100">
                <button type="button" onclick="closeRepairPayModal()"
                        class="px-5 py-2.5 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold cursor-pointer">
                    Cancel
                </button>
                <button type="submit" id="pay_modal_submit"
                        class="px-6 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black shadow-sm flex items-center gap-1.5 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                    <i data-lucide="check" class="w-4 h-4"></i>
                    <span>Save Payment</span>
                </button>
            </div>
        </form>
    </div>
</div>

<script src="includes/lazy_list.js?v=2"></script>
<script>
const repairPaymentMethodsByBranch = <?= json_encode($paymentMethodsByBranch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let activePayModalDue = 0;
let activePayModalCustBalance = 0;

function escapeRepairValue(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function clearRepairListCaches() {
    window.clearLazyListCache('repairs');
    window.clearLazyListCache('technicians');
    window.clearLazyListCache('repair_services');
}

function clearRepairPaymentCaches() {
    clearRepairListCaches();
    window.clearLazyListCache('customers');
    window.clearLazyListCache('payments');
    window.clearLazyListCache('customer_balance_report');
    window.clearLazyListCache('customer_history_settlements');
    window.clearLazyListCache('financial_accounts');
    window.clearLazyListCache('bank_statements');
}

function getBranchPaymentMethods(branchId) {
    const merged = {};
    (repairPaymentMethodsByBranch['0'] || []).forEach((m) => { merged[m.code] = m; });
    (repairPaymentMethodsByBranch[String(branchId)] || []).forEach((m) => { merged[m.code] = m; });
    return Object.values(merged).sort((a, b) => a.name.localeCompare(b.name));
}

function openRepairPayModal(button) {
    const jobId = Number(button.dataset.jobId || 0);
    const branchId = Number(button.dataset.branchId || 0);
    const jobNo = button.dataset.jobNo || '';
    const customerName = button.dataset.customerName || 'Customer';
    const total = parseFloat(button.dataset.total || '0') || 0;
    const paid = parseFloat(button.dataset.paid || '0') || 0;
    const due = parseFloat(button.dataset.due || '0') || 0;
    const custBalance = parseFloat(button.dataset.customerBalance || '0') || 0;

    activePayModalDue = Math.max(0, due);
    activePayModalCustBalance = Math.max(0, custBalance);

    document.getElementById('pay_repair_job_id').value = String(jobId);
    document.getElementById('pay_modal_subtitle').textContent = jobNo;
    document.getElementById('pay_modal_customer').textContent = customerName;
    document.getElementById('pay_modal_total').textContent = `$${total.toFixed(2)}`;
    document.getElementById('pay_modal_paid').textContent = `$${paid.toFixed(2)}`;
    document.getElementById('pay_modal_due').textContent = `$${activePayModalDue.toFixed(2)}`;
    document.getElementById('pay_modal_cust_balance').textContent = `$${custBalance.toFixed(2)}`;

    const maxPayable = Math.min(activePayModalDue, activePayModalCustBalance);
    const amountInput = document.getElementById('pay_modal_amount');
    const discountInput = document.getElementById('pay_modal_discount');
    amountInput.value = maxPayable > 0 ? maxPayable.toFixed(2) : '0.00';
    amountInput.max = activePayModalDue.toFixed(2);
    discountInput.value = '0.00';
    document.getElementById('pay_modal_reference').value = '';
    document.getElementById('pay_modal_notes').value = '';

    document.getElementById('pay_modal_balance_warning').classList.toggle('hidden', custBalance + 0.001 >= activePayModalDue);

    const methodSelect = document.getElementById('pay_modal_method');
    const methods = getBranchPaymentMethods(branchId);
    methodSelect.innerHTML = '';
    if (methods.length === 0) {
        const opt = document.createElement('option');
        opt.value = '';
        opt.textContent = 'No methods available';
        methodSelect.appendChild(opt);
    } else {
        let defaultCode = methods[0].code;
        if (methods.some((m) => m.code === 'zaad')) defaultCode = 'zaad';
        else if (methods.some((m) => m.code === 'cash')) defaultCode = 'cash';
        methods.forEach((m) => {
            const opt = document.createElement('option');
            opt.value = m.code;
            opt.textContent = m.name;
            opt.dataset.requiresReference = String(m.requires_reference || 0);
            if (m.code === defaultCode) opt.selected = true;
            methodSelect.appendChild(opt);
        });
    }

    document.getElementById('pay_modal_no_methods').classList.toggle('hidden', methods.length > 0);
    document.getElementById('pay_modal_submit').disabled = (methods.length === 0 || maxPayable <= 0.001);

    updateRepairPayReferenceField();
    recalculateRepairPayModal();

    document.getElementById('repairPayModal').classList.remove('hidden');
    document.body.classList.add('overflow-hidden');
    window.lucide?.createIcons();
    setTimeout(() => amountInput.focus(), 50);
}

function closeRepairPayModal() {
    document.getElementById('repairPayModal').classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
}

function updateRepairPayReferenceField() {
    const methodSelect = document.getElementById('pay_modal_method');
    const selected = methodSelect.options[methodSelect.selectedIndex];
    const reqRef = selected && selected.dataset.requiresReference === '1';
    document.getElementById('pay_modal_ref_wrap').classList.toggle('hidden', !reqRef);
    document.getElementById('pay_modal_notes_wrap').classList.toggle('sm:col-span-2', !reqRef);
    document.getElementById('pay_modal_reference').required = Boolean(reqRef);
}

function recalculateRepairPayModal() {
    const paid = parseFloat(document.getElementById('pay_modal_amount').value || '0') || 0;
    const disc = parseFloat(document.getElementById('pay_modal_discount').value || '0') || 0;
    const remaining = Math.max(0, activePayModalDue - (paid + disc));
    const remEl = document.getElementById('pay_modal_remaining');
    remEl.textContent = `$${remaining.toFixed(2)}`;
    remEl.className = `font-mono font-black ${remaining <= 0.001 ? 'text-emerald-600' : 'text-red-600'}`;
}

document.getElementById('repairPayForm')?.addEventListener('submit', () => {
    clearRepairPaymentCaches();
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeRepairPayModal();
});

function renderRepairRow(job, index) {
    const labels = {
        received: 'Received',
        in_progress: 'In Progress',
        ready_for_pickup: 'Ready',
        delivered: 'Delivered',
        cancelled: 'Cancelled',
    };
    const status = labels[job.status] || job.status;
    const total = Number(job.total_amount || 0);
    const paid = Number(job.paid_amount || 0);
    const due = Math.max(0, total - paid);
    const custBalance = Number(job.customer_balance || 0);
    const canPay = due > 0.001 && job.status !== 'cancelled';
    const jobNo = job.job_number || job.job_no || '';
    const payDataAttrs = `data-job-id="${Number(job.id)}" data-branch-id="${Number(job.branch_id || 0)}" data-job-no="${escapeRepairValue(jobNo)}" data-customer-name="${escapeRepairValue(job.customer_name || 'Customer')}" data-customer-balance="${custBalance.toFixed(2)}" data-total="${total.toFixed(2)}" data-paid="${paid.toFixed(2)}" data-due="${due.toFixed(2)}"`;
    const recordedDate = String(job.intake_date || job.created_at || '').slice(0, 10).split('-').reverse().join('-');
    const technician = job.technician_name && job.technician_name !== 'Unassigned';
    const dueHtml = due <= 0.001
        ? '<span class="inline-flex items-center gap-1 text-emerald-600 font-extrabold text-[11px]"><i data-lucide="check" class="w-3.5 h-3.5"></i><span>Paid</span></span>'
        : (canPay
            ? `<button type="button" onclick="openRepairPayModal(this)" ${payDataAttrs} class="inline-block px-2 py-0.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 font-black text-[10px] border border-red-200 cursor-pointer transition-colors" title="Click to record payment">$${due.toFixed(2)} Due</button>`
            : '<span class="inline-block px-2 py-0.5 rounded-lg bg-slate-100 text-slate-500 font-bold text-[10px] border border-slate-200">Cancelled</span>');
    const payBtnHtml = canPay
        ? `<button type="button" onclick="openRepairPayModal(this)" ${payDataAttrs} class="px-2.5 h-7 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] flex items-center gap-1 transition-colors cursor-pointer" title="Pay Repair Balance"><i data-lucide="banknote" class="w-3.5 h-3.5"></i><span>Pay</span></button>`
        : '';
    const row = document.createElement('tr');
    row.className = 'hover:bg-slate-50/70 transition-colors';
    row.innerHTML = `
        <td class="py-3.5 px-3 text-center font-bold text-slate-400">${index}</td>
        <td class="py-3.5 px-3"><span class="font-bold text-red-600 block tracking-tight">${escapeRepairValue(jobNo)}</span><span class="text-[10px] text-slate-400 block font-mono">Rec: ${escapeRepairValue(recordedDate)}</span></td>
        <td class="py-3.5 px-3"><span class="font-bold text-slate-800 block">${escapeRepairValue(job.customer_name || '')}</span>${job.customer_phone ? `<span class="text-[10px] text-slate-400 flex items-center gap-1"><i data-lucide="phone" class="w-3 h-3 text-slate-400"></i>${escapeRepairValue(job.customer_phone)}</span>` : ''}</td>
        <td class="py-3.5 px-3"><span class="font-bold text-slate-700 block">${escapeRepairValue(job.device_model || job.device_name || '')}</span><span class="text-[10px] text-slate-400 block">${job.brand ? `[${escapeRepairValue(job.brand)}]` : ''} ${job.serial_imei ? `(IMEI/SN: ${escapeRepairValue(job.serial_imei)})` : ''}</span></td>
        <td class="py-3.5 px-3 max-w-[240px]"><p class="text-[11px] text-slate-600 line-clamp-2">${escapeRepairValue(job.reported_problem || '')}</p><div class="flex items-center gap-1.5 mt-1">${Number(job.parts_count || 0) > 0 ? `<span class="inline-block px-1.5 py-0.2 rounded-md bg-blue-50 text-blue-700 font-bold text-[9px] border border-blue-200">${Number(job.parts_count)} parts used</span>` : ''}${job.service_name ? `<span class="inline-block px-1.5 py-0.2 rounded-md bg-amber-50 text-amber-700 font-bold text-[9px] border border-amber-200">${escapeRepairValue(job.service_name)}</span>` : ''}</div></td>
        <td class="py-3.5 px-3">${technician ? `<div class="flex items-center gap-1 text-slate-700 font-bold"><i data-lucide="user-check" class="w-3.5 h-3.5 text-blue-600 shrink-0"></i><span>${escapeRepairValue(job.technician_name)}</span></div>` : '<span class="inline-block px-2 py-0.5 rounded-md bg-slate-100 text-slate-500 font-bold text-[10px] border border-slate-200">Unassigned</span>'}</td>
        <td class="py-3.5 px-3 text-center"><form method="POST" action="repairs.php" data-repair-status-form><input type="hidden" name="update_job_status" value="1"><input type="hidden" name="job_id" value="${Number(job.id)}"><select name="new_status" onchange="clearRepairListCaches(); this.form.submit()" class="px-2 py-1 rounded-full text-[10px] font-black cursor-pointer outline-none border transition-all ${status === 'Ready' ? 'bg-emerald-600 text-white border-emerald-600' : ''} ${status === 'Received' ? 'bg-amber-400 text-slate-900 border-amber-400' : ''} ${status === 'In Progress' ? 'bg-blue-600 text-white border-blue-600' : ''} ${status === 'Delivered' ? 'bg-slate-700 text-white border-slate-700' : ''} ${status === 'Cancelled' ? 'bg-red-600 text-white border-red-600' : ''}"><option value="Received" ${status === 'Received' ? 'selected' : ''}>Received ▾</option><option value="In Progress" ${status === 'In Progress' ? 'selected' : ''}>In Progress ▾</option><option value="Ready" ${status === 'Ready' ? 'selected' : ''}>Ready ▾</option><option value="Delivered" ${status === 'Delivered' ? 'selected' : ''}>Delivered ▾</option><option value="Cancelled" ${status === 'Cancelled' ? 'selected' : ''}>Cancelled ▾</option></select></form></td>
        <td class="py-3.5 px-3 text-center font-black text-red-600">$${total.toFixed(2)}</td>
        <td class="py-3.5 px-3 text-center">${dueHtml}</td>
        <td class="py-3.5 px-3 text-right"><div class="flex items-center justify-end gap-1.5">
            ${payBtnHtml}
            <a href="repair_ticket.php?id=${Number(job.id)}" target="_blank" class="w-7 h-7 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 flex items-center justify-center transition-colors" title="Print Job Ticket"><i data-lucide="printer" class="w-3.5 h-3.5"></i></a>
            <a href="create_repair.php?edit_id=${Number(job.id)}" class="w-7 h-7 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 flex items-center justify-center transition-colors" title="Edit Repair"><i data-lucide="edit-3" class="w-3.5 h-3.5"></i></a>
            <a href="repairs.php?delete_id=${Number(job.id)}&amp;branch=<?= urlencode($currentBranch) ?>" onclick="if (!confirm('Ma hubtaa inaad tirtirto ticket-kan? Dhammaan lacag-bixinnada, iibka la xidhiidha, iyo qalabka waa la celinayaa (Restore stock & delete linked payments/sales)?')) return false; clearRepairPaymentCaches();" class="w-7 h-7 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 flex items-center justify-center transition-colors" title="Delete"><i data-lucide="trash-2" class="w-3.5 h-3.5"></i></a>
        </div></td>`;
    return row;
}

window.initLazyList({
    endpoint: 'api/list_repairs.php',
    cacheNamespace: 'repairs',
    userId: <?= (int) ($_SESSION['user']['id'] ?? 0) ?>,
    tbodyId: 'repairs-tbody',
    infoId: 'repairs-list-info',
    buttonId: 'repairs-load-more',
    initialCount: <?= count($repairJobs) ?>,
    total: <?= $totalRows ?>,
    hasMore: <?= $totalRows > count($repairJobs) ? 'true' : 'false' ?>,
    params: <?= json_encode([
        'status' => $filterStatus,
        'technician' => (string) $filterTech,
        'start_date' => $filterStart,
        'end_date' => $filterEnd,
        'search' => $searchTerm,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    renderRow: (job) => renderRepairRow(job, document.getElementById('repairs-tbody').rows.length + 1),
    onRows: () => window.lucide?.createIcons(),
    onError: (error) => alert(`Could not load more repair jobs: ${error.message}`),
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
