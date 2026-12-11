<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/**
 * A configured inbound source. Phase 1 needs only its name, because
 * TenantContextResolver takes it; Phase 8 adds the verifier, idempotency,
 * event-type and attempt settings.
 */
final readonly class SourceDefinition
{
    public function __construct(
        public string $name,
    ) {}
}
