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

function paymentAmountCents($value, $fieldLabel) {
    $value = trim((string) $value);
    if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException($fieldLabel . ' must be a non-negative amount with up to two decimals.');
    }

    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
    return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
}

function paymentDecimal(int $cents): string {
    return number_format($cents / 100, 2, '.', '');
}

function nextDocumentNumber(
    PDO $pdo,
    int $branchId,
    string $documentType,
    string $prefix,
    string $branchCode,
    string $period
): string {
    $insert = $pdo->prepare(
        'INSERT INTO document_sequences (branch_id, doc_type, period_key, last_number) '
        . 'VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
    );
    $insert->execute([$branchId, $documentType, $period]);

    $select = $pdo->prepare(
        "SELECT id, last_number FROM document_sequences "
        . "WHERE branch_id = ? AND doc_type = ? AND period_key = ? FOR UPDATE"
    );
    $select->execute([$branchId, $documentType, $period]);
    $sequence = $select->fetch(PDO::FETCH_ASSOC);
    if (!$sequence) {
        throw new RuntimeException('Unable to allocate a customer payment number.');
    }

    $next = (int) $sequence['last_number'] + 1;
    $update = $pdo->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
    $update->execute([$next, (int) $sequence['id']]);

    return $prefix . '-' . strtoupper($branchCode) . '-' . $period . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
}

function customerPaymentUuid(): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

$errorMsg = '';
$allCustomers = $pdo->query(
    "SELECT id, name, phone, current_balance AS balance, address "
    . "FROM customers WHERE deleted_at IS NULL ORDER BY name ASC"
)->fetchAll(PDO::FETCH_ASSOC);
$paymentBranchId = (int) ($_SESSION['user']['branch_id'] ?? 0);
$paymentMethods = [];
if ($paymentBranchId > 0) {
    $paymentMethodsStatement = $pdo->prepare(
        "SELECT pm.code, pm.name, pm.requires_reference "
        . "FROM payment_methods pm "
        . "WHERE pm.status = 'active' AND EXISTS ("
        . "SELECT 1 FROM financial_accounts fa "
        . "WHERE fa.payment_method_id = pm.id AND fa.status = 'active' "
        . "AND (fa.branch_id = ? OR fa.branch_id IS NULL)"
        . ") ORDER BY pm.name"
    );
    $paymentMethodsStatement->execute([$paymentBranchId]);
    $paymentMethods = $paymentMethodsStatement->fetchAll(PDO::FETCH_ASSOC);
}
$paymentMethodsByCode = [];
foreach ($paymentMethods as $paymentMethod) {
    $paymentMethodsByCode[(string) $paymentMethod['code']] = $paymentMethod;
}

