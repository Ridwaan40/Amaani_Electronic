<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

function usesErpSchema(): bool
{
    static $isErp = null;
    if ($isErp !== null) {
        return $isErp;
    }

    $databaseName = strtolower((string) DB_NAME);
    if ($databaseName === 'erp' || substr($databaseName, -4) === '_erp') {
        $isErp = true;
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
