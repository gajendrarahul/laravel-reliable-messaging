<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Retry\BoundedRetryPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryRetryScheduled;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Trying again cannot help, so it does not. */
final class PermanentImmediateDeadLetterTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_permanent_failure_is_dead_lettered_on_the_first_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->transport->willReturn(TransportResult::response(422));

        $this->deliver($this->claimOne());

        $row = $this->delivery($db, $id);
        self::assertSame(['dead_lettered', 'permanent', 'http_422'], [$row['status'], $row['last_failure_class'], $row['last_failure_code']]);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame(BoundedRetryPolicy::NOT_RETRYABLE, $this->published(DeliveryDeadLettered::class)[0]->reasonCode);
        self::assertSame([], $this->published(DeliveryRetryScheduled::class));
    }

    #[DataProvider('engines')]
    public function test_a_status_override_decides_whether_it_is_retried(string $server): void
    {
        config()->set('reliable-messaging.retry.status_overrides', [422 => 'transient', 503 => 'permanent']);
        $db = $this->dispatchDatabase($server);
        [$unprocessable, $unavailable] = $this->pending($db, 2);
        $this->transport->willReturn(TransportResult::response(422), TransportResult::response(503));

        $this->deliver($this->claimOne());
        $this->deliver($this->claimOne());

        $retried = $this->delivery($db, $unprocessable);
        self::assertSame(['pending', 'transient', 'http_422'], [$retried['status'], $retried['last_failure_class'], $retried['last_failure_code']]);
        $dead = $this->delivery($db, $unavailable);
        self::assertSame(['dead_lettered', 'permanent', 'http_503'], [$dead['status'], $dead['last_failure_class'], $dead['last_failure_code']]);
    }
}
