<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Supplies the secrets of an inbound source. The default reads them from the
 * configuration; bind your own to keep one secret per tenant.
 */
interface InboundSecretProvider
{
    public function secretsFor(SourceDefinition $source, TenantContext $tenant): InboundSecrets;
}
