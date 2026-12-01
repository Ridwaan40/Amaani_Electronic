<?php
declare(strict_types=1);

final class PurchaseService
{
    public static function quickAddSupplier(mysqli $db, int $userId, int $branchId, array $input): array
    {
        $name = trim(self::text($input['supplier_name'] ?? ''));
        $phone = trim(self::text($input['phone'] ?? ''));
        $address = trim(self::text($input['address'] ?? ''));
        $openingBalanceCents = self::moneyCents($input['opening_balance'] ?? '0');

        if ($name === '' || strlen($name) > 150) {
            throw new InvalidArgumentException('Enter a supplier name up to 150 characters.');
        }
        if (strlen($phone) > 30 || strlen($address) > 255) {
            throw new InvalidArgumentException('Supplier phone or address is too long.');
        }

        $db->begin_transaction();
        try {
            $existingStatement = $db->prepare(
                "SELECT id FROM suppliers WHERE LOWER(name) = LOWER(?) AND status = 'active' "
                . 'AND deleted_at IS NULL LIMIT 1 FOR UPDATE'
            );
            $existingStatement->bind_param('s', $name);
            $existingStatement->execute();
            $existingSupplier = $existingStatement->get_result()->fetch_assoc();
            $existingStatement->close();
            if ($existingSupplier !== null) {
                throw new InvalidArgumentException('An active supplier with that name already exists.');
            }

            $branch = self::branch($db, $branchId);
            $supplierCode = 'SUP-' . strtoupper(bin2hex(random_bytes(5)));
            $phoneValue = $phone === '' ? null : $phone;
            $normalizedPhone = $phone === '' ? null : preg_replace('/\D+/', '', $phone);
            $addressValue = $address === '' ? null : $address;
            $openingBalance = self::decimal($openingBalanceCents);
            $supplierStatement = $db->prepare(
                "INSERT INTO suppliers "
                . '(code, name, phone, phone_normalized, address, opening_balance, current_balance, '
                . 'default_liability_term, status, created_by) '
                . "VALUES (?, ?, ?, ?, ?, ?, ?, 'short_term', 'active', ?)"
            );
            $supplierStatement->bind_param(
                'sssssddi',
                $supplierCode,
                $name,
                $phoneValue,
                $normalizedPhone,
                $addressValue,
                $openingBalance,
                $openingBalance,
                $userId
            );
            $supplierStatement->execute();
            $supplierId = (int) $db->insert_id;
            $supplierStatement->close();

            if ($openingBalanceCents > 0) {
                $accountIds = self::glAccounts($db, ['2010', '3010']);
                $journalId = self::createJournal(
                    $db,
                    $branchId,
                    (string) $branch['code'],
                    $userId,
                    'supplier_opening',
                    $supplierId,
                    'Opening payable balance for ' . $name,
                    [
                        [$accountIds['3010'], null, $supplierId, $openingBalanceCents, 0, 'Supplier opening balance'],
                        [$accountIds['2010'], null, $supplierId, 0, $openingBalanceCents, 'Opening accounts payable'],
                    ]
                );
                $journalId = (int) $journalId;
            } else {
                $journalId = null;
            }

            self::audit($db, $userId, $branchId, 'supplier', $supplierId, null, [
                'code' => $supplierCode,
                'name' => $name,
                'opening_balance' => $openingBalance,
                'journal_entry_id' => $journalId,
            ]);

            $db->commit();
            return ['supplier_id' => $supplierId, 'supplier_name' => $name];
        } catch (Throwable $exception) {
            $db->rollback();
            throw $exception;
        }
    }

