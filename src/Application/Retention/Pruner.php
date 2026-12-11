<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Retention;

use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Retention\PruneCounts;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Deletes old finished messages with their deliveries and attempts, a chunk at a
 * time so that no transaction holds locks for long. Messages still being worked
 * on are never touched, and neither is the audit log.
 */
final class Pruner
{
    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly MessageRepository $messages,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  TenantContext  $scope  chooses the database
     * @param  list<string>|null  $tenants  null means every tenant in it
     * @param  int  $deadline  stop when Clock::monotonicNanos() reaches this
     */
    public function prune(TenantContext $scope, PruneRequest $request, ?array $tenants, int $deadline): PruneReport
    {
        $completedBefore = $this->daysAgo($request->deliveredDays);
        $deadBefore = $request->deadLetterDays === null ? null : $this->daysAgo($request->deadLetterDays);

        if ($request->dryRun) {
            return new PruneReport(new PruneCounts($this->messages->countPrunable($scope, $completedBefore, $deadBefore, $tenants)));
        }

        $passes = [fn (): PruneCounts => $this->messages->pruneCompleted($scope, $completedBefore, $request->chunk, $tenants)];

        if ($deadBefore !== null) {
            $passes[] = fn (): PruneCounts => $this->messages->pruneDeadLettered($scope, $deadBefore, $request->chunk, $tenants);
        }

        $total = new PruneCounts;

        foreach ($passes as $pass) {
            do {
                if ($this->clock->monotonicNanos() >= $deadline) {
                    return new PruneReport($total, true);
                }

                $deleted = $this->transactions->run($scope, static fn (): PruneCounts => $pass());
                $total = $total->plus($deleted);
                $more = $deleted->messages === $request->chunk;

                if ($more) {
                    usleep($request->sleepMs * 1000);
                }
            } while ($more);
        }

        return new PruneReport($total);
    }

    private function daysAgo(int $days): \DateTimeImmutable
    {
        return $this->clock->now()->modify("-{$days} days");
    }
}
