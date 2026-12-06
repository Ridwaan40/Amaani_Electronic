<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
$pdo = getDB();

try {
    $saleId = intval($_POST['sale_id'] ?? 0);
    $invoiceNumber = trim($_POST['invoice_number'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $paymentMethod = trim($_POST['payment_method'] ?? 'ZAAD (Telesom)');
    $referenceCode = trim($_POST['reference_code'] ?? ('REF-' . rand(100000, 999999)));
    $notes = trim($_POST['notes'] ?? 'Settlement recorded');

    if ($saleId <= 0 && empty($invoiceNumber)) {
        throw new Exception("Invalid sale identifier.");
    }

    if ($amount <= 0) {
        throw new Exception("Payment amount must be greater than zero.");
    }

    $isErp = defined('DB_NAME') && DB_NAME === 'erp';

    if ($isErp) {
        // Fetch sale record in erp
        if ($saleId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ?");
            $stmt->execute([$saleId]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE sale_no = ? OR REPLACE(sale_no, '#', '') = REPLACE(?, '#', '') LIMIT 1");
            $stmt->execute([$invoiceNumber, $invoiceNumber]);
        }
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sale) {
            throw new Exception("Invoice record not found.");
        }

        $saleId = intval($sale['id']);
        $branchId = intval($sale['branch_id'] ?: 1);
        $customerId = intval($sale['customer_id']);
        $netTotal = floatval($sale['net_total']);
        $newPaid = floatval($sale['paid_amount']) + $amount;
        $newBal = max(0.00, $netTotal - $newPaid);
        $newStatus = ($newBal <= 0.001) ? 'paid' : (($newPaid > 0) ? 'partial' : 'unpaid');

        $pmLower = strtolower($paymentMethod);
        $pmCode = 'cash';
        if (strpos($pmLower, 'zaad') !== false) $pmCode = 'zaad';
        elseif (strpos($pmLower, 'dahab') !== false) $pmCode = 'edahab';
        elseif (strpos($pmLower, 'bank') !== false) $pmCode = 'bank';

        $pmRow = $pdo->prepare("SELECT id FROM payment_methods WHERE code = ? LIMIT 1");
        $pmRow->execute([$pmCode]);
        $pmId = intval($pmRow->fetchColumn() ?: 1);

        $faStmt = $pdo->prepare("SELECT id FROM financial_accounts WHERE payment_method_id = ? AND status = 'active' AND (branch_id = ? OR branch_id IS NULL) ORDER BY is_main DESC, id ASC LIMIT 1");
        $faStmt->execute([$pmId, $branchId]);
        $faId = intval($faStmt->fetchColumn() ?: 1);

        $uid = intval($_SESSION['user_id'] ?? 2);
        $custBalStmt = $pdo->prepare("SELECT current_balance FROM customers WHERE id = ? FOR UPDATE");
        $custBalStmt->execute([$customerId]);
        $prevCustBal = floatval($custBalStmt->fetchColumn() ?: 0);
        $newCustBal = max(0.00, $prevCustBal - $amount);

        $payNo = 'PAY-' . date('YmdHis') . '-' . rand(100, 999);
        $stmtPay = $pdo->prepare("
            INSERT INTO customer_payments (
                payment_no, branch_id, customer_id, payment_date, direction, purpose,
                sale_id, payment_method_id, financial_account_id, amount, discount_amount,
                previous_balance, balance_after, reference_no, notes, status, created_by, updated_by, created_at
            ) VALUES (?, ?, ?, CURDATE(), 'in', 'debt_collection', ?, ?, ?, ?, 0.00, ?, ?, ?, ?, 'posted', ?, ?, NOW())
        ");
        $stmtPay->execute([$payNo, $branchId, $customerId, $saleId, $pmId, $faId, $amount, $prevCustBal, $newCustBal, $referenceCode ?: null, $notes ?: null, $uid, $uid]);

        $pdo->prepare("UPDATE financial_accounts SET current_balance = current_balance + ? WHERE id = ?")->execute([$amount, $faId]);
        $pdo->prepare("UPDATE sales SET paid_amount = ?, balance_amount = ?, payment_status = ?, updated_by = ? WHERE id = ?")->execute([$newPaid, $newBal, $newStatus, $uid, $saleId]);
        $pdo->prepare("UPDATE customers SET current_balance = ?, updated_by = ? WHERE id = ?")->execute([$newCustBal, $uid, $customerId]);

        echo json_encode([
            'success' => true,
            'invoiceNumber' => $sale['sale_no'],
            'amount' => number_format($amount, 2),
            'totalPaid' => number_format($newPaid, 2),
            'remaining' => number_format($newBal, 2),
            'status' => ucfirst($newStatus)
        ]);
    } else {
        // Fetch sale record
        if ($saleId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ?");
            $stmt->execute([$saleId]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM sales WHERE invoice_number = ?");
            $stmt->execute([$invoiceNumber]);
        }
        $sale = $stmt->fetch();

        if (!$sale) {
            throw new Exception("Invoice record not found.");
        }

        $newPaid = $sale['paid_amount'] + $amount;
        $newStatus = ($newPaid >= $sale['total_sale']) ? 'Paid' : 'Partial';

        // Record payment
        $stmtPay = $pdo->prepare("INSERT INTO payments (sale_id, invoice_number, amount, payment_method, reference_code, notes) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtPay->execute([$sale['id'], $sale['invoice_number'], $amount, $paymentMethod, $referenceCode, $notes]);

        // Update sale
        $stmtUp = $pdo->prepare("UPDATE sales SET paid_amount = ?, status = ? WHERE id = ?");
        $stmtUp->execute([$newPaid, $newStatus, $sale['id']]);

        // Update customer balance
        if ($sale['customer_name'] !== 'Walk-In Customer') {
            $stmtCust = $pdo->prepare("UPDATE customers SET balance = GREATEST(0, balance - ?) WHERE name = ?");
            $stmtCust->execute([$amount, $sale['customer_name']]);
        }

        echo json_encode([
            'success' => true,
            'invoiceNumber' => $sale['invoice_number'],
            'amount' => number_format($amount, 2),
            'totalPaid' => number_format($newPaid, 2),
            'remaining' => number_format(max(0, $sale['total_sale'] - $newPaid), 2),
            'status' => $newStatus
        ]);
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
