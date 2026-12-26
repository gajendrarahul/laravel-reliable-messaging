<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use PHPUnit\Framework\TestCase;

final class PackageDiscoveryTest extends TestCase
{
    public function test_composer_registers_the_provider_for_package_discovery(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($composer);
        self::assertSame('gajendrarahul/laravel-reliable-messaging', $composer['name'] ?? null);
        self::assertIsArray($composer['extra'] ?? null);
        self::assertSame(
            ['providers' => [ReliableMessagingServiceProvider::class]],
            $composer['extra']['laravel'] ?? null,
        );
    }

    public function test_production_dependencies_are_limited_to_the_allowed_list(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($composer);
        self::assertIsArray($composer['require'] ?? null);

        // docs/architecture/dependency-rules.md, "Enforcement" item 4. New entries need an ADR.
        // Platform requirements (ext-*) are not packages; the compatibility matrix lists them.
        $allowed = ['php', 'guzzlehttp/guzzle', 'guzzlehttp/psr7', 'psr/http-message', 'psr/log', 'ramsey/uuid', 'illuminate/console', 'illuminate/contracts', 'illuminate/database', 'illuminate/http', 'illuminate/support'];
        $packages = array_filter(array_keys($composer['require']), static fn (string $name): bool => ! str_starts_with($name, 'ext-'));

        self::assertSame([], array_values(array_diff($packages, $allowed)));
    }
}
