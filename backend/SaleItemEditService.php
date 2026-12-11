<?php
declare(strict_types=1);

final class SaleItemEditService
{
    public static function update(
        PDO $db,
        int $userId,
        int $branchId,
        int $saleItemId,
        string $description,
        mixed $quantityInput,
        mixed $unitPriceInput,
        bool $canOverridePrice
    ): array {
        $description = trim($description);
        $descriptionLength = function_exists('mb_strlen') ? mb_strlen($description) : strlen($description);
        if ($description === '' || $descriptionLength > 200) {
            throw new InvalidArgumentException('Enter an item description up to 200 characters.');
        }

        $quantity = self::normalizeDecimal($quantityInput, 3, 'Quantity');
        $unitPrice = self::normalizeDecimal($unitPriceInput, 2, 'Unit price');
        $quantityMilli = self::scaledInteger($quantity, 3);
        $unitPriceCents = self::scaledInteger($unitPrice, 2);
        if ($quantityMilli <= 0 || $quantityMilli > 1000000000) {
            throw new InvalidArgumentException('Quantity must be greater than zero and no more than 1,000,000.');
        }
        if ($unitPriceCents <= 0) {
            throw new InvalidArgumentException('Unit price must be greater than zero.');
        }

        $ownsTransaction = !$db->inTransaction();
        $savepoint = 'sale_item_edit';
        if ($ownsTransaction) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $itemQuery = $db->prepare(
                'SELECT si.id, si.sale_id, si.item_kind, si.product_id, si.inventory_unit_id, si.description, '
                . 'si.qty, si.unit_price, si.line_discount, si.line_total, si.unit_cost, si.returned_qty, '
                . 's.sale_no, s.branch_id, s.warehouse_id, s.customer_id, s.sale_date, s.source_type, '
                . 's.status AS sale_status, s.return_status, s.subtotal, s.discount_amount, s.net_total, '
                . 's.paid_amount, s.balance_amount, s.journal_entry_id, p.name AS product_name, '
                . 'p.item_condition, p.is_serialized, u.code AS unit_code '
                . 'FROM sale_items si JOIN sales s ON s.id = si.sale_id '
                . 'LEFT JOIN products p ON p.id = si.product_id '
                . 'LEFT JOIN units u ON u.id = p.unit_id '
                . 'WHERE si.id = ? LIMIT 1 FOR UPDATE'
            );
            $itemQuery->execute([$saleItemId]);
            $item = $itemQuery->fetch(PDO::FETCH_ASSOC);
            if ($item === false || (int) $item['branch_id'] !== $branchId) {
                throw new InvalidArgumentException('The sale item was not found in this branch.');
            }
            if ($item['source_type'] !== 'pos' || $item['sale_status'] !== 'completed') {
                throw new InvalidArgumentException('Only completed point-of-sale invoices can be edited here.');
            }
            if ($item['return_status'] !== 'none' || (float) $item['returned_qty'] > 0) {
                throw new InvalidArgumentException('An invoice with returned items cannot be edited.');
            }
            if ($item['journal_entry_id'] === null) {
                throw new InvalidArgumentException('This invoice has no posted journal entry and cannot be adjusted here.');
            }

            $journalQuery = $db->prepare(
                "SELECT id FROM journal_entries WHERE id = ? AND branch_id = ? AND source_type = 'sale' "
                . "AND source_id = ? AND status = 'posted' LIMIT 1 FOR UPDATE"
            );
            $journalQuery->execute([
                (int) $item['journal_entry_id'],
                $branchId,
                (int) $item['sale_id'],
            ]);
            if ($journalQuery->fetchColumn() === false) {
                throw new InvalidArgumentException('The invoice journal is not posted; reconcile it before editing.');
            }
            $journalLinesLock = $db->prepare(
                'SELECT id FROM journal_lines WHERE journal_entry_id = ? FOR UPDATE'
            );
            $journalLinesLock->execute([(int) $item['journal_entry_id']]);
            $journalLinesLock->fetchAll(PDO::FETCH_COLUMN);
            $journalBalanceQuery = $db->prepare(
                'SELECT je.total_amount, '
                . '(SELECT COALESCE(SUM(debit), 0) FROM journal_lines WHERE journal_entry_id = je.id) AS debit_total, '
                . '(SELECT COALESCE(SUM(credit), 0) FROM journal_lines WHERE journal_entry_id = je.id) AS credit_total '
                . 'FROM journal_entries je WHERE je.id = ?'
            );
            $journalBalanceQuery->execute([(int) $item['journal_entry_id']]);
            $journalBalance = $journalBalanceQuery->fetch(PDO::FETCH_ASSOC);
            if (
                $journalBalance === false
                || self::scaledInteger(self::normalizeDecimal($journalBalance['debit_total'], 2, 'Journal debits'), 2)
                    !== self::scaledInteger(self::normalizeDecimal($journalBalance['credit_total'], 2, 'Journal credits'), 2)
                || self::scaledInteger(self::normalizeDecimal($journalBalance['total_amount'], 2, 'Journal total'), 2)
                    !== self::scaledInteger(self::normalizeDecimal($journalBalance['debit_total'], 2, 'Journal debits'), 2)
            ) {
                throw new RuntimeException('The invoice journal is not balanced; reconcile it before editing.');
            }

            $closingQuery = $db->prepare(
                "SELECT 1 FROM day_closings WHERE branch_id = ? AND closing_date = CURRENT_DATE() "
                . "AND status = 'closed' LIMIT 1"
            );
            $closingQuery->execute([$branchId]);
            if ($closingQuery->fetchColumn() !== false) {
                throw new InvalidArgumentException('Today is closed for this branch. Reopen the day before editing an invoice.');
            }

            $oldQuantity = self::normalizeDecimal($item['qty'], 3, 'Stored quantity');
            $oldQuantityMilli = self::scaledInteger($oldQuantity, 3);
            $oldUnitPrice = self::normalizeDecimal($item['unit_price'], 2, 'Stored unit price');
            $oldUnitPriceCents = self::scaledInteger($oldUnitPrice, 2);
            $lineDiscountCents = self::scaledInteger(
                self::normalizeDecimal($item['line_discount'], 2, 'Stored line discount'),
                2
            );
            $oldLineTotalCents = self::scaledInteger(
                self::normalizeDecimal($item['line_total'], 2, 'Stored line total'),
                2
            );
            $oldUnitCost = (float) $item['unit_cost'];
            $newLineTotalCents = self::lineTotalCents($quantityMilli, $unitPriceCents, $lineDiscountCents);
            if ($newLineTotalCents < 0) {
                throw new InvalidArgumentException('The line discount cannot exceed the edited item total.');
            }
            if ($unitPriceCents !== $oldUnitPriceCents && !$canOverridePrice) {
                throw new InvalidArgumentException('You need price-override permission to change the unit price.');
            }

            $oldQtyValue = $oldQuantityMilli / 1000;
            $newQtyValue = $quantityMilli / 1000;
            $qtyDeltaMilli = $quantityMilli - $oldQuantityMilli;
            $qtyDelta = $qtyDeltaMilli / 1000;
            $newUnitCost = $oldUnitCost;
            $deltaCostCents = 0;
            if ($qtyDeltaMilli !== 0 && $item['product_id'] !== null) {
                if (
                    (bool) $item['is_serialized']
                    || $item['inventory_unit_id'] !== null
                ) {
                    throw new InvalidArgumentException('Serialized item quantities cannot be changed; edit the unit price or use the return workflow.');
                }
                if (
                    in_array(strtolower((string) $item['unit_code']), ['pc', 'pcs', 'piece', 'pieces', 'unit', 'units'], true)
                    && $quantityMilli % 1000 !== 0
                ) {
                    throw new InvalidArgumentException('This product must be sold in whole units.');
                }

                $stockQuery = $db->prepare(
                    'SELECT qty_on_hand, avg_cost FROM stock_balances '
                    . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? LIMIT 1 FOR UPDATE'
                );
                $stockQuery->execute([
                    $branchId,
                    (int) $item['warehouse_id'],
                    (int) $item['product_id'],
                ]);
                $stock = $stockQuery->fetch(PDO::FETCH_ASSOC);
                if ($stock === false) {
                    throw new RuntimeException('The invoice warehouse has no stock balance for this product.');
                }

                $stockQty = (float) $stock['qty_on_hand'];
                $averageCost = (float) $stock['avg_cost'];
                if ($qtyDelta > 0) {
                    if ($stockQty + 0.000001 < $qtyDelta) {
                        throw new InvalidArgumentException('There is not enough stock to increase this invoice quantity.');
                    }
                    $newStockQty = $stockQty - $qtyDelta;
                    $additionalCost = $qtyDelta * $averageCost;
                    $newUnitCost = round(
                        ($oldQtyValue * $oldUnitCost + $additionalCost) / $newQtyValue,
                        4,
                        PHP_ROUND_HALF_UP
                    );
                    self::updateStockBalance(
                        $db,
                        $branchId,
                        (int) $item['warehouse_id'],
                        (int) $item['product_id'],
                        $newStockQty,
                        $averageCost
                    );
                    self::insertStockMovement(
                        $db,
                        $userId,
                        $branchId,
                        (int) $item['warehouse_id'],
                        (int) $item['product_id'],
                        (int) $item['sale_id'],
                        $saleItemId,
                        -$qtyDelta,
                        $averageCost,
                        $newStockQty,
                        'adjustment_out',
                        (string) $item['sale_no']
                    );
                } else {
                    $returnedQty = abs($qtyDelta);
                    $newStockQty = $stockQty + $returnedQty;
                    $newAverageCost = $newStockQty > 0
                        ? ($stockQty * $averageCost + $returnedQty * $oldUnitCost) / $newStockQty
                        : $oldUnitCost;
                    self::updateStockBalance(
                        $db,
                        $branchId,
                        (int) $item['warehouse_id'],
                        (int) $item['product_id'],
                        $newStockQty,
                        $newAverageCost
                    );
                    self::insertStockMovement(
                        $db,
                        $userId,
                        $branchId,
                        (int) $item['warehouse_id'],
                        (int) $item['product_id'],
                        (int) $item['sale_id'],
                        $saleItemId,
                        $returnedQty,
                        $oldUnitCost,
                        $newStockQty,
                        'adjustment_in',
                        (string) $item['sale_no']
                    );
                }
                $deltaCostCents = self::costCents($newQtyValue, $newUnitCost)
                    - self::costCents($oldQtyValue, $oldUnitCost);
            }

            if ($newLineTotalCents > 99999999999999) {
                throw new InvalidArgumentException('The edited item total exceeds the supported amount.');
            }

            $itemUpdate = $db->prepare(
                'UPDATE sale_items SET description = ?, qty = ?, unit_price = ?, line_total = ?, unit_cost = ? '
                . 'WHERE id = ? AND sale_id = ?'
            );
            $itemUpdate->execute([
                $description,
                self::formatScaled($quantityMilli, 3),
                self::formatScaled($unitPriceCents, 2),
                self::formatScaled($newLineTotalCents, 2),
                number_format($newUnitCost, 4, '.', ''),
                $saleItemId,
                (int) $item['sale_id'],
            ]);

            $subtotalQuery = $db->prepare('SELECT COALESCE(SUM(line_total), 0) FROM sale_items WHERE sale_id = ?');
            $subtotalQuery->execute([(int) $item['sale_id']]);
            $newSubtotalCents = self::scaledInteger(
                self::normalizeDecimal($subtotalQuery->fetchColumn(), 2, 'Invoice subtotal'),
                2
            );
            $oldSubtotalCents = self::scaledInteger(
                self::normalizeDecimal($item['subtotal'], 2, 'Stored invoice subtotal'),
                2
            );
            $discountCents = self::scaledInteger(
                self::normalizeDecimal($item['discount_amount'], 2, 'Stored invoice discount'),
                2
            );
            $oldNetCents = self::scaledInteger(
                self::normalizeDecimal($item['net_total'], 2, 'Stored invoice total'),
                2
            );
            $paidCents = self::scaledInteger(
                self::normalizeDecimal($item['paid_amount'], 2, 'Stored paid amount'),
                2
            );
            $oldBalanceCents = self::scaledInteger(
                self::normalizeDecimal($item['balance_amount'], 2, 'Stored invoice balance'),
                2
            );
            if (
                $oldSubtotalCents !== $newSubtotalCents - $newLineTotalCents + $oldLineTotalCents
                ||
                $oldSubtotalCents - $discountCents !== $oldNetCents
                || max(0, $oldNetCents - $paidCents) !== $oldBalanceCents
            ) {
                throw new RuntimeException('The invoice totals are inconsistent; reconcile them before editing.');
            }
            if ($newSubtotalCents < $discountCents) {
                throw new InvalidArgumentException('The invoice discount cannot exceed the edited subtotal.');
            }

            $newNetCents = $newSubtotalCents - $discountCents;
            if ($newNetCents < $paidCents) {
                throw new InvalidArgumentException(
                    'The edited total would be below the amount already paid. Process a refund before lowering it.'
                );
            }
            $newBalanceCents = $newNetCents - $paidCents;
            $deltaNetCents = $newNetCents - $oldNetCents;
            $deltaBalanceCents = $newBalanceCents - $oldBalanceCents;
            if ($deltaNetCents !== $deltaBalanceCents) {
                throw new RuntimeException('The invoice payment balance changed unexpectedly; no edit was saved.');
            }

            $customerQuery = $db->prepare('SELECT current_balance FROM customers WHERE id = ? LIMIT 1 FOR UPDATE');
            $customerQuery->execute([(int) $item['customer_id']]);
            $customerBalance = $customerQuery->fetchColumn();
            if ($customerBalance === false) {
                throw new RuntimeException('The invoice customer could not be found.');
            }
            $currentCustomerBalanceCents = self::scaledInteger(
                self::normalizeDecimal($customerBalance, 2, 'Customer balance'),
                2
            );
            $newCustomerBalanceCents = $currentCustomerBalanceCents + $deltaBalanceCents;
            if ($newCustomerBalanceCents < 0) {
                throw new RuntimeException('The customer balance does not cover this invoice adjustment.');
            }

            $journalAdjustmentId = self::createAdjustmentJournal(
                $db,
                $userId,
                $branchId,
                (int) $item['sale_id'],
                (string) $item['sale_no'],
                (int) $item['customer_id'],
                (string) ($item['item_condition'] ?? ''),
                $deltaBalanceCents,
                $deltaNetCents,
                $deltaCostCents
            );

            $saleUpdate = $db->prepare(
                'UPDATE sales SET subtotal = ?, net_total = ?, balance_amount = ?, payment_status = ?, updated_by = ? '
                . 'WHERE id = ? AND branch_id = ?'
            );
            $saleUpdate->execute([
                self::formatScaled($newSubtotalCents, 2),
                self::formatScaled($newNetCents, 2),
                self::formatScaled($newBalanceCents, 2),
                $newBalanceCents === 0 ? 'paid' : ($paidCents > 0 ? 'partial' : 'unpaid'),
                $userId,
                (int) $item['sale_id'],
                $branchId,
            ]);

            if ($deltaBalanceCents !== 0) {
                $customerUpdate = $db->prepare(
                    'UPDATE customers SET current_balance = ?, updated_by = ? WHERE id = ?'
                );
                $customerUpdate->execute([
                    self::formatScaled($newCustomerBalanceCents, 2),
                    $userId,
                    (int) $item['customer_id'],
                ]);
            }

            $audit = $db->prepare(
                'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, old_values, new_values) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $audit->execute([
                $userId,
                $branchId,
                'edit',
                'sale_item',
                $saleItemId,
                json_encode([
                    'description' => $item['description'],
                    'qty' => $oldQuantity,
                    'unit_price' => $oldUnitPrice,
                    'line_total' => self::formatScaled($oldLineTotalCents, 2),
                    'sale_total' => self::formatScaled($oldNetCents, 2),
                    'balance' => self::formatScaled($oldBalanceCents, 2),
                ], JSON_THROW_ON_ERROR),
                json_encode([
                    'description' => $description,
                    'qty' => self::formatScaled($quantityMilli, 3),
                    'unit_price' => self::formatScaled($unitPriceCents, 2),
                    'line_total' => self::formatScaled($newLineTotalCents, 2),
                    'sale_total' => self::formatScaled($newNetCents, 2),
                    'balance' => self::formatScaled($newBalanceCents, 2),
                    'stock_movement' => $qtyDeltaMilli === 0 ? null : 'sale item quantity adjustment',
                    'journal_entry_id' => $journalAdjustmentId,
                ], JSON_THROW_ON_ERROR),
            ]);