    public static function create(mysqli $db, int $userId, int $branchId, array $input): array
    {
        $supplierId = filter_var($input['supplier_id'] ?? null, FILTER_VALIDATE_INT);
        $warehouseId = filter_var($input['warehouse'] ?? null, FILTER_VALIDATE_INT);
        $dueDate = self::dateOrNull($input['due_date'] ?? null);
        $discountCents = self::moneyCents($input['discount'] ?? '0');
        $additionalCostCents = self::moneyCents($input['additional_cost'] ?? '0');
        $paidAmountCents = self::moneyCents($input['paid_amount'] ?? '0');
        $paymentMethodCode = strtolower(trim(self::text($input['payment_method'] ?? 'supplier_credit')));
        $paymentReference = trim(self::text($input['reference_no'] ?? ''));
        $itemsJson = self::text($input['items_json'] ?? '');

        if ($supplierId === false || $supplierId <= 0) {
            throw new InvalidArgumentException('Choose a registered supplier.');
        }
        if ($warehouseId === false || $warehouseId <= 0 || strlen($paymentReference) > 60) {
            throw new InvalidArgumentException('Choose a valid warehouse and payment reference.');
        }
        if (strlen($itemsJson) > 500000) {
            throw new InvalidArgumentException('The purchase contains too much item data.');
        }
        try {
            $submittedItems = json_decode($itemsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The purchase items could not be read. Please rebuild the item list.');
        }
        if (!is_array($submittedItems) || count($submittedItems) < 1 || count($submittedItems) > 100) {
            throw new InvalidArgumentException('Add between 1 and 100 products to the purchase.');
        }

        $db->begin_transaction();
        try {
            $branch = self::branch($db, $branchId);
            $supplierStatement = $db->prepare(
                "SELECT id, current_balance, default_liability_term FROM suppliers "
                . "WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1 FOR UPDATE"
            );
            $supplierStatement->bind_param('i', $supplierId);
            $supplierStatement->execute();
            $supplier = $supplierStatement->get_result()->fetch_assoc();
            $supplierStatement->close();
            if ($supplier === null) {
                throw new InvalidArgumentException('Select an active, registered supplier before saving the purchase.');
            }
            $supplierId = (int) $supplier['id'];
            $supplierBalanceBefore = (float) $supplier['current_balance'];
            $liabilityTerm = (string) $supplier['default_liability_term'];

            $warehouseStatement = $db->prepare(
                "SELECT id FROM warehouses WHERE id = ? AND branch_id = ? AND status = 'active' LIMIT 1 FOR UPDATE"
            );
            $warehouseStatement->bind_param('ii', $warehouseId, $branchId);
            $warehouseStatement->execute();
            $warehouse = $warehouseStatement->get_result()->fetch_assoc();
            $warehouseStatement->close();
            if ($warehouse === null) {
                throw new InvalidArgumentException('Select an active warehouse belonging to this branch.');
            }
            $warehouseId = (int) $warehouse['id'];

            $items = self::resolveItems($db, $submittedItems, $branchId);
            $subtotalCents = array_sum(array_column($items, 'base_total_cents'));
            if (
                $subtotalCents <= 0
                || $subtotalCents > 99999999999999
                || $discountCents > $subtotalCents
                || $additionalCostCents > 99999999999999 - ($subtotalCents - $discountCents)
            ) {
                throw new InvalidArgumentException('The purchase totals are invalid or exceed the supported amount.');
            }
            $discountAllocations = self::allocate($discountCents, array_column($items, 'base_total_cents'));
            $additionalAllocations = self::allocate($additionalCostCents, array_column($items, 'base_total_cents'));
            $netTotalCents = $subtotalCents - $discountCents + $additionalCostCents;
            if ($paidAmountCents > $netTotalCents) {
                throw new InvalidArgumentException('Paid amount cannot exceed the purchase net total.');
            }
            $balanceCents = $netTotalCents - $paidAmountCents;
            $paymentAccount = null;
            if ($paidAmountCents > 0) {
                if ($paymentMethodCode === 'supplier_credit') {
                    throw new InvalidArgumentException('Supplier Credit cannot be selected when a cash payment is recorded.');
                }
                $paymentAccount = self::paymentAccount(
                    $db,
                    $paymentMethodCode,
                    $branchId,
                    $paidAmountCents,
                    $paymentReference
                );
            }

            $purchaseNo = self::nextNumber(
                $db,
                $branchId,
                'purchase',
                'PUR',
                (string) $branch['code']
            );
            $requestUuid = self::uuid();
            $subtotal = self::decimal($subtotalCents);
            $discount = self::decimal($discountCents);
            $additional = self::decimal($additionalCostCents);
            $netTotal = self::decimal($netTotalCents);
            $paidAmount = self::decimal($paidAmountCents);
            $balance = self::decimal($balanceCents);
            $paymentStatus = $balanceCents === 0 ? 'paid' : ($paidAmountCents > 0 ? 'partial' : 'unpaid');
            $purchaseDate = date('Y-m-d');
            $purchaseStatement = $db->prepare(
                'INSERT INTO purchases '
                . '(purchase_no, branch_id, warehouse_id, supplier_id, purchase_date, due_date, subtotal, '
                . 'discount_amount, additional_cost, net_total, paid_amount, balance_amount, payment_status, '
                . 'liability_term, status, created_by, request_uuid) '
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'received', ?, ?)"
            );
            $purchaseStatement->bind_param(
                'siiissddddddssis',
                $purchaseNo,
                $branchId,
                $warehouseId,
                $supplierId,
                $purchaseDate,
                $dueDate,
                $subtotal,
                $discount,
                $additional,
                $netTotal,
                $paidAmount,
                $balance,
                $paymentStatus,
                $liabilityTerm,
                $userId,
                $requestUuid
            );
            $purchaseStatement->execute();
            $purchaseId = (int) $db->insert_id;
            $purchaseStatement->close();

            $purchaseItemStatement = $db->prepare(
                'INSERT INTO purchase_items '
                . '(purchase_id, line_no, product_id, qty, unit_cost, additional_cost_per_unit, line_total) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($items as $index => &$item) {
                $productId = $item['product_id'] ?? 0;
                if ($productId <= 0) {
                    $productId = self::createProduct(
                        $db,
                        $item,
                        $supplierId,
                        $userId,
                        $branchId,
                        (string) $branch['code']
                    );
                    $item['product_id'] = $productId;
                }

                $discountShare = $discountAllocations[$index];
                $additionalShare = $additionalAllocations[$index];
                $lineTotalCents = $item['base_total_cents'] - $discountShare + $additionalShare;
                if ($lineTotalCents < 0) {
                    throw new InvalidArgumentException('Allocated purchase costs produced a negative product line.');
                }
                $lineNo = $index + 1;
                $quantity = (float) $item['quantity'];
                $unitCost = self::decimal4((float) $item['unit_cost_cents'] / 100);
                $additionalPerUnit = self::decimal4($additionalShare / 100 / $quantity);
                $lineTotal = self::decimal($lineTotalCents);
                $purchaseItemStatement->bind_param(
                    'iiidddd',
                    $purchaseId,
                    $lineNo,
                    $productId,
                    $quantity,
                    $unitCost,
                    $additionalPerUnit,
                    $lineTotal
                );
                $purchaseItemStatement->execute();
                $purchaseItemId = (int) $db->insert_id;
                $effectiveUnitCost = $lineTotalCents / 100 / $quantity;

                self::receiveStock(
                    $db,
                    $branchId,
                    $warehouseId,
                    $productId,
                    $quantity,
                    $effectiveUnitCost,
                    $purchaseId,
                    $purchaseItemId,
                    $supplierId,
                    $userId,
                    $purchaseNo
                );
            }
            unset($item);
            $purchaseItemStatement->close();

            $supplierBalanceAfter = $supplierBalanceBefore + $balanceCents / 100;
            $supplierUpdate = $db->prepare(
                'UPDATE suppliers SET current_balance = current_balance + ?, updated_by = ? WHERE id = ?'
            );
            $supplierBalanceChange = self::decimal($balanceCents);
            $supplierUpdate->bind_param('dii', $supplierBalanceChange, $userId, $supplierId);
            $supplierUpdate->execute();
            $supplierUpdate->close();

            $paymentId = null;
            if ($paidAmountCents > 0 && $paymentAccount !== null) {
                $paymentId = self::recordSupplierPayment(
                    $db,
                    $branchId,
                    (string) $branch['code'],
                    $supplierId,
                    $purchaseId,
                    $paymentAccount,
                    $paidAmountCents,
                    $supplierBalanceBefore + $netTotalCents / 100,
                    $supplierBalanceAfter,
                    $liabilityTerm,
                    $paymentReference,
                    $userId
                );
                $paymentAllocation = $db->prepare(
                    'INSERT INTO supplier_payment_allocations (payment_id, purchase_id, amount) VALUES (?, ?, ?)'
                );
                $paymentAllocation->bind_param('iid', $paymentId, $purchaseId, $paidAmount);
                $paymentAllocation->execute();
                $paymentAllocation->close();

                $accountUpdate = $db->prepare(
                    'UPDATE financial_accounts SET current_balance = current_balance - ?, updated_by = ? '
                    . 'WHERE id = ? AND current_balance >= ?'
                );
                $accountId = (int) $paymentAccount['id'];
                $accountUpdate->bind_param('diid', $paidAmount, $userId, $accountId, $paidAmount);
                $accountUpdate->execute();
                if ($accountUpdate->affected_rows !== 1) {
                    throw new InvalidArgumentException('The selected payment account no longer has sufficient funds.');
                }
                $accountUpdate->close();
            }

            $glCodes = ['1200', $liabilityTerm === 'long_term' ? '2020' : '2010'];
            if ($paidAmountCents > 0 && $paymentAccount !== null) {
                $glCodes[] = (string) $paymentAccount['gl_code'];
            }
            $accountIds = self::glAccounts($db, array_values(array_unique($glCodes)));
            $journalLines = [
                [$accountIds['1200'], null, null, $netTotalCents, 0, 'Inventory received'],
                [$accountIds[$glCodes[1]], null, $supplierId, 0, $netTotalCents, 'Supplier payable recorded'],
            ];
            if ($paidAmountCents > 0 && $paymentAccount !== null) {
                $journalLines[] = [
                    $accountIds[$glCodes[1]],
                    null,
                    $supplierId,
                    $paidAmountCents,
                    0,
                    'Supplier payment applied',
                ];
                $journalLines[] = [
                    (int) $paymentAccount['gl_account_id'],
                    (int) $paymentAccount['id'],
                    null,
                    0,
                    $paidAmountCents,
                    'Purchase cash payment',
                ];
            }

            $journalId = self::createJournal(
                $db,
                $branchId,
                (string) $branch['code'],
                $userId,
                'purchase',
                $purchaseId,
                'Purchase ' . $purchaseNo,
                $journalLines
            );
            $purchaseJournalUpdate = $db->prepare(
                'UPDATE purchases SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
            );
            $purchaseJournalUpdate->bind_param('iii', $journalId, $userId, $purchaseId);
            $purchaseJournalUpdate->execute();
            $purchaseJournalUpdate->close();

            if ($paymentId !== null) {
                $paymentJournalUpdate = $db->prepare(
                    'UPDATE supplier_payments SET journal_entry_id = ?, updated_by = ? WHERE id = ?'
                );
                $paymentJournalUpdate->bind_param('iii', $journalId, $userId, $paymentId);
                $paymentJournalUpdate->execute();
                $paymentJournalUpdate->close();
            }

            self::audit($db, $userId, $branchId, 'purchase', $purchaseId, null, [
                'purchase_no' => $purchaseNo,
                'supplier_id' => $supplierId,
                'warehouse_id' => $warehouseId,
                'net_total' => $netTotal,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balance,
                'journal_entry_id' => $journalId,
            ]);

            $db->commit();
            return ['purchase_id' => $purchaseId, 'purchase_no' => $purchaseNo];
        } catch (Throwable $exception) {
            $db->rollback();
            throw $exception;
        }
    }

