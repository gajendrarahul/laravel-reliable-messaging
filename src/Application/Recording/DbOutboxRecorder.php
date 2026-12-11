<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Recording;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\HostTransaction;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageSerializer;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageDraft;
use Gajendrarahul\ReliableMessaging\Domain\Message\PayloadPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordedMessage;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Message\StoredMessageRef;
use Gajendrarahul\ReliableMessaging\Domain\Shared\BoundedText;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\IdempotencyConflict;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\OutboxTransactionRequired;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageRecorded;
use Psr\Log\LoggerInterface;

final class DbOutboxRecorder implements OutboxRecorder
{
    private const MAX_SCHEMA_VERSION = 2147483647;

    public function __construct(
        private readonly TenantContextResolver $tenants,
        private readonly RecordingConnection $connections,
        private readonly HostTransaction $transaction,
        private readonly MessageSerializer $serializer,
        private readonly DeliveryPlanner $planner,
        private readonly MessageRepository $messages,
        private readonly DeliveryRepository $deliveries,
        private readonly MessageContextStack $contexts,
        private readonly IdGenerator $ids,
        private readonly Clock $clock,
        private readonly EventPublisher $events,
        private readonly WakeupNotifier $wakeup,
        private readonly LoggerInterface $logger,
        private readonly PayloadPolicy $payloads,
        private readonly string $producer,
        private readonly int $maxMetadataBytes,
    ) {}

    public function record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage
    {
        $options ??= new RecordOptions;
        $tenant = $options->tenant ?? $this->tenants->current();
        $tenant = new TenantContext($tenant->tenantId, $this->connections->forTenant($tenant, $options->connection));

        // Checked first: without a transaction the message could outlive a failed business write.
        if (! $this->transaction->isOpen($tenant->connectionName)) {
            throw new OutboxTransactionRequired($tenant->connectionName);
        }

        $draft = $this->draft($event, $options);
        $plan = $this->planner->plan($tenant, $draft->eventType);
        $stored = $this->messages->insert($tenant, $draft, $plan->count());

        if ($stored->duplicate && $stored->payloadHash !== $draft->payloadHash()) {
            throw new IdempotencyConflict($stored->id->value);
        }

        // A duplicate's deliveries were created with the original.
        if (! $stored->duplicate && $plan->deliveries !== []) {
            $this->deliveries->insertPlanned($tenant, $stored->id, $plan->deliveries);
        }

        $this->signalAfterCommit($tenant, $draft, $stored);

        return new RecordedMessage(
            $stored->id->value,
            $tenant->tenantId,
            $stored->duplicate,
            $stored->deliveryCount,
            $stored->status,
        );
    }

    /** Validates everything before any SQL runs, so a bad event never aborts the host's transaction. */
    private function draft(OutboxableEvent $event, RecordOptions $options): MessageDraft
    {
        $eventType = new EventType($event->eventType());

        $schemaVersion = $event->schemaVersion();
        if ($schemaVersion < 1 || $schemaVersion > self::MAX_SCHEMA_VERSION) {
            throw InvalidOutboxableEvent::field('schemaVersion', 'must be between 1 and '.self::MAX_SCHEMA_VERSION.'.');
        }

        $aggregateType = BoundedText::require('aggregateType', $event->aggregateType(), 100);
        $aggregateId = BoundedText::require('aggregateId', $event->aggregateId(), 191);

        $key = $event->idempotencyKey();
        if ($key !== null) {
            BoundedText::require('idempotencyKey', $key, 191);
        }

        $payload = $this->serializer->serializePayload($event->payload());
        $this->payloads->assertWithinLimit($payload);

        $context = $this->contexts->current();

        return new MessageDraft(
            id: new MessageId($this->ids->uuid7()),
            producer: $this->producer,
            eventType: $eventType,
            schemaVersion: $schemaVersion,
            aggregateType: $aggregateType,
            aggregateId: $aggregateId,
            idempotencyKey: $key,
            payload: $payload,
            correlationId: $options->correlationId ?? $context->correlationId ?? $this->ids->uuid7(),
            causationId: $options->causationId ?? $context?->causationId,
            metadata: $this->metadata($options),
            occurredAt: $this->occurredAt($event),
        );
    }

    private function metadata(RecordOptions $options): ?string
    {
        if ($options->metadata === null) {
            return null;
        }

        $encoded = $this->serializer->serializePayload($options->metadata, 'metadata');

        if (strlen($encoded) > $this->maxMetadataBytes) {
            throw InvalidOutboxableEvent::field('metadata', "must be at most {$this->maxMetadataBytes} bytes once encoded.");
        }

        // An escaped NUL (an odd number of backslashes before u0000). PostgreSQL's jsonb refuses it.
        if (preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\u0000/', $encoded) === 1) {
            throw InvalidOutboxableEvent::field('metadata', 'must not contain NUL bytes.');
        }

        return $encoded;
    }

    private function occurredAt(OutboxableEvent $event): \DateTimeImmutable
    {
        $time = ($event->occurredAt() ?? $this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $year = (int) $time->format('Y');

        // The range MySQL's DATETIME can hold.
        if ($year < 1000 || $year > 9999) {
            throw InvalidOutboxableEvent::field('occurredAt', 'the year must be between 1000 and 9999.');
        }

        return $time;
    }

    private function signalAfterCommit(TenantContext $tenant, MessageDraft $draft, StoredMessageRef $stored): void
    {
        $this->transaction->afterCommit($tenant->connectionName, function () use ($tenant, $draft, $stored): void {
            $this->events->publish(new MessageRecorded(
                tenantId: $tenant->tenantId,
                correlationId: $draft->correlationId,
                occurredAt: $this->clock->now(),
                messageId: $stored->id->value,
                eventType: $draft->eventType->value,
                deliveryCount: $stored->deliveryCount,
                duplicate: $stored->duplicate,
            ));

            if ($stored->duplicate) {
                return;
            }

            // The commit has happened. A failure here must not look like a failed transaction.
            try {
                $this->wakeup->notify($tenant);
            } catch (\Throwable $e) {
                $this->logger->warning('messaging.wakeup_failed', ['exception' => $e::class]);
            }
        });
    }
}
