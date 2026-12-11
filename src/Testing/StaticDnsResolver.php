<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\DnsResolutionFailed;

/**
 * Answers from a list instead of asking a name server, so tests can use made-up
 * host names. Every name not listed gets the default answer, a public address.
 *
 * Bind it yourself: $this->app->instance(DnsResolver::class, new StaticDnsResolver);
 */
final class StaticDnsResolver implements DnsResolver
{
    /** @var array<string, list<string>|null> */
    private array $hosts = [];

    /**
     * @param  list<string>  $default
     */
    public function __construct(
        private readonly array $default = ['93.184.216.34'],
    ) {}

    /** An empty list means the name does not exist. */
    public function answer(string $host, string ...$addresses): self
    {
        $this->hosts[$host] = array_values($addresses);

        return $this;
    }

    /** The name server does not answer for this name. */
    public function fail(string $host): self
    {
        $this->hosts[$host] = null;

        return $this;
    }

    public function resolve(string $host): array
    {
        if (! array_key_exists($host, $this->hosts)) {
            return $this->default;
        }

        return $this->hosts[$host] ?? throw new DnsResolutionFailed;
    }
}
