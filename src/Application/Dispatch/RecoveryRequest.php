<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

final readonly class RecoveryRequest
{
    /**
     * @param  int  $limit  the most expired deliveries to handle in this run
     * @param  list<string>|null  $tenants  null means every tenant on the connection
     * @param  list<string>  $excludeTenants
     * @param  string|null  $workerId  the worker running it, or null for the command
     * @param  string|null  $actor  set for a manual run; each recovered delivery is then audited
     */
    public function __construct(
        public int $limit,
        public ?array $tenants = null,
        public array $excludeTenants = [],
        public ?string $workerId = null,
        public ?string $actor = null,
        public bool $dryRun = false,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException('A recovery limit must be at least 1.');
        }
    }
}
