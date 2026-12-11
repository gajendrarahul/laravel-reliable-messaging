<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class BreakerRowCreatedTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_a_new_endpoint_gets_a_closed_circuit_breaker(string $server): void
    {
        $db = $this->recordingDatabase($server);

        $created = $this->createEndpoint(tenant: 'acme');

        $row = (array) $db->table('outbox_circuit_breakers')->first();
        self::assertSame($created->id->value, $row['endpoint_id']);
        self::assertSame('acme', $row['tenant_id']);
        self::assertSame('closed', $row['state']);
    }
}
