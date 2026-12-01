<?php
declare(strict_types=1);

final class ExchangeService
{
    public static function create(mysqli $db, int $userId, int $branchId, array $input): array
    {
        $customerId = self::positiveId($input['customer_id'] ?? null, 'Choose a customer.');
        $categoryId = self::positiveId($input['trade_in_category_id'] ?? null, 'Choose the trade-in item category.');
        $replacementProductId = self::positiveId($input['replacement_product_id'] ?? null, 'Choose a replacement product.');
        $tradeInDescription = trim((string) ($input['trade_in_description'] ?? ''));
        $condition = trim((string) ($input['condition'] ?? ''));
        $serialNo = strtoupper(trim((string) ($input['serial_no'] ?? '')));
        $notes = trim((string) ($input['notes'] ?? ''));
        $referenceNo = trim((string) ($input['reference_no'] ?? ''));
        $appraisalCents = self::moneyCents($input['trade_in_value'] ?? null);
        $financialAccountId = (int) ($input['financial_account_id'] ?? 0);

        if ($tradeInDescription === '' || strlen($tradeInDescription) > 200) {
            throw new InvalidArgumentException('Enter an item description no longer than 200 characters.');
        }
        if ($condition === '' || strlen($condition) > 300) {
            throw new InvalidArgumentException('Enter the returned item condition (up to 300 characters).');
        }
        if (strlen($serialNo) > 40) {
            throw new InvalidArgumentException('Serial number or IMEI must be no longer than 40 characters.');
        }
        if (strlen($notes) > 500 || strlen($referenceNo) > 60) {
            throw new InvalidArgumentException('Notes or payment reference is too long.');
        }
        if ($appraisalCents <= 0) {
            throw new InvalidArgumentException('Enter an agreed trade-in value greater than zero.');
        }

        $db->begin_transaction();
        try {
            $customerStatement = $db->prepare(
                "SELECT id, current_balance FROM customers "
                . "WHERE id = ? AND status = 'active' AND deleted_at IS NULL FOR UPDATE"
            );
            $customerStatement->bind_param('i', $customerId);
            $customerStatement->execute();
            $customer = $customerStatement->get_result()->fetch_assoc();
            $customerStatement->close();
            if ($customer === null) {
                throw new InvalidArgumentException('The selected customer is no longer active.');
            }

            $branchStatement = $db->prepare(
                "SELECT b.code, w.id AS warehouse_id FROM branches b "
                . "JOIN warehouses w ON w.branch_id = b.id AND w.status = 'active' "
                . "WHERE b.id = ? AND b.status = 'active' "
                . 'ORDER BY w.is_default DESC, w.id LIMIT 1'
            );
            $branchStatement->bind_param('i', $branchId);
            $branchStatement->execute();
            $branch = $branchStatement->get_result()->fetch_assoc();
            $branchStatement->close();
            if ($branch === null) {
                throw new RuntimeException('The selected branch has no active warehouse.');
            }
            $warehouseId = (int) $branch['warehouse_id'];

            $categoryStatement = $db->prepare(
                "SELECT id, is_serialized_default FROM categories WHERE id = ? AND status = 'active' LIMIT 1"
            );
            $categoryStatement->bind_param('i', $categoryId);
            $categoryStatement->execute();
            $category = $categoryStatement->get_result()->fetch_assoc();
            $categoryStatement->close();
            if ($category === null) {
                throw new InvalidArgumentException('The selected trade-in category is no longer active.');
            }
            if ((bool) $category['is_serialized_default'] && $serialNo === '') {
                throw new InvalidArgumentException('A serial number or IMEI is required for this trade-in category.');
            }
            if ($serialNo !== '') {
                $serialStatement = $db->prepare('SELECT id FROM inventory_units WHERE serial_no = ? LIMIT 1 FOR UPDATE');
                $serialStatement->bind_param('s', $serialNo);
                $serialStatement->execute();
                $serialExists = $serialStatement->get_result()->num_rows > 0;
                $serialStatement->close();
                if ($serialExists) {
                    throw new InvalidArgumentException('That serial number or IMEI is already recorded in inventory.');
                }
            }

            $unitResult = $db->query("SELECT id FROM units WHERE code = 'pcs' AND status = 'active' LIMIT 1");
            $unit = $unitResult->fetch_assoc();
            if ($unit === null) {
                throw new RuntimeException('An active pieces unit is required for trade-in inventory.');
            }
            $unitId = (int) $unit['id'];
            $tradeInMethodResult = $db->query(
                "SELECT id FROM payment_methods WHERE code = 'trade_in' AND status = 'active' LIMIT 1"
            );
            $tradeInMethod = $tradeInMethodResult->fetch_assoc();
            if ($tradeInMethod === null) {
                throw new RuntimeException('An active trade-in payment method is required.');
            }
            $tradeInPaymentMethodId = (int) $tradeInMethod['id'];

            $replacementStatement = $db->prepare(
                "SELECT p.id, p.name, p.item_condition, p.is_serialized, p.warranty_months, "
                . "COALESCE(bp.retail_price_override, p.retail_price) AS selling_price "
                . "FROM products p LEFT JOIN branch_products bp "
                . 'ON bp.product_id = p.id AND bp.branch_id = ? '
                . "WHERE p.id = ? AND p.status = 'active' AND p.product_kind = 'stock' "
                . 'AND (bp.is_active IS NULL OR bp.is_active = 1) FOR UPDATE'
            );
            $replacementStatement->bind_param('ii', $branchId, $replacementProductId);
            $replacementStatement->execute();
            $replacement = $replacementStatement->get_result()->fetch_assoc();
            $replacementStatement->close();
            if ($replacement === null) {
                throw new InvalidArgumentException('The selected replacement is not available at this branch.');
            }
            $replacementPriceCents = self::moneyCents($replacement['selling_price']);
            if ($replacementPriceCents <= 0) {
                throw new InvalidArgumentException('The replacement item must have a positive branch selling price.');
            }

            $balanceStatement = $db->prepare(
                'SELECT qty_on_hand, avg_cost FROM stock_balances '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? FOR UPDATE'
            );
            $balanceStatement->bind_param('iii', $warehouseId, $replacementProductId, $branchId);
            $balanceStatement->execute();
            $replacementBalance = $balanceStatement->get_result()->fetch_assoc();
            $balanceStatement->close();
            if ($replacementBalance === null || (float) $replacementBalance['qty_on_hand'] < 1) {
                throw new InvalidArgumentException('The replacement item is out of stock at this branch.');
            }

            $replacementUnitId = null;
            if ((bool) $replacement['is_serialized']) {
                $unitStatement = $db->prepare(
                    "SELECT id, unit_cost FROM inventory_units "
                    . "WHERE product_id = ? AND branch_id = ? AND warehouse_id = ? AND status = 'in_stock' "
                    . 'ORDER BY id LIMIT 1 FOR UPDATE'
                );
                $unitStatement->bind_param('iii', $replacementProductId, $branchId, $warehouseId);
                $unitStatement->execute();
                $replacementUnit = $unitStatement->get_result()->fetch_assoc();
                $unitStatement->close();
                if ($replacementUnit === null) {
                    throw new InvalidArgumentException('No serialized replacement unit is available in this warehouse.');
                }
                $replacementUnitId = (int) $replacementUnit['id'];
                $replacementUnitCost = (float) $replacementUnit['unit_cost'];
            } else {
                $replacementUnitCost = (float) $replacementBalance['avg_cost'];
            }
            if ($replacementUnitId !== null && $replacementUnitCost <= 0) {
                throw new InvalidArgumentException('The serialized replacement unit must have a recorded positive cost.');
            }
            if ($replacementUnitCost <= 0) {
                $costStatement = $db->prepare('SELECT last_cost FROM products WHERE id = ?');
                $costStatement->bind_param('i', $replacementProductId);
                $costStatement->execute();
                $replacementUnitCost = (float) $costStatement->get_result()->fetch_column();
                $costStatement->close();
            }
            if ($replacementUnitCost <= 0) {
                throw new InvalidArgumentException('The replacement item must have a recorded positive inventory cost.');
            }
            $differenceCents = $replacementPriceCents - $appraisalCents;
            $settlement = $differenceCents > 0
                ? 'customer_pays'
                : ($differenceCents < 0 ? 'store_refunds' : 'even');
            $account = null;
            $settlementPaymentMethodId = 0;
            if ($differenceCents !== 0) {
                if ($financialAccountId <= 0) {
                    throw new InvalidArgumentException('Select the financial account used to settle the difference.');
                }
                $accountStatement = $db->prepare(
                    "SELECT fa.id, fa.branch_id, fa.current_balance, fa.gl_account_id, pm.id AS payment_method_id, "
                    . 'pm.requires_reference, pm.name AS payment_method_name '
                    . 'FROM financial_accounts fa JOIN payment_methods pm ON pm.id = fa.payment_method_id '
                    . "WHERE fa.id = ? AND fa.status = 'active' AND pm.status = 'active' "
                    . 'AND (fa.branch_id = ? OR fa.branch_id IS NULL) FOR UPDATE'
                );
                $accountStatement->bind_param('ii', $financialAccountId, $branchId);
                $accountStatement->execute();
                $account = $accountStatement->get_result()->fetch_assoc();
                $accountStatement->close();
                if ($account === null) {
                    throw new InvalidArgumentException('The selected settlement account is not active for this branch.');
                }
                $settlementPaymentMethodId = (int) $account['payment_method_id'];
                if ((bool) $account['requires_reference'] && $referenceNo === '') {
                    throw new InvalidArgumentException('A reference number is required for the selected payment method.');
                }
                if ($differenceCents < 0 && (int) round((float) $account['current_balance'] * 100) < abs($differenceCents)) {
                    throw new InvalidArgumentException('The selected account does not have enough balance for the refund.');
                }
            }

            $tradeInSku = self::nextNumber($db, $branchId, 'trade_in_sku', 'TI', (string) $branch['code']);
            $tradeInValue = self::decimal($appraisalCents);
            $serialized = $serialNo !== '' || (bool) $category['is_serialized_default'] ? 1 : 0;
            $productStatement = $db->prepare(
                "INSERT INTO products "
                . '(sku, name, category_id, unit_id, item_condition, product_kind, is_serialized, '
                . 'retail_price, wholesale_price, last_cost, description, status, created_by) '
                . "VALUES (?, ?, ?, ?, 'trade_in', 'stock', ?, 0, 0, ?, ?, 'active', ?)"
            );
            $productStatement->bind_param(
                'ssiiidsi',
                $tradeInSku,
                $tradeInDescription,
                $categoryId,
                $unitId,
                $serialized,
                $tradeInValue,
                $condition,
                $userId
            );
            $productStatement->execute();
            $tradeInProductId = (int) $db->insert_id;
            $productStatement->close();

            $branchProductStatement = $db->prepare(
                'INSERT INTO branch_products (branch_id, product_id, reorder_level, is_active, created_by) '
                . 'VALUES (?, ?, 0, 1, ?)'
            );
            $branchProductStatement->bind_param('iii', $branchId, $tradeInProductId, $userId);
            $branchProductStatement->execute();
            $branchProductStatement->close();

            $tradeInInventoryUnitId = null;
            if ($serialized) {
                $inventoryUnitStatement = $db->prepare(
                    "INSERT INTO inventory_units "
                    . "(product_id, serial_no, branch_id, warehouse_id, status, unit_cost, acquired_via, acquired_on, created_by) "
                    . "VALUES (?, ?, ?, ?, 'in_stock', ?, 'trade_in', CURRENT_DATE(), ?)"
                );
                $inventoryUnitStatement->bind_param(
                    'isiidi',
                    $tradeInProductId,
                    $serialNo,
                    $branchId,
                    $warehouseId,
                    $tradeInValue,
                    $userId
                );
                $inventoryUnitStatement->execute();
                $tradeInInventoryUnitId = (int) $db->insert_id;
                $inventoryUnitStatement->close();
            }

            $intakeNo = self::nextNumber($db, $branchId, 'device_intake', 'INT', (string) $branch['code']);
            $intakeNotes = 'Condition: ' . $condition;
            if ($notes !== '') {
                $intakeNotes .= "\nAppraisal notes: " . $notes;
            }
            $intakeUuid = self::uuid();
            $intakeStatement = $db->prepare(
                "INSERT INTO device_intakes "
                . '(intake_no, branch_id, warehouse_id, intake_type, customer_id, product_id, inventory_unit_id, '
                . 'intake_date, condition_notes, initial_cost, resale_retail_price, resale_wholesale_price, status, created_by, request_uuid) '
                . "VALUES (?, ?, ?, 'trade_in', ?, ?, ?, CURRENT_DATE(), ?, ?, 0, 0, 'ready_for_sale', ?, ?)"
            );
            $intakeStatement->bind_param(
                'siiiiisdis',
                $intakeNo,
                $branchId,
                $warehouseId,
                $customerId,
                $tradeInProductId,
                $tradeInInventoryUnitId,
                $intakeNotes,
                $tradeInValue,
                $userId,
                $intakeUuid
            );
            $intakeStatement->execute();
            $intakeId = (int) $db->insert_id;
            $intakeStatement->close();

            $tradeInBalanceStatement = $db->prepare(
                'INSERT INTO stock_balances (warehouse_id, product_id, branch_id, qty_on_hand, avg_cost, last_movement_at) '
                . 'VALUES (?, ?, ?, 1, ?, NOW())'
            );
            $tradeInBalanceStatement->bind_param('iiid', $warehouseId, $tradeInProductId, $branchId, $tradeInValue);
            $tradeInBalanceStatement->execute();
            $tradeInBalanceStatement->close();

            $saleNo = self::nextNumber($db, $branchId, 'sale', 'SAL', (string) $branch['code']);
            $saleUuid = self::uuid();
            $replacementPrice = self::decimal($replacementPriceCents);
            $saleStatement = $db->prepare(
                "INSERT INTO sales "
                . '(sale_no, branch_id, warehouse_id, customer_id, sale_date, sale_datetime, source_type, price_level, '
                . 'subtotal, net_total, paid_amount, balance_amount, payment_status, status, notes, created_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, CURRENT_DATE(), NOW(), 'exchange', 'retail', ?, ?, ?, 0, 'paid', 'completed', ?, ?, ?)"
            );
            $saleStatement->bind_param(
                'siiidddsis',
                $saleNo,
                $branchId,
                $warehouseId,
                $customerId,
                $replacementPrice,
                $replacementPrice,
                $replacementPrice,
                $notes,
                $userId,
                $saleUuid
            );
            $saleStatement->execute();
            $saleId = (int) $db->insert_id;
            $saleStatement->close();

            $saleItemStatement = $db->prepare(
                "INSERT INTO sale_items "
                . '(sale_id, line_no, item_kind, product_id, inventory_unit_id, description, qty, list_price, '
                . 'unit_price, line_discount, line_total, unit_cost, warranty_months) '
                . "VALUES (?, 1, 'product', ?, ?, ?, 1, ?, ?, 0, ?, ?, ?)"
            );
            $saleItemStatement->bind_param(
                'iiisddddi',
                $saleId,
                $replacementProductId,
                $replacementUnitId,
                $replacement['name'],
                $replacementPrice,
                $replacementPrice,
                $replacementPrice,
                $replacementUnitCost,
                $replacement['warranty_months']
            );
            $saleItemStatement->execute();
            $saleItemId = (int) $db->insert_id;
            $saleItemStatement->close();

            $replacementBalanceAfter = (float) $replacementBalance['qty_on_hand'] - 1;
            $decreaseBalanceStatement = $db->prepare(
                'UPDATE stock_balances SET qty_on_hand = qty_on_hand - 1, last_movement_at = NOW() '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? AND qty_on_hand >= 1'
            );
            $decreaseBalanceStatement->bind_param('iii', $warehouseId, $replacementProductId, $branchId);
            $decreaseBalanceStatement->execute();
            if ($decreaseBalanceStatement->affected_rows !== 1) {
                throw new RuntimeException('Replacement stock changed while the exchange was being processed.');
            }
            $decreaseBalanceStatement->close();
            if ($replacementUnitId !== null) {
                $soldUnitStatement = $db->prepare(
                    "UPDATE inventory_units SET status = 'sold', updated_by = ? "
                    . "WHERE id = ? AND status = 'in_stock' AND branch_id = ? AND warehouse_id = ?"
                );
                $soldUnitStatement->bind_param('iiii', $userId, $replacementUnitId, $branchId, $warehouseId);
                $soldUnitStatement->execute();
                if ($soldUnitStatement->affected_rows !== 1) {
                    throw new RuntimeException('The selected serialized replacement unit is no longer in stock.');
                }
                $soldUnitStatement->close();
            }

            $exchangeNo = self::nextNumber($db, $branchId, 'exchange', 'EXC', (string) $branch['code']);
            $exchangeNotes = $notes === '' ? null : $notes;
            $exchangeStatement = $db->prepare(
                'INSERT INTO exchanges '
                . '(exchange_no, branch_id, customer_id, exchange_date, intake_id, sale_id, old_value, '
                . 'new_product_price, difference_amount, settlement, status, notes, created_by) '
                . "VALUES (?, ?, ?, CURRENT_DATE(), ?, ?, ?, ?, ?, ?, 'completed', ?, ?)"
            );
            $tradeInAmount = self::decimal($appraisalCents);
            $difference = self::decimal($differenceCents);
            $exchangeStatement->bind_param(
                'siiiidddssi',
                $exchangeNo,
                $branchId,
                $customerId,
                $intakeId,
                $saleId,
                $tradeInAmount,
                $replacementPrice,
                $difference,
                $settlement,
                $exchangeNotes,
                $userId
            );
            $exchangeStatement->execute();
            $exchangeId = (int) $db->insert_id;
            $exchangeStatement->close();

            $movementStatement = $db->prepare(
                'INSERT INTO stock_movements '
                . '(branch_id, warehouse_id, product_id, inventory_unit_id, movement_type, qty_change, unit_cost, '
                . 'balance_after, ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'exchange\', ?, ?, CURRENT_DATE(), ?, ?)'
            );
            $intakeQty = 1.0;
            $tradeInBalanceAfter = 1.0;
            $movementType = 'device_intake_in';
            $movementNotes = 'Trade-in received: ' . $tradeInDescription;
            $movementStatement->bind_param(
                'iiiisdddiisi',
                $branchId,
                $warehouseId,
                $tradeInProductId,
                $tradeInInventoryUnitId,
                $movementType,
                $intakeQty,
                $tradeInValue,
                $tradeInBalanceAfter,
                $exchangeId,
                $intakeId,
                $movementNotes,
                $userId
            );
            $movementStatement->execute();

            $movementType = 'sale_out';
            $saleQty = -1.0;
            $movementNotes = 'Replacement item issued for exchange ' . $exchangeNo;
            $movementStatement->bind_param(
                'iiiisdddiisi',
                $branchId,
                $warehouseId,
                $replacementProductId,
                $replacementUnitId,
                $movementType,
                $saleQty,
                $replacementUnitCost,
                $replacementBalanceAfter,
                $exchangeId,
                $saleItemId,
                $movementNotes,
                $userId
            );
            $movementStatement->execute();
            $movementStatement->close();

            $customerBalance = (float) $customer['current_balance'];
            $tradeInCreditCents = min($appraisalCents, $replacementPriceCents);
            $tradeInPaymentId = self::createPayment(
                $db,
                $branchId,
                (string) $branch['code'],
                $customerId,
                $saleId,
                $exchangeId,
                $tradeInPaymentMethodId,
                null,
                $tradeInCreditCents,
                'in',
                'trade_in_credit',
                $customerBalance,
                null,
                'Agreed trade-in credit for exchange ' . $exchangeNo,
                $userId
            );
            self::allocatePayment($db, $tradeInPaymentId, $saleId, $tradeInCreditCents);

            $settlementPaymentId = null;
            if ($differenceCents > 0) {
                $settlementPaymentId = self::createPayment(
                    $db,
                    $branchId,
                    (string) $branch['code'],
                    $customerId,
                    $saleId,
                    $exchangeId,
                    $settlementPaymentMethodId,
                    $financialAccountId,
                    $differenceCents,
                    'in',
                    'sale',
                    $customerBalance,
                    $referenceNo,
                    'Exchange balance received: ' . $exchangeNo,
                    $userId
                );
                self::allocatePayment($db, $settlementPaymentId, $saleId, $differenceCents);
            } elseif ($differenceCents < 0) {
                $settlementPaymentId = self::createPayment(
                    $db,
                    $branchId,
                    (string) $branch['code'],
                    $customerId,
                    $saleId,
                    $exchangeId,
                    $settlementPaymentMethodId,
                    $financialAccountId,
                    abs($differenceCents),
                    'out',
                    'refund',
                    $customerBalance,
                    $referenceNo,
                    'Trade-in value refund: ' . $exchangeNo,
                    $userId
                );
            }

            if ($differenceCents !== 0) {
                $accountDelta = self::decimal(abs($differenceCents));
                $accountStatement = $db->prepare(
                    'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
                );
                $signedDelta = $differenceCents > 0 ? $accountDelta : -$accountDelta;
                $accountStatement->bind_param('dii', $signedDelta, $userId, $financialAccountId);
                $accountStatement->execute();
                $accountStatement->close();
            }

            $journalId = self::createJournal(
                $db,
                $branchId,
                (string) $branch['code'],
                $userId,
                $exchangeId,
                $exchangeNo,
                $customerId,
                $replacement['item_condition'],
                $replacementUnitCost,
                $replacementPriceCents,
                $appraisalCents,
                $differenceCents,
                $account
            );

            $linkStatement = $db->prepare(
                'UPDATE exchanges SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
            );
            $linkStatement->bind_param('iii', $journalId, $userId, $exchangeId);
            $linkStatement->execute();
            $linkStatement->close();
            $linkStatement = $db->prepare(
                'UPDATE sales SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
            );
            $linkStatement->bind_param('iii', $journalId, $userId, $saleId);
            $linkStatement->execute();
            $linkStatement->close();
            $linkStatement = $db->prepare(
                'UPDATE device_intakes SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
            );
            $linkStatement->bind_param('iii', $journalId, $userId, $intakeId);
            $linkStatement->execute();
            $linkStatement->close();
            $linkStatement = $db->prepare(
                'UPDATE customer_payments SET journal_entry_id = ?, updated_by = ? WHERE exchange_id = ?'
            );
            $linkStatement->bind_param('iii', $journalId, $userId, $exchangeId);
            $linkStatement->execute();
            $linkStatement->close();

            self::audit($db, $userId, $branchId, $exchangeId, [
                'exchange_no' => $exchangeNo,
                'customer_id' => $customerId,
                'intake_id' => $intakeId,
                'sale_id' => $saleId,
                'trade_in_value' => $tradeInAmount,
                'replacement_price' => $replacementPrice,
                'difference' => $difference,
                'settlement' => $settlement,
                'payment_id' => $settlementPaymentId,
                'appraised_by' => $userId,
            ]);

            $db->commit();
            return [
                'exchange_id' => $exchangeId,
                'exchange_no' => $exchangeNo,
                'settlement' => $settlement,
                'difference' => $difference,
            ];
        } catch (Throwable $exception) {
            $db->rollback();
            throw $exception;
        }
    }

