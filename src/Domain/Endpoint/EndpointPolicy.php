<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\SubscriptionMatcher;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration as Invalid;

/**
 * The rules an endpoint must meet to be saved.
 *
 * The URL checks give early feedback; they are not the protection against
 * requests to internal addresses. That happens when a request is sent
 * (the destination guard, docs/security/ssrf-protection.md).
 */
final readonly class EndpointPolicy
{
    public const MAX_EVENT_TYPES = 100;

    /**
     * @param  list<int>  $allowedPorts
     */
    public function __construct(
        private bool $allowInsecureHttp,
        private array $allowedPorts,
        private int $defaultTimeoutSeconds,
        private int $defaultConnectTimeoutSeconds,
        private int $leaseSeconds,
        private int $leaseSafetyMargin,
    ) {}

    /**
     * @throws Invalid
     */
    public function validate(EndpointDefinition $endpoint): void
    {
        $this->name($endpoint->name);
        $this->url($endpoint->url, $endpoint->allowInsecureHttp);
        $this->eventTypes($endpoint->eventTypes);
        $this->range('timeoutSeconds', $endpoint->timeoutSeconds, 60);
        $this->range('connectTimeoutSeconds', $endpoint->connectTimeoutSeconds, 30);
        $this->range('maxAttempts', $endpoint->maxAttempts, 50);

        // A request must always finish before its lease runs out, or two workers could send it.
        $needed = ($endpoint->timeoutSeconds ?? $this->defaultTimeoutSeconds)
            + ($endpoint->connectTimeoutSeconds ?? $this->defaultConnectTimeoutSeconds)
            + $this->leaseSafetyMargin;

        if ($needed > $this->leaseSeconds) {
            throw Invalid::field('timeoutSeconds', sprintf(
                'both timeouts plus delivery.lease_safety_margin come to %d seconds, more than delivery.lease_seconds (%d).',
                $needed,
                $this->leaseSeconds,
            ));
        }
    }

    private function name(string $name): void
    {
        if (trim($name) === '' || ! mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0") || mb_strlen($name, 'UTF-8') > 150) {
            throw Invalid::field('name', 'use 1 to 150 characters.');
        }
    }

    private function url(string $url, bool $endpointAllowsHttp): void
    {
        // Visible ASCII only. Spaces, control characters and backslashes are
        // read differently by different URL parsers.
        if (strlen($url) > 2048 || preg_match('/\A[\x21-\x7e]+\z/', $url) !== 1 || str_contains($url, '\\')) {
            throw Invalid::field('url', 'use at most 2048 visible ASCII characters; write international host names in punycode.');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw Invalid::field('url', 'must be an absolute URL such as https://example.com/hooks.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw Invalid::field('url', 'must not contain a user name or password.');
        }

        if (str_contains($url, '#')) {
            throw Invalid::field('url', 'must not contain a fragment.');
        }

        $scheme = strtolower($parts['scheme']);
        $insecure = $this->allowInsecureHttp && $endpointAllowsHttp;

        if ($scheme !== 'https' && ! ($scheme === 'http' && $insecure)) {
            throw Invalid::field('url', 'must use https. Plain http needs security.allow_insecure_http and the endpoint\'s own flag.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $allowed = $insecure ? [...$this->allowedPorts, 80] : $this->allowedPorts;

        if (! in_array($port, $allowed, true)) {
            throw Invalid::field('url', 'uses a port that is not in security.allowed_ports.');
        }

        // Resolving the host and refusing internal addresses (steps 4 and 5 of
        // docs/security/ssrf-protection.md) needs DNS, so EndpointManager does it, before its transaction.
    }

    /**
     * @param  array<array-key, mixed>  $eventTypes
     */
    private function eventTypes(array $eventTypes): void
    {
        if ($eventTypes === [] || count($eventTypes) > self::MAX_EVENT_TYPES) {
            throw Invalid::field('eventTypes', 'list 1 to '.self::MAX_EVENT_TYPES.' patterns.');
        }

        foreach ($eventTypes as $pattern) {
            if (! is_string($pattern) || ! SubscriptionMatcher::isValidPattern($pattern)) {
                throw Invalid::field('eventTypes', 'each pattern is an event type, a prefix such as "order.*", or "*".');
            }
        }
    }

    private function range(string $field, ?int $value, int $maximum): void
    {
        if ($value !== null && ($value < 1 || $value > $maximum)) {
            throw Invalid::field($field, "must be between 1 and {$maximum}, or null.");
        }
    }
}
