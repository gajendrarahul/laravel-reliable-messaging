<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Status;

/** What one database says about its tenants. */
final readonly class DatabaseStatus
{
    /**
     * @param  array<string, TenantStatus>  $tenants
     * @param  array<string, int>|null  $estimatedFinished  rows in finished states, for the whole database, from the server's own estimate; null when counted exactly
     */
    public function __construct(
        public array $tenants,
        public ?array $estimatedFinished = null,
    ) {}
}
