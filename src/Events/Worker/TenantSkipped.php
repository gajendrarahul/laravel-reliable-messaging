<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Worker;

/** A worker could not serve a tenant and will leave it alone for a while. */
final readonly class TenantSkipped
{
    public ?string $correlationId;

    /**
     * @param  string  $reason  the class of the error, never its message
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public string $workerId,
        public string $reason,
        public int $backoffSeconds,
    ) {
        $this->correlationId = null;
    }
}
