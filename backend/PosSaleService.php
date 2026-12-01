<?php
declare(strict_types=1);

final class PosSaleService
{
    public static function create(
        PDO $db,
        int $userId,
        int $branchId,
        array $input,
        bool $canOverridePrice,
        bool $canDiscount
    ): array {
        $itemsInput = $input['items'] ?? null;
        if (!is_array($itemsInput) || count($itemsInput) === 0 || count($itemsInput) > 100) {
            throw new InvalidArgumentException('Add at least one product to the sale.');
        }

        $date = self::date((string) ($input['sale_date'] ?? date('Y-m-d')));
        $priceLevel = strtolower(trim((string) ($input['pricing_type'] ?? 'retail')));
        if (!in_array($priceLevel, ['retail', 'wholesale'], true)) {
            throw new InvalidArgumentException('Choose a valid sale price level.');
        }
        $discountCents = self::moneyCents($input['discount'] ?? '0');
        $paidCents = self::moneyCents($input['paid_amount'] ?? '0');
        if ($discountCents > 0 && !$canDiscount) {
            throw new InvalidArgumentException('You do not have permission to apply a sale discount.');
        }
        $customerName = trim((string) ($input['customer_name'] ?? ''));
        if ($customerName === '' || strlen($customerName) > 150) {
            throw new InvalidArgumentException('Choose a valid customer.');
        }
        $notes = trim((string) ($input['notes'] ?? ''));
        $returnDate = trim((string) ($input['return_date'] ?? ''));
        if ($returnDate !== '') {
            $notes .= ($notes === '' ? '' : ' | ') . 'Agreed return date: ' . self::date($returnDate);
        }
        if (strlen($notes) > 500) {
            throw new InvalidArgumentException('Sale notes are too long.');
        }

        $ownsTransaction = !$db->inTransaction();
        $savepoint = 'pos_sale_posting';
        if ($ownsTransaction) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $branchQuery = $db->prepare(
                "SELECT id, code FROM branches WHERE id = ? AND status = 'active' LIMIT 1 FOR UPDATE"
            );
            $branchQuery->execute([$branchId]);
            $branch = $branchQuery->fetch(PDO::FETCH_ASSOC);
            if ($branch === false) {
                throw new InvalidArgumentException('The selected branch is not active.');
            }

            $warehouseQuery = $db->prepare(
                "SELECT id FROM warehouses WHERE branch_id = ? AND status = 'active' "
                . 'ORDER BY is_default DESC, id LIMIT 1 FOR UPDATE'
            );
            $warehouseQuery->execute([$branchId]);
            $warehouseId = (int) $warehouseQuery->fetchColumn();
            if ($warehouseId <= 0) {
                throw new RuntimeException('No active warehouse is configured for this branch.');
            }

            $customerQuery = $db->prepare(
                "SELECT id, current_balance FROM customers "
                . "WHERE name = ? AND status = 'active' AND deleted_at IS NULL "
                . 'ORDER BY id LIMIT 2 FOR UPDATE'
            );
            $customerQuery->execute([$customerName]);
            $customers = $customerQuery->fetchAll(PDO::FETCH_ASSOC);
            if (count($customers) !== 1) {
                throw new InvalidArgumentException(
                    count($customers) > 1
                        ? 'More than one active customer has this name; resolve the duplicate records first.'
                        : 'The selected customer is no longer active.'
                );
            }
            $customerId = (int) $customers[0]['id'];
            $customerBalanceCents = self::moneyCents($customers[0]['current_balance']);

            $products = [];
            $subtotalCents = 0;
            $requirements = [];
            foreach ($itemsInput as $submitted) {
                if (!is_array($submitted)) {
                    throw new InvalidArgumentException('A sale line has an invalid format.');
                }
                $productId = self::positiveInteger($submitted['id'] ?? null);
                $qtyMilli = self::quantityMilli($submitted['qty'] ?? null);
                $productQuery = $db->prepare(
                    "SELECT p.id, p.name, p.item_condition, p.is_serialized, p.warranty_months, "
                    . 'p.last_cost, u.code AS unit_code, '
                    . 'COALESCE(bp.retail_price_override, p.retail_price) AS retail_price, '
                    . 'COALESCE(bp.wholesale_price_override, p.wholesale_price) AS wholesale_price '
                    . 'FROM products p JOIN units u ON u.id = p.unit_id '
                    . 'LEFT JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = ? '
                    . "WHERE p.id = ? AND p.status = 'active' AND p.product_kind = 'stock' "
                    . 'AND (bp.is_active IS NULL OR bp.is_active = 1) LIMIT 1 FOR UPDATE'
                );
                $productQuery->execute([$branchId, $productId]);
                $product = $productQuery->fetch(PDO::FETCH_ASSOC);
                if ($product === false) {
                    throw new InvalidArgumentException('A selected product is not active in this branch.');
                }
                if (
                    self::requiresWholeQuantity((bool) $product['is_serialized'], (string) $product['unit_code'])
                    && $qtyMilli % 1000 !== 0
                ) {
                    throw new InvalidArgumentException($product['name'] . ' must be sold in whole units.');
                }

                $catalogPriceCents = self::moneyCents(
                    $priceLevel === 'wholesale' && (float) $product['wholesale_price'] > 0
                        ? $product['wholesale_price']
                        : $product['retail_price']
                );
                $unitPriceCents = self::moneyCents($submitted['unitPrice'] ?? $submitted['price'] ?? '0');
                if ($unitPriceCents <= 0) {
                    throw new InvalidArgumentException($product['name'] . ' needs a valid selling price.');
                }
                if (
                    $catalogPriceCents > 0
                    && $unitPriceCents !== $catalogPriceCents
                    && !$canOverridePrice
                ) {
                    throw new InvalidArgumentException('You do not have permission to change a product price.');
                }

                $lineTotalCents = self::lineTotalCents($unitPriceCents, $qtyMilli);
                $products[] = [
                    'product_id' => $productId,
                    'name' => (string) $product['name'],
                    'item_condition' => (string) $product['item_condition'],
                    'is_serialized' => (bool) $product['is_serialized'],
                    'qty_milli' => $qtyMilli,
                    'unit_price_cents' => $unitPriceCents,
                    'list_price_cents' => $catalogPriceCents,
                    'line_total_cents' => $lineTotalCents,
                    'last_cost' => (string) $product['last_cost'],
                    'warranty_months' => (int) $product['warranty_months'],
                ];
                $requirements[$productId] = ($requirements[$productId] ?? 0) + $qtyMilli;
                $subtotalCents += $lineTotalCents;
            }

            if ($discountCents > $subtotalCents) {
                throw new InvalidArgumentException('Discount cannot exceed the sale subtotal.');
            }
            $netCents = $subtotalCents - $discountCents;
            if ($paidCents > $netCents) {
                throw new InvalidArgumentException('Paid amount cannot exceed the sale total.');
            }
            $balanceCents = $netCents - $paidCents;

            $inventory = self::lockInventory($db, $branchId, $warehouseId, $requirements, $products);
            $payment = self::paymentAccount($db, $branchId, (string) ($input['payment_method'] ?? ''), $paidCents);
            $saleNo = self::nextNumber($db, $branchId, 'sale', 'SAL', (string) $branch['code'], substr($date, 0, 7));
            $requestUuid = self::uuid();
            $saleInsert = $db->prepare(
                'INSERT INTO sales '
                . '(sale_no, branch_id, warehouse_id, customer_id, sale_date, sale_datetime, source_type, '
                . 'price_level, subtotal, discount_amount, net_total, paid_amount, balance_amount, '
                . 'payment_status, status, return_status, notes, created_by, updated_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, ?, ?, 'pos', ?, ?, ?, ?, ?, ?, ?, 'completed', 'none', ?, ?, ?, ?)"
            );
            $saleInsert->execute([
                $saleNo, $branchId, $warehouseId, $customerId, $date, $date . ' ' . date('H:i:s'),
                $priceLevel, self::decimal($subtotalCents), self::decimal($discountCents),
                self::decimal($netCents), self::decimal($paidCents), self::decimal($balanceCents),
                $balanceCents === 0 ? 'paid' : ($paidCents > 0 ? 'partial' : 'unpaid'),
                $notes === '' ? null : $notes, $userId, $userId, $requestUuid,
            ]);
            $saleId = (int) $db->lastInsertId();

            $posting = self::postItems(
                $db,
                $userId,
                $branchId,
                $warehouseId,
                $saleId,
                $saleNo,
                $date,
                $products,
                $inventory
            );
            $journalId = self::createJournal(
                $db,
                $userId,
                $branchId,
                (string) $branch['code'],
                $saleId,
                $saleNo,
                $date,
                $customerId,
                $payment,
                $paidCents,
                $balanceCents,
                $netCents,
                $posting['cost_by_condition']
            );

            if ($paidCents > 0) {
                self::postPayment(
                    $db,
                    $userId,
                    $branchId,
                    $customerId,
                    $saleId,
                    $date,
                    $payment,
                    $paidCents,
                    $customerBalanceCents,
                    $balanceCents,
                    $journalId
                );
            }
            if ($balanceCents > 0) {
                $balanceUpdate = $db->prepare(
                    'UPDATE customers SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
                );
                $balanceUpdate->execute([self::decimal($balanceCents), $userId, $customerId]);
            }

            $saleUpdate = $db->prepare('UPDATE sales SET journal_entry_id = ? WHERE id = ?');
            $saleUpdate->execute([$journalId, $saleId]);
            $audit = $db->prepare(
                'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, new_values) '
                . 'VALUES (?, ?, ?, ?, ?, ?)'
            );
            $audit->execute([
                $userId, $branchId, 'create', 'sale', $saleId,
                json_encode([
                    'sale_no' => $saleNo,
                    'subtotal' => self::decimal($subtotalCents),
                    'discount' => self::decimal($discountCents),
                    'net_total' => self::decimal($netCents),
                ], JSON_THROW_ON_ERROR),
            ]);

            if ($ownsTransaction) {
                $db->commit();
            } else {
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return [
                'sale_id' => $saleId,
                'sale_no' => $saleNo,
                'customer_name' => $customerName,
                'date' => $date,
                'subtotal' => self::decimal($subtotalCents),
                'total_sale' => self::decimal($netCents),
                'paid_amount' => self::decimal($paidCents),
                'remaining_debt' => self::decimal($balanceCents),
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

    private static function lockInventory(PDO $db, int $branchId, int $warehouseId, array $requirements, array $items): array
    {
        ksort($requirements);
        $byProduct = [];
        foreach ($items as $item) {
            $byProduct[$item['product_id']] = $item;
        }
        $balanceQuery = $db->prepare(
            'SELECT qty_on_hand, avg_cost FROM stock_balances '
            . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? FOR UPDATE'
        );
        $unitQuery = $db->prepare(
            "SELECT id, unit_cost FROM inventory_units WHERE product_id = ? AND branch_id = ? "
            . "AND warehouse_id = ? AND status = 'in_stock' ORDER BY id LIMIT ? FOR UPDATE"
        );
        $inventory = [];
        foreach ($requirements as $productId => $qtyMilli) {
            $balanceQuery->execute([$warehouseId, $productId, $branchId]);
            $balance = $balanceQuery->fetch(PDO::FETCH_ASSOC);
            $qty = $qtyMilli / 1000;
            if ($balance === false || (float) $balance['qty_on_hand'] < $qty) {
                throw new InvalidArgumentException($byProduct[$productId]['name'] . ' does not have enough stock.');
            }
            $units = [];
            if ($byProduct[$productId]['is_serialized']) {
                $count = (int) ($qtyMilli / 1000);
                $unitQuery->bindValue(1, (int) $productId, PDO::PARAM_INT);
                $unitQuery->bindValue(2, $branchId, PDO::PARAM_INT);
                $unitQuery->bindValue(3, $warehouseId, PDO::PARAM_INT);
                $unitQuery->bindValue(4, $count, PDO::PARAM_INT);
                $unitQuery->execute();
                $units = $unitQuery->fetchAll(PDO::FETCH_ASSOC);
                if (count($units) !== $count) {
                    throw new InvalidArgumentException($byProduct[$productId]['name'] . ' has insufficient serialized stock.');
                }
            }
            $inventory[$productId] = [
                'balance_before' => (float) $balance['qty_on_hand'],
                'avg_cost' => (string) $balance['avg_cost'],
                'units' => $units,
                'required_qty' => $qty,
            ];
        }
        return $inventory;
    }

    private static function postItems(
        PDO $db,
        int $userId,
        int $branchId,
        int $warehouseId,
        int $saleId,
        string $saleNo,
        string $date,
        array $items,
        array $inventory
    ): array {
        $updateBalance = $db->prepare(
            'UPDATE stock_balances SET qty_on_hand = qty_on_hand - ?, last_movement_at = NOW() '
            . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? AND qty_on_hand >= ?'
        );
        $insertItem = $db->prepare(
            'INSERT INTO sale_items '
            . '(sale_id, line_no, item_kind, product_id, inventory_unit_id, description, qty, list_price, '
            . 'unit_price, line_discount, line_total, unit_cost, warranty_months, warranty_expires_on) '
            . "VALUES (?, ?, 'product', ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)"
        );
        $movement = $db->prepare(
            'INSERT INTO stock_movements '
            . '(branch_id, warehouse_id, product_id, inventory_unit_id, movement_type, qty_change, unit_cost, '
            . 'balance_after, ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
            . "VALUES (?, ?, ?, ?, 'sale_out', ?, ?, ?, 'sale', ?, ?, ?, ?, ?)"
        );
        $markSold = $db->prepare(
            "UPDATE inventory_units SET status = 'sold', updated_by = ? "
            . "WHERE id = ? AND status = 'in_stock' AND product_id = ? AND branch_id = ? AND warehouse_id = ?"
        );
        $balancesAfter = [];
        $unitsLeft = [];
        foreach ($inventory as $productId => $state) {
            $qty = number_format($state['required_qty'], 3, '.', '');
            $updateBalance->execute([$qty, $warehouseId, $productId, $branchId, $qty]);
            if ($updateBalance->rowCount() !== 1) {
                throw new RuntimeException('Stock changed while the sale was being saved.');
            }
            $balancesAfter[$productId] = $state['balance_before'];
            $unitsLeft[$productId] = $state['units'];
        }
        $costByCondition = ['new' => 0, 'used' => 0, 'trade_in' => 0];
        $lineNo = 0;
        foreach ($items as $item) {
            $productId = $item['product_id'];
            $qtyMilli = $item['qty_milli'];
            $qtyParts = $item['is_serialized'] ? (int) ($qtyMilli / 1000) : 1;
            for ($unitIndex = 0; $unitIndex < $qtyParts; $unitIndex++) {
                $unit = $item['is_serialized'] ? array_shift($unitsLeft[$productId]) : null;
                $qty = $item['is_serialized'] ? 1000 : $qtyMilli;
                $qtyValue = $qty / 1000;
                $unitCost = $unit === null ? $inventory[$productId]['avg_cost'] : (string) $unit['unit_cost'];
                $costByCondition[$item['item_condition']] += (int) round((float) $unitCost * $qtyValue * 100);
                $unitPrice = self::decimal($item['unit_price_cents']);
                $lineTotal = self::decimal(self::lineTotalCents($item['unit_price_cents'], $qty));
                $warrantyEnd = $item['warranty_months'] > 0
                    ? date('Y-m-d', strtotime('+' . $item['warranty_months'] . ' months'))
                    : null;
                $insertItem->execute([
                    $saleId, ++$lineNo, $productId, $unit === null ? null : (int) $unit['id'],
                    $item['name'], number_format($qtyValue, 3, '.', ''),
                    self::decimal($item['list_price_cents']), $unitPrice, $lineTotal,
                    $unitCost, $item['warranty_months'], $warrantyEnd,
                ]);
                $saleItemId = (int) $db->lastInsertId();
                if ($unit !== null) {
                    $markSold->execute([$userId, (int) $unit['id'], $productId, $branchId, $warehouseId]);
                    if ($markSold->rowCount() !== 1) {
                        throw new RuntimeException('A serialized unit was sold before this sale completed.');
                    }
                }
                $balancesAfter[$productId] -= $qtyValue;
                $movement->execute([
                    $branchId, $warehouseId, $productId, $unit === null ? null : (int) $unit['id'],
                    number_format(-$qtyValue, 3, '.', ''), $unitCost,
                    number_format($balancesAfter[$productId], 3, '.', ''),
                    $saleId, $saleItemId, $date, 'POS sale ' . $saleNo, $userId,
                ]);
            }
        }
        return ['cost_by_condition' => $costByCondition];
    }

    private static function paymentAccount(PDO $db, int $branchId, string $methodName, int $paidCents): ?array
    {
        if ($paidCents === 0) {
            return null;
        }
        $method = match (strtolower(trim($methodName))) {
            'cash on hand' => 'cash',
            'zaad (telesom)' => 'zaad',
            'e-dahab (somtel)' => 'edahab',
            'bank transfer' => 'bank',
            'credit / debt' => 'credit',
            'evc plus (hormuud)' => 'evc',
            default => '',
        };
        if ($method === 'credit') {
            throw new InvalidArgumentException('Set paid amount to zero for a credit sale.');
        }
        if ($method === '' || $method === 'evc') {
            throw new InvalidArgumentException('This payment method is not configured in the ERP.');
        }
        $query = $db->prepare(
            "SELECT pm.id AS payment_method_id, fa.id AS financial_account_id, fa.gl_account_id "
            . 'FROM payment_methods pm JOIN financial_accounts fa ON fa.payment_method_id = pm.id '
            . "WHERE pm.code = ? AND pm.status = 'active' AND fa.branch_id = ? AND fa.status = 'active' "
            . 'ORDER BY fa.is_main DESC, fa.id LIMIT 1 FOR UPDATE'
        );
        $query->execute([$method, $branchId]);
        $account = $query->fetch(PDO::FETCH_ASSOC);
        if ($account === false) {
            throw new InvalidArgumentException('No active financial account is configured for this payment method.');
        }
        return [
            'payment_method_id' => (int) $account['payment_method_id'],
            'financial_account_id' => (int) $account['financial_account_id'],
            'gl_account_id' => (int) $account['gl_account_id'],
        ];
    }

    private static function createJournal(
        PDO $db,
        int $userId,
        int $branchId,
        string $branchCode,
        int $saleId,
        string $saleNo,
        string $date,
        int $customerId,
        ?array $payment,
        int $paidCents,
        int $balanceCents,
        int $netCents,
        array $costByCondition
    ): int {
        $codes = ['1100', '1200', '1210', '4010', '5010'];
        $marks = implode(',', array_fill(0, count($codes), '?'));
        $accountsQuery = $db->prepare(
            "SELECT id, code FROM gl_accounts WHERE code IN ($marks) AND status = 'active' AND is_postable = 1"
        );
        $accountsQuery->execute($codes);
        $accounts = [];
        foreach ($accountsQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
            $accounts[$account['code']] = (int) $account['id'];
        }
        foreach ($codes as $code) {
            if (!isset($accounts[$code])) {
                throw new RuntimeException('A required active general-ledger account is missing: ' . $code);
            }
        }
        $debits = $paidCents + $balanceCents + array_sum($costByCondition);
        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode, str_replace('-', '', $date));
        $entry = $db->prepare(
            "INSERT INTO journal_entries "
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, total_amount, created_by) '
            . "VALUES (?, ?, ?, 'sale', ?, ?, 'posted', ?, ?)"
        );
        $entry->execute([$entryNo, $branchId, $date, $saleId, 'POS sale ' . $saleNo, self::decimal($debits), $userId]);
        $journalId = (int) $db->lastInsertId();
        $lines = [];
        if ($paidCents > 0 && $payment !== null) {
            $lines[] = [$payment['gl_account_id'], null, $payment['financial_account_id'], $paidCents, 0, 'Payment received'];
        }
        if ($balanceCents > 0) {
            $lines[] = [$accounts['1100'], $customerId, null, $balanceCents, 0, 'Accounts receivable'];
        }
        if ($netCents > 0) {
            $lines[] = [$accounts['4010'], $customerId, null, 0, $netCents, 'Sales revenue'];
        }
        foreach ($costByCondition as $condition => $costCents) {
            if ($costCents <= 0) {
                continue;
            }
            $inventoryAccount = $condition === 'new' ? $accounts['1200'] : $accounts['1210'];
            $lines[] = [$accounts['5010'], null, null, $costCents, 0, 'Cost of goods sold'];
            $lines[] = [$inventoryAccount, null, null, 0, $costCents, 'Inventory issued'];
        }
        $lineInsert = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, customer_id, financial_account_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($lines as $index => $line) {
            $lineInsert->execute([
                $journalId, $index + 1, $line[0], $branchId, $line[1], $line[2],
                self::decimal($line[3]), self::decimal($line[4]), $line[5],
            ]);
        }
        return $journalId;
    }

    private static function postPayment(
        PDO $db,
        int $userId,
        int $branchId,
        int $customerId,
        int $saleId,
        string $date,
        array $payment,
        int $paidCents,
        int $previousBalanceCents,
        int $remainingBalanceCents,
        int $journalId
    ): void {
        $paymentNo = self::nextNumber($db, $branchId, 'customer_payment', 'PAY', 'ERP', substr($date, 0, 7));
        $paymentInsert = $db->prepare(
            'INSERT INTO customer_payments '
            . '(payment_no, branch_id, customer_id, payment_date, direction, purpose, sale_id, payment_method_id, '
            . 'financial_account_id, amount, previous_balance, balance_after, notes, journal_entry_id, created_by) '
            . "VALUES (?, ?, ?, ?, 'in', 'sale', ?, ?, ?, ?, ?, ?, 'POS initial payment', ?, ?)"
        );
        $paymentInsert->execute([
            $paymentNo, $branchId, $customerId, $date, $saleId,
            $payment['payment_method_id'], $payment['financial_account_id'],
            self::decimal($paidCents), self::decimal($previousBalanceCents),
            self::decimal($previousBalanceCents + $remainingBalanceCents),
            $journalId, $userId,
        ]);
        $accountUpdate = $db->prepare(
            'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
        );
        $accountUpdate->execute([self::decimal($paidCents), $userId, $payment['financial_account_id']]);
    }

    private static function nextNumber(PDO $db, int $branchId, string $type, string $prefix, string $branchCode, string $period): string
    {
        $insert = $db->prepare(
            'INSERT INTO document_sequences (branch_id, doc_type, period_key, last_number) '
            . 'VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $insert->execute([$branchId, $type, $period]);
        $select = $db->prepare(
            'SELECT id, last_number FROM document_sequences WHERE branch_id = ? AND doc_type = ? AND period_key = ? FOR UPDATE'
        );
        $select->execute([$branchId, $type, $period]);
        $sequence = $select->fetch(PDO::FETCH_ASSOC);
        if ($sequence === false) {
            throw new RuntimeException('Unable to allocate a document number.');
        }
        $next = (int) $sequence['last_number'] + 1;
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->execute([$next, (int) $sequence['id']]);
        return $prefix . '-' . strtoupper($branchCode) . '-' . str_replace('-', '', $period)
            . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function date(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Enter a valid sale date.');
        }
        return $value;
    }

    private static function positiveInteger(mixed $value): int
    {
        if (!is_string($value) && !is_int($value) || !preg_match('/^\d+$/', (string) $value) || (int) $value <= 0) {
            throw new InvalidArgumentException('A sale line contains an invalid product.');
        }
        return (int) $value;
    }

    private static function quantityMilli(mixed $value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/', $value)) {
            throw new InvalidArgumentException('Enter a valid product quantity.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $qty = (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
        if ($qty <= 0) {
            throw new InvalidArgumentException('Product quantity must be greater than zero.');
        }
        return $qty;
    }

    private static function moneyCents(mixed $value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('A sale amount is invalid.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    private static function lineTotalCents(int $priceCents, int $qtyMilli): int
    {
        return (int) round($priceCents * ($qtyMilli / 1000), 0, PHP_ROUND_HALF_UP);
    }

    private static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function requiresWholeQuantity(bool $serialized, string $unitCode): bool
    {
        return $serialized || in_array(strtolower($unitCode), ['pc', 'pcs', 'piece', 'pieces', 'unit', 'units'], true);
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
