<?php
declare(strict_types=1);

final class PurchaseReturnService
{
    public static function create(PDO $db, int $userId, int $branchId, array $input): array
    {
        if ($userId <= 0 || $branchId <= 0) {
            throw new InvalidArgumentException('Select a valid user and branch.');
        }

        $returnDate = self::date($input['return_date'] ?? date('Y-m-d'));
        $supplierName = trim(self::text($input['supplier'] ?? ''));
        $reason = trim(self::text($input['reason'] ?? ''));
        if (strlen($reason) > 255) {
            throw new InvalidArgumentException('The return reason must be 255 characters or fewer.');
        }
        if ($reason === '') {
            $reason = 'Purchase return';
        }

        $settlementMethod = trim(self::text($input['refund_method'] ?? ''));
        $settlement = match ($settlementMethod) {
            'Cash Refund' => 'cash_refund',
            'Deduct from Supplier Balance (Reduce Payable)',
            'Credit Note / Account Balance',
            'Deduct Balance' => 'supplier_credit',
            default => throw new InvalidArgumentException('Choose a valid refund or reconciliation method.'),
        };

        $purchaseId = self::positiveInteger($input['purchase_id'] ?? null, false);
        $submittedItems = self::decodeItems($input['return_items_json'] ?? null);
        if ($supplierName === '') {
            throw new InvalidArgumentException('Choose an active supplier.');
        }

        $db->beginTransaction();
        try {
            $branchQuery = $db->prepare(
                "SELECT id, code FROM branches WHERE id = ? AND status = 'active' LIMIT 1 FOR UPDATE"
            );
            $branchQuery->execute([$branchId]);
            $branch = $branchQuery->fetch(PDO::FETCH_ASSOC);
            if ($branch === false) {
                throw new InvalidArgumentException('The selected branch is unavailable.');
            }

            $purchase = null;
            if ($purchaseId > 0) {
                $purchaseQuery = $db->prepare(
                    "SELECT p.id, p.branch_id, p.warehouse_id, p.supplier_id, p.liability_term, "
                    . 's.name AS supplier_name FROM purchases p '
                    . 'JOIN suppliers s ON s.id = p.supplier_id '
                    . "WHERE p.id = ? AND p.branch_id = ? AND p.status = 'received' LIMIT 1 FOR UPDATE"
                );
                $purchaseQuery->execute([$purchaseId, $branchId]);
                $purchase = $purchaseQuery->fetch(PDO::FETCH_ASSOC);
                if ($purchase === false) {
                    throw new InvalidArgumentException('The selected purchase is not available in this branch.');
                }
                $supplierName = (string) $purchase['supplier_name'];
            }

            $supplierQuery = $db->prepare(
                "SELECT id, current_balance, default_liability_term FROM suppliers "
                . "WHERE name = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1 FOR UPDATE"
            );
            $supplierQuery->execute([$supplierName]);
            $supplier = $supplierQuery->fetch(PDO::FETCH_ASSOC);
            if ($supplier === false) {
                throw new InvalidArgumentException('Choose an active, registered supplier.');
            }

            if ($purchase !== null && (int) $purchase['supplier_id'] !== (int) $supplier['id']) {
                throw new InvalidArgumentException('The selected purchase does not belong to this supplier.');
            }

            if ($purchase !== null) {
                $warehouseId = (int) $purchase['warehouse_id'];
                $liabilityTerm = (string) $purchase['liability_term'];
            } else {
                $warehouseQuery = $db->prepare(
                    "SELECT id FROM warehouses WHERE branch_id = ? AND status = 'active' "
                    . 'ORDER BY is_default DESC, id LIMIT 1 FOR UPDATE'
                );
                $warehouseQuery->execute([$branchId]);
                $warehouseId = (int) $warehouseQuery->fetchColumn();
                $liabilityTerm = (string) $supplier['default_liability_term'];
            }
            if ($warehouseId <= 0) {
                throw new InvalidArgumentException('No active warehouse is configured for this branch.');
            }
            $warehouseQuery = $db->prepare(
                "SELECT id FROM warehouses WHERE id = ? AND branch_id = ? AND status = 'active' LIMIT 1 FOR UPDATE"
            );
            $warehouseQuery->execute([$warehouseId, $branchId]);
            if ($warehouseQuery->fetchColumn() === false) {
                throw new InvalidArgumentException('The selected warehouse does not belong to this branch.');
            }

            $resolvedItems = self::resolveProducts($db, $submittedItems, $branchId);
            $totalCents = 0;
            foreach ($resolvedItems as &$item) {
                $balanceQuery = $db->prepare(
                    'SELECT qty_on_hand, avg_cost FROM stock_balances '
                    . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? LIMIT 1 FOR UPDATE'
                );
                $balanceQuery->execute([$branchId, $warehouseId, $item['product_id']]);
                $balance = $balanceQuery->fetch(PDO::FETCH_ASSOC);
                if ($balance === false) {
                    throw new InvalidArgumentException(
                        'There is no stock balance for ' . $item['name'] . ' in the selected warehouse.'
                    );
                }
                if ((float) $balance['qty_on_hand'] < $item['quantity']) {
                    throw new InvalidArgumentException(
                        'The return quantity for ' . $item['name'] . ' exceeds available warehouse stock.'
                    );
                }

                $item['stock_before'] = (float) $balance['qty_on_hand'];
                $item['stock_after'] = $item['stock_before'] - $item['quantity'];
                $item['stock_unit_cost'] = (float) $balance['avg_cost'];

                if ($purchase !== null) {
                    $item['allocations'] = self::allocatePurchaseItems(
                        $db,
                        $purchaseId,
                        $item['product_id'],
                        $item['quantity'],
                        $item['name']
                    );
                } else {
                    $cost = $item['stock_unit_cost'] > 0
                        ? $item['stock_unit_cost']
                        : (float) $item['last_cost'];
                    if ($cost <= 0) {
                        throw new InvalidArgumentException(
                            'A reliable inventory cost is unavailable for ' . $item['name'] . '.'
                        );
                    }
                    $item['allocations'] = [[
                        'purchase_item_id' => null,
                        'quantity' => $item['quantity'],
                        'unit_cost' => $cost,
                    ]];
                }

                $item['line_cents'] = 0;
                foreach ($item['allocations'] as &$allocation) {
                    $allocation['line_cents'] = (int) round(
                        $allocation['unit_cost'] * $allocation['quantity'] * 100
                    );
                    if ($allocation['line_cents'] <= 0) {
                        throw new InvalidArgumentException(
                            'A valid return value could not be calculated for ' . $item['name'] . '.'
                        );
                    }
                    $item['line_cents'] += $allocation['line_cents'];
                }
                unset($allocation);
                $totalCents += $item['line_cents'];
                if ($totalCents > 99999999999999) {
                    throw new InvalidArgumentException('The return exceeds the supported accounting amount.');
                }
            }
            unset($item);

            if ($totalCents <= 0) {
                throw new InvalidArgumentException('The purchase return total must be greater than zero.');
            }

            $cashAccount = null;
            if ($settlement === 'cash_refund') {
                $cashAccountQuery = $db->prepare(
                    "SELECT fa.id, fa.payment_method_id, fa.gl_account_id, fa.current_balance, ga.code AS gl_code "
                    . 'FROM financial_accounts fa '
                    . 'JOIN payment_methods pm ON pm.id = fa.payment_method_id '
                    . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id '
                    . "WHERE fa.branch_id = ? AND fa.is_main = 1 AND fa.status = 'active' "
                    . "AND pm.code = 'cash' AND pm.status = 'active' LIMIT 1 FOR UPDATE"
                );
                $cashAccountQuery->execute([$branchId]);
                $cashAccount = $cashAccountQuery->fetch(PDO::FETCH_ASSOC);
                if ($cashAccount === false) {
                    throw new InvalidArgumentException(
                        'No active main cash account is configured for this branch; select supplier credit instead.'
                    );
                }
            }

            $returnNo = self::nextNumber(
                $db,
                $branchId,
                'purchase_return',
                'PR',
                (string) $branch['code'],
                substr($returnDate, 0, 4) . substr($returnDate, 5, 2)
            );
            $requestUuid = self::uuid();
            $totalAmount = self::decimal($totalCents);
            $refundReceived = $settlement === 'cash_refund' ? $totalAmount : '0.00';
            $supplierId = (int) $supplier['id'];
            $approvedBy = $userId;
            $insertReturn = $db->prepare(
                'INSERT INTO purchase_returns '
                . '(return_no, branch_id, warehouse_id, supplier_id, purchase_id, return_date, settlement, '
                . 'total_amount, refund_received, reason, status, approved_by, approved_at, created_by, updated_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?, NOW(), ?, ?, ?)"
            );
            $insertReturn->execute([
                $returnNo,
                $branchId,
                $warehouseId,
                $supplierId,
                $purchaseId > 0 ? $purchaseId : null,
                $returnDate,
                $settlement,
                $totalAmount,
                $refundReceived,
                $reason,
                $approvedBy,
                $userId,
                $userId,
                $requestUuid,
            ]);
            $returnId = (int) $db->lastInsertId();

            $insertItem = $db->prepare(
                'INSERT INTO purchase_return_items '
                . '(return_id, purchase_item_id, product_id, qty, unit_cost, line_total) '
                . 'VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insertMovement = $db->prepare(
                'INSERT INTO stock_movements '
                . '(branch_id, warehouse_id, product_id, movement_type, qty_change, unit_cost, balance_after, '
                . 'ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
                . "VALUES (?, ?, ?, 'purchase_return_out', ?, ?, ?, 'purchase_return', ?, ?, ?, ?, ?)"
            );
            $inventoryCredits = [];
            foreach ($resolvedItems as $item) {
                $quantityLeft = (float) $item['quantity'];
                $newQuantity = number_format($item['stock_after'], 3, '.', '');
                $movementBalance = (float) $item['stock_before'];
                $updateBalance = $db->prepare(
                    'UPDATE stock_balances SET qty_on_hand = ?, last_movement_at = NOW() '
                    . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? AND qty_on_hand >= ?'
                );
                $updateBalance->execute([
                    $newQuantity,
                    $branchId,
                    $warehouseId,
                    $item['product_id'],
                    number_format($item['quantity'], 3, '.', ''),
                ]);
                if ($updateBalance->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Stock changed while returning ' . $item['name'] . '. Reload the page and try again.'
                    );
                }

                foreach ($item['allocations'] as $allocation) {
                    $quantity = (float) $allocation['quantity'];
                    $quantityLeft -= $quantity;
                    $movementBalance -= $quantity;
                    $unitCost = number_format((float) $allocation['unit_cost'], 4, '.', '');
                    $lineTotal = self::decimal((int) $allocation['line_cents']);
                    $purchaseItemId = $allocation['purchase_item_id'];
                    $insertItem->execute([
                        $returnId,
                        $purchaseItemId,
                        $item['product_id'],
                        number_format($quantity, 3, '.', ''),
                        $unitCost,
                        $lineTotal,
                    ]);
                    $returnItemId = (int) $db->lastInsertId();

                    if ($purchaseItemId !== null) {
                        $updatePurchaseItem = $db->prepare(
                            'UPDATE purchase_items SET returned_qty = returned_qty + ? '
                            . 'WHERE id = ? AND purchase_id = ?'
                        );
                        $updatePurchaseItem->execute([
                            number_format($quantity, 3, '.', ''),
                            $purchaseItemId,
                            $purchaseId,
                        ]);
                    }

                    $inventoryAccountCode = in_array($item['item_condition'], ['used', 'trade_in'], true)
                        ? '1210'
                        : '1200';
                    $inventoryCredits[$inventoryAccountCode] =
                        ($inventoryCredits[$inventoryAccountCode] ?? 0) + (int) $allocation['line_cents'];

                    $movementNotes = substr('Purchase return ' . $returnNo . ': ' . $reason, 0, 255);
                    $insertMovement->execute([
                        $branchId,
                        $warehouseId,
                        $item['product_id'],
                        number_format(-$quantity, 3, '.', ''),
                        $unitCost,
                        number_format($movementBalance, 3, '.', ''),
                        $returnId,
                        $returnItemId,
                        $returnDate,
                        $movementNotes,
                        $userId,
                    ]);
                }
                if (abs($quantityLeft) > 0.0001) {
                    throw new RuntimeException('Return quantities could not be reconciled for ' . $item['name'] . '.');
                }
            }

            if ($settlement === 'supplier_credit') {
                $supplierBalanceChange = self::decimal(-$totalCents);
                $updateSupplier = $db->prepare(
                    'UPDATE suppliers SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
                );
                $updateSupplier->execute([$supplierBalanceChange, $userId, $supplierId]);

                if ($purchase !== null) {
                    $purchaseBalanceQuery = $db->prepare(
                        'SELECT balance_amount, paid_amount FROM purchases WHERE id = ? AND branch_id = ? FOR UPDATE'
                    );
                    $purchaseBalanceQuery->execute([$purchaseId, $branchId]);
                    $purchaseBalance = $purchaseBalanceQuery->fetch(PDO::FETCH_ASSOC);
                    $balanceBeforeCents = (int) round((float) $purchaseBalance['balance_amount'] * 100);
                    $balanceAfterCents = max(0, $balanceBeforeCents - $totalCents);
                    $paidCents = (int) round((float) $purchaseBalance['paid_amount'] * 100);
                    $paymentStatus = $balanceAfterCents === 0
                        ? 'paid'
                        : ($paidCents > 0 ? 'partial' : 'unpaid');
                    $updatePurchase = $db->prepare(
                        'UPDATE purchases SET balance_amount = ?, payment_status = ?, updated_by = ? '
                        . 'WHERE id = ? AND branch_id = ?'
                    );
                    $updatePurchase->execute([
                        self::decimal($balanceAfterCents),
                        $paymentStatus,
                        $userId,
                        $purchaseId,
                        $branchId,
                    ]);
                }
            }

            $journalId = self::postJournal(
                $db,
                $branchId,
                (string) $branch['code'],
                $userId,
                $returnId,
                $returnNo,
                $returnDate,
                $settlement,
                $supplierId,
                $liabilityTerm,
                $cashAccount,
                $inventoryCredits,
                $totalCents
            );

            $linkJournal = $db->prepare(
                'UPDATE purchase_returns SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
            );
            $linkJournal->execute([$journalId, $userId, $returnId]);

            if ($settlement === 'cash_refund' && $cashAccount !== null) {
                $accountUpdate = $db->prepare(
                    'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? '
                    . 'WHERE id = ?'
                );
                $accountUpdate->execute([$totalAmount, $userId, (int) $cashAccount['id']]);
                $paymentNo = self::nextNumber(
                    $db,
                    $branchId,
                    'supplier_payment',
                    'SPAY',
                    (string) $branch['code'],
                    substr($returnDate, 0, 4) . substr($returnDate, 5, 2)
                );
                $balance = (string) $supplier['current_balance'];
                $insertPayment = $db->prepare(
                    'INSERT INTO supplier_payments '
                    . '(payment_no, branch_id, supplier_id, payment_date, purpose, purchase_return_id, '
                    . 'payment_method_id, financial_account_id, amount, previous_balance, balance_after, '
                    . 'liability_term, notes, journal_entry_id, created_by, updated_by, request_uuid) '
                    . "VALUES (?, ?, ?, ?, 'refund_received', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $insertPayment->execute([
                    $paymentNo,
                    $branchId,
                    $supplierId,
                    $returnDate,
                    $returnId,
                    (int) $cashAccount['payment_method_id'],
                    (int) $cashAccount['id'],
                    $totalAmount,
                    $balance,
                    $balance,
                    $liabilityTerm,
                    'Cash refund for purchase return ' . $returnNo,
                    $journalId,
                    $userId,
                    $userId,
                    self::uuid(),
                ]);
            }

