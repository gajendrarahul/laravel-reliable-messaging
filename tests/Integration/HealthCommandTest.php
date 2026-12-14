<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\DatabaseFacts;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbHealthProbe;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

final class HealthCommandTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_a_healthy_system_is_ok_and_exits_zero(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->pending($db, 2, ['available_at' => gmdate('Y-m-d H:i:s', time() + 3600)]);

        [$exit, $output] = $this->health(['--json' => true]);

        self::assertSame(0, $exit, $output);
        $report = $this->decode($output);
        self::assertSame('OK', $report['status']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $this->string($report['checked_at']));
        self::assertSame(['default'], array_keys($this->list($report['tenants'])));
        $ids = array_column($this->checks($report, 'default'), 'id');
        self::assertSame([
            'database.reachable', 'database.capabilities', 'database.certified', 'database.writable', 'database.migrations', 'clock.skew',
            'outbox.backlog_age', 'outbox.expired_leases', 'outbox.dead_letters', 'outbox.deferred_age', 'circuits.open',
            'inbox.backlog_age', 'inbox.expired_leases', 'inbox.dead_letters', 'secrets.decryptable',
            'security.insecure_http', 'security.proxy', 'security.allowed_cidrs', 'circuit_breaker.disabled',
        ], $ids);
        self::assertSame([], array_values(array_filter($this->checks($report, 'default'), static fn (array $check): bool => $check['status'] !== 'OK')), $output);
    }

    #[DataProvider('engines')]
    public function test_the_text_output_lists_each_check(string $server): void
    {
        $this->circuitDatabase($server);

        [$exit, $output] = $this->health([]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('OK at ', $output);
        self::assertStringContainsString('database.reachable', $output);
        self::assertStringContainsString('outbox.backlog_age', $output);
    }

    #[DataProvider('engines')]
    public function test_the_backlog_age_gives_warning_then_critical(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->pending($db, 1, ['available_at' => gmdate('Y-m-d H:i:s', time() - 400)]);

        [$exit, $output] = $this->health(['--json' => true, '--max-backlog-age' => 300]);
        self::assertSame(1, $exit, $output);
        self::assertSame('WARNING', $this->check($this->decode($output), 'outbox.backlog_age')['status']);

        [$exit] = $this->health(['--max-backlog-age' => 600]);
        self::assertSame(0, $exit);

        [$exit, $output] = $this->health(['--json' => true, '--max-backlog-age' => 150]);
        self::assertSame(2, $exit, $output);
        $check = $this->check($this->decode($output), 'outbox.backlog_age');
        self::assertSame('CRITICAL', $check['status']);
        self::assertSame(150, $check['threshold']);
        self::assertGreaterThanOrEqual(400, $check['value']);
    }

    #[DataProvider('engines')]
    public function test_a_future_backlog_does_not_count_as_a_delay(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->pending($db, 3, ['available_at' => gmdate('Y-m-d H:i:s', time() + 7200)]);

        [$exit] = $this->health(['--max-backlog-age' => 1]);

        self::assertSame(0, $exit);
    }

    #[DataProvider('engines')]
    public function test_dead_letters_and_open_circuits_warn_by_their_limits(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->bulk($db, 3, $endpoint, 'dead_lettered');
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);

        [$exit, $output] = $this->health(['--json' => true]);
        self::assertSame(1, $exit, $output);
        $report = $this->decode($output);
        self::assertSame('WARNING', $this->check($report, 'outbox.dead_letters')['status']);
        self::assertSame(0, $this->check($report, 'outbox.dead_letters')['threshold']);
        self::assertSame(1, $this->check($report, 'outbox.dead_letters')['value'], 'the count stops one past the limit');
        self::assertSame('WARNING', $this->check($report, 'circuits.open')['status']);

        [$exit] = $this->health(['--max-dead-letters' => 3, '--max-open-circuits' => 1]);
        self::assertSame(0, $exit);
    }

    #[DataProvider('engines')]
    public function test_a_lease_expired_for_a_long_time_means_recovery_is_not_running(string $server): void
    {
        $db = $this->circuitDatabase($server);
        [$id] = $this->pending($db, 1);
        $this->claimOne();
        $db->table('outbox_deliveries')->where('id', $id)->update(['lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 100)]);

        [$exit, $output] = $this->health(['--json' => true, '--recovery-interval' => 30]);
        self::assertSame(0, $exit, 'expired for 100 s, less than 5 x 30 s: recovery may be about to run');

        [$exit, $output] = $this->health(['--json' => true, '--recovery-interval' => 10]);
        self::assertSame(1, $exit, $output);
        self::assertSame('WARNING', $this->check($this->decode($output), 'outbox.expired_leases')['status']);
    }

    #[DataProvider('engines')]
    public function test_inbox_checks_look_at_the_inbox_tables(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->insertInboxMessage($db, ['status' => 'dead_lettered', 'dead_lettered_at' => gmdate('Y-m-d H:i:s')]);
        $this->insertInboxMessage($db, ['available_at' => gmdate('Y-m-d H:i:s', time() - 900)]);

        [$exit, $output] = $this->health(['--json' => true]);

        self::assertSame(2, $exit, $output);
        $report = $this->decode($output);
        self::assertSame('WARNING', $this->check($report, 'inbox.dead_letters')['status']);
        self::assertSame('CRITICAL', $this->check($report, 'inbox.backlog_age')['status']);
        self::assertSame('OK', $this->check($report, 'outbox.dead_letters')['status']);
    }

    #[DataProvider('engines')]
    public function test_secrets_that_cannot_be_decrypted_are_critical_without_showing_them(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->insertEndpoint($db, ['secret_encrypted' => 'not-an-encrypted-value-SECRETISH']);

        [$exit, $output] = $this->health(['--json' => true]);

        self::assertSame(2, $exit, $output);
        self::assertSame('CRITICAL', $this->check($this->decode($output), 'secrets.decryptable')['status']);
        self::assertStringNotContainsString('SECRETISH', $output);
    }

    #[DataProvider('engines')]
    public function test_a_missing_table_is_critical(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $db->getSchemaBuilder()->drop('messaging_audit_log');

        [$exit, $output] = $this->health(['--json' => true]);

        self::assertSame(2, $exit, $output);
        $check = $this->check($this->decode($output), 'database.migrations');
        self::assertSame('CRITICAL', $check['status']);
        self::assertStringContainsString('messaging_audit_log', $this->string($check['detail']));
    }

    #[DataProvider('engines')]
    public function test_the_settings_that_weaken_security_or_resilience_are_warnings(string $server): void
    {
        config()->set('reliable-messaging.security.allow_insecure_http', true);
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $this->circuitDatabase($server);

        [$exit, $output] = $this->health(['--json' => true]);

        self::assertSame(1, $exit, $output);
        $report = $this->decode($output);
        self::assertSame('WARNING', $this->check($report, 'security.insecure_http')['status']);
        self::assertSame('WARNING', $this->check($report, 'circuit_breaker.disabled')['status']);
        self::assertSame('OK', $this->check($report, 'security.proxy')['status']);
    }

    #[DataProvider('engines')]
    public function test_the_inbox_profile_runs_only_the_readiness_checks(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->pending($db, 1, ['available_at' => '2026-01-01 00:00:00']);

        [$exit, $output] = $this->health(['--json' => true, '--profile' => 'inbox']);

        self::assertSame(0, $exit, 'a stale outbox is not a web node problem');
        self::assertSame(['database.reachable', 'database.writable', 'database.migrations'], array_column($this->checks($this->decode($output), 'default'), 'id'));
    }

    #[DataProvider('engines')]
    public function test_a_database_that_is_down_is_critical_exit_two_and_leaks_nothing(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $password = $this->string($db->getConfig('password'));
        config()->set('database.connections.lrm.port', 1);
        config()->set('database.connections.lrm.host', '127.0.0.1');
        $this->database()->purge('lrm');

        [$exit, $output] = $this->health(['--json' => true]);

        self::assertSame(2, $exit, $output);
        $report = $this->decode($output);
        self::assertSame('CRITICAL', $report['status']);
        self::assertSame('CRITICAL', $this->check($report, 'database.reachable')['status']);
        self::assertStringNotContainsString($password, $output);
        self::assertStringNotContainsString('SQLSTATE', $output);
        self::assertStringNotContainsString('Exception:', $output);
        self::assertStringNotContainsString('#0 ', $output);
    }

    #[DataProvider('engines')]
    public function test_a_tenant_that_takes_too_long_is_unknown_and_exits_three(string $server): void
    {
        $this->circuitDatabase($server);
        $clock = new FrozenClock;
        $this->application()->instance(Clock::class, $clock);
        $inner = $this->application()->make(DbHealthProbe::class);
        // The first check takes 10 seconds of the 5 allowed.
        $this->application()->instance(HealthProbe::class, new class($inner, $clock) implements HealthProbe
        {
            public function __construct(private readonly HealthProbe $inner, private readonly FrozenClock $clock) {}

            public function ping(TenantContext $scope, int $timeoutSeconds): void
            {
                $this->inner->ping($scope, $timeoutSeconds);
                $this->clock->advance(10);
            }

            public function facts(TenantContext $scope): DatabaseFacts
            {
                return $this->inner->facts($scope);
            }

            public function oldestPendingAge(TenantContext $scope, string $direction, ?array $tenants, int $timeoutSeconds): ?int
            {
                return $this->inner->oldestPendingAge($scope, $direction, $tenants, $timeoutSeconds);
            }

            public function expiredLeases(TenantContext $scope, string $direction, ?array $tenants, int $graceSeconds, int $limit, int $timeoutSeconds): int
            {
                return $this->inner->expiredLeases($scope, $direction, $tenants, $graceSeconds, $limit, $timeoutSeconds);
            }

            public function deadLetters(TenantContext $scope, string $direction, ?array $tenants, int $limit, int $timeoutSeconds): int
            {
                return $this->inner->deadLetters($scope, $direction, $tenants, $limit, $timeoutSeconds);
            }

            public function oldestDeferredAge(TenantContext $scope, ?array $tenants, int $timeoutSeconds): ?int
            {
                return $this->inner->oldestDeferredAge($scope, $tenants, $timeoutSeconds);
            }

            public function openCircuits(TenantContext $scope, ?array $tenants, int $limit, int $timeoutSeconds): int
            {
                return $this->inner->openCircuits($scope, $tenants, $limit, $timeoutSeconds);
            }

            public function sampleSecrets(TenantContext $scope, ?array $tenants, int $count, int $timeoutSeconds): array
            {
                return $this->inner->sampleSecrets($scope, $tenants, $count, $timeoutSeconds);
            }
        });

        [$exit, $output] = $this->health(['--json' => true, '--tenant-timeout' => 5]);

        self::assertSame(3, $exit, $output);
        self::assertSame('UNKNOWN', $this->check($this->decode($output), 'tenant.timeout')['status']);
    }

    #[DataProvider('engines')]
    public function test_bad_options_exit_three_not_zero(string $server): void
    {
        $this->circuitDatabase($server);

        [$exit, $output] = $this->health(['--profile' => 'everything']);
        self::assertSame(3, $exit);
        self::assertStringContainsString('--profile', $output);

        [$exit] = $this->health(['--max-backlog-age' => 'soon']);
        self::assertSame(3, $exit);
    }

    #[DataProvider('engines')]
    public function test_it_is_read_only(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 3, [], $endpoint);
        $this->openCircuit($db, $endpoint);
        $before = [$db->table('outbox_deliveries')->orderBy('id')->get()->all(), $db->table('outbox_circuit_breakers')->get()->all(), $db->table('webhook_endpoints')->get()->all()];

        $this->health([]);

        self::assertEquals($before, [$db->table('outbox_deliveries')->orderBy('id')->get()->all(), $db->table('outbox_circuit_breakers')->get()->all(), $db->table('webhook_endpoints')->get()->all()]);
    }

    #[DataProvider('engines')]
    public function test_in_shared_mode_a_tenant_is_judged_on_its_own_data(string $server): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
        $db = $this->circuitDatabase($server);
        $a = $this->insertEndpoint($db, ['tenant_id' => 'a']);
        $b = $this->insertEndpoint($db, ['tenant_id' => 'b']);
        $this->pending($db, 1, ['tenant_id' => 'a', 'available_at' => gmdate('Y-m-d H:i:s', time() - 900)], $a);
        $this->pending($db, 1, ['tenant_id' => 'b', 'available_at' => gmdate('Y-m-d H:i:s', time() + 900)], $b);

        [$exit, $output] = $this->health(['--json' => true]);
        self::assertSame(3, $exit, 'a tenant must be chosen');

        [$exit, $output] = $this->health(['--json' => true, '--tenant' => ['a', 'b']]);
        self::assertSame(2, $exit, $output);
        $report = $this->decode($output);
        self::assertSame(['a', 'b'], array_keys($this->list($report['tenants'])));
        self::assertSame('CRITICAL', $this->check($report, 'outbox.backlog_age', 'a')['status']);
        self::assertSame('OK', $this->check($report, 'outbox.backlog_age', 'b')['status']);

        [$exit] = $this->health(['--tenant' => ['b']]);
        self::assertSame(0, $exit);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function health(array $options): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call('messaging:health', $options), $kernel->output()];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $output): array
    {
        $report = json_decode($output, true);
        self::assertIsArray($report, $output);

        return $report;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function list(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<array<string, mixed>>
     */
    private function checks(array $report, string $tenant): array
    {
        $tenants = $this->list($report['tenants']);
        $checks = $this->list($this->list($tenants[$tenant])['checks']);
        $found = [];

        foreach ($checks as $check) {
            $found[] = $this->list($check);
        }

        /** @var list<array<string, mixed>> $found */
        return $found;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function check(array $report, string $id, string $tenant = 'default'): array
    {
        foreach ($this->checks($report, $tenant) as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }

        self::fail("no check {$id}");
    }
}
