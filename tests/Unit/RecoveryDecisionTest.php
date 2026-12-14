<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\LeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageClaimStrategy;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\Settlement;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\NullMetricsRecorder;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/** The decision table of recovery-architecture.md, without a database. */
final class RecoveryDecisionTest extends TestCase
{
    /**
     * @return array<string, array{bool, ?RetryDecision, bool, string, ?DeliveryStatus}>
     */
    public static function table(): array
    {
        // attempt started, what the policy says, lease still held, counted as, completed as
        return [
            'never started' => [false, null, true, 'released', null],
            'started, attempts left' => [true, RetryDecision::retry(30), true, 'retried', DeliveryStatus::Pending],
            'started, none left' => [true, RetryDecision::deadLetter('exhausted'), true, 'dead', DeliveryStatus::DeadLettered],
            'never started, lease gone' => [false, null, false, '', null],
            'started, lease gone' => [true, RetryDecision::retry(30), false, '', DeliveryStatus::Pending],
        ];
    }

    #[DataProvider('table')]
    public function test_each_expired_lease_is_handled_by_whether_its_attempt_began(
        bool $started,
        ?RetryDecision $decision,
        bool $held,
        string $counted,
        ?DeliveryStatus $completedAs,
    ): void {
        $delivery = new LeasedDelivery(
            new DeliveryId(Uuid::uuid7()->toString()),
            'default',
            new MessageId(Uuid::uuid7()->toString()),
            new EndpointId(Uuid::uuid7()->toString()),
            new LeaseToken(Uuid::uuid4()->toString()),
            'dead-worker',
            $started ? 1 : 0,
            12,
            $started,
            1,
        );
        $released = 0;
        $completed = [];
        $recorded = [];
        $asked = [];

        $strategy = $this->createStub(MessageClaimStrategy::class);
        $strategy->method('lockExpired')->willReturn([$delivery]);
        $claims = $this->createStub(ClaimStrategyFactory::class);
        $claims->method('for')->willReturn($strategy);

        $deliveries = $this->createStub(DeliveryRepository::class);
        $deliveries->method('release')->willReturnCallback(function () use (&$released, $held): bool {
            $released++;

            return $held;
        });
        $deliveries->method('complete')->willReturnCallback(function (TenantContext $t, CompletionCommand $command) use (&$completed, $held): bool {
            $completed[] = $command->status;

            return $held;
        });

        $attempts = $this->createStub(AttemptRepository::class);
        $attempts->method('record')->willReturnCallback(function (TenantContext $t, AttemptRecord $attempt) use (&$recorded): void {
            $recorded[] = $attempt->outcome;
        });

        $policy = $this->createStub(RetryPolicy::class);
        $policy->method('decide')->willReturnCallback(function (RetryContext $context) use (&$asked, $decision): RetryDecision {
            $asked[] = $context->attemptNumber;

            return $decision ?? throw new \LogicException('The policy must not be asked about an attempt that never began.');
        });

        $messages = $this->createStub(MessageRepository::class);
        $messages->method('settle')->willReturn(new Settlement(MessageStatus::Pending, false));

        $recovery = new LeaseRecovery(
            new class implements TransactionRunner
            {
                public function run(TenantContext $tenant, callable $work, bool $limitStatementTime = true): mixed
                {
                    return $work(new EventBuffer);
                }
            },
            $claims,
            $deliveries,
            $attempts,
            $messages,
            $this->createStub(AuditLog::class),
            $policy,
            new FrozenClock,
            new RecordingLogger,
            new NullMetricsRecorder,
            100,
        );

        $counts = $recovery->recover(new TenantContext('default', 'lrm'), new RecoveryRequest(100));

        self::assertSame($started ? 0 : 1, $released);
        self::assertSame($started ? [1] : [], $asked);
        self::assertSame($completedAs === null ? [] : [$completedAs], $completed);
        self::assertSame($started && $held ? [AttemptOutcome::Abandoned] : [], $recorded);
        self::assertSame(
            $counted === '' ? [] : [$counted],
            array_keys(array_filter($counts->byTenant()['default'] ?? [])),
        );
    }
}