$prefillCustId = intval($_GET['customer_id'] ?? $_POST['customer_id'] ?? 0);
$prefillRepairJobId = intval($_GET['repair_job_id'] ?? $_POST['repair_job_id'] ?? 0);
$prefillCust = null;
if ($prefillCustId > 0) {
    foreach ($allCustomers as $c) {
        if (intval($c['id']) === $prefillCustId) {
            $prefillCust = $c;
            break;
        }
    }
}
$unpaidRepairJobs = $pdo->query(
    "SELECT id, customer_id, job_no, device_name, due_amount FROM ("
    . "SELECT j.id, j.customer_id, j.job_no, j.device_name, "
    . "GREATEST(0, GREATEST(0, j.service_price - j.discount_amount + COALESCE(parts.parts_amount, 0)) "
    . "- COALESCE(payments.paid_amount, 0)) AS due_amount "
    . "FROM repair_jobs j "
    . "LEFT JOIN ("
    . "SELECT repair_job_id, SUM(line_total) AS parts_amount FROM repair_job_parts "
    . "WHERE status = 'attached' AND charge_mode = 'billed' GROUP BY repair_job_id"
    . ") parts ON parts.repair_job_id = j.id "
    . "LEFT JOIN ("
    . "SELECT repair_job_id, SUM(CASE WHEN direction = 'in' THEN amount + discount_amount "
    . "WHEN direction = 'out' THEN -amount ELSE 0 END) AS paid_amount "
    . "FROM customer_payments WHERE repair_job_id IS NOT NULL AND status = 'posted' GROUP BY repair_job_id"
    . ") payments ON payments.repair_job_id = j.id "
    . "WHERE j.status <> 'cancelled'"
    . ") unpaid_repairs "
    . "WHERE due_amount > 0.001 "
    . "ORDER BY id DESC"
)->fetchAll(PDO::FETCH_ASSOC);
if ($prefillCustId <= 0 && $prefillRepairJobId > 0) {
    foreach ($unpaidRepairJobs as $rj) {
        if ((int) $rj['id'] === $prefillRepairJobId) {
            $prefillCustId = (int) $rj['customer_id'];
            foreach ($allCustomers as $c) {
                if ((int) $c['id'] === $prefillCustId) {
                    $prefillCust = $c;
                    break;
                }
            }
            break;
        }
    }
}
$formCustomerPhone = trim($_POST['customer_phone'] ?? ($prefillCust['phone'] ?? ''));
$formDiscount = $_POST['discount'] ?? '0';
$formPaidAmount = $_POST['paid_amount'] ?? '0.00';
$formPaymentDate = $_POST['payment_date'] ?? date('Y-m-d');
$postedPaymentMethod = $_POST['payment_method'] ?? null;
$formPaymentMethod = is_string($postedPaymentMethod)
    ? $postedPaymentMethod
    : (string) ($paymentMethodsByCode['zaad']['code'] ?? $paymentMethodsByCode['cash']['code'] ?? ($paymentMethods[0]['code'] ?? ''));
