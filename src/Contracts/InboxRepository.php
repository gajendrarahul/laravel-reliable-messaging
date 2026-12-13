<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxCompletion;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetter;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\IngestResult;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\NewInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface InboxRepository extends TenantAwareRepository
{
    /**
     * Stores a verified request, or counts it as a duplicate of the one already
     * stored under the same key. Runs in the caller's transaction (T7), and the
     * caller answers the sender only after that commits.
     */
    public function ingest(TenantContext $tenant, NewInboxMessage $message): IngestResult;

    /**
     * Counts a run and renews the lease, right before the processor starts.
     * Runs in autocommit.
     *
     * @return int|null the attempt number, or null when the lease is lost
     */
    public function beginAttempt(TenantContext $tenant, string $id, LeaseToken $lease, int $leaseSeconds): ?int;

    /**
     * Locks the row the lease still names and reads it. Must run inside the
     * processing transaction; the lock lasts until it ends.
     *
     * @return InboxMessage|null null when the lease is lost: the processor must not run
     */
    public function lockForProcessing(TenantContext $tenant, string $id, LeaseToken $lease): ?InboxMessage;

    /**
     * Ends a started run, in the caller's transaction.
     *
     * @return bool false when the lease is lost; the caller must then write nothing else
     */
    public function complete(TenantContext $tenant, InboxCompletion $command): bool;

    /**
     * Gives back a message whose run has not begun. No attempt is used.
     *
     * @return bool false when the lease is lost or a run has begun
     */
    public function release(TenantContext $tenant, string $id, LeaseToken $lease): bool;

    /**
     * Writes one row of run history, in the caller's transaction. The start
     * time and the next retry time come from the message row as it now stands,
     * so write it after complete().
     */
    public function recordAttempt(TenantContext $tenant, InboxAttemptRecord $attempt): void;

    /**
     * Dead letters that match, oldest first.
     *
     * @return list<InboxDeadLetter>
     */
    public function findDeadLetters(TenantContext $tenant, InboxDeadLetterFilter $filter, int $limit, ?InboxDeadLetterCursor $after = null): array;

    /**
     * Locks those of the given messages that are still dead-lettered, in id
     * order, until the transaction ends.
     *
     * @param  list<string>  $ids
     * @return list<string> the ids that are
     */
    public function lockDeadLetters(TenantContext $tenant, array $ids): array;

    /**
     * Puts a dead letter back in the queue with room for $attemptBudget more
     * runs. Its history and run count stay.
     *
     * @return bool false when it is no longer dead-lettered
     */
    public function replay(TenantContext $tenant, string $id, int $attemptBudget, int $delaySeconds): bool;

    /**
     * Marks a dead letter as skipped for good.
     *
     * @return bool false when it is no longer dead-lettered
     */
    public function discard(TenantContext $tenant, string $id): bool;

    /**
     * Every tenant in this database that has dead letters.
     *
     * @return list<string>
     */
    public function tenantsWithDeadLetters(TenantContext $scope): array;

    /**
     * Deletes up to $limit messages that finished before $before, with their
     * history. Runs in the caller's transaction.
     *
     * @param  list<string>|null  $tenants  null means every tenant in this database
     * @return int how many messages were deleted
     */
    public function prune(TenantContext $scope, \DateTimeImmutable $before, int $limit, ?array $tenants = null): int;

    /**
     * How many messages prune() would delete, without a limit.
     *
     * @param  list<string>|null  $tenants  null means every tenant in this database
     */
    public function countPrunable(TenantContext $scope, \DateTimeImmutable $before, ?array $tenants = null): int;
}
