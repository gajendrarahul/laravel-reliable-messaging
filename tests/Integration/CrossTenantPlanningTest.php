<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class CrossTenantPlanningTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_a_message_is_planned_only_to_its_own_tenants_endpoints(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $acme = $this->createEndpoint('erp', tenant: 'acme')->id->value;
        $this->createEndpoint('erp', tenant: 'globex');

        $this->recordInTransaction($db, new SampleEvent, (new RecordOptions)->forTenant($this->tenant('acme')));

        self::assertSame([$acme], $db->table('outbox_deliveries')->pluck('endpoint_id')->all());
        self::assertSame(['acme'], $db->table('outbox_deliveries')->pluck('tenant_id')->all());
    }
}
