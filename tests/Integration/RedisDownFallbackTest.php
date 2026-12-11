<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** Redis is only ever a shortcut: without it everything still works, more slowly. */
#[RequiresPhpExtension('redis')]
final class RedisDownFallbackTest extends DispatchTestCase
{
    private const WARNING = 'warning messaging.wakeup_unavailable';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.redis.client', 'phpredis');
        // Nothing listens here.
        config()->set('database.redis.default', ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'max_retries' => 0, 'timeout' => 0.5]);
        config()->set('reliable-messaging.redis.enabled', true);
    }

    public function test_waiting_falls_back_to_sleeping_and_warns_once(): void
    {
        $this->useFakes();
        $wakeup = $this->application()->make(WakeupNotifier::class);

        $wakeup->notify($this->tenant());
        $started = microtime(true);
        self::assertNull($wakeup->wait(null, 1000));

        self::assertGreaterThanOrEqual(1.0, microtime(true) - $started);
        self::assertCount(1, array_keys($this->logger->lines, self::WARNING, true));
    }

    #[DataProvider('engines')]
    public function test_recording_and_delivering_carry_on(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->createEndpoint();

        $this->recordInTransaction($db, new SampleEvent);
        $this->work();

        self::assertSame(['delivered'], $db->table('outbox_deliveries')->pluck('status')->all());
        self::assertContains(self::WARNING, $this->logger->lines);
    }
}
