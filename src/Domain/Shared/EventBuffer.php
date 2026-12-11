<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

/**
 * Events raised inside an LRM-owned transaction. They are published only after
 * COMMIT and dropped on rollback (docs/observability/lifecycle-events.md).
 */
final class EventBuffer
{
    /** @var list<object> */
    private array $events = [];

    public function raise(object $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<object> the buffered events in the order raised; the buffer is emptied
     */
    public function release(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }
}
