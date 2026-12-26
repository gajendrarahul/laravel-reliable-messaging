<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shipped config must equal docs/architecture/architecture-overview.md section 7
 * and expose every top-level key listed in docs/api/public-api.md.
 */
final class ConfigDefaultsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        /** @var array<string, mixed> $config */
        $config = require ReliableMessagingServiceProvider::configPath();

        return $config;
    }

    /**
     * Section 7 of the architecture overview, verbatim.
     *
     * @return iterable<string, array{string, mixed}>
     */
    public static function documentedDefaults(): iterable
    {
        $defaults = [
            'retry.initial_delay_seconds' => 5,
            'retry.multiplier' => 2,
            'retry.max_delay_seconds' => 3600,
            'retry.max_attempts' => 12,
            'retry.retry_after_max_seconds' => 3600,
            'http.timeout_seconds' => 15,
            'http.connect_timeout_seconds' => 5,
            'delivery.lease_seconds' => 60,
            'delivery.lease_safety_margin' => 30,
            'delivery.batch_size' => 10,
            'delivery.poll_min_sleep_ms' => 250,
            'delivery.poll_max_sleep_ms' => 5000,
            'delivery.recovery_interval_seconds' => 30,
            'delivery.endpoint_disabled_defer_seconds' => 300,
            'delivery.max_deferral_seconds' => 604800,
            'outbox.max_payload_bytes' => 262144,
            'http.max_response_bytes' => 65536,
            'http.response_excerpt_bytes' => 2048,
            'circuit_breaker.failure_threshold' => 5,
            'circuit_breaker.open_seconds' => 60,
            'circuit_breaker.max_open_seconds' => 900,
            'security.signature_tolerance_seconds' => 300,
            'security.secret_rotation_overlap_seconds' => 86400,
            'security.allowed_ports' => [443],
            'inbox.max_body_bytes' => 1048576,
            'inbox.lease_seconds' => 300,
            'retention.delivered_days' => 7,
            'retention.inbox_processed_days' => 30,
        ];

        foreach ($defaults as $key => $value) {
            yield $key => [$key, $value];
        }
    }

    #[DataProvider('documentedDefaults')]
    public function test_documented_default(string $key, mixed $expected): void
    {
        self::assertSame($expected, self::get(self::config(), $key), $key);
    }

    public function test_probe_lease_defaults_to_the_delivery_lease(): void
    {
        // Section 7: circuit_breaker.probe_lease_seconds = delivery.lease_seconds (null means "inherit").
        self::assertNull(self::get(self::config(), 'circuit_breaker.probe_lease_seconds'));
    }

    public function test_lease_covers_the_http_timeouts_plus_the_safety_margin(): void
    {
        $config = self::config();

        self::assertGreaterThanOrEqual(
            self::int($config, 'http.connect_timeout_seconds')
                + self::int($config, 'http.timeout_seconds')
                + self::int($config, 'delivery.lease_safety_margin'),
            self::int($config, 'delivery.lease_seconds'),
        );
    }

    public function test_dead_letters_have_no_automatic_retention(): void
    {
        $retention = self::get(self::config(), 'retention');

        self::assertIsArray($retention);
        self::assertArrayNotHasKey('dead_letters', $retention);
        self::assertArrayNotHasKey('dead_lettered_days', $retention);
    }

    public function test_top_level_sections_match_the_public_api(): void
    {
        self::assertSame(
            ['producer', 'database', 'tenancy', 'outbox', 'delivery', 'http', 'retry', 'circuit_breaker', 'security', 'inbox', 'retention', 'redis', 'observability'],
            array_keys(self::config()),
        );
    }

    public function test_secure_defaults(): void
    {
        $config = self::config();

        self::assertFalse(self::get($config, 'security.allow_insecure_http'));
        self::assertFalse(self::get($config, 'security.include_tenant_id_in_envelope'));
        self::assertFalse(self::get($config, 'redis.enabled'));
        self::assertFalse(self::get($config, 'observability.trust_incoming_correlation'));
        self::assertSame('single', self::get($config, 'tenancy.mode'));
        self::assertSame('dead_letter', self::get($config, 'inbox.unhandled_event_policy'));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function get(array $config, string $path): mixed
    {
        $value = $config;
        foreach (explode('.', $path) as $segment) {
            self::assertIsArray($value, $path);
            self::assertArrayHasKey($segment, $value, $path);
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function int(array $config, string $path): int
    {
        $value = self::get($config, $path);
        self::assertIsInt($value, $path);

        return $value;
    }
}