    public static function cancel(mysqli $db, int $userId, int $branchId, array $input): array
    {
        $exchangeId = self::positiveId($input['exchange_id'] ?? null, 'Choose an exchange to cancel.');
        $reason = trim((string) ($input['cancel_reason'] ?? ''));
        $refundAccountId = (int) ($input['refund_account_id'] ?? 0);
        $refundReference = trim((string) ($input['refund_reference_no'] ?? ''));
        $replacementReturned = ($input['replacement_returned'] ?? '') === '1';
        $refundReceived = ($input['refund_received'] ?? '') === '1';

        if ($reason === '' || strlen($reason) > 255) {
            throw new InvalidArgumentException('Enter a cancellation reason (up to 255 characters).');
        }
        if (strlen($refundReference) > 60) {
            throw new InvalidArgumentException('Refund reimbursement reference must be no longer than 60 characters.');
        }
        if (!$replacementReturned) {
            throw new InvalidArgumentException('Confirm that the replacement and returned item are physically available.');
        }

        $db->begin_transaction();
        try {
            $exchangeStatement = $db->prepare(
                'SELECT e.id, e.exchange_no, e.branch_id, e.customer_id, e.sale_id, e.intake_id, '
                . 'e.old_value, e.new_product_price, e.difference_amount, e.status, e.journal_entry_id, '
                . 'b.code AS branch_code, di.product_id AS intake_product_id, '
                . 'di.inventory_unit_id AS intake_unit_id, di.warehouse_id, si.product_id AS sale_product_id, '
                . 'si.inventory_unit_id AS sale_unit_id, si.id AS sale_item_id, si.unit_cost, s.sale_no '
                . 'FROM exchanges e JOIN device_intakes di ON di.id = e.intake_id '
                . 'JOIN sales s ON s.id = e.sale_id '
                . 'JOIN branches b ON b.id = e.branch_id '
                . 'JOIN sale_items si ON si.sale_id = s.id AND si.line_no = 1 '
                . 'WHERE e.id = ? AND e.branch_id = ? FOR UPDATE'
            );
            $exchangeStatement->bind_param('ii', $exchangeId, $branchId);
            $exchangeStatement->execute();
            $exchange = $exchangeStatement->get_result()->fetch_assoc();
            $exchangeStatement->close();
            if ($exchange === null || $exchange['status'] !== 'completed') {
                throw new InvalidArgumentException('The exchange was not found or has already been cancelled.');
            }
            if (empty($exchange['journal_entry_id'])) {
                throw new RuntimeException('The exchange has no posted journal entry to reverse.');
            }

            $differenceCents = self::moneyCents((string) abs((float) $exchange['difference_amount']));
            if ((float) $exchange['difference_amount'] < 0) {
                $differenceCents *= -1;
            }

            $warehouseId = (int) $exchange['warehouse_id'];
            $intakeProductId = (int) $exchange['intake_product_id'];
            $saleProductId = (int) $exchange['sale_product_id'];
            $intakeMovementId = self::exchangeMovementId(
                $db,
                $exchangeId,
                $intakeProductId,
                'device_intake_in'
            );
            $saleMovementId = self::exchangeMovementId(
                $db,
                $exchangeId,
                $saleProductId,
                'sale_out'
            );
            self::assertNoLaterInventoryMovement($db, $intakeProductId, $warehouseId, $intakeMovementId);

            $intakeBalanceStatement = $db->prepare(
                'SELECT qty_on_hand FROM stock_balances '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? FOR UPDATE'
            );
            $intakeBalanceStatement->bind_param('iii', $warehouseId, $intakeProductId, $branchId);
            $intakeBalanceStatement->execute();
            $intakeBalance = $intakeBalanceStatement->get_result()->fetch_assoc();
            $intakeBalanceStatement->close();
            if ($intakeBalance === null || (float) $intakeBalance['qty_on_hand'] < 1) {
                throw new RuntimeException('The trade-in item is no longer available to return to the customer.');
            }

            $saleBalanceStatement = $db->prepare(
                'SELECT qty_on_hand FROM stock_balances '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? FOR UPDATE'
            );
            $saleBalanceStatement->bind_param('iii', $warehouseId, $saleProductId, $branchId);
            $saleBalanceStatement->execute();
            $saleBalance = $saleBalanceStatement->get_result()->fetch_assoc();
            $saleBalanceStatement->close();
            if ($saleBalance === null) {
                throw new RuntimeException('The replacement item stock record is missing.');
            }

            $intakeBalanceAfter = (float) $intakeBalance['qty_on_hand'] - 1;
            $decreaseIntakeStatement = $db->prepare(
                'UPDATE stock_balances SET qty_on_hand = qty_on_hand - 1, last_movement_at = NOW() '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? AND qty_on_hand >= 1'
            );
            $decreaseIntakeStatement->bind_param('iii', $warehouseId, $intakeProductId, $branchId);
            $decreaseIntakeStatement->execute();
            if ($decreaseIntakeStatement->affected_rows !== 1) {
                throw new RuntimeException('Trade-in stock changed while cancellation was being processed.');
            }
            $decreaseIntakeStatement->close();

            if ($exchange['intake_unit_id'] !== null) {
                $intakeUnitId = (int) $exchange['intake_unit_id'];
                $removeIntakeUnit = $db->prepare(
                    "UPDATE inventory_units SET status = 'written_off', updated_by = ? "
                    . "WHERE id = ? AND status = 'in_stock' AND branch_id = ? AND warehouse_id = ?"
                );
                $removeIntakeUnit->bind_param('iiii', $userId, $intakeUnitId, $branchId, $warehouseId);
                $removeIntakeUnit->execute();
                if ($removeIntakeUnit->affected_rows !== 1) {
                    throw new RuntimeException('The serialized trade-in item is no longer available to return.');
                }
                $removeIntakeUnit->close();
            }

            $increaseSaleStatement = $db->prepare(
                'UPDATE stock_balances SET qty_on_hand = qty_on_hand + 1, last_movement_at = NOW() '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ?'
            );
            $increaseSaleStatement->bind_param('iii', $warehouseId, $saleProductId, $branchId);
            $increaseSaleStatement->execute();
            if ($increaseSaleStatement->affected_rows !== 1) {
                throw new RuntimeException('Replacement stock changed while cancellation was being processed.');
            }
            $increaseSaleStatement->close();

            if ($exchange['sale_unit_id'] !== null) {
                $saleUnitId = (int) $exchange['sale_unit_id'];
                self::assertNoLaterUnitMovement($db, $saleUnitId, $saleMovementId);
                $restoreSaleUnit = $db->prepare(
                    "UPDATE inventory_units SET status = 'in_stock', updated_by = ? "
                    . "WHERE id = ? AND status = 'sold' AND branch_id = ? AND warehouse_id = ?"
                );
                $restoreSaleUnit->bind_param('iiii', $userId, $saleUnitId, $branchId, $warehouseId);
                $restoreSaleUnit->execute();
                if ($restoreSaleUnit->affected_rows !== 1) {
                    throw new RuntimeException('The serialized replacement item cannot be restored to stock.');
                }
                $restoreSaleUnit->close();
            }

            $reimbursementPaymentId = null;
            if ($differenceCents < 0) {
                if (!$refundReceived) {
                    throw new InvalidArgumentException(
                        'Confirm receipt of the original refund before cancelling this exchange.'
                    );
                }
                $refundStatement = $db->prepare(
                    "SELECT id, financial_account_id, payment_method_id FROM customer_payments "
                    . "WHERE exchange_id = ? AND purpose = 'refund' AND direction = 'out' "
                    . "AND status = 'posted' FOR UPDATE"
                );
                $refundStatement->bind_param('i', $exchangeId);
                $refundStatement->execute();
                $refund = $refundStatement->get_result()->fetch_assoc();
                $refundStatement->close();
                if ($refund === null || (int) $refund['financial_account_id'] !== $refundAccountId) {
                    throw new InvalidArgumentException(
                        'Select the original refund account so the reimbursement reverses the correct account.'
                    );
                }
                $accountStatement = $db->prepare(
                    "SELECT fa.id, fa.branch_id, fa.payment_method_id, fa.current_balance, pm.requires_reference "
                    . 'FROM financial_accounts fa JOIN payment_methods pm ON pm.id = fa.payment_method_id '
                    . "WHERE fa.id = ? AND fa.status = 'active' AND pm.status = 'active' "
                    . 'AND (fa.branch_id = ? OR fa.branch_id IS NULL) FOR UPDATE'
                );
                $accountStatement->bind_param('ii', $refundAccountId, $branchId);
                $accountStatement->execute();
                $refundAccount = $accountStatement->get_result()->fetch_assoc();
                $accountStatement->close();
                if ($refundAccount === null) {
                    throw new InvalidArgumentException('The original refund account is no longer active.');
                }
                if ((bool) $refundAccount['requires_reference'] && $refundReference === '') {
                    throw new InvalidArgumentException('Enter the reimbursement reference for this payment method.');
                }
                $reimbursementPaymentId = self::recordRefundReimbursement(
                    $db,
                    $exchange,
                    $refundAccount,
                    $differenceCents * -1,
                    $refundReference,
                    $reason,
                    $userId
                );
                $accountStatement = $db->prepare(
                    'UPDATE financial_accounts SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
                );
                $refundAmount = self::decimal(abs($differenceCents));
                $accountStatement->bind_param('dii', $refundAmount, $userId, $refundAccountId);
                $accountStatement->execute();
                $accountStatement->close();
            } elseif ($differenceCents > 0) {
                $paymentStatement = $db->prepare(
                    "SELECT id, financial_account_id, amount FROM customer_payments "
                    . "WHERE exchange_id = ? AND purpose = 'sale' AND direction = 'in' "
                    . "AND status = 'posted' FOR UPDATE"
                );
                $paymentStatement->bind_param('i', $exchangeId);
                $paymentStatement->execute();
                $payment = $paymentStatement->get_result()->fetch_assoc();
                $paymentStatement->close();
                if ($payment === null || $payment['financial_account_id'] === null) {
                    throw new RuntimeException('The customer settlement payment is missing.');
                }
                if ((int) round((float) $payment['amount'] * 100) !== $differenceCents) {
                    throw new RuntimeException('The settlement payment amount does not match the exchange.');
                }
                $accountStatement = $db->prepare(
                    'SELECT current_balance FROM financial_accounts WHERE id = ? FOR UPDATE'
                );
                $financialAccountId = (int) $payment['financial_account_id'];
                $accountStatement->bind_param('i', $financialAccountId);
                $accountStatement->execute();
                $financialAccount = $accountStatement->get_result()->fetch_assoc();
                $accountStatement->close();
                if (
                    $financialAccount === null
                    || (int) round((float) $financialAccount['current_balance'] * 100) < $differenceCents
                ) {
                    throw new RuntimeException(
                        'The settlement funds are no longer available; reconcile the account before cancellation.'
                    );
                }
                $amount = self::decimal($differenceCents);
                $accountStatement = $db->prepare(
                    'UPDATE financial_accounts SET current_balance = current_balance - ?, updated_by = ? WHERE id = ?'
                );
                $accountStatement->bind_param('dii', $amount, $userId, $financialAccountId);
                $accountStatement->execute();
                $accountStatement->close();

                $voidPayment = $db->prepare(
                    "UPDATE customer_payments SET status = 'voided', voided_by = ?, voided_at = NOW(), "
                    . 'void_reason = ?, updated_by = ? WHERE id = ? AND status = \'posted\''
                );
                $voidPayment->bind_param('isii', $userId, $reason, $userId, $payment['id']);
                $voidPayment->execute();
                $voidPayment->close();
            }

            $voidCredit = $db->prepare(
                "UPDATE customer_payments SET status = 'voided', voided_by = ?, voided_at = NOW(), "
                . "void_reason = ?, updated_by = ? WHERE exchange_id = ? AND purpose = 'trade_in_credit' "
                . "AND status = 'posted'"
            );
            $voidCredit->bind_param('isii', $userId, $reason, $userId, $exchangeId);
            $voidCredit->execute();
            $voidCredit->close();

            $replacementBalanceAfter = (float) $saleBalance['qty_on_hand'] + 1;
            self::insertCancellationMovements(
                $db,
                $exchange,
                $branchId,
                $warehouseId,
                $intakeProductId,
                $saleProductId,
                $exchange['intake_unit_id'] === null ? null : (int) $exchange['intake_unit_id'],
                $exchange['sale_unit_id'] === null ? null : (int) $exchange['sale_unit_id'],
                $intakeBalanceAfter,
                $replacementBalanceAfter,
                (float) $exchange['old_value'],
                (float) $exchange['unit_cost'],
                $userId,
                $reason
            );

            $reversalJournalId = self::reverseJournal(
                $db,
                $branchId,
                (string) $exchange['branch_code'],
                (string) $exchange['exchange_no'],
                $exchangeId,
                (int) $exchange['journal_entry_id'],
                $userId
            );
            $intakeStatus = $db->prepare(
                "UPDATE device_intakes SET status = 'cancelled', updated_by = ? WHERE id = ? AND status <> 'cancelled'"
            );
            $intakeStatus->bind_param('ii', $userId, $exchange['intake_id']);
            $intakeStatus->execute();
            $intakeStatus->close();

            $saleStatus = $db->prepare(
                "UPDATE sales SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), "
                . 'cancel_reason = ?, updated_by = ? WHERE id = ? AND status <> \'cancelled\''
            );
            $saleStatus->bind_param('isii', $userId, $reason, $userId, $exchange['sale_id']);
            $saleStatus->execute();
            $saleStatus->close();

            $exchangeStatus = $db->prepare(
                "UPDATE exchanges SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), "
                . 'cancel_reason = ?, reversal_journal_entry_id = ?, updated_by = ? '
                . "WHERE id = ? AND status = 'completed'"
            );
            $exchangeStatus->bind_param(
                'isiii',
                $userId,
                $reason,
                $reversalJournalId,
                $userId,
                $exchangeId
            );
            $exchangeStatus->execute();
            $exchangeStatus->close();

            if ($reimbursementPaymentId !== null) {
                $paymentJournal = $db->prepare(
                    'UPDATE customer_payments SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
                );
                $paymentJournal->bind_param('iii', $reversalJournalId, $userId, $reimbursementPaymentId);
                $paymentJournal->execute();
                $paymentJournal->close();
            }

            self::audit($db, $userId, $branchId, $exchangeId, [
                'exchange_no' => $exchange['exchange_no'],
                'status' => 'cancelled',
                'reason' => $reason,
                'reversal_journal_entry_id' => $reversalJournalId,
                'reimbursement_payment_id' => $reimbursementPaymentId,
            ]);

            $db->commit();
            return ['exchange_no' => (string) $exchange['exchange_no']];
        } catch (Throwable $exception) {
            $db->rollback();
            throw $exception;
        }
    }

