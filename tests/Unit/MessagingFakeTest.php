<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\IdempotencyConflict;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Testing\FakeOutboxRecorder;
use Gajendrarahul\ReliableMessaging\Testing\MessagingFake;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

final class MessagingFakeTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $payload
     */
    private function event(string $type = 'order.placed', string $id = '42', ?string $key = null, array $payload = ['total' => 10]): OutboxableEvent
    {
        return new class($type, $id, $key, $payload) implements OutboxableEvent
        {
            /** @param array<string, mixed> $payload */
            public function __construct(private readonly string $type, private readonly string $id, private readonly ?string $key, private readonly array $payload) {}

            public function eventType(): string
            {
                return $this->type;
            }

            public function schemaVersion(): int
            {
                return 1;
            }

            public function aggregateType(): string
            {
                return 'order';
            }

            public function aggregateId(): string
            {
                return $this->id;
            }

            public function payload(): array
            {
                return $this->payload;
            }

            public function idempotencyKey(): ?string
            {
                return $this->key;
            }

            public function occurredAt(): ?\DateTimeImmutable
            {
                return null;
            }
        };
    }

    public function test_recording_with_the_fake_needs_no_database_and_no_transaction(): void
    {
        $fake = Messaging::fake();

        $recorded = Messaging::record($this->event());

        self::assertInstanceOf(MessagingFake::class, $fake);
        self::assertFalse($recorded->duplicate);
        self::assertSame('default', $recorded->tenantId);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $recorded->messageId);
    }

    public function test_code_that_takes_the_recorder_contract_is_covered_too(): void
    {
        Messaging::fake();

        $this->application()->make(OutboxRecorder::class)->record($this->event('invoice.paid'));

        Messaging::assertRecorded('invoice.paid');
    }

    public function test_assert_recorded_matches_by_type_or_by_class_and_by_callback(): void
    {
        $fake = Messaging::fake();
        $event = $this->event('order.placed', '42');
        Messaging::record($event, new RecordOptions(correlationId: 'corr-1'));

        Messaging::assertRecorded('order.placed');
        Messaging::assertRecorded($event::class);
        Messaging::assertRecorded(OutboxableEvent::class);
        Messaging::assertRecorded('order.placed', fn (OutboxableEvent $e, ?RecordOptions $o): bool => $e->aggregateId() === '42' && $o?->correlationId === 'corr-1');
        Messaging::assertNotRecorded('order.placed', fn (OutboxableEvent $e): bool => $e->aggregateId() === '43');
        Messaging::assertNotRecorded('invoice.paid');
        self::assertCount(1, $fake->recorded());
    }

    public function test_the_assertions_fail_when_they_should(): void
    {
        $fake = Messaging::fake();

        $this->assertFails(fn () => Messaging::assertRecorded('order.placed'), 'was not recorded');
        $fake->assertNothingRecorded();

        Messaging::record($this->event());

        $this->assertFails(fn () => Messaging::assertNotRecorded('order.placed'), 'should not have been');
        $this->assertFails(fn () => Messaging::assertNothingRecorded(), 'order.placed');
        $this->assertFails(fn () => Messaging::assertRecorded('order.placed', fn (): bool => false), 'was not recorded');
        $this->assertFails(fn () => Messaging::assertRecordedTimes('order.placed', 2), '1 time(s), not 2');
        Messaging::assertRecordedTimes('order.placed', 1);
    }

    public function test_the_same_idempotency_key_is_recorded_once_like_the_real_recorder(): void
    {
        Messaging::fake();

        $first = Messaging::record($this->event(key: 'k1'));
        $again = Messaging::record($this->event(key: 'k1'));

        self::assertFalse($first->duplicate);
        self::assertTrue($again->duplicate);
        self::assertSame($first->messageId, $again->messageId);
        Messaging::assertRecordedTimes('order.placed', 1);

        $this->expectException(IdempotencyConflict::class);
        Messaging::record($this->event(key: 'k1', payload: ['total' => 99]));
    }

    public function test_a_key_is_scoped_to_its_tenant(): void
    {
        Messaging::fake();

        $a = Messaging::record($this->event(key: 'k'), (new RecordOptions)->forTenant(new TenantContext('a', 'lrm')));
        $b = Messaging::record($this->event(key: 'k'), (new RecordOptions)->forTenant(new TenantContext('b', 'lrm')));

        self::assertFalse($b->duplicate);
        self::assertSame(['a', 'b'], [$a->tenantId, $b->tenantId]);
        Messaging::assertRecordedTimes('order.placed', 2);
    }

    public function test_asserting_without_fake_says_what_to_do(): void
    {
        $this->application()->forgetInstance(MessagingManager::class);
        Messaging::clearResolvedInstances();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Messaging::fake()');
        Messaging::assertRecorded('order.placed');
    }

    public function test_the_fake_recorder_is_usable_on_its_own(): void
    {
        $recorder = new FakeOutboxRecorder;

        $recorder->record($this->event());

        self::assertCount(1, $recorder->recorded());
        self::assertSame('order.placed', $recorder->recorded()[0]['event']->eventType());
    }

    private function assertFails(\Closure $assertion, string $message): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }

        self::fail('The assertion did not fail.');
    }
}
