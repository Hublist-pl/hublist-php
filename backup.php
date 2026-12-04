<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Kopia bazy wymaga żądania POST.');
}
require_csrf();

if (function_exists('set_time_limit')) {
    set_time_limit(0);
}
$pdo = db();
$databaseName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$tablesStmt = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");
$tablesStmt->execute([$databaseName]);
$tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);
if ($tables === []) {
    throw new RuntimeException('Baza danych nie zawiera tabel do skopiowania.');
}

$filename = 'hublist-mysql-' . gmdate('Ymd-His') . '.sql';
header('Content-Type: application/sql; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

$output = fopen('php://output', 'wb');
if ($output === false) {
    throw new RuntimeException('Nie udało się otworzyć strumienia pobierania kopii.');
}
$write = static function (string $content) use ($output): void {
    if (fwrite($output, $content) === false) {
        throw new RuntimeException('Nie udało się zapisać kopii bazy do odpowiedzi.');
    }
};
$write("-- Hublist MySQL export; generated " . gmdate('c') . "\n");
$write("-- Restoring this file replaces the listed tables.\n");
$write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

$pdo->beginTransaction();
try {
    foreach ($tables as $tableName) {
        $quotedTable = '`' . str_replace('`', '``', (string) $tableName) . '`';
        $create = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch();
        if (!is_array($create) || !is_string($create['Create Table'] ?? null)) {
            throw new RuntimeException('Nie udało się pobrać struktury tabeli ' . $tableName . '.');
        }
        $write('DROP TABLE IF EXISTS ' . $quotedTable . ";\n");
        $write($create['Create Table'] . ";\n");
        $columnTypes = [];
        foreach ($pdo->query('SHOW COLUMNS FROM ' . $quotedTable)->fetchAll() as $column) {
            $columnTypes[(string) $column['Field']] = strtolower((string) $column['Type']);
        }
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $rows = $pdo->query('SELECT * FROM ' . $quotedTable, PDO::FETCH_ASSOC);
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $values = [];
                foreach ($row as $columnName => $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } elseif (preg_match('/^(?:tinyblob|blob|mediumblob|longblob|binary|varbinary|bit)/', $columnTypes[$columnName] ?? '')) {
                        $values[] = '0x' . bin2hex((string) $value);
                    } else {
                        $quotedValue = $pdo->quote((string) $value);
                        if (!is_string($quotedValue)) {
                            throw new RuntimeException('Nie udało się zakodować wartości w tabeli ' . $tableName . '.');
                        }
                        $values[] = $quotedValue;
                    }
                }
                $write('INSERT INTO ' . $quotedTable . ' VALUES (' . implode(',', $values) . ");\n");
            }
            $rows->closeCursor();
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        $write("\n");
    }
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Hublist database export failed: ' . $exception->getMessage());
    throw $exception;
}

$write("SET FOREIGN_KEY_CHECKS=1;\n");
fclose($output);
