<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReplayAuditTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_every_replayed_delivery_is_audited_with_who_and_why(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->deadLetters($db, 2);

        $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter(failureCode: 'http_503'), 'user:7', 'ticket 12', 4);

        $entries = $this->audited($db, 'delivery.replayed');
        $subjects = array_column($entries, 'subject_id');
        sort($subjects);
        self::assertSame($ids, $subjects);
        self::assertSame(['user:7', 'ticket 12', 'delivery'], [$entries[0]['actor'], $entries[0]['reason'], $entries[0]['subject_type']]);
        self::assertEquals(
            ['attempt_budget' => 4, 'selected_by' => ['failure_code' => 'http_503'], 'previous_failure_code' => 'http_503'],
            json_decode($this->text($entries[0]['context']), true),
        );
    }

    #[DataProvider('engines')]
    public function test_nothing_happens_without_a_reason(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db);

        foreach ([['user:7', ' '], ['', 'why']] as [$actor, $reason]) {
            try {
                $this->manager()->replayOutbound($this->tenant(), $this->ids([$id]), $actor, $reason);
                self::fail('Expected a refusal.');
            } catch (\InvalidArgumentException) {
            }
        }

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        self::assertSame([], $this->audited($db, 'delivery.replayed'));
    }

    #[DataProvider('engines')]
    public function test_replaying_twice_is_audited_once(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db);

        $this->manager()->replayOutbound($this->tenant(), $this->ids([$id]), 'user:7', 'first');
        $again = $this->manager()->replayOutbound($this->tenant(), $this->ids([$id]), 'user:8', 'second');

        self::assertSame([], $again->replayed);
        self::assertCount(1, $this->audited($db, 'delivery.replayed'));
        self::assertEquals(1, $this->delivery($db, $id)['replay_count']);
    }
}
