<?php
declare(strict_types=1);

final class QuotationService
{
    public static function create(PDO $db, int $userId, int $branchId, array $input): array
    {
        $customerName = trim(self::text($input['customer_name'] ?? ''));
        $terms = trim(self::text($input['terms'] ?? ''));
        $submittedItems = $input['items'] ?? null;

        if ($userId <= 0 || $branchId <= 0) {
            throw new InvalidArgumentException('Select a valid user and branch.');
        }
        if ($customerName === '' || strlen($customerName) > 150) {
            throw new InvalidArgumentException('Enter a customer name up to 150 characters.');
        }
        if (strlen($terms) > 10000) {
            throw new InvalidArgumentException('Quotation terms must be 10,000 characters or fewer.');
        }
        if (!is_array($submittedItems) || count($submittedItems) === 0 || count($submittedItems) > 50) {
            throw new InvalidArgumentException('Add between 1 and 50 product lines.');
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

            $items = self::priceItems($db, $branchId, $submittedItems);
            $subtotalCents = array_sum(array_column($items, 'line_total_cents'));
            self::assertMoneyRange($subtotalCents);

            $customer = self::findCustomer($db, $customerName);
            $period = date('Ym');
            $quotationNo = self::nextNumber($db, $branchId, 'quotation', 'QT', (string) $branch['code'], $period);
            $today = date('Y-m-d');
            $validUntil = date('Y-m-d', strtotime('+14 days'));
            $subtotal = self::decimal($subtotalCents);

            $insert = $db->prepare(
                "INSERT INTO quotations "
                . '(quotation_no, branch_id, customer_id, contact_name, quotation_date, valid_until, '
                . 'price_level, subtotal, discount_amount, net_total, terms, status, created_by, updated_by) '
                . "VALUES (?, ?, ?, ?, ?, ?, 'retail', ?, 0, ?, ?, 'draft', ?, ?)"
            );
            $insert->execute([
                $quotationNo,
                $branchId,
                $customer['id'],
                $customer['contact_name'],
                $today,
                $validUntil,
                $subtotal,
                $subtotal,
                $terms === '' ? null : $terms,
                $userId,
                $userId,
            ]);
            $quotationId = (int) $db->lastInsertId();

            $insertItem = $db->prepare(
                'INSERT INTO quotation_items '
                . '(quotation_id, line_no, product_id, qty, unit_price, line_total) VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($items as $index => $item) {
                $insertItem->execute([
                    $quotationId,
                    $index + 1,
                    $item['product_id'],
                    self::quantityDecimal($item['qty_milli']),
                    self::decimal($item['unit_price_cents']),
                    self::decimal($item['line_total_cents']),
                ]);
            }

            self::audit($db, $userId, $branchId, 'create', 'quotation', $quotationId, [
                'quotation_no' => $quotationNo,
                'customer_id' => $customer['id'],
                'item_count' => count($items),
                'net_total' => $subtotal,
                'status' => 'draft',
            ]);

            $db->commit();
            return ['quotation_id' => $quotationId, 'quotation_no' => $quotationNo];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public static function update(PDO $db, int $userId, int $quotationId, int $branchId, array $input): array
    {
        $customerName = trim(self::text($input['customer_name'] ?? ''));
        $terms = trim(self::text($input['terms'] ?? ''));
        $submittedItems = $input['items'] ?? null;

        if ($userId <= 0 || $quotationId <= 0 || $branchId <= 0) {
            throw new InvalidArgumentException('Choose a valid quotation and branch.');
        }
        if ($customerName === '' || strlen($customerName) > 150) {
            throw new InvalidArgumentException('Enter a customer name up to 150 characters.');
        }
        if (strlen($terms) > 10000) {
            throw new InvalidArgumentException('Quotation terms must be 10,000 characters or fewer.');
        }
        if (!is_array($submittedItems) || count($submittedItems) === 0 || count($submittedItems) > 50) {
            throw new InvalidArgumentException('Add between 1 and 50 product lines.');
        }

        $db->beginTransaction();
        try {
            $quoteQuery = $db->prepare(
                'SELECT q.id, q.quotation_no, q.branch_id, q.status, q.converted_sale_id '
                . 'FROM quotations q WHERE q.id = ? LIMIT 1 FOR UPDATE'
            );
            $quoteQuery->execute([$quotationId]);
            $quote = $quoteQuery->fetch(PDO::FETCH_ASSOC);
            if (
                $quote === false
                || (int) $quote['branch_id'] !== $branchId
                || $quote['status'] !== 'draft'
                || $quote['converted_sale_id'] !== null
            ) {
                throw new InvalidArgumentException('Only an unconverted draft quotation in the selected branch can be edited.');
            }

            $branchQuery = $db->prepare(
                "SELECT id FROM branches WHERE id = ? AND status = 'active' LIMIT 1 FOR UPDATE"
            );
            $branchQuery->execute([$branchId]);
            if ($branchQuery->fetchColumn() === false) {
                throw new InvalidArgumentException('The selected branch is unavailable.');
            }

            $items = self::priceItems($db, $branchId, $submittedItems);
            $subtotalCents = array_sum(array_column($items, 'line_total_cents'));
            self::assertMoneyRange($subtotalCents);
            $customer = self::findCustomer($db, $customerName);
            $subtotal = self::decimal($subtotalCents);

            $update = $db->prepare(
                "UPDATE quotations SET customer_id = ?, contact_name = ?, quotation_date = CURRENT_DATE(), "
                . "valid_until = DATE_ADD(CURRENT_DATE(), INTERVAL 14 DAY), subtotal = ?, discount_amount = 0, "
                . "net_total = ?, terms = ?, updated_by = ? WHERE id = ? AND status = 'draft' "
                . 'AND converted_sale_id IS NULL'
            );
            $update->execute([
                $customer['id'],
                $customer['contact_name'],
                $subtotal,
                $subtotal,
                $terms === '' ? null : $terms,
                $userId,
                $quotationId,
            ]);

            $deleteItems = $db->prepare('DELETE FROM quotation_items WHERE quotation_id = ?');
            $deleteItems->execute([$quotationId]);
            $insertItem = $db->prepare(
                'INSERT INTO quotation_items '
                . '(quotation_id, line_no, product_id, qty, unit_price, line_total) VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($items as $index => $item) {
                $insertItem->execute([
                    $quotationId,
                    $index + 1,
                    $item['product_id'],
                    self::quantityDecimal($item['qty_milli']),
                    self::decimal($item['unit_price_cents']),
                    self::decimal($item['line_total_cents']),
                ]);
            }

            self::audit($db, $userId, $branchId, 'update', 'quotation', $quotationId, [
                'quotation_no' => $quote['quotation_no'],
                'customer_id' => $customer['id'],
                'item_count' => count($items),
                'net_total' => $subtotal,
                'status' => 'draft',
            ]);

            $db->commit();
            return ['quotation_id' => $quotationId, 'quotation_no' => $quote['quotation_no']];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public static function convert(PDO $db, int $userId, int $quotationId): array
    {
        if ($userId <= 0 || $quotationId <= 0) {
            throw new InvalidArgumentException('Choose a valid quotation.');
        }

        $db->beginTransaction();
        try {
            $quoteQuery = $db->prepare(
                'SELECT q.*, b.code AS branch_code FROM quotations q '
                . 'JOIN branches b ON b.id = q.branch_id '
                . 'WHERE q.id = ? AND b.status = \'active\' LIMIT 1 FOR UPDATE'
            );
            $quoteQuery->execute([$quotationId]);
            $quote = $quoteQuery->fetch(PDO::FETCH_ASSOC);
            if ($quote === false) {
                throw new InvalidArgumentException('Quotation not found.');
            }
            if (!in_array($quote['status'], ['draft', 'sent', 'accepted'], true)) {
                throw new InvalidArgumentException('Only open quotations can be converted to invoices.');
            }
            if ((string) $quote['valid_until'] < date('Y-m-d')) {
                throw new InvalidArgumentException('This quotation has expired and cannot be converted.');
            }
            if (self::moneyCents($quote['discount_amount']) !== 0) {
                throw new InvalidArgumentException('This quotation has a discount that this conversion workflow cannot post.');
            }

            $itemsQuery = $db->prepare(
                'SELECT qi.line_no, qi.product_id, qi.qty, qi.unit_price, qi.line_total, '
                . 'p.name, p.item_condition, p.is_serialized, p.warranty_months, u.code AS unit_code, '
                . 'COALESCE(bp.retail_price_override, p.retail_price) AS list_price '
                . 'FROM quotation_items qi '
                . 'JOIN products p ON p.id = qi.product_id '
                . 'JOIN units u ON u.id = p.unit_id '
                . 'JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = ? AND bp.is_active = 1 '
                . "WHERE qi.quotation_id = ? AND p.status = 'active' AND p.product_kind = 'stock' "
                . 'ORDER BY qi.line_no FOR UPDATE'
            );
            $itemsQuery->execute([(int) $quote['branch_id'], $quotationId]);
            $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);

            $countQuery = $db->prepare('SELECT COUNT(*) FROM quotation_items WHERE quotation_id = ?');
            $countQuery->execute([$quotationId]);
            if (count($items) === 0 || count($items) !== (int) $countQuery->fetchColumn()) {
                throw new InvalidArgumentException('One or more quoted products are no longer active in this branch.');
            }

            $subtotalCents = 0;
            $requirements = [];
            foreach ($items as &$item) {
                $item['qty_milli'] = self::quantityMilli($item['qty']);
                $item['unit_price_cents'] = self::moneyCents($item['unit_price']);
                $item['line_total_cents'] = self::moneyCents($item['line_total']);
                $calculatedLine = self::lineTotalCents($item['unit_price_cents'], $item['qty_milli']);
                if ($calculatedLine !== $item['line_total_cents']) {
                    throw new RuntimeException('Quotation line totals are inconsistent. Recreate the quotation before converting it.');
                }
                if (
                    self::requiresWholeQuantity((bool) $item['is_serialized'], (string) $item['unit_code'])
                    && $item['qty_milli'] % 1000 !== 0
                ) {
                    throw new InvalidArgumentException('This product must be quoted in whole units.');
                }
                $subtotalCents += $item['line_total_cents'];
                $productId = (int) $item['product_id'];
                $requirements[$productId] = ($requirements[$productId] ?? 0) + $item['qty_milli'];
            }
            unset($item);

            if (
                $subtotalCents !== self::moneyCents($quote['subtotal'])
                || $subtotalCents !== self::moneyCents($quote['net_total'])
            ) {
                throw new RuntimeException('Quotation totals do not match its item lines.');
            }

            $branchId = (int) $quote['branch_id'];
            $warehouseQuery = $db->prepare(
                "SELECT id FROM warehouses WHERE branch_id = ? AND status = 'active' "
                . 'ORDER BY is_default DESC, id LIMIT 1 FOR UPDATE'
            );
            $warehouseQuery->execute([$branchId]);
            $warehouseId = (int) $warehouseQuery->fetchColumn();
            if ($warehouseId <= 0) {
                throw new InvalidArgumentException('No active warehouse is configured for this branch.');
            }

            $customerQuery = $db->prepare(
                "SELECT id, current_balance FROM customers "
                . "WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1 FOR UPDATE"
            );
            $customerQuery->execute([(int) $quote['customer_id']]);
            $customer = $customerQuery->fetch(PDO::FETCH_ASSOC);
            if ($customer === false) {
                throw new InvalidArgumentException('The quotation customer is no longer active.');
            }

            $inventory = self::lockInventory($db, $branchId, $warehouseId, $items, $requirements);
            $branchCode = (string) $quote['branch_code'];
            $saleNo = self::nextNumber($db, $branchId, 'sale', 'SAL', $branchCode, date('Ym'));
            $netTotalCents = self::moneyCents($quote['net_total']);
            $netTotal = self::decimal($netTotalCents);
            $notes = 'Converted from quotation ' . $quote['quotation_no'];
            if (!empty($quote['contact_name'])) {
                $notes .= '; contact: ' . $quote['contact_name'];
            }
            $notes = substr($notes, 0, 500);
            $requestUuid = self::uuid();

            $saleInsert = $db->prepare(
                "INSERT INTO sales "
                . '(sale_no, branch_id, warehouse_id, customer_id, sale_date, sale_datetime, source_type, '
                . 'price_level, subtotal, discount_amount, net_total, paid_amount, balance_amount, '
                . 'payment_status, status, return_status, quotation_id, notes, created_by, updated_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, CURRENT_DATE(), NOW(), 'pos', ?, ?, ?, ?, 0, ?, 'unpaid', "
                . "'completed', 'none', ?, ?, ?, ?, ?)"
            );
            $saleInsert->execute([
                $saleNo,
                $branchId,
                $warehouseId,
                (int) $quote['customer_id'],
                $quote['price_level'],
                $quote['subtotal'],
                $quote['discount_amount'],
                $netTotal,
                $netTotal,
                $quotationId,
                $notes,
                $userId,
                $userId,
                $requestUuid,
            ]);
            $saleId = (int) $db->lastInsertId();

            $posting = self::postSaleItems($db, $userId, $branchId, $warehouseId, $saleId, $saleNo, $items, $inventory);
            $journalId = self::createSaleJournal(
                $db,
                $userId,
                $branchId,
                $branchCode,
                $saleId,
                $saleNo,
                (int) $quote['customer_id'],
                $netTotalCents,
                $posting['cost_by_condition']
            );

            $saleJournalUpdate = $db->prepare(
                'UPDATE sales SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
            );
            $saleJournalUpdate->execute([$journalId, $userId, $saleId]);

            $customerBalanceUpdate = $db->prepare(
                'UPDATE customers SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
            );
            $customerBalanceUpdate->execute([$netTotal, $userId, (int) $quote['customer_id']]);

            $quoteUpdate = $db->prepare(
                "UPDATE quotations SET status = 'converted', converted_sale_id = ?, updated_by = ? "
                . "WHERE id = ? AND status IN ('draft', 'sent', 'accepted') AND converted_sale_id IS NULL"
            );
            $quoteUpdate->execute([$saleId, $userId, $quotationId]);
            if ($quoteUpdate->rowCount() !== 1) {
                throw new RuntimeException('Quotation status changed while conversion was being processed.');
            }

            self::audit($db, $userId, $branchId, 'create', 'sale', $saleId, [
                'sale_no' => $saleNo,
                'quotation_id' => $quotationId,
                'quotation_no' => $quote['quotation_no'],
                'net_total' => $netTotal,
                'journal_entry_id' => $journalId,
            ]);
            self::audit($db, $userId, $branchId, 'convert', 'quotation', $quotationId, [
                'quotation_no' => $quote['quotation_no'],
                'sale_id' => $saleId,
                'sale_no' => $saleNo,
                'status' => 'converted',
            ]);

            $db->commit();
            return ['sale_id' => $saleId, 'sale_no' => $saleNo, 'quotation_no' => $quote['quotation_no']];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private static function priceItems(PDO $db, int $branchId, array $submittedItems): array
    {
        $quantities = [];
        foreach ($submittedItems as $submittedItem) {
            if (!is_array($submittedItem)) {
                throw new InvalidArgumentException('A quotation product line has an invalid format.');
            }
            $productId = self::positiveInteger($submittedItem['product_id'] ?? null);
            $qtyMilli = self::quantityMilli($submittedItem['qty'] ?? null);
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $qtyMilli;
        }
        ksort($quantities);

        $productQuery = $db->prepare(
            "SELECT p.id, p.name, p.is_serialized, u.code AS unit_code, "
            . 'COALESCE(bp.retail_price_override, p.retail_price) AS retail_price '
            . 'FROM products p JOIN branch_products bp ON bp.product_id = p.id AND bp.branch_id = ? '
            . 'JOIN units u ON u.id = p.unit_id '
            . "WHERE p.id = ? AND p.status = 'active' AND p.product_kind = 'stock' AND bp.is_active = 1 "
            . 'LIMIT 1 FOR UPDATE'
        );
        $items = [];
        foreach ($quantities as $productId => $qtyMilli) {
            $productQuery->execute([$branchId, $productId]);
            $product = $productQuery->fetch(PDO::FETCH_ASSOC);
            if ($product === false) {
                throw new InvalidArgumentException('A selected product is not active for this branch.');
            }
            if (
                self::requiresWholeQuantity((bool) $product['is_serialized'], (string) $product['unit_code'])
                && $qtyMilli % 1000 !== 0
            ) {
                throw new InvalidArgumentException('This product must use a whole-number quantity.');
            }
            $unitPriceCents = self::moneyCents($product['retail_price']);
            if ($unitPriceCents <= 0) {
                throw new InvalidArgumentException('A selected product has no valid retail price.');
            }
            $lineTotalCents = self::lineTotalCents($unitPriceCents, $qtyMilli);
            $items[] = [
                'product_id' => (int) $product['id'],
                'qty_milli' => $qtyMilli,
                'unit_price_cents' => $unitPriceCents,
                'line_total_cents' => $lineTotalCents,
            ];
        }

        return $items;
    }

    private static function findCustomer(PDO $db, string $customerName): array
    {
        $customerQuery = $db->prepare(
            "SELECT id FROM customers WHERE name = ? AND status = 'active' AND deleted_at IS NULL "
            . 'ORDER BY id LIMIT 2 FOR UPDATE'
        );
        $customerQuery->execute([$customerName]);
        $customers = $customerQuery->fetchAll(PDO::FETCH_COLUMN);
        if (count($customers) > 1) {
            throw new InvalidArgumentException('More than one active customer has this name. Resolve the duplicate customer records first.');
        }
        if ($customers) {
            return ['id' => (int) $customers[0], 'contact_name' => null];
        }

        $walkInQuery = $db->query('SELECT walk_in_customer_id FROM company_settings ORDER BY id LIMIT 1 FOR UPDATE');
        $walkInCustomerId = (int) $walkInQuery->fetchColumn();
        if ($walkInCustomerId <= 0) {
            throw new RuntimeException('Configure an active walk-in customer before creating quotations for unregistered customers.');
        }
        $walkInCheck = $db->prepare(
            "SELECT id FROM customers WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1 FOR UPDATE"
        );
        $walkInCheck->execute([$walkInCustomerId]);
        if (!$walkInCheck->fetchColumn()) {
            throw new RuntimeException('The configured walk-in customer is not active.');
        }

        return ['id' => $walkInCustomerId, 'contact_name' => $customerName];
    }

    private static function lockInventory(
        PDO $db,
        int $branchId,
        int $warehouseId,
        array $items,
        array $requirements
    ): array {
        $productById = [];
        foreach ($items as $item) {
            $productById[(int) $item['product_id']] = $item;
        }
        ksort($requirements);

        $balanceQuery = $db->prepare(
            'SELECT qty_on_hand, avg_cost FROM stock_balances '
            . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? LIMIT 1 FOR UPDATE'
        );
        $inventory = [];
        foreach ($requirements as $productId => $requiredMilli) {
            $balanceQuery->execute([$warehouseId, $productId, $branchId]);
            $balance = $balanceQuery->fetch(PDO::FETCH_ASSOC);
            $requiredQty = $requiredMilli / 1000;
            if ($balance === false || (float) $balance['qty_on_hand'] < $requiredQty) {
                $productName = (string) ($productById[$productId]['name'] ?? 'A selected product');
                throw new InvalidArgumentException($productName . ' does not have enough stock in the branch warehouse.');
            }

            $item = $productById[$productId];
            $units = [];
            if ((bool) $item['is_serialized']) {
                if ($requiredMilli % 1000 !== 0) {
                    throw new InvalidArgumentException('Serialized products must be sold in whole units.');
                }
                $unitCount = (int) ($requiredMilli / 1000);
                $unitQuery = $db->prepare(
                    "SELECT id, unit_cost FROM inventory_units "
                    . "WHERE product_id = ? AND branch_id = ? AND warehouse_id = ? "
                    . "AND status = 'in_stock' ORDER BY id LIMIT ? FOR UPDATE"
                );
                $unitQuery->bindValue(1, (int) $productId, PDO::PARAM_INT);
                $unitQuery->bindValue(2, $branchId, PDO::PARAM_INT);
                $unitQuery->bindValue(3, $warehouseId, PDO::PARAM_INT);
                $unitQuery->bindValue(4, $unitCount, PDO::PARAM_INT);
                $unitQuery->execute();
                $units = $unitQuery->fetchAll(PDO::FETCH_ASSOC);
                if (count($units) !== $unitCount) {
                    throw new InvalidArgumentException(
                        (string) $item['name'] . ' does not have enough serialized units in the branch warehouse.'
                    );
                }
            }

            $inventory[$productId] = [
                'balance_before' => (float) $balance['qty_on_hand'],
                'avg_cost' => (string) $balance['avg_cost'],
                'units' => $units,
                'required_qty' => $requiredQty,
            ];
        }

        return $inventory;
    }

    private static function postSaleItems(
        PDO $db,
        int $userId,
        int $branchId,
        int $warehouseId,
        int $saleId,
        string $saleNo,
        array $items,
        array $inventory
    ): array {
        $insertItem = $db->prepare(
            'INSERT INTO sale_items '
            . '(sale_id, line_no, item_kind, product_id, inventory_unit_id, description, qty, list_price, '
            . 'unit_price, line_discount, line_total, unit_cost, warranty_months, warranty_expires_on) '
            . "VALUES (?, ?, 'product', ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)"
        );
        $updateBalance = $db->prepare(
            'UPDATE stock_balances SET qty_on_hand = qty_on_hand - ?, last_movement_at = NOW() '
            . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? AND qty_on_hand >= ?'
        );
        $movementInsert = $db->prepare(
            'INSERT INTO stock_movements '
            . '(branch_id, warehouse_id, product_id, inventory_unit_id, movement_type, qty_change, unit_cost, '
            . 'balance_after, ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
            . "VALUES (?, ?, ?, ?, 'sale_out', ?, ?, ?, 'sale', ?, ?, CURRENT_DATE(), ?, ?)"
        );
        $markUnitSold = $db->prepare(
            "UPDATE inventory_units SET status = 'sold', updated_by = ? "
            . "WHERE id = ? AND product_id = ? AND branch_id = ? AND warehouse_id = ? AND status = 'in_stock'"
        );

        $costByCondition = ['new' => 0, 'used' => 0, 'trade_in' => 0];
        $remainingUnits = [];
        $balanceAfterByProduct = [];
        foreach ($inventory as $productId => $state) {
            $remainingUnits[$productId] = $state['units'];
            $balanceAfterByProduct[$productId] = $state['balance_before'];
            $qty = self::quantityDecimal((int) round($state['required_qty'] * 1000));
            $updateBalance->execute([$qty, $warehouseId, $productId, $branchId, $qty]);
            if ($updateBalance->rowCount() !== 1) {
                throw new RuntimeException('Stock changed while the quotation was being converted.');
            }
        }

        $lineNo = 0;
        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $qtyMilli = (int) $item['qty_milli'];
            $unitPriceCents = (int) $item['unit_price_cents'];
            $lineTotal = self::decimal((int) $item['line_total_cents']);
            $unitPrice = self::decimal($unitPriceCents);
            $isSerialized = (bool) $item['is_serialized'];

            if ($isSerialized) {
                $unitCount = (int) ($qtyMilli / 1000);
                for ($i = 0; $i < $unitCount; $i++) {
                    $unit = array_shift($remainingUnits[$productId]);
                    if ($unit === null) {
                        throw new RuntimeException('Serialized stock allocation changed during conversion.');
                    }
                    $unitCost = (string) $unit['unit_cost'];
                    $lineCostCents = self::moneyCents(number_format((float) $unitCost, 2, '.', ''));
                    $costByCondition[$item['item_condition']] += $lineCostCents;
                    $lineNo++;
                    $saleItemId = self::insertSaleItem(
                        $db,
                        $insertItem,
                        $saleId,
                        $lineNo,
                        $productId,
                        (int) $unit['id'],
                        (string) $item['name'],
                        '1.000',
                        $unitPrice,
                        $unitPrice,
                        $unitCost,
                        (int) $item['warranty_months']
                    );

                    $markUnitSold->execute([$userId, (int) $unit['id'], $productId, $branchId, $warehouseId]);
                    if ($markUnitSold->rowCount() !== 1) {
                        throw new RuntimeException('A serialized unit was sold before this conversion completed.');
                    }

                    $balanceAfterByProduct[$productId] -= 1;
                    self::insertStockMovement(
                        $movementInsert,
                        $branchId,
                        $warehouseId,
                        $productId,
                        (int) $unit['id'],
                        -1,
                        $unitCost,
                        $balanceAfterByProduct[$productId],
                        $saleId,
                        $saleItemId,
                        $saleNo,
                        $userId
                    );
                }
            } else {
                $qty = self::quantityDecimal($qtyMilli);
                $unitCost = $inventory[$productId]['avg_cost'];
                $costCents = (int) round((float) $unitCost * ($qtyMilli / 1000) * 100);
                $costByCondition[$item['item_condition']] += $costCents;
                $lineNo++;
                $saleItemId = self::insertSaleItem(
                    $db,
                    $insertItem,
                    $saleId,
                    $lineNo,
                    $productId,
                    null,
                    (string) $item['name'],
                    $qty,
                    $unitPrice,
                    $unitPrice,
                    $unitCost,
                    (int) $item['warranty_months'],
                    $lineTotal
                );

                $balanceAfterByProduct[$productId] -= $qtyMilli / 1000;
                self::insertStockMovement(
                    $movementInsert,
                    $branchId,
                    $warehouseId,
                    $productId,
                    null,
                    -($qtyMilli / 1000),
                    $unitCost,
                    $balanceAfterByProduct[$productId],
                    $saleId,
                    $saleItemId,
                    $saleNo,
                    $userId
                );
            }
        }

        return ['cost_by_condition' => $costByCondition];
    }

    private static function insertSaleItem(
        PDO $db,
        PDOStatement $statement,
        int $saleId,
        int $lineNo,
        int $productId,
        ?int $inventoryUnitId,
        string $description,
        string $qty,
        string $listPrice,
        string $unitPrice,
        string $unitCost,
        int $warrantyMonths,
        ?string $lineTotal = null
    ): int {
        $lineTotal = $lineTotal ?? self::decimal(self::moneyCents($unitPrice) * (int) round((float) $qty));
        $warrantyExpires = $warrantyMonths > 0
            ? date('Y-m-d', strtotime('+' . $warrantyMonths . ' months'))
            : null;
        $statement->execute([
            $saleId,
            $lineNo,
            $productId,
            $inventoryUnitId,
            substr($description, 0, 200),
            $qty,
            $listPrice,
            $unitPrice,
            $lineTotal,
            $unitCost,
            $warrantyMonths,
            $warrantyExpires,
        ]);
        return (int) $db->lastInsertId();
    }

    private static function insertStockMovement(
        PDOStatement $statement,
        int $branchId,
        int $warehouseId,
        int $productId,
        ?int $inventoryUnitId,
        float $qtyChange,
        string $unitCost,
        float $balanceAfter,
        int $saleId,
        int $saleItemId,
        string $saleNo,
        int $userId
    ): void {
        $statement->execute([
            $branchId,
            $warehouseId,
            $productId,
            $inventoryUnitId,
            number_format($qtyChange, 3, '.', ''),
            $unitCost,
            number_format($balanceAfter, 3, '.', ''),
            $saleId,
            $saleItemId,
            'Quotation conversion ' . $saleNo,
            $userId,
        ]);
    }

    private static function createSaleJournal(
        PDO $db,
        int $userId,
        int $branchId,
        string $branchCode,
        int $saleId,
        string $saleNo,
        int $customerId,
        int $revenueCents,
        array $costByCondition
    ): int {
        $accountQuery = $db->query(
            "SELECT id, code FROM gl_accounts WHERE code IN ('1100','1200','1210','4010','5010') "
            . "AND status = 'active' AND is_postable = 1"
        );
        $accountIds = [];
        foreach ($accountQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
            $accountIds[$account['code']] = (int) $account['id'];
        }
        foreach (['1100', '1200', '1210', '4010', '5010'] as $requiredCode) {
            if (!isset($accountIds[$requiredCode])) {
                throw new RuntimeException('Required active general-ledger account is missing: ' . $requiredCode);
            }
        }

        $journalNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode, date('Ymd'));
        $journalInsert = $db->prepare(
            "INSERT INTO journal_entries "
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, status, total_amount, created_by) '
            . "VALUES (?, ?, CURRENT_DATE(), 'sale', ?, ?, 'posted', ?, ?)"
        );
        $debitTotal = $revenueCents + array_sum($costByCondition);
        $journalInsert->execute([
            $journalNo,
            $branchId,
            $saleId,
            'Sale invoice ' . $saleNo,
            self::decimal($debitTotal),
            $userId,
        ]);
        $journalId = (int) $db->lastInsertId();

        $lines = [
            [$accountIds['1100'], $customerId, $revenueCents, 0, 'Accounts receivable for invoice ' . $saleNo],
            [$accountIds['4010'], $customerId, 0, $revenueCents, 'Sales revenue for invoice ' . $saleNo],
        ];
        foreach ($costByCondition as $condition => $costCents) {
            if ($costCents <= 0) {
                continue;
            }
            $inventoryAccount = $condition === 'new' ? $accountIds['1200'] : $accountIds['1210'];
            $lines[] = [$accountIds['5010'], null, $costCents, 0, 'Cost of goods sold for invoice ' . $saleNo];
            $lines[] = [$inventoryAccount, null, 0, $costCents, 'Inventory issued for invoice ' . $saleNo];
        }

        $lineInsert = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, customer_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($lines as $index => [$accountId, $lineCustomerId, $debitCents, $creditCents, $memo]) {
            $lineInsert->execute([
                $journalId,
                $index + 1,
                $accountId,
                $branchId,
                $lineCustomerId,
                self::decimal((int) $debitCents),
                self::decimal((int) $creditCents),
                $memo,
            ]);
        }

        return $journalId;
    }

    private static function audit(
        PDO $db,
        int $userId,
        int $branchId,
        string $action,
        string $entityType,
        int $entityId,
        array $values
    ): void {
        $json = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Unable to encode the quotation audit record.');
        }
        $statement = $db->prepare(
            'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, new_values, ip_address, user_agent) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $userId,
            $branchId,
            $action,
            $entityType,
            $entityId,
            $json,
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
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
            throw new RuntimeException('Unable to allocate a document number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->execute([$next, (int) $sequence['id']]);

        return $prefix . '-' . strtoupper($branchCode) . '-' . str_replace('-', '', $period)
            . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function positiveInteger(mixed $value): int
    {
        if (!is_int($value) && !is_string($value)) {
            throw new InvalidArgumentException('Choose a valid product.');
        }
        $value = (string) $value;
        if (!preg_match('/^\d+$/', $value) || (int) $value <= 0) {
            throw new InvalidArgumentException('Choose a valid product.');
        }
        return (int) $value;
    }

    private static function quantityMilli(mixed $value): int
    {
        $value = self::text($value);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/', $value)) {
            throw new InvalidArgumentException('Enter a quantity greater than zero with up to three decimals.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $quantityMilli = (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
        if ($quantityMilli <= 0) {
            throw new InvalidArgumentException('Enter a quantity greater than zero.');
        }
        return $quantityMilli;
    }

    private static function moneyCents(mixed $value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('A product or quotation amount is invalid.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    private static function lineTotalCents(int $unitPriceCents, int $qtyMilli): int
    {
        return (int) round($unitPriceCents * ($qtyMilli / 1000), 0, PHP_ROUND_HALF_UP);
    }

    private static function requiresWholeQuantity(bool $isSerialized, string $unitCode): bool
    {
        return $isSerialized || in_array(
            strtolower($unitCode),
            ['pc', 'pcs', 'piece', 'pieces', 'unit', 'units'],
            true
        );
    }

    private static function assertMoneyRange(int $cents): void
    {
        if ($cents <= 0 || $cents > 99999999999999) {
            throw new InvalidArgumentException('Quotation total must be greater than zero and within the supported range.');
        }
    }

    private static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function quantityDecimal(int $milli): string
    {
        return number_format($milli / 1000, 3, '.', '');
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
