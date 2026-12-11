<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryLeaseExpired;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecoveryAbandonedTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_started_attempt_is_recorded_as_abandoned_and_retried(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->abandonedDelivery($db);
        $started = $this->delivery($db, $id)['attempt_started_at'];

        $counts = $this->recover();

        self::assertSame(1, $counts->total(RecoveryCounts::RETRIED));
        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame(['transient', 'lease_expired'], [$row['last_failure_class'], $row['last_failure_code']]);
        self::assertGreaterThan($this->seconds($row['updated_at']), $this->seconds($row['available_at']));

        $attempt = $this->attempts($db, $id)[0];
        self::assertSame('abandoned', $attempt['outcome']);
        self::assertEquals(1, $attempt['attempt_number']);
        self::assertSame('dead-worker', $attempt['worker_id']);
        self::assertSame($started, $attempt['started_at']);
        self::assertNull($attempt['duration_ms']);
        self::assertSame($row['available_at'], $attempt['next_available_at']);
        self::assertTrue($this->published(DeliveryLeaseExpired::class)[0]->attemptStarted);
    }

    #[DataProvider('engines')]
    public function test_an_abandoned_last_attempt_dead_letters_the_delivery_and_settles_the_message(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->abandonedDelivery($db, ['max_attempts' => 1]);

        self::assertSame(1, $this->recover()->total(RecoveryCounts::DEAD));

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        self::assertSame('dead_lettered', $this->messageStatusOf($db, $id));
        self::assertNull($this->attempts($db, $id)[0]['next_available_at']);
    }

    #[DataProvider('engines')]
    public function test_running_recovery_again_records_nothing_twice(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->abandonedDelivery($db);

        $this->recover();

        self::assertTrue($this->recover()->isEmpty());
        self::assertCount(1, $this->attempts($db, $id));
    }

    #[DataProvider('engines')]
    public function test_a_manual_run_is_audited(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->abandonedDelivery($db);

        $this->recover(new RecoveryRequest(100, actor: 'user:7'));

        $audit = $db->table('messaging_audit_log')->where('subject_id', $id)->first();
        self::assertNotNull($audit);
        $audit = (array) $audit;
        self::assertSame(['lease.recovered_manually', 'delivery', 'user:7'], [$audit['action'], $audit['subject_type'], $audit['actor']]);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function abandonedDelivery(Connection $db, array $columns = []): string
    {
        [$id] = $this->pending($db, 1, $columns);
        $delivery = $this->claim(1, 'dead-worker')->deliveries[0];
        $this->deliveries()->beginAttempt($this->tenant(), $delivery->id, $delivery->lease, 60);
        $this->expireLease($db, $id);

        return $id;
    }
}