    private static function resolveItems(mysqli $db, array $submittedItems, int $branchId): array
    {
        $items = [];
        foreach ($submittedItems as $submitted) {
            if (!is_array($submitted)) {
                throw new InvalidArgumentException('A purchase line is malformed.');
            }
            $name = trim(self::text($submitted['name'] ?? ''));
            $categoryName = trim(self::text($submitted['category'] ?? ''));
            $subCategory = trim(self::text($submitted['subcategory'] ?? ''));
            $details = trim(self::text($submitted['notes'] ?? ''));
            $quantityValue = $submitted['qty'] ?? null;
            $quantity = filter_var($quantityValue, FILTER_VALIDATE_INT);
            $unitCostCents = self::moneyCents($submitted['cost'] ?? $submitted['last_price'] ?? '0');
            $submittedProductId = trim(self::text($submitted['product_id'] ?? ''));
            $productId = $submittedProductId === '' ? 0 : filter_var($submittedProductId, FILTER_VALIDATE_INT);
            if ($productId === false || $submittedProductId !== '' && $productId <= 0) {
                throw new InvalidArgumentException('A selected product is invalid. Please select it again.');
            }
            if ($productId <= 0) {
                $productId = 0;
            }

            if ($name === '' || strlen($name) > 200 || $quantity === false || $quantity <= 0 || $quantity > 1000000) {
                throw new InvalidArgumentException('Each purchase line needs a valid product name and positive whole quantity.');
            }
            if ($unitCostCents <= 0 || $unitCostCents > intdiv(99999999999999, (int) $quantity)) {
                throw new InvalidArgumentException('Each purchased product must have a positive unit cost.');
            }

            $product = null;
            if ($productId > 0) {
                $productStatement = $db->prepare(
                    "SELECT p.id, p.name, p.category_id, p.unit_id, p.is_serialized, p.product_kind, "
                    . 'c.name AS category_name, u.code AS unit_code '
                    . 'FROM products p JOIN categories c ON c.id = p.category_id '
                    . 'JOIN units u ON u.id = p.unit_id '
                    . "WHERE p.id = ? AND p.status = 'active' AND p.product_kind = 'stock' "
                    . 'AND EXISTS (SELECT 1 FROM branch_products bp WHERE bp.product_id = p.id '
                    . 'AND bp.branch_id = ? AND bp.is_active = 1) FOR UPDATE'
                );
                $productStatement->bind_param('ii', $productId, $branchId);
                $productStatement->execute();
                $product = $productStatement->get_result()->fetch_assoc();
                $productStatement->close();
                if ($product === null) {
                    throw new InvalidArgumentException('One selected product is no longer active.');
                }
            } else {
                $category = self::categoryByName($db, $categoryName);
                $unitId = self::unitId($db, self::text($submitted['unit'] ?? ''));
                $productStatement = $db->prepare(
                    "SELECT id, name, category_id, unit_id, is_serialized, product_kind "
                    . "FROM products WHERE LOWER(name) = LOWER(?) AND category_id = ? "
                    . "AND status = 'active' AND product_kind = 'stock' "
                    . 'AND EXISTS (SELECT 1 FROM branch_products bp WHERE bp.product_id = products.id '
                    . 'AND bp.branch_id = ? AND bp.is_active = 1) LIMIT 2 FOR UPDATE'
                );
                $productStatement->bind_param('sii', $name, $category['id'], $branchId);
                $productStatement->execute();
                $matches = $productStatement->get_result()->fetch_all(MYSQLI_ASSOC);
                $productStatement->close();
                if (count($matches) > 1) {
                    throw new InvalidArgumentException('More than one product has that name and category; select it from autocomplete.');
                }
                if ($matches !== []) {
                    $product = $matches[0];
                } else {
                    $product = [
                        'id' => 0,
                        'name' => $name,
                        'category_id' => (int) $category['id'],
                        'unit_id' => $unitId,
                        'is_serialized' => (int) $category['is_serialized_default'],
                        'product_kind' => 'stock',
                        'category_name' => $category['name'],
                        'unit_code' => '',
                        'description' => $details,
                        'subcategory' => $subCategory,
                    ];
                }
            }

            if ((bool) $product['is_serialized']) {
                throw new InvalidArgumentException(
                    'Serialized items need per-unit serial numbers, which this purchase form does not collect.'
                );
            }
            if (!isset($product['description'])) {
                $product['description'] = $details;
                $product['subcategory'] = $subCategory;
            }
            $baseTotalCents = $unitCostCents * (int) $quantity;
            if ($baseTotalCents > 99999999999999) {
                throw new InvalidArgumentException('A purchase line exceeds the maximum supported total.');
            }
            $items[] = [
                'product_id' => (int) $product['id'],
                'name' => (string) $product['name'],
                'category_id' => (int) $product['category_id'],
                'unit_id' => (int) $product['unit_id'],
                'unit_code' => (string) ($product['unit_code'] ?? ''),
                'description' => (string) ($product['description'] ?? ''),
                'subcategory' => (string) ($product['subcategory'] ?? ''),
                'quantity' => (int) $quantity,
                'unit_cost_cents' => $unitCostCents,
                'base_total_cents' => $baseTotalCents,
            ];
        }

        return $items;
    }

