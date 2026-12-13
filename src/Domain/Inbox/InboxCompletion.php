<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;

/** How a started run ends: processed, skipped, scheduled again, or dead-lettered. */
final readonly class InboxCompletion
{
    private function __construct(
        public string $id,
        public LeaseToken $lease,
        public InboxStatus $status,
        public ?int $retryDelaySeconds,
        public ?FailureClass $failureClass,
        public ?string $failureCode,
    ) {}

    public static function processed(string $id, LeaseToken $lease): self
    {
        return new self($id, $lease, InboxStatus::Processed, null, null, null);
    }

    public static function skipped(string $id, LeaseToken $lease, string $code): self
    {
        return new self($id, $lease, InboxStatus::Skipped, null, null, $code);
    }

    public static function retry(string $id, LeaseToken $lease, int $delaySeconds, FailureClass $class, string $code): self
    {
        return new self($id, $lease, InboxStatus::Pending, max(0, $delaySeconds), $class, $code);
    }

    public static function deadLetter(string $id, LeaseToken $lease, FailureClass $class, string $code): self
    {
        return new self($id, $lease, InboxStatus::DeadLettered, null, $class, $code);
    }
}
