<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/backend/RepairPaymentService.php';

function safeRedirect($url) {
    if (!headers_sent()) {
        header("Location: " . $url);
        exit;
    } else {
        echo "<script>window.location.href='" . addslashes($url) . "';</script>";
        echo "<noscript><meta http-equiv='refresh' content='0;url=" . htmlspecialchars($url) . "'></noscript>";
        exit;
    }
}

function resolveRepairCustomer(PDO $pdo, int $customerId, string $name, string $phone, int $branchId, int $userId): int {
    $name = trim($name);
    $phone = trim($phone);
    if ($name === '' || strlen($name) > 150 || strlen($phone) > 30) {
        throw new InvalidArgumentException('Enter a customer name and a phone number no longer than 30 characters.');
    }

    $normalizedPhone = preg_replace('/\D+/', '', $phone);
    $normalizedPhone = $normalizedPhone === '' ? null : $normalizedPhone;
    if ($normalizedPhone !== null && strlen($normalizedPhone) > 20) {
        throw new InvalidArgumentException('The customer phone number is too long.');
    }

    if ($customerId > 0) {
        $customerQuery = $pdo->prepare(
            "SELECT id FROM customers WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1"
        );
        $customerQuery->execute([$customerId]);
        if (!$customerQuery->fetchColumn()) {
            throw new InvalidArgumentException('Choose an active customer or enter a new customer name.');
        }
        return $customerId;
    }

    if ($normalizedPhone === null) {
        $customerQuery = $pdo->prepare(
            "SELECT id FROM customers WHERE name = ? AND phone_normalized IS NULL "
            . "AND status = 'active' AND deleted_at IS NULL LIMIT 1"
        );
        $customerQuery->execute([$name]);
    } else {
        $customerQuery = $pdo->prepare(
            "SELECT id FROM customers WHERE name = ? AND phone_normalized = ? "
            . "AND status = 'active' AND deleted_at IS NULL LIMIT 1"
        );
        $customerQuery->execute([$name, $normalizedPhone]);
    }
    $existingCustomerId = (int) $customerQuery->fetchColumn();
    if ($existingCustomerId > 0) {
        return $existingCustomerId;
    }

    $insertCustomer = $pdo->prepare(
        'INSERT INTO customers (code, name, phone, phone_normalized, home_branch_id, created_by) '
        . 'VALUES (?, ?, ?, ?, ?, ?)'
    );
    $insertCustomer->execute([
        'CUS-' . strtoupper(bin2hex(random_bytes(6))),
        $name,
        $phone === '' ? null : $phone,
        $normalizedPhone,
        $branchId,
        $userId > 0 ? $userId : null,
    ]);

    return (int) $pdo->lastInsertId();
}

