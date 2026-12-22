<?php
declare(strict_types=1);

define('DB_HOST', getenv('ERP_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', (int) (getenv('ERP_DB_PORT') ?: '3307'));
// Database configuration for AMAANI ELECTRONICS ERP
define('DB_USER', getenv('ERP_DB_USER') ?: 'root');
define('DB_PASS', getenv('ERP_DB_PASS') ?: '');
define('DB_NAME', getenv('ERP_DB_NAME') ?: 'erp');

function getDB(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $ports = getenv('ERP_DB_PORT') !== false ? [DB_PORT] : [3306, 3307];
        $lastException = null;
        foreach ($ports as $port) {
            try {
                $dsn = sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    DB_HOST,
                    $port,
                    DB_NAME
                );
                $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                return $pdo;
            } catch (PDOException $e) {
                $lastException = $e;
            }
        }
        throw new RuntimeException(
            'Database Connection Error: ' . ($lastException ? $lastException->getMessage() : 'Unknown error'),
            $lastException ? (int) $lastException->getCode() : 0,
            $lastException
        );
    }

    return $pdo;
}

function isErpSchema(): bool
{
    static $isErp = null;
    if ($isErp !== null) {
        return $isErp;
    }

    $statement = getDB()->prepare(
        'SELECT 1 FROM information_schema.tables '
        . 'WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
    );
    $statement->execute(['expense_categories']);
    $isErp = $statement->fetchColumn() !== false;

    return $isErp;
}

function erp_db(): mysqli
{
    static $connection = null;
    if ($connection instanceof mysqli) {
        return $connection;
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $ports = getenv('ERP_DB_PORT') !== false ? [DB_PORT] : [3306, 3307];
    $lastException = null;
    foreach ($ports as $port) {
        try {
            $connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, $port);
            $connection->set_charset('utf8mb4');
            return $connection;
        } catch (mysqli_sql_exception $e) {
            $lastException = $e;
        }
    }

    throw $lastException;
}