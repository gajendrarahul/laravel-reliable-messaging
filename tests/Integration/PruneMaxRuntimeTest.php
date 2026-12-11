<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\RetentionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PruneMaxRuntimeTest extends RetentionTestCase
{
    #[DataProvider('engines')]
    public function test_it_stops_at_the_time_limit_and_the_next_run_finishes(string $server): void
    {
        $db = $this->dispatchDatabase($server);

        for ($i = 0; $i < 3; $i++) {
            $this->finished($db);
        }

        // The pause after the first chunk is longer than the whole time limit.
        [$exit, $output] = $this->artisanCommand('outbox:prune', ['--chunk' => '1', '--sleep-ms' => '1100', '--max-runtime' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('with more to delete', $output);
        self::assertCount(2, $this->messagesLeft($db));

        [$exit, $output] = $this->artisanCommand('outbox:prune', []);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->messagesLeft($db));
    }
}
