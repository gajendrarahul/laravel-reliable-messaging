<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use PHPUnit\Framework\Assert;

/**
 * What `Messaging::fake()` returns: the messages recorded so far, and
 * assertions about them.
 *
 * ```php
 * $fake = Messaging::fake();
 * // ... exercise the code under test ...
 * $fake->assertRecorded(OrderPlaced::class, fn (OrderPlaced $e) => $e->aggregateId() === '42');
 * ```
 *
 * The first argument of an assertion is an event class, or an event type such as
 * "order.placed". The callback receives the event and the RecordOptions (or null).
 */
final class MessagingFake
{
    public function __construct(private readonly FakeOutboxRecorder $recorder) {}

    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     */
    public function assertRecorded(string $event, ?\Closure $callback = null): void
    {
        Assert::assertNotSame([], $this->matching($event, $callback), "The expected message [{$event}] was not recorded.");
    }

    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     */
    public function assertNotRecorded(string $event, ?\Closure $callback = null): void
    {
        Assert::assertSame([], $this->matching($event, $callback), "A message [{$event}] was recorded that should not have been.");
    }

    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     */
    public function assertRecordedTimes(string $event, int $times, ?\Closure $callback = null): void
    {
        $count = count($this->matching($event, $callback));

        Assert::assertSame($times, $count, "The message [{$event}] was recorded {$count} time(s), not {$times}.");
    }

    public function assertNothingRecorded(): void
    {
        $types = array_map(static fn (array $entry): string => $entry['event']->eventType(), $this->recorder->recorded());

        Assert::assertSame([], $types, 'Messages were recorded: '.implode(', ', $types).'.');
    }

    /**
     * @return list<OutboxableEvent> every event recorded, in order, without the ones deduplicated away
     */
    public function recorded(): array
    {
        return array_map(static fn (array $entry): OutboxableEvent => $entry['event'], $this->recorder->recorded());
    }

    /**
     * @param  (\Closure(OutboxableEvent, ?RecordOptions): bool)|null  $callback
     * @return list<OutboxableEvent>
     */
    private function matching(string $event, ?\Closure $callback): array
    {
        $found = [];

        foreach ($this->recorder->recorded() as $entry) {
            $candidate = $entry['event'];
            $matches = class_exists($event) || interface_exists($event) ? $candidate instanceof $event : $candidate->eventType() === $event;

            if ($matches && ($callback === null || $callback($candidate, $entry['options']) === true)) {
                $found[] = $candidate;
            }
        }

        return $found;
    }
}
