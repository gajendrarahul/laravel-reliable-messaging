<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointChanges;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EndpointDefinitionValidationTest extends TestCase
{
    public function test_a_plain_https_endpoint_is_accepted(): void
    {
        $this->policy()->validate($this->definition());
        // 25 + 5 + 30 is exactly the lease.
        $this->policy()->validate($this->definition(timeout: 25));
        $this->policy()->validate($this->definition(url: 'https://example.test:443/a?b=c'));

        $this->expectNotToPerformAssertions();
    }

    public function test_plain_http_needs_both_the_global_and_the_endpoint_flag(): void
    {
        $endpoint = $this->definition(url: 'http://example.test/hook', http: true);

        $this->policy(allowHttp: true)->validate($endpoint);

        $this->expectException(InvalidEndpointConfiguration::class);
        $this->policy(allowHttp: false)->validate($endpoint);
    }

    /**
     * @return array<string, array{string, EndpointDefinition}>
     */
    public static function invalid(): array
    {
        $url = static fn (string $url): array => ['url', new EndpointDefinition('name', $url, ['*'])];

        return [
            'empty name' => ['name', new EndpointDefinition('  ', 'https://example.test', ['*'])],
            'long name' => ['name', new EndpointDefinition(str_repeat('a', 151), 'https://example.test', ['*'])],
            'relative url' => $url('/hook'),
            'no host' => $url('https:///hook'),
            'http' => $url('http://example.test'),
            'other scheme' => $url('ftp://example.test'),
            'credentials' => $url('https://user:pass@example.test'),
            'fragment' => $url('https://example.test/hook#part'),
            'empty fragment' => $url('https://example.test/hook#'),
            'space' => $url('https://example.test/a b'),
            'newline' => $url("https://example.test/\nHost: other"),
            'backslash' => $url('https://example.test\\@other.test'),
            'non-ASCII host' => $url('https://exämple.test'),
            'closed port' => $url('https://example.test:8443'),
            'long url' => $url('https://example.test/'.str_repeat('a', 2048)),
            'no event types' => ['eventTypes', new EndpointDefinition('name', 'https://example.test', [])],
            'bad pattern' => ['eventTypes', new EndpointDefinition('name', 'https://example.test', ['order*'])],
            '101 patterns' => ['eventTypes', new EndpointDefinition('name', 'https://example.test', array_fill(0, 101, '*'))],
            'zero timeout' => ['timeoutSeconds', new EndpointDefinition('name', 'https://example.test', ['*'], timeoutSeconds: 0)],
            'long connect timeout' => ['connectTimeoutSeconds', new EndpointDefinition('name', 'https://example.test', ['*'], connectTimeoutSeconds: 31)],
            'too many attempts' => ['maxAttempts', new EndpointDefinition('name', 'https://example.test', ['*'], maxAttempts: 51)],
            'timeout beyond the lease' => ['timeoutSeconds', new EndpointDefinition('name', 'https://example.test', ['*'], timeoutSeconds: 26)],
        ];
    }

    #[DataProvider('invalid')]
    public function test_an_invalid_field_is_named(string $field, EndpointDefinition $endpoint): void
    {
        try {
            $this->policy()->validate($endpoint);
            self::fail('Expected InvalidEndpointConfiguration.');
        } catch (InvalidEndpointConfiguration $e) {
            self::assertSame($field, $e->field);
        }
    }

    public function test_changes_replace_only_what_they_name(): void
    {
        $current = new EndpointDefinition('name', 'https://example.test', ['*'], timeoutSeconds: 10, maxAttempts: 3);
        $changes = EndpointChanges::none()->withUrl('https://other.test')->withTimeoutSeconds(null);

        $updated = $changes->applyTo($current);

        self::assertSame(['url', 'timeoutSeconds'], $changes->fields());
        self::assertSame('https://other.test', $updated->url);
        self::assertNull($updated->timeoutSeconds);
        self::assertSame(3, $updated->maxAttempts);
        self::assertSame('name', $updated->name);
    }

    private function definition(string $url = 'https://example.test/hook', ?int $timeout = null, bool $http = false): EndpointDefinition
    {
        return new EndpointDefinition('erp', $url, ['order.*', 'invoice.paid'], timeoutSeconds: $timeout, allowInsecureHttp: $http);
    }

    private function policy(bool $allowHttp = false): EndpointPolicy
    {
        return new EndpointPolicy($allowHttp, [443], 15, 5, 60, 30);
    }
}
