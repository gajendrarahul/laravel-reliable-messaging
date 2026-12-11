<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use PHPUnit\Framework\Attributes\DataProvider;

final class TransactionRunnerRollbackTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_a_rollback_undoes_the_writes_and_drops_the_events(string $server): void
    {
        $db = $this->freshDatabase($server);
        $publisher = new RecordingEventPublisher;
        $this->application()->instance(EventPublisher::class, $publisher);
        $failure = new \RuntimeException('boom');

        try {
            $this->application()->make(TransactionRunner::class)->run(
                new TenantContext('default', 'lrm'),
                function (EventBuffer $events) use ($db, $failure): never {
                    $this->insertEndpoint($db);
                    $events->raise(new \stdClass);

                    throw $failure;
                },
            );
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(0, $db->transactionLevel());
        self::assertSame(0, $db->table('webhook_endpoints')->count());
        self::assertSame([], $publisher->published);
    }
}
