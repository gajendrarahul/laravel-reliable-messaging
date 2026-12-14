<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class StatusCommandTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_it_reports_the_backlog_dead_letters_circuits_and_deferrals(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->populate($db);

        [$exit, $output] = $this->runStatus(['--json' => true, '--exact' => true]);

        self::assertSame(0, $exit, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertSame(['tenants', 'estimated_finished', 'failed'], array_keys($report));
        self::assertNull($this->at($report, 'estimated_finished'));
        self::assertSame([], $this->at($report, 'failed'));

        $default = $this->at($report, 'tenants', 'default');
        self::assertSame(['deliveries', 'oldest_pending_age_seconds', 'in_flight', 'dead_letters', 'circuits', 'deferred', 'messages', 'inbox'], array_keys($this->array($default)));
        self::assertSame(['pending' => 3, 'in_flight' => 1, 'delivered' => 2, 'dead_lettered' => 1, 'cancelled' => 0], $this->at($default, 'deliveries'));
        self::assertGreaterThan(86400, $this->at($default, 'oldest_pending_age_seconds'));
        self::assertSame(['count' => 1, 'lease_expired' => 1], $this->at($default, 'in_flight'));
        self::assertSame(1, $this->at($default, 'dead_letters', 'count'));
        self::assertGreaterThan(0, $this->at($default, 'dead_letters', 'oldest_age_seconds'));
        self::assertSame(['by_state' => ['closed' => 0, 'open' => 1, 'half_open' => 0], 'unhealthy_endpoints' => ['erp']], $this->at($default, 'circuits'));
        self::assertSame(1, $this->at($default, 'deferred', 'count'));
        self::assertGreaterThan(0, $this->at($default, 'deferred', 'oldest_age_seconds'));
        self::assertSame(['pending' => 8, 'completed' => 0, 'dead_lettered' => 0, 'no_destinations' => 0], $this->at($default, 'messages'));
        self::assertSame(['pending' => 0, 'processing' => 0, 'processed' => 0, 'dead_lettered' => 0, 'skipped' => 0], $this->at($default, 'inbox'));
        self::assertNotSame('', $endpoint);
    }

    #[DataProvider('engines')]
    public function test_it_is_read_only(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->populate($db);
        $before = [$db->table('outbox_deliveries')->orderBy('id')->get()->all(), $db->table('outbox_circuit_breakers')->get()->all()];

        $this->runStatus(['--exact' => true]);

        self::assertEquals($before, [$db->table('outbox_deliveries')->orderBy('id')->get()->all(), $db->table('outbox_circuit_breakers')->get()->all()]);
    }

    #[DataProvider('engines')]
    public function test_finished_rows_are_only_estimated_on_mysql_unless_exact_is_asked_for(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->populate($db);

        [, $output] = $this->runStatus(['--json' => true]);
        $report = json_decode($output, true);
        self::assertIsArray($report);

        if ($db->getDriverName() === 'mysql') {
            self::assertIsArray($this->at($report, 'estimated_finished'));
            self::assertSame(['deliveries', 'messages', 'inbox'], array_keys($this->array($this->at($report, 'estimated_finished'))));
            self::assertSame(['pending' => 3, 'in_flight' => 1, 'dead_lettered' => 1], $this->at($report, 'tenants', 'default', 'deliveries'), 'finished states are not counted');
        } else {
            self::assertNull($this->at($report, 'estimated_finished'));
            self::assertSame(2, $this->at($report, 'tenants', 'default', 'deliveries', 'delivered'));
        }
    }

    #[DataProvider('engines')]
    public function test_it_can_look_at_one_endpoint(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->populate($db);
        $other = $this->insertEndpoint($db, ['name' => 'crm']);
        $this->pending($db, 2, [], $other);

        [$exit, $output] = $this->runStatus(['--json' => true, '--exact' => true, '--endpoint' => 'crm']);

        self::assertSame(0, $exit, $output);
        $default = $this->at(json_decode($output, true), 'tenants', 'default');
        self::assertSame(2, $this->at($default, 'deliveries', 'pending'));
        self::assertSame(0, $this->at($default, 'dead_letters', 'count'));
        self::assertSame([], $this->at($default, 'circuits', 'unhealthy_endpoints'));
        self::assertArrayNotHasKey('messages', $this->array($default));
        self::assertArrayNotHasKey('inbox', $this->array($default));

        [$exit, $output] = $this->runStatus(['--json' => true, '--endpoint' => 'nobody']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('no endpoint "nobody"', $output);
    }

    #[DataProvider('engines')]
    public function test_the_text_output_is_readable(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->populate($db);

        [$exit, $output] = $this->runStatus(['--exact' => true]);

        self::assertSame(0, $exit, $output);
        foreach (['Tenant default', 'Oldest eligible pending', 'Dead letters', 'open 1', 'erp'] as $text) {
            self::assertStringContainsString($text, $output);
        }
    }

    #[DataProvider('engines')]
    public function test_an_empty_database_reports_nothing_and_succeeds(string $server): void
    {
        $this->circuitDatabase($server);

        [$exit, $output] = $this->runStatus(['--json' => true]);

        self::assertSame(0, $exit, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertEquals([[], []], [$this->at($report, 'tenants'), $this->at($report, 'failed')]);
    }

    #[DataProvider('engines')]
    public function test_the_metrics_option_is_refused_until_there_is_a_recorder(string $server): void
    {
        $this->circuitDatabase($server);

        [$exit, $output] = $this->runStatus(['--metrics' => true]);

        self::assertSame(2, $exit);
        self::assertStringContainsString('--metrics', $output);
    }

    #[DataProvider('engines')]
    public function test_in_shared_mode_each_tenant_is_counted_on_its_own_and_one_must_be_chosen(string $server): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
        $db = $this->circuitDatabase($server);
        $a = $this->insertEndpoint($db, ['name' => 'erp', 'tenant_id' => 'a']);
        $b = $this->insertEndpoint($db, ['name' => 'erp', 'tenant_id' => 'b']);
        $this->pending($db, 3, ['tenant_id' => 'a'], $a);
        $this->pending($db, 1, ['tenant_id' => 'b'], $b);
        $this->setBreaker($db, $b, ['state' => 'open', 'next_probe_at' => gmdate('Y-m-d H:i:s', time() + 60), 'tenant_id' => 'b']);

        [$exit, $output] = $this->runStatus(['--json' => true]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('--tenant or --all-tenants', $output);

        [$exit, $output] = $this->runStatus(['--json' => true, '--all-tenants' => true]);
        self::assertSame(0, $exit, $output);
        $report = json_decode($output, true);
        self::assertSame(['a', 'b'], array_keys($this->array($this->at($report, 'tenants'))));
        self::assertSame(3, $this->at($report, 'tenants', 'a', 'deliveries', 'pending'));
        self::assertSame(1, $this->at($report, 'tenants', 'b', 'deliveries', 'pending'));
        self::assertSame(['erp'], $this->at($report, 'tenants', 'b', 'circuits', 'unhealthy_endpoints'));
        self::assertSame([], $this->at($report, 'tenants', 'a', 'circuits', 'unhealthy_endpoints'));

        [$exit, $output] = $this->runStatus(['--json' => true, '--tenant' => ['a'], '--endpoint' => 'erp']);
        self::assertSame(0, $exit, $output);
        $report = json_decode($output, true);
        self::assertSame(['a'], array_keys($this->array($this->at($report, 'tenants'))));
        self::assertSame(3, $this->at($report, 'tenants', 'a', 'deliveries', 'pending'), 'the name is looked up in the tenant asked for');
    }

    /**
     * Three pending deliveries (one deferred, two eligible), one in flight with an
     * expired lease, two delivered, one dead-lettered, and an open circuit.
     *
     * @return string the endpoint id
     */
    private function populate(Connection $db): string
    {
        $endpoint = $this->insertEndpoint($db, ['name' => 'erp']);
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);
        $this->pending($db, 2, [], $endpoint);
        $deferred = $this->pending($db, 1, ['deferral_count' => 2, 'created_at' => '2026-01-01 00:00:00'], $endpoint);
        $this->bulk($db, 2, $endpoint, 'delivered');
        $dead = $this->bulk($db, 1, $endpoint, 'dead_lettered');
        $db->table('outbox_deliveries')->whereIn('id', $dead)->update(['dead_lettered_at' => '2026-01-02 00:00:00']);
        $db->table('outbox_deliveries')->whereIn('id', $this->bulk($db, 1, $endpoint, 'delivered'))->delete();
        [$inFlight] = $this->pending($db, 1, ['available_at' => '2025-12-01 00:00:00'], $endpoint);
        $this->claimOne();
        $this->expireLease($db, $inFlight);
        // The deferred one is still waiting for its time.
        $db->table('outbox_deliveries')->where('id', $deferred[0])->update(['available_at' => '2026-01-01 00:00:00']);

        return $endpoint;
    }

    private function at(mixed $data, string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function array(mixed $data): array
    {
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function runStatus(array $options): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call('outbox:status', $options), $kernel->output()];
    }
}
