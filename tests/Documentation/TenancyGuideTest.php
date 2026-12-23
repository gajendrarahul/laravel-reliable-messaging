<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Documentation;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;
use Gajendrarahul\ReliableMessaging\Tests\Support\DocExamples;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

/** docs/guides/tenancy.md */
final class TenancyGuideTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_the_shared_database_example(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $guide = new DocExamples('docs/guides/tenancy.md');
        $guide->run('shared-resolver');
        $this->configure($guide, 'shared-config');
        auth()->setUser(new GenericUser(['id' => 1, 'tenant_id' => 'acme']));

        $events = new DocExamples('docs/guides/getting-started.md');
        $events->run('event');
        $events->run('record');

        self::assertSame(['acme'], array_values($db->table('outbox_messages')->pluck('tenant_id')->all()));
    }

    #[DataProvider('engines')]
    public function test_the_database_per_tenant_example(string $server): void
    {
        $this->useServer($server);
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('database.connections.tenant', TestServers::connection($server, 'lrm_tenant_a'));
        config()->set('tenants.ids', ['a', 'b']);
        config()->set('tenants.database_prefix', 'lrm_tenant_');
        $this->application()->instance(TransportDriver::class, new FakeTransport);

        $guide = new DocExamples('docs/guides/tenancy.md');
        $guide->run('separate-resolver');
        $this->configure($guide, 'separate-config');

        $manager = $this->application()->make(TenantDatabaseManager::class);

        foreach ($manager->tenants() as $id) {
            $manager->activate(new TenantContext($id, 'tenant'));
            $db = $this->database()->connection('tenant');
            self::assertSame('lrm_tenant_'.$id, $db->getDatabaseName());
            $db->getSchemaBuilder()->dropAllTables();
            $this->migrate('tenant');
            $manager->deactivate(new TenantContext($id, 'tenant'));
        }

        $kernel = $this->application()->make(Kernel::class);
        $exit = $kernel->call('outbox:work', ['--stop-when-empty' => true, '--memory' => '4096']);
        $output = $kernel->output();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('separate tenancy', $output);
    }

    private function configure(DocExamples $guide, string $example): void
    {
        $config = $guide->run($example)['returned'];
        self::assertIsArray($config);
        self::assertIsArray($config['tenancy']);

        foreach ($config['tenancy'] as $key => $value) {
            config()->set('reliable-messaging.tenancy.'.$key, $value);
        }
    }
}
