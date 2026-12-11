<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Retry\BoundedRetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A host's own policy cannot make LRM retry for ever. */
final class PolicyEnforcementTest extends TestCase
{
    /**
     * @return array<string, array{int, FailureClass, ?string}>
     */
    public static function cases(): array
    {
        // attempt (of 12), failure class, why it is dead-lettered (null = the policy is asked)
        return [
            'attempts left' => [11, FailureClass::Transient, null],
            'the last attempt' => [12, FailureClass::Transient, BoundedRetryPolicy::ATTEMPTS_EXHAUSTED],
            'past the last attempt' => [13, FailureClass::Transient, BoundedRetryPolicy::ATTEMPTS_EXHAUSTED],
            'permanent' => [1, FailureClass::Permanent, BoundedRetryPolicy::NOT_RETRYABLE],
            'security' => [1, FailureClass::Security, BoundedRetryPolicy::NOT_RETRYABLE],
            'configuration' => [1, FailureClass::Configuration, BoundedRetryPolicy::NOT_RETRYABLE],
        ];
    }

    #[DataProvider('cases')]
    public function test_a_policy_that_always_retries_is_overruled(int $attempt, FailureClass $class, ?string $reason): void
    {
        $always = new class implements RetryPolicy
        {
            public function decide(RetryContext $context): RetryDecision
            {
                return RetryDecision::retry(1);
            }
        };

        $decision = (new BoundedRetryPolicy($always))->decide(new RetryContext($attempt, 12, $class));

        self::assertSame($reason === null, $decision->retries());
        self::assertSame($reason, $decision->deadLetterReason);
    }
}
