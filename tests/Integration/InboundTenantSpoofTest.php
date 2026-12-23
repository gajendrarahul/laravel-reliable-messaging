<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxHttpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The tenant of an inbound message comes from the route, which the host's resolver reads, and
 * nowhere else. A body, a header or a query string of the sender's making cannot move a
 * message into another tenant (docs/security/threat-model.md, tenant spoofing).
 */
final class InboundTenantSpoofTest extends InboxHttpTestCase
{
    /**
     * @return array<string, mixed>
     */
    protected function routeSettings(): array
    {
        return ['tenant_parameter' => true];
    }

    /**
     * @return array<string, mixed>
     */
    protected function inboxSettings(): array
    {
        // One secret for every tenant is refused at boot unless the source says so. Here the route is what is tested.
        $sources = parent::inboxSettings()['sources'];
        self::assertIsArray($sources);

        foreach ($sources as $name => $source) {
            self::assertIsArray($source);
            $sources[$name] = $source + ['secrets_shared_by_tenants' => true];
        }

        return ['sources' => $sources];
    }

    private function hostResolver(): void
    {
        $this->application()->instance(TenantContextResolver::class, new class implements TenantContextResolver
        {
            public function current(): TenantContext
            {
                return new TenantContext('default', 'lrm');
            }

            public function forTenant(string $tenantId): TenantContext
            {
                return new TenantContext($tenantId, 'lrm');
            }

            public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext
            {
                $tenant = $request->routeParameters['tenant'] ?? null;

                return $tenant === 'acme' || $tenant === 'globex' ? new TenantContext($tenant, 'lrm') : null;
            }
        });
    }

    #[DataProvider('engines')]
    public function test_the_tenant_is_the_one_in_the_route_whatever_the_sender_claims(string $server): void
    {
        $db = $this->httpDatabase($server);
        $this->hostResolver();
        $body = '{"id":"e1","tenant_id":"globex","tenant":"globex"}';
        $request = $this->signer()->request($body, 'msg_1', null, ['x-tenant-id' => 'globex', 'x-tenant' => 'globex']);

        $this->send($request, '/webhooks/acme/stripe?tenant=globex&tenant_id=globex')->assertStatus(202);

        self::assertSame('acme', $db->table('inbox_messages')->value('tenant_id'));
        self::assertSame(1, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_the_same_key_in_two_tenants_is_two_messages(string $server): void
    {
        $db = $this->httpDatabase($server);
        $this->hostResolver();

        $this->send($this->signer()->request('{"id":"e1"}', 'same'), '/webhooks/acme/stripe')->assertJson(['status' => 'accepted']);
        $this->send($this->signer()->request('{"id":"e1"}', 'same'), '/webhooks/globex/stripe')->assertJson(['status' => 'accepted']);

        self::assertEqualsCanonicalizing(['acme', 'globex'], $db->table('inbox_messages')->pluck('tenant_id')->all());
    }

    #[DataProvider('engines')]
    public function test_a_tenant_the_host_does_not_know_is_not_found_and_stores_nothing(string $server): void
    {
        $db = $this->httpDatabase($server);
        $this->hostResolver();

        $this->send($this->signer()->request('{"id":"e1"}'), '/webhooks/nobody/stripe')->assertStatus(404);

        self::assertSame(0, $db->table('inbox_messages')->count());
    }
}
