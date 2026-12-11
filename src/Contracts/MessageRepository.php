<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageDraft;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\StoredMessageRef;
use Gajendrarahul\ReliableMessaging\Domain\Message\UnsettledMessage;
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
    public function settle(TenantContext $tenant, MessageId $id): MessageStatus;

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
}
