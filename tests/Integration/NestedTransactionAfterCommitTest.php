<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbHostTransaction;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use PHPUnit\Framework\Attributes\DataProvider;

final class NestedTransactionAfterCommitTest extends IntegrationTestCase
{
    /** @var list<string> */
    private array $ran = [];

    #[DataProvider('engines')]
    public function test_it_knows_whether_the_host_has_a_transaction_open(string $server): void
    {
        $db = $this->useServer($server);

        self::assertFalse($this->host()->isOpen('lrm'));
        $db->transaction(fn () => self::assertTrue($this->host()->isOpen('lrm')));
        self::assertFalse($this->host()->isOpen('lrm'));
    }

    #[DataProvider('engines')]
    public function test_the_callback_waits_for_the_outermost_commit(string $server): void
    {
        $db = $this->useServer($server);

        $db->transaction(function () use ($db): void {
            $db->transaction(fn () => $this->register('lrm', 'inner'));
            self::assertSame([], $this->ran, 'A committed savepoint is not a commit.');
        });

        self::assertSame(['inner'], $this->ran);
    }

    #[DataProvider('engines')]
    public function test_a_rolled_back_savepoint_discards_its_callback_only(string $server): void
    {
        $db = $this->useServer($server);

        $db->transaction(function () use ($db): void {
            $this->register('lrm', 'outer');

            try {
                $db->transaction(function (): void {
                    $this->register('lrm', 'inner');

                    throw new \RuntimeException('undo the savepoint');
                });
            } catch (\RuntimeException) {
            }
        });

        self::assertSame(['outer'], $this->ran);
    }

    #[DataProvider('engines')]
    public function test_a_rollback_discards_the_callback_even_after_a_committed_savepoint(string $server): void
    {
        $db = $this->useServer($server);

        $this->rollingBack($db, function () use ($db): void {
            $db->transaction(fn () => $this->register('lrm', 'inner'));
        });

        self::assertSame([], $this->ran);
    }

    #[DataProvider('engines')]
    public function test_another_connection_committing_first_does_not_run_the_callback(string $server): void
    {
        $db = $this->useServer($server);
        $other = $this->defineConnection('other', TestServers::connection($server));

        $this->rollingBack($db, function () use ($other): void {
            // Opened after ours, so it is the newest transaction overall.
            $other->beginTransaction();
            $this->register('lrm', 'ours');
            $other->commit();

            self::assertSame([], $this->ran);
        });

        self::assertSame([], $this->ran, 'Our transaction rolled back.');
    }

    #[DataProvider('engines')]
    public function test_another_connection_rolling_back_does_not_discard_the_callback(string $server): void
    {
        $db = $this->useServer($server);
        $other = $this->defineConnection('other', TestServers::connection($server));

        $db->transaction(function () use ($other): void {
            $other->beginTransaction();
            $this->register('lrm', 'ours');
            $other->rollBack();
        });

        self::assertSame(['ours'], $this->ran);
    }

    private function host(): DbHostTransaction
    {
        return new DbHostTransaction(
            $this->database(),
            fn (): DatabaseTransactionsManager => $this->application()->make('db.transactions'),
        );
    }

    private function register(string $connection, string $label): void
    {
        $this->host()->afterCommit($connection, function () use ($label): void {
            $this->ran[] = $label;
        });
    }

    private function rollingBack(Connection $db, \Closure $work): void
    {
        try {
            $db->transaction(function () use ($work): void {
                $work();

                throw new \RuntimeException('roll back');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('roll back', $e->getMessage());
        }
    }
}
