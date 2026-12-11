<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan;

use Gajendrarahul\ReliableMessaging\PHPStan\Rules\TenantContextFirstParameterRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<TenantContextFirstParameterRule>
 */
final class TenantContextFirstParameterRuleTest extends RuleTestCase
{
    private const NS = 'Gajendrarahul\\ReliableMessaging\\Tests\\Unit\\PHPStan\\Fixture\\Tenancy';

    protected function getRule(): Rule
    {
        return new TenantContextFirstParameterRule(
            markerInterface: self::NS.'\\TenantAwareRepository',
            tenantContextClass: self::NS.'\\TenantContext',
        );
    }

    public function test_it_flags_public_repository_methods_without_tenant_context_first(): void
    {
        $message = static fn (string $method): string => sprintf(
            'Public method %s\%s() of a TenantAwareRepository must take %s\TenantContext as its first parameter.',
            self::NS,
            $method,
            self::NS,
        );

        $this->analyse([__DIR__.'/Fixture/Tenancy/BadRepository.php'], [
            [$message('BadRepository::find'), 9],
        ]);

        $this->analyse([__DIR__.'/Fixture/Tenancy/DbBadRepository.php'], [
            [$message('DbBadRepository::count'), 9],
            [$message('DbBadRepository::find'), 14],
        ]);
    }

    public function test_it_accepts_conforming_repositories_and_ignores_other_classes(): void
    {
        $this->analyse([
            __DIR__.'/Fixture/Tenancy/TenantAwareRepository.php',
            __DIR__.'/Fixture/Tenancy/GoodRepository.php',
            __DIR__.'/Fixture/Tenancy/DbGoodRepository.php',
            __DIR__.'/Fixture/Tenancy/NotARepository.php',
        ], []);
    }
}
