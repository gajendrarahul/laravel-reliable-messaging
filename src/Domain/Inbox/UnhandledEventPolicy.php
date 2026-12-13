<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** What happens to a message that no processor is configured for. */
enum UnhandledEventPolicy: string
{
    /** It stays visible as a dead letter, with failure code "no_processor", until an operator replays or discards it. */
    case DeadLetter = 'dead_letter';

    /** It is marked skipped and left alone. */
    case Skip = 'skip';
}
