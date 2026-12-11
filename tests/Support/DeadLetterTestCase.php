<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Illuminate\Database\Connection;

/** A database with dead letters in it. */
abstract class DeadLetterTestCase extends DispatchTestCase
{
    /**
     * A dead-lettered delivery of its own message, settled as such.
     *
     * @param  array<string, mixed>  $delivery  columns of the delivery
     * @param  array<string, mixed>  $message  columns of the message
     * @return string the delivery id
     */
    protected function deadLetter(Connection $db, ?string $endpoint = null, array $delivery = [], array $message = []): string
    {
        $tenant = $delivery['tenant_id'] ?? 'default';
        $endpoint ??= $this->insertEndpoint($db, ['tenant_id' => $tenant]);
        $messageId = $this->insertMessage($db, $message + ['tenant_id' => $tenant, 'status' => 'dead_lettered']);

        return $this->insertDelivery($db, $messageId, $endpoint, $delivery + [
            'status' => 'dead_lettered',
            'dead_lettered_at' => '2026-02-01 00:00:00',
            'last_failure_class' => 'transient',
            'last_failure_code' => 'http_503',
        ]);
    }

    /**
     * Dead letters of one endpoint, dead-lettered one second apart, oldest first.
     *
     * @return list<string> delivery ids
     */
    protected function deadLetters(Connection $db, int $count, ?string $endpoint = null, string $tenant = 'default'): array
    {
        $endpoint ??= $this->insertEndpoint($db, ['tenant_id' => $tenant]);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->deadLetter($db, $endpoint, [
                'tenant_id' => $tenant,
                'dead_lettered_at' => sprintf('2026-02-01 %02d:%02d:%02d', intdiv($i, 3600), intdiv($i, 60) % 60, $i % 60),
            ]);
        }

        return $ids;
    }

    protected function manager(): DeadLetterManager
    {
        return $this->application()->make(DeadLetterManager::class);
    }

    /**
     * @param  list<string>  $ids
     * @return list<DeliveryId>
     */
    protected function ids(array $ids): array
    {
        return array_map(static fn (string $id): DeliveryId => new DeliveryId($id), $ids);
    }

    /**
     * @param  list<DeliveryId>  $ids
     * @return list<string>
     */
    protected function values(array $ids): array
    {
        return array_map(static fn (DeliveryId $id): string => $id->value, $ids);
    }

    /**
     * @return list<array<string, mixed>> audit rows of one action, oldest first
     */
    protected function audited(Connection $db, string $action): array
    {
        $rows = [];

        foreach ($db->table('messaging_audit_log')->where('action', $action)->orderBy('id')->get() as $row) {
            $entry = [];

            foreach ((array) $row as $column => $value) {
                $entry[(string) $column] = $value;
            }

            $rows[] = $entry;
        }

        return $rows;
    }
}
