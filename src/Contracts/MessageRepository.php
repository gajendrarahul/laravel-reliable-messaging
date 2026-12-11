<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageDraft;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\Settlement;
use Gajendrarahul\ReliableMessaging\Domain\Message\StoredMessageRef;
use Gajendrarahul\ReliableMessaging\Domain\Message\UnsettledMessage;
use Gajendrarahul\ReliableMessaging\Domain\Retention\PruneCounts;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface MessageRepository extends TenantAwareRepository
{
    /**
     * Inserts the message, or returns the existing one when the idempotency key
     * is already taken. A taken key raises no database error. Runs in the
     * caller's transaction.
     */
    public function insert(TenantContext $tenant, MessageDraft $draft, int $deliveryCount): StoredMessageRef;

    public function find(TenantContext $tenant, MessageId $id): ?MessageRecord;

    /**
     * Locks the message and sets its status from its deliveries. Call it inside
     * a transaction, after changing the deliveries.
     */
    public function settle(TenantContext $tenant, MessageId $id): Settlement;

    /**
     * Locks pending messages that have no pending or in-flight delivery, skipping
     * locked ones. Call it inside a transaction and settle what it returns. The
     * tenant context chooses the connection; the filters choose the tenants.
     *
     * @param  list<string>|null  $tenants  null means every tenant
     * @param  list<string>  $excludeTenants
     * @return list<UnsettledMessage>
     */
    public function findUnsettled(TenantContext $tenant, int $limit, int $minAgeSeconds, ?array $tenants = null, array $excludeTenants = []): array;

    /**
     * Deletes up to $chunk messages that finished before $before, with their
     * deliveries and attempts. Call it inside a transaction. The tenant context
     * chooses the connection; the filter chooses the tenants.
     *
     * @param  list<string>|null  $tenants  null means every tenant
     */
    public function pruneCompleted(TenantContext $scope, \DateTimeImmutable $before, int $chunk, ?array $tenants = null): PruneCounts;

    /**
     * The same for dead-lettered messages that have not changed since $before.
     * One with a delivery waiting or being sent is left alone.
     *
     * @param  list<string>|null  $tenants  null means every tenant
     */
    public function pruneDeadLettered(TenantContext $scope, \DateTimeImmutable $before, int $chunk, ?array $tenants = null): PruneCounts;

    /**
     * How many messages pruning would delete.
     *
     * @param  \DateTimeImmutable|null  $deadBefore  null leaves dead-lettered messages out
     * @param  list<string>|null  $tenants  null means every tenant
     */
    public function countPrunable(TenantContext $scope, \DateTimeImmutable $completedBefore, ?\DateTimeImmutable $deadBefore = null, ?array $tenants = null): int;
}
