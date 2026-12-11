<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\OutboxTransactionRequired;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecordWithoutTransactionThrowsTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_recording_outside_a_transaction_is_refused_and_writes_nothing(string $server): void
    {
        $db = $this->recordingDatabase($server);

        try {
            $this->recorder()->record(new SampleEvent);
            self::fail('Expected OutboxTransactionRequired.');
        } catch (OutboxTransactionRequired $e) {
            self::assertStringContainsString('"lrm"', $e->getMessage());
        }

        self::assertSame(0, $db->table('outbox_messages')->count());
    }
}
