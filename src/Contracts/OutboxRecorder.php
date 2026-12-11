<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\IdempotencyConflict;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\OutboxTransactionRequired;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PayloadTooLarge;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;

interface OutboxRecorder
{
    /**
     * Stores the message inside the transaction currently open on the resolved
     * connection, so it commits or rolls back with the business data.
     *
     * Database errors propagate unchanged.
     *
     * @throws OutboxTransactionRequired no transaction is open on the connection
     * @throws TenantContextMissing tenancy requires a tenant and none is active
     * @throws InvalidOutboxableEvent
     * @throws PayloadTooLarge
     * @throws IdempotencyConflict the key was used before with a different payload
     */
    public function record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage;
}