            if ($ownsTransaction) {
                $db->commit();
            } else {
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return [
                'sale_id' => (int) $item['sale_id'],
                'sale_total' => self::formatScaled($newNetCents, 2),
                'balance' => self::formatScaled($newBalanceCents, 2),
                'journal_entry_id' => $journalAdjustmentId,
            ];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            } elseif (!$ownsTransaction) {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    private static function createAdjustmentJournal(
        PDO $db,
        int $userId,
        int $branchId,
        int $saleId,
        string $saleNo,
        int $customerId,
        string $itemCondition,
        int $deltaBalanceCents,
        int $deltaNetCents,
        int $deltaCostCents
    ): ?int {
        if ($deltaBalanceCents === 0 && $deltaNetCents === 0 && $deltaCostCents === 0) {
            return null;
        }

        $inventoryCode = $itemCondition === 'new' ? '1200' : '1210';
        $accountCodes = ['1100', '4010'];
        if ($deltaCostCents !== 0) {
            $accountCodes[] = '5010';
            $accountCodes[] = $inventoryCode;
        }
        $placeholders = implode(',', array_fill(0, count($accountCodes), '?'));
        $accountQuery = $db->prepare("SELECT id, code FROM gl_accounts WHERE code IN ($placeholders)");
        $accountQuery->execute($accountCodes);
        $accounts = [];
        foreach ($accountQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
            $accounts[(string) $account['code']] = (int) $account['id'];
        }
        foreach ($accountCodes as $code) {
            if (!isset($accounts[$code])) {
                throw new RuntimeException('A required general-ledger account is missing: ' . $code);
            }
        }

        $adjustmentCountQuery = $db->prepare(
            "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(entry_no, '-', -1) AS UNSIGNED)), 0) "
            . "FROM journal_entries WHERE source_type = 'sale_adjustment' AND source_id = ?"
        );
        $adjustmentCountQuery->execute([$saleId]);
        $adjustmentNumber = (int) $adjustmentCountQuery->fetchColumn() + 1;
        if ($adjustmentNumber > 999999) {
            throw new RuntimeException('This invoice has reached the maximum number of edit adjustments.');
        }
        $entryNo = sprintf('SE-%d-%06d', $saleId, $adjustmentNumber);

        $lines = [];
        if ($deltaBalanceCents > 0) {
            $lines[] = [$accounts['1100'], $customerId, $deltaBalanceCents, 0, 'Accounts receivable adjustment'];
        } elseif ($deltaBalanceCents < 0) {
            $lines[] = [$accounts['1100'], $customerId, 0, abs($deltaBalanceCents), 'Accounts receivable adjustment'];
        }
        if ($deltaNetCents > 0) {
            $lines[] = [$accounts['4010'], $customerId, 0, $deltaNetCents, 'Sales revenue adjustment'];
        } elseif ($deltaNetCents < 0) {
            $lines[] = [$accounts['4010'], $customerId, abs($deltaNetCents), 0, 'Sales revenue adjustment'];
        }
        if ($deltaCostCents > 0) {
            $lines[] = [$accounts['5010'], null, $deltaCostCents, 0, 'Cost of goods sold adjustment'];
            $lines[] = [$accounts[$inventoryCode], null, 0, $deltaCostCents, 'Inventory issued adjustment'];
        } elseif ($deltaCostCents < 0) {
            $lines[] = [$accounts[$inventoryCode], null, abs($deltaCostCents), 0, 'Inventory returned adjustment'];
            $lines[] = [$accounts['5010'], null, 0, abs($deltaCostCents), 'Cost of goods sold adjustment'];
        }

        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            $debits += $line[2];
            $credits += $line[3];
        }
        if ($debits <= 0 || $debits !== $credits) {
            throw new RuntimeException('The invoice adjustment does not balance; no changes were saved.');
        }

        $entryInsert = $db->prepare(
            "INSERT INTO journal_entries "
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, total_amount, created_by) '
            . "VALUES (?, ?, CURRENT_DATE(), 'sale_adjustment', ?, ?, 'posted', ?, ?)"
        );
        $entryInsert->execute([
            $entryNo,
            $branchId,
            $saleId,
            'Edit adjustment for sale ' . $saleNo,
            self::formatScaled($debits, 2),
            $userId,
        ]);
        $journalEntryId = (int) $db->lastInsertId();

