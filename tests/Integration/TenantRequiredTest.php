<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\NullTenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

final class TenantRequiredTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_shared_mode_without_a_tenant_refuses_to_record(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->sharedMode();

        try {
            $this->recordInTransaction($db, new SampleEvent);
            self::fail('Expected TenantContextMissing.');
        } catch (TenantContextMissing) {
        }

        self::assertSame(0, $db->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_shared_mode_records_an_explicit_tenant_on_the_shared_connection(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->sharedMode();
        // The context's connection name is not used in shared mode.
        $options = (new RecordOptions)->forTenant(new TenantContext('acme', 'unused'));

        $recorded = $this->recordInTransaction($db, new SampleEvent, $options);

        self::assertSame('acme', $recorded->tenantId);
        self::assertSame('acme', $this->storedMessage($db)['tenant_id']);
    }

    #[DataProvider('engines')]
    public function test_separate_mode_records_on_the_tenant_connection(string $server): void
    {
        $this->recordingDatabase($server);
        $tenant = $this->defineConnection('tenant', TestServers::connection($server, 'lrm_tenant_a'));
        $tenant->getSchemaBuilder()->dropAllTables();
        $this->migrate('tenant');
        config()->set('reliable-messaging.tenancy.mode', 'separate');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
        config()->set('reliable-messaging.tenancy.resolvers.connection', SwitchingTenantResolver::class);
        config()->set('reliable-messaging.tenancy.resolvers.manager', NullTenantDatabaseManager::class);
        $options = (new RecordOptions)->forTenant(new TenantContext('acme', 'tenant'));

        $this->recordInTransaction($tenant, new SampleEvent, $options);

        self::assertSame(1, $tenant->table('outbox_messages')->count());
        self::assertSame(0, $this->database()->connection('lrm')->table('outbox_messages')->count());
    }

    private function sharedMode(): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
    }
}
