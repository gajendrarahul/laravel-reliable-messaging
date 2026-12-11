<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Retry\BoundedRetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryRetryScheduled;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** A delivery is tried max_attempts times and no more. */
final class ExhaustionTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_the_last_failed_attempt_dead_letters_the_delivery(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db, 1, ['max_attempts' => 3]);

        $this->failUntilNothingIsDue($db, $id);

        $row = $this->delivery($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertNotNull($row['dead_lettered_at']);
        self::assertEquals(3, $row['attempt_count']);
        self::assertCount(3, $this->attempts($db, $id));
        self::assertSame('dead_lettered', $this->messageStatusOf($db, $id));
        self::assertCount(3, $this->published(DeliveryAttemptFailed::class));
        self::assertCount(2, $this->published(DeliveryRetryScheduled::class));
        $dead = $this->published(DeliveryDeadLettered::class);
        self::assertCount(1, $dead);
        self::assertSame([BoundedRetryPolicy::ATTEMPTS_EXHAUSTED, 3], [$dead[0]->reasonCode, $dead[0]->attempts]);
        self::assertSame(1, $this->published(MessageDeadLettered::class)[0]->deadDeliveries);
    }

    #[DataProvider('engines')]
    public function test_a_policy_that_always_retries_gets_no_extra_attempts(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->application()->instance(RetryPolicy::class, new class implements RetryPolicy
        {
            public function decide(RetryContext $context): RetryDecision
            {
                return RetryDecision::retry(1);
            }
        });
        [$id] = $this->pending($db, 1, ['max_attempts' => 2]);

        $this->failUntilNothingIsDue($db, $id);

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        self::assertCount(2, $this->transport->requests());
    }

    private function failUntilNothingIsDue(Connection $db, string $id): void
    {
        for ($i = 0; $i < 10 && $this->delivery($db, $id)['status'] === 'pending'; $i++) {
            $this->makeDue($db, $id);
            $this->transport->willReturn(TransportResult::response(503));
            $this->deliver($this->claimOne());
        }
    }
}
