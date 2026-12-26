<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadDelivery;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterView;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface DeliveryRepository extends TenantAwareRepository
{
    /**
     * Inserts the deliveries as pending and due now, in the caller's transaction.
     *
     * @param  list<PlannedDelivery>  $plan
     */
    public function insertPlanned(TenantContext $tenant, MessageId $message, array $plan): void;

    /**
     * Counts an attempt and renews the lease, right before sending. Runs in
     * autocommit.
     *
     * @return int|null the attempt number, or null when the lease is lost
     */
    public function beginAttempt(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, int $leaseSeconds): ?int;

    /**
     * Ends a started attempt, in the caller's transaction.
     *
     * @return bool false when the lease is lost; the caller must then write nothing else
     */
    public function complete(TenantContext $tenant, CompletionCommand $command): bool;

    /**
     * Gives back a delivery whose attempt has not begun. With $deferSeconds it
     * becomes due later and the deferral is counted. No attempt is used.
     *
     * @param  int|null  $maxDeferralSeconds  refuses a delivery that has been put off for this long, see expireDeferred()
     * @return bool false when the lease is lost, an attempt has begun or the limit has passed
     */
    public function release(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, ?int $deferSeconds = null, ?DeferReason $reason = null, ?int $maxDeferralSeconds = null): bool;

    /**
     * Dead-letters a claimed delivery that has been put off for at least
     * $maxDeferralSeconds since its last attempt, in the caller's transaction.
     *
     * @return bool false when the lease is lost, an attempt has begun or the limit has not passed
     */
    public function expireDeferred(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, int $maxDeferralSeconds, FailureClass $class, string $failureCode): bool;

    /**
     * Cancels a claimed delivery whose attempt has not begun, in the caller's
     * transaction.
     *
     * @param  string  $failureCode  why it will never be sent, for example "endpoint_archived"
     * @return bool false when the lease is lost or an attempt has begun
     */
    public function cancelLeased(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, string $failureCode): bool;

    /**
     * Cancels the endpoint's pending deliveries. Those already being sent are
     * left to finish. Must run inside a transaction.
     *
     * @return list<CancelledDelivery>
     */
    public function cancelPendingForEndpoint(TenantContext $tenant, EndpointId $endpoint): array;

    /**
     * Dead letters that match, ordered by when they were dead-lettered, oldest
     * first.
     *
     * @param  DeadLetterCursor|null  $after  only those that come after this one
     * @return list<DeadLetterView>
     */
    public function findDeadLetters(TenantContext $tenant, DeadLetterFilter $filter, int $limit, ?DeadLetterCursor $after = null): array;

    /**
     * Locks those of the given deliveries that are still dead-lettered, in id
     * order, until the transaction ends.
     *
     * @param  list<DeliveryId>  $ids
     * @return list<DeadDelivery>
     */
    public function lockDeadLetters(TenantContext $tenant, array $ids): array;

    /**
     * Puts a dead letter back in the queue with room for $attemptBudget more
     * attempts. Its history and attempt count stay.
     *
     * @return bool false when it is no longer dead-lettered
     */
    public function replay(TenantContext $tenant, DeliveryId $id, int $attemptBudget, int $delaySeconds): bool;

    /**
     * Cancels a dead letter for good.
     *
     * @return bool false when it is no longer dead-lettered
     */
    public function discard(TenantContext $tenant, DeliveryId $id): bool;

    /**
     * Every tenant in this database that has dead letters. The tenant context
     * only chooses the connection.
     *
     * @return list<string>
     */
    public function tenantsWithDeadLetters(TenantContext $scope): array;
}
