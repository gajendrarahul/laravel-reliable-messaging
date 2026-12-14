<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\DatabaseFacts;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** A probe that answers what the test says. */
final class FakeHealthProbe implements HealthProbe
{
    public ?\Throwable $pingFails = null;

    public ?DatabaseFacts $facts = null;

    public ?int $oldestPending = null;

    public int $expired = 0;

    public int $dead = 0;

    public ?int $deferredAge = null;

    public int $circuits = 0;

    /** @var list<string> */
    public array $secrets = [];

    /** @var list<string> what was asked, as "method direction" */
    public array $asked = [];

    public function ping(TenantContext $scope, int $timeoutSeconds): void
    {
        if ($this->pingFails !== null) {
            throw $this->pingFails;
        }
    }

    public function facts(TenantContext $scope): DatabaseFacts
    {
        return $this->facts ?? new DatabaseFacts('mysql', '8.4.3', null, true, [], false, [], [], 0.2);
    }

    public function oldestPendingAge(TenantContext $scope, string $direction, ?array $tenants, int $timeoutSeconds): ?int
    {
        $this->asked[] = "oldestPendingAge {$direction}";

        return $this->oldestPending;
    }

    public function expiredLeases(TenantContext $scope, string $direction, ?array $tenants, int $graceSeconds, int $limit, int $timeoutSeconds): int
    {
        $this->asked[] = "expiredLeases {$direction} grace={$graceSeconds}";

        return min($this->expired, $limit);
    }

    public function deadLetters(TenantContext $scope, string $direction, ?array $tenants, int $limit, int $timeoutSeconds): int
    {
        $this->asked[] = "deadLetters {$direction} limit={$limit}";

        return min($this->dead, $limit);
    }

    public function oldestDeferredAge(TenantContext $scope, ?array $tenants, int $timeoutSeconds): ?int
    {
        return $this->deferredAge;
    }

    public function openCircuits(TenantContext $scope, ?array $tenants, int $limit, int $timeoutSeconds): int
    {
        $this->asked[] = "openCircuits limit={$limit}";

        return min($this->circuits, $limit);
    }

    public function sampleSecrets(TenantContext $scope, ?array $tenants, int $count, int $timeoutSeconds): array
    {
        return array_slice($this->secrets, 0, $count);
    }
}
