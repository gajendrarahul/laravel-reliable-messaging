<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\AttemptView;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * The attempt history. It is only ever added to.
 *
 * @internal
 */
interface AttemptRepository extends TenantAwareRepository
{
    /**
     * Adds the row in the caller's transaction, after the delivery has been
     * updated. A second row for the same attempt number is a unique violation.
     */
    public function record(TenantContext $tenant, AttemptRecord $attempt): void;

    /**
     * @return list<AttemptView> every attempt of the delivery, in order
     */
    public function history(TenantContext $tenant, DeliveryId $delivery): array;
}
