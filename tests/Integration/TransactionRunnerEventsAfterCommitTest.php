<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

final class TransactionRunnerEventsAfterCommitTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_events_are_published_in_order_once_the_data_is_visible_to_others(string $server): void
    {
        $db = $this->freshDatabase($server);
        $other = $this->defineConnection('other', TestServers::connection($server));
        $publisher = new RecordingEventPublisher;
        $visible = [];
        $publisher->onPublish = function () use ($other, &$visible): void {
            $visible[] = $other->table('webhook_endpoints')->count();
        };
        $this->application()->instance(EventPublisher::class, $publisher);
        $first = new \stdClass;
        $second = new \stdClass;

        $result = $this->application()->make(TransactionRunner::class)->run(
            new TenantContext('default', 'lrm'),
            function (EventBuffer $events) use ($db, $publisher, $first, $second): string {
                $this->insertEndpoint($db);
                $events->raise($first);
                $events->raise($second);
                self::assertSame([], $publisher->published, 'Nothing is published before COMMIT.');

                return 'done';
            },
        );

        self::assertSame('done', $result);
        self::assertSame([$first, $second], $publisher->published);
        self::assertSame([1, 1], $visible);
    }
}
