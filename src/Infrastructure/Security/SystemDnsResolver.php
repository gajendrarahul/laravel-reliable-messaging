<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\DnsResolutionFailed;

/**
 * Asks the name server. It does not read /etc/hosts, so names defined only
 * there do not exist as far as LRM is concerned.
 */
final class SystemDnsResolver implements DnsResolver
{
    public function resolve(string $host): array
    {
        // A failed query also raises a warning, which says nothing the return value doesn't.
        set_error_handler(static fn (): bool => true);

        try {
            $records = dns_get_record($host, DNS_A | DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        if ($records === false) {
            throw new DnsResolutionFailed;
        }

        $addresses = [];

        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }
}
