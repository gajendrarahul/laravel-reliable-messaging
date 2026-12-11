<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Infrastructure\Redis\RedisWakeupNotifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Illuminate\Redis\RedisManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** Runs against the "redis" service of docker-compose.test.yml. */
#[RequiresPhpExtension('redis')]
final class RedisWakeupTest extends EndpointTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $port = (int) getenv('LRM_TEST_REDIS_PORT');

        if ($port === 0) {
            self::markTestSkipped('LRM_TEST_REDIS_PORT is not set. Start the redis service and set it to run this test.');
        }

        config()->set('database.redis.client', 'phpredis');
        config()->set('database.redis.default', ['host' => getenv('LRM_TEST_DB_HOST') ?: '127.0.0.1', 'port' => $port, 'database' => 0]);
        config()->set('reliable-messaging.redis.enabled', true);
        config()->set('reliable-messaging.redis.key_prefix', 'lrm-test-'.bin2hex(random_bytes(4)).':');
    }

    public function test_a_notice_wakes_a_waiting_worker_at_once(): void
    {
        $wakeup = $this->wakeup();
        $wakeup->notify($this->tenant('a'));

        $started = microtime(true);

        self::assertSame('a', $wakeup->wait(null, 5000));
        self::assertLessThan(1.0, microtime(true) - $started);
    }

    public function test_a_pinned_worker_hears_only_its_own_tenants(): void
    {
        $wakeup = $this->wakeup();
        $wakeup->notify($this->tenant('b'));

        $started = microtime(true);
        self::assertNull($wakeup->wait(['a', 'c'], 1000));
        self::assertGreaterThanOrEqual(0.9, microtime(true) - $started);

        self::assertSame('b', $wakeup->wait(['a', 'b'], 1000));
    }

    /** BLPOP counts whole seconds, and zero would mean "for ever". */
    public function test_a_wait_under_a_second_just_sleeps(): void
    {
        $wakeup = $this->wakeup();
        $wakeup->notify($this->tenant('a'));

        $started = microtime(true);

        self::assertNull($wakeup->wait(null, 100));
        self::assertEqualsWithDelta(0.1, microtime(true) - $started, 0.09);
    }

    public function test_notices_do_not_pile_up_while_nobody_listens(): void
    {
        $wakeup = $this->wakeup();

        for ($i = 0; $i < 150; $i++) {
            $wakeup->notify($this->tenant('a'));
        }

        $redis = $this->application()->make(RedisManager::class)->connection('default');
        $key = config()->string('reliable-messaging.redis.key_prefix').'wake:a';
        self::assertEquals(100, $redis->command('llen', [$key]));
        $ttl = $redis->command('ttl', [$key]);
        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(60, $ttl);
    }

    #[DataProvider('engines')]
    public function test_recording_a_message_sends_a_notice(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->createEndpoint();

        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame('default', $this->wakeup()->wait(null, 2000));
    }

    private function wakeup(): WakeupNotifier
    {
        $wakeup = $this->application()->make(WakeupNotifier::class);
        self::assertInstanceOf(RedisWakeupNotifier::class, $wakeup);

        return $wakeup;
    }
}
