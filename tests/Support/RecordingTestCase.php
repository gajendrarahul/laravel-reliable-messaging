<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/** A migrated database plus an "orders" table standing in for the host's own data. */
abstract class RecordingTestCase extends IntegrationTestCase
{
    protected function recordingDatabase(string $server): Connection
    {
        $db = $this->freshDatabase($server);
        $db->getSchemaBuilder()->create('orders', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
        });

        return $db;
    }

    protected function recorder(): OutboxRecorder
    {
        return $this->application()->make(OutboxRecorder::class);
    }

    protected function recordInTransaction(Connection $db, OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage
    {
        return $db->transaction(fn (): RecordedMessage => $this->recorder()->record($event, $options));
    }

    /**
     * @return array<string, mixed> the only stored message
     */
    protected function storedMessage(Connection $db): array
    {
        $rows = $db->table('outbox_messages')->get();
        self::assertCount(1, $rows);

        $row = [];

        foreach ((array) $rows->first() as $column => $value) {
            $row[(string) $column] = $value;
        }

        return $row;
    }
}
