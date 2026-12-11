<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

final class RecordingTenantManager implements TenantDatabaseManager
{
    /** @var list<string> */
    public array $calls = [];

    public ?\Throwable $failOnActivate = null;

    public ?\Throwable $failOnDeactivate = null;

    /**
     * @param  list<string>  $tenants
     */
    public function __construct(private readonly array $tenants = []) {}

    public function tenants(): iterable
    {
        return $this->tenants;
    }

    public function activate(TenantContext $tenant): void
    {
        $this->calls[] = 'activate '.$tenant->tenantId;

        if ($this->failOnActivate !== null) {
            throw $this->failOnActivate;
        }
    }

    public function deactivate(TenantContext $tenant): void
    {
        $this->calls[] = 'deactivate '.$tenant->tenantId;

        if ($this->failOnDeactivate !== null) {
            throw $this->failOnDeactivate;
        }
    }

    public function migrate(TenantContext $tenant): void {}

    public function expectedDatabaseName(TenantContext $tenant): ?string
    {
        return null;
    }
}
