<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class TransactionRunnerIsolationTest extends IntegrationTestCase
{
    /**
     * Isolation is observed by behaviour: MySQL's @@transaction_isolation shows
     * the session value, not the level of the current transaction.
     */
    #[DataProvider('engines')]
    public function test_it_reads_committed_and_leaves_the_host_session_alone(string $server): void
    {
        $db = $this->freshDatabase($server);
        $other = $this->defineConnection('other', TestServers::connection($server));

        $inside = $this->runner()->run($this->tenant(), fn (): array => $this->countAroundForeignInsert($db, $other));
        self::assertSame([0, 1], $inside, 'READ COMMITTED sees a row committed mid-transaction.');

        $host = $db->transaction(fn (): array => $this->countAroundForeignInsert($db, $other));
        $expected = $db->getDriverName() === 'mysql' ? [1, 1] : [1, 2];
        self::assertSame($expected, $host, 'The next host transaction keeps the server default isolation.');
    }

    #[DataProvider('engines')]
    public function test_postgres_timeouts_apply_only_inside_the_transaction(string $server): void
    {
        $db = $this->useServer($server);

        if ($db->getDriverName() !== 'pgsql') {
            // MySQL has no transaction-scoped timeouts; nothing may be changed.
            $before = $this->setting($db, 'SELECT @@innodb_lock_wait_timeout AS v');
            self::assertSame($before, $this->runner()->run($this->tenant(), fn (): string => $this->setting($db, 'SELECT @@innodb_lock_wait_timeout AS v')));

            return;
        }

        $read = fn (): array => [
            $this->setting($db, "SELECT current_setting('lock_timeout') AS v"),
            $this->setting($db, "SELECT current_setting('statement_timeout') AS v"),
        ];

        self::assertSame(['5s', '30s'], $this->runner()->run($this->tenant(), $read));
        self::assertSame(['5s', '0'], $this->runner()->run($this->tenant(), $read, limitStatementTime: false));
        self::assertSame(['0', '0'], $read());
    }

    #[DataProvider('engines')]
    public function test_it_refuses_to_nest_inside_an_open_transaction(string $server): void
    {
        $db = $this->useServer($server);
        $db->beginTransaction();

        try {
            $this->expectException(\LogicException::class);
            $this->runner()->run($this->tenant(), static fn (): bool => true);
        } finally {
            $db->rollBack();
        }
    }

    /**
     * @return array{int, int}
     */
    private function countAroundForeignInsert(Connection $db, Connection $other): array
    {
        $before = $db->table('webhook_endpoints')->count();
        $this->insertEndpoint($other);

        return [$before, $db->table('webhook_endpoints')->count()];
    }

    private function setting(Connection $db, string $sql): string
    {
        $row = (array) $db->selectOne($sql);
        self::assertIsScalar($row['v']);

        return (string) $row['v'];
    }

    private function runner(): TransactionRunner
    {
        return $this->application()->make(TransactionRunner::class);
    }

    private function tenant(): TenantContext
    {
        return new TenantContext('default', 'lrm');
    }
}