            self::audit($db, $userId, $branchId, $returnId, [
                'return_no' => $returnNo,
                'supplier_id' => $supplierId,
                'purchase_id' => $purchaseId > 0 ? $purchaseId : null,
                'warehouse_id' => $warehouseId,
                'settlement' => $settlement,
                'total_amount' => $totalAmount,
                'refund_received' => $refundReceived,
                'journal_entry_id' => $journalId,
            ]);

            $db->commit();
            return [
                'return_id' => $returnId,
                'return_no' => $returnNo,
                'item_count' => count($resolvedItems),
                'total_amount' => $totalAmount,
            ];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private static function decodeItems(mixed $value): array
    {
        $json = self::text($value);
        if ($json === '' || strlen($json) > 500000) {
            throw new InvalidArgumentException('Add one or more valid return items.');
        }
        try {
            $items = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The return items could not be read. Rebuild the item list.');
        }
        if (!is_array($items) || count($items) < 1 || count($items) > 100) {
            throw new InvalidArgumentException('Add between 1 and 100 products to the return.');
        }

        return $items;
    }

    private static function resolveProducts(PDO $db, array $submittedItems, int $branchId): array
    {
        $itemsByProduct = [];
        $productQuery = $db->prepare(
            "SELECT p.id, p.name, p.item_condition, p.is_serialized, p.last_cost "
            . 'FROM products p JOIN branch_products bp ON bp.product_id = p.id '
            . "WHERE p.name = ? AND p.status = 'active' AND p.product_kind = 'stock' "
            . 'AND bp.branch_id = ? AND bp.is_active = 1 LIMIT 2 FOR UPDATE'
        );

        foreach ($submittedItems as $submitted) {
            if (!is_array($submitted)) {
                throw new InvalidArgumentException('A return item is malformed.');
            }
            $name = trim(self::text($submitted['name'] ?? ''));
            $quantity = self::positiveInteger($submitted['qty'] ?? null, true);
            if ($name === '' || strlen($name) > 200) {
                throw new InvalidArgumentException('Each return item needs a valid product name.');
            }

            $productQuery->execute([$name, $branchId]);
            $matches = $productQuery->fetchAll(PDO::FETCH_ASSOC);
            if (count($matches) !== 1) {
                throw new InvalidArgumentException(
                    count($matches) === 0
                        ? 'The product ' . $name . ' is not active in this branch.'
                        : 'The product name ' . $name . ' is ambiguous. Select the correct product.'
                );
            }
            $product = $matches[0];
            if ((bool) $product['is_serialized']) {
                throw new InvalidArgumentException(
                    'Serialized products require unit-level serial selection and cannot be returned from this form.'
                );
            }

            $productId = (int) $product['id'];
            if (!isset($itemsByProduct[$productId])) {
                $itemsByProduct[$productId] = [
                    'product_id' => $productId,
                    'name' => (string) $product['name'],
                    'item_condition' => (string) $product['item_condition'],
                    'last_cost' => (float) $product['last_cost'],
                    'quantity' => 0,
                ];
            }
            $itemsByProduct[$productId]['quantity'] += $quantity;
            if ($itemsByProduct[$productId]['quantity'] > 1000000) {
                throw new InvalidArgumentException('The return quantity exceeds the supported limit.');
            }
        }

        ksort($itemsByProduct, SORT_NUMERIC);
        return array_values($itemsByProduct);
    }

