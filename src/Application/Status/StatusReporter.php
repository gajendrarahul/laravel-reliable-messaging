<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Status;

use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Contracts\StatusReader;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Status\StatusRequest;
use Gajendrarahul\ReliableMessaging\Domain\Status\TenantStatus;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Collects the status of every database the command covers. */
final class StatusReporter
{
    public function __construct(
        private readonly DatabaseScopes $scopes,
        private readonly StatusReader $reader,
    ) {}

    /**
     * @param  list<string>|null  $tenants  null means every tenant
     *
     * @throws \InvalidArgumentException when the requested endpoint does not exist
     * @throws UnsupportedDatabase
     */
    public function report(?array $tenants, StatusRequest $request): StatusReport
    {
        /** @var array<string, TenantStatus> $found */
        $found = [];
        /** @var array<string, int>|null $estimates */
        $estimates = null;

        $failed = $this->scopes->each($tenants, function (TenantContext $scope, ?array $rows) use (&$found, &$estimates, $request): void {
            $status = $this->reader->read($scope, $rows, $request);
            $found += $status->tenants;

            foreach ($status->estimatedFinished ?? [] as $table => $count) {
                $estimates ??= [];
                $estimates[$table] = ($estimates[$table] ?? 0) + $count;
            }
        });

        ksort($found);

        return new StatusReport($found, $failed, $estimates);
    }
}
