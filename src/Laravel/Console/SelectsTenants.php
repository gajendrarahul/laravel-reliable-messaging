<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel\Console;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;

/**
 * The --tenant and --all-tenants options, and --actor.
 *
 * @internal
 */
trait SelectsTenants
{
    use ReadsOptions;

    /**
     * @return list<string>|null null means every tenant
     */
    private function selectedTenants(TenancyMode $mode): ?array
    {
        $tenants = $this->listOption('tenant');
        $all = (bool) $this->option('all-tenants');

        if ($tenants !== [] && $all) {
            throw new \InvalidArgumentException('Invalid option: use --tenant or --all-tenants, not both.');
        }

        // Nobody should touch every tenant by leaving an option out.
        if ($mode !== TenancyMode::Single && $tenants === [] && ! $all) {
            throw new \InvalidArgumentException("Invalid option: tenancy mode \"{$mode->value}\" needs --tenant or --all-tenants.");
        }

        return $tenants === [] ? null : $tenants;
    }
}
