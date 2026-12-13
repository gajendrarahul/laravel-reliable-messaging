<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** A dead-lettered inbox message, without its payload. */
final readonly class InboxDeadLetter
{
    public function __construct(
        public string $id,
        public string $source,
        public ?string $eventType,
        public int $attemptCount,
        public int $replayCount,
        public ?FailureClass $failureClass,
        public ?string $failureCode,
        public ?string $errorMessage,
        public \DateTimeImmutable $deadLetteredAt,
    ) {}
}
