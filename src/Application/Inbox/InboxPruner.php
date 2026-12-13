<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Deletes old processed and skipped inbox messages with their history, a chunk at a
 * time so that no transaction holds locks for long. Messages still waiting, being
 * processed or dead-lettered are never touched.
 *
 * What it deletes is also the deduplication window: a sender that retries after the
 * message was pruned has it processed again. Retention must exceed the sender's retry
 * horizon.
 */
final class InboxPruner
{
    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly InboxRepository $inbox,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  TenantContext  $scope  chooses the database
     * @param  list<string>|null  $tenants  null means every tenant in it
     * @param  int  $deadline  stop when Clock::monotonicNanos() reaches this
     * @return array{int, bool} how many were deleted (or would be), and whether time ran out first
     */
    public function prune(TenantContext $scope, int $processedDays, int $chunk, int $sleepMs, bool $dryRun, ?array $tenants, int $deadline): array
    {
        $before = $this->clock->now()->modify("-{$processedDays} days");

        if ($dryRun) {
            return [$this->inbox->countPrunable($scope, $before, $tenants), false];
        }

        $total = 0;

        do {
            if ($this->clock->monotonicNanos() >= $deadline) {
                return [$total, true];
            }

            $deleted = $this->transactions->run($scope, fn (): int => $this->inbox->prune($scope, $before, $chunk, $tenants));
            $total += is_int($deleted) ? $deleted : 0;
            $more = $deleted === $chunk;

            if ($more) {
                usleep($sleepMs * 1000);
            }
        } while ($more);

        return [$total, false];
    }
}
