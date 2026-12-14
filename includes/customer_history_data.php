<?php
declare(strict_types=1);

if (!function_exists('loadCustomerHistoryData')) {
    function loadCustomerHistoryData(PDO $pdo, array $input, bool $includeRecords = true): array
    {
        $isErp         = defined('DB_NAME') && DB_NAME === 'erp';
        $customerId    = intval($input['customer_id'] ?? 0);
        $searchQuery   = trim((string) ($input['q'] ?? ''));
        $deptFilter    = trim((string) ($input['dept'] ?? 'All Departments'));
        $invoiceStatus = trim((string) ($input['inv_status'] ?? 'All Invoices'));
        $startDate     = trim((string) ($input['start_date'] ?? ''));
        $endDate       = trim((string) ($input['end_date'] ?? ''));
        if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $balCol  = $isErp ? 'current_balance' : 'balance';
        $delCond = $isErp ? 'WHERE deleted_at IS NULL' : '';

        $customerOptions = $pdo->query("
            SELECT id, name, COALESCE(phone, '') AS phone, {$balCol} AS balance
            FROM customers
            {$delCond}
            ORDER BY name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $branchesList = $pdo->query("SELECT name FROM branches ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($branchesList)) {
            $branchesList = ['Boorama Branch'];
        }

        $hasSelection         = ($customerId > 0 || $searchQuery !== '');
        $invoices             = [];
        $settlements          = [];
        $matchedCustomerIds   = [];
        $totalInvoices        = 0;
        $totalSettlements     = 0;
        $totalProductsQty     = 0.0;
        $totalInvoiced        = 0.00;
        $invoicePayments      = 0.00;
        $invoiceDues          = 0.00;
        $debtSettlements      = 0.00;
        $netBalanceDue        = 0.00;
        $selectedCustomerInfo = [
            'name'    => $searchQuery !== '' ? $searchQuery : 'All Customers',
            'phone'   => '0',
            'address' => 'Boorama',
        ];

        if ($hasSelection) {
            if ($isErp) {
                if ($customerId > 0) {
                    $cStmt = $pdo->prepare("
                        SELECT id, name, COALESCE(NULLIF(phone, ''), '0') AS phone,
                               COALESCE(NULLIF(address, ''), 'Boorama') AS address, current_balance
                        FROM customers
                        WHERE id = ? AND deleted_at IS NULL
                    ");
                    $cStmt->execute([$customerId]);
                    $cRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    $kw = '%' . $searchQuery . '%';
                    $cStmt = $pdo->prepare("
                        SELECT DISTINCT c.id, c.name, COALESCE(NULLIF(c.phone, ''), '0') AS phone,
                               COALESCE(NULLIF(c.address, ''), 'Boorama') AS address, c.current_balance
                        FROM customers c
                        LEFT JOIN sales s ON s.customer_id = c.id
                        WHERE c.deleted_at IS NULL
                          AND (c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR COALESCE(s.sale_no, '') LIKE ?)
                    ");
                    $cStmt->execute([$kw, $kw, $kw]);
                    $cRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);
                }

                if (!empty($cRows)) {
                    $selectedCustomerInfo = [
                        'name'    => count($cRows) === 1 ? $cRows[0]['name'] : ($searchQuery !== '' ? $searchQuery : 'Multiple Customers'),
                        'phone'   => count($cRows) === 1 ? $cRows[0]['phone'] : 'Multiple',
                        'address' => count($cRows) === 1 ? $cRows[0]['address'] : 'Boorama',
                    ];
                }
                foreach ($cRows as $cr) {
                    $matchedCustomerIds[] = intval($cr['id']);
                    $netBalanceDue += floatval($cr['current_balance']);
                }

                $sWhere  = ["s.status != 'cancelled'"];
                $sParams = [];
                if ($customerId > 0) {
                    $sWhere[] = "s.customer_id = ?";
                    $sParams[] = $customerId;
                } else {
                    $kw = '%' . $searchQuery . '%';
                    $sWhere[] = "(c.name LIKE ? OR COALESCE(c.phone, '') LIKE ? OR s.sale_no LIKE ?)";
                    array_push($sParams, $kw, $kw, $kw);
                }
                if ($deptFilter !== 'All Departments' && $deptFilter !== '') {
                    $sWhere[] = "b.name = ?";
                    $sParams[] = $deptFilter;
                }
                if ($invoiceStatus === 'Paid') {
                    $sWhere[] = "s.balance_amount <= 0.001";
                } elseif ($invoiceStatus === 'Partial') {
                    $sWhere[] = "s.paid_amount > 0 AND s.balance_amount > 0.001";
                } elseif ($invoiceStatus === 'Unpaid / Due') {
                    $sWhere[] = "s.balance_amount > 0.001";
                }
                if ($startDate !== '') {
                    $sWhere[] = "s.sale_date >= ?";
                    $sParams[] = $startDate;
                }
                if ($endDate !== '') {
                    $sWhere[] = "s.sale_date <= ?";
                    $sParams[] = $endDate;
                }

                if ($includeRecords) {
                    $invStmt = $pdo->prepare("
                        SELECT s.id,
                               s.sale_no AS invoice_number,
                               s.sale_date,
                               COALESCE(s.sale_datetime, CONCAT(s.sale_date, ' 00:00:00')) AS sale_datetime,
                               COALESCE(b.name, 'Boorama Branch') AS branch_name,
                               COALESCE(c.name, 'Walk-In Customer') AS customer_name,
                               COALESCE(c.phone, '') AS customer_phone,
                               COALESCE(u.full_name, u.username, 'Admin') AS seller_name,
                               s.subtotal,
                               s.discount_amount AS discount,
                               s.net_total,
                               s.paid_amount,
                               s.balance_amount,
                               s.payment_status,
                               COALESCE((
                                   SELECT GROUP_CONCAT(DISTINCT pm.name SEPARATOR ', ')
                                   FROM customer_payments cp
                                   JOIN payment_methods pm ON pm.id = cp.payment_method_id
                                   WHERE cp.sale_id = s.id AND cp.status = 'posted'
                               ), CASE WHEN s.balance_amount > 0 THEN 'Credit' ELSE 'Cash On Hand' END) AS payment_method
                        FROM sales s
                        LEFT JOIN customers c ON c.id = s.customer_id
                        LEFT JOIN branches b ON b.id = s.branch_id
                        LEFT JOIN users u ON u.id = s.created_by
                        WHERE " . implode(' AND ', $sWhere) . "
                        ORDER BY s.sale_date DESC, s.id DESC
                    ");
                    $invStmt->execute($sParams);
                    $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);

                    if (!empty($invoices)) {
                        $saleIds = array_map(static fn($r) => intval($r['id']), $invoices);
                        $placeholders = implode(',', array_fill(0, count($saleIds), '?'));
                        $itStmt = $pdo->prepare("
                            SELECT si.sale_id,
                                   COALESCE(p.name, si.description) AS product_name,
                                   COALESCE(u.code, 'Pcs') AS unit,
                                   si.qty,
                                   si.unit_price,
                                   si.line_total,
                                   si.returned_qty
                            FROM sale_items si
                            LEFT JOIN products p ON p.id = si.product_id
                            LEFT JOIN units u ON u.id = p.unit_id
                            WHERE si.sale_id IN ($placeholders)
                            ORDER BY si.id ASC
                        ");
                        $itStmt->execute($saleIds);
                        $itemsGrouped = [];
                        foreach ($itStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
                            $itemsGrouped[intval($it['sale_id'])][] = $it;
                        }
                        foreach ($invoices as &$inv) {
                            $inv['items'] = $itemsGrouped[intval($inv['id'])] ?? [];
                            foreach ($inv['items'] as $it) {
                                $totalProductsQty += floatval($it['qty']) - floatval($it['returned_qty']);
                            }
                            $totalInvoices++;
                            $totalInvoiced   += floatval($inv['net_total']);
                            $invoicePayments += floatval($inv['paid_amount']);
                            $invoiceDues     += floatval($inv['balance_amount']);
                        }
                        unset($inv);
                    }
                } else {
                    $invoiceSummaryStmt = $pdo->prepare(
                        'SELECT COUNT(*) AS total_invoices, COALESCE(SUM(s.net_total), 0) AS total_invoiced, '
                        . 'COALESCE(SUM(s.paid_amount), 0) AS invoice_payments, '
                        . 'COALESCE(SUM(s.balance_amount), 0) AS invoice_dues '
                        . 'FROM sales s LEFT JOIN customers c ON c.id = s.customer_id '
                        . 'LEFT JOIN branches b ON b.id = s.branch_id '
                        . 'WHERE ' . implode(' AND ', $sWhere)
                    );
                    $invoiceSummaryStmt->execute($sParams);
                    $invoiceSummary = $invoiceSummaryStmt->fetch(PDO::FETCH_ASSOC);
                    $totalInvoices = (int) $invoiceSummary['total_invoices'];
                    $totalInvoiced = (float) $invoiceSummary['total_invoiced'];
                    $invoicePayments = (float) $invoiceSummary['invoice_payments'];
                    $invoiceDues = (float) $invoiceSummary['invoice_dues'];

                    $quantityStmt = $pdo->prepare(
                        'SELECT COALESCE(SUM(si.qty - COALESCE(si.returned_qty, 0)), 0) '
                        . 'FROM sale_items si JOIN sales s ON s.id = si.sale_id '
                        . 'LEFT JOIN customers c ON c.id = s.customer_id '
                        . 'LEFT JOIN branches b ON b.id = s.branch_id '
                        . 'WHERE ' . implode(' AND ', $sWhere)
                    );
                    $quantityStmt->execute($sParams);
                    $totalProductsQty = (float) $quantityStmt->fetchColumn();
                }

                if (!empty($matchedCustomerIds)) {
                    $cPh = implode(',', array_fill(0, count($matchedCustomerIds), '?'));
                    $pWhere = [
                        "cp.customer_id IN ($cPh)",
                        "cp.status = 'posted'",
                        "cp.direction = 'in'",
                        "cp.purpose IN ('debt_collection', 'repair_deposit')",
                    ];
                    $pParams = $matchedCustomerIds;
                    if ($deptFilter !== 'All Departments' && $deptFilter !== '') {
                        $pWhere[] = "b.name = ?";
                        $pParams[] = $deptFilter;
                    }
                    if ($startDate !== '') {
                        $pWhere[] = "cp.payment_date >= ?";
                        $pParams[] = $startDate;
                    }
                    if ($endDate !== '') {
                        $pWhere[] = "cp.payment_date <= ?";
                        $pParams[] = $endDate;
                    }
                    if ($includeRecords) {
                        $payStmt = $pdo->prepare("
                            SELECT cp.payment_no,
                                   cp.payment_date,
                                   cp.purpose,
                                   cp.amount,
                                   cp.discount_amount,
                                   cp.previous_balance,
                                   cp.balance_after,
                                   cp.reference_no,
                                   cp.notes,
                                   c.name AS customer_name,
                                   COALESCE(pm.name, 'Cash On Hand') AS payment_method,
                                   COALESCE(fa.name, '') AS account_name,
                                   COALESCE(uc.full_name, uc.username, 'Admin') AS received_by
                            FROM customer_payments cp
                            LEFT JOIN customers c ON c.id = cp.customer_id
                            LEFT JOIN branches b ON b.id = cp.branch_id
                            LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id
                            LEFT JOIN financial_accounts fa ON fa.id = cp.financial_account_id
                            LEFT JOIN users uc ON uc.id = cp.created_by
                            WHERE " . implode(' AND ', $pWhere) . "
                            ORDER BY cp.payment_date DESC, cp.id DESC
                        ");
                        $payStmt->execute($pParams);
                        $settlements = $payStmt->fetchAll(PDO::FETCH_ASSOC);
                        $totalSettlements = count($settlements);
                        foreach ($settlements as $st) {
                            $debtSettlements += floatval($st['amount']);
                        }
                    } else {
                        $settlementSummaryStmt = $pdo->prepare(
                            'SELECT COUNT(*) AS total_settlements, COALESCE(SUM(cp.amount), 0) AS settlement_total '
                            . 'FROM customer_payments cp LEFT JOIN branches b ON b.id = cp.branch_id '
                            . 'WHERE ' . implode(' AND ', $pWhere)
                        );
                        $settlementSummaryStmt->execute($pParams);
                        $settlementSummary = $settlementSummaryStmt->fetch(PDO::FETCH_ASSOC);
                        $totalSettlements = (int) $settlementSummary['total_settlements'];
                        $debtSettlements = (float) $settlementSummary['settlement_total'];
                    }
                }
            } else {
                $kw = '%' . $searchQuery . '%';
                $cTargetName = '';
                if ($customerId > 0) {
                    $cRow = $pdo->prepare("
                        SELECT name, COALESCE(NULLIF(phone,''),'0') AS phone,
                               COALESCE(NULLIF(address,''),'Boorama') AS address, balance
                        FROM customers WHERE id = ?
                    ");
                    $cRow->execute([$customerId]);
                    $cr = $cRow->fetch(PDO::FETCH_ASSOC);
                    if ($cr) {
                        $cTargetName = $cr['name'];
                        $netBalanceDue = floatval($cr['balance']);
                        $selectedCustomerInfo = [
                            'name'    => $cr['name'],
                            'phone'   => $cr['phone'],
                            'address' => $cr['address'],
                        ];
                    }
                }
                $sWhere  = ["1=1"];
                $sParams = [];
                if ($cTargetName !== '') {
                    $sWhere[] = "s.customer_name = ?";
                    $sParams[] = $cTargetName;
                } else {
                    $sWhere[] = "(s.customer_name LIKE ? OR s.phone LIKE ? OR s.invoice_number LIKE ?)";
                    array_push($sParams, $kw, $kw, $kw);
                }
                if ($startDate !== '') {
                    $sWhere[] = "s.sale_date >= ?";
                    $sParams[] = $startDate;
                }
                if ($endDate !== '') {
                    $sWhere[] = "s.sale_date <= ?";
                    $sParams[] = $endDate;
                }
                if ($includeRecords) {
                    $invStmt = $pdo->prepare("
                        SELECT id, invoice_number, sale_date,
                               COALESCE(created_at, CONCAT(sale_date, ' 00:00:00')) AS sale_datetime,
                               branch AS branch_name, customer_name, phone AS customer_phone,
                               'Admin' AS seller_name, subtotal, discount, total_sale AS net_total,
                               paid_amount, GREATEST(0, total_sale - paid_amount) AS balance_amount,
                               status AS payment_status, payment_method
                        FROM sales s
                        WHERE " . implode(' AND ', $sWhere) . "
                        ORDER BY s.sale_date DESC, s.id DESC
                    ");
                    $invStmt->execute($sParams);
                    $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($invoices as &$inv) {
                        $it = $pdo->prepare("SELECT product_name, unit, qty, unit_price, total_price AS line_total, 0 AS returned_qty FROM sale_items WHERE sale_id = ?");
                        $it->execute([intval($inv['id'])]);
                        $inv['items'] = $it->fetchAll(PDO::FETCH_ASSOC);
                        $totalInvoices++;
                        $totalInvoiced   += floatval($inv['net_total']);
                        $invoicePayments += floatval($inv['paid_amount']);
                        $invoiceDues     += floatval($inv['balance_amount']);
                        foreach ($inv['items'] as $ii) {
                            $totalProductsQty += floatval($ii['qty']);
                        }
                    }
                    unset($inv);
                } else {
                    $invoiceSummaryStmt = $pdo->prepare(
                        'SELECT COUNT(*) AS total_invoices, COALESCE(SUM(s.total_sale), 0) AS total_invoiced, '
                        . 'COALESCE(SUM(s.paid_amount), 0) AS invoice_payments, '
                        . 'COALESCE(SUM(GREATEST(0, s.total_sale - s.paid_amount)), 0) AS invoice_dues '
                        . 'FROM sales s WHERE ' . implode(' AND ', $sWhere)
                    );
                    $invoiceSummaryStmt->execute($sParams);
                    $invoiceSummary = $invoiceSummaryStmt->fetch(PDO::FETCH_ASSOC);
                    $totalInvoices = (int) $invoiceSummary['total_invoices'];
                    $totalInvoiced = (float) $invoiceSummary['total_invoiced'];
                    $invoicePayments = (float) $invoiceSummary['invoice_payments'];
                    $invoiceDues = (float) $invoiceSummary['invoice_dues'];

                    $quantityStmt = $pdo->prepare(
                        'SELECT COALESCE(SUM(si.qty), 0) FROM sale_items si '
                        . 'JOIN sales s ON s.id = si.sale_id WHERE ' . implode(' AND ', $sWhere)
                    );
                    $quantityStmt->execute($sParams);
                    $totalProductsQty = (float) $quantityStmt->fetchColumn();
                }
            }
        }

        return [
            'isErp'                => $isErp,
            'customerId'           => $customerId,
            'searchQuery'          => $searchQuery,
            'deptFilter'           => $deptFilter,
            'invoiceStatus'        => $invoiceStatus,
            'startDate'            => $startDate,
            'endDate'              => $endDate,
            'customerOptions'      => $customerOptions,
            'branchesList'         => $branchesList,
            'hasSelection'         => $hasSelection,
            'invoices'             => $invoices,
            'settlements'          => $settlements,
            'matchedCustomerIds'   => $matchedCustomerIds,
            'totalInvoices'        => $totalInvoices,
            'totalSettlements'     => $totalSettlements,
            'totalProductsQty'     => $totalProductsQty,
            'totalInvoiced'        => $totalInvoiced,
            'invoicePayments'      => $invoicePayments,
            'invoiceDues'          => $invoiceDues,
            'debtSettlements'      => $debtSettlements,
            'netBalanceDue'        => $netBalanceDue,
            'selectedCustomerInfo' => $selectedCustomerInfo,
        ];
    }
}
