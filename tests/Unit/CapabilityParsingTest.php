<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\MySqlCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\PostgresCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\ServerInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapabilityParsingTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}> driver, version, certified
     */
    public static function accepted(): array
    {
        return [
            'MySQL 8.0.1, the floor' => ['mysql', '8.0.1', false],
            'MySQL 8.0.36' => ['mysql', '8.0.36-0ubuntu0.22.04.1', false],
            'MySQL 8.4.3' => ['mysql', '8.4.3', true],
            'MySQL 9.7.4' => ['mysql', '9.7.4', true],
            'PostgreSQL 9.5' => ['pgsql', '9.5', false],
            'PostgreSQL 9.6' => ['pgsql', '9.6', false],
            'PostgreSQL 14.12' => ['pgsql', 'PostgreSQL 14.12', false],
            'PostgreSQL 15 as a number' => ['pgsql', '150004', true],
            'PostgreSQL 18 as a number' => ['pgsql', '180007', true],
            'PostgreSQL 19, newer than tested' => ['pgsql', '190000', true],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_supported_version_is_accepted(string $driver, string $version, bool $certified): void
    {
        $info = new ServerInfo($driver, $version);
        $capabilities = $driver === 'mysql' ? (new MySqlCapabilities)->evaluate($info) : (new PostgresCapabilities)->evaluate($info);

        self::assertSame($certified, $capabilities->certified);
        self::assertCount($certified ? 0 : 1, $capabilities->warnings);
    }

    /**
     * @return array<string, array{ServerInfo, string}> server, expected reason
     */
    public static function refused(): array
    {
        return [
            'MySQL 8.0.0' => [new ServerInfo('mysql', '8.0.0'), '8.0.1'],
            'MySQL 5.7' => [new ServerInfo('mysql', '5.7.44-log'), '8.0.1'],
            'MariaDB' => [new ServerInfo('mysql', '11.4.2-MariaDB'), 'MariaDB'],
            'MySQL statement-based binlog' => [new ServerInfo('mysql', '8.4.3', binaryLogEnabled: true, binlogFormat: 'STATEMENT'), 'binlog_format'],
            'MySQL mixed binlog' => [new ServerInfo('mysql', '8.4.3', binaryLogEnabled: true, binlogFormat: 'MIXED'), 'binlog_format'],
            'MySQL read-only' => [new ServerInfo('mysql', '8.4.3', readOnly: true), 'read-only'],
            'MySQL missing index' => [new ServerInfo('mysql', '8.4.3', missingClaimIndexes: ['ix_inbox_claim']), 'ix_inbox_claim'],
            'PostgreSQL 9.4' => [new ServerInfo('pgsql', '9.4'), '9.5'],
            'PostgreSQL unreadable version' => [new ServerInfo('pgsql', ''), '9.5'],
            'PostgreSQL replica' => [new ServerInfo('pgsql', '180007', readOnly: true), 'replica'],
            'PostgreSQL missing index' => [new ServerInfo('pgsql', '180007', missingClaimIndexes: ['ix_deliveries_claim']), 'ix_deliveries_claim'],
        ];
    }

    #[DataProvider('refused')]
    public function test_an_unsafe_server_is_refused_with_the_reason(ServerInfo $info, string $reason): void
    {
        $this->expectException(UnsupportedDatabase::class);
        $this->expectExceptionMessage($reason);

        $info->driver === 'mysql' ? (new MySqlCapabilities)->evaluate($info) : (new PostgresCapabilities)->evaluate($info);
    }

    public function test_the_binlog_format_is_irrelevant_without_a_binary_log(): void
    {
        $info = new ServerInfo('mysql', '8.4.3', binaryLogEnabled: false, binlogFormat: 'STATEMENT');

        self::assertSame([], (new MySqlCapabilities)->evaluate($info)->warnings);
    }

    public function test_risky_settings_warn_without_refusing(): void
    {
        $mysql = (new MySqlCapabilities)->evaluate(new ServerInfo('mysql', '8.4.3', lockWaitTimeout: 120));
        $postgres = (new PostgresCapabilities)->evaluate(new ServerInfo('pgsql', '180007', defaultIsolation: 'serializable'));

        self::assertStringContainsString('innodb_lock_wait_timeout', $mysql->warnings[0]);
        self::assertStringContainsString('serializable', $postgres->warnings[0]);
    }
}
