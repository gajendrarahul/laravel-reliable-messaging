<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigValidatorCircuitTest extends TestCase
{
    public function test_the_defaults_are_valid_and_the_probe_may_take_as_long_as_a_delivery(): void
    {
        $config = $this->config();
        $settings = (new ConfigValidator)->validate($config);

        self::assertTrue($settings->circuit->enabled);
        self::assertSame([5, 60, 900], [$settings->circuit->failureThreshold, $settings->circuit->openSeconds, $settings->circuit->maxOpenSeconds]);
        self::assertSame($settings->leaseSeconds, $settings->circuit->probeLeaseSeconds);
    }

    public function test_a_probe_lease_can_be_set(): void
    {
        $config = $this->config();
        self::assertIsArray($config['circuit_breaker']);
        $config['circuit_breaker']['probe_lease_seconds'] = 45;

        self::assertSame(45, (new ConfigValidator)->validate($config)->circuit->probeLeaseSeconds);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalid(): array
    {
        return [
            'no threshold' => ['failure_threshold', 0],
            'a threshold that is not a number' => ['failure_threshold', '5'],
            'no cooldown' => ['open_seconds', 0],
            'a cap below the first cooldown' => ['max_open_seconds', 30],
            'a cooldown of years' => ['open_seconds', 99999999999],
            'a probe lease of zero' => ['probe_lease_seconds', 0],
            'a switch that is not true or false' => ['enabled', 'yes'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_a_bad_value_names_its_key(string $key, mixed $value): void
    {
        $config = $this->config();
        self::assertIsArray($config['circuit_breaker']);
        $config['circuit_breaker'][$key] = $value;

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage("circuit_breaker.{$key}");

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
