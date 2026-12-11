<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\BoundedText;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Per-call overrides for record(). Immutable: every method returns a copy.
 *
 *     (new RecordOptions)->forTenant($tenant)->withCorrelationId($id)
 */
final readonly class RecordOptions
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public ?TenantContext $tenant = null,
        public ?string $connection = null,
        public ?string $correlationId = null,
        public ?string $causationId = null,
        public ?array $metadata = null,
    ) {}

    public function forTenant(TenantContext $tenant): self
    {
        return $this->with(tenant: $tenant);
    }

    public function onConnection(string $connection): self
    {
        if ($connection === '') {
            throw new \InvalidArgumentException('A connection name must not be empty.');
        }

        return $this->with(connection: $connection);
    }

    /**
     * @throws InvalidOutboxableEvent
     */
    public function withCorrelationId(string $correlationId): self
    {
        BoundedText::require('correlationId', $correlationId, MessageContext::MAX_ID_LENGTH);

        return $this->with(correlationId: $correlationId);
    }

    /**
     * @throws InvalidOutboxableEvent
     */
    public function withCausationId(string $causationId): self
    {
        BoundedText::require('causationId', $causationId, MessageContext::MAX_ID_LENGTH);

        return $this->with(causationId: $causationId);
    }

    /**
     * Stored with the message and never sent to endpoints.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function withMetadata(array $metadata): self
    {
        return $this->with(metadata: $metadata);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    private function with(
        ?TenantContext $tenant = null,
        ?string $connection = null,
        ?string $correlationId = null,
        ?string $causationId = null,
        ?array $metadata = null,
    ): self {
        return new self(
            $tenant ?? $this->tenant,
            $connection ?? $this->connection,
            $correlationId ?? $this->correlationId,
            $causationId ?? $this->causationId,
            $metadata ?? $this->metadata,
        );
    }
}
