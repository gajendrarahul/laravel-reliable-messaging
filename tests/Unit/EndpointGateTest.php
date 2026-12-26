<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\Deferral;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\EndpointGate;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use Gajendrarahul\ReliableMessaging\Tests\Support\PipelineFixtures;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EndpointGateTest extends TestCase
{
    public function test_an_active_endpoint_passes(): void
    {
        $deliveries = $this->createMock(DeliveryRepository::class);
        $deliveries->expects(self::never())->method('release');
        $transactions = $this->createMock(TransactionRunner::class);
        $transactions->expects(self::never())->method('run');
        $state = PipelineFixtures::state();
        $state->endpoint = PipelineFixtures::endpoint();

        self::assertNull($this->gate($transactions, $deliveries)->handle($state));
    }

    /**
     * @return array<string, array{bool, DeliveryResult}> whether the lease still held, result
     */
    public static function leases(): array
    {
        return [
            'lease held' => [true, DeliveryResult::Deferred],
            'lease lost' => [false, DeliveryResult::Skipped],
        ];
    }

    #[DataProvider('leases')]
    public function test_a_disabled_endpoint_defers(bool $held, DeliveryResult $expected): void
    {
        $state = PipelineFixtures::state();
        $state->endpoint = PipelineFixtures::endpoint(enabled: false);
        $deliveries = $this->createMock(DeliveryRepository::class);
        $deliveries->expects(self::once())->method('release')
            ->with($state->tenant, $state->delivery->id, $state->delivery->lease, 300, DeferReason::EndpointDisabled, 604800)
            ->willReturn($held);

        $events = new RecordingEventPublisher;
        // Asked whether it has waited too long, the repository says no.
        $transactions = $this->createStub(TransactionRunner::class);
        $transactions->method('run')->willReturn(false);
        $report = $this->gate($transactions, $deliveries, $events)->handle($state);

        self::assertSame($expected, $report?->result);
        self::assertNull($report->attempt);

        $deferred = array_values(array_filter($events->published, static fn (object $e): bool => $e instanceof DeliveryDeferred));
        self::assertCount($held ? 1 : 0, $deferred);

        if ($held) {
            self::assertSame(['endpoint_disabled', $state->delivery->id->value], [$deferred[0]->reason, $deferred[0]->deliveryId]);
        }
    }

    /** Archived wins over disabled: it is never coming back. */
    public function test_an_archived_endpoint_cancels(): void
    {
        $state = PipelineFixtures::state();
        $state->endpoint = PipelineFixtures::endpoint(enabled: false, archived: true);
        $transactions = $this->createMock(TransactionRunner::class);
        $transactions->expects(self::once())->method('run')->willReturn(true);
        $deliveries = $this->createMock(DeliveryRepository::class);
        $deliveries->expects(self::never())->method('release');

        self::assertSame(DeliveryResult::Cancelled, $this->gate($transactions, $deliveries)->handle($state)?->result);
    }

    private function gate(TransactionRunner $transactions, DeliveryRepository $deliveries, ?RecordingEventPublisher $events = null): EndpointGate
    {
        $messages = $this->createStub(MessageRepository::class);

        return new EndpointGate(
            $transactions,
            $deliveries,
            $messages,
            new FrozenClock,
            new Deferral($transactions, $deliveries, $messages, new FrozenClock, $events ?? new RecordingEventPublisher, new RecordingLogger, 604800),
            300,
        );
    }
}
