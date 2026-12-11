<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Architecture;

use Gajendrarahul\ReliableMessaging\Tests\Architecture\Support\ImportScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source-level layer assertions (docs/architecture/dependency-rules.md,
 * "Enforcement" item 3). deptrac checks the same rules on the dependency graph.
 */
final class LayerTest extends TestCase
{
    private const PACKAGE = 'Gajendrarahul\\ReliableMessaging\\';

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function layers(): array
    {
        $external = ['Illuminate\\', 'GuzzleHttp\\', 'Psr\\Http\\', 'PDO', 'Redis', 'Predis\\', 'Symfony\\'];

        return [
            'Domain depends on nothing external or outer' => [
                'Domain',
                [...$external, 'Psr\\', self::PACKAGE.'Contracts\\', self::PACKAGE.'Events\\', self::PACKAGE.'Application\\', self::PACKAGE.'Infrastructure\\', self::PACKAGE.'Laravel\\', self::PACKAGE.'Testing\\'],
            ],
            'Contracts depend on Domain only' => [
                'Contracts',
                [...$external, self::PACKAGE.'Application\\', self::PACKAGE.'Infrastructure\\', self::PACKAGE.'Laravel\\', self::PACKAGE.'Testing\\'],
            ],
            'Events depend on Domain only' => [
                'Events',
                [...$external, self::PACKAGE.'Application\\', self::PACKAGE.'Infrastructure\\', self::PACKAGE.'Laravel\\', self::PACKAGE.'Testing\\'],
            ],
            'Application depends on contracts, not frameworks' => [
                'Application',
                [...$external, self::PACKAGE.'Infrastructure\\', self::PACKAGE.'Laravel\\', self::PACKAGE.'Testing\\'],
            ],
            'Infrastructure does not reach into Application or Integration' => [
                'Infrastructure',
                [self::PACKAGE.'Application\\', self::PACKAGE.'Laravel\\', self::PACKAGE.'Testing\\'],
            ],
        ];
    }

    /**
     * @param  list<string>  $forbidden
     */
    #[DataProvider('layers')]
    public function test_layer_has_no_forbidden_dependencies(string $layer, array $forbidden): void
    {
        $directory = dirname(__DIR__, 2).'/src/'.$layer;

        self::assertDirectoryExists($directory);
        self::assertSame([], ImportScanner::violations($directory, $forbidden));
    }

    public function test_package_code_never_uses_eloquent_models(): void
    {
        self::assertSame([], ImportScanner::violations(dirname(__DIR__, 2).'/src', ['Illuminate\\Database\\Eloquent\\']));
    }
}
