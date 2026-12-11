<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReplaySpreadTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_replayed_deliveries_are_staggered_oldest_first(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        // Two batches, so the stagger must run across them.
        $ids = $this->deadLetters($db, 120);

        $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'again', spreadSeconds: 1200);

        $delays = [];

        foreach ($ids as $id) {
            $row = $this->delivery($db, $id);
            $delays[] = (int) round($this->seconds($row['available_at']) - $this->seconds($row['updated_at']));
        }

        self::assertSame(range(0, 1190, 10), $delays);
    }

    #[DataProvider('engines')]
    public function test_without_a_spread_they_are_due_at_once(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->deadLetters($db, 3);

        $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'again');

        self::assertCount(3, $this->claim(10)->deliveries);
    }
}
