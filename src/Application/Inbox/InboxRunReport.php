<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;

final readonly class InboxRunReport
{
    public function __construct(
        public InboxRunResult $result,
        public LeasedInboxMessage $message,
        /** null when no run was started */
        public ?int $attempt = null,
        public int $durationMs = 0,
        /** true when LRM itself failed while handling the message */
        public bool $internalError = false,
    ) {}
}
