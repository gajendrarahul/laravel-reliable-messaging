<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Status;

use Gajendrarahul\ReliableMessaging\Domain\Status\TenantStatus;

final readonly class StatusReport
{
    /**
     * @param  array<string, TenantStatus>  $tenants
     * @param  array<string, string>  $failed  tenant => error class
     * @param  array<string, int>|null  $estimatedFinished  summed over the databases
     */
    public function __construct(
        public array $tenants,
        public array $failed,
        public ?array $estimatedFinished,
    ) {}
}
