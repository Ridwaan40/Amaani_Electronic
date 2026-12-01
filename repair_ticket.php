<?php
require_once __DIR__ . '/config/db.php';
$pdo = getDB();

$jobId = intval($_GET['id'] ?? 0);
if ($jobId <= 0) {
    header("Location: repairs.php");
    exit;
}

$stmt = $pdo->prepare(
    "SELECT r.*, r.job_no AS job_number, c.name AS customer_name, c.phone AS customer_phone, "
    . "b.name AS branch, r.device_name AS device_model, t.full_name AS technician_name, "
    . "r.service_description AS service_name, r.service_price AS service_cost, "
    . "r.discount_amount AS discount, "
    . "COALESCE(parts.parts_total, 0) AS parts_cost, "
    . "GREATEST(0, r.service_price - r.discount_amount + COALESCE(parts.parts_total, 0)) AS total_amount, "
    . "COALESCE(payments.paid_amount, 0) AS paid_amount "
    . "FROM repair_jobs r "
    . "JOIN customers c ON c.id = r.customer_id "
    . "JOIN branches b ON b.id = r.branch_id "
    . "LEFT JOIN technicians t ON t.id = r.technician_id "
    . "LEFT JOIN ("
    . "SELECT repair_job_id, SUM(line_total) AS parts_total FROM repair_job_parts "
    . "WHERE status = 'attached' AND charge_mode = 'billed' GROUP BY repair_job_id"
    . ") parts ON parts.repair_job_id = r.id "
    . "LEFT JOIN ("
    . "SELECT repair_job_id, SUM(CASE WHEN direction = 'in' THEN amount + discount_amount "
    . "WHEN direction = 'out' THEN -amount ELSE 0 END) AS paid_amount "
    . "FROM customer_payments WHERE status = 'posted' AND repair_job_id IS NOT NULL GROUP BY repair_job_id"
    . ") payments ON payments.repair_job_id = r.id "
    . "WHERE r.id = ?"
);
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$job) {
    echo "Repair job ticket not found.";
    exit;
}

// Fetch spare parts
$pStmt = $pdo->prepare(
    "SELECT rjp.*, p.name AS part_name, rjp.unit_price AS price, rjp.line_total AS total "
    . "FROM repair_job_parts rjp JOIN products p ON p.id = rjp.product_id "
    . "WHERE rjp.repair_job_id = ? AND rjp.status = 'attached' ORDER BY rjp.id"
);
$pStmt->execute([$jobId]);
$parts = $pStmt->fetchAll(PDO::FETCH_ASSOC);

