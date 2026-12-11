<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface DeliveryRepository extends TenantAwareRepository
{
    /**
     * Inserts the deliveries as pending and due now, in the caller's transaction.
     *
     * @param  list<PlannedDelivery>  $plan
     */
    public function insertPlanned(TenantContext $tenant, MessageId $message, array $plan): void;

    /**
     * Cancels the endpoint's pending deliveries. Those already being sent are
     * left to finish. Must run inside a transaction.
     *
     * @return list<CancelledDelivery>
     */
    public function cancelPendingForEndpoint(TenantContext $tenant, EndpointId $endpoint): array;
}
