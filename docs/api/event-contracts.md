# Event Contracts

LRM dispatches Laravel events through the `EventPublisher` contract. Events are **buffered during a transaction and dispatched only after it commits**. On rollback they are discarded. A listener exception is caught, logged at ERROR (`messaging.listener_failed`) and swallowed: it never affects LRM state or the worker loop. Hosts that need guaranteed handling should use queued listeners and accept their semantics. LRM state remains authoritative.

## Common fields (every event)

| Field | Type | Notes |
|---|---|---|
| `tenantId` | string | Always present, except on `WorkerStarted` and `WorkerStopping`: a worker serves many tenants |
| `correlationId` | ?string | When known |
| `occurredAt` | `DateTimeImmutable` | When LRM observed the transition |
| `workerId` | ?string | For worker-originated events |

**Events never contain payloads, secrets, signatures, request or response headers, or lease tokens.** They carry ids. Listeners that need data load it through the APIs.

## Catalog

| Event class (`Gajendrarahul\ReliableMessaging\Events\…`) | Fired when | Extra fields | Phase |
|---|---|---|---|
| `Outbox\MessageRecorded` | After the host transaction that recorded it commits | messageId, eventType, deliveryCount, duplicate | P2 |
| `Outbox\DeliveryClaimed` | **Not emitted** (too chatty; use metrics) | n/a | n/a |
| `Outbox\DeliverySucceeded` | T4 committed with outcome `delivered` | messageId, deliveryId, endpointId, attempt, httpStatus, durationMs | P5 |
| `Outbox\DeliveryAttemptFailed` | T4 committed with a failure outcome (fired before RetryScheduled or DeadLettered) | + failureClass, failureCode, httpStatus | P5 |
| `Outbox\DeliveryRetryScheduled` | Delivery returned to `pending` after a failure | + nextAttemptAt, delaySeconds | P6 |
| `Outbox\DeliveryDeadLettered` | Delivery entered `dead_lettered` | + reasonCode (why no more attempts: `attempts_exhausted`, `not_retryable`, or a host policy's own), attempts. The failure code is on the `DeliveryAttemptFailed` before it. | P6 |
| `Outbox\DeliveryDeferred` | Delivery deferred (circuit, probe, endpoint disabled) | + reason, until | P9 |
| `Outbox\DeliveryCancelled` | Endpoint archived (P3), or a dead letter discarded (P6) | + reason, actor | P3/P6 |
| `Outbox\DeliveryReplayed` | Operator replay committed | + actor, reason, attemptBudget | P6 |
| `Outbox\DeliveryLeaseExpired` | Recovery released or abandoned a lease | + attemptStarted (bool), previousWorkerId | P4 |
| `Outbox\StaleLeaseResultDiscarded` | A worker's T4 matched 0 rows | + observedOutcome | P4 |
| `Outbox\MessageCompleted` | Message settled to `completed` | messageId | P6 |
| `Outbox\MessageDeadLettered` | Message settled to `dead_lettered` | messageId, deadDeliveries | P6 |
| `Circuit\CircuitOpened` | closed or half_open → open | endpointId, consecutiveFailures, nextProbeAt | P9 |
| `Circuit\CircuitHalfOpened` | Probe acquired | endpointId | P9 |
| `Circuit\CircuitClosed` | Probe succeeded | endpointId, openDurationSeconds | P9 |
| `Endpoint\EndpointChanged` | Create, update, enable, disable, archive, rotate | endpointId, change, actor, configVersion | P3 |
| `Inbox\InboxMessageReceived` | T7 inserted a new row | inboxMessageId, source, eventType | P8 |
| `Inbox\InboxDuplicateReceived` | T7 hit an existing key | inboxMessageId, source, duplicateCount | P8 |
| `Inbox\InboxRequestRejected` | Verification, size or tenant failure (no row stored) | source, reason, httpStatus. **No** body or headers. | P8 |
| `Inbox\InboxMessageProcessed` | T8 committed | inboxMessageId, processor, attempt, durationMs | P8 |
| `Inbox\InboxMessageSkipped` | No processor and policy is skip | inboxMessageId, eventType | P8 |
| `Inbox\InboxProcessingFailed` | T9 committed | + failureClass, failureCode, nextAttemptAt? | P8 |
| `Inbox\InboxMessageDeadLettered` | Entered `dead_lettered` | + reasonCode | P8 |
| `Inbox\InboxMessageReplayed` | Operator replay | actor, reason | P8 |
| `Worker\WorkerStarted` / `Worker\WorkerStopping` | Worker lifecycle | workerId, direction, options, reason | P4 |
| `Worker\TenantSkipped` | Separate mode: tenant activation or tables failed | tenantId, reason, backoffSeconds | P4 |

## Subscribing

```php
// AppServiceProvider::boot()
Event::listen(\Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered::class, function ($e) {
    Notification::route('slack', config('ops.slack'))->notify(new DeadLetterAlert($e->tenantId, $e->deliveryId));
});
```

## Stability

Event class names and their documented fields are public API (semver). New fields may be added in minor versions. Listeners must not depend on constructor positional order. Use named properties.
