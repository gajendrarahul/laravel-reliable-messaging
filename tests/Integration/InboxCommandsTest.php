<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReplayed;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class InboxCommandsTest extends InboxTestCase
{
    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function command(string $name, array $options = []): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call($name, $options), $kernel->output()];
    }

    /**
     * @return list<string>
     */
    private function dead(Connection $db, int $count, string $source = 'stripe'): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->insertInboxMessage($db, [
                'status' => 'dead_lettered', 'source' => $source, 'attempt_count' => 3, 'max_attempts' => 3,
                'last_failure_class' => 'permanent', 'last_failure_code' => 'processor_permanent',
                'dead_lettered_at' => sprintf('2026-01-01 00:00:%02d', $i),
            ]);
        }

        return $ids;
    }

    #[DataProvider('engines')]
    public function test_inbox_work_processes_the_inbox_and_stops_when_empty(string $server): void
    {
        $db = $this->processingDatabase($server);
        $this->insertInboxMessage($db);
        $this->insertInboxMessage($db);

        [$exit, $output] = $this->command('inbox:work', ['--stop-when-empty' => true, '--memory' => '4096']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Stopped (empty) after 2 messages: 2 processed', $output);
        self::assertSame(2, $db->table('inbox_messages')->where('status', 'processed')->count());
    }

    public function test_inbox_work_refuses_a_source_that_is_not_configured(): void
    {
        [$exit, $output] = $this->command('inbox:work', ['--source' => ['nope'], '--once' => true]);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('--source "nope"', $output);
    }

    #[DataProvider('engines')]
    public function test_retrying_dead_letters_needs_a_reason_and_puts_them_back(string $server): void
    {
        $db = $this->processingDatabase($server);
        $ids = $this->dead($db, 2);

        [$exit] = $this->command('inbox:retry-dead-letters', ['--force' => true]);
        self::assertSame(2, $exit, 'a reason is required');

        [$exit, $output] = $this->command('inbox:retry-dead-letters', ['--force' => true, '--reason' => 'fixed the processor', '--actor' => 'user:7', '--attempt-budget' => '4']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('2 replayed', $output);
        foreach ($ids as $id) {
            $row = $this->inboxRow($db, $id);
            self::assertSame('pending', $row['status']);
            self::assertEquals(7, $row['max_attempts']);
            self::assertEquals(1, $row['replay_count']);
        }
        $entry = $db->table('messaging_audit_log')->where('subject_id', $ids[0])->first();
        self::assertNotNull($entry);
        self::assertSame('inbox_message.replayed', ((array) $entry)['action']);
        self::assertSame('user:7', ((array) $entry)['actor']);
        self::assertCount(2, $this->published(InboxMessageReplayed::class));
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_and_a_filter_change_only_what_they_should(string $server): void
    {
        $db = $this->processingDatabase($server);
        $stripe = $this->dead($db, 1, 'stripe');
        $other = $this->dead($db, 1, 'other');

        [$exit, $output] = $this->command('inbox:retry-dead-letters', ['--dry-run' => true, '--reason' => 'x']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Dry run', $output);
        self::assertSame('dead_lettered', $this->inboxRow($db, $stripe[0])['status']);

        $this->command('inbox:retry-dead-letters', ['--source' => 'stripe', '--force' => true, '--reason' => 'x']);

        self::assertSame('pending', $this->inboxRow($db, $stripe[0])['status']);
        self::assertSame('dead_lettered', $this->inboxRow($db, $other[0])['status']);
    }

    #[DataProvider('engines')]
    public function test_discarding_gives_up_for_good(string $server): void
    {
        $db = $this->processingDatabase($server);
        [$id] = $this->dead($db, 1);

        [$exit, $output] = $this->command('inbox:discard-dead-letters', ['--force' => true, '--reason' => 'garbage', '--actor' => 'user:7']);

        self::assertSame(0, $exit, $output);
        self::assertSame('skipped', $this->inboxRow($db, $id)['status']);
        self::assertSame('inbox_message.discarded', ((array) $db->table('messaging_audit_log')->where('subject_id', $id)->first())['action']);
        [$exit, $output] = $this->command('inbox:retry-dead-letters', ['--force' => true, '--reason' => 'again']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('No dead letters match', $output);
    }

    #[DataProvider('engines')]
    public function test_messages_can_be_named_by_id_but_not_together_with_a_filter(string $server): void
    {
        $db = $this->processingDatabase($server);
        [$a, $b] = $this->dead($db, 2);

        [$exit, $output] = $this->command('inbox:discard-dead-letters', ['ids' => [$a], '--source' => 'stripe', '--reason' => 'x', '--force' => true]);
        self::assertSame(2, $exit, $output);

        [$exit, $output] = $this->command('inbox:discard-dead-letters', ['ids' => [$a], '--reason' => 'x', '--force' => true]);
        self::assertSame(0, $exit, $output);
        self::assertSame('skipped', $this->inboxRow($db, $a)['status']);
        self::assertSame('dead_lettered', $this->inboxRow($db, $b)['status']);
    }

    #[DataProvider('engines')]
    public function test_inbox_prune_deletes_old_finished_messages_and_warns_every_time(string $server): void
    {
        $db = $this->processingDatabase($server);
        $old = $this->insertInboxMessage($db, ['status' => 'processed', 'processed_at' => '2020-01-01 00:00:00']);
        $recent = $this->insertInboxMessage($db, ['status' => 'processed', 'processed_at' => gmdate('Y-m-d H:i:s')]);
        $dead = $this->insertInboxMessage($db, ['status' => 'dead_lettered', 'dead_lettered_at' => '2020-01-01 00:00:00']);

        [$exit, $output] = $this->command('inbox:prune', ['--dry-run' => true]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('1 messages would be deleted', $output);
        self::assertSame(3, $db->table('inbox_messages')->count());

        [$exit, $output] = $this->command('inbox:prune');

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Deleted 1 messages', $output);
        self::assertStringContainsString('processed again', $output);
        self::assertEqualsCanonicalizing([$recent, $dead], $db->table('inbox_messages')->pluck('id')->all());
        self::assertNotContains($old, $db->table('inbox_messages')->pluck('id')->all());
    }

    public function test_inbox_prune_rejects_bad_options(): void
    {
        [$exit, $output] = $this->command('inbox:prune', ['--processed-days' => '0']);

        self::assertSame(2, $exit, $output);
    }
}
