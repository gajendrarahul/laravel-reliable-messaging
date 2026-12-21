<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The last value each limit accepts and the first it refuses. */
final class EndpointPolicyBoundariesTest extends TestCase
{
    /**
     * @return array<string, array{string, EndpointDefinition}>
     */
    public static function accepted(): array
    {
        $base = static fn (array $with = []): EndpointDefinition => new EndpointDefinition(...($with + ['name' => 'erp', 'url' => 'https://example.test/hook', 'eventTypes' => ['*']]));

        return [
            'timeout of 1' => ['timeout', $base(['timeoutSeconds' => 1])],
            'timeout of 60' => ['timeout', $base(['timeoutSeconds' => 60])],
            'connect timeout of 1' => ['connect', $base(['connectTimeoutSeconds' => 1])],
            'connect timeout of 30' => ['connect', $base(['connectTimeoutSeconds' => 30])],
            'one attempt' => ['attempts', $base(['maxAttempts' => 1])],
            '50 attempts' => ['attempts', $base(['maxAttempts' => 50])],
            '100 event types' => ['types', $base(['eventTypes' => array_fill(0, 100, '*')])],
            'a name of 150' => ['name', $base(['name' => str_repeat('a', 150)])],
            'a url of 2048' => ['url', $base(['url' => 'https://example.test/'.str_repeat('a', 2048 - 21)])],
            'a capital scheme' => ['url', $base(['url' => 'HTTPS://example.test/hook'])],
        ];
    }

    #[DataProvider('accepted')]
    public function test_the_last_value_that_fits_is_accepted(string $what, EndpointDefinition $endpoint): void
    {
        $this->policy(lease: 200)->validate($endpoint);

        $this->expectNotToPerformAssertions();
    }

    /**
     * @return array<string, array{string, EndpointDefinition}>
     */
    public static function refused(): array
    {
        $base = static fn (array $with = []): EndpointDefinition => new EndpointDefinition(...($with + ['name' => 'erp', 'url' => 'https://example.test/hook', 'eventTypes' => ['*']]));

        return [
            'timeout of 61' => ['timeoutSeconds', $base(['timeoutSeconds' => 61])],
            'connect timeout of 31' => ['connectTimeoutSeconds', $base(['connectTimeoutSeconds' => 31])],
            'zero attempts' => ['maxAttempts', $base(['maxAttempts' => 0])],
            '51 attempts' => ['maxAttempts', $base(['maxAttempts' => 51])],
            'a negative timeout' => ['timeoutSeconds', $base(['timeoutSeconds' => -1])],
            'a name with a null byte' => ['name', $base(['name' => "er\0p"])],
            'a name that is not utf-8' => ['name', $base(['name' => "er\xFFp"])],
            'a name of 151' => ['name', $base(['name' => str_repeat('a', 151)])],
            'a url of 2049' => ['url', $base(['url' => 'https://example.test/'.str_repeat('a', 2049 - 21)])],
            'a user name only' => ['url', $base(['url' => 'https://user@example.test/hook'])],
            'a password only' => ['url', $base(['url' => 'https://:secret@example.test/hook'])],
            'port 80 over https' => ['url', $base(['url' => 'https://example.test:80/hook'])],
        ];
    }

    #[DataProvider('refused')]
    public function test_the_first_value_over_the_limit_is_refused_and_named(string $field, EndpointDefinition $endpoint): void
    {
        try {
            $this->policy(lease: 200)->validate($endpoint);
            self::fail('Expected InvalidEndpointConfiguration.');
        } catch (InvalidEndpointConfiguration $e) {
            self::assertSame($field, $e->field);
        }
    }

    public function test_plain_http_may_use_port_80_only_when_it_is_allowed_at_all(): void
    {
        $http = new EndpointDefinition('erp', 'http://example.test:80/hook', ['*'], allowInsecureHttp: true);
        $this->policy(allowHttp: true, lease: 200)->validate($http);

        $this->expectException(InvalidEndpointConfiguration::class);
        $this->policy(allowHttp: false, lease: 200)->validate($http);
    }

    public function test_http_needs_the_endpoint_flag_as_well_as_the_global_one(): void
    {
        $this->expectException(InvalidEndpointConfiguration::class);
        $this->policy(allowHttp: true, lease: 200)->validate(new EndpointDefinition('erp', 'http://example.test/hook', ['*'], allowInsecureHttp: false));
    }

    public function test_the_timeouts_that_are_not_set_count_with_their_defaults_against_the_lease(): void
    {
        // 15 (default) + 5 (default) + 30 (margin) = 50 against a lease of 50, then 49.
        $this->policy(lease: 50)->validate(new EndpointDefinition('erp', 'https://example.test', ['*']));

        $this->expectException(InvalidEndpointConfiguration::class);
        $this->policy(lease: 49)->validate(new EndpointDefinition('erp', 'https://example.test', ['*']));
    }

    public function test_a_connect_timeout_set_on_the_endpoint_replaces_the_default_in_the_sum(): void
    {
        // Default connect timeout is 5: with 1 the sum is 15 + 1 + 30 = 46, and fits a lease of 46.
        $this->policy(lease: 46)->validate(new EndpointDefinition('erp', 'https://example.test', ['*'], connectTimeoutSeconds: 1));

        $this->expectException(InvalidEndpointConfiguration::class);
        $this->policy(lease: 46)->validate(new EndpointDefinition('erp', 'https://example.test', ['*'], connectTimeoutSeconds: 2));
    }

    public function test_the_health_thresholds_default_to_what_the_runbook_says(): void
    {
        $thresholds = new HealthThresholds;

        self::assertSame(300, $thresholds->maxBacklogAgeSeconds);
        self::assertSame(0, $thresholds->maxDeadLetters);
        self::assertSame(0, $thresholds->maxOpenCircuits);
        self::assertSame(30, $thresholds->recoveryIntervalSeconds);
        self::assertSame(5, $thresholds->tenantTimeoutSeconds);
        self::assertSame(3600, $thresholds->deferredAfterSeconds);
    }

    private function policy(bool $allowHttp = false, int $lease = 60): EndpointPolicy
    {
        return new EndpointPolicy($allowHttp, [443], 15, 5, $lease, 30);
    }
}
