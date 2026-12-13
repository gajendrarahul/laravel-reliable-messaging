<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** Which dead-lettered inbox messages to look at. Every part that is set must match. */
final readonly class InboxDeadLetterFilter
{
    public function __construct(
        public ?string $source = null,
        public ?string $eventType = null,
        public ?string $failureCode = null,
        public ?\DateTimeImmutable $since = null,
        public ?\DateTimeImmutable $until = null,
    ) {}
}
