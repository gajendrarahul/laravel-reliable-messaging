<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\DeadLetters;

use Gajendrarahul\ReliableMessaging\Application\Recording\RecordingConnection;
use Gajendrarahul\ReliableMessaging\Application\SettlementEvents;
use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\AttemptView;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadDelivery;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterView;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DiscardResult;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\Page;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\ReplayResult;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\SpreadCalculator;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryReplayed;

/**
 * Looks at dead letters, and replays or discards them. Every change is audited
 * with who did it and why. Do not call it inside your own database transaction.
 *
 * $actor says who is acting, for the audit log, for example "user:42".
 */
final class DeadLetterManager
{
    /** The most one call replays or discards. */
    public const MAX_LIMIT = 10_000;

    public const MAX_PAGE = 1000;

    public const MAX_ATTEMPT_BUDGET = 50;

    public const MAX_SPREAD_SECONDS = 604_800;

    /** Deliveries changed in one transaction. */
    private const BATCH = 100;

    private const DISCARDED = 'dead_letter_discarded';

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly RecordingConnection $connections,
        private readonly DeliveryRepository $deliveries,
        private readonly AttemptRepository $attempts,
        private readonly MessageRepository $messages,
        private readonly EndpointRepository $endpoints,
        private readonly AuditLog $audit,
        private readonly Clock $clock,
        private readonly int $defaultAttemptBudget,
    ) {}

    /**
     * Dead letters, oldest first.
     *
     * @param  string|null  $cursor  the nextCursor of the previous page
     * @return Page<DeadLetterView>
     */
    public function outbound(TenantContext $tenant, ?DeadLetterFilter $filter = null, int $limit = 100, ?string $cursor = null): Page
    {
        $this->requireBetween('limit', $limit, 1, self::MAX_PAGE);

        // One more than asked for shows whether there is a next page.
        $found = $this->deliveries->findDeadLetters(
            $this->onItsConnection($tenant),
            $filter ?? new DeadLetterFilter,
            $limit + 1,
            $cursor === null ? null : DeadLetterCursor::decode($cursor),
        );

        if (count($found) <= $limit) {
            return new Page($found, null);
        }

        $items = array_slice($found, 0, $limit);
        $last = $items[$limit - 1];

        return new Page($items, (new DeadLetterCursor($last->deadLetteredAt, $last->deliveryId))->encode());
    }

    /**
     * Every attempt of a delivery, in order.
     *
     * @return list<AttemptView>
     */
    public function outboundAttempts(TenantContext $tenant, DeliveryId $delivery): array
    {
        return $this->attempts->history($this->onItsConnection($tenant), $delivery);
    }

    /**
     * The message's payload, as the JSON text that was recorded. It is separate
     * from the lists so that payloads do not end up on screens or in logs by
     * accident.
     */
    public function payload(TenantContext $tenant, MessageId $message): string
    {
        return $this->messages->find($this->onItsConnection($tenant), $message)->payload
            ?? throw new \InvalidArgumentException('This tenant has no message with this id.');
    }

    /**
     * Puts dead letters back in the queue. Their history is kept, and attempt
     * numbers carry on from where they stopped. Dead letters of an archived
     * endpoint are left alone, because they could only be cancelled.
     *
     * @param  list<DeliveryId>|DeadLetterFilter  $selection
     * @param  int|null  $attemptBudget  further attempts allowed; null = retry.max_attempts
     * @param  int  $spreadSeconds  stagger them over this long, so the receiver is not flooded
     * @param  int  $limit  the most to replay, oldest first
     */
    public function replayOutbound(
        TenantContext $tenant,
        array|DeadLetterFilter $selection,
        string $actor,
        string $reason,
        ?int $attemptBudget = null,
        int $spreadSeconds = 0,
        int $limit = 1000,
    ): ReplayResult {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);
        $this->requireText('reason', $reason, 1000);
        $budget = $attemptBudget ?? $this->defaultAttemptBudget;
        $this->requireBetween('attemptBudget', $budget, 1, self::MAX_ATTEMPT_BUDGET);
        $this->requireBetween('spreadSeconds', $spreadSeconds, 0, self::MAX_SPREAD_SECONDS);

        $selected = $this->select($tenant, $selection, $limit);
        $count = count($selected);
        $replayed = [];
        $archived = 0;

        foreach (array_chunk($selected, self::BATCH, true) as $batch) {
            [$done, $left] = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $batch, $selection, $actor, $reason, $budget, $count, $spreadSeconds): array {
                $position = [];
                foreach ($batch as $index => $id) {
                    $position[$id->value] = $index;
                }

                $done = [];
                $left = 0;
                $changed = [];
                $archivedEndpoints = [];

                foreach ($this->deliveries->lockDeadLetters($tenant, array_values($batch)) as $dead) {
                    $endpoint = $dead->endpointId->value;
                    $archivedEndpoints[$endpoint] ??= $this->endpoints->find($tenant, $dead->endpointId)?->archivedAt !== null;

                    if ($archivedEndpoints[$endpoint]) {
                        $left++;

                        continue;
                    }

                    $index = $position[$dead->id->value];

                    if (! $this->deliveries->replay($tenant, $dead->id, $budget, SpreadCalculator::delaySeconds($index, $count, $spreadSeconds))) {
                        continue;
                    }

                    $this->note($tenant, 'delivery.replayed', $dead, $actor, $reason, $selection, ['attempt_budget' => $budget]);
                    $events->raise(new DeliveryReplayed(
                        $tenant->tenantId,
                        $this->clock->now(),
                        $dead->messageId->value,
                        $dead->id->value,
                        $endpoint,
                        $actor,
                        $reason,
                        $budget,
                    ));

                    $done[$index] = $dead->id;
                    $changed[$dead->messageId->value] = $dead->messageId;
                }

                $this->settle($tenant, $changed, $events);
                ksort($done);

                return [array_values($done), $left];
            });

            array_push($replayed, ...$done);
            $archived += $left;
        }

        return new ReplayResult($count, $replayed, $archived);
    }

    /**
     * Gives up on dead letters for good: they are cancelled and can never be
     * replayed.
     *
     * @param  list<DeliveryId>|DeadLetterFilter  $selection
     * @param  int  $limit  the most to discard, oldest first
     */
    public function discardOutbound(
        TenantContext $tenant,
        array|DeadLetterFilter $selection,
        string $actor,
        string $reason,
        int $limit = 1000,
    ): DiscardResult {
        $tenant = $this->onItsConnection($tenant);
        $this->requireText('actor', $actor, 191);
        $this->requireText('reason', $reason, 1000);

        $selected = $this->select($tenant, $selection, $limit);
        $discarded = [];

        foreach (array_chunk($selected, self::BATCH) as $batch) {
            $done = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $batch, $selection, $actor, $reason): array {
                $done = [];
                $changed = [];

                foreach ($this->deliveries->lockDeadLetters($tenant, $batch) as $dead) {
                    if (! $this->deliveries->discard($tenant, $dead->id)) {
                        continue;
                    }

                    $this->note($tenant, 'delivery.discarded', $dead, $actor, $reason, $selection);
                    $events->raise(new DeliveryCancelled(
                        $tenant->tenantId,
                        $this->clock->now(),
                        $dead->messageId->value,
                        $dead->id->value,
                        $dead->endpointId->value,
                        self::DISCARDED,
                        $actor,
                    ));

                    $done[] = $dead->id;
                    $changed[$dead->messageId->value] = $dead->messageId;
                }

                $this->settle($tenant, $changed, $events);

                return $done;
            });

            array_push($discarded, ...$done);
        }

        return new DiscardResult(count($selected), $discarded);
    }

    /**
     * What replayOutbound() or discardOutbound() would act on. Changes nothing.
     *
     * @param  list<DeliveryId>|DeadLetterFilter  $selection
     * @return list<DeliveryId> oldest first when selected by filter
     */
    public function select(TenantContext $tenant, array|DeadLetterFilter $selection, int $limit = 1000): array
    {
        $tenant = $this->onItsConnection($tenant);
        $this->requireBetween('limit', $limit, 1, self::MAX_LIMIT);

        if (is_array($selection)) {
            $unique = [];
            foreach ($selection as $id) {
                $unique[$id->value] = $id;
            }

            if (count($unique) > $limit) {
                throw new \InvalidArgumentException("More deliveries were given than the limit of {$limit}.");
            }

            return array_values($unique);
        }

        $ids = [];
        $after = null;

        do {
            $size = min(self::MAX_PAGE, $limit - count($ids));
            $found = $this->deliveries->findDeadLetters($tenant, $selection, $size, $after);

            foreach ($found as $view) {
                $ids[] = $view->deliveryId;
                $after = new DeadLetterCursor($view->deadLetteredAt, $view->deliveryId);
            }
        } while (count($found) === $size && count($ids) < $limit);

        return $ids;
    }

    /**
     * @param  list<DeliveryId>|DeadLetterFilter  $selection
     * @param  array<string, mixed>  $context
     */
    private function note(
        TenantContext $tenant,
        string $action,
        DeadDelivery $dead,
        string $actor,
        string $reason,
        array|DeadLetterFilter $selection,
        array $context = [],
    ): void {
        $this->audit->record($tenant, new AuditEntry($action, 'delivery', $dead->id->value, $actor, $reason, $context + [
            'selected_by' => is_array($selection) ? 'ids' : (object) $selection->toArray(),
            'previous_failure_code' => $dead->failureCode,
        ]));
    }

    /**
     * @param  array<string, MessageId>  $messages
     */
    private function settle(TenantContext $tenant, array $messages, EventBuffer $events): void
    {
        // In id order, so concurrent operations lock shared messages the same way.
        ksort($messages, SORT_STRING);

        foreach ($messages as $message) {
            SettlementEvents::raise($events, $tenant->tenantId, $message, $this->messages->settle($tenant, $message), $this->clock->now());
        }
    }

    private function onItsConnection(TenantContext $tenant): TenantContext
    {
        return new TenantContext($tenant->tenantId, $this->connections->forTenant($tenant));
    }

    private function requireText(string $field, string $value, int $maxLength): void
    {
        if (trim($value) === '' || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new \InvalidArgumentException("{$field}: use 1 to {$maxLength} characters.");
        }
    }

    private function requireBetween(string $field, int $value, int $min, int $max): void
    {
        if ($value < $min || $value > $max) {
            throw new \InvalidArgumentException("{$field} must be between {$min} and {$max}.");
        }
    }
}
