<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\RetentionTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class PruneTest extends RetentionTestCase
{
    #[DataProvider('engines')]
    public function test_only_old_finished_messages_are_deleted_with_their_history(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->finished($db);
        $this->finished($db, 'no_destinations');
        $recent = $this->finished($db, message: ['completed_at' => gmdate('Y-m-d H:i:s')]);
        $dead = $this->finished($db, 'dead_lettered');
        $waiting = $this->waiting($db);

        [$exit, $output] = $this->prune($db, []);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Deleted 2 messages, 1 deliveries and 1 attempts.', $output);
        $this->assertLeft($db, [$recent, $dead, $waiting]);
    }

    #[DataProvider('engines')]
    public function test_old_dead_letters_go_only_when_asked_for(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->finished($db, 'dead_lettered');
        $recent = $this->finished($db, 'dead_lettered', ['updated_at' => gmdate('Y-m-d H:i:s')]);
        $waiting = $this->waiting($db);

        [$exit, $output] = $this->prune($db, ['--include-dead-letters' => true, '--dead-letter-days' => '30']);

        self::assertSame(0, $exit, $output);
        $this->assertLeft($db, [$recent, $waiting]);
    }

    #[DataProvider('engines')]
    public function test_a_message_with_a_delivery_still_to_send_is_never_deleted(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        // As it looks for an instant while one of its dead letters is being replayed.
        $message = $this->finished($db, 'dead_lettered');
        $this->insertDelivery($db, $message, $this->insertEndpoint($db));

        $this->prune($db, ['--include-dead-letters' => true, '--dead-letter-days' => '0']);

        $this->assertLeft($db, [$message]);
        self::assertSame(2, $db->table('outbox_deliveries')->count());
        self::assertSame(1, $db->table('outbox_attempts')->count());
    }

    #[DataProvider('engines')]
    public function test_it_works_through_more_than_one_chunk(string $server): void
    {
        $db = $this->dispatchDatabase($server);

        for ($i = 0; $i < 7; $i++) {
            $this->finished($db);
        }

        [, $output] = $this->prune($db, ['--chunk' => '3', '--sleep-ms' => '0']);

        self::assertStringContainsString('Deleted 7 messages, 7 deliveries and 7 attempts.', $output);
        $this->assertLeft($db, []);
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_only_counts(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = [$this->finished($db), $this->finished($db, 'dead_lettered')];

        [, $withoutDead] = $this->prune($db, ['--dry-run' => true]);
        [, $withDead] = $this->prune($db, ['--dry-run' => true, '--include-dead-letters' => true, '--dead-letter-days' => '1']);

        self::assertStringContainsString('1 messages would be deleted', $withoutDead);
        self::assertStringContainsString('2 messages would be deleted', $withDead);
        $this->assertLeft($db, $ids);
    }

    #[DataProvider('engines')]
    public function test_the_audit_log_is_never_pruned(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $message = $this->finished($db, 'dead_lettered');
        $delivery = $this->text($db->table('outbox_deliveries')->where('message_id', $message)->value('id'));
        $this->manager()->discardOutbound($this->tenant(), $this->ids([$delivery]), 'user:7', 'old');
        $db->table('outbox_messages')->update(['completed_at' => self::LONG_AGO]);

        $this->prune($db, []);

        $this->assertLeft($db, []);
        self::assertCount(1, $this->audited($db, 'delivery.discarded'));
    }

    /** An old message that is still being delivered. */
    private function waiting(Connection $db): string
    {
        $message = $this->insertMessage($db, ['updated_at' => self::LONG_AGO, 'recorded_at' => self::LONG_AGO]);
        $this->insertDelivery($db, $message, $this->insertEndpoint($db));

        return $message;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function prune(Connection $db, array $options): array
    {
        $open = $this->openDeliveries($db);
        $result = $this->artisanCommand('outbox:prune', $options);
        // Whatever it was asked to do, nothing still to be sent is gone.
        self::assertSame($open, $this->openDeliveries($db));

        return $result;
    }

    private function openDeliveries(Connection $db): int
    {
        return $db->table('outbox_deliveries')->whereIn('status', ['pending', 'in_flight'])->count();
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertLeft(Connection $db, array $expected): void
    {
        sort($expected);
        self::assertSame($expected, $this->messagesLeft($db));
    }
}
