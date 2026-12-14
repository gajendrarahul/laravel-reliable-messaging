<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Status\DatabaseStatus;
use Gajendrarahul\ReliableMessaging\Domain\Status\StatusRequest;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Read-only counts for `outbox:status`.
 *
 * @internal
 */
interface StatusReader extends TenantAwareRepository
{
    /**
     * @param  list<string>|null  $tenants  null means every tenant in the database
     *
     * @throws \InvalidArgumentException when the endpoint in the request does not exist
     */
    public function read(TenantContext $scope, ?array $tenants, StatusRequest $request): DatabaseStatus;
}
