<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan;

use Gajendrarahul\ReliableMessaging\PHPStan\Rules\ForbiddenSqlOutsideDatabaseLayerRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * The fixtures live under Tests\Unit\PHPStan\Fixture\Sql, which stands in for
 * the package root, so they stay autoloadable without using real package names.
 *
 * @extends RuleTestCase<ForbiddenSqlOutsideDatabaseLayerRule>
 */
final class ForbiddenSqlOutsideDatabaseLayerRuleTest extends RuleTestCase
{
    private const ROOT = 'Gajendrarahul\\ReliableMessaging\\Tests\\Unit\\PHPStan\\Fixture\\Sql';

    private ?ForbiddenSqlOutsideDatabaseLayerRule $rule = null;

    protected function getRule(): Rule
    {
        return $this->rule ?? new ForbiddenSqlOutsideDatabaseLayerRule(
            packageNamespace: self::ROOT,
            allowedNamespace: self::ROOT.'\\Infrastructure\\Database',
            ignoredNamespaces: [],
        );
    }

    public function test_it_flags_engine_specific_sql_outside_the_database_layer(): void
    {
        $message = static fn (string $keyword): string => sprintf(
            'SQL keyword "%s" is only allowed in the %s\Infrastructure\Database namespace.',
            $keyword,
            self::ROOT,
        );
        $tip = 'Move the statement into a dialect or repository class under Infrastructure\Database.';

        $this->analyse([__DIR__.'/Fixture/Sql/Application/SqlInApplication.php'], [
            [$message('FOR UPDATE'), 11, $tip],
            [$message('SKIP LOCKED'), 11, $tip],
            [$message('ON DUPLICATE KEY'), 16, $tip],
            [$message('ON CONFLICT'), 21, $tip],
            [$message('UTC_TIMESTAMP'), 26, $tip],
        ]);
    }

    public function test_it_allows_sql_in_the_database_layer_and_ignores_prose_and_code_outside_the_package(): void
    {
        $this->analyse([
            __DIR__.'/Fixture/Sql/Infrastructure/Database/SqlInDatabaseLayer.php',
            __DIR__.'/Fixture/Sql/Domain/InnocentStrings.php',
            __DIR__.'/Fixture/HostApp/HostCode.php',
        ], []);
    }

    public function test_the_default_configuration_exempts_the_test_namespace(): void
    {
        $this->rule = new ForbiddenSqlOutsideDatabaseLayerRule;

        $this->analyse([__DIR__.'/Fixture/Sql/Application/SqlInApplication.php'], []);
    }
}