    private static function exchangeMovementId(mysqli $db, int $exchangeId, int $productId, string $movementType): int
    {
        $statement = $db->prepare(
            'SELECT id FROM stock_movements WHERE ref_type = \'exchange\' AND ref_id = ? '
            . 'AND product_id = ? AND movement_type = ? ORDER BY id LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('iis', $exchangeId, $productId, $movementType);
        $statement->execute();
        $movement = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($movement === null) {
            throw new RuntimeException('An original exchange inventory movement is missing.');
        }

        return (int) $movement['id'];
    }

    private static function assertNoLaterInventoryMovement(
        mysqli $db,
        int $productId,
        int $warehouseId,
        int $originMovementId
    ): void {
        $statement = $db->prepare(
            'SELECT id FROM stock_movements WHERE product_id = ? AND warehouse_id = ? AND id > ? '
            . 'ORDER BY id LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('iii', $productId, $warehouseId, $originMovementId);
        $statement->execute();
        $hasLaterMovement = $statement->get_result()->num_rows > 0;
        $statement->close();
        if ($hasLaterMovement) {
            throw new RuntimeException(
                'Inventory for the returned item has changed since the exchange; reconcile it before cancellation.'
            );
        }
    }

    private static function assertNoLaterUnitMovement(mysqli $db, int $inventoryUnitId, int $originMovementId): void
    {
        $statement = $db->prepare(
            'SELECT id FROM stock_movements WHERE inventory_unit_id = ? AND id > ? ORDER BY id LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('ii', $inventoryUnitId, $originMovementId);
        $statement->execute();
        $hasLaterMovement = $statement->get_result()->num_rows > 0;
        $statement->close();
        if ($hasLaterMovement) {
            throw new RuntimeException('The serialized replacement has a later inventory movement.');
        }
    }

    private static function recordRefundReimbursement(
        mysqli $db,
        array $exchange,
        array $account,
        int $amountCents,
        string $referenceNo,
        string $reason,
        int $userId
    ): int {
        $branchId = (int) $exchange['branch_id'];
        $customerId = (int) $exchange['customer_id'];
        $paymentNo = self::nextNumber(
            $db,
            $branchId,
            'customer_payment',
            'PAY',
            (string) $exchange['branch_code']
        );
        $amount = self::decimal($amountCents);
        $notes = substr(
            'Refund reimbursement for cancelled exchange ' . $exchange['exchange_no'] . ': ' . $reason,
            0,
            255
        );
        $requestUuid = self::uuid();
        $statement = $db->prepare(
            'INSERT INTO customer_payments '
            . '(payment_no, branch_id, customer_id, payment_date, direction, purpose, exchange_id, '
            . 'payment_method_id, financial_account_id, amount, reference_no, notes, created_by, request_uuid) '
            . "VALUES (?, ?, ?, CURRENT_DATE(), 'in', 'debt_collection', ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $statement->bind_param(
            'siiiiidssis',
            $paymentNo,
            $branchId,
            $customerId,
            $exchange['id'],
            $account['payment_method_id'],
            $account['id'],
            $amount,
            $referenceNo,
            $notes,
            $userId,
            $requestUuid
        );
        $statement->execute();
        $paymentId = (int) $db->insert_id;
        $statement->close();

        return $paymentId;
    }

    private static function insertCancellationMovements(
        mysqli $db,
        array $exchange,
        int $branchId,
        int $warehouseId,
        int $intakeProductId,
        int $saleProductId,
        ?int $intakeUnitId,
        ?int $saleUnitId,
        float $intakeBalanceAfter,
        float $replacementBalanceAfter,
        float $intakeUnitCost,
        float $replacementUnitCost,
        int $userId,
        string $reason
    ): void {
        $statement = $db->prepare(
            "INSERT INTO stock_movements "
            . '(branch_id, warehouse_id, product_id, inventory_unit_id, movement_type, qty_change, unit_cost, '
            . 'balance_after, ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
            . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'exchange_cancel', ?, ?, CURRENT_DATE(), ?, ?)"
        );
        $movementType = 'cancel_out';
        $quantity = -1.0;
        $notes = substr('Trade-in returned to customer: ' . $reason, 0, 255);
        $statement->bind_param(
            'iiiisdddiisi',
            $branchId,
            $warehouseId,
            $intakeProductId,
            $intakeUnitId,
            $movementType,
            $quantity,
            $intakeUnitCost,
            $intakeBalanceAfter,
            $exchange['id'],
            $exchange['intake_id'],
            $notes,
            $userId
        );
        $statement->execute();

        $movementType = 'cancel_in';
        $quantity = 1.0;
        $notes = substr('Replacement item returned to stock: ' . $reason, 0, 255);
        $statement->bind_param(
            'iiiisdddiisi',
            $branchId,
            $warehouseId,
            $saleProductId,
            $saleUnitId,
            $movementType,
            $quantity,
            $replacementUnitCost,
            $replacementBalanceAfter,
            $exchange['id'],
            $exchange['sale_id'],
            $notes,
            $userId
        );
        $statement->execute();
        $statement->close();
    }

    private static function reverseJournal(
        mysqli $db,
        int $branchId,
        string $branchCode,
        string $exchangeNo,
        int $exchangeId,
        int $originalJournalId,
        int $userId
    ): int {
        $sourceStatement = $db->prepare(
            'SELECT id, status FROM journal_entries WHERE id = ? AND branch_id = ? FOR UPDATE'
        );
        $sourceStatement->bind_param('ii', $originalJournalId, $branchId);
        $sourceStatement->execute();
        $source = $sourceStatement->get_result()->fetch_assoc();
        $sourceStatement->close();
        if ($source === null || $source['status'] !== 'posted') {
            throw new RuntimeException('The exchange journal is missing or has already been reversed.');
        }

        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode, date('Ymd'));
        $description = 'Reversal of trade-in exchange ' . $exchangeNo;
        $entryTotal = '0.00';
        $statement = $db->prepare(
            "INSERT INTO journal_entries "
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, reversal_of_id, total_amount, created_by) '
            . "VALUES (?, ?, CURRENT_DATE(), 'exchange_cancel', ?, ?, 'posted', ?, ?, ?)"
        );
        $statement->bind_param(
            'siisidi',
            $entryNo,
            $branchId,
            $exchangeId,
            $description,
            $originalJournalId,
            $entryTotal,
            $userId
        );
        $statement->execute();
        $reversalJournalId = (int) $db->insert_id;
        $statement->close();

        $lineQuery = $db->prepare(
            'SELECT gl_account_id, branch_id, financial_account_id, customer_id, supplier_id, technician_id, '
            . 'debit, credit, memo FROM journal_lines WHERE journal_entry_id = ? ORDER BY line_no'
        );
        $lineQuery->bind_param('i', $originalJournalId);
        $lineQuery->execute();
        $originalLines = $lineQuery->get_result()->fetch_all(MYSQLI_ASSOC);
        $lineQuery->close();
        if ($originalLines === []) {
            throw new RuntimeException('The exchange journal has no lines to reverse.');
        }

        $lineStatement = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, '
            . 'supplier_id, technician_id, debit, credit, memo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $lineNo = 0;
        $totalDebits = 0;
        $totalCredits = 0;
        foreach ($originalLines as $line) {
            $lineNo++;
            $debit = (string) $line['credit'];
            $credit = (string) $line['debit'];
            $totalDebits += (int) round((float) $debit * 100);
            $totalCredits += (int) round((float) $credit * 100);
            $memo = substr('Reversal: ' . (string) ($line['memo'] ?? ''), 0, 200);
            $lineStatement->bind_param(
                'iiiiiiiidds',
                $reversalJournalId,
                $lineNo,
                $line['gl_account_id'],
                $line['branch_id'],
                $line['financial_account_id'],
                $line['customer_id'],
                $line['supplier_id'],
                $line['technician_id'],
                $debit,
                $credit,
                $memo
            );
            $lineStatement->execute();
        }
        $lineStatement->close();
        if ($totalDebits !== $totalCredits) {
            throw new RuntimeException('The reversal journal entry is not balanced.');
        }

        $entryTotal = self::decimal($totalDebits);
        $totalStatement = $db->prepare('UPDATE journal_entries SET total_amount = ? WHERE id = ?');
        $totalStatement->bind_param('di', $entryTotal, $reversalJournalId);
        $totalStatement->execute();
        $totalStatement->close();

        $markReversed = $db->prepare(
            "UPDATE journal_entries SET status = 'reversed' WHERE id = ? AND status = 'posted'"
        );
        $markReversed->bind_param('i', $originalJournalId);
        $markReversed->execute();
        if ($markReversed->affected_rows !== 1) {
            throw new RuntimeException('The exchange journal changed while cancellation was in progress.');
        }
        $markReversed->close();

        return $reversalJournalId;
    }

