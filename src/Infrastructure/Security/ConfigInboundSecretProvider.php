<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** The secrets listed under "secrets" for each source in the configuration, the same for every tenant. */
final class ConfigInboundSecretProvider implements InboundSecretProvider
{
    /**
     * @param  array<string, list<string>>  $secretsBySource
     */
    public function __construct(
        #[\SensitiveParameter]
        private readonly array $secretsBySource,
    ) {}

    /**
     * The sources that have no secret at all. Every request to one of them would be refused.
     *
     * @param  list<string>  $sources
     * @return list<string>
     */
    public function withoutSecrets(array $sources): array
    {
        return array_values(array_filter(
            $sources,
            fn (string $name): bool => array_filter($this->secretsBySource[$name] ?? [], static fn (string $secret): bool => $secret !== '') === [],
        ));
    }

    public function secretsFor(SourceDefinition $source, TenantContext $tenant): InboundSecrets
    {
        return new InboundSecrets(...array_map(
            static fn (string $secret): InboundSecret => new InboundSecret($secret),
            array_values(array_filter($this->secretsBySource[$source->name] ?? [], static fn (string $secret): bool => $secret !== '')),
        ));
    }
}
