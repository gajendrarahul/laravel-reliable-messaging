<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\FixedRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;

/** A receiver may ask for more time, within limits. */
final class RetryAfterTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_the_receiver_can_ask_for_a_longer_wait(string $server): void
    {
        self::assertSame(120, $this->delayAfter($server, 429, '120'));
    }

    #[DataProvider('engines')]
    public function test_what_it_asks_for_is_capped(string $server): void
    {
        self::assertSame(3600, $this->delayAfter($server, 503, '86400'));
    }

    #[DataProvider('engines')]
    public function test_it_can_be_ignored(string $server): void
    {
        config()->set('reliable-messaging.retry.honor_retry_after', false);

        self::assertSame(1, $this->delayAfter($server, 429, '120'));
    }

    #[DataProvider('engines')]
    public function test_it_does_not_make_a_permanent_failure_retryable(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->transport->willReturn(TransportResult::response(400, retryAfterRaw: '120'));

        $this->deliver($this->claimOne());

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
    }

    private function delayAfter(string $server, int $status, string $retryAfter): int
    {
        $db = $this->dispatchDatabase($server);
        // The backoff alone would wait one second.
        $this->application()->instance(RandomSource::class, new FixedRandomSource(largest: false));
        [$id] = $this->pending($db);
        $this->transport->willReturn(TransportResult::response($status, retryAfterRaw: $retryAfter));

        $this->deliver($this->claimOne());

        $row = $this->delivery($db, $id);
        self::assertEquals($retryAfter, $this->attempts($db, $id)[0]['retry_after_seconds']);

        return (int) round($this->seconds($row['available_at']) - $this->seconds($row['updated_at']));
    }
}