    private static function createPayment(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $customerId,
        int $saleId,
        int $exchangeId,
        int $paymentMethodId,
        ?int $financialAccountId,
        int $amountCents,
        string $direction,
        string $purpose,
        float $customerBalance,
        ?string $referenceNo,
        string $notes,
        int $userId
    ): int {
        $paymentNo = self::nextNumber($db, $branchId, 'customer_payment', 'PAY', $branchCode);
        $amount = self::decimal($amountCents);
        $balance = $customerBalance;
        $requestUuid = self::uuid();
        $statement = $db->prepare(
            'INSERT INTO customer_payments '
            . '(payment_no, branch_id, customer_id, payment_date, direction, purpose, sale_id, exchange_id, '
            . 'payment_method_id, financial_account_id, amount, previous_balance, balance_after, reference_no, '
            . 'notes, created_by, request_uuid) '
            . 'VALUES (?, ?, ?, CURRENT_DATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->bind_param(
            'siissiiiidddssis',
            $paymentNo,
            $branchId,
            $customerId,
            $direction,
            $purpose,
            $saleId,
            $exchangeId,
            $paymentMethodId,
            $financialAccountId,
            $amount,
            $balance,
            $balance,
            $referenceNo,
            $notes,
            $userId,
            $requestUuid
        );
        $statement->execute();
        $paymentId = (int) $db->insert_id;
        $statement->close();

        return $paymentId;
    }

