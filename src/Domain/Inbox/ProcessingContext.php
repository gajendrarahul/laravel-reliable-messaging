<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * What a processor is told about the run it is part of. Every write a processor makes
 * has to use connectionName(), because that connection holds the open transaction.
 */
final readonly class ProcessingContext
{
    public function __construct(
        private TenantContext $tenant,
        private int $attempt,
        private string $correlationId,
        private string $inboxMessageId,
    ) {}

    public function tenant(): TenantContext
    {
        return $this->tenant;
    }

    public function connectionName(): string
    {
        return $this->tenant->connectionName;
    }

    /** 1 for the first run. */
    public function attempt(): int
    {
        return $this->attempt;
    }

    public function correlationId(): string
    {
        return $this->correlationId;
    }

    public function inboxMessageId(): string
    {
        return $this->inboxMessageId;
    }

    /** Messages recorded inside the processor take this as their context: the inbox message is their cause. */
    public function messageContext(): MessageContext
    {
        return new MessageContext($this->correlationId, $this->inboxMessageId);
    }
}
