<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Illuminate\Database\Connection;

/** Reads a table's real definition from the catalogs, in one comparable form. */
final class SchemaReader
{
    /**
     * @return array<string, string> column => "type NULL|NOT NULL default", in table order
     */
    public static function columns(Connection $db, string $table): array
    {
        $postgres = $db->getDriverName() === 'pgsql';

        $rows = self::rows($db, $postgres
            ? 'SELECT column_name AS name, data_type AS type, character_maximum_length AS len, datetime_precision AS prec,
                      is_nullable AS nullable, column_default AS def
               FROM information_schema.columns
               WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position'
            : 'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, COLLATION_NAME AS coll, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS def
               FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', $table);

        $columns = [];
        foreach ($rows as $row) {
            if ($postgres) {
                $type = match ($row['type']) {
                    'character varying' => "varchar({$row['len']})",
                    'character' => "char({$row['len']})",
                    'timestamp with time zone' => "timestamptz({$row['prec']})",
                    default => $row['type'],
                };
                // "'pending'::character varying" => "pending"
                $default = trim((string) preg_replace('/::[a-z ]+\z/', '', $row['def']), "'");
            } else {
                $type = trim($row['type'].' '.$row['coll']);
                $default = $row['def'];
            }

            $columns[$row['name']] = trim($type.($row['nullable'] === 'YES' ? ' NULL' : ' NOT NULL').' '.$default);
        }

        return $columns;
    }

    /**
     * @return array<string, string> index name (or "PRIMARY") => "[unique ](columns)[ where ...]"
     */
    public static function indexes(Connection $db, string $table): array
    {
        $rows = self::rows($db, $db->getDriverName() === 'pgsql'
            ? "SELECT CASE WHEN x.indisprimary THEN 'PRIMARY' ELSE i.relname END AS name,
                      CASE WHEN x.indisunique AND NOT x.indisprimary THEN 1 ELSE 0 END AS uniq,
                      pg_get_expr(x.indpred, x.indrelid) AS predicate,
                      (SELECT string_agg(a.attname, ', ' ORDER BY k.ord)
                         FROM unnest(x.indkey) WITH ORDINALITY AS k(attnum, ord)
                         JOIN pg_attribute a ON a.attrelid = x.indrelid AND a.attnum = k.attnum) AS cols
               FROM pg_index x JOIN pg_class i ON i.oid = x.indexrelid
               WHERE x.indrelid = to_regclass(?)"
            : "SELECT INDEX_NAME AS name,
                      CASE WHEN MIN(NON_UNIQUE) = 0 AND INDEX_NAME <> 'PRIMARY' THEN 1 ELSE 0 END AS uniq,
                      NULL AS predicate,
                      GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ', ') AS cols
               FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? GROUP BY INDEX_NAME", $table);

        $indexes = [];
        foreach ($rows as $row) {
            $where = '';

            if (str_contains($row['predicate'], 'IS NOT NULL')) {
                $where = ' where not null';
            } elseif ($row['predicate'] !== '') {
                preg_match_all("/'([a-z_]+)'/", $row['predicate'], $literals);
                $where = ' where '.implode(',', $literals[1]);
            }

            $indexes[$row['name']] = ($row['uniq'] === '1' ? 'unique ' : '').'('.$row['cols'].')'.$where;
        }

        ksort($indexes);

        return $indexes;
    }

    /**
     * @return list<string> CHECK constraint names, sorted
     */
    public static function checks(Connection $db, string $table): array
    {
        $rows = self::rows($db, $db->getDriverName() === 'pgsql'
            ? "SELECT conname AS name FROM pg_constraint WHERE conrelid = to_regclass(?) AND contype = 'c'"
            : "SELECT CONSTRAINT_NAME AS name FROM information_schema.TABLE_CONSTRAINTS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'", $table);

        $names = array_map(static fn (array $row): string => $row['name'] ?? '', $rows);
        sort($names);

        return $names;
    }

    /**
     * @return array<string, string> column => "referenced_table on-delete/on-update"
     */
    public static function foreignKeys(Connection $db, string $table): array
    {
        $rows = self::rows($db, $db->getDriverName() === 'pgsql'
            ? "SELECT a.attname AS col, f.relname AS target,
                      CASE c.confdeltype WHEN 'r' THEN 'restrict' ELSE 'other' END AS on_delete,
                      CASE c.confupdtype WHEN 'r' THEN 'restrict' ELSE 'other' END AS on_update
               FROM pg_constraint c
               JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
               JOIN pg_class f ON f.oid = c.confrelid
               WHERE c.conrelid = to_regclass(?) AND c.contype = 'f'"
            : 'SELECT k.COLUMN_NAME AS col, k.REFERENCED_TABLE_NAME AS target,
                      LOWER(r.DELETE_RULE) AS on_delete, LOWER(r.UPDATE_RULE) AS on_update
               FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                 ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
               WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ?', $table);

        $keys = [];
        foreach ($rows as $row) {
            $keys[$row['col']] = "{$row['target']} {$row['on_delete']}/{$row['on_update']}";
        }

        ksort($keys);

        return $keys;
    }

    /**
     * @return list<array<string, string>> every value as a string, NULL as ""
     */
    private static function rows(Connection $db, string $sql, string $table): array
    {
        $rows = [];

        foreach ($db->select($sql, [$table]) as $row) {
            $values = [];
            foreach ((array) $row as $key => $value) {
                $values[(string) $key] = is_scalar($value) ? (string) $value : '';
            }
            $rows[] = $values;
        }

        return $rows;
    }
}
