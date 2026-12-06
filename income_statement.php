<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

/**
 * Normalize raw payment method labels into the 7 canonical report channels.
 */
function normalizeReportChannel(string $method): string {
    $m = strtolower(trim($method));
    if ($m === '' || str_contains($m, 'cash')) return 'Cash On Hand';
    if (str_contains($m, 'zaad')) return 'Zaad Service';
    if (str_contains($m, 'dahab')) return 'E-Dahab';
    if (str_contains($m, 'premier')) return 'Premier Wallet';
    if (str_contains($m, 'bank')) return 'Bank Account';
    if (str_contains($m, 'credit')) return 'Credit on Book';
    if (str_contains($m, 'merchant')) return 'MERCHANT';
    return 'Cash On Hand';
}

/**
 * Return an empty channel-totals map matching the 7 payment channels.
 */
function emptyChannelMap(): array {
    return [
        'Cash On Hand'   => 0.00,
        'Zaad Service'   => 0.00,
        'E-Dahab'        => 0.00,
        'Premier Wallet' => 0.00,
        'Bank Account'   => 0.00,
        'Credit on Book' => 0.00,
        'MERCHANT'       => 0.00,
    ];
}

// ── 1. Determine available system date bounds ───────────────────────────────
$isErp = defined('DB_NAME') && DB_NAME === 'erp';
if ($isErp) {
    $dateBoundsSql = "
        SELECT MIN(d) AS min_d, MAX(d) AS max_d FROM (
            SELECT DATE(sale_date) AS d FROM sales WHERE status != 'cancelled'
            UNION ALL
            SELECT DATE(intake_date) AS d FROM repair_jobs WHERE status != 'cancelled'
            UNION ALL
            SELECT DATE(purchase_date) AS d FROM purchases WHERE status != 'cancelled'
            UNION ALL
            SELECT DATE(payment_date) AS d FROM customer_payments WHERE status = 'posted'
        ) AS all_dates
        WHERE d IS NOT NULL
    ";
} else {
    $dateBoundsSql = "
        SELECT MIN(d) AS min_d, MAX(d) AS max_d FROM (
            SELECT DATE(COALESCE(sale_date, DATE(created_at))) AS d FROM sales
            UNION ALL
            SELECT DATE(COALESCE(intake_date, DATE(created_at))) AS d FROM repair_jobs
            UNION ALL
            SELECT DATE(COALESCE(purchase_date, DATE(created_at))) AS d FROM purchases
            UNION ALL
            SELECT DATE(paid_at) AS d FROM payments
        ) AS all_dates
        WHERE d IS NOT NULL
    ";
}
$boundsRow = $pdo->query($dateBoundsSql)->fetch(PDO::FETCH_ASSOC);
$minAvailableDate = $boundsRow['min_d'] ?: date('Y-m-d');
$maxAvailableDate = $boundsRow['max_d'] ?: date('Y-m-d');

// ── 2. Read filter parameters (empty on initial visit) ──────────────────────
$startDate  = trim($_GET['start_date'] ?? '');
$endDate    = trim($_GET['end_date']   ?? '');
$isFiltered = ($startDate !== '' || $endDate !== '' || isset($_GET['filter']));

if ($isFiltered) {
    if ($startDate === '' && $endDate !== '') $startDate = $endDate;
    if ($endDate === '' && $startDate !== '') $endDate = $startDate;
    if ($startDate === '' && $endDate === '') {
        $startDate = $minAvailableDate;
        $endDate   = $maxAvailableDate;
    }
    if ($startDate > $endDate) {
        [$startDate, $endDate] = [$endDate, $startDate];
    }
}

// ── 3. Compute Income Statement figures when filtered ───────────────────────
$salesRevenue          = 0.00;
$salesCogs             = 0.00;
$salesDiscounts        = 0.00;
$salesDuePeriod        = 0.00;
$repairServiceRevenue  = 0.00;
$repairPartsRevenue    = 0.00;
$repairPartsCogs       = 0.00;
$repairDiscounts       = 0.00;
$repairTechCost        = 0.00;
$repairDuePeriod       = 0.00;
$periodNetPurchases    = 0.00;
$periodPaidPurchases   = 0.00;
$periodSupplierDue     = 0.00;
$operatingExpenses     = 0.00;
$allCustomersDue       = 0.00;
$allSuppliersDue       = 0.00;
$totalRecordsFound     = 0;

$salesChannels      = emptyChannelMap();
$repairChannels     = emptyChannelMap();
$collectionChannels = emptyChannelMap();

$bankInflowPeriod   = 0.00;
$bankOutflowPeriod  = 0.00;
$bankCurrentBalance = 0.00;

