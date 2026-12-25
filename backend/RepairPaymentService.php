<?php
declare(strict_types=1);

final class RepairPaymentService
{
    public static function postInitialPayment(
        PDO $db,
        int $repairJobId,
        int $branchId,
        int $customerId,
        int $userId,
        string $jobNumber,
        string $paymentDate,
        string $paymentMethod,
        string $referenceNo,
        int $totalCents,
        int $paidCents,
        int $partsCostCents
    ): void {
        if (!$db->inTransaction()) {
            throw new LogicException('Repair payment posting requires an active transaction.');
        }
        if (
            $repairJobId <= 0 || $branchId <= 0 || $customerId <= 0 || $userId <= 0
            || $totalCents < 0 || $paidCents < 0 || $paidCents > $totalCents || $partsCostCents < 0
            || $totalCents > 99999999999999
            || $partsCostCents > 99999999999999 - $totalCents
            || strlen($referenceNo) > 60
        ) {
            throw new InvalidArgumentException('Repair payment details are invalid.');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
        if ($date === false || $date->format('Y-m-d') !== $paymentDate) {
            throw new InvalidArgumentException('Choose a valid repair payment date.');
        }

        $branchQuery = $db->prepare("SELECT code FROM branches WHERE id = ? AND status = 'active'");
        $branchQuery->execute([$branchId]);
        $branchCode = $branchQuery->fetchColumn();
        if (!$branchCode) {
            throw new InvalidArgumentException('The repair branch is not active.');
        }

        $account = null;
        if ($paidCents > 0) {
            $methodCodes = [
                'Cash' => 'cash',
                'Zaad Services' => 'zaad',
                'E-Dahab' => 'edahab',
                'Bank Transfer' => 'bank',
            ];
            if (!isset($methodCodes[$paymentMethod])) {
                throw new InvalidArgumentException('Select a valid repair payment method.');
            }

            $accountQuery = $db->prepare(
                "SELECT fa.id, fa.gl_account_id, pm.id AS payment_method_id, pm.requires_reference "
                . 'FROM financial_accounts fa JOIN payment_methods pm ON pm.id = fa.payment_method_id '
                . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id '
                . "WHERE pm.code = ? AND pm.status = 'active' AND fa.status = 'active' "
                . "AND ga.status = 'active' AND ga.is_postable = 1 "
                . 'AND (fa.branch_id = ? OR fa.branch_id IS NULL) '
                . 'ORDER BY (fa.branch_id = ?) DESC, fa.is_main DESC, fa.id LIMIT 1 FOR UPDATE'
            );
            $accountQuery->execute([$methodCodes[$paymentMethod], $branchId, $branchId]);
            $account = $accountQuery->fetch(PDO::FETCH_ASSOC);
            if ($account === false) {
                throw new InvalidArgumentException(
                    'No active financial account is configured for this payment method and branch.'
                );
            }
            if ((bool) $account['requires_reference'] && $referenceNo === '') {
                throw new InvalidArgumentException('Enter the transaction reference required by this payment method.');
            }
        }

        $customerQuery = $db->prepare(
            'SELECT current_balance FROM customers WHERE id = ? AND deleted_at IS NULL FOR UPDATE'
        );
        $customerQuery->execute([$customerId]);
        $currentBalance = $customerQuery->fetchColumn();
        if ($currentBalance === false) {
            throw new InvalidArgumentException('The repair customer is no longer active.');
        }
        $previousBalanceCents = (int) round((float) $currentBalance * 100);
        $dueCents = $totalCents - $paidCents;
        $balanceAfterCents = $previousBalanceCents + $dueCents;

        $accountCodes = ['1100', '1200', '4020', '5010'];
        $placeholders = implode(',', array_fill(0, count($accountCodes), '?'));
        $glQuery = $db->prepare(
            "SELECT id, code FROM gl_accounts WHERE code IN ($placeholders) "
            . "AND status = 'active' AND is_postable = 1"
        );
        $glQuery->execute($accountCodes);
        $glAccounts = [];
        foreach ($glQuery->fetchAll(PDO::FETCH_ASSOC) as $glAccount) {
            $glAccounts[(string) $glAccount['code']] = (int) $glAccount['id'];
        }

        $requiredCodes = [];
        if ($dueCents > 0) {
            $requiredCodes[] = '1100';
        }
        if ($totalCents > 0) {
            $requiredCodes[] = '4020';
        }
        if ($partsCostCents > 0) {
            $requiredCodes[] = '1200';
            $requiredCodes[] = '5010';
        }
        foreach ($requiredCodes as $code) {
            if (!isset($glAccounts[$code])) {
                throw new RuntimeException('A required active general-ledger account is missing: ' . $code);
            }
        }

        $journalId = null;
        $journalTotalCents = $totalCents + $partsCostCents;
        if ($journalTotalCents > 0) {
            $journalNumber = self::nextDocumentNumber(
                $db,
                $branchId,
                'journal',
                'JE',
                (string) $branchCode,
                $date->format('Ymd')
            );
            $journalInsert = $db->prepare(
                'INSERT INTO journal_entries '
                . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, total_amount, created_by) '
                . "VALUES (?, ?, ?, 'repair_job', ?, ?, 'posted', ?, ?)"
            );
            $journalInsert->execute([
                $journalNumber,
                $branchId,
                $paymentDate,
                $repairJobId,
                'Repair job ' . $jobNumber,
                self::decimal($journalTotalCents),
                $userId,
            ]);
            $journalId = (int) $db->lastInsertId();

            $lines = [];
            if ($paidCents > 0 && $account !== null) {
                $lines[] = [
                    (int) $account['gl_account_id'],
                    (int) $account['id'],
                    null,
                    $paidCents,
                    0,
                    'Initial repair payment',
                ];
            }
            if ($dueCents > 0) {
                $lines[] = [$glAccounts['1100'], null, $customerId, $dueCents, 0, 'Repair accounts receivable'];
            }
            if ($totalCents > 0) {
                $lines[] = [$glAccounts['4020'], null, null, 0, $totalCents, 'Repair revenue'];
            }
            if ($partsCostCents > 0) {
                $lines[] = [$glAccounts['5010'], null, null, $partsCostCents, 0, 'Repair parts cost'];
                $lines[] = [$glAccounts['1200'], null, null, 0, $partsCostCents, 'Repair parts inventory issued'];
            }

            $lineInsert = $db->prepare(
                'INSERT INTO journal_lines '
                . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, debit, credit, memo) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($lines as $index => $line) {
                $lineInsert->execute([
                    $journalId,
                    $index + 1,
                    $line[0],
                    $branchId,
                    $line[1],
                    $line[2],
                    self::decimal($line[3]),
                    self::decimal($line[4]),
                    $line[5],
                ]);
            }
        }

        if ($paidCents > 0 && $account !== null) {
            $paymentNumber = self::nextDocumentNumber(
                $db,
                $branchId,
                'customer_payment',
                'PAY',
                (string) $branchCode,
                $date->format('Ym')
            );
            $paymentInsert = $db->prepare(
                'INSERT INTO customer_payments '
                . '(payment_no, branch_id, customer_id, payment_date, direction, purpose, repair_job_id, '
                . 'payment_method_id, financial_account_id, amount, previous_balance, balance_after, reference_no, '
                . 'notes, journal_entry_id, created_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, 'in', 'repair_deposit', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $paymentInsert->execute([
                $paymentNumber,
                $branchId,
                $customerId,
                $paymentDate,
                $repairJobId,
                (int) $account['payment_method_id'],
                (int) $account['id'],
                self::decimal($paidCents),
                self::decimal($previousBalanceCents + $totalCents),
                self::decimal($balanceAfterCents),
                $referenceNo !== '' ? $referenceNo : null,
                'Initial payment for repair job ' . $jobNumber,
                $journalId,
                $userId,
                self::uuid(),
            ]);
            $paymentId = (int) $db->lastInsertId();

            $accountUpdate = $db->prepare(
                'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
            );
            $accountUpdate->execute([self::decimal($paidCents), $userId, (int) $account['id']]);

            $auditInsert = $db->prepare(
                'INSERT INTO audit_logs '
                . '(user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
                . "VALUES (?, ?, 'create', 'customer_payment', ?, ?, ?, ?, ?)"
            );
            $auditInsert->execute([
                $userId,
                $branchId,
                $paymentId,
                json_encode([
                    'customer_balance' => self::decimal($previousBalanceCents + $totalCents),
                ], JSON_THROW_ON_ERROR),
                json_encode([
                    'payment_no' => $paymentNumber,
                    'repair_job_id' => $repairJobId,
                    'amount' => self::decimal($paidCents),
                    'balance_after' => self::decimal($balanceAfterCents),
                ], JSON_THROW_ON_ERROR),
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
        }

        $customerUpdate = $db->prepare(
            'UPDATE customers SET current_balance = ?, updated_by = ? WHERE id = ?'
        );
        $customerUpdate->execute([self::decimal($balanceAfterCents), $userId, $customerId]);
    }

    public static function postDuePayment(
        PDO $db,
        int $repairJobId,
        int $branchId,
        int $userId,
        string $paymentDate,
        string $paymentMethodCode,
        string $referenceNo,
        int $paidCents,
        int $discountCents = 0,
        string $notes = ''
    ): array {
        if (!$db->inTransaction()) {
            throw new LogicException('Repair due payment posting requires an active transaction.');
        }
        if (
            $repairJobId <= 0 || $branchId <= 0 || $userId <= 0
            || $paidCents <= 0 || $discountCents < 0
            || $paidCents > 99999999999999 - $discountCents
            || $paymentMethodCode === ''
            || strlen($referenceNo) > 60
        ) {
            throw new InvalidArgumentException('Enter a valid payment amount, discount, and payment method.');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (
            !$date
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $date->format('Y-m-d') !== $paymentDate
        ) {
            throw new InvalidArgumentException('Choose a valid payment date.');
        }

        $jobQuery = $db->prepare(
            'SELECT id, job_no, branch_id, customer_id, status, service_price, discount_amount '
            . 'FROM repair_jobs WHERE id = ? FOR UPDATE'
        );
        $jobQuery->execute([$repairJobId]);
        $job = $jobQuery->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            throw new InvalidArgumentException('The selected repair job was not found.');
        }
        if ((string) $job['status'] === 'cancelled') {
            throw new InvalidArgumentException('Payments cannot be recorded for a cancelled repair job.');
        }

        $customerId = (int) $job['customer_id'];
        $jobNo = (string) $job['job_no'];

        $partsQuery = $db->prepare(
            "SELECT COALESCE(SUM(line_total), 0) FROM repair_job_parts "
            . "WHERE repair_job_id = ? AND status = 'attached' AND charge_mode = 'billed'"
        );
        $partsQuery->execute([$repairJobId]);
        $partsAmount = (float) $partsQuery->fetchColumn();

        $paidSoFarQuery = $db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount + discount_amount "
            . "WHEN direction = 'out' THEN -amount ELSE 0 END), 0) "
            . "FROM customer_payments WHERE repair_job_id = ? AND status = 'posted'"
        );
        $paidSoFarQuery->execute([$repairJobId]);
        $paidSoFarCents = (int) round((float) $paidSoFarQuery->fetchColumn() * 100);

        $totalCents = max(
            0,
            (int) round(((float) $job['service_price'] - (float) $job['discount_amount'] + $partsAmount) * 100)
        );
        $repairDueCents = max(0, $totalCents - $paidSoFarCents);
        if ($repairDueCents <= 0) {
            throw new InvalidArgumentException('This repair job is already fully paid.');
        }

        $appliedCents = $paidCents + $discountCents;
        if ($appliedCents > $repairDueCents) {
            throw new InvalidArgumentException(
                'Payment and discount cannot exceed the remaining repair balance ($'
                . self::decimal($repairDueCents) . ').'
            );
        }

        $customerQuery = $db->prepare(
            'SELECT name, current_balance FROM customers WHERE id = ? AND deleted_at IS NULL FOR UPDATE'
        );
        $customerQuery->execute([$customerId]);
        $customer = $customerQuery->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            throw new InvalidArgumentException('The repair customer was not found or is inactive.');
        }

