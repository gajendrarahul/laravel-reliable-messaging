<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;

/**
 * Host code that applies the effects of one inbound message. A new instance is made for
 * every message, so a processor must not keep state between calls.
 *
 * It runs INSIDE a transaction on $context->connectionName(); use that connection for every
 * write. Returning normally commits those writes together with the "processed" mark. Throw
 * PermanentProcessingFailure to dead-letter the message now; throw anything else to have it
 * retried. Both roll back what the processor wrote.
 *
 * Do not commit, roll back or open a transaction on that connection. Savepoints through
 * DB::transaction() are allowed. An effect outside the database (an HTTP call, an e-mail) is
 * not undone by a rollback: record it with Messaging::record() so it becomes a delivery, or
 * make it idempotent with a key built from $context->inboxMessageId().
 */
interface InboxProcessor
{
    public function process(InboxMessage $message, ProcessingContext $context): void;
}
