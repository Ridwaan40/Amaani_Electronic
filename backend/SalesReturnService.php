<?php
declare(strict_types=1);

final class SalesReturnService
{
    public static function create(
        PDO $db,
        int $userId,
        int $branchId,
        int $saleItemId,
        mixed $requestedQuantity
    ): array {
        if ($userId <= 0 || $branchId <= 0 || $saleItemId <= 0) {
            throw new InvalidArgumentException('Choose a valid sale item and branch.');
        }

        $returnQtyMilli = self::quantityMilli($requestedQuantity);
        if ($returnQtyMilli <= 0) {
            throw new InvalidArgumentException('The return quantity must be greater than zero.');
        }

        $ownsTransaction = !$db->inTransaction();
        $savepoint = 'sales_return_posting';
        if ($ownsTransaction) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $saleItemQuery = $db->prepare(
                'SELECT si.id AS sale_item_id, si.sale_id, si.item_kind, si.product_id, si.inventory_unit_id, '
                . 'si.qty, si.unit_price, si.line_total, si.unit_cost, si.returned_qty, '
                . 's.sale_no, s.branch_id, s.warehouse_id, s.customer_id, s.sale_date, s.status AS sale_status, '
                . 's.subtotal, s.discount_amount, s.net_total, s.paid_amount, s.balance_amount, '
                . 'c.current_balance AS customer_balance, b.code AS branch_code, '
                . 'p.name AS product_name, p.item_condition, p.is_serialized, u.code AS unit_code '
                . 'FROM sale_items si '
                . 'JOIN sales s ON s.id = si.sale_id '
                . 'JOIN customers c ON c.id = s.customer_id '
                . 'JOIN branches b ON b.id = s.branch_id '
                . 'LEFT JOIN products p ON p.id = si.product_id '
                . 'LEFT JOIN units u ON u.id = p.unit_id '
                . 'WHERE si.id = ? AND s.branch_id = ? FOR UPDATE'
            );
            $saleItemQuery->execute([$saleItemId, $branchId]);
            $item = $saleItemQuery->fetch(PDO::FETCH_ASSOC);
            if ($item === false) {
                throw new InvalidArgumentException('The sale item was not found in this branch.');
            }
            if ($item['item_kind'] !== 'product' || $item['product_id'] === null) {
                throw new InvalidArgumentException('Service lines cannot be returned as inventory items.');
            }
            if ($item['sale_status'] !== 'completed') {
                throw new InvalidArgumentException('Only completed sales can be returned.');
            }

            $soldQtyMilli = self::quantityMilli($item['qty']);
            $alreadyReturnedMilli = self::quantityMilli($item['returned_qty']);
            $availableQtyMilli = $soldQtyMilli - $alreadyReturnedMilli;
            if ($returnQtyMilli > $availableQtyMilli) {
                throw new InvalidArgumentException(
                    'The return quantity exceeds the quantity still available for return.'
                );
            }

            $productId = (int) $item['product_id'];
            $inventoryUnitId = $item['inventory_unit_id'] === null ? null : (int) $item['inventory_unit_id'];
            $serialized = (bool) $item['is_serialized'];
            if ($serialized && ($inventoryUnitId === null || $returnQtyMilli !== 1000)) {
                throw new InvalidArgumentException(
                    'Serialized products must be returned one tracked unit at a time.'
                );
            }
            if (
                ($serialized || in_array(strtolower((string) $item['unit_code']), [
                    'pc', 'pcs', 'piece', 'pieces', 'unit', 'units',
                ], true))
                && $returnQtyMilli % 1000 !== 0
            ) {
                throw new InvalidArgumentException('This product must be returned in whole units.');
            }

            $warehouseId = (int) $item['warehouse_id'];
            $stockQuery = $db->prepare(
                'SELECT qty_on_hand, avg_cost FROM stock_balances '
                . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? FOR UPDATE'
            );
            $stockQuery->execute([$branchId, $warehouseId, $productId]);
            $stock = $stockQuery->fetch(PDO::FETCH_ASSOC);
            if ($stock === false) {
                throw new RuntimeException('The sale warehouse has no stock balance for this product.');
            }

            $unitCost = (float) $item['unit_cost'];
            if ($unitCost <= 0) {
                $unitCost = (float) $stock['avg_cost'];
            }
            $qty = $returnQtyMilli / 1000;
            $oldStockQty = (float) $stock['qty_on_hand'];
            $newStockQty = $oldStockQty + $qty;
            $newAverageCost = $newStockQty > 0
                ? ($oldStockQty * (float) $stock['avg_cost'] + $qty * $unitCost) / $newStockQty
                : $unitCost;

            if ($inventoryUnitId !== null) {
                $unitQuery = $db->prepare(
                    'SELECT id FROM inventory_units '
                    . "WHERE id = ? AND product_id = ? AND status = 'sold' FOR UPDATE"
                );
                $unitQuery->execute([$inventoryUnitId, $productId]);
                if ($unitQuery->fetchColumn() === false) {
                    throw new InvalidArgumentException(
                        'The serialized unit is no longer marked as sold and cannot be returned.'
                    );
                }
            }

            $subtotalCents = self::moneyCents($item['subtotal']);
            $discountCents = self::moneyCents($item['discount_amount']);
            $netTotalCents = self::moneyCents($item['net_total']);
            $paidCents = self::moneyCents($item['paid_amount']);
            $balanceCents = self::moneyCents($item['balance_amount']);
            if ($subtotalCents - $discountCents !== $netTotalCents
                || max(0, $netTotalCents - $paidCents) !== $balanceCents) {
                throw new RuntimeException('The sale totals are inconsistent; reconcile the invoice before returning it.');
            }

            $lineTotalCents = self::moneyCents($item['line_total']);
            $baseAlreadyReturnedCents = (int) round(
                $lineTotalCents * ($alreadyReturnedMilli / $soldQtyMilli),
                0,
                PHP_ROUND_HALF_UP
            );
            $baseReturnedAfterCents = (int) round(
                $lineTotalCents * (($alreadyReturnedMilli + $returnQtyMilli) / $soldQtyMilli),
                0,
                PHP_ROUND_HALF_UP
            );
            $baseReturnCents = max(0, $baseReturnedAfterCents - $baseAlreadyReturnedCents);
            $discountRemainingCents = $subtotalCents - $netTotalCents;
            $discountReturnCents = $subtotalCents > 0
                ? min(
                    $discountRemainingCents,
                    $baseReturnCents >= $subtotalCents
                        ? $discountRemainingCents
                        : (int) round(
                            $discountRemainingCents * ($baseReturnCents / $subtotalCents),
                            0,
                            PHP_ROUND_HALF_UP
                        )
                )
                : 0;
            $returnAmountCents = min(
                $netTotalCents,
                max(0, $baseReturnCents - $discountReturnCents)
            );

            $balanceAppliedCents = min($returnAmountCents, $balanceCents);
            $refundCents = $returnAmountCents - $balanceAppliedCents;
            if ($refundCents > $paidCents) {
                throw new RuntimeException('The return refund exceeds the amount paid on this invoice.');
            }

            $customerBalanceCents = self::moneyCents($item['customer_balance']);
            if ($balanceAppliedCents > $customerBalanceCents) {
                throw new RuntimeException(
                    'The customer balance does not cover this invoice balance; reconcile it before returning.'
                );
            }

            $refundAllocations = self::refundAllocations(
                $db,
                (int) $item['sale_id'],
                $branchId,
                $refundCents
            );

            $returnDate = date('Y-m-d');
            $returnNo = self::nextNumber(
                $db,
                $branchId,
                'sales_return',
                'SR',
                (string) $item['branch_code'],
                date('Ym')
            );
            $returnUuid = self::uuid();
            $settlement = $refundCents > 0 ? 'cash_refund' : 'account_credit';
            $returnInsert = $db->prepare(
                'INSERT INTO sales_returns '
                . '(return_no, branch_id, sale_id, customer_id, return_date, settlement, total_amount, refund_paid, '
                . 'reason, status, approved_by, approved_at, created_by, updated_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Customer return via invoice list', 'completed', ?, NOW(), ?, ?, ?)"
            );
            $returnInsert->execute([
                $returnNo,
                $branchId,
                (int) $item['sale_id'],
                (int) $item['customer_id'],
                $returnDate,
                $settlement,
                self::decimal($returnAmountCents),
                self::decimal($refundCents),
                $userId,
                $userId,
                $userId,
                $returnUuid,
            ]);
            $returnId = (int) $db->lastInsertId();