        $lineInsert = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, customer_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($lines as $index => $line) {
            $lineInsert->execute([
                $journalEntryId,
                $index + 1,
                $line[0],
                $branchId,
                $line[1],
                self::formatScaled($line[2], 2),
                self::formatScaled($line[3], 2),
                $line[4],
            ]);
        }

        return $journalEntryId;
    }

    private static function updateStockBalance(
        PDO $db,
        int $branchId,
        int $warehouseId,
        int $productId,
        float $quantity,
        float $averageCost
    ): void {
        if ($quantity < -0.000001) {
            throw new InvalidArgumentException('The stock balance cannot become negative.');
        }
        $update = $db->prepare(
            'UPDATE stock_balances SET qty_on_hand = ?, avg_cost = ?, last_movement_at = NOW() '
            . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ?'
        );
        $update->execute([
            number_format(max(0, $quantity), 3, '.', ''),
            number_format(max(0, $averageCost), 4, '.', ''),
            $branchId,
            $warehouseId,
            $productId,
        ]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Inventory changed while editing the invoice. Reload and try again.');
        }
    }

    private static function insertStockMovement(
        PDO $db,
        int $userId,
        int $branchId,
        int $warehouseId,
        int $productId,
        int $saleId,
        int $saleItemId,
        float $quantityChange,
        float $unitCost,
        float $balanceAfter,
        string $movementType,
        string $saleNo
    ): void {
        $movement = $db->prepare(
            'INSERT INTO stock_movements '
            . '(branch_id, warehouse_id, product_id, movement_type, qty_change, unit_cost, balance_after, '
            . 'ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_DATE(), ?, ?)'
        );
        $movement->execute([
            $branchId,
            $warehouseId,
            $productId,
            $movementType,
            number_format($quantityChange, 3, '.', ''),
            number_format(max(0, $unitCost), 4, '.', ''),
            number_format(max(0, $balanceAfter), 3, '.', ''),
            'sale_item_edit',
            $saleId,
            $saleItemId,
            'Quantity adjustment for sale ' . $saleNo,
            $userId,
        ]);
    }

    private static function costCents(float $quantity, float $unitCost): int
    {
        $amount = $quantity * $unitCost * 100;
        if (!is_finite($amount) || $amount > 99999999999999) {
            throw new InvalidArgumentException('The calculated inventory cost exceeds the supported amount.');
        }
        return (int) round($amount, 0, PHP_ROUND_HALF_UP);
    }

    private static function lineTotalCents(int $quantityMilli, int $unitPriceCents, int $discountCents): int
    {
        $grossCents = round(($quantityMilli / 1000) * $unitPriceCents, 0, PHP_ROUND_HALF_UP);
        if (!is_finite($grossCents) || $grossCents > 99999999999999) {
            throw new InvalidArgumentException('The calculated item total exceeds the supported amount.');
        }
        return (int) $grossCents - $discountCents;
    }

    private static function normalizeDecimal(mixed $value, int $scale, string $label): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException($label . ' must be a valid number.');
        }
        $raw = trim((string) $value);
        $pattern = '/^\d+(?:\.\d{1,' . $scale . '})?$/D';
        if (!preg_match($pattern, $raw)) {
            throw new InvalidArgumentException($label . ' must be a non-negative number with at most ' . $scale . ' decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        if (strlen($whole) > 12) {
            throw new InvalidArgumentException($label . ' exceeds the supported amount.');
        }
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        return $whole . '.' . str_pad($fraction, $scale, '0');
    }

    private static function scaledInteger(string $value, int $scale): int
    {
        [$whole, $fraction] = explode('.', $value, 2);
        $fraction = substr(str_pad($fraction, $scale, '0'), 0, $scale);
        $factor = $scale === 3 ? 1000 : 100;
        return (int) $whole * $factor + (int) $fraction;
    }

    private static function formatScaled(int $value, int $scale): string
    {
        $factor = $scale === 3 ? 1000 : 100;
        $whole = intdiv($value, $factor);
        $fraction = $value % $factor;
        return $scale === 3
            ? sprintf('%d.%03d', $whole, $fraction)
            : sprintf('%d.%02d', $whole, $fraction);
    }
}
