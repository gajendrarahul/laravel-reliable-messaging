<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The address ranges an operator may set stop the boot when they are wrong or dangerous. */
final class ConfigValidatorSecurityTest extends TestCase
{
    public function test_the_default_ranges_are_empty(): void
    {
        $settings = (new ConfigValidator)->validate($this->config([]));

        self::assertSame([[], []], [$settings->allowedCidrs, $settings->extraBlockedCidrs]);
    }

    public function test_valid_ranges_are_accepted(): void
    {
        $settings = (new ConfigValidator)->validate($this->config([
            'allowed_cidrs' => ['10.20.0.0/16', 'fd12:3456::/32', '192.168.7.7'],
            'extra_blocked_cidrs' => ['93.184.216.0/24'],
        ]));

        self::assertSame(['10.20.0.0/16', 'fd12:3456::/32', '192.168.7.7'], $settings->allowedCidrs);
        self::assertSame(['93.184.216.0/24'], $settings->extraBlockedCidrs);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalid(): array
    {
        return [
            'not a list' => ['allowed_cidrs', '10.0.0.0/8'],
            'a map' => ['allowed_cidrs', ['internal' => '10.0.0.0/8']],
            'a number' => ['allowed_cidrs', [10]],
            'a name' => ['allowed_cidrs', ['internal.example.com']],
            'a bad length' => ['allowed_cidrs', ['10.0.0.0/33']],
            'a short address' => ['extra_blocked_cidrs', ['10/8']],
            'the metadata address' => ['allowed_cidrs', ['169.254.169.254/32']],
            'a range around the metadata address' => ['allowed_cidrs', ['169.254.0.0/16']],
            'everything' => ['allowed_cidrs', ['0.0.0.0/0']],
            'the IPv6 metadata address' => ['allowed_cidrs', ['fd00:ec2::254']],
            'a bad blocked range' => ['extra_blocked_cidrs', ['nonsense']],
            'null' => ['extra_blocked_cidrs', null],
        ];
    }

    #[DataProvider('invalid')]
    public function test_a_bad_range_stops_the_boot_and_names_its_key(string $key, mixed $value): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage("security.{$key}");

        (new ConfigValidator)->validate($this->config([$key => $value]));
    }

    /**
     * @param  array<string, mixed>  $security
     * @return array<array-key, mixed>
     */
    private function config(array $security): array
    {
        $config = require dirname(__DIR__, 2).'/config/reliable-messaging.php';
        self::assertIsArray($config);
        self::assertIsArray($config['security']);
        $config['security'] = $security + $config['security'];

        return $config;
    }
}
