<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Illuminate\Database\Connection;
use Ramsey\Uuid\Uuid;

/**
 * A migrated database, for tests that claim deliveries.
 * Time is moved by rewriting rows, because LRM compares database time.
 */
abstract class DispatchTestCase extends EndpointTestCase
{
    protected const LONG_AGO = '2000-01-01 00:00:00';

    protected function dispatchDatabase(string $server): Connection
    {
        return $this->recordingDatabase($server);
    }

    /**
     * Messages with one pending delivery each, all for one new endpoint, due in
     * the order returned.
     *
     * @param  array<string, mixed>  $delivery  columns of every delivery
     * @return list<string> delivery ids
     */
    protected function pending(Connection $db, int $count = 1, array $delivery = [], ?string $endpoint = null): array
    {
        $tenant = $delivery['tenant_id'] ?? 'default';
        $endpoint ??= $this->insertEndpoint($db, ['tenant_id' => $tenant]);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $message = $this->insertMessage($db, ['tenant_id' => $tenant]);
            $ids[] = $this->insertDelivery($db, $message, $endpoint, $delivery + [
                'available_at' => sprintf('2026-01-01 00:%02d:%02d', intdiv($i, 60), $i % 60),
            ]);
        }

        return $ids;
    }

    /**
     * Many pending deliveries, inserted quickly.
     *
     * @return list<string> delivery ids
     */
    protected function bulk(Connection $db, int $count, string $endpoint, string $status = 'pending'): array
    {
        $ids = [];

        foreach (array_chunk(range(1, $count), 500) as $chunk) {
            $messages = [];
            $deliveries = [];

            foreach ($chunk as $ignored) {
                $message = Uuid::uuid7()->toString();
                $ids[] = $delivery = Uuid::uuid7()->toString();
                $messages[] = [
                    'id' => $message, 'tenant_id' => 'default', 'producer' => 'app', 'event_type' => 'order.placed',
                    'aggregate_type' => 'order', 'aggregate_id' => '1', 'payload' => '{}',
                    'payload_hash' => str_repeat('a', 64), 'payload_bytes' => 2, 'correlation_id' => 'correlation',
                    'occurred_at' => '2026-01-01 00:00:00',
                ];
                $deliveries[] = [
                    'id' => $delivery, 'tenant_id' => 'default', 'message_id' => $message, 'endpoint_id' => $endpoint,
                    'max_attempts' => 12, 'available_at' => '2026-01-01 00:00:00', 'endpoint_config_version' => 1,
                    'status' => $status,
                ];
            }

            $db->table('outbox_messages')->insert($messages);
            $db->table('outbox_deliveries')->insert($deliveries);
        }

        return $ids;
    }

    /**
     * @param  list<string>|null  $tenants
     * @param  list<string>  $exclude
     */
    protected function claim(int $batch = 10, string $worker = 'worker-a', ?array $tenants = null, array $exclude = []): ClaimBatch
    {
        $scope = $this->tenant();

        return $this->application()->make(ClaimStrategyFactory::class)->for($scope)->claim(
            $scope,
            ClaimTarget::Deliveries,
            new ClaimRequest($batch, 60, $worker, $tenants, $exclude),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(Connection $db, string $table, string $id): array
    {
        $row = [];

        foreach ((array) $db->table($table)->where('id', $id)->first() as $column => $value) {
            $row[(string) $column] = $value;
        }

        self::assertNotSame([], $row, "No row {$id} in {$table}.");

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    protected function delivery(Connection $db, string $id): array
    {
        return $this->row($db, 'outbox_deliveries', $id);
    }

    /** A database timestamp, as seconds. */
    protected function seconds(mixed $timestamp): float
    {
        return (float) (new \DateTimeImmutable($this->text($timestamp), new \DateTimeZone('UTC')))->format('U.u');
    }

    protected function text(mixed $value): string
    {
        self::assertIsScalar($value);

        return (string) $value;
    }
}
