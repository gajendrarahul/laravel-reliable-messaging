<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\Settlement;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageCompleted;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageDeadLettered;

/**
 * Announces that a message has finished. Whatever settles a message calls this
 * in the same transaction.
 *
 * @internal
 */
final class SettlementEvents
{
    public static function raise(
        EventBuffer $events,
        string $tenantId,
        MessageId $message,
        Settlement $settlement,
        \DateTimeImmutable $now,
        ?string $workerId = null,
    ): void {
        if (! $settlement->changed) {
            return;
        }

        if ($settlement->status === MessageStatus::Completed) {
            $events->raise(new MessageCompleted($tenantId, $settlement->correlationId, $now, $workerId, $message->value));
        } elseif ($settlement->status === MessageStatus::DeadLettered) {
            $events->raise(new MessageDeadLettered($tenantId, $settlement->correlationId, $now, $workerId, $message->value, $settlement->deadDeliveries));
        }
    }
}