    private static function createProduct(
        mysqli $db,
        array $item,
        int $supplierId,
        int $userId,
        int $branchId,
        string $branchCode
    ): int {
        $sku = self::nextNumber($db, $branchId, 'purchase_product', 'PRD', $branchCode);
        $description = trim(
            ($item['subcategory'] !== '' && strtolower($item['subcategory']) !== 'general'
                && stripos($item['subcategory'], 'General ') !== 0
                ? 'Subcategory: ' . $item['subcategory']
                : '')
            . ($item['description'] !== '' ? "\n" . $item['description'] : '')
        );
        $unitCost = self::decimal4((float) $item['unit_cost_cents'] / 100);
        $name = $item['name'];
        $categoryId = $item['category_id'];
        $unitId = $item['unit_id'];
        $existingProduct = $db->prepare(
            "SELECT id, unit_id, is_serialized FROM products WHERE LOWER(name) = LOWER(?) AND category_id = ? "
            . "AND status = 'active' AND product_kind = 'stock' LIMIT 1 FOR UPDATE"
        );
        $existingProduct->bind_param('si', $name, $categoryId);
        $existingProduct->execute();
        $existing = $existingProduct->get_result()->fetch_assoc();
        $existingProduct->close();
        if ($existing !== null) {
            $productId = (int) $existing['id'];
            if ((bool) $existing['is_serialized']) {
                throw new InvalidArgumentException(
                    'Serialized items need per-unit serial numbers, which this purchase form does not collect.'
                );
            }
            if ((int) $existing['unit_id'] !== $unitId) {
                throw new InvalidArgumentException('An active product with that name uses a different unit.');
            }
            $branchProduct = $db->prepare(
                'INSERT INTO branch_products (branch_id, product_id, reorder_level, is_active, created_by) '
                . 'VALUES (?, ?, 0, 1, ?) ON DUPLICATE KEY UPDATE is_active = 1, updated_by = VALUES(created_by)'
            );
            $branchProduct->bind_param('iii', $branchId, $productId, $userId);
            $branchProduct->execute();
            $branchProduct->close();

            return $productId;
        }

        $statement = $db->prepare(
            'INSERT INTO products '
            . '(sku, name, category_id, unit_id, item_condition, product_kind, is_serialized, description, '
            . 'retail_price, wholesale_price, last_cost, default_supplier_id, status, created_by) '
            . "VALUES (?, ?, ?, ?, 'new', 'stock', 0, ?, 0, 0, ?, ?, 'active', ?)"
        );
        $statement->bind_param('ssiisdii', $sku, $name, $categoryId, $unitId, $description, $unitCost, $supplierId, $userId);
        $statement->execute();
        $productId = (int) $db->insert_id;
        $statement->close();

        $branchProduct = $db->prepare(
            'INSERT INTO branch_products (branch_id, product_id, reorder_level, is_active, created_by) '
            . 'VALUES (?, ?, 0, 1, ?) ON DUPLICATE KEY UPDATE is_active = 1, updated_by = VALUES(created_by)'
        );
        $branchProduct->bind_param('iii', $branchId, $productId, $userId);
        $branchProduct->execute();
        $branchProduct->close();

        return $productId;
    }