$periodOtherExpenses = 0.00;
if ($isFiltered) {
    $isAllBranches = ($currentBranch === 'All Branches');

    if ($isErp) {
        $bJoinCond = $isAllBranches ? '1=1' : 'b.name = ?';
        $bParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];

        // A. Sales Revenue & Product COGS (exclude cancelled & returned qtys)
        $siStmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(GREATEST(0, si.qty - si.returned_qty) * si.unit_price), 0) AS rev,
                COALESCE(SUM(GREATEST(0, si.qty - si.returned_qty) * COALESCE(NULLIF(si.unit_cost, 0), NULLIF(p.last_cost, 0), 0)), 0) AS cogs,
                COUNT(*) AS cnt
            FROM sale_items si
            INNER JOIN sales s ON s.id = si.sale_id
            LEFT JOIN branches b ON b.id = s.branch_id
            LEFT JOIN products p ON p.id = si.product_id
            WHERE $bJoinCond
              AND s.status != 'cancelled'
              AND (si.qty - si.returned_qty) > 0
              AND DATE(s.sale_date) BETWEEN ? AND ?
        ");
        $siStmt->execute($bParams);
        $siRow = $siStmt->fetch(PDO::FETCH_ASSOC);
        $salesRevenue = floatval($siRow['rev'] ?? 0);
        $salesCogs    = floatval($siRow['cogs'] ?? 0);
        $totalRecordsFound += intval($siRow['cnt'] ?? 0);

        // B. Sales Discounts, Period Dues & Payment Methods
        $sStmt = $pdo->prepare("
            SELECT s.discount_amount, s.net_total, s.paid_amount, s.balance_amount
            FROM sales s
            LEFT JOIN branches b ON b.id = s.branch_id
            WHERE $bJoinCond
              AND s.status != 'cancelled'
              AND DATE(s.sale_date) BETWEEN ? AND ?
        ");
        $sStmt->execute($bParams);
        foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
            $totalRecordsFound++;
            $due = max(0.0, floatval($sRow['balance_amount']));
            $salesDiscounts += floatval($sRow['discount_amount']);
            $salesDuePeriod += $due;
            if ($due > 0.001) {
                $salesChannels['Credit on Book'] += $due;
            }
        }
        $spPayStmt = $pdo->prepare("
            SELECT cp.amount, COALESCE(pm.name, 'Cash On Hand') AS payment_method
            FROM customer_payments cp
            INNER JOIN sales s ON s.id = cp.sale_id
            LEFT JOIN branches b ON b.id = s.branch_id
            LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
            WHERE cp.status = 'posted'
              AND cp.direction = 'in'
              AND cp.purpose = 'sale'
              AND s.status != 'cancelled'
              AND $bJoinCond
              AND DATE(s.sale_date) BETWEEN ? AND ?
        ");
        $spPayStmt->execute($bParams);
        foreach ($spPayStmt->fetchAll(PDO::FETCH_ASSOC) as $cpRow) {
            $amt = floatval($cpRow['amount']);
            if ($amt > 0) {
                $ch = normalizeReportChannel($cpRow['payment_method'] ?? '');
                $salesChannels[$ch] += $amt;
                if ($ch === 'Bank Account') $bankInflowPeriod += $amt;
            }
        }

        // C. Repair Jobs Revenue, Technician Costs, Period Dues & Payment Methods
        $rStmt = $pdo->prepare("
            SELECT
                r.id,
                r.service_price,
                r.technician_cost,
                r.discount_amount,
                COALESCE(SUM(CASE WHEN rjp.status = 'attached' AND rjp.charge_mode = 'billed' THEN rjp.line_total ELSE 0 END), 0) AS parts_cost,
                COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp WHERE cp.repair_job_id = r.id AND cp.status = 'posted' AND cp.direction = 'in'), 0) AS paid_amount
            FROM repair_jobs r
            LEFT JOIN branches b ON b.id = r.branch_id
            LEFT JOIN repair_job_parts rjp ON rjp.repair_job_id = r.id
            WHERE r.status != 'cancelled'
              AND $bJoinCond
              AND DATE(r.intake_date) BETWEEN ? AND ?
            GROUP BY r.id, r.service_price, r.technician_cost, r.discount_amount
        ");
        $rStmt->execute($bParams);
        foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
            $totalRecordsFound++;
            $tot  = max(0.0, floatval($rRow['service_price']) + floatval($rRow['parts_cost']) - floatval($rRow['discount_amount']));
            $paid = floatval($rRow['paid_amount']);
            $due  = max(0.0, $tot - $paid);

            $repairServiceRevenue += floatval($rRow['service_price']);
            $repairPartsRevenue   += floatval($rRow['parts_cost']);
            $repairTechCost       += floatval($rRow['technician_cost']);
            $repairDiscounts      += floatval($rRow['discount_amount']);
            $repairDuePeriod      += $due;

            if ($due > 0.001) {
                $repairChannels['Credit on Book'] += $due;
            }
        }
        $rpPayStmt = $pdo->prepare("
            SELECT cp.amount, COALESCE(pm.name, 'Cash On Hand') AS payment_method
            FROM customer_payments cp
            INNER JOIN repair_jobs r ON r.id = cp.repair_job_id
            LEFT JOIN branches b ON b.id = r.branch_id
            LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
            WHERE cp.status = 'posted'
              AND cp.direction = 'in'
              AND r.status != 'cancelled'
              AND $bJoinCond
              AND DATE(r.intake_date) BETWEEN ? AND ?
        ");
        $rpPayStmt->execute($bParams);
        foreach ($rpPayStmt->fetchAll(PDO::FETCH_ASSOC) as $rpPay) {
            $amt = floatval($rpPay['amount']);
            if ($amt > 0) {
                $ch = normalizeReportChannel($rpPay['payment_method'] ?? '');
                $repairChannels[$ch] += $amt;
                if ($ch === 'Bank Account') $bankInflowPeriod += $amt;
            }
        }

        // D. Repair Spare Parts COGS
        $rpStmt = $pdo->prepare("
            SELECT COALESCE(SUM(rjp.qty * COALESCE(NULLIF(rjp.unit_cost, 0), NULLIF(p.last_cost, 0), 0)), 0) AS parts_cogs
            FROM repair_job_parts rjp
            INNER JOIN repair_jobs r ON r.id = rjp.repair_job_id
            LEFT JOIN branches b ON b.id = r.branch_id
            LEFT JOIN products p ON p.id = rjp.product_id
            WHERE r.status != 'cancelled'
              AND rjp.status = 'attached'
              AND $bJoinCond
              AND DATE(r.intake_date) BETWEEN ? AND ?
        ");
        $rpStmt->execute($bParams);
        $repairPartsCogs = floatval($rpStmt->fetchColumn() ?: 0);

        // E. Credit Collections (customer_payments)
        $payStmt = $pdo->prepare("
            SELECT cp.amount, COALESCE(pm.name, 'Cash On Hand') AS payment_method
            FROM customer_payments cp
            LEFT JOIN branches b ON b.id = cp.branch_id
            LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
            WHERE cp.status = 'posted'
              AND cp.direction = 'in'
              AND cp.purpose = 'debt_collection'
              AND $bJoinCond
              AND DATE(cp.payment_date) BETWEEN ? AND ?
        ");
        $payStmt->execute($bParams);
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
            $totalRecordsFound++;
            $amt = floatval($pRow['amount']);
            $ch  = normalizeReportChannel($pRow['payment_method'] ?? '');
            $collectionChannels[$ch] += $amt;
            if ($ch === 'Bank Account') $bankInflowPeriod += $amt;
        }

        // F. Purchases / Supplier Period Dues
        $purStmt = $pdo->prepare("
            SELECT pu.net_total, pu.paid_amount, pu.balance_amount
            FROM purchases pu
            LEFT JOIN branches b ON b.id = pu.branch_id
            WHERE pu.status != 'cancelled'
              AND $bJoinCond
              AND DATE(pu.purchase_date) BETWEEN ? AND ?
        ");
        $purStmt->execute($bParams);
        foreach ($purStmt->fetchAll(PDO::FETCH_ASSOC) as $purRow) {
            $totalRecordsFound++;
            $periodNetPurchases  += floatval($purRow['net_total']);
            $periodPaidPurchases += floatval($purRow['paid_amount']);
            $periodSupplierDue   += floatval($purRow['balance_amount']);
        }
        $supBankOut = $pdo->prepare("
            SELECT COALESCE(SUM(sp.amount), 0)
            FROM supplier_payments sp
            LEFT JOIN branches b ON b.id = sp.branch_id
            LEFT JOIN payment_methods pm ON pm.id = sp.payment_method_id
            WHERE sp.status = 'posted'
              AND $bJoinCond
              AND sp.payment_date BETWEEN ? AND ?
              AND LOWER(COALESCE(pm.name, '')) LIKE '%bank%'
        ");
        $supBankOut->execute($bParams);
        $bankOutflowPeriod += floatval($supBankOut->fetchColumn() ?: 0);

        // G. Liabilities & Operating Expenses
        $liabBranch = $isAllBranches ? '1=1' : 'branch = ?';
        $liabParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $liabStmt = $pdo->prepare("
            SELECT paid_amount, payment_account
            FROM liabilities
            WHERE $liabBranch
              AND transaction_type = 'Debit'
              AND payment_date BETWEEN ? AND ?
        ");
        $liabStmt->execute($liabParams);
        foreach ($liabStmt->fetchAll(PDO::FETCH_ASSOC) as $lRow) {
            $paidL = floatval($lRow['paid_amount']);
            if ($paidL > 0 && normalizeReportChannel($lRow['payment_account'] ?? '') === 'Bank Account') {
                $bankOutflowPeriod += $paidL;
            }
        }
        $expStmt = $pdo->prepare("
            SELECT COALESCE(SUM(e.amount), 0)
            FROM expenses e
            LEFT JOIN branches b ON b.id = e.branch_id
            WHERE e.status = 'posted'
              AND $bJoinCond
              AND e.expense_date BETWEEN ? AND ?
        ");
        $expStmt->execute($bParams);
        $periodOtherExpenses = floatval($expStmt->fetchColumn() ?: 0);

        // H. Cumulative All-Time Customer & Supplier Balances + Bank Net Balance
        $custLedger = floatval($pdo->query("SELECT COALESCE(SUM(current_balance), 0) FROM customers WHERE deleted_at IS NULL")->fetchColumn() ?: 0);
        $allSalesDue = floatval($pdo->query("SELECT COALESCE(SUM(GREATEST(0, balance_amount)), 0) FROM sales WHERE status != 'cancelled'")->fetchColumn() ?: 0);
        $allRepDue = floatval($pdo->query("
            SELECT COALESCE(SUM(GREATEST(0,
                r.service_price + COALESCE((SELECT SUM(rjp.line_total) FROM repair_job_parts rjp WHERE rjp.repair_job_id = r.id AND rjp.status = 'attached' AND rjp.charge_mode = 'billed'), 0)
                - r.discount_amount
                - COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp WHERE cp.repair_job_id = r.id AND cp.status = 'posted' AND cp.direction = 'in'), 0)
            )), 0)
            FROM repair_jobs r
            WHERE r.status != 'cancelled'
        ")->fetchColumn() ?: 0);
        $allCustomersDue = max($custLedger, $allSalesDue + $allRepDue);

        $supLedger = floatval($pdo->query("SELECT COALESCE(SUM(current_balance), 0) FROM suppliers WHERE deleted_at IS NULL")->fetchColumn() ?: 0);
        $allPurDue = floatval($pdo->query("SELECT COALESCE(SUM(balance_amount), 0) FROM purchases WHERE status != 'cancelled'")->fetchColumn() ?: 0);
        $allSuppliersDue = max($supLedger, $allPurDue);

        $bankCurrentBalance = floatval($pdo->query("SELECT COALESCE(SUM(current_balance), 0) FROM financial_accounts WHERE account_type = 'bank' AND status = 'active'")->fetchColumn() ?: 0);
    } else {
        // A. Sales Revenue & Product COGS (exclude returned items)
        $siBranch = $isAllBranches ? '1=1' : 'si.branch = ?';
        $siParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $siStmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN si.total_price > 0 THEN si.total_price ELSE si.qty * COALESCE(NULLIF(si.sold_price,0), si.unit_price) END), 0) AS rev,
                COALESCE(SUM(si.qty * COALESCE(NULLIF(si.last_price,0), NULLIF(si.wholesale_price,0), NULLIF(p.last_price,0), NULLIF(p.wholesale_price,0), 0)), 0) AS cogs,
                COUNT(*) AS cnt
            FROM sale_items si
            LEFT JOIN sales s ON (si.sale_id = s.id OR (si.sale_id IS NULL AND (si.transaction_id = s.invoice_number OR REPLACE(si.transaction_id, '#', '') = REPLACE(s.invoice_number, '#', ''))))
            LEFT JOIN products p ON (p.id = si.product_id OR (si.product_id IS NULL AND LOWER(TRIM(p.name)) = LOWER(TRIM(si.product_name))))
            WHERE $siBranch
              AND COALESCE(si.sale_type, 'Retail') != 'Returned'
              AND DATE(COALESCE(s.sale_date, si.created_at, s.created_at)) BETWEEN ? AND ?
        ");
        $siStmt->execute($siParams);
        $siRow = $siStmt->fetch(PDO::FETCH_ASSOC);
        $salesRevenue = floatval($siRow['rev'] ?? 0);
        $salesCogs    = floatval($siRow['cogs'] ?? 0);
        $totalRecordsFound += intval($siRow['cnt'] ?? 0);

        // B. Sales Discounts, Period Dues & Payment Methods
        $sBranch = $isAllBranches ? '1=1' : 's.branch = ?';
        $sParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $sStmt = $pdo->prepare("
            SELECT s.discount, s.total_sale, s.paid_amount, s.payment_method
            FROM sales s
            WHERE $sBranch
              AND DATE(COALESCE(s.sale_date, DATE(s.created_at))) BETWEEN ? AND ?
        ");
        $sStmt->execute($sParams);
        foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
            $totalRecordsFound++;
            $tot  = floatval($sRow['total_sale']);
            $paid = floatval($sRow['paid_amount']);
            $due  = max(0.0, $tot - $paid);

            $salesDiscounts += floatval($sRow['discount']);
            $salesDuePeriod += $due;

            if ($paid > 0) {
                $ch = normalizeReportChannel($sRow['payment_method'] ?? '');
                $salesChannels[$ch] += $paid;
                if ($ch === 'Bank Account') $bankInflowPeriod += $paid;
            }
            if ($due > 0.001) {
                $salesChannels['Credit on Book'] += $due;
            }
        }

        // C. Repair Jobs Revenue, Technician Costs, Period Dues & Payment Methods
        $rBranch = $isAllBranches ? '1=1' : 'r.branch = ?';
        $rParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $rStmt = $pdo->prepare("
            SELECT r.service_cost, r.parts_cost, r.technician_cost, r.discount, r.total_amount, r.paid_amount, r.payment_method
            FROM repair_jobs r
            WHERE r.status != 'Cancelled'
              AND $rBranch
              AND DATE(COALESCE(r.intake_date, DATE(r.created_at))) BETWEEN ? AND ?
        ");
        $rStmt->execute($rParams);
        foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
            $totalRecordsFound++;
            $tot  = floatval($rRow['total_amount']);
            $paid = floatval($rRow['paid_amount']);
            $due  = max(0.0, $tot - $paid);

            $repairServiceRevenue += floatval($rRow['service_cost']);
            $repairPartsRevenue   += floatval($rRow['parts_cost']);
            $repairTechCost       += floatval($rRow['technician_cost']);
            $repairDiscounts      += floatval($rRow['discount']);
            $repairDuePeriod      += $due;

            if ($paid > 0) {
                $ch = normalizeReportChannel($rRow['payment_method'] ?? '');
                $repairChannels[$ch] += $paid;
                if ($ch === 'Bank Account') $bankInflowPeriod += $paid;
            }
            if ($due > 0.001) {
                $repairChannels['Credit on Book'] += $due;
            }
        }

        // D. Repair Spare Parts COGS
        $rpStmt = $pdo->prepare("
            SELECT COALESCE(SUM(rjp.qty * COALESCE(NULLIF(p.last_price,0), NULLIF(p.wholesale_price,0), 0)), 0) AS parts_cogs
            FROM repair_job_parts rjp
            INNER JOIN repair_jobs r ON r.id = rjp.repair_id
            LEFT JOIN products p ON (p.id = rjp.product_id OR (rjp.product_id IS NULL AND LOWER(TRIM(p.name)) = LOWER(TRIM(rjp.part_name))))
            WHERE r.status != 'Cancelled'
              AND $rBranch
              AND DATE(COALESCE(r.intake_date, DATE(r.created_at))) BETWEEN ? AND ?
        ");
        $rpStmt->execute($rParams);
        $repairPartsCogs = floatval($rpStmt->fetchColumn() ?: 0);

        // E. Credit Collections (payments table)
        $payBranch = $isAllBranches ? '1=1' : 'department = ?';
        $payParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $payStmt = $pdo->prepare("
            SELECT amount, payment_method
            FROM payments
            WHERE $payBranch
              AND DATE(paid_at) BETWEEN ? AND ?
        ");
        $payStmt->execute($payParams);
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
            $totalRecordsFound++;
            $amt = floatval($pRow['amount']);
            $ch  = normalizeReportChannel($pRow['payment_method'] ?? '');
            $collectionChannels[$ch] += $amt;
            if ($ch === 'Bank Account') $bankInflowPeriod += $amt;
        }

        // F. Purchases / Supplier Period Dues
        $purBranch = $isAllBranches ? '1=1' : 'warehouse = ?';
        $purParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $purStmt = $pdo->prepare("
            SELECT net_price, paid_amount, balance, payment_method
            FROM purchases
            WHERE $purBranch
              AND DATE(COALESCE(purchase_date, DATE(created_at))) BETWEEN ? AND ?
        ");
        $purStmt->execute($purParams);
        foreach ($purStmt->fetchAll(PDO::FETCH_ASSOC) as $purRow) {
            $totalRecordsFound++;
            $periodNetPurchases  += floatval($purRow['net_price']);
            $paidP                = floatval($purRow['paid_amount']);
            $periodPaidPurchases += $paidP;
            $periodSupplierDue   += floatval($purRow['balance']);
            if ($paidP > 0 && normalizeReportChannel($purRow['payment_method'] ?? '') === 'Bank Account') {
                $bankOutflowPeriod += $paidP;
            }
        }

        // G. Liabilities paid via Bank Account in period (outflow)
        $liabBranch = $isAllBranches ? '1=1' : 'branch = ?';
        $liabParams = $isAllBranches ? [$startDate, $endDate] : [$currentBranch, $startDate, $endDate];
        $liabStmt = $pdo->prepare("
            SELECT paid_amount, payment_account
            FROM liabilities
            WHERE $liabBranch
              AND transaction_type = 'Debit'
              AND payment_date BETWEEN ? AND ?
        ");
        $liabStmt->execute($liabParams);
        foreach ($liabStmt->fetchAll(PDO::FETCH_ASSOC) as $lRow) {
            $paidL = floatval($lRow['paid_amount']);
            if ($paidL > 0 && normalizeReportChannel($lRow['payment_account'] ?? '') === 'Bank Account') {
                $bankOutflowPeriod += $paidL;
            }
        }

        // H. Cumulative All-Time Customer & Supplier Balances + All-Time Bank Net Balance
        $custLedger = floatval($pdo->query("SELECT COALESCE(SUM(balance), 0) FROM customers")->fetchColumn() ?: 0);
        $allSalesDue = floatval($pdo->query("SELECT COALESCE(SUM(GREATEST(0, total_sale - paid_amount)), 0) FROM sales")->fetchColumn() ?: 0);
        $allRepDue   = floatval($pdo->query("SELECT COALESCE(SUM(GREATEST(0, total_amount - paid_amount)), 0) FROM repair_jobs WHERE status != 'Cancelled'")->fetchColumn() ?: 0);
        $allCustomersDue = max($custLedger, $allSalesDue + $allRepDue);

        $supLedger   = floatval($pdo->query("SELECT COALESCE(SUM(balance), 0) FROM suppliers")->fetchColumn() ?: 0);
        $allPurDue   = floatval($pdo->query("SELECT COALESCE(SUM(balance), 0) FROM purchases")->fetchColumn() ?: 0);
        $allSuppliersDue = max($supLedger, $allPurDue);

        // All-time bank balance across Bank Account / Bank Transfer transactions
        $bankInAll = floatval($pdo->query("
            SELECT
                (SELECT COALESCE(SUM(paid_amount), 0) FROM sales WHERE LOWER(payment_method) LIKE '%bank%')
              + (SELECT COALESCE(SUM(paid_amount), 0) FROM repair_jobs WHERE status != 'Cancelled' AND LOWER(payment_method) LIKE '%bank%')
              + (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE LOWER(payment_method) LIKE '%bank%')
        ")->fetchColumn() ?: 0);
        $bankOutAll = floatval($pdo->query("
            SELECT
                (SELECT COALESCE(SUM(paid_amount), 0) FROM purchases WHERE LOWER(payment_method) LIKE '%bank%')
              + (SELECT COALESCE(SUM(paid_amount), 0) FROM liabilities WHERE transaction_type = 'Debit' AND LOWER(payment_account) LIKE '%bank%')
        ")->fetchColumn() ?: 0);
        $bankCurrentBalance = $bankInAll - $bankOutAll;
    }
}

// ── 4. Derived Statement Totals ─────────────────────────────────────────────
$totalRepairRevenue = $repairServiceRevenue + $repairPartsRevenue;
$grossRevenue       = $salesRevenue + $totalRepairRevenue;
$totalDiscounts     = $salesDiscounts + $repairDiscounts;
$netOperatingRev    = $grossRevenue - $totalDiscounts;
$totalCogs          = $salesCogs + $repairPartsCogs;
$grossProfit        = $netOperatingRev - $totalCogs;
$operatingExpenses  = $repairTechCost + $periodOtherExpenses;
$netIncome          = $grossProfit - $operatingExpenses;
$totalCustomerDue   = $salesDuePeriod + $repairDuePeriod;
$bankNetPeriodFlow  = $bankInflowPeriod - $bankOutflowPeriod;

// Channel display metadata for the 3 payment method cards
$channelRowsMeta = [
    ['name' => 'Cash On Hand',   'icon' => '💵'],
    ['name' => 'Zaad Service',   'icon' => '📱'],
    ['name' => 'E-Dahab',        'icon' => '📲'],
    ['name' => 'Premier Wallet', 'icon' => ''],
    ['name' => 'Bank Account',   'icon' => '🏦'],
    ['name' => 'Credit on Book', 'icon' => ''],
    ['name' => 'MERCHANT',       'icon' => ''],
];

$paymentBreakdownCards = [
    ['title' => 'Sales Payment Methods',  'icon' => 'shopping-cart', 'color' => 'text-[#c00000]',  'iconColor' => 'text-blue-600',   'data' => $salesChannels],
    ['title' => 'Repair Payment Methods', 'icon' => 'wrench',        'color' => 'text-orange-600', 'iconColor' => 'text-orange-500', 'data' => $repairChannels],
    ['title' => 'Credit Collections',     'icon' => 'hand-coins',    'color' => 'text-sky-600',    'iconColor' => 'text-sky-600',    'data' => $collectionChannels],
];

$currentUserName = $_SESSION['user']['name'] ?? 'Ridwaan';
?>

<style>
    @media print {
        @page { size: A4 portrait; margin: 8mm; }
        body {
            background: #fff !important;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        aside, header, .no-print, #toast-container {
            display: none !important;
        }
        main {
            padding: 0 !important;
            margin: 0 !important;
            width: 100% !important;
        }
        #income-statement-printable {
            box-shadow: none !important;
            border: none !important;
        }
    }
</style>

<main class="flex-1 min-w-0 space-y-5">

    <!-- ── TOP FILTER PANEL (Always visible, matches Screenshot 4) ───────── -->
    <section class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4 no-print">
        <div>
            <h1 class="text-xl font-black text-slate-800 tracking-tight">Income Statement</h1>
            <p class="text-xs text-slate-500 mt-0.5">Manage your Income Statement</p>
        </div>

        <!-- Available date range banner -->
        <div class="bg-slate-200/75 border border-slate-200 rounded-lg px-4 py-3 text-xs text-slate-700">
            Income statement data is currently available from
            <strong class="font-bold text-slate-900"><?= htmlspecialchars($minAvailableDate) ?></strong> to
            <strong class="font-bold text-slate-900"><?= htmlspecialchars($maxAvailableDate) ?></strong>.
        </div>

        <!-- Filter Form -->
        <form method="GET" action="income_statement.php" id="income-filter-form" class="space-y-3">
            <input type="hidden" name="branch" value="<?= htmlspecialchars($currentBranch) ?>">
            <input type="hidden" name="filter" value="1">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <input type="date"
                           name="start_date"
                           id="is-start-date"
                           value="<?= htmlspecialchars($startDate) ?>"
                           class="w-full px-3.5 py-2.5 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-800 focus:border-[#0ea5e9] focus:ring-1 focus:ring-[#0ea5e9] outline-none">
                </div>
                <div>
                    <input type="date"
                           name="end_date"
                           id="is-end-date"
                           value="<?= htmlspecialchars($endDate) ?>"
                           class="w-full px-3.5 py-2.5 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-800 focus:border-[#0ea5e9] focus:ring-1 focus:ring-[#0ea5e9] outline-none">
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 pt-1">
                <button type="submit"
                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#00a8e8] hover:bg-sky-600 text-white text-xs font-bold shadow-xs transition-all active:scale-95 cursor-pointer">
                    <i data-lucide="filter" class="w-3.5 h-3.5"></i>
                    <span>Filter</span>
                </button>
                <button type="button"
                        onclick="printIncomeReport()"
                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#22c55e] hover:bg-green-600 text-white text-xs font-bold shadow-xs transition-all active:scale-95 cursor-pointer">
                    <i data-lucide="printer" class="w-3.5 h-3.5"></i>
                    <span>Print</span>
                </button>
                <button type="button"
                        onclick="exportIncomeExcel()"
                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#15803d] hover:bg-emerald-800 text-white text-xs font-bold shadow-xs transition-all active:scale-95 cursor-pointer">
                    <i data-lucide="table" class="w-3.5 h-3.5"></i>
                    <span>Excel</span>
                </button>
                <button type="button"
                        onclick="printIncomeReport()"
                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#dc2626] hover:bg-red-700 text-white text-xs font-bold shadow-xs transition-all active:scale-95 cursor-pointer">
                    <i data-lucide="file-text" class="w-3.5 h-3.5"></i>
                    <span>PDF</span>
                </button>
            </div>
        </form>

        <div class="border-t border-slate-100 pt-1"></div>
    </section>

    <?php if ($isFiltered): ?>
    <!-- ── REPORT BODY (Shown after choosing dates and clicking Filter) ──── -->
    <div id="income-statement-printable" class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 sm:p-6 space-y-6">

        <?php if ($totalRecordsFound === 0): ?>
        <!-- No Records Banner (matches Screenshot 1) -->
        <div class="bg-cyan-50 border border-cyan-200 rounded-lg px-4 py-3 text-xs text-cyan-800 no-print">
            No records were found for the selected date range. The report is shown with zero totals. Try a date between
            <strong class="font-bold"><?= htmlspecialchars($minAvailableDate) ?></strong> and
            <strong class="font-bold"><?= htmlspecialchars($maxAvailableDate) ?></strong>.
        </div>
        <?php endif; ?>

        <!-- ── 6 KPI SUMMARY CARDS (matches Screenshot 1) ──────────────── -->
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <!-- 1. SALES REVENUE -->
            <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs">
                <div class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 tracking-wider">
                    <i data-lucide="shopping-cart" class="w-3.5 h-3.5 text-blue-600"></i>
                    <span>SALES REVENUE</span>
                </div>
                <div class="text-lg font-black text-[#c00000] mt-1.5">$<?= number_format($salesRevenue, 2) ?></div>
                <div class="text-[10px] text-slate-400 mt-0.5">Product item sales</div>
            </div>

            <!-- 2. REPAIR REVENUE -->
            <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs">
                <div class="flex items-center gap-1.5 text-[10px] font-black uppercase text-orange-600 tracking-wider">
                    <i data-lucide="wrench" class="w-3.5 h-3.5 text-orange-500"></i>
                    <span>REPAIR REVENUE</span>
                </div>
                <div class="text-lg font-black text-orange-500 mt-1.5">$<?= number_format($totalRepairRevenue, 2) ?></div>
                <div class="text-[10px] text-slate-400 mt-0.5">Labor &amp; spare parts</div>
            </div>

            <!-- 3. GROSS REVENUE -->
            <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs">
                <div class="flex items-center gap-1.5 text-[10px] font-black uppercase text-sky-700 tracking-wider">
                    <i data-lucide="wallet" class="w-3.5 h-3.5 text-sky-600"></i>
                    <span>GROSS REVENUE</span>
                </div>
                <div class="text-lg font-black text-sky-600 mt-1.5">$<?= number_format($grossRevenue, 2) ?></div>
                <div class="text-[10px] text-slate-400 mt-0.5">Sales + Repairs</div>
            </div>

            <!-- 4. TOTAL COGS -->
            <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs">
                <div class="flex items-center gap-1.5 text-[10px] font-black uppercase text-slate-600 tracking-wider">
                    <i data-lucide="layers" class="w-3.5 h-3.5 text-slate-500"></i>
                    <span>TOTAL COGS</span>
                </div>
                <div class="text-lg font-black text-slate-700 mt-1.5">$<?= number_format($totalCogs, 2) ?></div>
                <div class="text-[10px] text-slate-400 mt-0.5">Item &amp; parts cost</div>
            </div>

            <!-- 5. TOTAL EXPENSES -->
            <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs">
                <div class="flex items-center gap-1.5 text-[10px] font-black uppercase text-[#c00000] tracking-wider">
                    <i data-lucide="receipt" class="w-3.5 h-3.5 text-[#c00000]"></i>
                    <span>TOTAL EXPENSES</span>
                </div>
                <div class="text-lg font-black text-[#c00000] mt-1.5">$<?= number_format($operatingExpenses, 2) ?></div>
                <div class="text-[10px] text-slate-400 mt-0.5">Operating expenses</div>
            </div>

            <!-- 6. NET INCOME -->
            <div class="rounded-xl border <?= $netIncome >= 0 ? 'border-emerald-300 bg-emerald-50/70' : 'border-red-300 bg-red-50/70' ?> p-3.5 shadow-2xs">
                <div class="flex items-center gap-1.5 text-[10px] font-black uppercase <?= $netIncome >= 0 ? 'text-emerald-700' : 'text-red-700' ?> tracking-wider">
                    <span>NET INCOME</span>
                </div>
                <div class="text-lg font-black <?= $netIncome >= 0 ? 'text-emerald-600' : 'text-red-600' ?> mt-1.5">
                    <?= $netIncome < 0 ? '-$' . number_format(abs($netIncome), 2) : '$' . number_format($netIncome, 2) ?>
                </div>
                <div class="text-[10px] <?= $netIncome >= 0 ? 'text-emerald-700' : 'text-red-700' ?> font-semibold mt-0.5">
                    <?= $netIncome >= 0 ? 'Net Profit' : 'Net Loss' ?>
                </div>
            </div>
        </div>

        <!-- ── CENTERED COMPANY HEADER & REPORT TITLE ──────────────────── -->
        <div class="text-center pt-2 space-y-1.5">
            <img src="assets/images/amaani-logo.jpg" alt="AMAANI ELECTRONICS" class="h-14 w-auto mx-auto object-contain">
            <h2 class="text-lg font-black text-[#c00000] uppercase tracking-wider">AMAANI ELECTRONICS</h2>
            <p class="text-[11px] italic text-slate-600">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <div class="text-[11px] text-slate-600 flex items-center justify-center flex-wrap gap-2">
                <span>📞 Tel: 634547497 / 0634515815</span>
                <span class="text-slate-300">|</span>
                <span class="font-bold text-emerald-600">ZAAD: 509900</span>
                <span class="text-slate-300">|</span>
                <span class="font-bold text-amber-600">eDahab: 721118</span>
            </div>
            <div class="h-0.5 bg-[#c00000] w-full mt-3"></div>
            <h3 class="text-sm font-black text-[#c00000] uppercase tracking-widest pt-3">INCOME STATEMENT REPORT</h3>
        </div>

        <!-- ── MAIN INCOME STATEMENT TABLE (Sections 1 to 5) ────────────── -->
        <div class="overflow-x-auto">
            <table id="income-statement-table" class="w-full text-xs border-collapse border border-slate-200">
                <thead>
                    <tr class="bg-slate-50 border-b border-slate-200">
                        <th class="py-3 px-4 text-center font-black text-[#c00000] border-r border-slate-200 w-1/2">Category</th>
                        <th class="py-3 px-4 text-center font-black text-[#c00000] border-r border-slate-200 w-1/4">Income / Revenue</th>
                        <th class="py-3 px-4 text-center font-black text-[#c00000] w-1/4">Cost &amp; Expense</th>
                    </tr>
                </thead>
                <tbody>
                    <!-- Report Period -->
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 font-semibold text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="calendar" class="w-3.5 h-3.5 text-slate-500"></i>
                                <span>Report Period</span>
                            </span>
                        </td>
                        <td colspan="2" class="py-2.5 px-4 text-center font-semibold text-slate-700">
                            <?= htmlspecialchars($startDate) ?> &mdash; <?= htmlspecialchars($endDate) ?>
                        </td>
                    </tr>

                    <!-- 1. OPERATING REVENUE -->
                    <tr class="border-b border-slate-200 bg-slate-50/70">
                        <td colspan="3" class="py-2.5 px-4 font-black text-[#c00000] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="coins" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>1. OPERATING REVENUE</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="shopping-bag" class="w-3.5 h-3.5 text-slate-500"></i>
                                <span>Total Sales Revenue (Product Sales)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 font-bold text-sky-700 border-r border-slate-200">$<?= number_format($salesRevenue, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="wrench" class="w-3.5 h-3.5 text-slate-500"></i>
                                <span>Repair Service Revenue (Labor / Service)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 font-semibold text-slate-700 border-r border-slate-200">$<?= number_format($repairServiceRevenue, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-slate-200/75">
                        <td class="py-2.5 px-4 font-semibold text-slate-800 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="cpu" class="w-3.5 h-3.5 text-slate-600"></i>
                                <span>Repair Spare Parts Revenue</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 font-bold text-slate-800 border-r border-slate-200">$<?= number_format($repairPartsRevenue, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 font-bold text-orange-600 border-r border-slate-200">
                            &bull; Total Repairing Revenue
                        </td>
                        <td class="py-2.5 px-4 font-bold text-orange-600 border-r border-slate-200">$<?= number_format($totalRepairRevenue, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-sky-50">
                        <td class="py-2.5 px-4 font-black text-sky-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="calculator" class="w-3.5 h-3.5 text-sky-700"></i>
                                <span>TOTAL GROSS REVENUE (Sales + Repairing)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 font-black text-sky-700 border-r border-slate-200">$<?= number_format($grossRevenue, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>

                    <!-- 2. DISCOUNTS -->
                    <tr class="border-b border-slate-200 bg-slate-50/70">
                        <td colspan="3" class="py-2.5 px-4 font-black text-[#c00000] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="tag" class="w-3.5 h-3.5 text-amber-500"></i>
                                <span>2. DISCOUNTS</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">Sales Discounts</td>
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">$<?= number_format($salesDiscounts, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">Repairing Discounts</td>
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">$<?= number_format($repairDiscounts, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-amber-50/90">
                        <td class="py-2.5 px-4 font-bold text-amber-700 border-r border-slate-200">Total Discounts</td>
                        <td class="py-2.5 px-4 font-bold text-amber-700 border-r border-slate-200">$<?= number_format($totalDiscounts, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 font-black text-emerald-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="check-circle" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>NET OPERATING REVENUE (Total Revenue - Discounts)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 font-black text-emerald-700 border-r border-slate-200">$<?= number_format($netOperatingRev, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>

                    <!-- 3. COST OF GOODS SOLD (COGS) -->
                    <tr class="border-b border-slate-200 bg-slate-50/70">
                        <td colspan="3" class="py-2.5 px-4 font-black text-[#c00000] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="boxes" class="w-3.5 h-3.5 text-sky-600"></i>
                                <span>3. COST OF GOODS SOLD (COGS)</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">Sales Products COGS (Purchase Cost of Goods Sold)</td>
                        <td class="py-2.5 px-4 border-r border-slate-200"></td>
                        <td class="py-2.5 px-4 font-semibold text-slate-700">$<?= number_format($salesCogs, 2) ?></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">Repairing Spare Parts COGS (Inventory Cost of Used Parts)</td>
                        <td class="py-2.5 px-4 border-r border-slate-200"></td>
                        <td class="py-2.5 px-4 font-semibold text-slate-700">$<?= number_format($repairPartsCogs, 2) ?></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 font-bold text-slate-800 border-r border-slate-200">&bull; Total Cost Of Goods Sold (COGS)</td>
                        <td class="py-2.5 px-4 border-r border-slate-200"></td>
                        <td class="py-2.5 px-4 font-bold text-slate-800">$<?= number_format($totalCogs, 2) ?></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-emerald-50/60">
                        <td class="py-2.5 px-4 font-black text-emerald-700 border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="scale" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>GROSS PROFIT (Net Revenue - Total COGS)</span>
                            </span>
                        </td>
                        <td class="py-2.5 px-4 font-black text-emerald-700 border-r border-slate-200">$<?= number_format($grossProfit, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>

                    <!-- 4. OPERATING EXPENSES -->
                    <tr class="border-b border-slate-200 bg-slate-50/70">
                        <td colspan="3" class="py-2.5 px-4 font-black text-[#c00000] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="receipt" class="w-3.5 h-3.5 text-[#c00000]"></i>
                                <span>4. OPERATING EXPENSES</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 text-slate-700 border-r border-slate-200">Total Operating Expenses (Technician Labor &amp; Expenses)</td>
                        <td class="py-2.5 px-4 border-r border-slate-200"></td>
                        <td class="py-2.5 px-4 font-bold text-[#c00000]">$<?= number_format($operatingExpenses, 2) ?></td>
                    </tr>

                    <!-- NET INCOME -->
                    <tr class="border-t-2 border-b-2 <?= $netIncome >= 0 ? 'border-emerald-600 bg-emerald-50/40' : 'border-red-600 bg-red-50/40' ?>">
                        <td class="py-3 px-4 font-black <?= $netIncome >= 0 ? 'text-emerald-800' : 'text-red-800' ?> border-r border-slate-200">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="trophy" class="w-4 h-4 <?= $netIncome >= 0 ? 'text-emerald-600' : 'text-red-600' ?>"></i>
                                <span>NET INCOME (Gross Profit - Total Expenses)</span>
                            </span>
                        </td>
                        <td colspan="2" class="py-3 px-4 font-black text-sm <?= $netIncome >= 0 ? 'text-emerald-700' : 'text-red-700' ?>">
                            <?= $netIncome < 0 ? '-$' . number_format(abs($netIncome), 2) : '$' . number_format($netIncome, 2) ?>
                            <span class="ml-2 text-[11px] uppercase tracking-wider px-2 py-0.5 rounded <?= $netIncome >= 0 ? 'bg-emerald-600 text-white' : 'bg-red-600 text-white' ?>">
                                <?= $netIncome >= 0 ? 'PROFIT' : 'LOSS' ?>
                            </span>
                        </td>
                    </tr>

                    <!-- 5. RECEIVABLES & PAYABLES (PERIOD DUES) -->
                    <tr class="border-b border-slate-200 bg-slate-50/70">
                        <td colspan="3" class="py-2.5 px-4 font-black text-[#c00000] uppercase tracking-wide">
                            <span class="inline-flex items-center gap-1.5">
                                <i data-lucide="scale" class="w-3.5 h-3.5 text-sky-600"></i>
                                <span>5. RECEIVABLES &amp; PAYABLES (PERIOD DUES)</span>
                            </span>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 border-r border-slate-200">
                            <div class="font-semibold text-slate-800 flex items-center gap-1.5">
                                <i data-lucide="users" class="w-3.5 h-3.5 text-sky-600"></i>
                                <span>Total Customer Due (Period Sales &amp; Repair Credit Owed by Customers)</span>
                            </div>
                            <div class="text-[11px] text-slate-500 pl-5 mt-0.5">
                                Sales Due: <strong class="text-slate-700">$<?= number_format($salesDuePeriod, 2) ?></strong>
                                &bull;
                                Repair Due: <strong class="text-slate-700">$<?= number_format($repairDuePeriod, 2) ?></strong>
                            </div>
                        </td>
                        <td class="py-2.5 px-4 font-bold text-sky-600 border-r border-slate-200">$<?= number_format($totalCustomerDue, 2) ?></td>
                        <td class="py-2.5 px-4"></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-white">
                        <td class="py-2.5 px-4 border-r border-slate-200">
                            <div class="font-semibold text-slate-800 flex items-center gap-1.5">
                                <i data-lucide="truck" class="w-3.5 h-3.5 text-amber-500"></i>
                                <span>Total Supplier Due (Period Purchase Balance Owed to Suppliers)</span>
                            </div>
                            <div class="text-[11px] text-slate-500 pl-5 mt-0.5">
                                Net Purchases: <strong class="text-slate-700">$<?= number_format($periodNetPurchases, 2) ?></strong>
                                &bull;
                                Paid: <strong class="text-slate-700">$<?= number_format($periodPaidPurchases, 2) ?></strong>
                            </div>
                        </td>
                        <td class="py-2.5 px-4 border-r border-slate-200"></td>
                        <td class="py-2.5 px-4 font-bold text-[#c00000]">$<?= number_format($periodSupplierDue, 2) ?></td>
                    </tr>
                    <tr class="border-b border-slate-200 bg-slate-50/40">
                        <td class="py-2.5 px-4 text-slate-600 font-medium border-r border-slate-200">
                            &bull; Cumulative Outstanding Balances (All Time Across System)
                        </td>
                        <td class="py-2.5 px-4 text-sky-700 font-semibold border-r border-slate-200">
                            All Customers: <strong>$<?= number_format($allCustomersDue, 2) ?></strong>
                        </td>
                        <td class="py-2.5 px-4 text-slate-700 font-semibold">
                            All Suppliers: <strong>$<?= number_format($allSuppliersDue, 2) ?></strong>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- ── 3 PAYMENT METHOD BREAKDOWN CARDS (matches Screenshot 3) ─── -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            <?php foreach ($paymentBreakdownCards as $card): ?>
            <div class="rounded-xl border border-slate-200 bg-white overflow-hidden shadow-2xs">
                <div class="px-4 py-3 border-b border-slate-100 flex items-center gap-2">
                    <i data-lucide="<?= $card['icon'] ?>" class="w-4 h-4 <?= $card['iconColor'] ?>"></i>
                    <h4 class="text-xs font-black <?= $card['color'] ?>"><?= htmlspecialchars($card['title']) ?></h4>
                </div>
                <table class="w-full text-xs border-collapse">
                    <thead>
                        <tr class="bg-slate-50 border-b border-slate-200">
                            <th class="py-2 px-4 text-center font-black text-[#c00000] border-r border-slate-200">Method</th>
                            <th class="py-2 px-4 text-center font-black text-[#c00000]">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($channelRowsMeta as $idx => $meta):
                            $bg = ($idx % 2 === 0) ? 'bg-slate-200/60' : 'bg-white';
                            $val = $card['data'][$meta['name']] ?? 0.00;
                        ?>
                        <tr class="<?= $bg ?> border-b border-slate-200/80 last:border-b-0">
                            <td class="py-2 px-4 font-semibold text-slate-700 border-r border-slate-200/80">
                                <?php if ($meta['icon'] !== ''): ?>
                                    <span class="mr-1.5"><?= $meta['icon'] ?></span>
                                <?php endif; ?>
                                <?= htmlspecialchars($meta['name']) ?>
                            </td>
                            <td class="py-2 px-4 font-semibold text-slate-800">$<?= number_format($val, 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- ── BANK ACCOUNTS & CASH AT BANK CARD (matches Screenshot 3) ─── -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden shadow-2xs">
            <div class="px-4 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <i data-lucide="landmark" class="w-4 h-4 text-blue-700"></i>
                    <h4 class="text-xs font-black text-[#c00000]">Bank Accounts &amp; Cash at Bank</h4>
                </div>
                <div class="flex flex-wrap items-center gap-3 text-[11px] font-bold">
                    <span class="text-emerald-600">&darr; Inflow: +$<?= number_format($bankInflowPeriod, 2) ?></span>
                    <span class="text-red-600">&uarr; Outflow: -$<?= number_format($bankOutflowPeriod, 2) ?></span>
                    <span class="px-3 py-1 rounded-md bg-[#c00000] text-white font-black shadow-2xs">
                        Total Bank Balance: $<?= number_format($bankCurrentBalance, 2) ?>
                    </span>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs border-collapse">
                    <thead>
                        <tr class="bg-slate-50 border-b border-slate-200 text-[#c00000] font-black">
                            <th class="py-2.5 px-3 text-center border-r border-slate-200">Bank Name</th>
                            <th class="py-2.5 px-3 text-center border-r border-slate-200">Account Number</th>
                            <th class="py-2.5 px-3 text-center border-r border-slate-200">Branch / Account Name</th>
                            <th class="py-2.5 px-3 text-center border-r border-slate-200">Period Deposits (In)</th>
                            <th class="py-2.5 px-3 text-center border-r border-slate-200">Period Withdrawals (Out)</th>
                            <th class="py-2.5 px-3 text-center border-r border-slate-200">Net Period Flow</th>
                            <th class="py-2.5 px-3 text-center">Current Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-slate-200 bg-white">
                            <td class="py-2.5 px-3 font-bold text-blue-700 border-r border-slate-200">
                                <span class="inline-flex items-center gap-1.5">
                                    <i data-lucide="landmark" class="w-3.5 h-3.5 text-blue-600"></i>
                                    <span>Premier Bank / Bank Account</span>
                                </span>
                            </td>
                            <td class="py-2.5 px-3 text-center border-r border-slate-200">
                                <span class="px-2 py-0.5 rounded bg-slate-100 border border-slate-200 text-slate-600 font-mono text-[11px]">Bank Transfer</span>
                            </td>
                            <td class="py-2.5 px-3 text-slate-700 border-r border-slate-200"><?= htmlspecialchars($currentBranch) ?></td>
                            <td class="py-2.5 px-3 font-bold text-emerald-600 border-r border-slate-200">+$<?= number_format($bankInflowPeriod, 2) ?></td>
                            <td class="py-2.5 px-3 font-bold text-red-600 border-r border-slate-200">-$<?= number_format($bankOutflowPeriod, 2) ?></td>
                            <td class="py-2.5 px-3 font-bold <?= $bankNetPeriodFlow >= 0 ? 'text-emerald-600' : 'text-red-600' ?> border-r border-slate-200">
                                <?= ($bankNetPeriodFlow >= 0 ? '+$' : '-$') . number_format(abs($bankNetPeriodFlow), 2) ?>
                            </td>
                            <td class="py-2.5 px-3 font-black text-blue-600">$<?= number_format($bankCurrentBalance, 2) ?></td>
                        </tr>
                        <tr class="bg-slate-200/75 font-black">
                            <td colspan="3" class="py-2.5 px-3 text-[#c00000] border-r border-slate-200">
                                <span class="inline-flex items-center gap-1.5">
                                    <i data-lucide="calculator" class="w-3.5 h-3.5"></i>
                                    <span>Total All Bank Accounts</span>
                                </span>
                            </td>
                            <td class="py-2.5 px-3 text-emerald-700 border-r border-slate-200">+$<?= number_format($bankInflowPeriod, 2) ?></td>
                            <td class="py-2.5 px-3 text-red-700 border-r border-slate-200">-$<?= number_format($bankOutflowPeriod, 2) ?></td>
                            <td class="py-2.5 px-3 <?= $bankNetPeriodFlow >= 0 ? 'text-emerald-700' : 'text-red-700' ?> border-r border-slate-200">
                                <?= ($bankNetPeriodFlow >= 0 ? '+$' : '-$') . number_format(abs($bankNetPeriodFlow), 2) ?>
                            </td>
                            <td class="py-2.5 px-3 text-blue-700">$<?= number_format($bankCurrentBalance, 2) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ── REPORT FOOTER (matches Screenshot 3) ────────────────────── -->
        <div class="border-t border-slate-200 pt-3 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
            <div>
                <span class="font-black text-[#c00000]">AMAANI ELECTRONICS</span>
                &bull;
                <span class="italic">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</span>
            </div>
            <div>
                Tel: <strong class="text-slate-700">634547497 / 0634515815</strong>
                <span class="text-slate-300 mx-1">|</span>
                <span class="font-bold text-emerald-600">ZAAD: 509900</span>
                <span class="text-slate-300 mx-1">|</span>
                <span class="font-bold text-amber-600">eDahab: 721118</span>
            </div>
            <div class="text-slate-400">
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($currentUserName) ?>
            </div>
        </div>

    </div><!-- End #income-statement-printable -->
    <?php endif; ?>

</main>

<script>
function printIncomeReport() {
    const reportEl = document.getElementById('income-statement-printable');
    if (!reportEl) {
        alert('Please choose Start Date and End Date and click Filter first.');
        return;
    }
    window.print();
}

function exportIncomeExcel() {
    const tableEl = document.getElementById('income-statement-table');
    if (!tableEl) {
        alert('Please choose Start Date and End Date and click Filter first.');
        return;
    }
    const start = document.getElementById('is-start-date')?.value || 'all';
    const end   = document.getElementById('is-end-date')?.value   || 'all';
    const html  = `
        <html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">
        <head><meta charset="UTF-8"></head>
        <body>
            <h3>AMAANI ELECTRONICS - INCOME STATEMENT REPORT (${start} to ${end})</h3>
            ${tableEl.outerHTML}
        </body>
        </html>
    `;
    const blob = new Blob(['\ufeff', html], { type: 'application/vnd.ms-excel' });
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href     = url;
    a.download = `Income_Statement_${start}_to_${end}.xls`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