    private static function allocatePurchaseItems(
        PDO $db,
        int $purchaseId,
        int $productId,
        int $quantity,
        string $productName
    ): array {
        $statement = $db->prepare(
            'SELECT id, qty, returned_qty, unit_cost, additional_cost_per_unit FROM purchase_items '
            . 'WHERE purchase_id = ? AND product_id = ? AND returned_qty < qty ORDER BY id FOR UPDATE'
        );
        $statement->execute([$purchaseId, $productId]);
        $purchaseItems = $statement->fetchAll(PDO::FETCH_ASSOC);
        $quantityLeft = $quantity;
        $allocations = [];
        foreach ($purchaseItems as $purchaseItem) {
            $available = (float) $purchaseItem['qty'] - (float) $purchaseItem['returned_qty'];
            $allocated = min($available, $quantityLeft);
            if ($allocated <= 0) {
                continue;
            }
            $allocations[] = [
                'purchase_item_id' => (int) $purchaseItem['id'],
                'quantity' => $allocated,
                'unit_cost' => (float) $purchaseItem['unit_cost']
                    + (float) $purchaseItem['additional_cost_per_unit'],
            ];
            $quantityLeft -= $allocated;
            if ($quantityLeft <= 0.0001) {
                break;
            }
        }
        if ($quantityLeft > 0.0001) {
            throw new InvalidArgumentException(
                'The return quantity for ' . $productName . ' exceeds the unreturned quantity on this purchase.'
            );
        }

        return $allocations;
    }