    private static function recordSupplierPayment(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $supplierId,
        int $purchaseId,
        array $account,
        int $amountCents,
        float $previousBalance,
        float $balanceAfter,
        string $liabilityTerm,
        string $reference,
        int $userId
    ): int {
        $paymentNo = self::nextNumber($db, $branchId, 'supplier_payment', 'SPAY', $branchCode);
        $amount = self::decimal($amountCents);
        $notes = 'Payment for purchase ' . $purchaseId;
        $requestUuid = self::uuid();
        $methodId = (int) $account['payment_method_id'];
        $financialAccountId = (int) $account['id'];
        $statement = $db->prepare(
            'INSERT INTO supplier_payments '
            . '(payment_no, branch_id, supplier_id, payment_date, purpose, purchase_id, payment_method_id, '
            . 'financial_account_id, amount, previous_balance, balance_after, liability_term, reference_no, '
            . 'notes, created_by, request_uuid) '
            . "VALUES (?, ?, ?, CURRENT_DATE(), 'purchase', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $statement->bind_param(
            'siiiiidddsssis',
            $paymentNo,
            $branchId,
            $supplierId,
            $purchaseId,
            $methodId,
            $financialAccountId,
            $amount,
            $previousBalance,
            $balanceAfter,
            $liabilityTerm,
            $reference,
            $notes,
            $userId,
            $requestUuid
        );
        $statement->execute();
        $paymentId = (int) $db->insert_id;
        $statement->close();

        return $paymentId;
    }

