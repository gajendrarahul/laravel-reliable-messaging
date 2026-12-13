<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** Where the last page of dead letters ended. */
final readonly class InboxDeadLetterCursor
{
    public function __construct(
        public \DateTimeImmutable $deadLetteredAt,
        public string $id,
    ) {}
}
