<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetter;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReplayed;

/**
 * Looking at, replaying and discarding dead-lettered inbox messages. Every change is
 * audited with who did it and why.
 */
final class InboxDeadLetterManager
{
    /** Messages changed in one transaction. */
    private const BATCH = 100;

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly InboxRepository $inbox,
        private readonly AuditLog $audit,
        private readonly Clock $clock,
        private readonly int $defaultAttemptBudget,
    ) {}

    /**
     * What replay() or discard() would act on. Changes nothing.
     *
     * @param  list<string>|InboxDeadLetterFilter  $selection  ids, or a filter
     * @return list<string> ids, oldest first when selected by filter
     */
    public function select(TenantContext $tenant, array|InboxDeadLetterFilter $selection, int $limit = 1000): array
    {
        $this->requireBetween('limit', $limit, 1, DeadLetterManager::MAX_LIMIT);

        if (is_array($selection)) {
            $unique = array_values(array_unique($selection));

            if (count($unique) > $limit) {
                throw new \InvalidArgumentException("More messages were given than the limit of {$limit}.");
            }

            return $unique;
        }

        $ids = [];
        $after = null;

        do {
            $size = min(DeadLetterManager::MAX_PAGE, $limit - count($ids));
            $found = $this->inbox->findDeadLetters($tenant, $selection, $size, $after);

            foreach ($found as $letter) {
                $ids[] = $letter->id;
                $after = new InboxDeadLetterCursor($letter->deadLetteredAt, $letter->id);
            }
        } while (count($found) === $size && count($ids) < $limit);

        return $ids;
    }

    /**
     * Dead letters, oldest first, without their payloads.
     *
     * @return list<InboxDeadLetter>
     */
    public function list(TenantContext $tenant, ?InboxDeadLetterFilter $filter = null, int $limit = 100, ?InboxDeadLetterCursor $after = null): array
    {
        $this->requireBetween('limit', $limit, 1, DeadLetterManager::MAX_PAGE);

        return $this->inbox->findDeadLetters($tenant, $filter ?? new InboxDeadLetterFilter, $limit, $after);
    }

    /**
     * Puts dead letters back in the queue with room for more runs. Their history stays.
     *
     * @param  list<string>|InboxDeadLetterFilter  $selection
     * @return list<string> the ids that were replayed
     */
    public function replay(TenantContext $tenant, array|InboxDeadLetterFilter $selection, string $actor, string $reason, ?int $attemptBudget = null, int $spreadSeconds = 0, int $limit = 1000): array
    {
        $this->requireText('actor', $actor, 191);
        $this->requireText('reason', $reason, 1000);
        $budget = $attemptBudget ?? $this->defaultAttemptBudget;
        $this->requireBetween('attemptBudget', $budget, 1, DeadLetterManager::MAX_ATTEMPT_BUDGET);
        $this->requireBetween('spreadSeconds', $spreadSeconds, 0, DeadLetterManager::MAX_SPREAD_SECONDS);

        $selected = $this->select($tenant, $selection, $limit);
        $count = count($selected);
        $replayed = [];

        foreach (array_chunk($selected, self::BATCH, true) as $batch) {
            $done = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $batch, $selection, $actor, $reason, $budget, $count, $spreadSeconds): array {
                $position = array_flip($batch);
                $done = [];

                foreach ($this->inbox->lockDeadLetters($tenant, array_values($batch)) as $id) {
                    if (! $this->inbox->replay($tenant, $id, $budget, intdiv(($position[$id]) * $spreadSeconds, max(1, $count)))) {
                        continue;
                    }

                    $this->note($tenant, 'inbox_message.replayed', $id, $actor, $reason, $selection, ['attempt_budget' => $budget]);
                    $events->raise(new InboxMessageReplayed($tenant->tenantId, $this->clock->now(), $id, $actor, $reason));
                    $done[$position[$id]] = $id;
                }

                ksort($done);

                return array_values($done);
            });

            array_push($replayed, ...$done);
        }

        return $replayed;
    }

    /**
     * Gives up on dead letters for good: they are marked skipped and can never be replayed.
     *
     * @param  list<string>|InboxDeadLetterFilter  $selection
     * @return list<string> the ids that were discarded
     */
    public function discard(TenantContext $tenant, array|InboxDeadLetterFilter $selection, string $actor, string $reason, int $limit = 1000): array
    {
        $this->requireText('actor', $actor, 191);
        $this->requireText('reason', $reason, 1000);

        $discarded = [];

        foreach (array_chunk($this->select($tenant, $selection, $limit), self::BATCH) as $batch) {
            $done = $this->transactions->run($tenant, function () use ($tenant, $batch, $selection, $actor, $reason): array {
                $done = [];

                foreach ($this->inbox->lockDeadLetters($tenant, $batch) as $id) {
                    if (! $this->inbox->discard($tenant, $id)) {
                        continue;
                    }

                    $this->note($tenant, 'inbox_message.discarded', $id, $actor, $reason, $selection);
                    $done[] = $id;
                }

                return $done;
            });

            array_push($discarded, ...$done);
        }

        return $discarded;
    }

    /**
     * @param  list<string>|InboxDeadLetterFilter  $selection
     * @param  array<string, mixed>  $context
     */
    private function note(TenantContext $tenant, string $action, string $id, string $actor, string $reason, array|InboxDeadLetterFilter $selection, array $context = []): void
    {
        $this->audit->record($tenant, new AuditEntry($action, 'inbox_message', $id, $actor, $reason, $context + [
            'selected_by' => is_array($selection) ? 'ids' : 'filter',
        ]));
    }

    private function requireText(string $field, string $value, int $maxLength): void
    {
        if (trim($value) === '' || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new \InvalidArgumentException("{$field} must be 1 to {$maxLength} characters of text.");
        }
    }

    private function requireBetween(string $field, int $value, int $min, int $max): void
    {
        if ($value < $min || $value > $max) {
            throw new \InvalidArgumentException("{$field} must be between {$min} and {$max}.");
        }
    }
}