    private static function paymentAccount(
        mysqli $db,
        string $methodCode,
        int $branchId,
        int $amountCents,
        string $reference
    ): array {
        $allowedCodes = ['cash', 'zaad', 'edahab', 'bank'];
        if (!in_array($methodCode, $allowedCodes, true)) {
            throw new InvalidArgumentException('Choose an active payment method configured for this branch.');
        }
        $statement = $db->prepare(
            "SELECT fa.id, fa.current_balance, fa.gl_account_id, pm.id AS payment_method_id, "
            . 'pm.requires_reference, ga.code AS gl_code '
            . 'FROM financial_accounts fa JOIN payment_methods pm ON pm.id = fa.payment_method_id '
            . 'JOIN gl_accounts ga ON ga.id = fa.gl_account_id '
            . "WHERE pm.code = ? AND fa.status = 'active' AND pm.status = 'active' "
            . 'AND (fa.branch_id = ? OR fa.branch_id IS NULL) '
            . 'ORDER BY (fa.branch_id = ?) DESC, fa.is_main DESC, fa.id FOR UPDATE'
        );
        $statement->bind_param('sii', $methodCode, $branchId, $branchId);
        $statement->execute();
        $accounts = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
        $statement->close();
        if ($accounts === []) {
            throw new InvalidArgumentException('No active financial account is configured for the selected payment method.');
        }
        if ((bool) $accounts[0]['requires_reference'] && $reference === '') {
            throw new InvalidArgumentException('Enter the transaction reference required by the selected payment method.');
        }
        foreach ($accounts as $account) {
            if ((int) round((float) $account['current_balance'] * 100) >= $amountCents) {
                return $account;
            }
        }

        throw new InvalidArgumentException('The selected financial account does not have enough balance.');
    }

    private static function categoryByName(mysqli $db, string $name): array
    {
        if ($name === '') {
            throw new InvalidArgumentException('Choose an existing product category.');
        }
        $statement = $db->prepare(
            "SELECT id, name, is_serialized_default FROM categories "
            . "WHERE name = ? AND status = 'active' LIMIT 1"
        );
        $statement->bind_param('s', $name);
        $statement->execute();
        $category = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($category === null) {
            throw new InvalidArgumentException('The selected product category is not active in the ERP database.');
        }

        return $category;
    }

