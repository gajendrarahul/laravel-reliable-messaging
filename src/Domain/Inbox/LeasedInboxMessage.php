<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;

/** An inbox row in `processing`, as read when it was claimed or found expired. */
final readonly class LeasedInboxMessage
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $source,
        public ?string $eventType,
        public LeaseToken $lease,
        public string $leasedBy,
        public int $attemptCount,
        public int $maxAttempts,
        public bool $attemptStarted,
    ) {}
}
