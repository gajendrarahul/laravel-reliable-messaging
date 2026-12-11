<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\RetentionTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Illuminate\Database\Connection;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;

/** Bulk commands never touch more than they were told to. */
final class BulkCommandScopeTest extends RetentionTestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function refused(): array
    {
        return [
            'replay without a tenant' => ['outbox:retry-dead-letters', ['--reason' => 'x'], '--tenant or --all-tenants'],
            'discard without a tenant' => ['outbox:discard-dead-letters', ['--reason' => 'x'], '--tenant or --all-tenants'],
            'prune without a tenant' => ['outbox:prune', [], '--tenant or --all-tenants'],
            'replay without a reason' => ['outbox:retry-dead-letters', ['--all-tenants' => true], '--reason'],
            'discard without a reason' => ['outbox:discard-dead-letters', ['--all-tenants' => true], '--reason'],
            'both ways of choosing tenants' => ['outbox:prune', ['--all-tenants' => true, '--tenant' => ['a']], 'not both'],
            'ids for every tenant' => [
                'outbox:retry-dead-letters',
                ['--reason' => 'x', '--all-tenants' => true, 'ids' => ['0193b7c4-0000-7000-8000-000000000001']],
                'exactly one --tenant',
            ],
            'ids and a filter' => [
                'outbox:discard-dead-letters',
                ['--reason' => 'x', '--tenant' => ['a'], '--event-type' => 'order.placed', 'ids' => ['0193b7c4-0000-7000-8000-000000000001']],
                'not both',
            ],
            'too large a limit' => ['outbox:retry-dead-letters', ['--reason' => 'x', '--all-tenants' => true, '--limit' => '10001'], '--limit'],
            'too large a budget' => ['outbox:retry-dead-letters', ['--reason' => 'x', '--all-tenants' => true, '--attempt-budget' => '51'], '--attempt-budget'],
            'a time that is not one' => ['outbox:retry-dead-letters', ['--reason' => 'x', '--all-tenants' => true, '--since' => 'soonish'], '--since'],
            'an unknown failure class' => ['outbox:retry-dead-letters', ['--reason' => 'x', '--all-tenants' => true, '--failure-class' => 'bad'], '--failure-class'],
            'pruning dead letters without an age' => ['outbox:prune', ['--all-tenants' => true, '--include-dead-letters' => true], '--dead-letter-days'],
            'an age without asking for dead letters' => ['outbox:prune', ['--all-tenants' => true, '--dead-letter-days' => '1'], '--include-dead-letters'],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('refused')]
    public function test_an_unclear_request_is_refused(string $command, array $options, string $expected): void
    {
        $this->shared();

        [$exit, $output] = $this->artisanCommand($command, $options);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString($expected, $output);
    }

    #[DataProvider('engines')]
    public function test_replay_touches_only_the_named_tenant(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $a = $this->deadLetters($db, 2, tenant: 'a');
        $b = $this->deadLetters($db, 2, tenant: 'b');

        [$exit, $output] = $this->artisanCommand('outbox:retry-dead-letters', ['--tenant' => ['a'], '--reason' => 'x', '--force' => true, '--actor' => 'user:7']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('2 replayed, 0 skipped', $output);
        self::assertStringContainsString($a[0], $output);
        self::assertSame(['pending', 'pending'], $this->statuses($db, $a));
        self::assertSame(['dead_lettered', 'dead_lettered'], $this->statuses($db, $b));
        self::assertSame(['a', 'a'], array_column($this->audited($db, 'delivery.replayed'), 'tenant_id'));
        self::assertSame('user:7', $this->audited($db, 'delivery.replayed')[0]['actor']);
    }

    #[DataProvider('engines')]
    public function test_all_tenants_shares_one_limit(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $this->deadLetters($db, 3, tenant: 'a');
        $this->deadLetters($db, 3, tenant: 'b');

        [$exit, $output] = $this->artisanCommand('outbox:discard-dead-letters', ['--all-tenants' => true, '--reason' => 'x', '--limit' => '4', '--force' => true]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('4 discarded', $output);
        self::assertSame(2, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
    }

    #[DataProvider('engines')]
    public function test_an_endpoint_is_found_by_name_within_each_tenant(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $erp = $this->deadLetters($db, 1, $this->insertEndpoint($db, ['tenant_id' => 'a', 'name' => 'erp']), 'a');
        $other = $this->deadLetters($db, 1, tenant: 'a');
        $b = $this->deadLetters($db, 1, tenant: 'b');

        [$exit, $output] = $this->artisanCommand('outbox:retry-dead-letters', ['--all-tenants' => true, '--endpoint' => 'erp', '--reason' => 'x', '--force' => true]);

        self::assertSame(0, $exit, $output);
        self::assertSame(['pending'], $this->statuses($db, $erp));
        self::assertSame(['dead_lettered', 'dead_lettered'], $this->statuses($db, [...$other, ...$b]));
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_shows_the_selection_and_changes_nothing(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $ids = $this->deadLetters($db, 22, tenant: 'a');

        [$exit, $output] = $this->artisanCommand('outbox:retry-dead-letters', ['--tenant' => ['a'], '--reason' => 'x', '--dry-run' => true]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('22 deliveries selected', $output);
        self::assertStringContainsString($ids[19], $output);
        self::assertStringNotContainsString($ids[20], $output);
        self::assertStringContainsString('and 2 more', $output);
        self::assertSame(22, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
    }

    #[DataProvider('engines')]
    public function test_it_asks_before_changing_anything(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $ids = $this->deadLetters($db, 1, tenant: 'a');
        $command = 'outbox:discard-dead-letters --tenant=a --reason=x';

        $this->answer($command, 'no');
        self::assertSame(['dead_lettered'], $this->statuses($db, $ids));

        $this->answer($command, 'yes');
        self::assertSame(['cancelled'], $this->statuses($db, $ids));
    }

    #[DataProvider('engines')]
    public function test_pruning_touches_only_the_named_tenant(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $this->finished($db, message: ['tenant_id' => 'a']);
        $b = $this->finished($db, message: ['tenant_id' => 'b']);

        [$exit, $output] = $this->artisanCommand('outbox:prune', ['--tenant' => ['a']]);

        self::assertSame(0, $exit, $output);
        self::assertSame([$b], $this->messagesLeft($db));
    }

    private function answer(string $command, string $answer): void
    {
        $pending = $this->artisan($command);
        self::assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsConfirmation('Discard them?', $answer)->assertExitCode(0)->run();
    }

    private function shared(): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
    }

    private function sharedDatabase(string $server): Connection
    {
        $this->shared();

        return $this->dispatchDatabase($server);
    }

    /**
     * @param  list<string>  $ids
     * @return list<mixed>
     */
    private function statuses(Connection $db, array $ids): array
    {
        return array_map(fn (string $id): mixed => $this->delivery($db, $id)['status'], $ids);
    }
}