$postedReferenceNo = $_POST['reference_no'] ?? '';
$formReferenceNo = is_string($postedReferenceNo) ? $postedReferenceNo : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_payment'])) {
    $customerId = intval($_POST['customer_id'] ?? 0);
    $customerName = trim($_POST['customer_name'] ?? '');
    $discountInput = $_POST['discount'] ?? '0';
    $paidInput = $_POST['paid_amount'] ?? '0';
    $payDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $rawPayMethod = $_POST['payment_method'] ?? null;
    $payMethod = is_string($rawPayMethod) ? trim($rawPayMethod) : '';
    $rawReferenceNo = $_POST['reference_no'] ?? '';
    $referenceNo = is_string($rawReferenceNo) ? trim($rawReferenceNo) : '';
    $branchId = (int) ($_SESSION['user']['branch_id'] ?? 0);
    $userId = (int) ($_SESSION['user']['id'] ?? 0);

    if ($customerId <= 0 && $customerName !== '') {
        $customerMatch = $pdo->prepare(
            "SELECT id FROM customers WHERE name = ? AND deleted_at IS NULL ORDER BY id LIMIT 2"
        );
        $customerMatch->execute([$customerName]);
        $matchingCustomers = $customerMatch->fetchAll(PDO::FETCH_COLUMN);
        if (count($matchingCustomers) === 1) {
            $customerId = (int) $matchingCustomers[0];
            foreach ($allCustomers as $matchedCustomer) {
                if ((int) $matchedCustomer['id'] === $customerId) {
                    $prefillCust = $matchedCustomer;
                    $formCustomerPhone = (string) ($matchedCustomer['phone'] ?? '');
                    break;
                }
            }
        }
    }

    if ($customerId <= 0 || $customerName === '') {
        $errorMsg = 'Fadlan dooro ama qor macmiilka (Customer Name is required).';
    } elseif ($branchId <= 0 || $userId <= 0) {
        $errorMsg = 'Xogta laanta ama isticmaalaha ayaa maqan (Missing branch or user session).';
    } elseif (!isset($paymentMethodsByCode[$payMethod])) {
        $errorMsg = 'Habka lacag-bixinta lama aqoonsan (Select a valid payment method).';
    } elseif ($payDate === '') {
        $errorMsg = 'Fadlan dooro taariikh sax ah (Payment date is required).';
    } else {
        $paymentDate = DateTimeImmutable::createFromFormat('!Y-m-d', $payDate);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (
            !$paymentDate
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $paymentDate->format('Y-m-d') !== $payDate
        ) {
            $errorMsg = 'Fadlan dooro taariikh sax ah (Invalid payment date).';
        }
    }

    if ($errorMsg === '') {
        try {
            $paidCents = paymentAmountCents($paidInput, 'Paid amount');
            $discountCents = paymentAmountCents($discountInput, 'Discount');
        } catch (InvalidArgumentException $exception) {
            $errorMsg = $exception->getMessage();
        }
    }

    if ($errorMsg === '' && $paidCents <= 0) {
        $errorMsg = 'Fadlan geli lacagta la bixiyay (Paid Amount must be greater than 0).';
    }

    if ($errorMsg === '') {
        try {
            $selectedRepairJobId = intval($_POST['repair_job_id'] ?? 0);
            $pdo->beginTransaction();

            if ($selectedRepairJobId > 0) {
                $repairCustQuery = $pdo->prepare(
                    "SELECT customer_id FROM repair_jobs WHERE id = ? AND status <> 'cancelled' LIMIT 1"
                );
                $repairCustQuery->execute([$selectedRepairJobId]);
                $repairCustomerId = (int) $repairCustQuery->fetchColumn();
                if ($repairCustomerId <= 0) {
                    throw new InvalidArgumentException('The selected repair job was not found or is cancelled.');
                }
                if ($repairCustomerId !== $customerId) {
                    throw new InvalidArgumentException('The selected repair job does not belong to this customer.');
                }

                RepairPaymentService::postDuePayment(
                    $pdo,
                    $selectedRepairJobId,
                    $branchId,
                    $userId,
                    $paymentDate->format('Y-m-d'),
                    $payMethod,
                    $referenceNo,
                    $paidCents,
                    $discountCents
                );
                $pdo->commit();
                safeRedirect("payments.php?success=1");
            }

            $customerStmt = $pdo->prepare(
                "SELECT name, current_balance FROM customers WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
            );
            $customerStmt->execute([$customerId]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
            if (!$customer) {
                throw new InvalidArgumentException('The selected customer was not found.');
            }

            $previousBalanceCents = (int) round((float) $customer['current_balance'] * 100);
            $appliedCents = $paidCents + $discountCents;
            if ($appliedCents > $previousBalanceCents) {
                throw new InvalidArgumentException('Payment and discount cannot exceed the current customer balance.');
            }
            $remainingCents = $previousBalanceCents - $appliedCents;

            $branchStmt = $pdo->prepare("SELECT code FROM branches WHERE id = ? AND status = 'active'");
            $branchStmt->execute([$branchId]);
            $branchCode = $branchStmt->fetchColumn();
            if (!$branchCode) {
                throw new InvalidArgumentException('The current branch is not active.');
            }

            $accountStmt = $pdo->prepare(
                "SELECT fa.id, fa.gl_account_id, pm.id AS payment_method_id, pm.requires_reference "
                . "FROM financial_accounts fa "
                . "JOIN payment_methods pm ON pm.id = fa.payment_method_id "
                . "WHERE pm.code = ? AND pm.status = 'active' AND fa.status = 'active' "
                . "AND (fa.branch_id = ? OR fa.branch_id IS NULL) "
                . "ORDER BY (fa.branch_id = ?) DESC, fa.is_main DESC, fa.id LIMIT 1 FOR UPDATE"
            );
            $accountStmt->execute([$payMethod, $branchId, $branchId]);
            $account = $accountStmt->fetch(PDO::FETCH_ASSOC);
            if (!$account) {
                throw new InvalidArgumentException('No active financial account is configured for this payment method and branch.');
            }

            if ((bool) $account['requires_reference'] && $referenceNo === '') {
                throw new InvalidArgumentException(
                    'Enter the transaction reference required by this payment method.'
                );
            }
            if (strlen($referenceNo) > 60) {
                throw new InvalidArgumentException('Transaction reference must be no more than 60 characters.');
            }

            $glStmt = $pdo->prepare(
                "SELECT code, id FROM gl_accounts WHERE code IN ('1100', '6080') "
                . "AND status = 'active' AND is_postable = 1"
            );
            $glStmt->execute();
            $glAccounts = [];
            foreach ($glStmt->fetchAll(PDO::FETCH_ASSOC) as $glAccount) {
                $glAccounts[$glAccount['code']] = (int) $glAccount['id'];
            }
            if (!isset($glAccounts['1100']) || ($discountCents > 0 && !isset($glAccounts['6080']))) {
                throw new RuntimeException('A required active general-ledger account is missing.');
            }

            $paymentPeriod = $paymentDate->format('Ym');
            $paymentNo = nextDocumentNumber(
                $pdo,
                $branchId,
                'customer_payment',
                'PAY',
                (string) $branchCode,
                $paymentPeriod
            );
            $remainingBalance = paymentDecimal($remainingCents);
            $previousBalance = paymentDecimal($previousBalanceCents);
            $paidAmount = paymentDecimal($paidCents);
            $discount = paymentDecimal($discountCents);
            $referenceNo = $referenceNo !== '' ? $referenceNo : null;

            $insertPayment = $pdo->prepare(
                "INSERT INTO customer_payments "
                . "(payment_no, branch_id, customer_id, payment_date, direction, purpose, payment_method_id, "
                . "financial_account_id, amount, discount_amount, previous_balance, balance_after, reference_no, "
                . "notes, created_by, request_uuid) "
                . "VALUES (?, ?, ?, ?, 'in', 'debt_collection', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $insertPayment->execute([
                $paymentNo,
                $branchId,
                $customerId,
                $paymentDate->format('Y-m-d'),
                (int) $account['payment_method_id'],
                (int) $account['id'],
                $paidAmount,
                $discount,
                $previousBalance,
                $remainingBalance,
                $referenceNo,
                'Customer debt collection',
                $userId,
                customerPaymentUuid(),
            ]);
            $paymentId = (int) $pdo->lastInsertId();

            $journalPeriod = $paymentDate->format('Ymd');
            $journalNo = nextDocumentNumber(
                $pdo,
                $branchId,
                'journal',
                'JE',
                (string) $branchCode,
                $journalPeriod
            );
            $journalTotal = paymentDecimal($appliedCents);
            $journalStmt = $pdo->prepare(
                "INSERT INTO journal_entries "
                . "(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) "
                . "VALUES (?, ?, ?, 'customer_payment', ?, ?, ?, ?)"
            );
            $journalStmt->execute([
                $journalNo,
                $branchId,
                $paymentDate->format('Y-m-d'),
                $paymentId,
                'Customer debt payment ' . $paymentNo,
                $journalTotal,
                $userId,
            ]);
            $journalId = (int) $pdo->lastInsertId();

            $journalLine = $pdo->prepare(
                "INSERT INTO journal_lines "
                . "(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, debit, credit, memo) "
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $lineNumber = 1;
            $journalLine->execute([
                $journalId,
                $lineNumber++,
                (int) $account['gl_account_id'],
                $branchId,
                (int) $account['id'],
                $customerId,
                $paidAmount,
                '0.00',
                'Customer debt payment',
            ]);
            if ($discountCents > 0) {
                $journalLine->execute([
                    $journalId,
                    $lineNumber++,
                    $glAccounts['6080'],
                    $branchId,
                    null,
                    $customerId,
                    $discount,
                    '0.00',
                    'Customer settlement discount',
                ]);
            }
            $journalLine->execute([
                $journalId,
                $lineNumber,
                $glAccounts['1100'],
                $branchId,
                null,
                $customerId,
                '0.00',
                paymentDecimal($appliedCents),
                'Accounts receivable settled',
            ]);

            $updateCustomer = $pdo->prepare(
                "UPDATE customers SET current_balance = ?, updated_by = ? WHERE id = ?"
            );
            $updateCustomer->execute([$remainingBalance, $userId, $customerId]);
            $updateAccount = $pdo->prepare(
                "UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?"
            );
            $updateAccount->execute([$paidAmount, $userId, (int) $account['id']]);
            $updatePayment = $pdo->prepare(
                "UPDATE customer_payments SET journal_entry_id = ?, updated_by = ? WHERE id = ?"
            );
            $updatePayment->execute([$journalId, $userId, $paymentId]);

            $audit = $pdo->prepare(
                "INSERT INTO audit_logs "
                . "(user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) "
                . "VALUES (?, ?, 'create', 'customer_payment', ?, ?, ?, ?, ?)"
            );
            $audit->execute([
                $userId,
                $branchId,
                $paymentId,
                json_encode(['customer_balance' => $previousBalance]),
                json_encode([
                    'payment_no' => $paymentNo,
                    'customer_id' => $customerId,
                    'amount' => $paidAmount,
                    'discount_amount' => $discount,
                    'balance_after' => $remainingBalance,
                ]),
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);

            $pdo->commit();
            safeRedirect("payments.php?success=1");
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = $exception->getMessage();
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Customer payment rejected: ' . $exception->getMessage());
            $errorMsg = 'Payment could not be posted because required ERP configuration is missing.';
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Customer payment failed: ' . $exception->getMessage());
            $errorMsg = 'Payment could not be posted. No balances were changed.';
        }
    }
}
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Header matching Image 2 -->
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-xl font-black text-red-600 tracking-tight">Add Credit Payment</h1>
            <p class="text-xs text-slate-400 font-medium mt-0.5">Record customer debt settlement</p>
        </div>
        <a href="payments.php" class="px-4 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs transition-colors flex items-center gap-1.5">
            <i data-lucide="arrow-left" class="w-3.5 h-3.5 text-slate-500"></i>
            <span>Back to List</span>
        </a>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold flex items-center gap-2">
            <i data-lucide="alert-circle" class="w-4 h-4 shrink-0 text-red-500"></i>
            <span><?= htmlspecialchars($errorMsg) ?></span>
        </div>
    <?php endif; ?>

    <!-- Form Container matching Image 2 -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs p-6">
        <form method="POST" id="paymentForm" class="space-y-5">
            <input type="hidden" name="save_payment" value="1">
            <input type="hidden" name="customer_id" id="selected_customer_id" value="<?= $prefillCust ? $prefillCust['id'] : '' ?>">
            <input type="hidden" name="customer_phone" id="selected_customer_phone" value="<?= htmlspecialchars($formCustomerPhone) ?>">

            <!-- Row 1: Customer Name & Transaction Type -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Customer Name <span class="text-red-500">*</span></label>
                    <select id="customer_name_input" name="customer_name" required
                            onchange="onCustomerChange(this)"
                            class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs text-slate-900 focus:border-red-600 outline-none transition-all">
                        <option value="" <?= $prefillCust ? '' : 'selected' ?>>Search customer by name or phone...</option>
                        <?php foreach ($allCustomers as $c): ?>
                            <option value="<?= htmlspecialchars($c['name']) ?>"
                                    data-id="<?= (int) $c['id'] ?>"
                                    data-balance="<?= htmlspecialchars((string) $c['balance']) ?>"
                                    data-phone="<?= htmlspecialchars($c['phone'] ?? '') ?>"
                                    <?= $prefillCustId === (int) $c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['name']) ?><?= !empty($c['phone']) ? ' - ' . htmlspecialchars($c['phone']) : '' ?>
                                (Balance: $<?= number_format((float) $c['balance'], 2) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Transaction Type</label>
                    <input type="text" name="transaction_type" value="Return Credits" readonly
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50/70 text-xs text-slate-800 font-medium outline-none">
                </div>
            </div>

            <!-- Optional Repair Job Link -->
            <div id="repair-job-field" class="hidden">
                <label for="repair_job_id" class="block text-xs font-bold text-slate-700 mb-1.5">
                    Apply to Repair Job <span class="text-slate-400 font-normal">(Optional)</span>
                </label>
                <select name="repair_job_id" id="repair_job_id" onchange="onRepairJobChange(this)"
                        class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs text-slate-900 focus:border-red-600 outline-none transition-all cursor-pointer">
                    <option value="">General Customer Balance (No specific repair)</option>
                </select>
                <p class="mt-1 text-[11px] text-slate-500">Select a repair job to mark that repair's due balance as paid across repair reports.</p>
            </div>

            <!-- Row 2: Previous Balance & Discount -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Previous Balance</label>
                    <input type="number" step="0.01" name="previous_balance" id="previous_balance" value="<?= $prefillCust ? number_format((float) $prefillCust['balance'], 2, '.', '') : '0.00' ?>" readonly
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50/70 text-xs font-bold text-slate-800 outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Discount</label>
                    <input type="number" step="0.01" name="discount" id="discount" value="<?= htmlspecialchars((string) $formDiscount) ?>" oninput="calculateBalance()"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs text-slate-900 placeholder:text-slate-400 focus:border-red-600 outline-none transition-all">
                </div>
            </div>

            <!-- Row 3: Paid Amount & Remaining Balance -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Paid Amount <span class="text-red-500">*</span></label>
                    <input type="number" step="0.01" name="paid_amount" id="paid_amount" value="<?= htmlspecialchars((string) $formPaidAmount) ?>" required oninput="calculateBalance()"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs font-bold text-red-600 focus:border-red-600 outline-none transition-all">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Remaining Balance</label>
                    <input type="number" step="0.01" name="remaining_balance" id="remaining_balance" value="0.00" readonly
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50/70 text-xs font-bold text-slate-800 outline-none">
                </div>
            </div>

            <!-- Row 4: Date & Payment Method -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Date</label>
                    <input type="date" name="payment_date" value="<?= htmlspecialchars((string) $formPaymentDate) ?>"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs text-slate-900 focus:border-red-600 outline-none transition-all">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Payment Method</label>
                    <select name="payment_method" id="payment_method" required class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs text-slate-900 focus:border-red-600 outline-none transition-all cursor-pointer">
                        <option value="">Select Payment Method</option>
                        <?php foreach ($paymentMethods as $paymentMethod): ?>
                        <option
                            value="<?= htmlspecialchars((string) $paymentMethod['code'], ENT_QUOTES, 'UTF-8') ?>"
                            data-requires-reference="<?= (int) $paymentMethod['requires_reference'] ?>"
                            <?= $formPaymentMethod === $paymentMethod['code'] ? 'selected' : '' ?>
                        ><?= htmlspecialchars((string) $paymentMethod['name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!$paymentMethods): ?>
                    <p class="mt-1 text-[11px] font-semibold text-red-600">No active payment methods have a financial account configured for this branch.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div id="payment-reference-field" class="hidden">
                <label for="reference_no" class="block text-xs font-bold text-slate-700 mb-1.5">
                    Transaction Reference <span class="text-red-500">*</span>
                </label>
                <input
                    type="text"
                    name="reference_no"
                    id="reference_no"
                    maxlength="60"
                    value="<?= htmlspecialchars($formReferenceNo, ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="off"
                    class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-xs text-slate-900 focus:border-red-600 outline-none transition-all"
                >
                <p class="mt-1 text-[11px] text-slate-500">Enter the transaction ID for the selected mobile money or bank payment.</p>
            </div>

            <!-- Buttons matching Image 2 -->
            <div class="flex items-center gap-2.5 pt-2">
                <button type="submit" <?= !$paymentMethods ? 'disabled' : '' ?> class="px-5 py-2.5 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-black text-xs shadow-md transition-colors cursor-pointer disabled:cursor-not-allowed disabled:opacity-50">
                    Save Payment
                </button>
                <a href="payments.php" class="px-5 py-2.5 rounded-xl border border-slate-200 hover:bg-slate-100 text-slate-700 font-bold text-xs transition-colors">
                    Cancel
                </a>
            </div>
        </form>
    </div>
</main>

<style>
#customer_name_input + .select2-container {
    width: 100% !important;
    font-size: 0.75rem;
}
#customer_name_input + .select2-container .select2-selection--single {
    height: 42px;
    border: 1px solid #e2e8f0;
    border-radius: 0.75rem;
    background: #fff;
}
#customer_name_input + .select2-container .select2-selection__rendered {
    color: #0f172a;
    font-size: 0.75rem;
    line-height: 40px;
    padding-left: 14px;
    padding-right: 30px;
}
#customer_name_input + .select2-container .select2-selection__arrow {
    height: 40px;
    right: 7px;
}
.select2-dropdown {
    border-color: #e2e8f0;
    border-radius: 0.75rem;
    overflow: hidden;
}
.select2-results__option {
    font-size: 0.75rem;
    padding: 8px 12px;
}
.select2-container--default .select2-results__option--highlighted[aria-selected] {
    background: #c00000;
}
</style>

