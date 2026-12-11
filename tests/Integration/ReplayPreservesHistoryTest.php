<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryReplayed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageCompleted;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReplayPreservesHistoryTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_a_replayed_delivery_keeps_its_history_and_carries_on_counting(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db, 1, ['max_attempts' => 2]);

        foreach ([1, 2] as $ignored) {
            $this->makeDue($db, $id);
            $this->transport->willReturn(TransportResult::response(503));
            $this->deliver($this->claimOne());
        }

        $before = $this->attempts($db, $id);

        $result = $this->manager()->replayOutbound($this->tenant(), $this->ids([$id]), 'user:7', 'receiver is back', 3);

        self::assertSame([[$id], 0], [$this->values($result->replayed), $result->skipped()]);
        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals([2, 5, 1], [$row['attempt_count'], $row['max_attempts'], $row['replay_count']]);
        self::assertNull($row['dead_lettered_at']);
        self::assertSame($before, $this->attempts($db, $id));
        self::assertSame('pending', $this->messageStatusOf($db, $id));
        $replayed = $this->published(DeliveryReplayed::class)[0];
        self::assertSame(['user:7', 'receiver is back', 3], [$replayed->actor, $replayed->reason, $replayed->attemptBudget]);

        $this->deliver($this->claimOne());

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertEquals([1, 2, 3], array_column($this->attempts($db, $id), 'attempt_number'));
        self::assertSame('completed', $this->messageStatusOf($db, $id));
        self::assertCount(1, $this->published(MessageCompleted::class));
    }

    #[DataProvider('engines')]
    public function test_without_a_budget_it_gets_the_configured_number_of_attempts(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db, null, ['attempt_count' => 4, 'max_attempts' => 4]);

        $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'again');

        self::assertEquals(16, $this->delivery($db, $id)['max_attempts']);
    }

    #[DataProvider('engines')]
    public function test_a_filter_replays_the_oldest_up_to_the_limit(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->deadLetters($db, 130);

        $result = $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'again', limit: 110);

        self::assertSame(array_slice($ids, 0, 110), $this->values($result->replayed));
        self::assertSame(20, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
    }

    #[DataProvider('engines')]
    public function test_only_dead_letters_are_replayed(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$waiting] = $this->pending($db);
        $dead = $this->deadLetter($db);
        $elsewhere = $this->deadLetter($db, null, ['tenant_id' => 'other']);

        $result = $this->manager()->replayOutbound($this->tenant(), $this->ids([$waiting, $dead, $elsewhere]), 'user:7', 'again');

        self::assertSame([$dead], $this->values($result->replayed));
        self::assertSame(2, $result->skipped());
        self::assertEquals(0, $this->delivery($db, $waiting)['replay_count']);
        self::assertSame('dead_lettered', $this->delivery($db, $elsewhere)['status']);
    }

    #[DataProvider('engines')]
    public function test_dead_letters_of_an_archived_endpoint_stay_where_they_are(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $archived = $this->deadLetter($db, $this->insertEndpoint($db, ['archived_at' => '2026-01-01 00:00:00', 'enabled' => false]));
        $live = $this->deadLetter($db);

        $result = $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'again');

        self::assertSame([$live], $this->values($result->replayed));
        self::assertSame(1, $result->archivedEndpoint);
        self::assertSame('dead_lettered', $this->delivery($db, $archived)['status']);
    }
}