    private static function unitId(mysqli $db, string $unitCode): int
    {
        $unitCode = trim($unitCode);
        if ($unitCode === '') {
            throw new InvalidArgumentException('Choose an active product unit.');
        }
        $statement = $db->prepare(
            "SELECT id FROM units WHERE (code = ? OR name = ?) AND status = 'active' LIMIT 1"
        );
        $statement->bind_param('ss', $unitCode, $unitCode);
        $statement->execute();
        $unit = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($unit === null && strtolower($unitCode) === 'pcs') {
            $unit = $db->query("SELECT id FROM units WHERE code = 'pcs' AND status = 'active' LIMIT 1")->fetch_assoc();
        }
        if ($unit === null) {
            throw new InvalidArgumentException('The selected product unit is not configured in the ERP database.');
        }

        return (int) $unit['id'];
    }

    private static function branch(mysqli $db, int $branchId): array
    {
        $statement = $db->prepare("SELECT id, code FROM branches WHERE id = ? AND status = 'active' LIMIT 1");
        $statement->bind_param('i', $branchId);
        $statement->execute();
        $branch = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($branch === null) {
            throw new InvalidArgumentException('The selected branch is no longer active.');
        }

        return $branch;
    }

    private static function glAccounts(mysqli $db, array $codes): array
    {
        $accountIds = [];
        $statement = $db->prepare(
            "SELECT id, code FROM gl_accounts WHERE code = ? AND status = 'active' AND is_postable = 1 LIMIT 1"
        );
        foreach ($codes as $code) {
            $statement->bind_param('s', $code);
            $statement->execute();
            $account = $statement->get_result()->fetch_assoc();
            if ($account === null) {
                $statement->close();
                throw new RuntimeException('Required active general-ledger account is missing: ' . $code);
            }
            $accountIds[$code] = (int) $account['id'];
        }
        $statement->close();

        return $accountIds;
    }

    private static function createJournal(
        mysqli $db,
        int $branchId,
        string $branchCode,
        int $userId,
        string $sourceType,
        int $sourceId,
        string $description,
        array $lines
    ): int {
        $entryNo = self::nextNumber($db, $branchId, 'journal', 'JE', $branchCode, date('Ymd'));
        $entryTotal = '0.00';
        $statement = $db->prepare(
            'INSERT INTO journal_entries '
            . '(entry_no, branch_id, entry_date, source_type, source_id, description, total_amount, created_by) '
            . 'VALUES (?, ?, CURRENT_DATE(), ?, ?, ?, ?, ?)'
        );
        $statement->bind_param(
            'sisisdi',
            $entryNo,
            $branchId,
            $sourceType,
            $sourceId,
            $description,
            $entryTotal,
            $userId
        );
        $statement->execute();
        $journalId = (int) $db->insert_id;
        $statement->close();

        $lineStatement = $db->prepare(
            'INSERT INTO journal_lines '
            . '(journal_entry_id, line_no, gl_account_id, branch_id, financial_account_id, supplier_id, debit, credit, memo) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $lineNo = 0;
        $totalDebits = 0;
        $totalCredits = 0;
        foreach ($lines as [$glAccountId, $financialAccountId, $supplierId, $debitCents, $creditCents, $memo]) {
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
                $supplierId,
                $debit,
                $credit,
                $memo
            );
            $lineStatement->execute();
        }
        $lineStatement->close();

        if ($totalDebits !== $totalCredits) {
            throw new RuntimeException('The purchase journal entry is not balanced.');
        }
        $entryTotal = self::decimal($totalDebits);
        $totalStatement = $db->prepare('UPDATE journal_entries SET total_amount = ? WHERE id = ?');
        $totalStatement->bind_param('di', $entryTotal, $journalId);
        $totalStatement->execute();
        $totalStatement->close();

        return $journalId;
    }