        $previousBalanceCents = (int) round((float) $customer['current_balance'] * 100);
        if ($appliedCents > $previousBalanceCents) {
            throw new InvalidArgumentException(
                'Payment and discount cannot exceed the customer ledger balance ($'
                . self::decimal(max(0, $previousBalanceCents))
                . '). If a prior unlinked payment already cleared this debt, avoid double-charging the customer.'
            );
        }
        $remainingCents = $previousBalanceCents - $appliedCents;

        $branchQuery = $db->prepare("SELECT code FROM branches WHERE id = ? AND status = 'active'");
        $branchQuery->execute([$branchId]);
        $branchCode = $branchQuery->fetchColumn();
        if (!$branchCode) {
            throw new InvalidArgumentException('The payment branch is not active.');
        }

        $accountQuery = $db->prepare(
            'SELECT fa.id, fa.gl_account_id, pm.id AS payment_method_id, pm.requires_reference '
            . 'FROM financial_accounts fa '
            . 'JOIN payment_methods pm ON pm.id = fa.payment_method_id '
            . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id '
            . "WHERE pm.code = ? AND pm.status = 'active' AND fa.status = 'active' "
            . "AND ga.status = 'active' AND ga.is_postable = 1 "
            . 'AND (fa.branch_id = ? OR fa.branch_id IS NULL) '
            . 'ORDER BY (fa.branch_id = ?) DESC, fa.is_main DESC, fa.id LIMIT 1 FOR UPDATE'
        );
        $accountQuery->execute([$paymentMethodCode, $branchId, $branchId]);
        $account = $accountQuery->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            throw new InvalidArgumentException(
                'No active financial account is configured for this payment method and branch.'
            );
        }

        if ((bool) $account['requires_reference'] && $referenceNo === '') {
            throw new InvalidArgumentException('Enter the transaction reference required by this payment method.');
        }

        $glQuery = $db->prepare(
            "SELECT code, id FROM gl_accounts WHERE code IN ('1100', '6080') "
            . "AND status = 'active' AND is_postable = 1"
        );
        $glQuery->execute();
        $glAccounts = [];
        foreach ($glQuery->fetchAll(PDO::FETCH_ASSOC) as $glAccount) {
            $glAccounts[(string) $glAccount['code']] = (int) $glAccount['id'];
        }
        if (!isset($glAccounts['1100']) || ($discountCents > 0 && !isset($glAccounts['6080']))) {
            throw new RuntimeException('A required active general-ledger account is missing.');
        }

        $paymentNo = self::nextDocumentNumber(
            $db,
            $branchId,
            'customer_payment',
            'PAY',
            (string) $branchCode,
            $date->format('Ym')
        );
        $previousBalance = self::decimal($previousBalanceCents);
        $remainingBalance = self::decimal($remainingCents);
        $paidAmount = self::decimal($paidCents);
        $discountAmount = self::decimal($discountCents);
        $cleanRef = $referenceNo !== '' ? $referenceNo : null;
        $cleanNotes = trim($notes);
        if ($cleanNotes === '') {
            $cleanNotes = 'Payment for repair job ' . $jobNo;
        }
        $cleanNotes = substr($cleanNotes, 0, 255);

        $insertPayment = $db->prepare(
            'INSERT INTO customer_payments '
            . '(payment_no, branch_id, customer_id, payment_date, direction, purpose, repair_job_id, '
            . 'payment_method_id, financial_account_id, amount, discount_amount, previous_balance, '
            . 'balance_after, reference_no, notes, created_by, request_uuid) '
            . "VALUES (?, ?, ?, ?, 'in', 'debt_collection', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insertPayment->execute([
            $paymentNo,
            $branchId,
            $customerId,
            $paymentDate,
            $repairJobId,
            (int) $account['payment_method_id'],
            (int) $account['id'],
            $paidAmount,
            $discountAmount,
            $previousBalance,
            $remainingBalance,
            $cleanRef,
            $cleanNotes,
            $userId,
            self::uuid(),
        ]);
        $paymentId = (int) $db->lastInsertId();

        $journalNo = self::nextDocumentNumber(
            $db,
            $branchId,
            'journal',
            'JE',
            (string) $branchCode,
            $date->format('Ymd')
        );
        $journalTotal = self::decimal($appliedCents);
        $journalInsert = $db->prepare(
            'INSERT INTO journal_entries '
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) '
            . "VALUES (?, ?, ?, 'customer_payment', ?, ?, ?, ?)"
        );
        $journalInsert->execute([
            $journalNo,
            $branchId,
            $paymentDate,
            $paymentId,
            'Repair debt payment ' . $paymentNo . ' (' . $jobNo . ')',
            $journalTotal,
            $userId,
        ]);
        $journalId = (int) $db->lastInsertId();

        $journalLine = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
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
            'Repair debt payment (' . $jobNo . ')',
        ]);
        if ($discountCents > 0) {
            $journalLine->execute([
                $journalId,
                $lineNumber++,
                $glAccounts['6080'],
                $branchId,
                null,
                $customerId,
                $discountAmount,
                '0.00',
                'Repair settlement discount (' . $jobNo . ')',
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
            $journalTotal,
            'Repair accounts receivable settled (' . $jobNo . ')',
        ]);

        $updateCustomer = $db->prepare(
            'UPDATE customers SET current_balance = ?, updated_by = ? WHERE id = ?'
        );
        $updateCustomer->execute([$remainingBalance, $userId, $customerId]);
        $updateAccount = $db->prepare(
            'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
        );
        $updateAccount->execute([$paidAmount, $userId, (int) $account['id']]);
        $updatePayment = $db->prepare(
            'UPDATE customer_payments SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
        );
        $updatePayment->execute([$journalId, $userId, $paymentId]);

        $audit = $db->prepare(
            'INSERT INTO audit_logs '
            . '(user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . "VALUES (?, ?, 'create', 'customer_payment', ?, ?, ?, ?, ?)"
        );
        $audit->execute([
            $userId,
            $branchId,
            $paymentId,
            json_encode([
                'customer_balance' => $previousBalance,
                'repair_due' => self::decimal($repairDueCents),
            ], JSON_THROW_ON_ERROR),
            json_encode([
                'payment_no' => $paymentNo,
                'customer_id' => $customerId,
                'repair_job_id' => $repairJobId,
                'job_no' => $jobNo,
                'amount' => $paidAmount,
                'discount_amount' => $discountAmount,
                'balance_after' => $remainingBalance,
                'repair_due_after' => self::decimal($repairDueCents - $appliedCents),
            ], JSON_THROW_ON_ERROR),
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);

        return [
            'payment_id' => $paymentId,
            'payment_no' => $paymentNo,
            'job_no' => $jobNo,
            'amount' => $paidAmount,
            'discount' => $discountAmount,
            'balance_after' => $remainingBalance,
            'repair_due_after' => self::decimal($repairDueCents - $appliedCents),
        ];
    }

    public static function updateRepairFinancials(
        PDO $db,
        int $repairJobId,
        int $branchId,
        int $customerId,
        int $userId,
        string $jobNumber,
        int $oldTotalCents,
        int $oldPartsCostCents,
        int $newTotalCents,
        int $newPartsCostCents
    ): void {
        if (!$db->inTransaction()) {
            throw new LogicException('Repair financial updates require an active transaction.');
        }
        if (
            $repairJobId <= 0 || $branchId <= 0 || $customerId <= 0 || $userId <= 0
            || $oldTotalCents < 0 || $oldPartsCostCents < 0
            || $newTotalCents < 0 || $newPartsCostCents < 0
            || $newTotalCents > 99999999999999
            || $newPartsCostCents > 99999999999999 - $newTotalCents
        ) {
            throw new InvalidArgumentException('Repair financial values are invalid.');
        }

        $paymentsQuery = $db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount + discount_amount "
            . "WHEN direction = 'out' THEN -amount ELSE 0 END), 0) "
            . "FROM customer_payments WHERE repair_job_id = ? AND status = 'posted'"
        );
        $paymentsQuery->execute([$repairJobId]);
        $paidCents = (int) round((float) $paymentsQuery->fetchColumn() * 100);
        if ($paidCents < 0) {
            throw new RuntimeException('The repair has an invalid net payment balance.');
        }
        if ($newTotalCents < $paidCents) {
            throw new InvalidArgumentException(
                'The new repair total cannot be less than posted customer payments. Process a refund separately first.'
            );
        }

        $customerQuery = $db->prepare(
            'SELECT current_balance FROM customers WHERE id = ? AND deleted_at IS NULL FOR UPDATE'
        );
        $customerQuery->execute([$customerId]);
        $currentBalance = $customerQuery->fetchColumn();
        if ($currentBalance === false) {
            throw new InvalidArgumentException('The repair customer is no longer active.');
        }
        $currentBalanceCents = (int) round((float) $currentBalance * 100);
        $oldDueCents = max(0, $oldTotalCents - $paidCents);
        $newDueCents = $newTotalCents - $paidCents;
        $balanceAfterCents = $currentBalanceCents + $newDueCents - $oldDueCents;
        if (abs($balanceAfterCents) > 99999999999999) {
            throw new InvalidArgumentException('The updated customer balance exceeds the supported amount.');
        }

        $branchQuery = $db->prepare("SELECT code FROM branches WHERE id = ? AND status = 'active'");
        $branchQuery->execute([$branchId]);
        $branchCode = $branchQuery->fetchColumn();
        if (!$branchCode) {
            throw new InvalidArgumentException('The repair branch is not active.');
        }

        $journalQuery = $db->prepare(
            "SELECT id, entry_no, total_amount FROM journal_entries "
            . "WHERE source_type = 'repair_job' AND source_id = ? AND status = 'posted' "
            . 'ORDER BY id FOR UPDATE'
        );
        $journalQuery->execute([$repairJobId]);
        $oldEntries = $journalQuery->fetchAll(PDO::FETCH_ASSOC);
        $oldEntryIds = array_map(static fn(array $entry): int => (int) $entry['id'], $oldEntries);
        $cashLines = [];
        $cashPaidCents = 0;
        $cashCreditCents = 0;
        $reversalLineInsert = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, '
            . 'supplier_id, technician_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $sourceLinesQuery = $db->prepare(
            'SELECT gl_account_id, branch_id, financial_account_id, customer_id, supplier_id, technician_id, '
            . 'debit, credit, memo FROM journal_lines WHERE journal_entry_id = ? ORDER BY line_no FOR UPDATE'
        );
        $reverseStatus = $db->prepare("UPDATE journal_entries SET status = 'reversed' WHERE id = ? AND status = 'posted'");
        $today = date('Y-m-d');

        foreach ($oldEntries as $oldEntry) {
            $oldEntryId = (int) $oldEntry['id'];
            $sourceLinesQuery->execute([$oldEntryId]);
            $sourceLines = $sourceLinesQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($sourceLines === []) {
                throw new RuntimeException('A posted repair journal entry has no journal lines.');
            }

            $reversalNumber = self::nextDocumentNumber(
                $db,
                $branchId,
                'journal',
                'JE',
                (string) $branchCode,
                str_replace('-', '', $today)
            );
            $reversalInsert = $db->prepare(
                'INSERT INTO journal_entries '
                . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, '
                . 'reversal_of_id, total_amount, created_by) '
                . "VALUES (?, ?, ?, 'repair_job_reversal', ?, ?, 'posted', ?, ?, ?)"
            );
            $reversalInsert->execute([
                $reversalNumber,
                $branchId,
                $today,
                $repairJobId,
                'Reversal of ' . $oldEntry['entry_no'] . ' after repair edit',
                $oldEntryId,
                self::decimal((int) round((float) $oldEntry['total_amount'] * 100)),
                $userId,
            ]);
            $reversalId = (int) $db->lastInsertId();

            foreach ($sourceLines as $index => $line) {
                $debitCents = (int) round((float) $line['debit'] * 100);
                $creditCents = (int) round((float) $line['credit'] * 100);
                $reversalLineInsert->execute([
                    $reversalId,
                    $index + 1,
                    (int) $line['gl_account_id'],
                    (int) $line['branch_id'],
                    $line['financial_account_id'] === null ? null : (int) $line['financial_account_id'],
                    $line['customer_id'] === null ? null : (int) $line['customer_id'],
                    $line['supplier_id'] === null ? null : (int) $line['supplier_id'],
                    $line['technician_id'] === null ? null : (int) $line['technician_id'],
                    self::decimal($creditCents),
                    self::decimal($debitCents),
                    'Reversal: ' . (string) ($line['memo'] ?? ''),
                ]);
                if ($line['financial_account_id'] !== null) {
                    $cashPaidCents += $debitCents;
                    $cashCreditCents += $creditCents;
                    $cashLines[] = [
                        (int) $line['gl_account_id'],
                        (int) $line['financial_account_id'],
                        $line['customer_id'] === null ? null : (int) $line['customer_id'],
                        $debitCents,
                        $creditCents,
                        (string) ($line['memo'] ?? 'Repair payment'),
                    ];
                }
            }

            $reverseStatus->execute([$oldEntryId]);
            if ($reverseStatus->rowCount() !== 1) {
                throw new RuntimeException('A repair journal entry changed while the repair was being edited.');
            }
        }

        if ($cashCreditCents > 0 || $cashPaidCents > 99999999999999) {
            throw new RuntimeException('The existing repair payment journal cannot be safely re-posted.');
        }
        $cashPaidCents -= $cashCreditCents;
        if ($cashPaidCents > $newTotalCents) {
            throw new InvalidArgumentException(
                'The new repair total cannot be less than the payment already posted to its journal.'
            );
        }

        $linkedPaymentCents = 0;
        if ($oldEntryIds !== []) {
            $marks = implode(',', array_fill(0, count($oldEntryIds), '?'));
            $linkedPaymentQuery = $db->prepare(
                "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount "
                . "WHEN direction = 'out' THEN -amount ELSE 0 END), 0) "
                . "FROM customer_payments WHERE repair_job_id = ? AND status = 'posted' "
                . "AND journal_entry_id IN ($marks)"
            );
            $linkedPaymentQuery->execute(array_merge([$repairJobId], $oldEntryIds));
            $linkedPaymentCents = (int) round((float) $linkedPaymentQuery->fetchColumn() * 100);
            if ($linkedPaymentCents !== $cashPaidCents) {
                throw new RuntimeException('The repair payment and journal records do not match.');
            }
        }

        $journalTotalCents = $newTotalCents + $newPartsCostCents;
        $newJournalId = null;
        if ($journalTotalCents > 0) {
            $requiredCodes = [];
            if ($newTotalCents - $cashPaidCents > 0) {
                $requiredCodes[] = '1100';
            }
            if ($newTotalCents > 0) {
                $requiredCodes[] = '4020';
            }
            if ($newPartsCostCents > 0) {
                $requiredCodes[] = '1200';
                $requiredCodes[] = '5010';
            }
            $placeholders = implode(',', array_fill(0, count($requiredCodes), '?'));
            $glQuery = $db->prepare(
                "SELECT id, code FROM gl_accounts WHERE code IN ($placeholders) "
                . "AND status = 'active' AND is_postable = 1"
            );
            $glQuery->execute($requiredCodes);
            $glAccounts = [];
            foreach ($glQuery->fetchAll(PDO::FETCH_ASSOC) as $glAccount) {
                $glAccounts[(string) $glAccount['code']] = (int) $glAccount['id'];
            }
            foreach ($requiredCodes as $code) {
                if (!isset($glAccounts[$code])) {
                    throw new RuntimeException('A required active general-ledger account is missing: ' . $code);
                }
            }

            $journalNumber = self::nextDocumentNumber(
                $db,
                $branchId,
                'journal',
                'JE',
                (string) $branchCode,
                str_replace('-', '', $today)
            );
            $journalInsert = $db->prepare(
                'INSERT INTO journal_entries '
                . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, total_amount, created_by) '
                . "VALUES (?, ?, ?, 'repair_job', ?, ?, 'posted', ?, ?)"
            );
            $journalInsert->execute([
                $journalNumber,
                $branchId,
                $today,
                $repairJobId,
                'Updated repair job ' . $jobNumber,
                self::decimal($journalTotalCents),
                $userId,
            ]);
            $newJournalId = (int) $db->lastInsertId();

            $journalLineInsert = $db->prepare(
                'INSERT INTO journal_lines '
                . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, debit, credit, memo) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $lineNumber = 1;
            foreach ($cashLines as $line) {
                $journalLineInsert->execute([
                    $newJournalId,
                    $lineNumber++,
                    $line[0],
                    $branchId,
                    $line[1],
                    $line[2],
                    self::decimal($line[3]),
                    self::decimal($line[4]),
                    $line[5],
                ]);
            }
            $entryDueCents = $newTotalCents - $cashPaidCents;
            if ($entryDueCents > 0) {
                $journalLineInsert->execute([
                    $newJournalId,
                    $lineNumber++,
                    $glAccounts['1100'],
                    $branchId,
                    null,
                    $customerId,
                    self::decimal($entryDueCents),
                    '0.00',
                    'Repair accounts receivable',
                ]);
            }
            if ($newTotalCents > 0) {
                $journalLineInsert->execute([
                    $newJournalId,
                    $lineNumber++,
                    $glAccounts['4020'],
                    $branchId,
                    null,
                    null,
                    '0.00',
                    self::decimal($newTotalCents),
                    'Repair revenue',
                ]);
            }
            if ($newPartsCostCents > 0) {
                $journalLineInsert->execute([
                    $newJournalId,
                    $lineNumber++,
                    $glAccounts['5010'],
                    $branchId,
                    null,
                    null,
                    self::decimal($newPartsCostCents),
                    '0.00',
                    'Repair parts cost',
                ]);
                $journalLineInsert->execute([
                    $newJournalId,
                    $lineNumber,
                    $glAccounts['1200'],
                    $branchId,
                    null,
                    null,
                    '0.00',
                    self::decimal($newPartsCostCents),
                    'Repair parts inventory issued',
                ]);
            }
        }

        if ($newJournalId !== null && $oldEntryIds !== []) {
            $marks = implode(',', array_fill(0, count($oldEntryIds), '?'));
            $paymentUpdate = $db->prepare(
                "UPDATE customer_payments SET journal_entry_id = ?, updated_by = ? "
                . "WHERE repair_job_id = ? AND status = 'posted' AND journal_entry_id IN ($marks)"
            );
            $paymentUpdate->execute(array_merge([$newJournalId, $userId, $repairJobId], $oldEntryIds));
        }

        $customerUpdate = $db->prepare(
            'UPDATE customers SET current_balance = ?, updated_by = ? WHERE id = ?'
        );
        $customerUpdate->execute([self::decimal($balanceAfterCents), $userId, $customerId]);

        $auditInsert = $db->prepare(
            'INSERT INTO audit_logs '
            . '(user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . "VALUES (?, ?, 'update', 'repair_job', ?, ?, ?, ?, ?)"
        );
        $auditInsert->execute([
            $userId,
            $branchId,
            $repairJobId,
            json_encode([
                'total_amount' => self::decimal($oldTotalCents),
                'parts_cost' => self::decimal($oldPartsCostCents),
                'customer_balance' => self::decimal($currentBalanceCents),
            ], JSON_THROW_ON_ERROR),
            json_encode([
                'total_amount' => self::decimal($newTotalCents),
                'parts_cost' => self::decimal($newPartsCostCents),
                'paid_amount' => self::decimal($paidCents),
                'customer_balance' => self::decimal($balanceAfterCents),
            ], JSON_THROW_ON_ERROR),
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
    }

    public static function deleteRepairJob(
        PDO $db,
        int $repairJobId,
        int $userId
    ): string {
        if (!$db->inTransaction()) {
            throw new LogicException('Deleting a repair job requires an active transaction.');
        }
        if ($repairJobId <= 0 || $userId <= 0) {
            throw new InvalidArgumentException('Invalid repair job or user session.');
        }

        $jobQuery = $db->prepare(
            'SELECT id, job_no, branch_id, customer_id, technician_id, technician_cost, '
            . 'service_price, discount_amount, status, sale_id '
            . 'FROM repair_jobs WHERE id = ? FOR UPDATE'
        );
        $jobQuery->execute([$repairJobId]);
        $job = $jobQuery->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            throw new InvalidArgumentException('The repair job was not found.');
        }

        $branchId = (int) $job['branch_id'];
        $jobNo = (string) $job['job_no'];
        $customerId = (int) $job['customer_id'];
        $techId = (int) ($job['technician_id'] ?? 0);
        $techCostCents = (int) round((float) $job['technician_cost'] * 100);
        $today = date('Y-m-d');
        $todayKey = str_replace('-', '', $today);

        $branchCodeQuery = $db->prepare('SELECT code FROM branches WHERE id = ? LIMIT 1');
        $branchCodeQuery->execute([$branchId]);
        $branchCode = (string) ($branchCodeQuery->fetchColumn() ?: 'BR');

        // Helper closure to reverse a posted journal entry exactly once
        $reversedEntryIds = [];
        $sourceLinesQuery = $db->prepare(
            'SELECT gl_account_id, branch_id, financial_account_id, customer_id, supplier_id, technician_id, '
            . 'debit, credit, memo FROM journal_lines WHERE journal_entry_id = ? ORDER BY line_no FOR UPDATE'
        );
        $reversalInsert = $db->prepare(
            'INSERT INTO journal_entries '
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, '
            . 'reversal_of_id, total_amount, created_by) '
            . "VALUES (?, ?, ?, ?, ?, ?, 'posted', ?, ?, ?)"
        );
        $reversalLineInsert = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, '
            . 'supplier_id, technician_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $reverseStatus = $db->prepare(
            "UPDATE journal_entries SET status = 'reversed' WHERE id = ? AND status = 'posted'"
        );
        $reverseJournalEntry = static function (array $entry, string $reversalType, int $sourceId, string $reason) use (
            $db,
            $branchId,
            $branchCode,
            $today,
            $todayKey,
            $userId,
            $sourceLinesQuery,
            $reversalInsert,
            $reversalLineInsert,
            $reverseStatus,
            &$reversedEntryIds
        ): void {
            $entryId = (int) $entry['id'];
            if (isset($reversedEntryIds[$entryId])) {
                return;
            }
            $sourceLinesQuery->execute([$entryId]);
            $sourceLines = $sourceLinesQuery->fetchAll(PDO::FETCH_ASSOC);
            $reversalNo = self::nextDocumentNumber($db, $branchId, 'journal', 'JE', $branchCode, $todayKey);
            $reversalInsert->execute([
                $reversalNo,
                $branchId,
                $today,
                $reversalType,
                $sourceId,
                $reason,
                $entryId,
                self::decimal((int) round((float) $entry['total_amount'] * 100)),
                $userId,
            ]);
            $reversalId = (int) $db->lastInsertId();
            foreach ($sourceLines as $index => $line) {
                $reversalLineInsert->execute([
                    $reversalId,
                    $index + 1,
                    (int) $line['gl_account_id'],
                    (int) $line['branch_id'],
                    $line['financial_account_id'] === null ? null : (int) $line['financial_account_id'],
                    $line['customer_id'] === null ? null : (int) $line['customer_id'],
                    $line['supplier_id'] === null ? null : (int) $line['supplier_id'],
                    $line['technician_id'] === null ? null : (int) $line['technician_id'],
                    self::decimal((int) round((float) $line['credit'] * 100)),
                    self::decimal((int) round((float) $line['debit'] * 100)),
                    'Reversal: ' . (string) ($line['memo'] ?? ''),
                ]);
            }
            $reverseStatus->execute([$entryId]);
            $reversedEntryIds[$entryId] = true;
        };

        // Shared stock restoration statements
        $stockSelect = $db->prepare(
            'SELECT qty_on_hand FROM stock_balances '
            . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? FOR UPDATE'
        );
        $stockUpdate = $db->prepare(
            'UPDATE stock_balances SET qty_on_hand = ?, last_movement_at = NOW() '
            . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ?'
        );
        $stockInsert = $db->prepare(
            'INSERT INTO stock_balances (branch_id, warehouse_id, product_id, qty_on_hand, avg_cost, last_movement_at) '
            . 'VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $movementInsert = $db->prepare(
            'INSERT INTO stock_movements '
            . '(branch_id, warehouse_id, product_id, inventory_unit_id, movement_type, qty_change, unit_cost, '
            . 'balance_after, ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_DATE(), ?, ?)'
        );
        $restoreStockLine = static function (
            int $targetBranchId,
            int $warehouseId,
            int $productId,
            ?int $inventoryUnitId,
            string $movementType,
            float $qty,
            float $unitCost,
            string $refType,
            int $refId,
            int $refLineId,
            string $note
        ) use ($stockSelect, $stockUpdate, $stockInsert, $movementInsert, $userId): void {
            if ($warehouseId <= 0 || $productId <= 0 || $qty <= 0) {
                return;
            }
            $stockSelect->execute([$targetBranchId, $warehouseId, $productId]);
            $currentQty = $stockSelect->fetchColumn();
            if ($currentQty === false) {
                $newQty = $qty;
                $stockInsert->execute([
                    $targetBranchId,
                    $warehouseId,
                    $productId,
                    number_format($newQty, 3, '.', ''),
                    number_format($unitCost, 4, '.', ''),
                ]);
            } else {
                $newQty = (float) $currentQty + $qty;
                $stockUpdate->execute([
                    number_format($newQty, 3, '.', ''),
                    $targetBranchId,
                    $warehouseId,
                    $productId,
                ]);
            }
            $movementInsert->execute([
                $targetBranchId,
                $warehouseId,
                $productId,
                $inventoryUnitId,
                $movementType,
                number_format($qty, 3, '.', ''),
                number_format($unitCost, 4, '.', ''),
                number_format($newQty, 3, '.', ''),
                $refType,
                $refId,
                $refLineId,
                $note,
                $userId,
            ]);
        };

        // 1. Collect linked sales (either via sales.repair_job_id or repair_jobs.sale_id)
        $linkedSaleIds = [];
        $linkedSales = [];
        $saleIdFromJob = (int) ($job['sale_id'] ?? 0);
        if ($saleIdFromJob > 0) {
            $salesQuery = $db->prepare(
                'SELECT id, sale_no, branch_id, warehouse_id, customer_id, balance_amount, status '
                . 'FROM sales WHERE repair_job_id = ? OR id = ? FOR UPDATE'
            );
            $salesQuery->execute([$repairJobId, $saleIdFromJob]);
        } else {
            $salesQuery = $db->prepare(
                'SELECT id, sale_no, branch_id, warehouse_id, customer_id, balance_amount, status '
                . 'FROM sales WHERE repair_job_id = ? FOR UPDATE'
            );
            $salesQuery->execute([$repairJobId]);
        }
        foreach ($salesQuery->fetchAll(PDO::FETCH_ASSOC) as $saleRow) {
            $sId = (int) $saleRow['id'];
            $linkedSales[$sId] = $saleRow;
            $linkedSaleIds[] = $sId;
        }

        // Guard against downstream returns/exchanges/quotations referencing a linked sale
        if ($linkedSaleIds !== []) {
            $saleMarks = implode(',', array_fill(0, count($linkedSaleIds), '?'));
            $retCheck = $db->prepare("SELECT COUNT(*) FROM sales_returns WHERE sale_id IN ($saleMarks)");
            $retCheck->execute($linkedSaleIds);
            if ((int) $retCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException(
                    'A sale linked to repair ' . $jobNo . ' has sales returns. Remove or reconcile those returns first.'
                );
            }
            $exchCheck = $db->prepare("SELECT COUNT(*) FROM exchanges WHERE sale_id IN ($saleMarks)");
            $exchCheck->execute($linkedSaleIds);
            if ((int) $exchCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException(
                    'A sale linked to repair ' . $jobNo . ' has linked exchanges. Remove or reconcile those exchanges first.'
                );
            }
            $quoteCheck = $db->prepare(
                "UPDATE quotations SET converted_sale_id = NULL WHERE converted_sale_id IN ($saleMarks)"
            );
            $quoteCheck->execute($linkedSaleIds);
        }

        // Restore linked sales' inventory, reverse sale AR balance, and reverse sale journal entries
        $saleItemsRestored = 0;
        if ($linkedSales !== []) {
            $saleItemQuery = $db->prepare(
                'SELECT id, product_id, inventory_unit_id, qty, unit_cost '
                . 'FROM sale_items WHERE sale_id = ? FOR UPDATE'
            );
            $restoreUnit = $db->prepare(
                "UPDATE inventory_units SET status = 'in_stock', updated_by = ? WHERE id = ?"
            );
            $saleJournalQuery = $db->prepare(
                "SELECT id, entry_no, total_amount FROM journal_entries "
                . "WHERE source_type IN ('sale', 'pos_sale', 'sale_edit') AND source_id = ? AND status = 'posted' "
                . 'ORDER BY id FOR UPDATE'
            );
            foreach ($linkedSales as $sId => $saleRow) {
                $sBranchId = (int) $saleRow['branch_id'];
                $sWarehouseId = (int) ($saleRow['warehouse_id'] ?? 0);
                $sNo = (string) $saleRow['sale_no'];
                if ((string) $saleRow['status'] !== 'cancelled') {
                    $saleItemQuery->execute([$sId]);
                    foreach ($saleItemQuery->fetchAll(PDO::FETCH_ASSOC) as $si) {
                        $unitId = $si['inventory_unit_id'] === null ? null : (int) $si['inventory_unit_id'];
                        $restoreStockLine(
                            $sBranchId,
                            $sWarehouseId,
                            (int) ($si['product_id'] ?? 0),
                            $unitId,
                            'sale_return_in',
                            (float) $si['qty'],
                            (float) ($si['unit_cost'] ?? 0),
                            'sale',
                            $sId,
                            (int) $si['id'],
                            'Stock restored after deleting repair job ' . $jobNo . ' (sale ' . $sNo . ')'
                        );
                        if ($unitId !== null && $unitId > 0) {
                            $restoreUnit->execute([$userId, $unitId]);
                        }
                        $saleItemsRestored++;
                    }

                    $saleBalCents = (int) round((float) ($saleRow['balance_amount'] ?? 0) * 100);
                    $saleCustId = (int) ($saleRow['customer_id'] ?? 0);
                    if ($saleCustId > 0 && $saleBalCents > 0) {
                        $db->prepare(
                            'UPDATE customers SET current_balance = GREATEST(0, current_balance - ?), updated_by = ? WHERE id = ?'
                        )->execute([self::decimal($saleBalCents), $userId, $saleCustId]);
                    }
                }

                $saleJournalQuery->execute([$sId]);
                foreach ($saleJournalQuery->fetchAll(PDO::FETCH_ASSOC) as $entry) {
                    $reverseJournalEntry(
                        $entry,
                        'sale_reversal',
                        $sId,
                        'Reversal of ' . $entry['entry_no'] . ' after deleting repair ' . $jobNo . ' (sale ' . $sNo . ')'
                    );
                }
            }
        }

        // 2. Collect & reverse all linked customer_payments (repair payments + linked sale payments)
        $paymentRows = [];
        if ($linkedSaleIds !== []) {
            $saleMarks = implode(',', array_fill(0, count($linkedSaleIds), '?'));
            $payQuery = $db->prepare(
                'SELECT id, payment_no, repair_job_id, sale_id, direction, financial_account_id, '
                . 'amount, discount_amount, status, journal_entry_id '
                . "FROM customer_payments WHERE repair_job_id = ? OR sale_id IN ($saleMarks) FOR UPDATE"
            );
            $payQuery->execute(array_merge([$repairJobId], $linkedSaleIds));
        } else {
            $payQuery = $db->prepare(
                'SELECT id, payment_no, repair_job_id, sale_id, direction, financial_account_id, '
                . 'amount, discount_amount, status, journal_entry_id '
                . 'FROM customer_payments WHERE repair_job_id = ? FOR UPDATE'
            );
            $payQuery->execute([$repairJobId]);
        }
        foreach ($payQuery->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
            $paymentRows[(int) $pRow['id']] = $pRow;
        }

        $postedRepairPaidCents = 0;
        $paymentIds = array_keys($paymentRows);
        $paymentJournalIds = [];
        $updateAccount = $db->prepare(
            'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
        );
        foreach ($paymentRows as $pId => $pRow) {
            if ((string) $pRow['status'] === 'posted') {
                $amtCents = (int) round((float) $pRow['amount'] * 100);
                $discCents = (int) round((float) $pRow['discount_amount'] * 100);
                $faId = (int) ($pRow['financial_account_id'] ?? 0);
                if ((string) $pRow['direction'] === 'in') {
                    if ($faId > 0 && $amtCents > 0) {
                        $updateAccount->execute([self::decimal(-$amtCents), $userId, $faId]);
                    }
                    if ((int) ($pRow['repair_job_id'] ?? 0) === $repairJobId) {
                        $postedRepairPaidCents += $amtCents + $discCents;
                    }
                } elseif ((string) $pRow['direction'] === 'out') {
                    if ($faId > 0 && $amtCents > 0) {
                        $updateAccount->execute([self::decimal($amtCents), $userId, $faId]);
                    }
                    if ((int) ($pRow['repair_job_id'] ?? 0) === $repairJobId) {
                        $postedRepairPaidCents -= $amtCents;
                    }
                }
            }
            if ((int) ($pRow['journal_entry_id'] ?? 0) > 0) {
                $paymentJournalIds[] = (int) $pRow['journal_entry_id'];
            }
        }

        // Reverse journal entries posted for those payments
        if ($paymentIds !== []) {
            $pMarks = implode(',', array_fill(0, count($paymentIds), '?'));
            $pJeQuery = $db->prepare(
                "SELECT id, entry_no, total_amount, source_id FROM journal_entries "
                . "WHERE source_type = 'customer_payment' AND source_id IN ($pMarks) AND status = 'posted' "
                . 'ORDER BY id FOR UPDATE'
            );
            $pJeQuery->execute($paymentIds);
            foreach ($pJeQuery->fetchAll(PDO::FETCH_ASSOC) as $entry) {
                $reverseJournalEntry(
                    $entry,
                    'customer_payment_reversal',
                    (int) $entry['source_id'],
                    'Reversal of ' . $entry['entry_no'] . ' after deleting repair ' . $jobNo
                );
            }
        }

        // Delete payment allocations, customer payments, unlink repair_jobs.sale_id, and delete linked sales
        if ($paymentIds !== []) {
            $pMarks = implode(',', array_fill(0, count($paymentIds), '?'));
            $db->prepare("DELETE FROM payment_allocations WHERE payment_id IN ($pMarks)")->execute($paymentIds);
        }
        if ($linkedSaleIds !== []) {
            $saleMarks = implode(',', array_fill(0, count($linkedSaleIds), '?'));
            $db->prepare("DELETE FROM payment_allocations WHERE sale_id IN ($saleMarks)")->execute($linkedSaleIds);
        }
        if ($paymentIds !== []) {
            $pMarks = implode(',', array_fill(0, count($paymentIds), '?'));
            $db->prepare("DELETE FROM customer_payments WHERE id IN ($pMarks)")->execute($paymentIds);
        }
        if ($saleIdFromJob > 0) {
            $db->prepare('UPDATE repair_jobs SET sale_id = NULL WHERE id = ?')->execute([$repairJobId]);
        }
        if ($linkedSaleIds !== []) {
            $saleMarks = implode(',', array_fill(0, count($linkedSaleIds), '?'));
            $db->prepare("DELETE FROM sale_items WHERE sale_id IN ($saleMarks)")->execute($linkedSaleIds);
            $db->prepare("DELETE FROM sales WHERE id IN ($saleMarks)")->execute($linkedSaleIds);
        }

        // 3. Compute total billed amount before removing repair parts
        $partsTotalQuery = $db->prepare(
            "SELECT COALESCE(SUM(line_total), 0) FROM repair_job_parts "
            . "WHERE repair_job_id = ? AND status = 'attached' AND charge_mode = 'billed'"
        );
        $partsTotalQuery->execute([$repairJobId]);
        $partsTotal = (float) $partsTotalQuery->fetchColumn();
        $totalCents = max(
            0,
            (int) round(((float) $job['service_price'] - (float) $job['discount_amount'] + $partsTotal) * 100)
        );

        // 4. Restore attached spare parts back to stock_balances & record stock_movements
        $partsQuery = $db->prepare(
            "SELECT id, warehouse_id, product_id, qty, unit_cost FROM repair_job_parts "
            . "WHERE repair_job_id = ? AND status = 'attached' ORDER BY id FOR UPDATE"
        );
        $partsQuery->execute([$repairJobId]);
        $attachedParts = $partsQuery->fetchAll(PDO::FETCH_ASSOC);
        foreach ($attachedParts as $part) {
            $restoreStockLine(
                $branchId,
                (int) $part['warehouse_id'],
                (int) $part['product_id'],
                null,
                'repair_part_return',
                (float) $part['qty'],
                (float) $part['unit_cost'],
                'repair_job',
                $repairJobId,
                (int) $part['id'],
                'Parts returned after deleting repair job ' . $jobNo
            );
        }

        // 5. Reverse any remaining posted repair_job journal entries (including initial deposit entry)
        $journalQuery = $db->prepare(
            "SELECT id, entry_no, total_amount FROM journal_entries "
            . "WHERE source_type = 'repair_job' AND source_id = ? AND status = 'posted' "
            . 'ORDER BY id FOR UPDATE'
        );
        $journalQuery->execute([$repairJobId]);
        foreach ($journalQuery->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $reverseJournalEntry(
                $entry,
                'repair_job_reversal',
                $repairJobId,
                'Reversal of ' . $entry['entry_no'] . ' after deleting repair ' . $jobNo
            );
        }

        // 6. Reverse technician ledger entries & technician balance
        $ledgerQuery = $db->prepare(
            'SELECT technician_id, amount FROM technician_ledger WHERE repair_job_id = ? FOR UPDATE'
        );
        $ledgerQuery->execute([$repairJobId]);
        $ledgerRows = $ledgerQuery->fetchAll(PDO::FETCH_ASSOC);
        if ($ledgerRows !== []) {
            $techAdjustments = [];
            foreach ($ledgerRows as $lr) {
                $tId = (int) $lr['technician_id'];
                if ($tId > 0) {
                    $techAdjustments[$tId] = ($techAdjustments[$tId] ?? 0) + (int) round((float) $lr['amount'] * 100);
                }
            }
            $techRevStmt = $db->prepare(
                'UPDATE technicians SET current_balance = GREATEST(0, current_balance - ?), updated_by = ? WHERE id = ?'
            );
            foreach ($techAdjustments as $tId => $netCents) {
                if ($netCents > 0) {
                    $techRevStmt->execute([self::decimal($netCents), $userId, $tId]);
                }
            }
            $db->prepare('DELETE FROM technician_ledger WHERE repair_job_id = ?')->execute([$repairJobId]);
        } elseif ($techId > 0 && $techCostCents > 0) {
            $db->prepare(
                'UPDATE technicians SET current_balance = GREATEST(0, current_balance - ?), updated_by = ? WHERE id = ?'
            )->execute([self::decimal($techCostCents), $userId, $techId]);
        }

        // 7. Reverse only the unpaid repair due from customers.current_balance
        //    (paid amounts were already deducted from financial_accounts above)
        $unpaidRepairDueCents = max(0, $totalCents - max(0, $postedRepairPaidCents));
        if ($customerId > 0 && $unpaidRepairDueCents > 0) {
            $db->prepare(
                'UPDATE customers SET current_balance = GREATEST(0, current_balance - ?), updated_by = ? WHERE id = ?'
            )->execute([self::decimal($unpaidRepairDueCents), $userId, $customerId]);
        }

        $db->prepare('DELETE FROM repair_job_parts WHERE repair_job_id = ?')->execute([$repairJobId]);
        $db->prepare('DELETE FROM repair_jobs WHERE id = ?')->execute([$repairJobId]);

        $auditInsert = $db->prepare(
            'INSERT INTO audit_logs '
            . '(user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . "VALUES (?, ?, 'delete', 'repair_job', ?, ?, NULL, ?, ?)"
        );
        $auditInsert->execute([
            $userId,
            $branchId,
            $repairJobId,
            json_encode([
                'job_no' => $jobNo,
                'customer_id' => $customerId,
                'technician_id' => $techId ?: null,
                'technician_cost' => self::decimal($techCostCents),
                'total_amount' => self::decimal($totalCents),
                'repair_paid_reversed' => self::decimal(max(0, $postedRepairPaidCents)),
                'customer_due_reversed' => self::decimal($unpaidRepairDueCents),
                'payments_deleted' => count($paymentIds),
                'sales_deleted' => count($linkedSaleIds),
                'sale_items_restored' => $saleItemsRestored,
                'parts_returned' => count($attachedParts),
                'ledger_rows_deleted' => count($ledgerRows),
                'journal_entries_reversed' => count($reversedEntryIds),
            ], JSON_THROW_ON_ERROR),
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);

        return $jobNo;
    }

    public static function updateTechnicianAccrual(
        PDO $db,
        int $repairJobId,
        int $branchId,
        int $userId,
        int $oldTechnicianId,
        int $oldCostCents,
        int $newTechnicianId,
        int $newCostCents,
        string $jobNumber
    ): void {
        if (!$db->inTransaction()) {
            throw new LogicException('Technician balance updates require an active transaction.');
        }
        if (
            $repairJobId <= 0 || $branchId <= 0 || $userId <= 0
            || $oldTechnicianId < 0 || $newTechnicianId < 0
            || $oldCostCents < 0 || $newCostCents < 0
        ) {
            throw new InvalidArgumentException('Technician repair costs are invalid.');
        }

        $adjustments = [];
        if ($oldTechnicianId === $newTechnicianId) {
            if ($newTechnicianId > 0 && $newCostCents !== $oldCostCents) {
                $adjustments[$newTechnicianId] = $newCostCents - $oldCostCents;
            }
        } else {
            if ($oldTechnicianId > 0 && $oldCostCents > 0) {
                $adjustments[$oldTechnicianId] = -$oldCostCents;
            }
            if ($newTechnicianId > 0 && $newCostCents > 0) {
                $adjustments[$newTechnicianId] = ($adjustments[$newTechnicianId] ?? 0) + $newCostCents;
            }
        }
        if ($adjustments === []) {
            return;
        }

        $technicianQuery = $db->prepare(
            'SELECT branch_id, current_balance, status FROM technicians WHERE id = ? FOR UPDATE'
        );
        $technicianUpdate = $db->prepare(
            'UPDATE technicians SET current_balance = ?, updated_by = ? WHERE id = ?'
        );
        $ledgerInsert = $db->prepare(
            'INSERT INTO technician_ledger '
            . '(technician_id, branch_id, repair_job_id, entry_type, amount, balance_after, entry_date, notes, created_by, request_uuid) '
            . "VALUES (?, ?, ?, 'adjustment', ?, ?, CURRENT_DATE(), ?, ?, ?)"
        );

        foreach ($adjustments as $technicianId => $deltaCents) {
            $technicianQuery->execute([(int) $technicianId]);
            $technician = $technicianQuery->fetch(PDO::FETCH_ASSOC);
            if (
                !$technician
                || (int) $technician['branch_id'] !== $branchId
                || ((int) $technicianId === $newTechnicianId && (string) $technician['status'] !== 'active')
            ) {
                throw new InvalidArgumentException('Choose an active technician in the repair branch.');
            }

            $oldBalanceCents = (int) round((float) $technician['current_balance'] * 100);
            $newBalanceCents = $oldBalanceCents + $deltaCents;
            if ($newBalanceCents < 0) {
                throw new InvalidArgumentException(
                    'This technician cost cannot be reduced below amounts already paid. Reconcile technician payouts first.'
                );
            }

            $technicianUpdate->execute([
                self::decimal($newBalanceCents),
                $userId,
                (int) $technicianId,
            ]);
            $ledgerInsert->execute([
                (int) $technicianId,
                $branchId,
                $repairJobId,
                self::decimal($deltaCents),
                self::decimal($newBalanceCents),
                'Repair cost adjustment for ' . $jobNumber,
                $userId,
                self::uuid(),
            ]);
        }
    }

    private static function nextDocumentNumber(
        PDO $db,
        int $branchId,
        string $documentType,
        string $prefix,
        string $branchCode,
        string $period
    ): string {
        $insert = $db->prepare(
            'INSERT INTO document_sequences (branch_id, doc_type, period_key, last_number) '
            . 'VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $insert->execute([$branchId, $documentType, $period]);
        $select = $db->prepare(
            'SELECT id, last_number FROM document_sequences '
            . 'WHERE branch_id = ? AND doc_type = ? AND period_key = ? FOR UPDATE'
        );
        $select->execute([$branchId, $documentType, $period]);
        $sequence = $select->fetch(PDO::FETCH_ASSOC);
        if ($sequence === false) {
            throw new RuntimeException('Unable to allocate a repair transaction number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->execute([$next, (int) $sequence['id']]);

        return $prefix . '-' . strtoupper($branchCode) . '-' . $period . '-'
            . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
