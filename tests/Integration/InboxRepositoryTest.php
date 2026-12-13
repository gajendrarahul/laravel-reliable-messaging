<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxCompletion;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** The lease guards every write: a worker that lost its lease changes nothing. */
final class InboxRepositoryTest extends InboxTestCase
{
    private const OTHER_LEASE = '0192b7f0-0000-7000-8000-0000000000aa';

    /**
     * @param  \Closure(): mixed  $work
     */
    private function inTransaction(\Closure $work): mixed
    {
        return $this->application()->make(TransactionRunner::class)->run($this->tenant(), $work);
    }

    private function lock(string $id, LeaseToken $lease, string $tenant = 'default'): ?InboxMessage
    {
        $scope = $this->tenant($tenant);
        $message = $this->inTransaction(fn () => $this->inbox()->lockForProcessing($scope, $id, $lease));
        self::assertTrue($message === null || $message instanceof InboxMessage);

        return $message;
    }

    #[DataProvider('engines')]
    public function test_beginning_a_run_counts_it_and_renews_the_lease(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $db->table('inbox_messages')->where('id', $id)->update(['lease_expires_at' => '2030-01-01 00:00:00']);

        $attempt = $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 120);

        self::assertSame(1, $attempt);
        $row = $this->inboxRow($db, $id);
        self::assertEquals(1, $row['attempt_count']);
        self::assertNotNull($row['attempt_started_at']);
        self::assertEqualsWithDelta(120, $this->seconds($row['lease_expires_at']) - $this->seconds($row['attempt_started_at']), 1);
        self::assertSame(2, $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 120));
    }

    #[DataProvider('engines')]
    public function test_a_run_cannot_begin_without_the_lease(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $this->claimOneInbox();

        self::assertNull($this->inbox()->beginAttempt($this->tenant(), $id, new LeaseToken(self::OTHER_LEASE), 60));
        self::assertNull($this->inbox()->beginAttempt($this->tenant('other'), $id, new LeaseToken(self::OTHER_LEASE), 60));
        self::assertEquals(0, $this->inboxRow($db, $id)['attempt_count']);
    }

    #[DataProvider('engines')]
    public function test_the_row_is_locked_and_read_only_with_the_lease_and_a_begun_run(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db, ['payload' => '{"a":1}', 'event_type' => 'invoice.paid', 'external_id' => 'ext', 'headers' => '{"user-agent":"x"}']);
        $leased = $this->claimOneInbox();
        $tenant = $this->tenant();

        // No run has begun: the processor must not be called.
        $unstarted = $this->lock($id, $leased->lease);
        self::assertNull($unstarted);

        $this->inbox()->beginAttempt($tenant, $id, $leased->lease, 60);

        $message = $this->lock($id, $leased->lease, 'default');
        self::assertNotNull($message);
        self::assertSame($id, $message->id);
        self::assertSame('{"a":1}', $message->payload);
        self::assertSame('invoice.paid', $message->eventType);
        self::assertSame('ext', $message->externalId);
        self::assertSame(['user-agent' => 'x'], $message->headers);
        self::assertSame('default', $message->tenantId);
        self::assertNull($this->lock($id, new LeaseToken(self::OTHER_LEASE)));
        self::assertNull($this->lock($id, $leased->lease, 'other'));
    }

    #[DataProvider('engines')]
    public function test_locking_outside_a_transaction_is_refused(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();

        $this->expectException(\LogicException::class);

        $this->inbox()->lockForProcessing($this->tenant(), $id, $leased->lease);
    }

    #[DataProvider('engines')]
    public function test_a_processed_message_is_finished_and_its_lease_is_gone(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        $done = $this->inbox()->complete($this->tenant(), InboxCompletion::processed($id, $leased->lease));

        self::assertTrue($done);
        $row = $this->inboxRow($db, $id);
        self::assertSame('processed', $row['status']);
        self::assertNotNull($row['processed_at']);
        self::assertNull($row['lease_token']);
        self::assertNull($row['lease_expires_at']);
        self::assertNull($row['leased_by']);
        self::assertNull($row['last_failure_code']);
        self::assertFalse($this->inbox()->complete($this->tenant(), InboxCompletion::processed($id, $leased->lease)), 'only once');
    }

    #[DataProvider('engines')]
    public function test_a_failure_with_a_delay_makes_the_message_due_later(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        $this->inbox()->complete($this->tenant(), InboxCompletion::retry($id, $leased->lease, 300, FailureClass::Transient, 'processor_exception'));

        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertSame('transient', $row['last_failure_class']);
        self::assertSame('processor_exception', $row['last_failure_code']);
        self::assertEqualsWithDelta(300, $this->seconds($row['available_at']) - $this->seconds($row['updated_at']), 2);
        self::assertNull($row['lease_token']);
        self::assertSame([], $this->claimInbox()->messages, 'not due yet');
    }

    #[DataProvider('engines')]
    public function test_a_permanent_failure_dead_letters_the_message(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        $this->inbox()->complete($this->tenant(), InboxCompletion::deadLetter($id, $leased->lease, FailureClass::Permanent, 'processor_permanent'));

        $row = $this->inboxRow($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertNotNull($row['dead_lettered_at']);
        self::assertSame('permanent', $row['last_failure_class']);
        self::assertSame('processor_permanent', $row['last_failure_code']);
    }

    #[DataProvider('engines')]
    public function test_a_skipped_message_keeps_the_reason(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        $this->inbox()->complete($this->tenant(), InboxCompletion::skipped($id, $leased->lease, 'no_processor'));

        $row = $this->inboxRow($db, $id);
        self::assertSame('skipped', $row['status']);
        self::assertNotNull($row['processed_at']);
        self::assertSame('no_processor', $row['last_failure_code']);
    }

    #[DataProvider('engines')]
    public function test_nothing_completes_without_the_lease_or_before_a_run_has_begun(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();

        self::assertFalse($this->inbox()->complete($this->tenant(), InboxCompletion::processed($id, $leased->lease)), 'no run has begun');

        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        self::assertFalse($this->inbox()->complete($this->tenant(), InboxCompletion::processed($id, new LeaseToken(self::OTHER_LEASE))));
        self::assertFalse($this->inbox()->complete($this->tenant('other'), InboxCompletion::processed($id, $leased->lease)));
        self::assertSame('processing', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_an_unstarted_message_can_be_given_back_without_using_a_run(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();

        self::assertFalse($this->inbox()->release($this->tenant(), $id, new LeaseToken(self::OTHER_LEASE)));
        self::assertTrue($this->inbox()->release($this->tenant(), $id, $leased->lease));

        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertNull($row['lease_token']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertCount(1, $this->claimInbox()->messages);
    }

    #[DataProvider('engines')]
    public function test_a_message_whose_run_has_begun_cannot_be_given_back(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        self::assertFalse($this->inbox()->release($this->tenant(), $id, $leased->lease));
        self::assertSame('processing', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_run_history_takes_its_times_from_the_message(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        $this->inbox()->complete($this->tenant(), InboxCompletion::retry($id, $leased->lease, 60, FailureClass::Transient, 'processor_exception'));

        $this->inbox()->recordAttempt($this->tenant(), new InboxAttemptRecord(
            $id, 1, InboxAttemptOutcome::TransientFailure, 'worker-a', 'App\\Handlers\\Invoice',
            FailureClass::Transient, 'processor_exception', 15, str_repeat('é', 1200),
        ));

        $attempts = $this->inboxAttempts($db, $id);
        self::assertCount(1, $attempts);
        self::assertSame('transient_failure', $attempts[0]['outcome']);
        self::assertSame('App\\Handlers\\Invoice', $attempts[0]['processor']);
        self::assertSame('worker-a', $attempts[0]['worker_id']);
        self::assertEquals(15, $attempts[0]['duration_ms']);
        self::assertSame(1000, mb_strlen($this->text($attempts[0]['error_message'])));
        self::assertNotNull($attempts[0]['started_at']);
        self::assertNotNull($attempts[0]['next_available_at']);
        self::assertSame($this->inboxRow($db, $id)['available_at'], $attempts[0]['next_available_at']);
    }

    #[DataProvider('engines')]
    public function test_a_processed_run_has_no_next_time(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        $this->inbox()->complete($this->tenant(), InboxCompletion::processed($id, $leased->lease));

        $this->inbox()->recordAttempt($this->tenant(), new InboxAttemptRecord($id, 1, InboxAttemptOutcome::Processed, 'worker-a'));

        self::assertNull($this->inboxAttempts($db, $id)[0]['next_available_at']);
    }

    /**
     * @return list<string> ids of dead letters, oldest first
     */
    private function deadLetters(Connection $db, int $count, string $tenant = 'default'): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->insertInboxMessage($db, [
                'tenant_id' => $tenant,
                'status' => 'dead_lettered',
                'attempt_count' => 3,
                'max_attempts' => 3,
                'last_failure_class' => 'permanent',
                'last_failure_code' => 'processor_permanent',
                'dead_lettered_at' => sprintf('2026-01-01 00:00:%02d', $i),
                'event_type' => $i % 2 === 0 ? 'invoice.paid' : 'invoice.void',
                'source' => $i < 2 ? 'stripe' : 'github',
            ]);
        }

        return $ids;
    }

    #[DataProvider('engines')]
    public function test_dead_letters_are_listed_oldest_first_with_the_reason_of_the_last_run(string $server): void
    {
        $db = $this->inboxDatabase($server);
        [$first, $second] = $this->deadLetters($db, 2);
        $this->insertInboxMessage($db, ['status' => 'processed']);
        $this->deadLetters($db, 1, 'other');
        $this->inbox()->recordAttempt($this->tenant(), new InboxAttemptRecord($first, 3, InboxAttemptOutcome::PermanentFailure, 'w', null, FailureClass::Permanent, 'processor_permanent', 1, 'bad amount'));

        $list = $this->inbox()->findDeadLetters($this->tenant(), new InboxDeadLetterFilter, 10);

        self::assertSame([$first, $second], array_map(static fn ($d): string => $d->id, $list));
        self::assertSame('bad amount', $list[0]->errorMessage);
        self::assertNull($list[1]->errorMessage);
        self::assertSame(FailureClass::Permanent, $list[0]->failureClass);
        self::assertSame('processor_permanent', $list[0]->failureCode);
        self::assertSame(3, $list[0]->attemptCount);
        self::assertSame('stripe', $list[0]->source);
    }

    #[DataProvider('engines')]
    public function test_dead_letters_can_be_filtered_and_paged(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $ids = $this->deadLetters($db, 4);
        $tenant = $this->tenant();
        $ids_of = static fn (array $list): array => array_map(static fn ($d): string => $d->id, $list);

        self::assertSame([$ids[2], $ids[3]], $ids_of($this->inbox()->findDeadLetters($tenant, new InboxDeadLetterFilter(source: 'github'), 10)));
        self::assertSame([$ids[1], $ids[3]], $ids_of($this->inbox()->findDeadLetters($tenant, new InboxDeadLetterFilter(eventType: 'invoice.void'), 10)));
        self::assertSame([], $this->inbox()->findDeadLetters($tenant, new InboxDeadLetterFilter(failureCode: 'db_deadlock'), 10));
        self::assertSame([$ids[1], $ids[2]], $ids_of($this->inbox()->findDeadLetters(
            $tenant,
            new InboxDeadLetterFilter(since: new \DateTimeImmutable('2026-01-01 00:00:01', new \DateTimeZone('UTC')), until: new \DateTimeImmutable('2026-01-01 00:00:03', new \DateTimeZone('UTC'))),
            10,
        )));

        $page = $this->inbox()->findDeadLetters($tenant, new InboxDeadLetterFilter, 2);
        $next = $this->inbox()->findDeadLetters($tenant, new InboxDeadLetterFilter, 2, new InboxDeadLetterCursor($page[1]->deadLetteredAt, $page[1]->id));

        self::assertSame([$ids[0], $ids[1]], $ids_of($page));
        self::assertSame([$ids[2], $ids[3]], $ids_of($next));
    }

    #[DataProvider('engines')]
    public function test_a_replay_puts_a_dead_letter_back_with_room_for_more_runs_and_keeps_its_history(string $server): void
    {
        $db = $this->inboxDatabase($server);
        [$id] = $this->deadLetters($db, 1);

        self::assertTrue($this->inbox()->replay($this->tenant(), $id, 5, 0));

        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals(8, $row['max_attempts']);
        self::assertEquals(3, $row['attempt_count']);
        self::assertEquals(1, $row['replay_count']);
        self::assertNull($row['dead_lettered_at']);
        self::assertFalse($this->inbox()->replay($this->tenant(), $id, 5, 0), 'it is no longer dead-lettered');
        self::assertCount(1, $this->claimInbox()->messages);
    }

    #[DataProvider('engines')]
    public function test_a_replay_can_wait(string $server): void
    {
        $db = $this->inboxDatabase($server);
        [$id] = $this->deadLetters($db, 1);

        $this->inbox()->replay($this->tenant(), $id, 1, 600);

        self::assertEqualsWithDelta(600, $this->seconds($this->inboxRow($db, $id)['available_at']) - $this->seconds($this->inboxRow($db, $id)['updated_at']), 2);
        self::assertSame([], $this->claimInbox()->messages);
    }

    #[DataProvider('engines')]
    public function test_a_discarded_dead_letter_is_finished_for_good(string $server): void
    {
        $db = $this->inboxDatabase($server);
        [$id] = $this->deadLetters($db, 1);

        self::assertFalse($this->inbox()->discard($this->tenant('other'), $id));
        self::assertTrue($this->inbox()->discard($this->tenant(), $id));
        self::assertFalse($this->inbox()->discard($this->tenant(), $id));

        $row = $this->inboxRow($db, $id);
        self::assertSame('skipped', $row['status']);
        self::assertNotNull($row['processed_at']);
        self::assertSame([], $this->inbox()->findDeadLetters($this->tenant(), new InboxDeadLetterFilter, 10));
    }

    #[DataProvider('engines')]
    public function test_dead_letters_are_locked_and_the_tenants_that_have_them_are_listed(string $server): void
    {
        $db = $this->inboxDatabase($server);
        [$a, $b] = $this->deadLetters($db, 2);
        $this->deadLetters($db, 1, 'zeta');
        $processed = $this->insertInboxMessage($db, ['status' => 'processed']);

        $locked = $this->inTransaction(fn () => $this->inbox()->lockDeadLetters($this->tenant(), [$b, $processed, $a]));

        self::assertSame([$a, $b], $locked);
        self::assertSame(['default', 'zeta'], $this->inbox()->tenantsWithDeadLetters($this->tenant()));
    }

    #[DataProvider('engines')]
    public function test_prune_removes_finished_messages_with_their_history_and_nothing_else(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $old = $this->insertInboxMessage($db, ['status' => 'processed', 'processed_at' => '2026-01-01 00:00:00']);
        $this->insertInboxMessage($db, ['status' => 'skipped', 'processed_at' => '2026-01-01 00:00:01']);
        $recent = $this->insertInboxMessage($db, ['status' => 'processed', 'processed_at' => '2026-03-01 00:00:00']);
        $dead = $this->insertInboxMessage($db, ['status' => 'dead_lettered', 'dead_lettered_at' => '2026-01-01 00:00:00']);
        $pending = $this->insertInboxMessage($db);
        $otherTenant = $this->insertInboxMessage($db, ['tenant_id' => 'other', 'status' => 'processed', 'processed_at' => '2026-01-01 00:00:00']);
        $this->inbox()->recordAttempt($this->tenant(), new InboxAttemptRecord($old, 1, InboxAttemptOutcome::Processed, 'w'));
        $cutoff = new \DateTimeImmutable('2026-02-01 00:00:00', new \DateTimeZone('UTC'));

        $deleted = $this->inTransaction(fn () => $this->inbox()->prune($this->tenant(), $cutoff, 100, ['default']));

        self::assertSame(2, $deleted);
        self::assertEqualsCanonicalizing([$recent, $dead, $pending, $otherTenant], $db->table('inbox_messages')->pluck('id')->all());
        self::assertSame(0, $db->table('inbox_attempts')->count());
    }

    #[DataProvider('engines')]
    public function test_prune_stops_at_the_limit(string $server): void
    {
        $db = $this->inboxDatabase($server);

        for ($i = 0; $i < 5; $i++) {
            $this->insertInboxMessage($db, ['status' => 'processed', 'processed_at' => sprintf('2026-01-01 00:00:%02d', $i)]);
        }
        $cutoff = new \DateTimeImmutable('2026-02-01 00:00:00', new \DateTimeZone('UTC'));

        self::assertSame(3, $this->inTransaction(fn () => $this->inbox()->prune($this->tenant(), $cutoff, 3, null)));
        self::assertSame(2, $db->table('inbox_messages')->count());
    }
}
