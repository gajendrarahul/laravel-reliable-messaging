<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxLeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxRunResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingMetrics;
use PHPUnit\Framework\Attributes\DataProvider;

/** The inbound side of the metrics that have a `direction` label. */
final class InboxMetricsTest extends InboxTestCase
{
    private function recorder(): RecordingMetrics
    {
        config()->set('reliable-messaging.observability.metrics_recorder', RecordingMetrics::class);
        $this->application()->singleton(RecordingMetrics::class);

        return $this->application()->make(RecordingMetrics::class);
    }

    #[DataProvider('engines')]
    public function test_expired_inbox_leases_are_counted_by_whether_the_processor_was_called(string $server): void
    {
        $metrics = $this->recorder();
        $db = $this->processingDatabase($server);
        $unstarted = $this->insertInboxMessage($db);
        $started = $this->insertInboxMessage($db, ['max_attempts' => 3]);
        $leased = $this->claimInbox()->messages;
        self::assertCount(2, $leased);

        foreach ($leased as $message) {
            if ($message->id === $started) {
                $this->inbox()->beginAttempt($this->tenant(), $started, $message->lease, 60);
            }
        }

        $db->table('inbox_messages')->whereIn('id', [$unstarted, $started])->update(['lease_expires_at' => self::LONG_AGO]);

        $this->application()->make(InboxLeaseRecovery::class)->recover($this->tenant(), new RecoveryRequest(100));

        self::assertSame(1.0, $metrics->total(MetricCatalog::LEASE_EXPIRATIONS, ['direction' => 'inbound', 'attempt_started' => 'true']));
        self::assertSame(1.0, $metrics->total(MetricCatalog::LEASE_EXPIRATIONS, ['direction' => 'inbound', 'attempt_started' => 'false']));
        self::assertSame(0.0, $metrics->total(MetricCatalog::LEASE_EXPIRATIONS, ['direction' => 'outbound', 'attempt_started' => 'true']));
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_of_recovery_counts_nothing(string $server): void
    {
        $metrics = $this->recorder();
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $this->claimOneInbox();
        $db->table('inbox_messages')->where('id', $id)->update(['lease_expires_at' => self::LONG_AGO]);

        $this->application()->make(InboxLeaseRecovery::class)->recover($this->tenant(), new RecoveryRequest(100, dryRun: true));

        self::assertSame([], $metrics->of(MetricCatalog::LEASE_EXPIRATIONS));
    }

    #[DataProvider('engines')]
    public function test_an_outcome_that_could_not_be_stored_is_an_inbound_internal_error(string $server): void
    {
        $metrics = $this->recorder();
        $db = $this->processingDatabase($server);
        $this->insertInboxMessage($db, ['max_attempts' => 3]);
        // The failure is stored as "back to pending with one run used"; the database refuses that.
        $db->statement("ALTER TABLE inbox_messages ADD CONSTRAINT lrm_test_refuse CHECK (status <> 'pending' OR attempt_count < 1)");
        ScriptedProcessor::$behaviour = static function (): never {
            throw new \RuntimeException('processor broke');
        };

        $report = $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $this->claimOneInbox(), 'worker-a');

        self::assertSame(InboxRunResult::Unrecorded, $report->result);
        self::assertSame(1.0, $metrics->total(MetricCatalog::INTERNAL_ERRORS, ['direction' => 'inbound', 'stage' => 'record_outcome']));
    }
}
