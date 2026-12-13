<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

/** The inbox is claimed with the same SQL as deliveries, on its own table and status. */
final class InboxClaimTest extends InboxTestCase
{
    #[DataProvider('engines')]
    public function test_due_messages_are_claimed_oldest_first_up_to_the_batch_size(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $third = $this->insertInboxMessage($db, ['available_at' => '2026-01-01 00:00:03']);
        $first = $this->insertInboxMessage($db, ['available_at' => '2026-01-01 00:00:01']);
        $second = $this->insertInboxMessage($db, ['available_at' => '2026-01-01 00:00:02']);
        $this->insertInboxMessage($db, ['available_at' => '2099-01-01 00:00:00']);
        $this->insertInboxMessage($db, ['status' => 'processed']);
        $this->insertInboxMessage($db, ['status' => 'dead_lettered']);
        $this->insertInboxMessage($db, ['status' => 'skipped']);

        self::assertSame([$first, $second], array_map(static fn ($m): string => $m->id, $this->claimInbox(2)->messages));
        self::assertSame([$third], array_map(static fn ($m): string => $m->id, $this->claimInbox(2)->messages));
        self::assertSame([], $this->claimInbox(2)->messages);
    }

    #[DataProvider('engines')]
    public function test_a_claim_leases_the_rows_without_using_an_attempt(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db, ['source' => 'stripe', 'event_type' => 'invoice.paid']);

        $batch = $this->claimInbox(10, 'host:1:abcd', null, 90);

        $row = $this->inboxRow($db, $id);
        self::assertSame('processing', $row['status']);
        self::assertSame($batch->lease->value, $row['lease_token']);
        self::assertSame('host:1:abcd', $row['leased_by']);
        self::assertSame(90.0, round($this->seconds($row['lease_expires_at']) - $this->seconds($row['claimed_at'])));
        self::assertNull($row['attempt_started_at']);
        self::assertEquals(0, $row['attempt_count']);
        $message = $batch->messages[0];
        self::assertSame($id, $message->id);
        self::assertSame('stripe', $message->source);
        self::assertSame('invoice.paid', $message->eventType);
        self::assertFalse($message->attemptStarted);
        self::assertSame(12, $message->maxAttempts);
    }

    #[DataProvider('engines')]
    public function test_the_tenant_filter_applies(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $mine = $this->insertInboxMessage($db, ['tenant_id' => 'acme']);
        $this->insertInboxMessage($db, ['tenant_id' => 'other']);

        $claimed = $this->claimInbox(10, 'worker-a', ['acme'])->messages;

        self::assertCount(1, $claimed);
        self::assertSame($mine, $claimed[0]->id);
    }

    #[DataProvider('engines')]
    public function test_deliveries_and_inbox_rows_are_never_mixed_up(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $this->insertInboxMessage($db);

        $this->expectException(\LogicException::class);

        $scope = $this->tenant();
        $this->application()->make(ClaimStrategyFactory::class)->for($scope)->claim($scope, ClaimTarget::Inbox, new ClaimRequest(1, 60, 'w'));
    }

    #[DataProvider('engines')]
    public function test_expired_leases_are_found_longest_expired_first_and_live_ones_are_not(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $recent = $this->insertInboxMessage($db);
        $old = $this->insertInboxMessage($db);
        $live = $this->insertInboxMessage($db);
        $this->claimInbox(10);
        $db->table('inbox_messages')->where('id', $old)->update(['lease_expires_at' => '2000-01-01 00:00:00']);
        $db->table('inbox_messages')->where('id', $recent)->update(['lease_expires_at' => '2000-01-02 00:00:00']);
        $this->insertInboxMessage($db, ['status' => 'pending']);
        $scope = $this->tenant();
        $strategy = $this->application()->make(ClaimStrategyFactory::class)->for($scope);

        $expired = $this->application()->make(TransactionRunner::class)->run($scope, fn (): array => $strategy->lockExpiredInbox($scope, 10));

        self::assertIsArray($expired);
        self::assertSame([$old, $recent], array_map(static fn ($m): string => $m->id, $expired));
        self::assertNotContains($live, array_map(static fn ($m): string => $m->id, $expired));
    }

    #[DataProvider('engines')]
    public function test_expired_rows_that_another_transaction_holds_are_skipped(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $held = $this->insertInboxMessage($db);
        $free = $this->insertInboxMessage($db);
        $this->claimInbox(2);
        $db->table('inbox_messages')->update(['lease_expires_at' => '2000-01-01 00:00:00']);
        $other = $this->defineConnection('lrm_other', TestServers::connection($server));
        $scope = new TenantContext('default', 'lrm_other');
        $strategy = $this->application()->make(ClaimStrategyFactory::class)->for($scope);

        $db->transaction(function () use ($db, $held, $other, $scope, $strategy, $free): void {
            // The first worker is in the middle of its processing transaction on this row.
            $db->table('inbox_messages')->where('id', $held)->lockForUpdate()->get();

            $found = $other->transaction(fn (): array => $strategy->lockExpiredInbox($scope, 10));

            self::assertSame([$free], array_map(static fn ($m): string => $m->id, $found));
        });
    }
}