$balanceDue = max(0, floatval($job['total_amount']) - floatval($job['paid_amount']));
$sparesTotal = array_sum(array_column($parts, 'total'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Repair Ticket #<?= htmlspecialchars($job['job_number']) ?> - CAALAMI ELECTRONICS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @page { size: A4; margin: 10mm; }
        @media print {
            body {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                background: white !important;
                padding: 0 !important;
            }
            .no-print { display: none !important; }
            #ticket-card {
                box-shadow: none !important;
                border: none !important;
                border-radius: 0 !important;
                max-width: 100% !important;
            }
        }
        body { font-family: 'Segoe UI', Arial, sans-serif; }
    </style>
</head>
<body class="bg-slate-100 min-h-screen p-4 sm:p-8 flex flex-col items-center">

    <!-- No-print Action Bar -->
    <div class="no-print w-full max-w-3xl mb-5 flex items-center justify-between">
        <a href="repairs.php"
           class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-white border border-slate-200 text-slate-700 font-semibold text-sm hover:bg-slate-50 shadow-sm transition">
            &larr; Back to Repairs
        </a>
        <button onclick="window.print()"
                class="inline-flex items-center gap-2 px-5 py-2 rounded-lg bg-[#c00000] hover:bg-red-700 text-white font-bold text-sm shadow-md transition cursor-pointer">
            🖨 Print Job Ticket
        </button>
    </div>

    <!-- Printable Ticket Card -->
    <div id="ticket-card" class="w-full max-w-3xl bg-white rounded-2xl border border-slate-200 shadow-xl overflow-hidden">

        <!-- ═══════════════════ HEADER ═══════════════════ -->
        <div class="px-7 pt-6 pb-4 border-b-2 border-slate-200">
            <div class="flex items-start justify-between">
                <!-- Left: Logo + Company Info -->
                <div class="flex items-center gap-4">
                    <img src="assets/images/amaani-logo.jpg"
                         alt="Amaani Logo"
                         class="h-16 w-auto object-contain">
                    <div>
                        <h1 class="text-xl font-black text-[#c00000] tracking-wide uppercase leading-tight">
                            CAALAMI ELECTRONICS
                        </h1>
                        <p class="text-[11px] text-slate-500 font-medium mt-0.5">
                            Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga
                        </p>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            Tel: 634547497 &bull; 0634515815
                        </p>
                        <p class="text-[11px] text-slate-500">
                            ZAAD: 509900 &nbsp; e-Dahab: 721118
                        </p>
                    </div>
                </div>
                <!-- Right: Title + Ticket # + Date -->
                <div class="text-right">
                    <div class="text-lg font-black text-amber-500 uppercase tracking-widest leading-tight">
                        REPAIR JOB SHEET
                    </div>
                    <div class="mt-2 text-[11px] text-slate-700 font-semibold leading-relaxed">
                        <div>
                            <span class="text-slate-500 font-medium">TICKET #:</span>
                            <span class="font-black text-slate-800 tracking-wide">
                                <?= htmlspecialchars($job['job_number']) ?>
                            </span>
                        </div>
                        <div>
                            <span class="text-slate-500 font-medium">DATE:</span>
                            <span class="font-bold text-slate-800">
                                <?= date('d M Y', strtotime($job['intake_date'] ?: $job['created_at'])) ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ═══════════════════ CUSTOMER + DEVICE INFO ═══════════════════ -->
        <div class="px-7 py-4 grid grid-cols-2 gap-4 border-b border-slate-200">
            <!-- Customer Details -->
            <div class="border border-slate-200 rounded-xl p-4 bg-slate-50/50">
                <div class="flex items-center gap-2 mb-3">
                    <span class="text-slate-500 text-xs">👤</span>
                    <span class="text-[10px] font-black text-slate-500 uppercase tracking-wider">
                        CUSTOMER DETAILS
                    </span>
                </div>
                <table class="text-xs w-full border-separate" style="border-spacing: 0 4px;">
                    <tr>
                        <td class="text-slate-500 font-medium pr-2 w-16">Name:</td>
                        <td class="font-bold text-slate-800 text-right">
                            <?= htmlspecialchars($job['customer_name'] ?: 'N/A') ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="text-slate-500 font-medium pr-2">Phone:</td>
                        <td class="font-bold text-slate-800 text-right">
                            <?= htmlspecialchars($job['customer_phone'] ?: 'N/A') ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="text-slate-500 font-medium pr-2">Address:</td>
                        <td class="font-bold text-slate-800 text-right">
                            <?= htmlspecialchars($job['branch'] ?: 'N/A') ?>
                        </td>
                    </tr>
                </table>
            </div>

            <!-- Device Information -->
            <div class="border border-slate-200 rounded-xl p-4 bg-slate-50/50">
                <div class="flex items-center gap-2 mb-3">
                    <span class="text-slate-500 text-xs">📱</span>
                    <span class="text-[10px] font-black text-slate-500 uppercase tracking-wider">
                        DEVICE INFORMATION
                    </span>
                </div>
                <table class="text-xs w-full border-separate" style="border-spacing: 0 4px;">
                    <tr>
                        <td class="text-slate-500 font-medium pr-2 whitespace-nowrap">Device &amp; Brand:</td>
                        <td class="font-bold text-slate-800 text-right">
                            <?= htmlspecialchars(trim(($job['device_model'] ?? '') . ' ' . ($job['brand'] ?? ''))) ?: 'N/A' ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="text-slate-500 font-medium pr-2 whitespace-nowrap">Model / IMEI:</td>
                        <td class="font-bold text-slate-800 text-right">
                            <?= htmlspecialchars($job['serial_imei'] ?: 'N/A') ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="text-slate-500 font-medium pr-2">Technician:</td>
                        <td class="font-bold text-slate-800 text-right">
                            <?= htmlspecialchars($job['technician_name'] ?: 'General Lab') ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>

        <!-- ═══════════════════ REPORTED FAULT & DIAGNOSIS ═══════════════════ -->
        <div class="px-7 py-4 border-b border-slate-200">
            <div class="flex items-center gap-2 mb-3">
                <span class="text-red-500 text-xs">⚠️</span>
                <span class="text-[10px] font-black text-slate-500 uppercase tracking-wider">
                    REPORTED FAULT &amp; INSPECTION DIAGNOSIS
                </span>
            </div>
            <div class="space-y-2 text-xs">
                <p class="text-slate-800">
                    <span class="font-bold text-[#c00000]">Problem Reported:</span>
                    <?= nl2br(htmlspecialchars($job['reported_problem'] ?: 'N/A')) ?>
                </p>
                <?php if (!empty($job['diagnostic_notes'])): ?>
                <p class="text-amber-700">
                    <span class="font-bold">Diagnostic Notes:</span>
                    <?= nl2br(htmlspecialchars($job['diagnostic_notes'])) ?>
                </p>
                <?php endif; ?>
            </div>
        </div>

        <!-- ═══════════════════ PARTS & SERVICES TABLE ═══════════════════ -->
        <div class="px-7 py-4 border-b border-slate-200">
            <table class="w-full text-xs rounded-xl overflow-hidden border border-slate-200">
                <!-- Red Header -->
                <thead>
                    <tr class="bg-[#c00000] text-white">
                        <th class="py-2.5 px-3 text-left font-bold w-8">#</th>
                        <th class="py-2.5 px-3 text-left font-bold">SERVICE &amp; SPARE PARTS DESCRIPTION</th>
                        <th class="py-2.5 px-3 text-center font-bold w-14">QTY</th>
                        <th class="py-2.5 px-3 text-right font-bold w-24">UNIT ($)</th>
                        <th class="py-2.5 px-3 text-right font-bold w-24">TOTAL ($)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php
                    $rowNum = 1;
                    // Service row (if service cost > 0)
                    if (!empty($job['service_name']) || floatval($job['service_cost']) > 0):
                    ?>
                    <tr class="hover:bg-slate-50/50">
                        <td class="py-3 px-3 text-slate-500 font-semibold"><?= $rowNum++ ?></td>
                        <td class="py-3 px-3">
                            <span class="font-semibold text-slate-800">
                                <?= htmlspecialchars($job['service_name'] ?: 'General Repair Service') ?>
                            </span>
                            <span class="ml-2 text-[10px] bg-blue-100 text-blue-700 px-2 py-0.5 rounded-full font-medium">
                                Labor &amp; Service
                            </span>
                        </td>
                        <td class="py-3 px-3 text-center text-slate-700">1</td>
                        <td class="py-3 px-3 text-right text-slate-700">$<?= number_format($job['service_cost'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-bold text-slate-800">$<?= number_format($job['service_cost'], 2) ?></td>
                    </tr>
                    <?php endif; ?>

                    <?php foreach ($parts as $p): ?>
                    <tr class="hover:bg-slate-50/50">
                        <td class="py-3 px-3 text-slate-500 font-semibold"><?= $rowNum++ ?></td>
                        <td class="py-3 px-3">
                            <span class="font-semibold text-slate-800">
                                <?= htmlspecialchars($p['part_name']) ?>
                            </span>
                            <span class="ml-2 text-[10px] bg-slate-100 text-slate-500 px-2 py-0.5 rounded-full font-medium">
                                Inventory Replacement Part
                            </span>
                        </td>
                        <td class="py-3 px-3 text-center text-slate-700"><?= intval($p['qty']) ?></td>
                        <td class="py-3 px-3 text-right text-slate-700">$<?= number_format($p['price'], 2) ?></td>
                        <td class="py-3 px-3 text-right font-bold text-slate-800">$<?= number_format($p['total'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>

                    <?php if ($rowNum === 1): ?>
                    <tr>
                        <td colspan="5" class="py-6 text-center text-slate-400 italic text-xs">
                            No services or parts recorded.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- ═══════════════════ FINANCIAL SUMMARY ═══════════════════ -->
        <div class="px-7 py-4 border-b border-slate-200 flex justify-end">
            <div class="w-72 space-y-1.5 text-xs">
                <div class="flex justify-between text-slate-600">
                    <span>Spare Parts Total:</span>
                    <span class="font-semibold text-slate-800">
                        $<?= number_format($sparesTotal, 2) ?>
                    </span>
                </div>
                <?php if (floatval($job['discount']) > 0): ?>
                <div class="flex justify-between text-emerald-600">
                    <span>Discount:</span>
                    <span class="font-bold">-$<?= number_format($job['discount'], 2) ?></span>
                </div>
                <?php endif; ?>
                <div class="flex justify-between items-center border-t border-slate-200 pt-2 mt-1">
                    <span class="font-black text-slate-800 text-sm">Total Amount:</span>
                    <span class="font-black text-[#c00000] text-sm">
                        $<?= number_format($job['total_amount'], 2) ?>
                    </span>
                </div>
                <div class="flex justify-between text-slate-600">
                    <span>Amount Paid:</span>
                    <span class="font-bold text-emerald-600">
                        $<?= number_format($job['paid_amount'], 2) ?>
                    </span>
                </div>
                <div class="flex justify-between border-t border-slate-200 pt-1.5">
                    <span class="font-black text-slate-800">Balance Due:</span>
                    <span class="font-black <?= $balanceDue > 0 ? 'text-[#c00000]' : 'text-emerald-600' ?>">
                        $<?= number_format($balanceDue, 2) ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- ═══════════════════ REPAIR TERMS ═══════════════════ -->
        <div class="px-7 py-4 border-b border-slate-200">
            <div class="border border-amber-400 rounded-xl bg-amber-50 px-4 py-3">
                <p class="text-[11px] font-bold text-amber-700 mb-2">Repair Terms &amp; Customer Agreement:</p>
                <ul class="text-[11px] text-slate-700 space-y-1 list-disc list-inside">
                    <li>Customer is responsible for backing up all personal data before leaving the device. Company is not liable for data loss.</li>
                    <li>Devices uncollected after 30 days of completion notification may be disposed of to recover service expenses.</li>
                    <li>Replacement parts include our standard 30-day testing warranty against defects (excludes physical or liquid damage).</li>
                </ul>
            </div>
        </div>

        <!-- ═══════════════════ SIGNATURES ═══════════════════ -->
        <div class="px-7 py-6">
            <div class="grid grid-cols-2 gap-12 text-xs text-slate-600 text-center">
                <div>
                    <div class="border-t-2 border-dashed border-slate-400 pt-3 font-black text-slate-700 uppercase tracking-wide text-[11px]">
                        CUSTOMER SIGNATURE &amp; ACCEPTANCE
                    </div>
                </div>
                <div>
                    <div class="border-t-2 border-dashed border-slate-400 pt-3 font-black text-slate-700 uppercase tracking-wide text-[11px]">
                        AUTHORIZED TECHNICIAN / STORE STAMP
                    </div>
                </div>
            </div>
        </div>

    </div><!-- end ticket-card -->

</body>
</html>
