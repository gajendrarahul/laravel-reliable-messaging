<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Tenancy;

/**
 * The tenant and the connection used for ALL LRM statements for that tenant.
 * Passed explicitly; LRM holds no "current tenant" (docs/tenancy/tenant-context.md).
 */
final readonly class TenantContext
{
    public const DEFAULT_TENANT = 'default';

    private const ID_PATTERN = '/\A[A-Za-z0-9._:-]{1,64}\z/';

    public function __construct(
        public string $tenantId,
        public string $connectionName,
    ) {
        if (preg_match(self::ID_PATTERN, $tenantId) !== 1) {
            // The rejected value is not echoed: it may carry log-injection bytes.
            throw new \InvalidArgumentException('A tenant id must be 1 to 64 characters from A-Z a-z 0-9 . _ : -');
        }

        if ($connectionName === '') {
            throw new \InvalidArgumentException('A tenant context needs a database connection name.');
        }
    }
}
