<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\Subscription;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\StoredSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Every method sees only the given tenant's endpoints. Writes run in the
 * caller's transaction and raise config_version.
 *
 * @internal
 */
interface EndpointRepository extends TenantAwareRepository
{
    /**
     * Inserts the endpoint together with its circuit breaker row.
     *
     * @throws InvalidEndpointConfiguration the name is taken
     */
    public function insert(TenantContext $tenant, EndpointId $id, EndpointDefinition $endpoint, string $encryptedSecret): void;

    public function find(TenantContext $tenant, EndpointId $id): ?EndpointView;

    /** The current signing secret, read at the moment it is needed. */
    public function signingSecret(TenantContext $tenant, EndpointId $id): ?StoredSecret;

    /** find() that also locks the row until the transaction ends. */
    public function lock(TenantContext $tenant, EndpointId $id): ?EndpointView;

    /**
     * @return list<EndpointView> ordered by name
     */
    public function all(TenantContext $tenant, bool $includeArchived): array;

    /**
     * @return list<Subscription> every endpoint that is not archived, enabled or not
     */
    public function subscriptions(TenantContext $tenant): array;

    /**
     * @throws InvalidEndpointConfiguration the name is taken
     */
    public function update(TenantContext $tenant, EndpointId $id, EndpointDefinition $endpoint): void;

    /** Keeps the old secret as "previous" for $overlapSeconds. */
    public function replaceSecret(TenantContext $tenant, EndpointId $id, string $encryptedSecret, int $overlapSeconds): void;

    public function archive(TenantContext $tenant, EndpointId $id): void;
}
