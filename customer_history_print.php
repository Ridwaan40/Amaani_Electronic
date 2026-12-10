<?php
require_once __DIR__ . '/backend/bootstrap.php';
ErpSecurity::startSession();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}
ErpAuth::requireUser();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/customer_history_data.php';

$pdo = getDB();
$data = loadCustomerHistoryData($pdo, $_GET);

$currentBranch        = trim((string) ($_GET['branch'] ?? 'Boorama Branch'));
$customerId           = $data['customerId'];
$searchQuery          = $data['searchQuery'];
$deptFilter           = $data['deptFilter'];
$invoiceStatus        = $data['invoiceStatus'];
$startDate            = $data['startDate'];
$endDate              = $data['endDate'];
$invoices             = $data['invoices'];
$settlements          = $data['settlements'];
$totalInvoices        = $data['totalInvoices'];
$totalInvoiced        = $data['totalInvoiced'];
$invoicePayments      = $data['invoicePayments'];
$invoiceDues          = $data['invoiceDues'];
$debtSettlements      = $data['debtSettlements'];
$netBalanceDue        = $data['netBalanceDue'];
$selectedCustomerInfo = $data['selectedCustomerInfo'];
$userDisplay          = $_SESSION['user']['name'] ?? ($_SESSION['user_name'] ?? 'Admin');

