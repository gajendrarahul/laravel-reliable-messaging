<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The container hands out the secrets of a source from the configuration, and a verifier that uses them. */
final class InboundSecretProviderTest extends TestCase
{
    private const CURRENT = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const OLD = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    /**
     * A complete source: the inbox settings are checked as a whole when the application boots.
     *
     * @param  list<string>  $secrets
     * @return array<string, mixed>
     */
    private static function source(array $secrets): array
    {
        return [
            'verifier' => 'standard_webhooks_v1',
            'secrets' => $secrets,
            'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
        ];
    }

    public function test_the_secrets_of_a_source_come_from_its_configuration(): void
    {
        config()->set('reliable-messaging.inbox.sources', [
            'partner' => self::source([self::CURRENT, self::OLD]),
            'other' => self::source(['whsec_other']),
            'none' => self::source([]),
        ]);
        $provider = $this->application()->make(InboundSecretProvider::class);
        $tenant = new TenantContext('acme', 'lrm');

        self::assertSame([self::CURRENT, self::OLD], array_map(static fn ($s): string => $s->reveal(), $provider->secretsFor(new SourceDefinition('partner'), $tenant)->all()));
        self::assertSame(['whsec_other'], array_map(static fn ($s): string => $s->reveal(), $provider->secretsFor(new SourceDefinition('other'), $tenant)->all()));
        self::assertTrue($provider->secretsFor(new SourceDefinition('none'), $tenant)->isEmpty());
        self::assertTrue($provider->secretsFor(new SourceDefinition('unknown'), $tenant)->isEmpty());
    }

    public function test_the_verifier_in_the_container_checks_a_request_signed_by_the_signer(): void
    {
        config()->set('reliable-messaging.inbox.sources', ['partner' => self::source([self::OLD, self::CURRENT])]);
        $now = time();
        $headers = [
            'webhook-id' => 'msg_1',
            'webhook-timestamp' => (string) $now,
            ...(new HmacSha256Signer)->sign('msg_1', $now, '{"a":1}', [new SigningSecret(self::CURRENT)])->headers,
        ];
        $source = new SourceDefinition('partner');
        $verifier = $this->application()->make(InboundSignatureVerifier::class);
        $secrets = $this->application()->make(InboundSecretProvider::class)->secretsFor($source, new TenantContext('default', 'lrm'));

        self::assertInstanceOf(StandardWebhooksVerifier::class, $verifier);
        self::assertTrue($verifier->verify(new InboundRequest('h', '/p', [], $headers, '{"a":1}'), $source, $secrets)->isVerified());
        self::assertFalse($verifier->verify(new InboundRequest('h', '/p', [], $headers, '{"a":2}'), $source, $secrets)->isVerified());
    }

    public function test_the_tolerance_comes_from_the_configuration(): void
    {
        config()->set('reliable-messaging.security.signature_tolerance_seconds', 10);
        config()->set('reliable-messaging.inbox.sources', ['partner' => self::source([self::CURRENT])]);
        $stale = time() - 60;
        $headers = [
            'webhook-id' => 'msg_1',
            'webhook-timestamp' => (string) $stale,
            ...(new HmacSha256Signer)->sign('msg_1', $stale, '{}', [new SigningSecret(self::CURRENT)])->headers,
        ];
        $source = new SourceDefinition('partner');
        $secrets = $this->application()->make(InboundSecretProvider::class)->secretsFor($source, new TenantContext('default', 'lrm'));

        $result = $this->application()->make(InboundSignatureVerifier::class)->verify(new InboundRequest('h', '/p', [], $headers, '{}'), $source, $secrets);

        self::assertSame('timestamp_out_of_tolerance', $result->reason?->value);
    }

    public function test_boot_stops_for_a_source_without_secrets_when_the_default_provider_is_used(): void
    {
        config()->set('reliable-messaging.inbox.sources', ['partner' => self::source([self::CURRENT]), 'empty' => self::source([])]);

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('inbox.sources.empty.secrets');

        (new ReliableMessagingServiceProvider($this->application()))->boot();
    }

    public function test_boot_accepts_a_source_without_secrets_when_the_host_binds_its_own_provider(): void
    {
        config()->set('reliable-messaging.inbox.sources', ['partner' => self::source([])]);
        $this->application()->bind(InboundSecretProvider::class, static fn (): InboundSecretProvider => new class implements InboundSecretProvider
        {
            public function secretsFor(SourceDefinition $source, TenantContext $tenant): InboundSecrets
            {
                return new InboundSecrets(new InboundSecret('whsec_per_tenant'));
            }
        });

        (new ReliableMessagingServiceProvider($this->application()))->boot();

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function severalTenants(): array
    {
        return [
            'a tenant in the route' => [['inbox.route.tenant_parameter' => true]],
            'shared mode' => [['tenancy.mode' => 'shared', 'tenancy.resolvers.context' => SwitchingTenantResolver::class]],
            'separate mode' => [['tenancy.mode' => 'separate', 'tenancy.resolvers' => [
                'context' => SwitchingTenantResolver::class,
                'connection' => SwitchingTenantResolver::class,
                'manager' => SwitchingTenantManager::class,
            ]]],
        ];
    }

    /**
     * The signature does not cover the tenant, so with one secret for all of them a request
     * captured on its way to one tenant would be accepted for another.
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('severalTenants')]
    public function test_boot_stops_when_tenants_would_share_the_secrets_of_the_configuration(array $settings): void
    {
        $this->several($settings, ['fixed' => [...self::source([self::CURRENT]), 'tenant' => 'fixed:acme'], 'partner' => self::source([self::CURRENT])]);

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('inbox.sources.partner.secrets');

        (new ReliableMessagingServiceProvider($this->application()))->boot();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('severalTenants')]
    public function test_boot_accepts_a_source_of_one_tenant_and_one_that_accepts_the_risk(array $settings): void
    {
        $this->several($settings, [
            'fixed' => [...self::source([self::CURRENT]), 'tenant' => 'fixed:acme'],
            'partner' => [...self::source([self::CURRENT]), 'secrets_shared_by_tenants' => true],
        ]);

        (new ReliableMessagingServiceProvider($this->application()))->boot();

        $this->addToAssertionCount(1);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('severalTenants')]
    public function test_boot_accepts_several_tenants_with_a_provider_of_the_hosts_own(array $settings): void
    {
        $this->several($settings, ['partner' => self::source([])]);
        $this->application()->instance(InboundSecretProvider::class, new class implements InboundSecretProvider
        {
            public function secretsFor(SourceDefinition $source, TenantContext $tenant): InboundSecrets
            {
                return new InboundSecrets(new InboundSecret('whsec_'.$tenant->tenantId));
            }
        });

        (new ReliableMessagingServiceProvider($this->application()))->boot();

        $this->addToAssertionCount(1);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $sources
     */
    private function several(array $settings, array $sources): void
    {
        config()->set('reliable-messaging.inbox.sources', $sources);

        foreach ($settings as $key => $value) {
            config()->set('reliable-messaging.'.$key, $value);
        }
    }

    public function test_boot_leaves_an_application_without_sources_alone(): void
    {
        config()->set('reliable-messaging.inbox.sources', []);

        (new ReliableMessagingServiceProvider($this->application()))->boot();

        $this->addToAssertionCount(1);
    }

    public function test_boot_stops_for_an_incomplete_source_even_with_a_provider_of_the_hosts_own(): void
    {
        config()->set('reliable-messaging.inbox.sources', ['partner' => ['secrets' => [self::CURRENT]]]);

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('inbox.sources.partner.verifier');

        (new ReliableMessagingServiceProvider($this->application()))->boot();
    }
}