<script src="includes/lazy_list.js?v=2"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
<script>
document.getElementById('paymentForm')?.addEventListener('submit', () => {
    window.clearLazyListCache('customers');
    window.clearLazyListCache('payments');
    window.clearLazyListCache('repairs');
    window.clearLazyListCache('customer_balance_report');
    window.clearLazyListCache('customer_history_settlements');
    window.clearLazyListCache('financial_accounts');
    window.clearLazyListCache('bank_statements');
});
const customerData = <?= json_encode($allCustomers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const unpaidRepairJobs = <?= json_encode($unpaidRepairJobs, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const prefillRepairJobId = <?= (int) $prefillRepairJobId ?>;

function populateRepairJobOptions(customerId) {
    const wrap = document.getElementById('repair-job-field');
    const select = document.getElementById('repair_job_id');
    const matching = unpaidRepairJobs.filter(r => String(r.customer_id) === String(customerId));
    select.innerHTML = '<option value="">General Customer Balance (No specific repair)</option>';
    if (!customerId || matching.length === 0) {
        wrap.classList.add('hidden');
        return;
    }
    matching.forEach(r => {
        const opt = document.createElement('option');
        opt.value = String(r.id);
        opt.dataset.due = Number(r.due_amount || 0).toFixed(2);
        opt.textContent = `${r.job_no} — ${r.device_name || 'Device'} (Due: $${Number(r.due_amount || 0).toFixed(2)})`;
        if (prefillRepairJobId && Number(r.id) === prefillRepairJobId) {
            opt.selected = true;
        }
        select.appendChild(opt);
    });
    wrap.classList.remove('hidden');
}

function onRepairJobChange(select) {
    const opt = select.options[select.selectedIndex];
    if (opt && opt.dataset.due) {
        const due = parseFloat(opt.dataset.due) || 0;
        const prev = parseFloat(document.getElementById('previous_balance').value) || 0;
        document.getElementById('paid_amount').value = Math.min(due, prev).toFixed(2);
        calculateBalance();
    }
}

function onCustomerChange(select) {
    const option = select.options[select.selectedIndex];
    const customerId = option ? (option.dataset.id || '') : '';
    const cust = customerData.find(c => String(c.id) === String(customerId));
    if (cust) {
        document.getElementById('selected_customer_id').value = cust.id;
        document.getElementById('selected_customer_phone').value = cust.phone || '';
        document.getElementById('previous_balance').value = parseFloat(cust.balance || 0).toFixed(2);
    } else {
        document.getElementById('selected_customer_id').value = '';
        document.getElementById('selected_customer_phone').value = '';
        document.getElementById('previous_balance').value = '0.00';
    }
    populateRepairJobOptions(customerId);
    calculateBalance();
}

function calculateBalance() {
    const prev = parseFloat(document.getElementById('previous_balance').value) || 0;
    const disc = parseFloat(document.getElementById('discount').value) || 0;
    const paid = parseFloat(document.getElementById('paid_amount').value) || 0;
    
    const rem = Math.max(0, prev - (paid + disc));
    document.getElementById('remaining_balance').value = rem.toFixed(2);
}

document.addEventListener('DOMContentLoaded', function() {
    const customerSelect = document.getElementById('customer_name_input');
    if (window.jQuery && jQuery.fn.select2) {
        jQuery(customerSelect).select2({
            width: '100%',
            minimumResultsForSearch: 0,
            placeholder: 'Search customer by name or phone'
        });
    }
    onCustomerChange(customerSelect);

    const paymentMethodSelect = document.getElementById('payment_method');
    const referenceField = document.getElementById('payment-reference-field');
    const referenceInput = document.getElementById('reference_no');
    function updatePaymentReferenceField() {
        const selectedOption = paymentMethodSelect.options[paymentMethodSelect.selectedIndex];
        const requiresReference = selectedOption && selectedOption.dataset.requiresReference === '1';
        referenceField.classList.toggle('hidden', !requiresReference);
        referenceInput.required = Boolean(requiresReference);
    }
    paymentMethodSelect.addEventListener('change', updatePaymentReferenceField);
    updatePaymentReferenceField();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
