<?php
declare(strict_types=1);

final class ExpenseService
{
    public static function create(mysqli $db, int $userId, int $branchId, array $input): array
    {
        $data = self::validatedInput($input);
        $db->begin_transaction();

        try {
            $branch = self::branch($db, $branchId);
            $category = self::category($db, $data['category_id']);
            $account = self::lockFinancialAccount($db, $data['financial_account_id'], $branchId, true);
            $balanceCents = self::moneyCents((string) $account['current_balance']);
            if ($balanceCents < $data['amount_cents']) {
                throw new InvalidArgumentException('The selected account does not have enough available balance.');
            }

            $expenseNo = self::nextNumber($db, $branchId, 'expense', 'EXP', (string) $branch['code']);
            $requestUuid = self::uuid();
            $amount = self::decimal($data['amount_cents']);
            $insert = $db->prepare(
                "INSERT INTO expenses "
                . "(expense_no, branch_id, expense_category_id, expense_date, amount, payment_method_id, "
                . "financial_account_id, payee, description, status, created_by, request_uuid) "
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'posted', ?, ?)"
            );
            $insert->execute([
                $expenseNo,
                $branchId,
                $category['id'],
                $data['expense_date'],
                $amount,
                $account['payment_method_id'],
                $account['id'],
                $data['payee'],
                $data['description'],
                $userId,
                $requestUuid,
            ]);
            $expenseId = (int) $db->insert_id;
            $insert->close();

            self::decreaseAccountBalance($db, $userId, (int) $account['id'], $amount);
            $journalId = self::createJournal(
                $db,
                $branchId,
                (string) $branch['code'],
                $userId,
                $expenseId,
                $expenseNo,
                (int) $account['id'],
                $data['expense_date'],
                $data['amount_cents'],
                (int) $category['gl_account_id'],
                (int) $account['gl_account_id']
            );
            self::linkJournal($db, $expenseId, $journalId, $userId);
            self::audit($db, $userId, $branchId, 'create', $expenseId, null, [
                'expense_no' => $expenseNo,
                'expense_category_id' => (int) $category['id'],
                'expense_date' => $data['expense_date'],
                'amount' => $amount,
                'financial_account_id' => (int) $account['id'],
                'journal_entry_id' => $journalId,
            ]);

            $db->commit();
            return ['expense_id' => $expenseId, 'expense_no' => $expenseNo];
        } catch (Throwable $exception) {
            self::rollback($db, $exception);
            throw $exception;
        }
    }

    public static function update(
        mysqli $db,
        int $userId,
        int $branchId,
        int $expenseId,
        array $input
    ): array {
        if ($expenseId <= 0) {
            throw new InvalidArgumentException('Select a valid expense to update.');
        }
        $data = self::validatedInput($input);
        $db->begin_transaction();

        try {
            $branch = self::branch($db, $branchId);
            $expense = self::expenseForUpdate($db, $expenseId, $branchId);
            if ($expense['status'] !== 'posted' || empty($expense['journal_entry_id'])) {
                throw new InvalidArgumentException('Only posted expenses with a journal entry can be edited.');
            }
            $category = self::category($db, $data['category_id']);

            $oldAccountId = (int) $expense['financial_account_id'];
            $newAccountId = $data['financial_account_id'];
            $accountIds = array_values(array_unique([$oldAccountId, $newAccountId]));
            sort($accountIds, SORT_NUMERIC);
            $accounts = [];
            foreach ($accountIds as $accountId) {
                $accounts[$accountId] = self::lockFinancialAccount(
                    $db,
                    $accountId,
                    $branchId,
                    $accountId === $newAccountId
                );
            }

            $oldAmountCents = self::moneyCents((string) $expense['amount']);
            $newAmountCents = $data['amount_cents'];
            if ($oldAccountId === $newAccountId) {
                $availableAfterRefund = self::moneyCents((string) $accounts[$oldAccountId]['current_balance'])
                    + $oldAmountCents;
                if ($availableAfterRefund < $newAmountCents) {
                    throw new InvalidArgumentException('The selected account does not have enough available balance.');
                }
            } elseif (self::moneyCents((string) $accounts[$newAccountId]['current_balance']) < $newAmountCents) {
                throw new InvalidArgumentException('The selected account does not have enough available balance.');
            }

            self::reverseJournal(
                $db,
                $branchId,
                (string) $branch['code'],
                $userId,
                (int) $expense['journal_entry_id'],
                $expenseId,
                (string) $expense['expense_no']
            );

            if ($oldAccountId === $newAccountId) {
                $balanceDelta = self::decimal($oldAmountCents - $newAmountCents);
                $balanceUpdate = $db->prepare(
                    'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
                );
                $balanceUpdate->execute([$balanceDelta, $userId, $oldAccountId]);
                $balanceUpdate->close();
            } else {
                self::increaseAccountBalance(
                    $db,
                    $userId,
                    $oldAccountId,
                    self::decimal($oldAmountCents)
                );
                self::decreaseAccountBalance(
                    $db,
                    $userId,
                    $newAccountId,
                    self::decimal($newAmountCents)
                );
            }

            $journalId = self::createJournal(
                $db,
                $branchId,
                (string) $branch['code'],
                $userId,
                $expenseId,
                (string) $expense['expense_no'],
                $newAccountId,
                $data['expense_date'],
                $newAmountCents,
                (int) $category['gl_account_id'],
                (int) $accounts[$newAccountId]['gl_account_id']
            );
            $update = $db->prepare(
                'UPDATE expenses SET expense_category_id = ?, expense_date = ?, amount = ?, '
                . 'payment_method_id = ?, financial_account_id = ?, payee = ?, description = ?, '
                . 'journal_entry_id = ?, updated_by = ? WHERE id = ? AND branch_id = ? AND status = \'posted\''
            );
            $update->execute([
                $category['id'],
                $data['expense_date'],
                self::decimal($newAmountCents),
                $accounts[$newAccountId]['payment_method_id'],
                $newAccountId,
                $data['payee'],
                $data['description'],
                $journalId,
                $userId,
                $expenseId,
                $branchId,
            ]);
            $update->close();

            self::audit($db, $userId, $branchId, 'update', $expenseId, [
                'expense_category_id' => (int) $expense['expense_category_id'],
                'expense_date' => (string) $expense['expense_date'],
                'amount' => (string) $expense['amount'],
                'financial_account_id' => (int) $expense['financial_account_id'],
                'payee' => $expense['payee'],
                'description' => (string) $expense['description'],
                'journal_entry_id' => (int) $expense['journal_entry_id'],
            ], [
                'expense_category_id' => (int) $category['id'],
                'expense_date' => $data['expense_date'],
                'amount' => self::decimal($newAmountCents),
                'financial_account_id' => $newAccountId,
                'payee' => $data['payee'],
                'description' => $data['description'],
                'journal_entry_id' => $journalId,
            ]);

            $db->commit();
            return ['expense_id' => $expenseId, 'expense_no' => (string) $expense['expense_no']];
        } catch (Throwable $exception) {
            self::rollback($db, $exception);
            throw $exception;
        }
    }

    public static function delete(mysqli $db, int $userId, int $branchId, int $expenseId, mixed $reason): string
    {
        if ($expenseId <= 0) {
            throw new InvalidArgumentException('Select a valid expense to delete.');
        }
        $reason = self::text($reason);
        if (strlen($reason) > 255) {
            throw new InvalidArgumentException('The void reason cannot exceed 255 characters.');
        }

        $db->begin_transaction();
        try {
            $branch = self::branch($db, $branchId);
            $expense = self::expenseForUpdate($db, $expenseId, $branchId);
            if ($expense['status'] === 'posted') {
                if ($reason === '') {
                    throw new InvalidArgumentException('Enter a reason before voiding this expense.');
                }
                if (empty($expense['journal_entry_id'])) {
                    throw new InvalidArgumentException(
                        'This posted expense has no journal entry and cannot be safely voided.'
                    );
                }

                $account = self::lockFinancialAccount(
                    $db,
                    (int) $expense['financial_account_id'],
                    $branchId,
                    false
                );
                $reversalId = self::reverseJournal(
                    $db,
                    $branchId,
                    (string) $branch['code'],
                    $userId,
                    (int) $expense['journal_entry_id'],
                    $expenseId,
                    (string) $expense['expense_no']
                );
                self::increaseAccountBalance(
                    $db,
                    $userId,
                    (int) $account['id'],
                    (string) $expense['amount']
                );

                $void = $db->prepare(
                    "UPDATE expenses SET status = 'voided', voided_by = ?, updated_by = ? "
                    . "WHERE id = ? AND branch_id = ? AND status = 'posted'"
                );
                $void->execute([$userId, $userId, $expenseId, $branchId]);
                $void->close();
                self::audit($db, $userId, $branchId, 'void', $expenseId, [
                    'status' => 'posted',
                    'amount' => (string) $expense['amount'],
                    'journal_entry_id' => (int) $expense['journal_entry_id'],
                ], [
                    'status' => 'voided',
                    'void_reason' => $reason,
                    'reversal_journal_entry_id' => $reversalId,
                ]);
                $db->commit();
                return 'Expense voided and its journal entry reversed.';
            }

            if (!in_array($expense['status'], ['pending_approval', 'rejected'], true)
                || !empty($expense['journal_entry_id'])) {
                throw new InvalidArgumentException('This expense cannot be deleted in its current state.');
            }

            $delete = $db->prepare('DELETE FROM expenses WHERE id = ? AND branch_id = ?');
            $delete->execute([$expenseId, $branchId]);
            $delete->close();
            self::audit($db, $userId, $branchId, 'delete', $expenseId, [
                'expense_no' => (string) $expense['expense_no'],
                'status' => (string) $expense['status'],
                'amount' => (string) $expense['amount'],
            ], []);
            $db->commit();
            return 'Unposted expense deleted.';
        } catch (Throwable $exception) {
            self::rollback($db, $exception);
            throw $exception;
        }
    }

    private static function validatedInput(array $input): array
    {
        $categoryId = filter_var($input['expense_category_id'] ?? null, FILTER_VALIDATE_INT);
        $accountId = filter_var($input['financial_account_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$categoryId || !$accountId || $categoryId <= 0 || $accountId <= 0) {
            throw new InvalidArgumentException('Choose an active expense category and financial account.');
        }

        $amountCents = self::parseAmount($input['amount'] ?? null);
        $expenseDate = self::parseDate($input['expense_date'] ?? null);
        $payee = trim(self::text($input['payee'] ?? ''));
        $description = trim(self::text($input['description'] ?? ''));
        if (strlen($payee) > 120) {
            throw new InvalidArgumentException('The payee cannot exceed 120 characters.');
        }
        if ($description === '' || strlen($description) > 500) {
            throw new InvalidArgumentException('Enter an expense description up to 500 characters.');
        }

        return [
            'category_id' => $categoryId,
            'financial_account_id' => $accountId,
            'amount_cents' => $amountCents,
            'expense_date' => $expenseDate,
            'payee' => $payee === '' ? null : $payee,
            'description' => $description,
        ];
    }

    private static function branch(mysqli $db, int $branchId): array
    {
        $statement = $db->prepare("SELECT id, code FROM branches WHERE id = ? AND status = 'active' FOR UPDATE");
        $statement->execute([$branchId]);
        $branch = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($branch === null) {
            throw new InvalidArgumentException('The selected branch is no longer active.');
        }
        return $branch;
    }

    private static function category(mysqli $db, int $categoryId): array
    {
        $statement = $db->prepare(
            "SELECT ec.id, ec.name, ec.classification, ec.gl_account_id "
            . "FROM expense_categories ec JOIN gl_accounts ga ON ga.id = ec.gl_account_id "
            . "WHERE ec.id = ? AND ec.status = 'active' AND ga.status = 'active' "
            . "AND ga.is_postable = 1 FOR UPDATE"
        );
        $statement->execute([$categoryId]);
        $category = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($category === null) {
            throw new InvalidArgumentException('The selected expense category is no longer available.');
        }
        return $category;
    }

    private static function lockFinancialAccount(
        mysqli $db,
        int $accountId,
        int $branchId,
        bool $requireActive
    ): array {
        $statement = $db->prepare(
            'SELECT fa.id, fa.branch_id, fa.payment_method_id, fa.gl_account_id, fa.current_balance, fa.status, '
            . 'pm.status AS payment_method_status, ga.status AS gl_status, ga.is_postable '
            . 'FROM financial_accounts fa '
            . 'JOIN payment_methods pm ON pm.id = fa.payment_method_id '
            . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id '
            . 'WHERE fa.id = ? FOR UPDATE'
        );
        $statement->execute([$accountId]);
        $account = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (
            $account === null
            || ($account['branch_id'] !== null && (int) $account['branch_id'] !== $branchId)
        ) {
            throw new InvalidArgumentException('The selected financial account is not available to this branch.');
        }
        if (
            $requireActive
            && (
                $account['status'] !== 'active'
                || $account['payment_method_status'] !== 'active'
                || $account['gl_status'] !== 'active'
                || !(bool) $account['is_postable']
            )
        ) {
            throw new InvalidArgumentException(
                'Choose an active financial account with an active payment method and postable ledger account.'
            );
        }
        return $account;
    }

    private static function expenseForUpdate(mysqli $db, int $expenseId, int $branchId): array
    {
        $statement = $db->prepare(
            'SELECT id, expense_no, branch_id, expense_category_id, expense_date, amount, '
            . 'financial_account_id, payee, description, status, journal_entry_id '
            . 'FROM expenses WHERE id = ? AND branch_id = ? FOR UPDATE'
        );
        $statement->execute([$expenseId, $branchId]);
        $expense = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($expense === null) {
            throw new InvalidArgumentException('The expense was not found in the selected branch.');
        }
        return $expense;
    }

    private static function decreaseAccountBalance(mysqli $db, int $userId, int $accountId, string $amount): void
    {
        $statement = $db->prepare(
            'UPDATE financial_accounts SET current_balance = current_balance - ?, updated_by = ? '
            . 'WHERE id = ? AND current_balance >= ?'
        );
        $statement->execute([$amount, $userId, $accountId, $amount]);
        $affected = $statement->affected_rows;
        $statement->close();
        if ($affected !== 1) {
            throw new InvalidArgumentException('The selected account no longer has enough available balance.');
        }
    }

    private static function increaseAccountBalance(
        mysqli $db,
        int $userId,
        int $accountId,
        string $amount
    ): void {
        $statement = $db->prepare(
            'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
        );
        $statement->execute([$amount, $userId, $accountId]);
        $affected = $statement->affected_rows;
        $statement->close();
        if ($affected !== 1) {
            throw new RuntimeException('The financial account balance could not be restored.');
        }
    }

    private static function linkJournal(mysqli $db, int $expenseId, int $journalId, int $userId): void
    {
        $statement = $db->prepare('UPDATE expenses SET journal_entry_id = ?, updated_by = ? WHERE id = ?');
        $statement->execute([$journalId, $userId, $expenseId]);
        $statement->close();
    }

    private static function createJournal(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $userId,
        int $expenseId,
        string $expenseNo,
        int $financialAccountId,
        string $expenseDate,
        int $amountCents,
        int $expenseGlAccountId,
        int $financialGlAccountId
    ): int {
        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode);
        $description = 'Expense ' . $expenseNo;
        $total = self::decimal($amountCents);
        $entry = $db->prepare(
            "INSERT INTO journal_entries "
            . "(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) "
            . "VALUES (?, ?, ?, 'expense', ?, ?, ?, ?)"
        );
        $entry->execute([
            $entryNo,
            $branchId,
            $expenseDate,
            $expenseId,
            $description,
            $total,
            $userId,
        ]);
        $journalId = (int) $db->insert_id;
        $entry->close();

        $lines = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $zero = '0.00';
        $debit = $total;
        $credit = $total;
        $expenseMemo = 'Expense category';
        $lineNo = 1;
        $lines->execute([
            $journalId,
            $lineNo,
            $expenseGlAccountId,
            $branchId,
            null,
            $debit,
            $zero,
            $expenseMemo,
        ]);
        $lineNo = 2;
        $accountMemo = 'Expense payment';
        $lines->execute([
            $journalId,
            $lineNo,
            $financialGlAccountId,
            $branchId,
            $financialAccountId,
            $zero,
            $credit,
            $accountMemo,
        ]);
        $lines->close();

        return $journalId;
    }

    private static function reverseJournal(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $userId,
        int $journalId,
        int $expenseId,
        string $expenseNo
    ): int {
        $entryStatement = $db->prepare(
            'SELECT id, entry_no, source_type, source_id, status, total_amount FROM journal_entries '
            . 'WHERE id = ? AND branch_id = ? FOR UPDATE'
        );
        $entryStatement->execute([$journalId, $branchId]);
        $entry = $entryStatement->get_result()->fetch_assoc();
        $entryStatement->close();
        if (
            $entry === null
            || $entry['status'] !== 'posted'
            || $entry['source_type'] !== 'expense'
            || (int) $entry['source_id'] !== $expenseId
        ) {
            throw new InvalidArgumentException('The expense journal entry is not in a reversible state.');
        }

        $lineStatement = $db->prepare(
            'SELECT line_no, gl_account_id, branch_id, financial_account_id, customer_id, supplier_id, '
            . 'technician_id, debit, credit FROM journal_lines WHERE journal_entry_id = ? ORDER BY line_no FOR UPDATE'
        );
        $lineStatement->execute([$journalId]);
        $lines = $lineStatement->get_result()->fetch_all(MYSQLI_ASSOC);
        $lineStatement->close();
        if (!$lines) {
            throw new RuntimeException('The expense journal has no lines and cannot be reversed.');
        }
        $totalDebits = 0;
        $totalCredits = 0;
        foreach ($lines as $line) {
            $totalDebits += self::moneyCents((string) $line['debit']);
            $totalCredits += self::moneyCents((string) $line['credit']);
        }
        if (
            $totalDebits <= 0
            || $totalDebits !== $totalCredits
            || $totalDebits !== self::moneyCents((string) $entry['total_amount'])
        ) {
            throw new RuntimeException('The expense journal is not balanced and cannot be reversed.');
        }

        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode);
        $description = 'Reversal of expense ' . $expenseNo;
        $reversalEntry = $db->prepare(
            "INSERT INTO journal_entries "
            . "(entry_no, branch_id, entry_date, source_type, source_id, description, status, reversal_of_id, "
            . "total_amount, created_by) "
            . "VALUES (?, ?, CURRENT_DATE(), 'expense_reversal', ?, ?, 'posted', ?, ?, ?)"
        );
        $reversalEntry->execute([
            $entryNo,
            $branchId,
            $expenseId,
            $description,
            $journalId,
            $entry['total_amount'],
            $userId,
        ]);
        $reversalId = (int) $db->insert_id;
        $reversalEntry->close();

        $reversalLines = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, '
            . 'supplier_id, technician_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($lines as $line) {
            $lineNo = (int) $line['line_no'];
            $glAccountId = (int) $line['gl_account_id'];
            $lineBranchId = (int) $line['branch_id'];
            $financialAccountId = $line['financial_account_id'] === null
                ? null
                : (int) $line['financial_account_id'];
            $customerId = $line['customer_id'] === null ? null : (int) $line['customer_id'];
            $supplierId = $line['supplier_id'] === null ? null : (int) $line['supplier_id'];
            $technicianId = $line['technician_id'] === null ? null : (int) $line['technician_id'];
            $debit = (string) $line['credit'];
            $credit = (string) $line['debit'];
            $memo = 'Reversal of expense journal';
            $reversalLines->execute([
                $reversalId,
                $lineNo,
                $glAccountId,
                $lineBranchId,
                $financialAccountId,
                $customerId,
                $supplierId,
                $technicianId,
                $debit,
                $credit,
                $memo,
            ]);
        }
        $reversalLines->close();

        $markReversed = $db->prepare(
            "UPDATE journal_entries SET status = 'reversed' WHERE id = ? AND status = 'posted'"
        );
        $markReversed->execute([$journalId]);
        $affected = $markReversed->affected_rows;
        $markReversed->close();
        if ($affected !== 1) {
            throw new RuntimeException('The original expense journal could not be marked as reversed.');
        }

        return $reversalId;
    }

    private static function nextNumber(
        mysqli $db,
        int $branchId,
        string $documentType,
        string $prefix,
        string $branchCode
    ): string {
        $period = date('Ym');
        $insert = $db->prepare(
            'INSERT INTO document_sequences (branch_id, doc_type, period_key, last_number) '
            . 'VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $insert->execute([$branchId, $documentType, $period]);
        $insert->close();

        $select = $db->prepare(
            'SELECT id, last_number FROM document_sequences '
            . 'WHERE branch_id = ? AND doc_type = ? AND period_key = ? FOR UPDATE'
        );
        $select->execute([$branchId, $documentType, $period]);
        $sequence = $select->get_result()->fetch_assoc();
        $select->close();
        if ($sequence === null) {
            throw new RuntimeException('Unable to allocate an expense or journal number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $exists = $documentType === 'expense'
            ? $db->prepare('SELECT 1 FROM expenses WHERE branch_id = ? AND expense_no = ? LIMIT 1')
            : $db->prepare('SELECT 1 FROM journal_entries WHERE entry_no = ? LIMIT 1');
        $number = '';
        for ($attempt = 0; $attempt < 1000; $attempt++) {
            $number = $prefix . '-' . strtoupper($branchCode) . '-' . $period . '-'
                . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
            if ($documentType === 'expense') {
                $exists->execute([$branchId, $number]);
            } else {
                $exists->execute([$number]);
            }
            $existResult = $exists->get_result();
            $isUsed = $existResult->num_rows > 0;
            $existResult->free();
            if (!$isUsed) {
                break;
            }
            $next++;
        }
        $exists->close();
        if ($attempt === 1000) {
            throw new RuntimeException('Unable to allocate a unique expense or journal number.');
        }

        $sequenceId = (int) $sequence['id'];
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->execute([$next, $sequenceId]);
        $update->close();

        return $number;
    }

    private static function audit(
        mysqli $db,
        int $userId,
        int $branchId,
        string $action,
        int $expenseId,
        ?array $oldValues,
        array $newValues
    ): void {
        $oldJson = $oldValues === null
            ? null
            : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (($oldValues !== null && $oldJson === false) || $newJson === false) {
            throw new RuntimeException('The expense audit record could not be encoded.');
        }
        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $statement = $db->prepare(
            'INSERT INTO audit_logs '
            . '(user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . "VALUES (?, ?, ?, 'expense', ?, ?, ?, ?, ?)"
        );
        $statement->execute([
            $userId,
            $branchId,
            $action,
            $expenseId,
            $oldJson,
            $newJson,
            $ipAddress,
            $userAgent,
        ]);
        $statement->close();
    }

    private static function parseAmount(mixed $value): int
    {
        $value = trim(self::text($value));
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a positive amount with up to two decimal places.');
        }
        $parts = explode('.', $value, 2);
        $fraction = str_pad($parts[1] ?? '', 2, '0');
        $cents = ((int) $parts[0] * 100) + (int) $fraction;
        if ($cents <= 0) {
            throw new InvalidArgumentException('Expense amount must be greater than zero.');
        }
        return $cents;
    }

    private static function parseDate(mixed $value): string
    {
        $value = trim(self::text($value));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Enter a valid expense date.');
        }
        if ($date > new DateTimeImmutable('today')) {
            throw new InvalidArgumentException('Expense date cannot be in the future.');
        }
        return $value;
    }

    private static function moneyCents(string $value): int
    {
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $value, $matches)) {
            throw new RuntimeException('A financial balance contains an invalid amount.');
        }
        $cents = ((int) $matches[2] * 100) + (int) str_pad($matches[3] ?? '', 2, '0');
        return ($matches[1] ?? '') === '-' ? -$cents : $cents;
    }

    private static function decimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);
        return $sign . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('The expense form contains an invalid value.');
        }
        return (string) $value;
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

    private static function rollback(mysqli $db, Throwable $cause): void
    {
        try {
            $db->rollback();
        } catch (Throwable $rollbackException) {
            error_log('Expense transaction rollback failed: ' . $rollbackException->getMessage());
        }
        error_log('Expense operation failed: ' . $cause->getMessage());
    }
}
