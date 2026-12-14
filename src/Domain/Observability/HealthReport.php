<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

final readonly class HealthReport
{
    /**
     * @param  array<string, TenantHealth>  $tenants
     */
    public function __construct(
        public \DateTimeImmutable $checkedAt,
        public array $tenants,
    ) {}

    public function status(): HealthStatus
    {
        return HealthStatus::worst(array_map(static fn (TenantHealth $tenant): HealthStatus => $tenant->status(), array_values($this->tenants)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $tenants = [];

        foreach ($this->tenants as $id => $tenant) {
            $tenants[$id] = [
                'status' => $tenant->status()->value,
                'checks' => array_map(static fn (CheckResult $check): array => $check->toArray(), $tenant->checks),
            ];
        }

        return [
            'status' => $this->status()->value,
            'checked_at' => $this->checkedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'tenants' => $tenants,
        ];
    }
}
