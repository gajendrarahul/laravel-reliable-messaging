<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;

/** A processor that does nothing and succeeds. */
final class NoopProcessor implements InboxProcessor
{
    public function process(InboxMessage $message, ProcessingContext $context): void {}
}
