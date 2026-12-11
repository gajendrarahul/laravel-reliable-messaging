<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Worker;

/** A worker belongs to no single tenant, so tenantId is null. */
final readonly class WorkerStarted
{
    public ?string $tenantId;

    public ?string $correlationId;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public \DateTimeImmutable $occurredAt,
        public string $workerId,
        public string $direction,
        public array $options,
    ) {
        $this->tenantId = null;
        $this->correlationId = null;
    }
}