$backUrl = 'customer_history_report.php?' . http_build_query(array_filter([
    'branch'      => $currentBranch,
    'customer_id' => $customerId ?: null,
    'q'           => $searchQuery !== '' ? $searchQuery : null,
    'dept'        => $deptFilter !== 'All Departments' ? $deptFilter : null,
    'inv_status'  => $invoiceStatus !== 'All Invoices' ? $invoiceStatus : null,
    'start_date'  => $startDate !== '' ? $startDate : null,
    'end_date'    => $endDate !== '' ? $endDate : null,
]));
$autoPrint = (($_GET['autoprint'] ?? '') === '1');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer History Statement - <?= htmlspecialchars($selectedCustomerInfo['name']) ?> | AMAANI ELECTRONICS</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 10mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            background: #f1f5f9;
            color: #111827;
            margin: 0;
            padding: 20px 14px;
            font-size: 11px;
            line-height: 1.4;
        }
        .no-print-bar {
            max-width: 820px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid #d1d5db;
            background: #ffffff;
            color: #374151;
        }
        .btn:hover {
            background: #f9fafb;
        }
        .btn-print {
            background: #dc2626;
            border-color: #dc2626;
            color: #ffffff;
        }
        .btn-print:hover {
            background: #b91c1c;
        }
        .sheet {
            max-width: 820px;
            margin: 0 auto;
            background: #ffffff;
            padding: 24px 28px;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08);
        }
        .header-block {
            text-align: center;
            padding-bottom: 10px;
            border-bottom: 2px solid #dc2626;
        }
        .brand-title {
            margin: 0;
            font-size: 20px;
            font-weight: 900;
            color: #dc2626;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .brand-tagline {
            margin: 3px 0 4px;
            font-size: 11px;
            font-style: italic;
            color: #374151;
        }
        .brand-contact {
            margin: 0;
            font-size: 10.5px;
            color: #4b5563;
            font-weight: 600;
        }
        .zaad { color: #059669; font-weight: 800; }
        .edahab { color: #d97706; font-weight: 800; }
        .doc-title {
            text-align: center;
            margin: 14px 0 12px;
            font-size: 13px;
            font-weight: 900;
            color: #dc2626;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .cust-box {
            border: 1px solid #f87171;
            border-radius: 7px;
            padding: 10px 14px;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin-bottom: 12px;
        }
        .cust-box p {
            margin: 0 0 4px;
        }
        .cust-box p:last-child {
            margin-bottom: 0;
        }
        .cust-right {
            text-align: right;
        }
        .bal-red {
            color: #dc2626;
            font-weight: 900;
        }
        table.bordered {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            font-size: 11px;
        }
        table.bordered th,
        table.bordered td {
            border: 1px solid #111827;
            padding: 6px 8px;
        }
        table.bordered th {
            font-weight: 800;
            background: #ffffff;
        }
        .text-left { text-align: left; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .bold { font-weight: 800; }
        .section-heading {
            margin: 14px 0 8px;
            font-size: 12px;
            font-weight: 900;
            color: #dc2626;
        }
        .invoice-block {
            margin-bottom: 10px;
            page-break-inside: avoid;
        }
        .invoice-header {
            border: 1px solid #fca5a5;
            border-radius: 4px;
            padding: 6px 10px;
            margin-bottom: 4px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 10.5px;
            background: #fff;
        }
        .inv-no {
            color: #dc2626;
            font-weight: 800;
        }
        .status-paid { color: #059669; font-weight: 800; }
        .status-due { color: #dc2626; font-weight: 800; }
        .row-total td {
            background: #eef2f6;
            font-weight: 800;
        }
        .grand-totals {
            margin-top: 8px;
            margin-bottom: 14px;
        }
        .footer-strip {
            margin-top: 16px;
            padding-top: 8px;
            border-top: 1px solid #d1d5db;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            font-size: 9px;
            color: #6b7280;
        }
        .footer-brand {
            color: #dc2626;
            font-weight: 900;
        }
        @media print {
            body {
                background: #ffffff;
                padding: 0;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .no-print-bar {
                display: none !important;
            }
            .sheet {
                border: none;
                border-radius: 0;
                box-shadow: none;
                padding: 0;
                max-width: 100%;
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="no-print-bar">
        <a href="<?= htmlspecialchars($backUrl) ?>" class="btn">&larr; Back to Customer History Report</a>
        <button type="button" onclick="window.print()" class="btn btn-print">&#128424; Print Statement</button>
    </div>

    <div class="sheet">
        <div class="header-block">
            <h1 class="brand-title">AMAANI ELECTRONICS</h1>
            <p class="brand-tagline">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <p class="brand-contact">
                &#128222; Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="edahab">eDahab: 721118</span>
            </p>
        </div>

        <h2 class="doc-title">CUSTOMER HISTORY &amp; SALES INVOICE STATEMENT</h2>

        <div class="cust-box">
            <div>
                <p><strong>Customer Name:</strong> <?= htmlspecialchars($selectedCustomerInfo['name']) ?></p>
                <p><strong>Phone:</strong> <?= htmlspecialchars($selectedCustomerInfo['phone']) ?> &nbsp;|&nbsp; <strong>Address:</strong> <?= htmlspecialchars($selectedCustomerInfo['address']) ?></p>
            </div>
            <div class="cust-right">
                <p><strong>Current Outstanding Balance:</strong> <span class="bal-red">$<?= number_format($netBalanceDue, 2) ?></span></p>
                <p><strong>Report Generated:</strong> <?= date('d M Y, h:i A') ?></p>
            </div>
        </div>

        <table class="bordered text-center">
            <thead>
                <tr>
                    <th>Total Invoices</th>
                    <th>Total Invoiced</th>
                    <th>Total Payment Made</th>
                    <th>Total Invoice Due</th>
                    <th>Debt Settlements</th>
                    <th>Net Balance Due</th>
                </tr>
            </thead>
            <tbody>
                <tr class="bold">
                    <td><?= number_format($totalInvoices) ?></td>
                    <td>$<?= number_format($totalInvoiced, 2) ?></td>
                    <td>$<?= number_format($invoicePayments, 2) ?></td>
                    <td>$<?= number_format($invoiceDues, 2) ?></td>
                    <td>$<?= number_format($debtSettlements, 2) ?></td>
                    <td>$<?= number_format($netBalanceDue, 2) ?></td>
                </tr>
            </tbody>
        </table>

        <h3 class="section-heading">Detailed Invoices &amp; Products Taken</h3>

        <?php if (empty($invoices)): ?>
            <table class="bordered">
                <tr>
                    <td class="text-center" style="color:#6b7280;font-style:italic;padding:12px;">
                        No sales invoices found for the selected customer or filters.
                    </td>
                </tr>
            </table>
        <?php else: ?>
            <?php foreach ($invoices as $inv):
                $invNet  = floatval($inv['net_total']);
                $invPaid = floatval($inv['paid_amount']);
                $invDue  = floatval($inv['balance_amount']);
                $itemCnt = count($inv['items']);
                $dtFmt   = !empty($inv['sale_datetime']) ? date('Y-m-d H:i', strtotime($inv['sale_datetime'])) : $inv['sale_date'];
                $stUpper = ($invDue <= 0.001) ? 'PAID' : (($invPaid > 0) ? 'PARTIAL' : 'DUE');
            ?>
                <div class="invoice-block">
                    <div class="invoice-header">
                        <div>
                            <span class="inv-no">Invoice Number: <?= htmlspecialchars($inv['invoice_number']) ?></span>
                            &nbsp;|&nbsp;
                            <strong>Date:</strong> <?= htmlspecialchars($dtFmt) ?>
                        </div>
                        <div>
                            <strong>Seller:</strong> <?= htmlspecialchars($inv['seller_name'] ?? 'Admin') ?>
                            &nbsp;|&nbsp;
                            <strong>Status:</strong>
                            <span class="<?= $invDue <= 0.001 ? 'status-paid' : 'status-due' ?>"><?= $stUpper ?></span>
                        </div>
                    </div>

                    <table class="bordered">
                        <thead>
                            <tr>
                                <th class="text-center">Product Name</th>
                                <th class="text-center" style="width:70px;">Quantity</th>
                                <th class="text-center" style="width:85px;">Price</th>
                                <th class="text-center" style="width:85px;">Total</th>
                                <th class="text-center" style="width:85px;">Payment</th>
                                <th class="text-center" style="width:85px;">Due</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($inv['items'])): ?>
                                <tr>
                                    <td colspan="6" class="text-center" style="color:#6b7280;font-style:italic;">No itemized lines recorded.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($inv['items'] as $it):
                                    $rowTotal = floatval($it['line_total']);
                                    if ($itemCnt === 1) {
                                        $rowPay = '$' . number_format($invPaid, 2);
                                        $rowDue = '$' . number_format($invDue, 2);
                                    } else {
                                        $rowPay = ($invNet > 0) ? '$' . number_format($invPaid * ($rowTotal / $invNet), 2) : '$0.00';
                                        $rowDue = ($invNet > 0) ? '$' . number_format($invDue * ($rowTotal / $invNet), 2) : '$0.00';
                                    }
                                ?>
                                    <tr>
                                        <td><?= htmlspecialchars($it['product_name']) ?></td>
                                        <td class="text-center"><?= rtrim(rtrim(number_format(floatval($it['qty']), 2, '.', ''), '0'), '.') ?></td>
                                        <td class="text-right">$<?= number_format(floatval($it['unit_price']), 2) ?></td>
                                        <td class="text-right bold">$<?= number_format($rowTotal, 2) ?></td>
                                        <td class="text-right bold"><?= $rowPay ?></td>
                                        <td class="text-right bold"><?= $rowDue ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <tr class="row-total">
                                <td colspan="3" class="text-right">Invoice Total:</td>
                                <td class="text-right">$<?= number_format($invNet, 2) ?></td>
                                <td class="text-right">$<?= number_format($invPaid, 2) ?></td>
                                <td class="text-right">$<?= number_format($invDue, 2) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>

            <table class="bordered grand-totals">
                <tr class="bold">
                    <td class="text-right">Grand Totals (All Invoices):</td>
                    <td class="text-right" style="width:85px;">$<?= number_format($totalInvoiced, 2) ?></td>
                    <td class="text-right" style="width:85px;">$<?= number_format($invoicePayments, 2) ?></td>
                    <td class="text-right" style="width:85px;">$<?= number_format($invoiceDues, 2) ?></td>
                </tr>
            </table>
        <?php endif; ?>

        <h3 class="section-heading">Account Debt Settlements / Credit Clearance Payments</h3>
        <table class="bordered">
            <thead>
                <tr>
                    <th class="text-left">Receipt #</th>
                    <th class="text-center">Date</th>
                    <th class="text-left">Payment Method</th>
                    <th class="text-right">Previous Balance</th>
                    <th class="text-right">Amount Paid</th>
                    <th class="text-right">Balance After</th>
                    <th class="text-left">Received By</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($settlements)): ?>
                    <tr>
                        <td colspan="7" class="text-center" style="color:#6b7280;font-style:italic;padding:10px;">
                            No account debt settlements recorded.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($settlements as $st): ?>
                        <tr>
                            <td><?= htmlspecialchars($st['payment_no']) ?></td>
                            <td class="text-center"><?= htmlspecialchars($st['payment_date']) ?></td>
                            <td><?= htmlspecialchars($st['payment_method']) ?></td>
                            <td class="text-right">$<?= number_format(floatval($st['previous_balance'] ?? 0), 2) ?></td>
                            <td class="text-right bold">$<?= number_format(floatval($st['amount']), 2) ?></td>
                            <td class="text-right bold">$<?= number_format(floatval($st['balance_after']), 2) ?></td>
                            <td><?= htmlspecialchars($st['received_by'] ?? 'Admin') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="footer-strip">
            <div>
                <div><span class="footer-brand">AMAANI ELECTRONICS</span> &bull; <em>Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</em></div>
                <div style="margin-top:2px;">Tel: 634547497 / 0634515815 &nbsp;|&nbsp; <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp; <span class="edahab">eDahab: 721118</span></div>
            </div>
            <div>
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
            </div>
        </div>
    </div>

    <?php if ($autoPrint): ?>
    <script>
        window.addEventListener('load', function () {
            setTimeout(function () { window.print(); }, 200);
        });
    </script>
    <?php endif; ?>
</body>
</html>
