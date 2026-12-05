<?php

declare(strict_types=1);

/**
 * Convertit database/schema.sql (MySQL/MariaDB) en DDL SQLite pour les tests.
 * Outil de développement uniquement : jamais utilisé en production.
 *
 * @return list<string>
 */
function sqlite_schema_statements(string $mysqlSchema): array
{
    $statements = [];
    $indexes = [];
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $mysqlSchema) ?: [] as $statement) {
        $statement = trim(preg_replace('/^--.*$/m', '', $statement) ?? '');
        if ($statement === '') {
            continue;
        }
        if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)/', $statement, $match) === 1) {
            $table = $match[1];
            $lines = [];
            foreach (explode("\n", $statement) as $line) {
                $line = rtrim($line);
                if (preg_match('/^\s*(?:UNIQUE\s+)?(?:KEY|INDEX)\s+(\w+)\s*\(([^)]+)\),?$/', $line, $index) === 1) {
                    $unique = str_contains($line, 'UNIQUE') ? 'UNIQUE ' : '';
                    $indexes[] = "CREATE {$unique}INDEX IF NOT EXISTS {$table}_{$index[1]} ON {$table}({$index[2]})";
                    continue;
                }
                $line = preg_replace('/CONSTRAINT \w+ FOREIGN KEY/', 'FOREIGN KEY', $line) ?? $line;
                $line = preg_replace('/BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY/', 'INTEGER PRIMARY KEY AUTOINCREMENT', $line) ?? $line;
                $line = preg_replace("/ENUM\\([^)]*\\)/", 'TEXT', $line) ?? $line;
                $line = str_replace([' UNSIGNED', ' ON UPDATE CURRENT_TIMESTAMP'], '', $line);
                $line = preg_replace('/\) ENGINE=.*$/', ')', $line) ?? $line;
                $lines[] = $line;
            }
            $sql = implode("\n", $lines);
            $sql = preg_replace('/,\s*\n\)/', "\n)", $sql) ?? $sql;
            $statements[] = $sql;
            continue;
        }
        if (str_starts_with($statement, 'INSERT')) {
            $statement = preg_replace('/^INSERT (?:IGNORE )?INTO/', 'INSERT OR IGNORE INTO', $statement) ?? $statement;
            $statement = preg_replace('/\s+ON DUPLICATE KEY UPDATE.*$/s', '', $statement) ?? $statement;
            $statements[] = $statement;
        }
    }

    return [...$statements, ...$indexes];
}