            $returnItemInsert = $db->prepare(
                'INSERT INTO sales_return_items '
                . '(return_id, sale_item_id, product_id, inventory_unit_id, qty, unit_price, unit_cost, line_total, restock_condition) '
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'restock')"
            );
            $returnItemInsert->execute([
                $returnId,
                $saleItemId,
                $productId,
                $inventoryUnitId,
                self::quantityDecimal($returnQtyMilli),
                self::decimal(self::moneyCents($item['unit_price'])),
                number_format($unitCost, 4, '.', ''),
                self::decimal($returnAmountCents),
            ]);
            $returnItemId = (int) $db->lastInsertId();

            $stockUpdate = $db->prepare(
                'UPDATE stock_balances SET qty_on_hand = ?, avg_cost = ?, last_movement_at = NOW() '
                . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ?'
            );
            $stockUpdate->execute([
                self::quantityDecimal((int) round($newStockQty * 1000)),
                number_format($newAverageCost, 4, '.', ''),
                $branchId,
                $warehouseId,
                $productId,
            ]);
            if ($stockUpdate->rowCount() !== 1) {
                throw new RuntimeException('Inventory changed while processing this return. Try again.');
            }

            $movement = $db->prepare(
                'INSERT INTO stock_movements '
                . '(branch_id, warehouse_id, product_id, inventory_unit_id, movement_type, qty_change, unit_cost, '
                . 'balance_after, ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
                . "VALUES (?, ?, ?, ?, 'sale_return_in', ?, ?, ?, 'sales_return', ?, ?, ?, ?, ?)"
            );
            $movement->execute([
                $branchId,
                $warehouseId,
                $productId,
                $inventoryUnitId,
                self::quantityDecimal($returnQtyMilli),
                number_format($unitCost, 4, '.', ''),
                self::quantityDecimal((int) round($newStockQty * 1000)),
                $returnId,
                $returnItemId,
                $returnDate,
                'Sales return ' . $returnNo,
                $userId,
            ]);

            if ($inventoryUnitId !== null) {
                $unitUpdate = $db->prepare(
                    "UPDATE inventory_units SET status = 'in_stock', branch_id = ?, warehouse_id = ?, updated_by = ? "
                    . "WHERE id = ? AND status = 'sold'"
                );
                $unitUpdate->execute([$branchId, $warehouseId, $userId, $inventoryUnitId]);
                if ($unitUpdate->rowCount() !== 1) {
                    throw new RuntimeException('The serialized unit changed while processing this return.');
                }
            }

            $newSubtotalCents = $subtotalCents - $baseReturnCents;
            $newDiscountCents = $discountCents - $discountReturnCents;
            $newNetTotalCents = $netTotalCents - $returnAmountCents;
            $newPaidCents = $paidCents - $refundCents;
            $newBalanceCents = max(0, $newNetTotalCents - $newPaidCents);

            $returnedQuery = $db->prepare(
                'UPDATE sale_items SET returned_qty = returned_qty + ? '
                . 'WHERE id = ? AND returned_qty + ? <= qty'
            );
            $quantityDecimal = self::quantityDecimal($returnQtyMilli);
            $returnedQuery->execute([$quantityDecimal, $saleItemId, $quantityDecimal]);
            if ($returnedQuery->rowCount() !== 1) {
                throw new InvalidArgumentException(
                    'The return quantity is no longer available. Reload the invoice and try again.'
                );
            }

            $remainingProductsQuery = $db->prepare(
                "SELECT COUNT(*) FROM sale_items WHERE sale_id = ? AND item_kind = 'product' "
                . 'AND returned_qty < qty'
            );
            $remainingProductsQuery->execute([(int) $item['sale_id']]);
            $returnStatus = (int) $remainingProductsQuery->fetchColumn() === 0 ? 'full' : 'partial';

            $saleUpdate = $db->prepare(
                'UPDATE sales SET subtotal = ?, discount_amount = ?, net_total = ?, paid_amount = ?, '
                . 'balance_amount = ?, payment_status = ?, return_status = ?, updated_by = ? WHERE id = ?'
            );
            $saleUpdate->execute([
                self::decimal($newSubtotalCents),
                self::decimal($newDiscountCents),
                self::decimal($newNetTotalCents),
                self::decimal($newPaidCents),
                self::decimal($newBalanceCents),
                $newBalanceCents === 0 ? 'paid' : ($newPaidCents > 0 ? 'partial' : 'unpaid'),
                $returnStatus,
                $userId,
                (int) $item['sale_id'],
            ]);

            if ($balanceAppliedCents > 0) {
                $customerUpdate = $db->prepare(
                    'UPDATE customers SET current_balance = current_balance - ?, updated_by = ? '
                    . 'WHERE id = ? AND current_balance >= ?'
                );
                $customerUpdate->execute([
                    self::decimal($balanceAppliedCents),
                    $userId,
                    (int) $item['customer_id'],
                    self::decimal($balanceAppliedCents),
                ]);
                if ($customerUpdate->rowCount() !== 1) {
                    throw new RuntimeException('The customer balance changed while processing this return.');
                }
            }

            $costCents = (int) round($unitCost * ($returnQtyMilli / 1000) * 100, 0, PHP_ROUND_HALF_UP);
            $journalId = null;
            if ($returnAmountCents + $costCents > 0) {
                $journalId = self::createJournal(
                    $db,
                    $userId,
                    $branchId,
                    (string) $item['branch_code'],
                    $returnId,
                    $returnNo,
                    $returnDate,
                    (int) $item['customer_id'],
                    $balanceAppliedCents,
                    $refundAllocations,
                    $returnAmountCents,
                    $costCents,
                    (string) $item['item_condition']
                );
                $returnJournalUpdate = $db->prepare(
                    'UPDATE sales_returns SET journal_entry_id = ? WHERE id = ?'
                );
                $returnJournalUpdate->execute([$journalId, $returnId]);
            }

            if ($refundCents > 0) {
                self::postRefundPayments(
                    $db,
                    $userId,
                    $branchId,
                    (int) $item['customer_id'],
                    (int) $item['sale_id'],
                    $returnId,
                    $returnNo,
                    $returnDate,
                    $customerBalanceCents - $balanceAppliedCents,
                    $refundAllocations,
                    $journalId
                );
            }

            $auditValues = json_encode([
                'return_no' => $returnNo,
                'sale_no' => (string) $item['sale_no'],
                'product' => (string) $item['product_name'],
                'qty' => self::quantityDecimal($returnQtyMilli),
                'total_amount' => self::decimal($returnAmountCents),
                'balance_applied' => self::decimal($balanceAppliedCents),
                'refund_paid' => self::decimal($refundCents),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $audit = $db->prepare(
                "INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, new_values) "
                . "VALUES (?, ?, 'create', 'sales_return', ?, ?)"
            );
            $audit->execute([$userId, $branchId, $returnId, $auditValues]);

            if ($ownsTransaction) {
                $db->commit();
            } else {
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return [
                'return_id' => $returnId,
                'return_no' => $returnNo,
                'product' => (string) $item['product_name'],
                'qty_returned' => self::quantityDecimal($returnQtyMilli),
                'total_amount' => self::decimal($returnAmountCents),
                'balance_applied' => self::decimal($balanceAppliedCents),
                'refund_paid' => self::decimal($refundCents),
            ];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            } elseif ($db->inTransaction()) {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    private static function refundAllocations(
        PDO $db,
        int $saleId,
        int $branchId,
        int $refundCents
    ): array {
        if ($refundCents <= 0) {
            return [];
        }

        $originalQuery = $db->prepare(
            "SELECT payment_method_id, financial_account_id, SUM(amount) AS paid_amount, MAX(id) AS last_payment_id "
            . "FROM customer_payments WHERE sale_id = ? AND direction = 'in' "
            . "AND purpose IN ('sale', 'debt_collection') AND status = 'posted' "
            . 'GROUP BY payment_method_id, financial_account_id '
            . 'ORDER BY last_payment_id DESC'
        );
        $originalQuery->execute([$saleId]);
        $originals = $originalQuery->fetchAll(PDO::FETCH_ASSOC);

        $refundQuery = $db->prepare(
            "SELECT cp.payment_method_id, cp.financial_account_id, SUM(cp.amount) AS refunded_amount "
            . 'FROM customer_payments cp '
            . 'JOIN sales_returns sr ON sr.id = cp.sales_return_id '
            . "WHERE sr.sale_id = ? AND sr.status = 'completed' AND cp.direction = 'out' "
            . "AND cp.purpose = 'refund' AND cp.status = 'posted' "
            . 'GROUP BY cp.payment_method_id, cp.financial_account_id'
        );
        $refundQuery->execute([$saleId]);
        $refunded = [];
        foreach ($refundQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (int) $row['payment_method_id'] . ':' . (int) $row['financial_account_id'];
            $refunded[$key] = self::moneyCents($row['refunded_amount']);
        }

        $remaining = $refundCents;
        $allocations = [];
        foreach ($originals as $original) {
            $accountId = (int) ($original['financial_account_id'] ?? 0);
            if ($accountId <= 0) {
                continue;
            }
            $methodId = (int) $original['payment_method_id'];
            $key = $methodId . ':' . $accountId;
            $available = max(
                0,
                self::moneyCents($original['paid_amount']) - ($refunded[$key] ?? 0)
            );
            $amount = min($remaining, $available);
            if ($amount <= 0) {
                continue;
            }

            $accountQuery = $db->prepare(
                'SELECT id, branch_id, payment_method_id, gl_account_id, current_balance '
                . "FROM financial_accounts WHERE id = ? AND payment_method_id = ? AND status = 'active' "
                . 'AND (branch_id = ? OR branch_id IS NULL) FOR UPDATE'
            );
            $accountQuery->execute([$accountId, $methodId, $branchId]);
            $account = $accountQuery->fetch(PDO::FETCH_ASSOC);
            if ($account === false) {
                throw new InvalidArgumentException(
                    'The original payment account is inactive or unavailable; configure it before refunding.'
                );
            }
            if (self::moneyCents($account['current_balance']) < $amount) {
                throw new InvalidArgumentException(
                    'The original payment account does not have enough balance to issue this refund.'
                );
            }

            $allocations[] = [
                'payment_method_id' => $methodId,
                'financial_account_id' => $accountId,
                'gl_account_id' => (int) $account['gl_account_id'],
                'amount_cents' => $amount,
            ];
            $remaining -= $amount;
            if ($remaining === 0) {
                break;
            }
        }

        if ($remaining > 0) {
            throw new InvalidArgumentException(
                'The original payment details do not cover the refund amount. Reconcile the invoice before returning it.'
            );
        }

        return $allocations;
    }

    private static function createJournal(
        PDO $db,
        int $userId,
        int $branchId,
        string $branchCode,
        int $returnId,
        string $returnNo,
        string $returnDate,
        int $customerId,
        int $balanceAppliedCents,
        array $refundAllocations,
        int $returnAmountCents,
        int $costCents,
        string $itemCondition
    ): int {
        $inventoryCode = $itemCondition === 'new' ? '1200' : '1210';
        $codes = [];
        if ($balanceAppliedCents > 0) {
            $codes[] = '1100';
        }
        if ($returnAmountCents > 0) {
            $codes[] = '4010';
        }
        if ($costCents > 0) {
            $codes[] = $inventoryCode;
            $codes[] = '5010';
        }
        foreach ($refundAllocations as $allocation) {
            if ($allocation['amount_cents'] > 0) {
                $query = $db->prepare(
                    'SELECT code FROM gl_accounts WHERE id = ? AND status = \'active\' AND is_postable = 1'
                );
                $query->execute([$allocation['gl_account_id']]);
                $code = $query->fetchColumn();
                if ($code === false) {
                    throw new RuntimeException('An original payment ledger account is unavailable.');
                }
                $codes[] = (string) $code;
            }
        }
        $codes = array_values(array_unique($codes));
        $marks = implode(',', array_fill(0, count($codes), '?'));
        $accountQuery = $db->prepare(
            "SELECT id, code FROM gl_accounts WHERE code IN ($marks) "
            . "AND status = 'active' AND is_postable = 1"
        );
        $accountQuery->execute($codes);
        $accounts = [];
        foreach ($accountQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
            $accounts[(string) $account['code']] = (int) $account['id'];
        }
        foreach ($codes as $code) {
            if (!isset($accounts[$code])) {
                throw new RuntimeException('A required active ledger account is missing: ' . $code);
            }
        }

        $totalJournalCents = $returnAmountCents + $costCents;
        $entryNo = self::nextNumber(
            $db,
            $branchId,
            'journal',
            'JE',
            $branchCode,
            str_replace('-', '', $returnDate)
        );
        $entry = $db->prepare(
            'INSERT INTO journal_entries '
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, total_amount, created_by) '
            . "VALUES (?, ?, ?, 'sales_return', ?, ?, 'posted', ?, ?)"
        );
        $entry->execute([
            $entryNo,
            $branchId,
            $returnDate,
            $returnId,
            'Sales return ' . $returnNo,
            self::decimal($totalJournalCents),
            $userId,
        ]);
        $journalId = (int) $db->lastInsertId();

        $lineInsert = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $lineNo = 1;
        if ($returnAmountCents > 0) {
            self::insertJournalLine(
                $lineInsert,
                $journalId,
                $lineNo++,
                $accounts['4010'],
                $branchId,
                null,
                null,
                $returnAmountCents,
                0,
                'Sales return'
            );
        }
        if ($balanceAppliedCents > 0) {
            self::insertJournalLine(
                $lineInsert,
                $journalId,
                $lineNo++,
                $accounts['1100'],
                $branchId,
                null,
                $customerId,
                0,
                $balanceAppliedCents,
                'Customer balance credited'
            );
        }
        foreach ($refundAllocations as $allocation) {
            self::insertJournalLine(
                $lineInsert,
                $journalId,
                $lineNo++,
                $allocation['gl_account_id'],
                $branchId,
                $allocation['financial_account_id'],
                null,
                0,
                $allocation['amount_cents'],
                'Refund to original payment account'
            );
        }
        if ($costCents > 0) {
            self::insertJournalLine(
                $lineInsert,
                $journalId,
                $lineNo++,
                $accounts[$inventoryCode],
                $branchId,
                null,
                null,
                $costCents,
                0,
                'Inventory returned to stock'
            );
            self::insertJournalLine(
                $lineInsert,
                $journalId,
                $lineNo,
                $accounts['5010'],
                $branchId,
                null,
                null,
                0,
                $costCents,
                'Reverse cost of goods sold'
            );
        }

        $debitQuery = $db->prepare(
            'SELECT COALESCE(SUM(debit), 0) FROM journal_lines WHERE journal_entry_id = ?'
        );
        $debitQuery->execute([$journalId]);
        $debits = self::moneyCents($debitQuery->fetchColumn());
        $creditQuery = $db->prepare(
            'SELECT COALESCE(SUM(credit), 0) FROM journal_lines WHERE journal_entry_id = ?'
        );
        $creditQuery->execute([$journalId]);
        $credits = self::moneyCents($creditQuery->fetchColumn());
        if ($debits !== $credits) {
            throw new RuntimeException('The sales-return journal entry is not balanced.');
        }

        return $journalId;
    }

    private static function insertJournalLine(
        PDOStatement $statement,
        int $journalId,
        int $lineNo,
        int $accountId,
        int $branchId,
        ?int $financialAccountId,
        ?int $customerId,
        int $debitCents,
        int $creditCents,
        string $memo
    ): void {
        $statement->execute([
            $journalId,
            $lineNo,
            $accountId,
            $branchId,
            $financialAccountId,
            $customerId,
            self::decimal($debitCents),
            self::decimal($creditCents),
            $memo,
        ]);
    }

    private static function postRefundPayments(
        PDO $db,
        int $userId,
        int $branchId,
        int $customerId,
        int $saleId,
        int $returnId,
        string $returnNo,
        string $date,
        int $customerBalanceCents,
        array $allocations,
        ?int $journalId
    ): void {
        if ($journalId === null) {
            throw new RuntimeException('A journal entry is required to post a cash refund.');
        }
        $paymentInsert = $db->prepare(
            'INSERT INTO customer_payments '
            . '(payment_no, branch_id, customer_id, payment_date, direction, purpose, sale_id, sales_return_id, '
            . 'payment_method_id, financial_account_id, amount, previous_balance, balance_after, notes, '
            . 'journal_entry_id, created_by) '
            . "VALUES (?, ?, ?, ?, 'out', 'refund', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $accountUpdate = $db->prepare(
            'UPDATE financial_accounts SET current_balance = current_balance - ?, updated_by = ? '
            . 'WHERE id = ? AND current_balance >= ?'
        );

        foreach ($allocations as $allocation) {
            $amount = (int) $allocation['amount_cents'];
            if ($amount <= 0) {
                continue;
            }
            $paymentNo = self::nextNumber(
                $db,
                $branchId,
                'customer_payment',
                'PAY',
                'ERP',
                substr($date, 0, 7)
            );
            $paymentInsert->execute([
                $paymentNo,
                $branchId,
                $customerId,
                $date,
                $saleId,
                $returnId,
                $allocation['payment_method_id'],
                $allocation['financial_account_id'],
                self::decimal($amount),
                self::decimal($customerBalanceCents),
                self::decimal($customerBalanceCents),
                'Refund for sales return ' . $returnNo,
                $journalId,
                $userId,
            ]);
            $accountUpdate->execute([
                self::decimal($amount),
                $userId,
                $allocation['financial_account_id'],
                self::decimal($amount),
            ]);
            if ($accountUpdate->rowCount() !== 1) {
                throw new RuntimeException('The original payment account changed while posting the refund.');
            }
        }
    }

    private static function nextNumber(
        PDO $db,
        int $branchId,
        string $type,
        string $prefix,
        string $branchCode,
        string $period
    ): string {
        $insert = $db->prepare(
            'INSERT INTO document_sequences (branch_id, doc_type, period_key, last_number) '
            . 'VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $insert->execute([$branchId, $type, $period]);
        $select = $db->prepare(
            'SELECT id, last_number FROM document_sequences '
            . 'WHERE branch_id = ? AND doc_type = ? AND period_key = ? FOR UPDATE'
        );
        $select->execute([$branchId, $type, $period]);
        $sequence = $select->fetch(PDO::FETCH_ASSOC);
        if ($sequence === false) {
            throw new RuntimeException('Unable to allocate a sales-return document number.');
        }
        $next = (int) $sequence['last_number'] + 1;
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->execute([$next, (int) $sequence['id']]);

        return $prefix . '-' . strtoupper($branchCode) . '-' . $period
            . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function quantityMilli(mixed $value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/', $value)) {
            throw new InvalidArgumentException('Enter a valid product quantity.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
    }

    private static function moneyCents(mixed $value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value)) {
            throw new RuntimeException('A monetary amount in the ERP database is invalid.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    private static function quantityDecimal(int $qtyMilli): string
    {
        return number_format($qtyMilli / 1000, 3, '.', '');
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
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
