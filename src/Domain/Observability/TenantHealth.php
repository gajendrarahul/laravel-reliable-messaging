<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

final readonly class TenantHealth
{
    /**
     * @param  list<CheckResult>  $checks
     */
    public function __construct(
        public string $tenantId,
        public array $checks,
    ) {}

    public function status(): HealthStatus
    {
        return HealthStatus::worst(array_map(static fn (CheckResult $check): HealthStatus => $check->status, $this->checks));
    }
}
