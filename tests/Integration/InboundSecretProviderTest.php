<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;

/** The container hands out the secrets of a source from the configuration, and a verifier that uses them. */
final class InboundSecretProviderTest extends TestCase
{
    private const CURRENT = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const OLD = 'whsec_ZmVkY2JhOTg3NjU0MzIxMGZlZGNiYTk4NzY1NDMyMTA=';

    public function test_the_secrets_of_a_source_come_from_its_configuration(): void
    {
        config()->set('reliable-messaging.inbox.sources', [
            'partner' => ['verifier' => 'standard_webhooks_v1', 'secrets' => [self::CURRENT, self::OLD, '']],
            'other' => ['secrets' => ['whsec_other']],
            'none' => [],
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
        config()->set('reliable-messaging.inbox.sources', ['partner' => ['secrets' => [self::OLD, self::CURRENT]]]);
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
        config()->set('reliable-messaging.inbox.sources', ['partner' => ['secrets' => [self::CURRENT]]]);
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
}