function normalizeRepairParts(array $parts): array {
    if (count($parts) > 50) {
        throw new InvalidArgumentException('A repair can include up to 50 spare-part lines.');
    }

    $normalized = [];
    foreach ($parts as $part) {
        if (!is_array($part)) {
            throw new InvalidArgumentException('A spare-part line is invalid.');
        }
        $productId = filter_var($part['product_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($part['qty'] ?? null, FILTER_VALIDATE_INT);
        $price = $part['price'] ?? null;
        if (
            $productId === false || $productId <= 0
            || $quantity === false || $quantity <= 0 || $quantity > 1000000
            || !is_numeric($price) || !is_finite((float) $price)
            || (float) $price < 0 || (float) $price > 999999999999.99
        ) {
            throw new InvalidArgumentException('Enter a valid spare part, quantity, and price.');
        }

        $unitPriceCents = (int) round((float) $price * 100, 0, PHP_ROUND_HALF_UP);
        $lineTotalCents = $quantity * $unitPriceCents;
        if ($lineTotalCents > 99999999999999) {
            throw new InvalidArgumentException('A spare-part price exceeds the supported amount.');
        }
        $normalized[] = [
            'product_id' => (int) $productId,
            'qty' => (int) $quantity,
            'unit_price_cents' => $unitPriceCents,
            'line_total_cents' => $lineTotalCents,
        ];
    }

    return $normalized;
}

function validateRepairPaidAmount(mixed $input, float $totalAmount): float {
    if (!is_string($input) && !is_int($input) && !is_float($input)) {
        throw new InvalidArgumentException('Enter a valid amount paid.');
    }

    $value = trim((string) $input);
    if ($value === '') {
        $value = '0';
    }
    if (
        !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)
        || (float) $value > 999999999999.99
    ) {
        throw new InvalidArgumentException('Enter a valid amount paid with no more than two decimal places.');
    }

    $paidAmount = (float) $value;
    if ($paidAmount > $totalAmount) {
        throw new InvalidArgumentException('Amount paid cannot exceed the repair total.');
    }

    return $paidAmount;
}

function saveRepairParts(PDO $pdo, int $repairJobId, int $branchId, int $userId, string $intakeDate, array $parts): int {
    if ($parts === []) {
        return 0;
    }
    $partsCostCents = 0;

    $productQuery = $pdo->prepare(
        "SELECT id, is_serialized FROM products "
        . "WHERE id = ? AND status = 'active' AND product_kind = 'stock' LIMIT 1 FOR UPDATE"
    );
    $stockQuery = $pdo->prepare(
        "SELECT sb.warehouse_id, sb.qty_on_hand, sb.avg_cost "
        . "FROM stock_balances sb JOIN warehouses w ON w.id = sb.warehouse_id "
        . "WHERE sb.branch_id = ? AND sb.product_id = ? AND w.branch_id = sb.branch_id "
        . "AND w.status = 'active' AND sb.qty_on_hand > 0 "
        . "ORDER BY w.is_default DESC, w.id FOR UPDATE"
    );
    $stockUpdate = $pdo->prepare(
        'UPDATE stock_balances SET qty_on_hand = qty_on_hand - ?, last_movement_at = NOW() '
        . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? AND qty_on_hand >= ?'
    );
    $partInsert = $pdo->prepare(
        'INSERT INTO repair_job_parts '
        . '(repair_job_id, warehouse_id, product_id, qty, unit_price, unit_cost, charge_mode, line_total) '
        . "VALUES (?, ?, ?, ?, ?, ?, 'billed', ?)"
    );
    $movementInsert = $pdo->prepare(
        'INSERT INTO stock_movements '
        . '(branch_id, warehouse_id, product_id, movement_type, qty_change, unit_cost, balance_after, '
        . 'ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
        . "VALUES (?, ?, ?, 'repair_part_out', ?, ?, ?, 'repair_job', ?, ?, ?, ?, ?)"
    );

    foreach ($parts as $part) {
        $productQuery->execute([$part['product_id']]);
        $product = $productQuery->fetch(PDO::FETCH_ASSOC);
        if ($product === false) {
            throw new InvalidArgumentException('A selected spare part is no longer active.');
        }
        if ((bool) $product['is_serialized']) {
            throw new InvalidArgumentException(
                'Serialized products cannot be used as repair parts until individual-unit tracking is configured.'
            );
        }

        $stockQuery->execute([$branchId, $part['product_id']]);
        $stockRows = $stockQuery->fetchAll(PDO::FETCH_ASSOC);
        $available = array_sum(array_map(
            static fn(array $stock): float => (float) $stock['qty_on_hand'],
            $stockRows
        ));
        if ($available < $part['qty']) {
            throw new InvalidArgumentException('There is not enough branch stock for a selected spare part.');
        }

        $remainingQty = $part['qty'];
        foreach ($stockRows as $stock) {
            if ($remainingQty <= 0) {
                break;
            }
            $allocatedQty = min($remainingQty, (float) $stock['qty_on_hand']);
            if ($allocatedQty <= 0) {
                continue;
            }

            $unitCost = (float) $stock['avg_cost'];
            $partsCostCents += (int) round($allocatedQty * $unitCost * 100, 0, PHP_ROUND_HALF_UP);
            $newBalance = (float) $stock['qty_on_hand'] - $allocatedQty;
            $stockUpdate->execute([
                number_format($allocatedQty, 3, '.', ''),
                $branchId,
                (int) $stock['warehouse_id'],
                $part['product_id'],
                number_format($allocatedQty, 3, '.', ''),
            ]);
            if ($stockUpdate->rowCount() !== 1) {
                throw new RuntimeException('Inventory changed while saving the repair. Reload and try again.');
            }

            $lineTotalCents = (int) round($allocatedQty * $part['unit_price_cents'], 0, PHP_ROUND_HALF_UP);
            $partInsert->execute([
                $repairJobId,
                (int) $stock['warehouse_id'],
                $part['product_id'],
                number_format($allocatedQty, 3, '.', ''),
                number_format($part['unit_price_cents'] / 100, 2, '.', ''),
                number_format($unitCost, 4, '.', ''),
                number_format($lineTotalCents / 100, 2, '.', ''),
            ]);
            $partId = (int) $pdo->lastInsertId();
            $movementInsert->execute([
                $branchId,
                (int) $stock['warehouse_id'],
                $part['product_id'],
                number_format(-$allocatedQty, 3, '.', ''),
                number_format($unitCost, 4, '.', ''),
                number_format(max(0, $newBalance), 3, '.', ''),
                $repairJobId,
                $partId,
                $intakeDate,
                'Parts issued to repair job ' . $repairJobId,
                $userId > 0 ? $userId : null,
            ]);
            $remainingQty -= $allocatedQty;
        }
    }

    return $partsCostCents;
}

function restoreRepairParts(PDO $pdo, int $repairJobId, int $branchId, int $userId, string $movementDate): void {
    $partsQuery = $pdo->prepare(
        "SELECT id, warehouse_id, product_id, qty, unit_cost "
        . "FROM repair_job_parts WHERE repair_job_id = ? AND status = 'attached' AND charge_mode = 'billed' "
        . 'ORDER BY id FOR UPDATE'
    );
    $partsQuery->execute([$repairJobId]);
    $parts = $partsQuery->fetchAll(PDO::FETCH_ASSOC);
    if ($parts === []) {
        return;
    }

    $stockQuery = $pdo->prepare(
        'SELECT qty_on_hand FROM stock_balances '
        . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ? FOR UPDATE'
    );
    $stockUpdate = $pdo->prepare(
        'UPDATE stock_balances SET qty_on_hand = ?, last_movement_at = NOW() '
        . 'WHERE branch_id = ? AND warehouse_id = ? AND product_id = ?'
    );
    $movementInsert = $pdo->prepare(
        'INSERT INTO stock_movements '
        . '(branch_id, warehouse_id, product_id, movement_type, qty_change, unit_cost, balance_after, '
        . 'ref_type, ref_id, ref_line_id, movement_date, notes, created_by) '
        . "VALUES (?, ?, ?, 'repair_part_return', ?, ?, ?, 'repair_job', ?, ?, ?, ?, ?)"
    );
    $partUpdate = $pdo->prepare(
        "UPDATE repair_job_parts SET status = 'removed', removed_at = NOW() "
        . "WHERE id = ? AND status = 'attached'"
    );

    foreach ($parts as $part) {
        $warehouseId = (int) $part['warehouse_id'];
        $productId = (int) $part['product_id'];
        $quantity = (float) $part['qty'];
        $stockQuery->execute([$branchId, $warehouseId, $productId]);
        $currentQuantity = $stockQuery->fetchColumn();
        if ($currentQuantity === false) {
            throw new RuntimeException('The original repair-part stock balance is missing.');
        }

        $newQuantity = (float) $currentQuantity + $quantity;
        $stockUpdate->execute([
            number_format($newQuantity, 3, '.', ''),
            $branchId,
            $warehouseId,
            $productId,
        ]);
        $movementInsert->execute([
            $branchId,
            $warehouseId,
            $productId,
            number_format($quantity, 3, '.', ''),
            number_format((float) $part['unit_cost'], 4, '.', ''),
            number_format($newQuantity, 3, '.', ''),
            $repairJobId,
            (int) $part['id'],
            $movementDate,
            'Parts returned while editing repair job ' . $repairJobId,
            $userId > 0 ? $userId : null,
        ]);
        $partUpdate->execute([(int) $part['id']]);
        if ($partUpdate->rowCount() !== 1) {
            throw new RuntimeException('A repair-part line changed while the repair was being edited.');
        }
    }
}

$errorMsg = '';
$formPaymentMethod = 'Cash';
$formPaymentReference = '';
$formPaidAmount = '0.00';

// Resolve the branch scope before loading an editable repair.
$repairBranchId = (int) ($_SESSION['user']['branch_id'] ?? 0);
if ($repairBranchId <= 0) {
    $repairBranchId = -1;
}
if (!empty($_SESSION['user']['is_super_admin'])) {
    if ($currentBranch === 'All Branches') {
        $repairBranchId = 0;
    } else {
        $branchStmt = $pdo->prepare('SELECT id FROM branches WHERE name = ? LIMIT 1');
        $branchStmt->execute([$currentBranch]);
        $selectedBranchId = (int) $branchStmt->fetchColumn();
        $repairBranchId = $selectedBranchId > 0 ? $selectedBranchId : -1;
    }
}

// Edit Mode check
$editId = intval($_GET['edit_id'] ?? 0);
$editJob = null;
$editParts = [];
if ($editId > 0) {
    $stmt = $pdo->prepare(
        "SELECT r.*, c.name AS customer_name, c.phone AS customer_phone, "
        . "r.device_name AS device_model, r.repair_service_id AS service_id, "
        . "r.service_description AS service_name, r.service_price AS service_cost, "
        . "r.discount_amount AS discount, r.expected_completion_date AS expected_date, "
        . "COALESCE(parts.parts_cost, 0) AS parts_cost, "
        . "GREATEST(0, r.service_price + COALESCE(parts.parts_cost, 0) - r.discount_amount) AS total_amount, "
        . "COALESCE(payments.paid_amount, 0) AS paid_amount, "
        . "COALESCE(("
        . "SELECT CASE pm.code WHEN 'zaad' THEN 'Zaad Services' WHEN 'edahab' THEN 'E-Dahab' "
        . "WHEN 'bank' THEN 'Bank Transfer' ELSE 'Cash' END "
        . "FROM customer_payments cp "
        . "LEFT JOIN payment_methods pm ON pm.id = cp.payment_method_id "
        . "WHERE cp.repair_job_id = r.id AND cp.status = 'posted' AND cp.direction = 'in' "
        . "ORDER BY cp.id DESC LIMIT 1"
        . "), 'Cash') AS payment_method "
        . "FROM repair_jobs r "
        . "LEFT JOIN customers c ON c.id = r.customer_id "
        . "LEFT JOIN ("
        . "SELECT repair_job_id, SUM(line_total) AS parts_cost FROM repair_job_parts "
        . "WHERE status = 'attached' AND charge_mode = 'billed' GROUP BY repair_job_id"
        . ") parts ON parts.repair_job_id = r.id "
        . "LEFT JOIN ("
        . "SELECT cp.repair_job_id, "
        . "SUM(CASE WHEN cp.direction = 'in' THEN cp.amount + cp.discount_amount "
        . "WHEN cp.direction = 'out' THEN -cp.amount ELSE 0 END) AS paid_amount "
        . "FROM customer_payments cp "
        . "WHERE cp.status = 'posted' AND cp.repair_job_id IS NOT NULL "
        . "GROUP BY cp.repair_job_id"
        . ") payments ON payments.repair_job_id = r.id "
        . "WHERE r.id = ? AND (? = 0 OR r.branch_id = ?)"
    );
    $stmt->execute([$editId, $repairBranchId, $repairBranchId]);
    $editJob = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($editJob) {
        $editJob['status'] = [
            'received' => 'Received',
            'in_progress' => 'In Progress',
            'ready_for_pickup' => 'Ready',
            'delivered' => 'Delivered',
        ][$editJob['status']] ?? $editJob['status'];
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $formPaymentMethod = (string) ($editJob['payment_method'] ?? 'Cash');
            $formPaidAmount = number_format((float) ($editJob['paid_amount'] ?? 0), 2, '.', '');
        }
        $pStmt = $pdo->prepare(
            "SELECT rjp.product_id, p.name AS part_name, rjp.qty, rjp.unit_price AS price "
            . "FROM repair_job_parts rjp "
            . "LEFT JOIN products p ON p.id = rjp.product_id "
            . "WHERE rjp.repair_job_id = ? AND rjp.status = 'attached' AND rjp.charge_mode = 'billed' "
            . "ORDER BY rjp.id"
        );
        $pStmt->execute([$editId]);
        $editParts = $pStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Fetch all Customers, Technicians, Services, and Products
$customers = $pdo->query("SELECT id, name, phone FROM customers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$technicianStmt = $pdo->prepare(
    "SELECT id, full_name AS name, phone FROM technicians "
    . "WHERE status = 'active' AND (? = 0 OR branch_id = ?) ORDER BY full_name ASC"
);
$technicianStmt->execute([$repairBranchId, $repairBranchId]);
$technicians = $technicianStmt->fetchAll(PDO::FETCH_ASSOC);
$services = $pdo->query(
    "SELECT id, name, default_labor_price AS labor_cost FROM repair_services "
    . "WHERE status = 'active' ORDER BY name ASC"
)->fetchAll(PDO::FETCH_ASSOC);
$productStmt = $pdo->prepare(
    "SELECT p.id, p.name, p.barcode, p.retail_price, "
    . "COALESCE(SUM(CASE WHEN w.id IS NOT NULL THEN sb.qty_on_hand ELSE 0 END), 0) AS stock_qty "
    . "FROM products p LEFT JOIN stock_balances sb "
    . "ON sb.product_id = p.id AND (? = 0 OR sb.branch_id = ?) "
    . "LEFT JOIN warehouses w ON w.id = sb.warehouse_id AND w.branch_id = sb.branch_id AND w.status = 'active' "
    . "WHERE p.status = 'active' AND p.product_kind = 'stock' AND p.is_serialized = 0 "
    . "GROUP BY p.id, p.name, p.barcode, p.retail_price "
    . "ORDER BY p.name ASC LIMIT 100"
);
$productStmt->execute([$repairBranchId, $repairBranchId]);
$inventoryProducts = $productStmt->fetchAll(PDO::FETCH_ASSOC);

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_repair_job'])) {
    $customerId = intval($_POST['customer_id'] ?? 0);
    $customerName = trim($_POST['customer_name'] ?? '');
    $customerPhone = trim($_POST['customer_phone'] ?? '');

    $deviceModel = trim($_POST['device_model'] ?? '');
    $brand = trim($_POST['brand'] ?? '');
    $serialImei = trim($_POST['serial_imei'] ?? '');
    $passcode = trim($_POST['passcode'] ?? '');
    $reportedProblem = trim($_POST['reported_problem'] ?? '');
    $diagnosticNotes = trim($_POST['diagnostic_notes'] ?? '');

    $techId = intval($_POST['technician_id'] ?? 0);
    $techName = 'Unassigned';
    if ($techId > 0) {
        $tStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE id = ?");
        $tStmt->execute([$techId]);
        $techName = $tStmt->fetchColumn() ?: 'Unassigned';
    }

    $initialStatus = trim($_POST['initial_status'] ?? 'Received');
    $intakeDate = trim($_POST['intake_date'] ?? date('Y-m-d'));
    $expectedDate = !empty($_POST['expected_date']) ? trim($_POST['expected_date']) : null;

    $serviceId = 0;
    // Combine up to 3 service rows into one aggregated name + cost
    $serviceParts = [];
    $serviceCost = 0.00;
    if (isset($_POST['services']) && is_array($_POST['services'])) {
        foreach ($_POST['services'] as $svc) {
            $sName = trim($svc['name'] ?? '');
            $sCost = floatval($svc['cost'] ?? 0);
            if (!empty($sName) || $sCost > 0) {
                if (!empty($sName)) $serviceParts[] = $sName;
                $serviceCost += $sCost;
            }
        }
    }
    // Fallback: single hidden service_cost field
    if (empty($serviceParts) && floatval($_POST['service_cost'] ?? 0) > 0) {
        $serviceCost = floatval($_POST['service_cost']);
        $singleDesc = trim($_POST['custom_service_desc'] ?? '');
        if (!empty($singleDesc)) $serviceParts[] = $singleDesc;
    }
    $serviceName = !empty($serviceParts) ? implode(' + ', $serviceParts) : '';

    $techCost = floatval($_POST['technician_cost'] ?? 0);
    $partsCost = 0.0;
    $discount = floatval($_POST['discount'] ?? 0);
    $totalAmount = max(0, ($serviceCost + $partsCost) - $discount);
    $paidAmount = 0.0;
    $rawPaymentMethod = $_POST['payment_method'] ?? 'Cash';
    $paymentMethod = is_string($rawPaymentMethod) ? trim($rawPaymentMethod) : '';
    $rawPaymentReference = $_POST['reference_no'] ?? '';
    $paymentReference = is_string($rawPaymentReference) ? trim($rawPaymentReference) : '';
    $rawPaidAmount = $_POST['paid_amount'] ?? '0.00';
    $formPaidAmount = is_string($rawPaidAmount) ? $rawPaidAmount : '0.00';
    $formPaymentMethod = $paymentMethod;
    $formPaymentReference = $paymentReference;
    $branch = $currentBranch !== 'All Branches' ? $currentBranch : 'Boorama Branch';
    $createdBy = $_SESSION['user']['name'] ?? 'Admin';

    if (empty($customerName) || empty($deviceModel) || empty($reportedProblem)) {
        $errorMsg = "Fadlan buuxi Macmiilka, Qalabka (Device Model), iyo Dhibaatada jirta (Problem Description).";
    } else {
        $jobBranchId = $editId > 0 && $editJob
            ? (int) $editJob['branch_id']
            : ($repairBranchId > 0 ? $repairBranchId : (int) ($_SESSION['user']['branch_id'] ?? 0));
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        try {
            if ($jobBranchId <= 0) {
                throw new InvalidArgumentException('Choose a valid branch before registering the repair.');
            }
            if ($editId > 0 && !$editJob) {
                throw new InvalidArgumentException('The repair job was not found or is outside your branch access.');
            }
            if ($userId <= 0) {
                throw new InvalidArgumentException('A valid user session is required to save a repair.');
            }
            $pdo->beginTransaction();
            $repairParts = normalizeRepairParts(
                isset($_POST['parts']) && is_array($_POST['parts']) ? $_POST['parts'] : []
            );
            $partsCost = array_sum(array_column($repairParts, 'line_total_cents')) / 100;
            $totalAmount = max(0, ($serviceCost + $partsCost) - $discount);
            if ($editId > 0) {
                if ($customerId !== (int) $editJob['customer_id']) {
                    throw new InvalidArgumentException(
                        'A repair with posted payments cannot be reassigned to another customer.'
                    );
                }
                $customerId = (int) $editJob['customer_id'];
                $paidAmount = (float) $editJob['paid_amount'];
            } else {
                $paidAmount = validateRepairPaidAmount($_POST['paid_amount'] ?? '0', $totalAmount);
                $customerId = resolveRepairCustomer(
                    $pdo,
                    $customerId,
                    $customerName,
                    $customerPhone,
                    $jobBranchId,
                    $userId
                );
            }

            $statusMap = [
                'Received' => 'received',
                'In Progress' => 'in_progress',
                'Ready' => 'ready_for_pickup',
                'Delivered' => 'delivered',
            ];
            if (!isset($statusMap[$initialStatus])) {
                throw new InvalidArgumentException('Select a valid repair status.');
            }
            $jobStatus = $statusMap[$initialStatus];

            if ($editId > 0) {
                $lockedJobQuery = $pdo->prepare(
                    'SELECT * FROM repair_jobs WHERE id = ? AND branch_id = ? FOR UPDATE'
                );
                $lockedJobQuery->execute([$editId, $jobBranchId]);
                $lockedJob = $lockedJobQuery->fetch(PDO::FETCH_ASSOC);
                if (!$lockedJob || (int) $lockedJob['customer_id'] !== $customerId) {
                    throw new InvalidArgumentException(
                        'The repair changed or is no longer available in this branch. Reload and try again.'
                    );
                }

                $oldPartsQuery = $pdo->prepare(
                    "SELECT COALESCE(SUM(line_total), 0) AS billed_parts, "
                    . "COALESCE(SUM(ROUND(qty * unit_cost * 100, 0)), 0) AS parts_cost_cents "
                    . "FROM repair_job_parts WHERE repair_job_id = ? "
                    . "AND status = 'attached' AND charge_mode = 'billed'"
                );
                $oldPartsQuery->execute([$editId]);
                $oldParts = $oldPartsQuery->fetch(PDO::FETCH_ASSOC);
                $oldPartsAmount = (float) ($oldParts['billed_parts'] ?? 0);
                $oldPartsCostCents = (int) round((float) ($oldParts['parts_cost_cents'] ?? 0));
                $oldTotalCents = max(
                    0,
                    (int) round((
                        (float) $lockedJob['service_price']
                        + $oldPartsAmount
                        - (float) $lockedJob['discount_amount']
                    ) * 100)
                );

                restoreRepairParts($pdo, $editId, $jobBranchId, $userId, $intakeDate);
                $updateJob = $pdo->prepare(
                    'UPDATE repair_jobs SET device_name = ?, brand = ?, serial_imei = ?, '
                    . 'reported_problem = ?, diagnostic_notes = ?, technician_id = ?, technician_cost = ?, '
                    . 'status = ?, intake_date = ?, expected_completion_date = ?, service_description = ?, '
                    . 'service_price = ?, discount_amount = ?, updated_by = ? '
                    . 'WHERE id = ? AND branch_id = ?'
                );
                $updateJob->execute([
                    $deviceModel,
                    $brand !== '' ? $brand : null,
                    $serialImei !== '' ? $serialImei : null,
                    $reportedProblem,
                    $diagnosticNotes !== '' ? $diagnosticNotes : null,
                    $techId > 0 ? $techId : null,
                    $techCost,
                    $jobStatus,
                    $intakeDate,
                    $expectedDate,
                    $serviceName !== '' ? $serviceName : null,
                    $serviceCost,
                    $discount,
                    $userId,
                    $editId,
                    $jobBranchId,
                ]);
                $savedId = $editId;
                $partsCostCents = saveRepairParts(
                    $pdo,
                    $savedId,
                    $jobBranchId,
                    $userId,
                    $intakeDate,
                    $repairParts
                );
                RepairPaymentService::updateTechnicianAccrual(
                    $pdo,
                    $savedId,
                    $jobBranchId,
                    $userId,
                    (int) ($lockedJob['technician_id'] ?? 0),
                    (int) round((float) $lockedJob['technician_cost'] * 100),
                    $techId,
                    (int) round($techCost * 100),
                    (string) $lockedJob['job_no']
                );
                RepairPaymentService::updateRepairFinancials(
                    $pdo,
                    $savedId,
                    $jobBranchId,
                    $customerId,
                    $userId,
                    (string) $lockedJob['job_no'],
                    $oldTotalCents,
                    $oldPartsCostCents,
                    (int) round($totalAmount * 100),
                    $partsCostCents
                );
            } else {
            $jobNum = 'REP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $insert = $pdo->prepare("
                INSERT INTO repair_jobs
                (job_no, branch_id, customer_id, device_name, brand, serial_imei, reported_problem,
                 diagnostic_notes, technician_id, technician_cost, status, intake_date,
                 expected_completion_date, service_description, service_price, discount_amount, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insert->execute([
                $jobNum, $jobBranchId, $customerId, $deviceModel, $brand ?: null, $serialImei ?: null,
                $reportedProblem, $diagnosticNotes ?: null, $techId ?: null, $techCost, $jobStatus,
                $intakeDate, $expectedDate, $serviceName ?: null, $serviceCost, $discount,
                $userId > 0 ? $userId : null
            ]);
            $savedId = $pdo->lastInsertId();

            // Credit technician's balance if technician cost assigned
            if ($techId > 0 && $techCost > 0) {
                $pdo->prepare("UPDATE technicians SET current_balance = current_balance + ? WHERE id = ?")->execute([$techCost, $techId]);
            }

            }

        if ($editId === 0) {
            $partsCostCents = saveRepairParts(
                $pdo,
                (int) $savedId,
                $jobBranchId,
                $userId,
                $intakeDate,
                $repairParts
            );
            RepairPaymentService::postInitialPayment(
                $pdo,
                (int) $savedId,
                $jobBranchId,
                $customerId,
                $userId,
                $jobNum,
                $intakeDate,
                $paymentMethod,
                $paymentReference,
                (int) round($totalAmount * 100),
                (int) round($paidAmount * 100),
                $partsCostCents
            );
        }

            $pdo->commit();
            safeRedirect("repair_ticket.php?id=" . $savedId);
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = $exception->getMessage();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Repair job save failed: ' . $exception->getMessage());
            $errorMsg = 'The repair job could not be saved. No repair or customer changes were kept.';
        }
    }
}
?>

<main class="flex-1 min-w-0 space-y-4">
    <!-- Top Header matching Screenshot 4 -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="flex items-center gap-2.5">
            <div class="w-8 h-8 rounded-xl bg-amber-500/10 text-amber-500 flex items-center justify-center shrink-0">
                <i data-lucide="wrench" class="w-5 h-5 text-amber-500"></i>
            </div>
            <div>
                <h1 class="text-lg font-black text-slate-800 tracking-tight">
                    <?= $editJob ? 'Edit Repair Job Ticket' : 'Create Repair Job Ticket' ?>
                </h1>
                <p class="text-xs text-slate-400 font-medium">Record device diagnostics, customer specs, technician
                    tasking, and billing</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="technicians.php?report=costs"
                class="px-3.5 py-2 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold text-xs shadow-xs transition-colors flex items-center gap-1.5">
                <i data-lucide="trending-up" class="w-3.5 h-3.5 text-emerald-600"></i>
                <span>Technician Costs</span>
            </a>
            <a href="repairs.php"
                class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shadow-xs transition-colors flex items-center gap-1.5">
                <i data-lucide="arrow-left" class="w-3.5 h-3.5 text-slate-500"></i>
                <span>Back to Repairs</span>
            </a>
        </div>
    </div>

    <!-- Alert Messages -->
    <?php if (!empty($errorMsg)): ?>
    <div
        class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold flex items-center gap-2">
        <i data-lucide="alert-circle" class="w-4 h-4 text-red-500 shrink-0"></i>
        <span><?= htmlspecialchars($errorMsg) ?></span>
    </div>
    <?php endif; ?>

    <!-- Main Repair Ticket Form matching Screenshot 4 (6 Cards in Grid) -->
    <form method="POST" action="create_repair.php<?= $editId ? '?edit_id=' . $editId : '' ?>" id="repair-form"
        class="space-y-4">
        <input type="hidden" name="save_repair_job" value="1">

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">

            <!-- ════════ LEFT COLUMN ════════ -->
            <div class="space-y-4">

                <!-- ── 1. Customer Information ── -->
                <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
                    <div class="bg-[#c00000] text-white px-4 py-2.5 flex items-center justify-between">
                        <div class="flex items-center gap-2 font-black text-xs uppercase tracking-wide">
                            <i data-lucide="user" class="w-4 h-4"></i>
                            <span>1. Customer Information</span>
                        </div>
                        <button type="button" onclick="openNewCustomerQuickModal()"
                            class="px-2.5 py-0.5 rounded-lg bg-white/20 hover:bg-white/30 text-white font-extrabold text-[10px] tracking-tight">
                            + New Customer
                        </button>
                    </div>
                    <div class="p-4 space-y-3 text-xs">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Search Customer (by Name or Phone) <span
                                    class="text-red-500">*</span></label>
                            <div class="relative">
                                <div
                                    class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none">
                                    <i data-lucide="search" class="w-4 h-4"></i>
                                </div>
                                <select id="customer-select" onchange="onCustomerSelectChange(this)"
                                    class="w-full pl-9 pr-3 py-2.5 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs font-medium">
                                    <option value="">-- Choose Existing Customer or type below --</option>
                                    <?php foreach ($customers as $c): ?>
                                    <option value="<?= $c['id'] ?>" data-name="<?= htmlspecialchars($c['name']) ?>"
                                        data-phone="<?= htmlspecialchars($c['phone'] ?? '') ?>"
                                        <?= ($editJob && $editJob['customer_id'] == $c['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['name']) ?> (<?= htmlspecialchars($c['phone'] ?? '') ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Customer Full Name <span
                                        class="text-red-500">*</span></label>
                                <input type="hidden" name="customer_id" id="customer-id-input"
                                    value="<?= $editJob ? $editJob['customer_id'] : '' ?>">
                                <input type="text" name="customer_name" id="customer-name-input" required
                                    value="<?= $editJob ? htmlspecialchars($editJob['customer_name']) : '' ?>"
                                    placeholder="e.g. Ahmed Mohamed"
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                            </div>
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Phone Number</label>
                                <input type="text" name="customer_phone" id="customer-phone-input"
                                    value="<?= $editJob ? htmlspecialchars($editJob['customer_phone']) : '' ?>"
                                    placeholder="e.g. 063XXXXXXX / 25263..."
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── 2. Device & Problem Description ── -->
                <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
                    <div
                        class="bg-[#c00000] text-white px-4 py-2.5 flex items-center gap-2 font-black text-xs uppercase tracking-wide">
                        <i data-lucide="smartphone" class="w-4 h-4"></i>
                        <span>2. Device &amp; Problem Description</span>
                    </div>
                    <div class="p-4 space-y-3 text-xs">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Device Name / Model <span
                                    class="text-red-500">*</span></label>
                            <input type="text" name="device_model" required
                                value="<?= $editJob ? htmlspecialchars($editJob['device_model']) : '' ?>"
                                placeholder="e.g. iPhone 13 Pro, HP EliteBook 840, Samsung A55"
                                class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                        </div>

                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Reported Problem / Defect <span
                                    class="text-red-500">*</span></label>
                            <textarea name="reported_problem" required rows="2"
                                placeholder="Describe what the customer says is wrong with the device..."
                                class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs"><?= $editJob ? htmlspecialchars($editJob['reported_problem']) : '' ?></textarea>
                        </div>

                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Diagnostic / Initial Inspection
                                Notes</label>
                            <textarea name="diagnostic_notes" rows="2"
                                placeholder="Initial inspection notes by receiving staff..."
                                class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs"><?= $editJob ? htmlspecialchars($editJob['diagnostic_notes']) : '' ?></textarea>
                        </div>
                    </div>
                </div>

                <!-- ── 3. Technician Assignment & Timeline ── -->
                <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
                    <div class="bg-[#c00000] text-white px-4 py-2.5 flex items-center justify-between">
                        <div class="flex items-center gap-2 font-black text-xs uppercase tracking-wide">
                            <i data-lucide="user-cog" class="w-4 h-4"></i>
                            <span>3. Technician Assignment &amp; Timeline</span>
                        </div>
                        <a href="technicians.php" target="_blank"
                            class="px-2.5 py-0.5 rounded-lg bg-white/20 hover:bg-white/30 text-white font-extrabold text-[10px] tracking-tight">
                            + New Technician
                        </a>
                    </div>
                    <div class="p-4 space-y-3 text-xs">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Assigned Technician <span
                                        class="text-red-500">*</span></label>
                                <select name="technician_id"
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                                    <option value="0">-- Select Technician --</option>
                                    <?php foreach ($technicians as $t): ?>
                                    <option value="<?= $t['id'] ?>"
                                        <?= ($editJob && $editJob['technician_id'] == $t['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($t['name']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Initial Status</label>
                                <select name="initial_status"
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs font-bold text-slate-700">
                                    <option value="Received"
                                        <?= ($editJob && $editJob['status'] === 'Received') ? 'selected' : '' ?>>
                                        Received (At Counter)</option>
                                    <option value="In Progress"
                                        <?= ($editJob && $editJob['status'] === 'In Progress') ? 'selected' : '' ?>>In
                                        Progress</option>
                                    <option value="Ready"
                                        <?= ($editJob && $editJob['status'] === 'Ready') ? 'selected' : '' ?>>Ready
                                    </option>
                                    <option value="Delivered"
                                        <?= ($editJob && $editJob['status'] === 'Delivered') ? 'selected' : '' ?>>
                                        Delivered</option>
                                </select>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Intake Date <span
                                        class="text-red-500">*</span></label>
                                <input type="date" name="intake_date" required
                                    value="<?= $editJob ? $editJob['intake_date'] : date('Y-m-d') ?>"
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                            </div>
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Expected Completion Date</label>
                                <input type="date" name="expected_date"
                                    value="<?= $editJob ? $editJob['expected_date'] : date('Y-m-d', strtotime('+1 day')) ?>"
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                            </div>
                        </div>
                    </div>
                </div>

            </div>


            <!-- ════════ RIGHT COLUMN ════════ -->
            <div class="space-y-4">

                <!-- ── 4. Repair Service & Labor (up to 3 services) ── -->
                <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
                    <div class="bg-[#c00000] text-white px-4 py-2.5 flex items-center justify-between">
                        <div class="flex items-center gap-2 font-black text-xs uppercase tracking-wide">
                            <i data-lucide="wrench" class="w-4 h-4"></i>
                            <span>4. Repair Service &amp; Labor</span>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <span
                                class="px-2 py-0.5 rounded-md bg-emerald-500/20 text-emerald-200 font-extrabold text-[9px] border border-emerald-400/30">
                                Max 3 Services
                            </span>
                            <a href="repair_services.php" target="_blank"
                                class="px-2 py-0.5 rounded-lg bg-white/20 hover:bg-white/30 text-white font-extrabold text-[10px]">
                                + New Service
                            </a>
                        </div>
                    </div>
                    <div class="p-4 space-y-3 text-xs">

                        <!-- Info note -->
                        <div
                            class="flex items-start gap-2 p-2.5 bg-blue-50 rounded-xl border border-blue-200/80 text-[11px] text-blue-800">
                            <i data-lucide="info" class="w-3.5 h-3.5 text-blue-500 shrink-0 mt-0.5"></i>
                            <span>Ilaa <strong>3 adeeg</strong> ayaad ku dari kartaa shaqada dayactirka kasta (tusaale:
                                Screen Replace, Back Glass, Speaker Replace). Qiimaha adeegyada dhammaantood waa la
                                uruursan doonaa oo wadarta loogu xisaabin doonaa.</span>
                        </div>

                        <!-- Service Rows Table -->
                        <div class="border border-slate-200 rounded-xl overflow-hidden">
                            <table class="w-full text-left text-xs">
                                <thead
                                    class="bg-slate-50 text-slate-500 text-[10px] uppercase font-black border-b border-slate-200">
                                    <tr>
                                        <th class="py-2 px-3">#</th>
                                        <th class="py-2 px-3">Service / Description</th>
                                        <th class="py-2 px-3 w-28 text-right">Cost ($)</th>
                                        <th class="py-2 px-2 w-8"></th>
                                    </tr>
                                </thead>
                                <tbody id="services-tbody">
                                    <!-- Service Row 1 -->
                                    <tr class="border-b border-slate-100 service-row" id="svc-row-1">
                                        <td class="py-2 px-3 font-black text-slate-400">1</td>
                                        <td class="py-2 px-3">
                                            <div class="flex items-center gap-2">
                                                <select onchange="onServiceDropChange(this, 1)"
                                                    class="w-36 shrink-0 px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs"
                                                    title="Pick from catalog">
                                                    <option value="0" data-cost="0.00">-- Catalog --</option>
                                                    <?php foreach ($services as $s): ?>
                                                    <option value="<?= $s['id'] ?>"
                                                        data-name="<?= htmlspecialchars($s['name']) ?>"
                                                        data-cost="<?= $s['labor_cost'] ?>"
                                                        <?= ($editJob && $editJob['service_id'] == $s['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($s['name']) ?>
                                                    </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <input type="text" name="services[0][name]" id="svc-name-1"
                                                    value="<?= $editJob ? htmlspecialchars($editJob['service_name']) : '' ?>"
                                                    placeholder="e.g. Screen Replacement"
                                                    class="flex-1 px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                                            </div>
                                        </td>
                                        <td class="py-2 px-3">
                                            <input type="number" step="0.01" min="0" name="services[0][cost]"
                                                id="svc-cost-1"
                                                value="<?= $editJob ? number_format($editJob['service_cost'], 2, '.', '') : '0.00' ?>"
                                                oninput="recalculateTotals()"
                                                class="w-full px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs font-black text-right text-slate-800">
                                        </td>
                                        <td class="py-2 px-2 text-center text-slate-300">—</td>
                                    </tr>

                                    <!-- Service Row 2 -->
                                    <tr class="border-b border-slate-100 service-row" id="svc-row-2">
                                        <td class="py-2 px-3 font-black text-slate-400">2</td>
                                        <td class="py-2 px-3">
                                            <div class="flex items-center gap-2">
                                                <select onchange="onServiceDropChange(this, 2)"
                                                    class="w-36 shrink-0 px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs"
                                                    title="Pick from catalog">
                                                    <option value="0" data-cost="0.00">-- Catalog --</option>
                                                    <?php foreach ($services as $s): ?>
                                                    <option value="<?= $s['id'] ?>"
                                                        data-name="<?= htmlspecialchars($s['name']) ?>"
                                                        data-cost="<?= $s['labor_cost'] ?>">
                                                        <?= htmlspecialchars($s['name']) ?>
                                                    </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <input type="text" name="services[1][name]" id="svc-name-2"
                                                    placeholder="e.g. Back Glass Replacement"
                                                    class="flex-1 px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                                            </div>
                                        </td>
                                        <td class="py-2 px-3">
                                            <input type="number" step="0.01" min="0" name="services[1][cost]"
                                                id="svc-cost-2" value="0.00" oninput="recalculateTotals()"
                                                class="w-full px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs font-black text-right text-slate-800">
                                        </td>
                                        <td class="py-2 px-2 text-center">
                                            <button type="button" onclick="clearServiceRow(2)"
                                                class="text-slate-300 hover:text-red-500 transition-colors"
                                                title="Clear">
                                                <i data-lucide="x" class="w-3.5 h-3.5"></i>
                                            </button>
                                        </td>
                                    </tr>

                                    <!-- Service Row 3 -->
                                    <tr class="service-row" id="svc-row-3">
                                        <td class="py-2 px-3 font-black text-slate-400">3</td>
                                        <td class="py-2 px-3">
                                            <div class="flex items-center gap-2">
                                                <select onchange="onServiceDropChange(this, 3)"
                                                    class="w-36 shrink-0 px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs"
                                                    title="Pick from catalog">
                                                    <option value="0" data-cost="0.00">-- Catalog --</option>
                                                    <?php foreach ($services as $s): ?>
                                                    <option value="<?= $s['id'] ?>"
                                                        data-name="<?= htmlspecialchars($s['name']) ?>"
                                                        data-cost="<?= $s['labor_cost'] ?>">
                                                        <?= htmlspecialchars($s['name']) ?>
                                                    </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <input type="text" name="services[2][name]" id="svc-name-3"
                                                    placeholder="e.g. Speaker Replacement"
                                                    class="flex-1 px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                                            </div>
                                        </td>
                                        <td class="py-2 px-3">
                                            <input type="number" step="0.01" min="0" name="services[2][cost]"
                                                id="svc-cost-3" value="0.00" oninput="recalculateTotals()"
                                                class="w-full px-2 py-1.5 rounded-lg border border-slate-200 focus:border-[#c00000] outline-none text-xs font-black text-right text-slate-800">
                                        </td>
                                        <td class="py-2 px-2 text-center">
                                            <button type="button" onclick="clearServiceRow(3)"
                                                class="text-slate-300 hover:text-red-500 transition-colors"
                                                title="Clear">
                                                <i data-lucide="x" class="w-3.5 h-3.5"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="bg-slate-50 border-t border-slate-200">
                                        <td colspan="2"
                                            class="py-2 px-3 text-right font-black text-slate-700 text-[11px] uppercase tracking-wide">
                                            Total Services Cost:
                                        </td>
                                        <td class="py-2 px-3 text-right font-black text-emerald-700"
                                            id="services-total-display">$0.00</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <!-- Hidden field to store combined service info for backend -->
                        <input type="hidden" name="service_cost" id="service-cost-input"
                            value="<?= $editJob ? number_format($editJob['service_cost'], 2, '.', '') : '0.00' ?>">
                        <input type="hidden" name="custom_service_desc" id="custom-service-desc"
                            value="<?= $editJob ? htmlspecialchars($editJob['service_name']) : '' ?>">
                        <input type="hidden" name="service_id" value="0">
                        <span class="text-[10px] text-emerald-600 font-bold flex items-center gap-1">
                            <i data-lucide="trending-up" class="w-3 h-3"></i>
                            Dhammaan qiimeyaasha adeegyada waxaa lagu xisaabin doonaa faa'iidada (Store Profit)
                        </span>
                    </div>
                </div>

                <!-- ── 5. Inventory Spare Parts Used ── -->
                <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
                    <div class="bg-[#c00000] text-white px-4 py-2.5 flex items-center justify-between">
                        <div class="flex items-center gap-2 font-black text-xs uppercase tracking-wide">
                            <i data-lucide="package" class="w-4 h-4"></i>
                            <span>5. Inventory Spare Parts Used</span>
                        </div>
                        <span class="px-2 py-0.5 rounded-md bg-white/20 text-white font-extrabold text-[9px]">
                            Auto-added to Sales
                        </span>
                    </div>
                    <div class="p-4 space-y-3 text-xs">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Search Inventory Part (by Name or
                                SKU)</label>
                            <div class="relative">
                                <div
                                    class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none">
                                    <i data-lucide="search" class="w-4 h-4"></i>
                                </div>
                                <select id="product-picker" onchange="onPartPicked(this)"
                                    class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs">
                                    <option value="">Type part name, barcode, or SKU...</option>
                                    <?php foreach ($inventoryProducts as $p): ?>
                                    <option value="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name']) ?>"
                                        data-price="<?= $p['retail_price'] ?>" data-stock="<?= $p['stock_qty'] ?>">
                                        <?= htmlspecialchars($p['name']) ?> -
                                        $<?= number_format($p['retail_price'], 2) ?> (Stock: <?= $p['stock_qty'] ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Dynamic Parts Table -->
                        <div class="border border-slate-200 rounded-xl overflow-hidden">
                            <table class="w-full text-left text-xs" id="parts-table">
                                <thead
                                    class="bg-slate-50 text-slate-500 text-[10px] uppercase font-bold border-b border-slate-200">
                                    <tr>
                                        <th class="py-2 px-3">Part Name</th>
                                        <th class="py-2 px-3 w-16 text-center">Qty</th>
                                        <th class="py-2 px-3 w-20 text-right">Price ($)</th>
                                        <th class="py-2 px-3 w-20 text-right">Total ($)</th>
                                        <th class="py-2 px-2 w-8 text-center"></th>
                                    </tr>
                                </thead>
                                <tbody id="parts-tbody" class="divide-y divide-slate-100">
                                    <tr id="no-parts-row">
                                        <td colspan="5" class="py-4 text-center text-slate-400 italic text-[11px]">
                                            No spare parts attached yet
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="text-right pt-1">
                            <input type="hidden" name="parts_total_cost" id="parts-total-cost"
                                value="<?= $editJob ? $editJob['parts_cost'] : '0.00' ?>">
                            <span class="text-xs font-bold text-slate-600">Total Parts Cost: </span>
                            <span id="parts-total-display"
                                class="font-black text-red-600 text-xs">$<?= $editJob ? number_format($editJob['parts_cost'], 2) : '0.00' ?></span>
                        </div>
                    </div>
                </div>

                <!-- ── 6. Billing & Customer Balance ── -->
                <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
                    <div
                        class="bg-[#c00000] text-white px-4 py-2.5 flex items-center gap-2 font-black text-xs uppercase tracking-wide">
                        <i data-lucide="receipt" class="w-4 h-4"></i>
                        <span>6. Billing &amp; Customer Balance</span>
                    </div>
                    <div class="p-4 space-y-3 text-xs">

                        <!-- Technician Cost Box (Green) -->
                        <div
                            class="p-3 rounded-xl bg-emerald-50/70 border border-emerald-200/80 flex items-center justify-between gap-3">
                            <div>
                                <span class="font-extrabold text-emerald-800 text-xs flex items-center gap-1.5">
                                    <i data-lucide="user-check" class="w-3.5 h-3.5 text-emerald-600"></i>
                                    <span>Technician Cost ($):</span>
                                </span>
                                <span class="text-[10px] text-emerald-600/90 font-medium block">Lacagta teknishaanka —
                                    kuma jirto biilka macmiilka; waxaa laga jari doonaa faa'iidada.</span>
                            </div>
                            <div class="flex items-center gap-1.5 w-32">
                                <span class="font-bold text-emerald-800">$</span>
                                <input type="number" step="0.01" min="0" name="technician_cost" id="tech-cost-input"
                                    value="<?= $editJob ? number_format($editJob['technician_cost'], 2, '.', '') : '0.00' ?>"
                                    oninput="recalculateTotals()"
                                    class="w-full px-2.5 py-1.5 rounded-lg border border-emerald-300 bg-white font-black text-emerald-700 text-right outline-none text-xs">
                            </div>
                        </div>

                        <!-- Calculation Breakdown Table -->
                        <div class="space-y-1.5 pt-1 text-slate-600 border-t border-slate-100">
                            <div class="flex items-center justify-between">
                                <span>Company Service Cost:</span>
                                <span id="summary-service-cost" class="font-bold text-slate-800">$0.00</span>
                            </div>
                            <div class="flex items-center justify-between text-[11px] text-orange-600">
                                <span>Technician Pay (laga jaraa faa'iidada):</span>
                                <span id="summary-tech-cost" class="font-bold">$0.00</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span>Inventory Spare Parts Total:</span>
                                <span id="summary-parts-cost" class="font-bold text-slate-800">$0.00</span>
                            </div>
                            <div class="flex items-center justify-between pt-1">
                                <span class="font-bold text-slate-700">Discount ($):</span>
                                <input type="number" step="0.01" min="0" name="discount" id="discount-input"
                                    value="<?= $editJob ? number_format($editJob['discount'], 2, '.', '') : '0.00' ?>"
                                    oninput="recalculateTotals()"
                                    class="w-24 px-2 py-1 rounded-lg border border-slate-200 text-right font-bold text-xs outline-none">
                            </div>
                        </div>

                        <!-- Grand Total Customer Bill -->
                        <div
                            class="p-3 rounded-xl bg-slate-50 border border-slate-200/80 flex items-center justify-between">
                            <span class="font-black text-slate-800 text-xs uppercase tracking-tight">Total Customer Bill
                                (Net Price):</span>
                            <span id="grand-total-display"
                                class="font-black text-[#c00000] text-xl tracking-tight">$0.00</span>
                        </div>

                        <!-- Estimated Store Profit Box -->
                        <div
                            class="p-2.5 rounded-xl bg-emerald-50 text-emerald-800 border border-emerald-200/80 flex items-center justify-between text-xs">
                            <span class="font-bold flex items-center gap-1.5">
                                <i data-lucide="trending-up" class="w-3.5 h-3.5 text-emerald-600"></i>
                                <span>Estimated Store Profit:</span>
                            </span>
                            <span id="store-profit-display" class="font-black text-emerald-700 text-sm">$0.00</span>
                        </div>

                        <!-- Paid Amount & Payment Method -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Amount Paid Now ($)</label>
                                <input type="number" step="0.01" min="0" name="paid_amount" id="paid-amount-input"
                                    max="0.00"
                                    <?= $editJob ? 'readonly' : '' ?>
                                    value="<?= htmlspecialchars($formPaidAmount, ENT_QUOTES, 'UTF-8') ?>"
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs font-bold text-slate-900">
                                <p class="mt-1 text-[11px] font-bold text-slate-600">
                                    Balance Due: <span id="balance-due-display" class="text-red-600">$0.00</span>
                                </p>
                                <p id="repair-paid-total-warning" class="hidden mt-1 text-[11px] font-bold text-red-700">
                                    Repair total cannot be below posted payments. Process a refund separately first.
                                </p>
                            </div>
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Payment Method</label>
                                <select name="payment_method" id="repair-payment-method"
                                    <?= $editJob ? 'disabled' : '' ?>
                                    class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs font-bold text-slate-700">
                                    <option value="Cash" <?= $formPaymentMethod === 'Cash' ? 'selected' : '' ?>>
                                        Cash</option>
                                    <option value="Zaad Services" <?= $formPaymentMethod === 'Zaad Services' ? 'selected' : '' ?>>
                                        Zaad Services</option>
                                    <option value="E-Dahab" <?= $formPaymentMethod === 'E-Dahab' ? 'selected' : '' ?>>
                                        E-Dahab</option>
                                    <option value="Bank Transfer" <?= $formPaymentMethod === 'Bank Transfer' ? 'selected' : '' ?>>
                                        Bank Transfer</option>
                                </select>
                                <div id="repair-reference-container" class="<?= $formPaymentMethod === 'Cash' ? 'hidden' : '' ?> mt-2">
                                    <label for="repair-payment-reference" class="block font-bold text-slate-700 mb-1">
                                        Transaction Reference
                                    </label>
                                    <input type="text" id="repair-payment-reference" name="reference_no" maxlength="60"
                                        <?= $editJob ? 'disabled' : '' ?>
                                        value="<?= htmlspecialchars($formPaymentReference, ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-full px-3 py-2 rounded-xl border border-slate-200 focus:border-[#c00000] outline-none text-xs font-bold text-slate-700">
                                </div>
                            </div>
                        </div>

                        <!-- Action Buttons matching Screenshot 4 -->
                        <div class="pt-3 flex items-center gap-3">
                            <button type="submit"
                                class="flex-1 py-3 px-4 rounded-xl bg-[#c00000] hover:bg-red-700 text-white font-bold text-xs tracking-wide shadow-md shadow-red-900/30 flex items-center justify-center gap-2 transition-all cursor-pointer">
                                <i data-lucide="check" class="w-4 h-4"></i>
                                <span><?= $editJob ? 'Update Repair &amp; Print Ticket' : 'Register Repair &amp; Print Ticket' ?></span>
                            </button>
                            <a href="repairs.php"
                                class="px-5 py-3 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-600 font-bold text-xs transition-colors">
                                Cancel
                            </a>
                        </div>

                    </div>
                </div>

            </div>

        </div>
    </form>
</main>

<script src="includes/lazy_list.js?v=2"></script>
<script>
document.getElementById('repair-form')?.addEventListener('submit', () => {
    window.clearLazyListCache('customers');
    window.clearLazyListCache('repairs');
    window.clearLazyListCache('technicians');
    window.clearLazyListCache('repair_services');
});

let partsList = <?= json_encode(array_map(function($p) {
    return [
        'id' => $p['product_id'] ?: '',
        'name' => $p['part_name'],
        'price' => floatval($p['price']),
        'qty' => intval($p['qty'])
    ];
}, $editParts ?? [])) ?>;

function onCustomerSelectChange(select) {
    const selected = select.options[select.selectedIndex];
    if (selected && selected.value) {
        document.getElementById('customer-id-input').value = selected.value;
        document.getElementById('customer-name-input').value = selected.getAttribute('data-name') || '';
        document.getElementById('customer-phone-input').value = selected.getAttribute('data-phone') || '';
    }
}

function openNewCustomerQuickModal() {
    document.getElementById('customer-id-input').value = '';
    document.getElementById('customer-name-input').value = '';
    document.getElementById('customer-phone-input').value = '';
    document.getElementById('customer-select').value = '';
    document.getElementById('customer-name-input').focus();
}

function onServiceDropChange(select, rowNum) {
    const opt = select.options[select.selectedIndex];
    if (!opt || opt.value == 0) {
        clearServiceRow(rowNum);
        return;
    }
    const cost = parseFloat(opt.getAttribute('data-cost') || 0);
    const name = opt.getAttribute('data-name') || '';
    document.getElementById('svc-name-' + rowNum).value = name;
    document.getElementById('svc-cost-' + rowNum).value = cost.toFixed(2);
    recalculateTotals();
}

function clearServiceRow(rowNum) {
    const nameEl = document.getElementById('svc-name-' + rowNum);
    const costEl = document.getElementById('svc-cost-' + rowNum);
    if (nameEl) nameEl.value = '';
    if (costEl) costEl.value = '0.00';
    recalculateTotals();
}

function onPartPicked(select) {
    const opt = select.options[select.selectedIndex];
    if (!opt || !opt.value) return;

    const pId = opt.value;
    const pName = opt.getAttribute('data-name');
    const pPrice = parseFloat(opt.getAttribute('data-price') || 0);

    // Check if already in list
    const existing = partsList.find(p => p.id == pId);
    if (existing) {
        existing.qty += 1;
    } else {
        partsList.push({
            id: pId,
            name: pName,
            price: pPrice,
            qty: 1
        });
    }

    select.value = '';
    renderPartsTable();
}

function removePart(index) {
    partsList.splice(index, 1);
    renderPartsTable();
}

function onPartQtyChange(index, newQty) {
    const q = parseInt(newQty) || 1;
    partsList[index].qty = Math.max(1, q);
    renderPartsTable();
}

function onPartPriceChange(index, newPrice) {
    const val = parseFloat(newPrice);
    partsList[index].price = isNaN(val) ? 0 : Math.max(0, val);
    const totalEl = document.getElementById('part-row-total-' + index);
    if (totalEl) {
        totalEl.textContent = '$' + (partsList[index].qty * partsList[index].price).toFixed(2);
    }
    recalculateTotals();
}

function renderPartsTable() {
    const tbody = document.getElementById('parts-tbody');
    tbody.innerHTML = '';

    if (partsList.length === 0) {
        tbody.innerHTML = `
            <tr id="no-parts-row">
                <td colspan="5" class="py-4 text-center text-slate-400 italic text-[11px]">
                    No spare parts attached yet
                </td>
            </tr>
        `;
    } else {
        partsList.forEach((p, idx) => {
            const total = p.qty * p.price;
            const tr = document.createElement('tr');
            tr.className = 'hover:bg-slate-50/60';
            tr.innerHTML = `
                <td class="py-2 px-3 font-bold text-slate-800">
                    <input type="hidden" name="parts[${idx}][product_id]" value="${p.id}">
                    <input type="hidden" name="parts[${idx}][name]" value="${p.name}">
                    ${p.name}
                </td>
                <td class="py-2 px-3 text-center">
                    <input type="number" min="1" name="parts[${idx}][qty]" value="${p.qty}" 
                           onchange="onPartQtyChange(${idx}, this.value)"
                           class="w-12 px-1 py-0.5 rounded border border-slate-200 focus:border-[#c00000] outline-none text-center text-xs font-bold">
                </td>
                <td class="py-2 px-3 text-right font-medium text-slate-600">
                    <div class="inline-flex items-center gap-0.5">
                        <span class="text-slate-400 text-[11px]">$</span>
                        <input type="number" step="0.01" min="0" name="parts[${idx}][price]" value="${p.price.toFixed(2)}"
                               oninput="onPartPriceChange(${idx}, this.value)"
                               class="w-20 px-1.5 py-0.5 rounded border border-slate-200 focus:border-[#c00000] outline-none text-right text-xs font-bold text-slate-800">
                    </div>
                </td>
                <td id="part-row-total-${idx}" class="py-2 px-3 text-right font-black text-slate-800">
                    $${total.toFixed(2)}
                </td>
                <td class="py-2 px-2 text-center">
                    <button type="button" onclick="removePart(${idx})" class="text-red-500 hover:text-red-700 p-0.5">
                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                    </button>
                </td>
            `;
            tbody.appendChild(tr);
        });
        if (window.lucide) lucide.createIcons();
    }

    recalculateTotals();
}

function recalculateTotals() {
    // Sum all 3 service rows
    let serviceCost = 0;
    let svcNames = [];
    for (let i = 1; i <= 3; i++) {
        const costEl = document.getElementById('svc-cost-' + i);
        const nameEl = document.getElementById('svc-name-' + i);
        if (costEl) serviceCost += parseFloat(costEl.value) || 0;
        if (nameEl && nameEl.value.trim()) svcNames.push(nameEl.value.trim());
    }

    // Update hidden fields for form submission
    document.getElementById('service-cost-input').value = serviceCost.toFixed(2);
    document.getElementById('custom-service-desc').value = svcNames.join(' + ');

    const techCost = parseFloat(document.getElementById('tech-cost-input').value) || 0;
    const discount = parseFloat(document.getElementById('discount-input').value) || 0;

    let partsTotal = 0;
    partsList.forEach(p => {
        partsTotal += (p.qty * p.price);
    });

    document.getElementById('parts-total-cost').value = partsTotal.toFixed(2);
    document.getElementById('parts-total-display').textContent = '$' + partsTotal.toFixed(2);
    document.getElementById('services-total-display').textContent = '$' + serviceCost.toFixed(2);

    document.getElementById('summary-service-cost').textContent = '$' + serviceCost.toFixed(2);
    document.getElementById('summary-tech-cost').textContent = '$' + techCost.toFixed(2);
    document.getElementById('summary-parts-cost').textContent = '$' + partsTotal.toFixed(2);

    const grandTotal = Math.max(0, (serviceCost + partsTotal) - discount);
    document.getElementById('grand-total-display').textContent = '$' + grandTotal.toFixed(2);

    // Estimated store profit = Grand Total - Technician Pay - discount
    // (Technician cost is NOT billed to customer — it's deducted from store profit)
    const estimatedProfit = Math.max(0, (serviceCost + partsTotal) - discount - techCost);
    document.getElementById('store-profit-display').textContent = '$' + estimatedProfit.toFixed(2);

    // If paid amount is untouched, prefill with grandTotal
    const paidInput = document.getElementById('paid-amount-input');
    if (!paidInput.dataset.touched) {
        paidInput.value = grandTotal.toFixed(2);
    } else if (!paidInput.readOnly && (parseFloat(paidInput.value) || 0) > grandTotal) {
        paidInput.value = grandTotal.toFixed(2);
    }
    paidInput.max = grandTotal.toFixed(2);
    const paidNow = Math.max(0, parseFloat(paidInput.value) || 0);
    document.getElementById('balance-due-display').textContent =
        '$' + Math.max(0, grandTotal - paidNow).toFixed(2);
    const paymentWarning = document.getElementById('repair-paid-total-warning');
    const paidExceedsTotal = paidInput.readOnly && paidNow > grandTotal;
    paymentWarning.classList.toggle('hidden', !paidExceedsTotal);
    updateRepairPaymentReference();
}

function updateRepairPaymentReference() {
    const paymentMethod = document.getElementById('repair-payment-method').value;
    const referenceInput = document.getElementById('repair-payment-reference');
    const referenceContainer = document.getElementById('repair-reference-container');
    const hasPayment = (parseFloat(document.getElementById('paid-amount-input').value) || 0) > 0;
    const requiresReference = paymentMethod !== 'Cash';

    referenceContainer.classList.toggle('hidden', !requiresReference);
    referenceInput.required = requiresReference && hasPayment;
}

document.addEventListener('DOMContentLoaded', function() {
    const paidInput = document.getElementById('paid-amount-input');
    document.getElementById('repair-payment-method').addEventListener('change', updateRepairPaymentReference);
    <?php if ($editJob || $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
    paidInput.dataset.touched = 'true';
    <?php endif; ?>
    paidInput.addEventListener('input', function() {
        this.dataset.touched = 'true';
        recalculateTotals();
    });
    if (partsList.length > 0) {
        renderPartsTable();
    } else {
        recalculateTotals();
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>