<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class EndpointNameUniquePerTenantTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_a_name_is_unique_within_a_tenant_only(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->createEndpoint('erp', tenant: 'acme');
        $this->createEndpoint('erp', tenant: 'globex');

        try {
            $this->createEndpoint('erp', tenant: 'acme');
            self::fail('Expected the name to be refused.');
        } catch (InvalidEndpointConfiguration $e) {
            self::assertSame('name', $e->field);
        }

        self::assertSame(2, $db->table('webhook_endpoints')->count());
        self::assertSame(2, $db->table('outbox_circuit_breakers')->count());
        self::assertSame(2, $db->table('messaging_audit_log')->count());
    }
}
