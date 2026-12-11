<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Ramsey\Uuid\Uuid;

/** Messages old and new, with history, for pruning tests. */
abstract class RetentionTestCase extends DeadLetterTestCase
{
    /**
     * A message that finished, with one delivery and one attempt.
     *
     * @param  array<string, mixed>  $message  columns of the message
     * @return string the message id
     */
    protected function finished(Connection $db, string $status = 'completed', array $message = []): string
    {
        $tenant = $message['tenant_id'] ?? 'default';
        $dead = $status === 'dead_lettered';
        $id = $this->insertMessage($db, $message + [
            'status' => $status,
            'completed_at' => $dead ? null : self::LONG_AGO,
            'updated_at' => self::LONG_AGO,
        ]);

        if ($status !== 'no_destinations') {
            $delivery = $this->insertDelivery($db, $id, $this->insertEndpoint($db, ['tenant_id' => $tenant]), [
                'tenant_id' => $tenant,
                'status' => $dead ? 'dead_lettered' : 'delivered',
                'attempt_count' => 1,
                'dead_lettered_at' => $dead ? self::LONG_AGO : null,
            ]);
            $this->attempt($db, $delivery, $tenant);
        }

        return $id;
    }

    protected function attempt(Connection $db, string $delivery, mixed $tenant = 'default'): void
    {
        $db->table('outbox_attempts')->insert([
            'id' => Uuid::uuid7()->toString(),
            'tenant_id' => $tenant,
            'delivery_id' => $delivery,
            'attempt_number' => 1,
            'outcome' => 'delivered',
            'worker_id' => 'worker-a',
            'endpoint_config_version' => 1,
            'started_at' => self::LONG_AGO,
        ]);
    }

    /**
     * @return list<string> the ids of the messages that are left
     */
    protected function messagesLeft(Connection $db): array
    {
        $ids = array_values(array_map($this->text(...), $db->table('outbox_messages')->pluck('id')->all()));
        sort($ids);

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string} exit code and output
     */
    protected function artisanCommand(string $command, array $options): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call($command, $options), $kernel->output()];
    }
}