    private static function postJournal(
        PDO $db,
        int $branchId,
        string $branchCode,
        int $userId,
        int $returnId,
        string $returnNo,
        string $returnDate,
        string $settlement,
        int $supplierId,
        string $liabilityTerm,
        ?array $cashAccount,
        array $inventoryCredits,
        int $totalCents
    ): int {
        $accountCodes = array_keys($inventoryCredits);
        if ($settlement === 'supplier_credit') {
            $accountCodes[] = $liabilityTerm === 'long_term' ? '2020' : '2010';
        } else {
            if ($cashAccount === null) {
                throw new RuntimeException('The cash refund account was not resolved.');
            }
            $accountCodes[] = (string) $cashAccount['gl_code'];
        }

        $placeholders = implode(',', array_fill(0, count($accountCodes), '?'));
        $accountQuery = $db->prepare(
            "SELECT id, code FROM gl_accounts WHERE code IN ($placeholders) "
            . "AND status = 'active' AND is_postable = 1"
        );
        $accountQuery->execute($accountCodes);
        $accounts = [];
        foreach ($accountQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
            $accounts[(string) $account['code']] = (int) $account['id'];
        }
        foreach ($accountCodes as $code) {
            if (!isset($accounts[$code])) {
                throw new RuntimeException('Required purchase-return ledger account ' . $code . ' is not configured.');
            }
        }

        $entryNo = self::nextNumber(
            $db,
            $branchId,
            'journal',
            'JE',
            $branchCode,
            str_replace('-', '', $returnDate)
        );
        $totalAmount = self::decimal($totalCents);
        $description = 'Purchase return ' . $returnNo;
        $entry = $db->prepare(
            'INSERT INTO journal_entries '
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) '
            . "VALUES (?, ?, ?, 'purchase_return', ?, ?, ?, ?)"
        );
        $entry->execute([
            $entryNo,
            $branchId,
            $returnDate,
            $returnId,
            $description,
            $totalAmount,
            $userId,
        ]);
        $journalId = (int) $db->lastInsertId();