    private static function receiveStock(
        mysqli $db,
        int $branchId,
        int $warehouseId,
        int $productId,
        float $quantity,
        float $unitCost,
        int $purchaseId,
        int $purchaseItemId,
        int $supplierId,
        int $userId,
        string $purchaseNo
    ): void {
        $balanceStatement = $db->prepare(
            'SELECT qty_on_hand, avg_cost FROM stock_balances '
            . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ? FOR UPDATE'
        );
        $balanceStatement->bind_param('iii', $warehouseId, $productId, $branchId);
        $balanceStatement->execute();
        $balance = $balanceStatement->get_result()->fetch_assoc();
        $balanceStatement->close();

        if ($balance === null) {
            $newQuantity = $quantity;
            $newAverageCost = $unitCost;
            $insert = $db->prepare(
                'INSERT INTO stock_balances (warehouse_id, product_id, branch_id, qty_on_hand, avg_cost, last_movement_at) '
                . 'VALUES (?, ?, ?, ?, ?, NOW())'
            );
            $insert->bind_param('iiidd', $warehouseId, $productId, $branchId, $newQuantity, $newAverageCost);
            $insert->execute();
            $insert->close();
        } else {
            $oldQuantity = (float) $balance['qty_on_hand'];
            $newQuantity = $oldQuantity + $quantity;
            if ($oldQuantity < 0 || $newQuantity <= 0) {
                throw new RuntimeException('The existing stock balance is invalid; purchase posting was stopped.');
            }
            $newAverageCost = ($oldQuantity * (float) $balance['avg_cost'] + $quantity * $unitCost) / $newQuantity;
            $update = $db->prepare(
                'UPDATE stock_balances SET qty_on_hand = ?, avg_cost = ?, last_movement_at = NOW() '
                . 'WHERE warehouse_id = ? AND product_id = ? AND branch_id = ?'
            );
            $update->bind_param('ddiii', $newQuantity, $newAverageCost, $warehouseId, $productId, $branchId);
            $update->execute();
            $update->close();
        }

        $updateProduct = $db->prepare(
            'UPDATE products SET last_cost = ?, default_supplier_id = COALESCE(default_supplier_id, ?), updated_by = ? '
            . 'WHERE id = ?'
        );
        $updateProduct->bind_param('diii', $unitCost, $supplierId, $userId, $productId);
        $updateProduct->execute();
        $updateProduct->close();

        $movementType = 'purchase_in';
        $movementDate = date('Y-m-d');
        $notes = 'Received on purchase ' . $purchaseNo;
        $movement = $db->prepare(
            'INSERT INTO stock_movements '
            . '(branch_id, warehouse_id, product_id, movement_type, qty_change, unit_cost, balance_after, '
            . 'ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
            . "VALUES (?, ?, ?, ?, ?, ?, ?, 'purchase', ?, ?, ?, ?, ?)"
        );
        $balanceAfter = $newQuantity;
        $movement->bind_param(
            'iiisdddiissi',
            $branchId,
            $warehouseId,
            $productId,
            $movementType,
            $quantity,
            $unitCost,
            $balanceAfter,
            $purchaseId,
            $purchaseItemId,
            $movementDate,
            $notes,
            $userId
        );
        $movement->execute();
        $movement->close();
    }

    private static function allocate(int $totalCents, array $weights): array
    {
        $weightTotal = array_sum($weights);
        if ($weightTotal <= 0) {
            throw new InvalidArgumentException('Purchase item totals must be positive.');
        }
        $allocations = [];
        $allocated = 0;
        $lastIndex = count($weights) - 1;
        foreach ($weights as $index => $weight) {
            $share = $index === $lastIndex
                ? $totalCents - $allocated
                : (int) floor($totalCents * $weight / $weightTotal);
            $allocations[] = $share;
            $allocated += $share;
        }

        return $allocations;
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
            throw new RuntimeException('Unable to allocate a purchase document number.');
        }

        $next = (int) $sequence['last_number'] + 1;
        $sequenceId = (int) $sequence['id'];
        $update = $db->prepare('UPDATE document_sequences SET last_number = ? WHERE id = ?');
        $update->bind_param('ii', $next, $sequenceId);
        $update->execute();
        $update->close();

        return $prefix . '-' . strtoupper($branchCode) . '-' . $period . '-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function audit(
        mysqli $db,
        int $userId,
        int $branchId,
        string $entityType,
        int $entityId,
        ?array $oldValues,
        array $newValues
    ): void {
        $action = $oldValues === null ? 'create' : 'update';
        $oldJson = $oldValues === null
            ? null
            : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $statement = $db->prepare(
            'INSERT INTO audit_logs (user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->bind_param(
            'iississss',
            $userId,
            $branchId,
            $action,
            $entityType,
            $entityId,
            $oldJson,
            $newJson,
            $ipAddress,
            $userAgent
        );
        $statement->execute();
        $statement->close();
    }

    private static function dateOrNull(mixed $value): ?string
    {
        $value = trim(self::text($value));
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Enter a valid purchase due date.');
        }

        return $value;
    }

    private static function moneyCents(mixed $value): int
    {
        $value = trim(self::text($value));
        if ($value === '') {
            return 0;
        }
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Enter a valid non-negative amount with up to two decimals.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    private static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function decimal4(float $amount): string
    {
        return number_format($amount, 4, '.', '');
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
