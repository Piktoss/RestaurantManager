<?php

declare(strict_types=1);

namespace App\Tests\Shared\DataFixtures;

use Doctrine\DBAL\Connection;

/** Canonicalize every domain column, replacing generated foreign keys with row fingerprints. */
final class BusinessSnapshot
{
    public static function capture(Connection $database): array
    {
        $tables = [];
        $foreignKeys = [];
        $schema = $database->createSchemaManager();
        foreach ($schema->listTableNames() as $table) {
            if (in_array($table, ['doctrine_migration_versions', 'messenger_messages'], true)) {
                continue;
            }

            $quotedTable = $database->quoteIdentifier($table);
            $tables[$table] = [];
            foreach ($database->fetchAllAssociative('SELECT * FROM '.$quotedTable) as $row) {
                $tables[$table][(string) $row['id']] = $row;
            }

            foreach ($schema->listTableForeignKeys($table) as $key) {
                $foreignKeys[$table][$key->getLocalColumns()[0]] = $key->getForeignTableName();
            }
        }

        $cache = [];
        $normalize = static function (string $table, string $id) use (&$normalize, &$cache, $tables, $foreignKeys): string {
            if (isset($cache[$table][$id])) {
                return $cache[$table][$id];
            }

            $row = $tables[$table][$id];
            unset($row['id']);
            if ($table === 'app_user') {
                unset($row['password']);
            }

            foreach ($foreignKeys[$table] ?? [] as $column => $target) {
                if ($row[$column] !== null) {
                    $row[$column] = hash('sha256', $normalize($target, (string) $row[$column]));
                }
            }

            ksort($row);

            return $cache[$table][$id] = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        };

        $snapshot = [];
        foreach ($tables as $table => $rows) {
            $snapshot[$table] = [];
            foreach (array_keys($rows) as $id) {
                $snapshot[$table][] = $normalize($table, (string) $id);
            }

            sort($snapshot[$table], SORT_STRING);
        }

        ksort($snapshot);

        return $snapshot;
    }
}
