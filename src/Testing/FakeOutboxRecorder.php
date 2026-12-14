<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\IdempotencyConflict;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * An OutboxRecorder that keeps messages in memory. It needs no database and
 * no transaction. It deduplicates by idempotency key as the real one does.
 */
final class FakeOutboxRecorder implements OutboxRecorder
{
    /** @var list<array{event: OutboxableEvent, options: ?RecordOptions, message: RecordedMessage}> */
    private array $recorded = [];

    /** @var array<string, array{hash: string, message: RecordedMessage}> tenant and key => the first message */
    private array $keys = [];

    public function record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage
    {
        $context = $options?->tenant;
        $tenant = $context === null ? TenantContext::DEFAULT_TENANT : $context->tenantId;
        $key = $event->idempotencyKey();

        if ($key !== null) {
            $seen = $this->keys["{$tenant}\0{$key}"] ?? null;

            if ($seen !== null) {
                if ($seen['hash'] !== $this->hash($event)) {
                    throw new IdempotencyConflict($seen['message']->messageId);
                }

                return new RecordedMessage($seen['message']->messageId, $tenant, true, $seen['message']->deliveryCount, $seen['message']->status);
            }
        }

        $message = new RecordedMessage(self::uuid(), $tenant, false, 1, MessageStatus::Pending);
        $this->recorded[] = ['event' => $event, 'options' => $options, 'message' => $message];

        if ($key !== null) {
            $this->keys["{$tenant}\0{$key}"] = ['hash' => $this->hash($event), 'message' => $message];
        }

        return $message;
    }

    /**
     * @return list<array{event: OutboxableEvent, options: ?RecordOptions, message: RecordedMessage}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function hash(OutboxableEvent $event): string
    {
        return hash('sha256', $event->eventType().'|'.$event->aggregateType().'|'.$event->aggregateId().'|'.json_encode($event->payload(), JSON_THROW_ON_ERROR));
    }
}
