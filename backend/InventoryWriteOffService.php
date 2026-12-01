<?php
declare(strict_types=1);

final class InventoryWriteOffService
{
    public static function newRequestUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    public static function create(mysqli $db, int $userId, int $branchId, array $input): array
    {
        $warehouseId = self::positiveInteger($input['warehouse_id'] ?? null, 'Select a warehouse.');
        $productId = self::positiveInteger($input['product_id'] ?? null, 'Select a product.');
        $quantityMilli = self::quantityMilli($input['quantity'] ?? null);
        $quantity = number_format($quantityMilli / 1000, 3, '.', '');
        $type = self::text($input['adjustment_type'] ?? '');
        $typeLabels = [
            'damaged' => 'Damaged',
            'expired' => 'Expired',
            'lost' => 'Lost',
            'other' => 'Other',
        ];
        if (!isset($typeLabels[$type])) {
            throw new InvalidArgumentException('Select a valid write-off reason.');
        }
        $reasonDetails = trim(self::text($input['reason'] ?? ''));
        if ($reasonDetails === '' || strlen($reasonDetails) > 220) {
            throw new InvalidArgumentException('Enter a write-off explanation up to 220 characters.');
        }
        $reason = $typeLabels[$type] . ': ' . $reasonDetails;
        $adjustmentType = $type === 'expired' ? 'damaged' : $type;
        $notes = trim(self::text($input['notes'] ?? ''));
        if (strlen($notes) > 500) {
            throw new InvalidArgumentException('Notes must be 500 characters or fewer.');
        }
        $notesValue = $notes === '' ? null : $notes;
        $requestUuid = self::text($input['request_uuid'] ?? '');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $requestUuid)) {
            throw new InvalidArgumentException('This form has expired. Reload it and try again.');
        }

        if ($branchId <= 0 || $userId <= 0) {
            throw new InvalidArgumentException('Select a valid branch and user.');
        }

        $db->begin_transaction();
        try {
            $existing = self::existingRequest($db, $requestUuid);
            if ($existing !== null) {
                $db->commit();
                return $existing;
            }

            $branchStatement = $db->prepare(
                "SELECT id, code FROM branches WHERE id = ? AND status = 'active' LIMIT 1"
            );
            $branchStatement->bind_param('i', $branchId);
            $branchStatement->execute();
            $branch = $branchStatement->get_result()->fetch_assoc();
            $branchStatement->close();
            if ($branch === null) {
                throw new InvalidArgumentException('The selected branch is unavailable.');
            }

            $warehouseStatement = $db->prepare(
                "SELECT id FROM warehouses WHERE id = ? AND branch_id = ? AND status = 'active' LIMIT 1 FOR UPDATE"
            );
            $warehouseStatement->bind_param('ii', $warehouseId, $branchId);
            $warehouseStatement->execute();
            $warehouse = $warehouseStatement->get_result()->fetch_assoc();
            $warehouseStatement->close();
            if ($warehouse === null) {
                throw new InvalidArgumentException('The selected warehouse does not belong to this branch.');
            }

            $balanceStatement = $db->prepare(
                "SELECT sb.qty_on_hand, sb.avg_cost, p.name, p.sku, p.item_condition, p.is_serialized, p.last_cost "
                . 'FROM stock_balances sb '
                . 'JOIN products p ON p.id = sb.product_id '
                . 'JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = sb.branch_id '
                . 'WHERE sb.branch_id = ? AND sb.warehouse_id = ? AND sb.product_id = ? '
                . "AND bp.is_active = 1 AND p.status = 'active' AND p.product_kind = 'stock' FOR UPDATE"
            );
            $balanceStatement->bind_param('iii', $branchId, $warehouseId, $productId);
            $balanceStatement->execute();
            $balance = $balanceStatement->get_result()->fetch_assoc();
            $balanceStatement->close();

            if ($balance === null) {
                throw new InvalidArgumentException('The selected product has no stock balance in this warehouse.');
            }
            if ((bool) $balance['is_serialized']) {
                throw new InvalidArgumentException('Serialized products require a unit-level write-off and cannot be processed here.');
            }
            if ((float) $balance['qty_on_hand'] < $quantityMilli / 1000) {
                throw new InvalidArgumentException('The write-off quantity exceeds available stock.');
            }

            $unitCost = (float) $balance['avg_cost'];
            if ($unitCost <= 0) {
                $unitCost = (float) $balance['last_cost'];
            }
            $unroundedValue = $unitCost * ($quantityMilli / 1000);
            if (!is_finite($unroundedValue) || $unroundedValue > 99999999999999.99) {
                throw new InvalidArgumentException('The write-off value exceeds the supported accounting range.');
            }
            $valueCents = (int) round($unroundedValue * 100);
            $value = number_format($valueCents / 100, 2, '.', '');
            $valueChange = number_format(-$valueCents / 100, 2, '.', '');
            $branchCode = (string) $branch['code'];
            $adjustmentNo = self::nextNumber($db, $branchId, 'stock_adjustment', 'WO', $branchCode, date('Ymd'));

            $adjustmentStatement = $db->prepare(
                'INSERT INTO stock_adjustments '
                . '(adjustment_no, branch_id, warehouse_id, adjustment_date, adjustment_type, reason, status, '
                . 'total_value_change, notes, created_by, updated_by, request_uuid) '
                . "VALUES (?, ?, ?, CURRENT_DATE(), ?, ?, 'posted', ?, ?, ?, ?, ?)"
            );
            $adjustmentStatement->bind_param(
                'siissssiis',
                $adjustmentNo,
                $branchId,
                $warehouseId,
                $adjustmentType,
                $reason,
                $valueChange,
                $notesValue,
                $userId,
                $userId,
                $requestUuid
            );
            $adjustmentStatement->execute();
            $adjustmentId = (int) $db->insert_id;
            $adjustmentStatement->close();

            $negativeQuantity = '-' . $quantity;
            $unitCostValue = number_format($unitCost, 4, '.', '');
            $itemStatement = $db->prepare(
                'INSERT INTO stock_adjustment_items (adjustment_id, product_id, qty_change, unit_cost, reason) '
                . 'VALUES (?, ?, ?, ?, ?)'
            );
            $itemStatement->bind_param(
                'iisss',
                $adjustmentId,
                $productId,
                $negativeQuantity,
                $unitCostValue,
                $reason
            );
            $itemStatement->execute();
            $itemId = (int) $db->insert_id;
            $itemStatement->close();

            $balanceAfterMilli = (int) round((float) $balance['qty_on_hand'] * 1000) - $quantityMilli;
            $balanceAfter = number_format($balanceAfterMilli / 1000, 3, '.', '');
            $updateBalance = $db->prepare(
                'UPDATE stock_balances SET qty_on_hand = ?, last_movement_at = NOW() '
                . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? AND qty_on_hand >= ?'
            );
            $updateBalance->bind_param(
                'siiis',
                $balanceAfter,
                $branchId,
                $warehouseId,
                $productId,
                $quantity
            );
            $updateBalance->execute();
            if ($updateBalance->affected_rows !== 1) {
                $updateBalance->close();
                throw new RuntimeException('Stock changed while the write-off was being processed. Try again.');
            }
            $updateBalance->close();

            $movementNotes = substr('Write-off ' . $adjustmentNo . ': ' . $reason, 0, 255);
            $movementStatement = $db->prepare(
                'INSERT INTO stock_movements '
                . '(branch_id, warehouse_id, product_id, movement_type, qty_change, unit_cost, balance_after, '
                . 'ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
                . "VALUES (?, ?, ?, 'write_off', ?, ?, ?, 'stock_adjustment', ?, ?, CURRENT_DATE(), ?, ?)"
            );
            $movementStatement->bind_param(
                'iiisssiisi',
                $branchId,
                $warehouseId,
                $productId,
                $negativeQuantity,
                $unitCostValue,
                $balanceAfter,
                $adjustmentId,
                $itemId,
                $movementNotes,
                $userId
            );
            $movementStatement->execute();
            $movementStatement->close();

            $journalId = null;
            if ($valueCents > 0) {
                $inventoryAccountCode = in_array($balance['item_condition'], ['used', 'trade_in'], true)
                    ? '1210'
                    : '1200';
                $journalId = self::postWriteOffJournal(
                    $db,
                    $branchId,
                    $branchCode,
                    $userId,
                    $adjustmentId,
                    $adjustmentNo,
                    (string) $balance['name'],
                    $inventoryAccountCode,
                    $value
                );
            }

            self::audit($db, $userId, $branchId, $adjustmentId, [
                'adjustment_no' => $adjustmentNo,
                'product_id' => $productId,
                'product_name' => (string) $balance['name'],
                'sku' => (string) $balance['sku'],
                'quantity_written_off' => $quantity,
                'quantity_after' => $balanceAfter,
                'unit_cost' => $unitCostValue,
                'value' => $value,
                'adjustment_type' => $adjustmentType,
                'reason' => $reason,
                'journal_entry_id' => $journalId,
            ]);

            $db->commit();
            return [
                'id' => $adjustmentId,
                'adjustment_no' => $adjustmentNo,
                'quantity' => $quantity,
                'value' => $value,
            ];
        } catch (mysqli_sql_exception $exception) {
            $db->rollback();
            if ($exception->getCode() === 1062) {
                $existing = self::existingRequest($db, $requestUuid);
                if ($existing !== null) {
                    return $existing;
                }
            }
            throw $exception;
        } catch (Throwable $exception) {
            $db->rollback();
            throw $exception;
        }
    }

    private static function postWriteOffJournal(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $userId,
        int $adjustmentId,
        string $adjustmentNo,
        string $productName,
        string $inventoryAccountCode,
        string $value
    ): int {
        $accounts = [];
        $accountStatement = $db->prepare(
            "SELECT id, code FROM gl_accounts WHERE code IN ('6099', ?) AND status = 'active' AND is_postable = 1"
        );
        $accountStatement->bind_param('s', $inventoryAccountCode);
        $accountStatement->execute();
        foreach ($accountStatement->get_result()->fetch_all(MYSQLI_ASSOC) as $account) {
            $accounts[(string) $account['code']] = (int) $account['id'];
        }
        $accountStatement->close();
        if (!isset($accounts['6099'], $accounts[$inventoryAccountCode])) {
            throw new RuntimeException('The required write-off or inventory ledger account is not configured.');
        }

        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode, date('Ymd'));
        $description = substr('Inventory write-off ' . $adjustmentNo . ' - ' . $productName, 0, 255);
        $sourceType = 'stock_adjustment';
        $entryStatement = $db->prepare(
            'INSERT INTO journal_entries '
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) '
            . 'VALUES (?, ?, CURRENT_DATE(), ?, ?, ?, ?, ?)'
        );
        $entryStatement->bind_param(
            'sisissi',
            $entryNo,
            $branchId,
            $sourceType,
            $adjustmentId,
            $description,
            $value,
            $userId
        );
        $entryStatement->execute();
        $journalId = (int) $db->insert_id;
        $entryStatement->close();

        $lineStatement = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, supplier_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $financialAccountId = null;
        $supplierId = null;
        $zero = '0.00';
        $debit = $value;
        $credit = $zero;
        $memo = 'Inventory write-off expense';
        $lineNumber = 1;
        $expenseAccountId = $accounts['6099'];
        $lineStatement->bind_param(
            'iiiiiidds',
            $journalId,
            $lineNumber,
            $expenseAccountId,
            $branchId,
            $financialAccountId,
            $supplierId,
            $debit,
            $credit,
            $memo
        );
        $lineStatement->execute();

        $lineNumber = 2;
        $inventoryAccountId = $accounts[$inventoryAccountCode];
        $debit = $zero;
        $credit = $value;
        $memo = 'Inventory asset reduction';
        $lineStatement->bind_param(
            'iiiiiidds',
            $journalId,
            $lineNumber,
            $inventoryAccountId,
            $branchId,
            $financialAccountId,
            $supplierId,
            $debit,
            $credit,
            $memo
        );
        $lineStatement->execute();
        $lineStatement->close();

        return $journalId;
    }

    private static function nextNumber(
        mysqli $db,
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
        $insert->bind_param('iss', $branchId, $documentType, $period);
        $insert->execute();
        $insert->close();

        $select = $db->prepare(
            'SELECT id, last_number FROM document_sequences '
            . 'WHERE branch_id = ? AND doc_type = ? AND period_key = ? FOR UPDATE'
        );
        $select->bind_param('iss', $branchId, $documentType, $period);
        $select->execute();
        $sequence = $select->get_result()->fetch_assoc();
        $select->close();
        if ($sequence === null) {
            throw new RuntimeException('Unable to allocate an inventory document number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $sequenceId = (int) $sequence['id'];
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->bind_param('ii', $next, $sequenceId);
        $update->execute();
        $update->close();

        return $prefix . '-' . strtoupper($branchCode) . '-' . $period . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function existingRequest(mysqli $db, string $requestUuid): ?array
    {
        $statement = $db->prepare(
            'SELECT id, adjustment_no, total_value_change FROM stock_adjustments WHERE request_uuid = ? LIMIT 1'
        );
        $statement->bind_param('s', $requestUuid);
        $statement->execute();
        $existing = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($existing === null) {
            return null;
        }

        return [
            'id' => (int) $existing['id'],
            'adjustment_no' => (string) $existing['adjustment_no'],
            'quantity' => null,
            'value' => number_format(abs((float) $existing['total_value_change']), 2, '.', ''),
        ];
    }

    private static function audit(mysqli $db, int $userId, int $branchId, int $adjustmentId, array $newValues): void
    {
        $action = 'create';
        $entityType = 'stock_adjustment';
        $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($newJson === false) {
            throw new RuntimeException('Unable to encode the inventory audit record.');
        }
        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $statement = $db->prepare(
            'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, new_values, ip_address, user_agent) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->bind_param(
            'iississs',
            $userId,
            $branchId,
            $action,
            $entityType,
            $adjustmentId,
            $newJson,
            $ipAddress,
            $userAgent
        );
        $statement->execute();
        $statement->close();
    }

    private static function quantityMilli(mixed $value): int
    {
        $value = trim(self::text($value));
        if (!preg_match('/^(\d{1,11})(?:\.(\d{1,3}))?$/', $value, $matches)) {
            throw new InvalidArgumentException('Enter a positive quantity with up to three decimal places.');
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 3, '0');
        $quantityMilli = $whole * 1000 + $fraction;
        if ($quantityMilli <= 0) {
            throw new InvalidArgumentException('Write-off quantity must be greater than zero.');
        }

        return $quantityMilli;
    }

    private static function positiveInteger(mixed $value, string $errorMessage): int
    {
        $value = self::text($value);
        if (!ctype_digit($value) || (int) $value <= 0) {
            throw new InvalidArgumentException($errorMessage);
        }

        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        return (string) $value;
    }
}
