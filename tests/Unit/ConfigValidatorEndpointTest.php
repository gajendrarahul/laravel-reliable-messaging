<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigValidatorEndpointTest extends TestCase
{
    public function test_the_default_endpoint_settings_are_valid(): void
    {
        $settings = (new ConfigValidator)->validate($this->config());

        self::assertSame([443], $settings->allowedPorts);
        self::assertSame(60, $settings->leaseSeconds);
        self::assertSame(12, $settings->maxAttempts);
    }

    /**
     * @return array<string, array{string, string, mixed}>
     */
    public static function invalid(): array
    {
        return [
            'lease shorter than a request' => ['delivery', 'lease_seconds', 49],
            'too many attempts' => ['retry', 'max_attempts', 51],
            'no ports' => ['security', 'allowed_ports', []],
            'port as text' => ['security', 'allowed_ports', ['443']],
        ];
    }

    #[DataProvider('invalid')]
    public function test_a_bad_value_names_its_key(string $section, string $key, mixed $value): void
    {
        $config = $this->config();
        self::assertIsArray($config[$section]);
        $config[$section][$key] = $value;

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage("{$section}.{$key}");

        (new ConfigValidator)->validate($config);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function config(): array
    {
        $config = require dirname(__DIR__, 2).'/config/reliable-messaging.php';
        self::assertIsArray($config);

        return $config;
    }
}
