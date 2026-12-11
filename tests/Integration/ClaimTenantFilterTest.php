<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClaimTenantFilterTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_pinned_worker_claims_only_its_tenants(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        foreach (['a', 'b', 'c'] as $tenant) {
            $this->pending($db, 2, ['tenant_id' => $tenant]);
        }

        self::assertSame(['a', 'a', 'c', 'c'], $this->tenantsOf($this->claim(10, tenants: ['a', 'c'])->deliveries));
        self::assertSame(['b', 'b'], $this->tenantsOf($this->claim()->deliveries));
    }

    #[DataProvider('engines')]
    public function test_excluded_tenants_are_left_alone(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        foreach (['a', 'b', 'c'] as $tenant) {
            $this->pending($db, 1, ['tenant_id' => $tenant]);
        }

        self::assertSame(['b', 'c'], $this->tenantsOf($this->claim(10, exclude: ['a'])->deliveries));
        self::assertSame(1, $db->table('outbox_deliveries')->where('status', 'pending')->count());
    }

    /**
     * @param  list<LeasedDelivery>  $deliveries
     * @return list<string>
     */
    private function tenantsOf(array $deliveries): array
    {
        $tenants = array_map(static fn (LeasedDelivery $delivery): string => $delivery->tenantId, $deliveries);
        sort($tenants);

        return $tenants;
    }
}
