<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecoverExpiredCommandTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_it_recovers_reports_and_audits(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->claimOne();
        $this->expireLease($db, $id);

        [$exit, $output] = $this->command(['--json' => true, '--actor' => 'user:7']);

        self::assertSame(0, $exit, $output);
        $released = ['released' => 1, 'retried' => 0, 'dead' => 0, 'settled' => 0];
        self::assertSame(
            ['dry_run' => false, 'tenants' => ['default' => $released], 'targets' => ['outbox' => ['default' => $released], 'inbox' => []], 'failed' => []],
            json_decode($output, true),
        );
        self::assertSame('pending', $this->delivery($db, $id)['status']);
        self::assertSame('user:7', $db->table('messaging_audit_log')->where('subject_id', $id)->value('actor'));
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_changes_nothing(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->claimOne();
        $this->expireLease($db, $id);

        [$exit, $output] = $this->command(['--dry-run' => true]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('nothing was changed', $output);
        self::assertStringContainsString('default', $output);
        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
    }

    public function test_shared_tenancy_needs_to_be_told_which_tenants(): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);

        [$exit, $output] = $this->command([]);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('--tenant or --all-tenants', $output);
    }

    public function test_a_limit_of_zero_is_rejected(): void
    {
        [$exit, $output] = $this->command(['--limit' => '0']);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('--limit', $output);
    }

    public function test_an_unknown_target_is_rejected(): void
    {
        [$exit, $output] = $this->command(['--target' => 'queue']);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('--target', $output);
    }

    #[DataProvider('engines')]
    public function test_the_inbox_target_takes_back_inbox_messages_only(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$delivery] = $this->pending($db);
        $this->claimOne();
        $this->expireLease($db, $delivery);
        $message = $this->insertInboxMessage($db);
        $this->application()->make(ClaimStrategyFactory::class)->for($this->tenant())->claimInbox($this->tenant(), new ClaimRequest(1, 60, 'w'));
        $db->table('inbox_messages')->where('id', $message)->update(['lease_expires_at' => self::LONG_AGO]);

        [$exit, $output] = $this->command(['--target' => 'inbox', '--json' => true]);

        self::assertSame(0, $exit, $output);
        self::assertSame('pending', $db->table('inbox_messages')->where('id', $message)->value('status'));
        self::assertSame('in_flight', $this->delivery($db, $delivery)['status'], 'deliveries are left alone');
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['targets']);
        self::assertSame(['inbox'], array_keys($decoded['targets']));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function command(array $options): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call('outbox:recover-expired', $options), $kernel->output()];
    }
}
