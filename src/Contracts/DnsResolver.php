<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\DnsResolutionFailed;

/**
 * @internal
 */
interface DnsResolver
{
    /**
     * @return list<string> every A and AAAA address; empty when the name does not exist
     *
     * @throws DnsResolutionFailed no answer could be obtained
     */
    public function resolve(string $host): array;
}
