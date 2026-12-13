<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** What went wrong in a processor, in the terms the inbox stores. */
final readonly class ProcessingFailure
{
    public function __construct(
        public FailureClass $class,
        public string $code,
        /** Already free of secrets, and short enough to store. */
        public string $message,
    ) {}
}
