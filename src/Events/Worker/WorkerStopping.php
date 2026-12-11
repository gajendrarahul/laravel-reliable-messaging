<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Worker;

final readonly class WorkerStopping
{
    public ?string $tenantId;

    public ?string $correlationId;

    /**
     * @param  string  $reason  for example "signal", "max_time" or "error"
     */
    public function __construct(
        public \DateTimeImmutable $occurredAt,
        public string $workerId,
        public string $direction,
        public string $reason,
    ) {
        $this->tenantId = null;
        $this->correlationId = null;
    }
}
