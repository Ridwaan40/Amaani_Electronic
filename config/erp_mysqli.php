<?php
declare(strict_types=1);

function erp_db(): mysqli
{
    static $connection = null;
    if ($connection instanceof mysqli) {
        return $connection;
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $host = getenv('ERP_DB_HOST') ?: '127.0.0.1';
    $port = (int) (getenv('ERP_DB_PORT') ?: '3307');
    $database = getenv('ERP_DB_NAME') ?: 'erp';
    $username = getenv('ERP_DB_USER') ?: 'root';
    $password = getenv('ERP_DB_PASS') ?: '';

    $connection = new mysqli($host, $username, $password, $database, $port);
    $connection->set_charset('utf8mb4');

    return $connection;
}