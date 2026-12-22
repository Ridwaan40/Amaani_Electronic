<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/auth.php';

ErpSecurity::startSession();

$debugReportPages = [
    'repair_report.php',
    'technician_costs_report.php',
    'expense_report.php',
    'customer_balance_report.php',
    'customer_history_report.php',
    'payment_report.php',
    'purchase_payment_report.php',
    'sales_payment_report.php',
    'inventory_report.php',
    'purchase_report.php',
    'balance_sheet.php',
    'income_statement.php',
];

// Temporary report debugging; remove after diagnosing production errors.
if (
    !empty($_SESSION['user']['is_super_admin'])
    && in_array(basename((string) ($_SERVER['PHP_SELF'] ?? '')), $debugReportPages, true)
) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
    set_exception_handler(static function (Throwable $exception): void {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo $exception->__toString();
    });
}