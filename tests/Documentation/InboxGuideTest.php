<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Documentation;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Testing\SignedInboxRequest;
use Gajendrarahul\ReliableMessaging\Tests\Support\DocExamples;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxHttpTestCase;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

/** docs/guides/receiving-webhooks.md */
final class InboxGuideTest extends InboxHttpTestCase
{
    private DocExamples $guide;

    /** The route exists only if a source is configured at boot, so the guide's source is read here. */
    protected function inboxSettings(): array
    {
        putenv('SHOP_WEBHOOK_SECRET='.self::SECRET);
        $_ENV['SHOP_WEBHOOK_SECRET'] = self::SECRET;

        $this->guide = new DocExamples('docs/guides/receiving-webhooks.md');
        // Boot checks that each processor class exists, so the guide's class is declared first.
        $this->guide->run('processor');
        $config = $this->guide->run('source-config')['returned'];
        self::assertIsArray($config);
        self::assertIsArray($config['inbox']);

        $inbox = [];

        foreach ($config['inbox'] as $key => $value) {
            $inbox[(string) $key] = $value;
        }

        return $inbox;
    }

    protected function tearDown(): void
    {
        putenv('SHOP_WEBHOOK_SECRET');
        unset($_ENV['SHOP_WEBHOOK_SECRET']);

        parent::tearDown();
    }

    public function test_an_empty_secret_stops_the_boot_as_the_guide_warns(): void
    {
        config()->set('reliable-messaging.inbox.sources.shop.secrets', [null]);
        $this->expectException(InvalidConfiguration::class);

        (new ReliableMessagingServiceProvider($this->application()))->boot();
    }

    #[DataProvider('engines')]
    public function test_a_webhook_sent_as_the_guide_says_is_processed(string $server): void
    {
        $db = $this->httpDatabase($server);
        $db->getSchemaBuilder()->create('orders', static fn ($table) => $table->unsignedInteger('id')->primary());

        $request = $this->guide->run('inbox-test')['variables']['request'];
        self::assertInstanceOf(SignedInboxRequest::class, $request);
        $this->send($request, '/webhooks/shop')->assertStatus(202);

        $kernel = $this->application()->make(Kernel::class);
        self::assertSame(0, $kernel->call('inbox:work', ['--stop-when-empty' => true, '--memory' => '4096']), $kernel->output());

        self::assertSame(1, $db->table('orders')->count());
        self::assertSame(1, $db->table('orders')->where('id', 9)->count());
    }

    public function test_the_custom_verifier(): void
    {
        $this->guide->run('verifier');
        $class = $this->guide->name('HexHmacVerifier');
        $verifier = new $class;
        self::assertInstanceOf(InboundSignatureVerifier::class, $verifier);

        $source = new SourceDefinition('shop');
        $secrets = new InboundSecrets(new InboundSecret('shared'));
        $request = static fn (string $signature): InboundRequest => new InboundRequest('localhost', '/', [], ['x-signature' => $signature], '{}');

        self::assertTrue($verifier->verify($request(hash_hmac('sha256', '{}', 'shared')), $source, $secrets)->isVerified());
        self::assertFalse($verifier->verify($request(hash_hmac('sha256', '{}', 'other')), $source, $secrets)->isVerified());
        self::assertFalse($verifier->verify($request(''), $source, $secrets)->isVerified());
    }

    public function test_the_per_tenant_secret_provider(): void
    {
        config()->set('webhooks.acme.shop', 'acme-secret');
        $this->guide->run('secret-provider');
        $provider = $this->application()->make(InboundSecretProvider::class);
        $source = new SourceDefinition('shop');

        $secrets = $provider->secretsFor($source, new TenantContext('acme', 'lrm'))->all();

        self::assertSame(['acme-secret'], array_map(static fn (InboundSecret $secret): string => $secret->reveal(), $secrets));
        self::assertTrue($provider->secretsFor($source, new TenantContext('other', 'lrm'))->isEmpty());
    }
}
