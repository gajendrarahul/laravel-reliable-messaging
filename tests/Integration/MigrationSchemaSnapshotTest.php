<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SchemaReader;
use PHPUnit\Framework\Attributes\DataProvider;

final class MigrationSchemaSnapshotTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_the_schema_matches_the_specification(string $server): void
    {
        $db = $this->freshDatabase($server);
        $driver = $db->getDriverName();

        /** @var array<string, array{columns: array<string, string>, primary: string, indexes: array<string, string|array<string, string>>, checks: list<string>, foreign: array<string, string>}> $spec */
        $spec = require dirname(__DIR__).'/Fixtures/schema.php';

        $tables = array_map(static fn (array $table): string => $table['name'], $db->getSchemaBuilder()->getTables($db->getSchemaBuilder()->getCurrentSchemaName()));
        $expectedTables = [...array_keys($spec), 'migrations'];
        sort($tables);
        sort($expectedTables);
        self::assertSame($expectedTables, $tables);

        foreach ($spec as $table => $expected) {
            $columns = [];
            foreach ($expected['columns'] as $name => $notation) {
                $columns[$name] = self::column($driver, $notation);
            }
            self::assertSame($columns, SchemaReader::columns($db, $table), "{$table}: columns");

            $indexes = ['PRIMARY' => "({$expected['primary']})"];
            foreach ($expected['indexes'] as $name => $definition) {
                $indexes[$name] = is_array($definition) ? $definition[$driver] : $definition;
            }
            ksort($indexes);
            self::assertSame($indexes, SchemaReader::indexes($db, $table), "{$table}: indexes");

            self::assertSame($expected['checks'], SchemaReader::checks($db, $table), "{$table}: checks");

            $foreign = array_map(static fn (string $target): string => "{$target} restrict/restrict", $expected['foreign']);
            ksort($foreign);
            self::assertSame($foreign, SchemaReader::foreignKeys($db, $table), "{$table}: foreign keys");
        }
    }

    /** Turns the fixture notation into what SchemaReader reports for the engine. */
    private static function column(string $driver, string $notation): string
    {
        $parts = explode(' =', $notation, 2);
        $type = $parts[0];
        $default = $parts[1] ?? null;
        $nullable = str_ends_with($type, '?');
        $typeAndLength = explode(':', rtrim($type, '?'), 2);
        $type = $typeAndLength[0];
        $length = $typeAndLength[1] ?? '';
        $postgres = $driver === 'pgsql';

        $sqlType = match ($type) {
            'uuid' => $postgres ? 'uuid' : 'char(36) ascii_bin',
            'tenant' => $postgres ? 'varchar(64)' : 'varchar(64) ascii_bin',
            'string' => $postgres ? "varchar({$length})" : "varchar({$length}) utf8mb4_0900_bin",
            'code' => $postgres ? "varchar({$length})" : "varchar({$length}) ascii_bin",
            'char' => $postgres ? "char({$length})" : "char({$length}) utf8mb4_0900_bin",
            'int' => $postgres ? 'integer' : 'int',
            'uint' => $postgres ? 'integer' : 'int unsigned',
            'smallint' => 'smallint',
            'bool' => $postgres ? 'boolean' : 'tinyint(1)',
            'json' => $postgres ? 'jsonb' : 'json',
            'payload' => $postgres ? 'text' : 'mediumtext utf8mb4_0900_bin',
            'text' => $postgres ? 'text' : 'text utf8mb4_0900_bin',
            'ts' => $postgres ? 'timestamptz(6)' : 'datetime(6)',
            default => self::fail("Unknown type in the fixture: {$type}"),
        };

        $sqlDefault = match ($default) {
            null => '',
            'now' => $postgres ? 'now()' : 'utc_timestamp(6)',
            'true' => $postgres ? 'true' : '1',
            'false' => $postgres ? 'false' : '0',
            default => $default,
        };

        return trim($sqlType.($nullable ? ' NULL' : ' NOT NULL').' '.$sqlDefault);
    }
}