        $line = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, supplier_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $lineNo = 1;
        $zero = '0.00';
        $debit = $totalAmount;
        $credit = $zero;
        $financialAccountId = $settlement === 'cash_refund' ? (int) $cashAccount['id'] : null;
        $debitCode = $settlement === 'cash_refund'
            ? (string) $cashAccount['gl_code']
            : ($liabilityTerm === 'long_term' ? '2020' : '2010');
        $memo = $settlement === 'cash_refund' ? 'Cash refund received from supplier' : 'Supplier credit for returned goods';
        $line->execute([
            $journalId,
            $lineNo,
            $accounts[$debitCode],
            $branchId,
            $financialAccountId,
            $supplierId,
            $debit,
            $credit,
            $memo,
        ]);

        $lineNo++;
        foreach ($inventoryCredits as $code => $amountCents) {
            $line->execute([
                $journalId,
                $lineNo++,
                $accounts[$code],
                $branchId,
                null,
                null,
                $zero,
                self::decimal($amountCents),
                'Inventory returned to supplier',
            ]);
        }
        $line->closeCursor();

        return $journalId;
    }

    private static function nextNumber(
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
            throw new RuntimeException('Unable to allocate a purchase-return document number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->execute([$next, (int) $sequence['id']]);

        return $prefix . '-' . strtoupper($branchCode) . '-' . str_replace('-', '', $period)
            . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function audit(PDO $db, int $userId, int $branchId, int $returnId, array $values): void
    {
        $newValues = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($newValues === false) {
            throw new RuntimeException('Unable to encode the purchase-return audit record.');
        }
        $statement = $db->prepare(
            'INSERT INTO audit_logs '
            . '(user_id, branch_id, action, entity_type, entity_id, new_values, ip_address, user_agent) '
            . 'VALUES (?, ?, \'create\', \'purchase_return\', ?, ?, ?, ?)'
        );
        $statement->execute([
            $userId,
            $branchId,
            $returnId,
            $newValues,
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
    }

    private static function date(mixed $value): string
    {
        $value = trim(self::text($value));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || $date->format('Y-m-d') !== $value
            || $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
        ) {
            throw new InvalidArgumentException('Enter a valid return date.');
        }

        return $value;
    }

    private static function positiveInteger(mixed $value, bool $required): int
    {
        $value = self::text($value);
        if (($value === '' || $value === '0') && !$required) {
            return 0;
        }
        if (!preg_match('/^\d+$/', $value) || (int) $value <= 0) {
            throw new InvalidArgumentException(
                $required ? 'Return quantities must be positive whole numbers.' : 'The selected purchase is invalid.'
            );
        }
        return (int) $value;
    }

    private static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('A submitted form value has an invalid format.');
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
}