    private static function allocatePayment(mysqli $db, int $paymentId, int $saleId, int $amountCents): void
    {
        $amount = self::decimal($amountCents);
        $statement = $db->prepare(
            'INSERT INTO payment_allocations (payment_id, sale_id, amount) VALUES (?, ?, ?)'
        );
        $statement->bind_param('iid', $paymentId, $saleId, $amount);
        $statement->execute();
        $statement->close();
    }

    private static function createJournal(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $userId,
        int $exchangeId,
        string $exchangeNo,
        int $customerId,
        string $replacementCondition,
        float $replacementUnitCost,
        int $replacementPriceCents,
        int $tradeInValueCents,
        int $differenceCents,
        ?array $account
    ): int {
        $dateKey = date('Ymd');
        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode, $dateKey);
        $entryTotal = '0.00';
        $description = 'Trade-in exchange ' . $exchangeNo;
        $statement = $db->prepare(
            "INSERT INTO journal_entries "
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) '
            . "VALUES (?, ?, CURRENT_DATE(), 'exchange', ?, ?, ?, ?)"
        );
        $statement->bind_param('siisdi', $entryNo, $branchId, $exchangeId, $description, $entryTotal, $userId);
        $statement->execute();
        $journalId = (int) $db->insert_id;
        $statement->close();

        $accountIds = [];
        $result = $db->query(
            "SELECT code, id FROM gl_accounts WHERE code IN ('1100','1200','1210','4010','5010') "
            . "AND status = 'active' AND is_postable = 1"
        );
        while ($row = $result->fetch_assoc()) {
            $accountIds[$row['code']] = (int) $row['id'];
        }
        foreach (['1100', '1200', '1210', '4010', '5010'] as $requiredCode) {
            if (!isset($accountIds[$requiredCode])) {
                throw new RuntimeException('Required active general-ledger account is missing: ' . $requiredCode);
            }
        }

        $newInventoryAccount = $replacementCondition === 'new' ? $accountIds['1200'] : $accountIds['1210'];
        $unitCostCents = (int) round($replacementUnitCost * 100);
        $lines = [
            [$accountIds['1100'], null, $customerId, $replacementPriceCents, 0, 'Replacement item receivable'],
            [$accountIds['4010'], null, $customerId, 0, $replacementPriceCents, 'Replacement item revenue'],
            [$accountIds['1210'], null, null, $tradeInValueCents, 0, 'Trade-in inventory acquired at appraisal'],
            [$accountIds['1100'], null, $customerId, 0, $tradeInValueCents, 'Trade-in credit applied'],
        ];
        if ($unitCostCents > 0) {
            $lines[] = [$accountIds['5010'], null, null, $unitCostCents, 0, 'Replacement item cost of goods sold'];
            $lines[] = [$newInventoryAccount, null, null, 0, $unitCostCents, 'Replacement item inventory issued'];
        }
        if ($differenceCents > 0) {
            $lines[] = [
                (int) $account['gl_account_id'],
                (int) $account['id'],
                null,
                $differenceCents,
                0,
                'Additional customer payment',
            ];
            $lines[] = [$accountIds['1100'], null, $customerId, 0, $differenceCents, 'Exchange balance settled'];
        } elseif ($differenceCents < 0) {
            $refundCents = abs($differenceCents);
            $lines[] = [$accountIds['1100'], null, $customerId, $refundCents, 0, 'Trade-in refund payable'];
            $lines[] = [
                (int) $account['gl_account_id'],
                (int) $account['id'],
                null,
                0,
                $refundCents,
                'Refund paid to customer',
            ];
        }

        $lineStatement = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, customer_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $lineNo = 0;
        $totalDebits = 0;
        $totalCredits = 0;
        foreach ($lines as [$glAccountId, $financialAccountId, $lineCustomerId, $debitCents, $creditCents, $memo]) {
            $lineNo++;
            $debit = self::decimal((int) $debitCents);
            $credit = self::decimal((int) $creditCents);
            $totalDebits += (int) $debitCents;
            $totalCredits += (int) $creditCents;
            $lineStatement->bind_param(
                'iiiiiidds',
                $journalId,
                $lineNo,
                $glAccountId,
                $branchId,
                $financialAccountId,
                $lineCustomerId,
                $debit,
                $credit,
                $memo
            );
            $lineStatement->execute();
        }
        $lineStatement->close();

        if ($totalDebits !== $totalCredits) {
            throw new RuntimeException('The exchange journal entry is not balanced.');
        }

        $entryTotal = self::decimal($totalDebits);
        $totalStatement = $db->prepare('UPDATE journal_entries SET total_amount = ? WHERE id = ?');
        $totalStatement->bind_param('di', $entryTotal, $journalId);
        $totalStatement->execute();
        $totalStatement->close();

        return $journalId;
    }

    private static function audit(mysqli $db, int $userId, int $branchId, int $exchangeId, array $newValues): void
    {
        $action = 'create';
        $entityType = 'exchange';
        $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
            $exchangeId,
            $newJson,
            $ipAddress,
            $userAgent
        );
        $statement->execute();
        $statement->close();
    }

    private static function nextNumber(
        mysqli $db,
        int $branchId,
        string $documentType,
        string $prefix,
        string $branchCode,
        ?string $period = null
    ): string {
        $period = $period ?? date('Ym');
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
            throw new RuntimeException('Unable to allocate a document number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $sequenceId = (int) $sequence['id'];
        $update->bind_param('ii', $next, $sequenceId);
        $update->execute();
        $update->close();

        return $prefix . '-' . strtoupper($branchCode) . '-' . $period . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function positiveId(mixed $value, string $message): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            throw new InvalidArgumentException($message);
        }
        return $id;
    }

    private static function moneyCents(mixed $value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Enter a valid monetary amount with up to two decimals.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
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
