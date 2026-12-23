# Event Contracts

LRM dispatches Laravel events through the `EventPublisher` contract. Events are **buffered during a transaction and dispatched only after it commits**. On rollback they are discarded. A listener exception is caught, logged at ERROR (`messaging.listener_failed`) and swallowed: it never affects LRM state or the worker loop. Hosts that need guaranteed handling should use queued listeners and accept their semantics. LRM state remains authoritative.

## Common fields (every event)

| Field | Type | Notes |
|---|---|---|
| `tenantId` | string | Null on `WorkerStarted` and `WorkerStopping` (a worker serves many tenants), and on an `InboxRequestRejected` that was refused before its tenant was known |
| `correlationId` | ?string | When known. Always null on the `Circuit\*`, `Endpoint\*` and `Worker\*` events, `DeliveryDeferred`, `DeliveryCancelled`, `DeliveryReplayed` and `DeliveryLeaseExpired`. `InboxRequestRejected` and `InboxMessageReplayed` do not have the property |
| `occurredAt` | `DateTimeImmutable` | When LRM observed the transition |
| `workerId` | ?string | For worker-originated events. `DeliveryReplayed`, `InboxMessageReceived`, `InboxDuplicateReceived`, `InboxRequestRejected` and `InboxMessageReplayed` never come from a worker and do not have the property |

**Events never contain payloads, secrets, signatures, request or response headers, or lease tokens.** They carry ids. Listeners that need data load it through the APIs.

## Catalog

| Event class (`Gajendrarahul\ReliableMessaging\Events\…`) | Fired when | Extra fields | Phase |
|---|---|---|---|
| `Outbox\MessageRecorded` | After the host transaction that recorded it commits | messageId, eventType, deliveryCount, duplicate | P2 |
| `Outbox\DeliveryClaimed` | **Not emitted** (too chatty; use metrics) | n/a | n/a |
| `Outbox\DeliverySucceeded` | T4 committed with outcome `delivered` | messageId, deliveryId, endpointId, attempt, httpStatus, durationMs, endToEndSeconds? | P5 (endToEndSeconds: P10) |
| `Outbox\DeliveryAttemptFailed` | T4 committed with a failure outcome (fired before RetryScheduled or DeadLettered) | + failureClass, failureCode, httpStatus?, durationMs? | P5 |
| `Outbox\DeliveryRetryScheduled` | Delivery returned to `pending` after a failure | + nextAttemptAt, delaySeconds | P6 |
| `Outbox\DeliveryDeadLettered` | Delivery entered `dead_lettered` | + reasonCode (why no more attempts: `attempts_exhausted`, `not_retryable`, or a host policy's own), attempts, failureClass (how the last attempt failed). The failure code is on the `DeliveryAttemptFailed` before it. | P6 (failureClass: P10) |
| `Outbox\DeliveryDeferred` | Delivery deferred (circuit, probe, endpoint disabled) | + reason, until | P9 |
| `Outbox\DeliveryCancelled` | Endpoint archived (P3), or a dead letter discarded (P6) | + reason, actor | P3/P6 |
| `Outbox\DeliveryReplayed` | Operator replay committed | + actor, reason, attemptBudget | P6 |
| `Outbox\DeliveryLeaseExpired` | Recovery released or abandoned a lease | + attempt, attemptStarted (bool), previousWorkerId | P4 |
| `Outbox\StaleLeaseResultDiscarded` | A worker's T4 matched 0 rows | + observedOutcome | P4 |
| `Outbox\MessageCompleted` | Message settled to `completed` | messageId | P6 |
| `Outbox\MessageDeadLettered` | Message settled to `dead_lettered` | messageId, deadDeliveries | P6 |
| `Circuit\CircuitOpened` | closed or half_open → open | endpointId, consecutiveFailures, nextProbeAt | P9 |
| `Circuit\CircuitHalfOpened` | Probe acquired | endpointId | P9 |
| `Circuit\CircuitClosed` | Probe succeeded | endpointId, openDurationSeconds | P9 |
| `Endpoint\EndpointChanged` | Create, update, enable, disable, archive, rotate | endpointId, change, actor, configVersion | P3 |
| `Inbox\InboxMessageReceived` | T7 inserted a new row | inboxMessageId, source, eventType | P8 |
| `Inbox\InboxDuplicateReceived` | T7 hit an existing key | inboxMessageId, source, duplicateCount, payloadMatches (false: the same key with another body) | P8 |
| `Inbox\InboxRequestRejected` | Verification, size or tenant failure (no row stored) | source?, reason, httpStatus. **No** body or headers. | P8 |
| `Inbox\InboxMessageProcessed` | T8 committed | inboxMessageId, processor, attempt, durationMs, source | P8 (source: P10) |
| `Inbox\InboxMessageSkipped` | No processor and policy is skip | inboxMessageId, eventType | P8 |
| `Inbox\InboxProcessingFailed` | T9 committed | inboxMessageId, attempt, failureClass, failureCode, nextAttemptAt? | P8 |
| `Inbox\InboxMessageDeadLettered` | Entered `dead_lettered` | inboxMessageId, reasonCode, attempts, failureClass? | P8 (failureClass: P10) |
| `Inbox\InboxMessageReplayed` | Operator replay | inboxMessageId, actor, reason | P8 |
| `Worker\WorkerStarted` / `Worker\WorkerStopping` | Worker lifecycle | workerId, direction, and options (started) or reason (stopping) | P4 |
| `Worker\TenantSkipped` | Separate mode: tenant activation or tables failed | tenantId, reason, backoffSeconds | P4 |

## Audit (P10)

Every event is published once for each time it happens, after the transaction that caused it has committed. The test column names the test that asserts it. `EventsAfterCommitTest` and `InboxEventsAfterCommitTest` record the transaction level at the moment of each publish and require 0. `EventsNoForbiddenDataTest` checks that no event has a property that could carry a secret, a payload, a header, a URL or a response excerpt, and searches every event, log line and metric of a run for canary values.

| Event | Published by | Test |
|---|---|---|
| `MessageRecorded` | `DbOutboxRecorder`, after the host's commit | `MessageRecordedAfterCommitTest`, `NestedTransactionAfterCommitTest` |
| `DeliverySucceeded`, `MessageCompleted` | `AttemptCompletion` (T4), `SettlementEvents` | `EventsAfterCommitTest` |
| `DeliveryAttemptFailed`, `DeliveryRetryScheduled`, `DeliveryDeadLettered`, `MessageDeadLettered` | `AttemptCompletion` (T4), `SettlementEvents` | `EventsAfterCommitTest` |
| `DeliveryDeferred` | `CircuitGate`, `EndpointGate` | `EventsAfterCommitTest`, `EndpointGateTest` |
| `DeliveryLeaseExpired` (and `DeliveryRetryScheduled`, `DeliveryDeadLettered` from recovery) | `LeaseRecovery` | `EventsAfterCommitTest` |
| `StaleLeaseResultDiscarded` | `AttemptCompletion` | `EventsAfterCommitTest` |
| `CircuitOpened`, `CircuitClosed` | `AttemptCompletion` (T4) | `EventsAfterCommitTest` |
| `CircuitHalfOpened` | `CircuitGate`, after the probe's autocommit statement (I-75) | `EventsAfterCommitTest` |
| `DeliveryCancelled` | `EndpointGate`, `DeadLetterManager`, `EndpointManager` | `ArchiveCancelsPendingTest`, `ArchivedEndpointCancelsTest`, `DiscardSettlesMessageTest` |
| `DeliveryReplayed` | `DeadLetterManager` | `ReplayPreservesHistoryTest` |
| `EndpointChanged` | `EndpointManager` | `EndpointCrudAuditTest` |
| `InboxMessageReceived`, `InboxDuplicateReceived`, `InboxRequestRejected` | `InboxIngestor` | `InboxIngestTest` |
| `InboxMessageProcessed`, `InboxProcessingFailed`, `InboxMessageDeadLettered`, `InboxMessageSkipped` | `InboxProcessorRunner`, `InboxLeaseRecovery` | `InboxEventsAfterCommitTest`, `InboxProcessingTransactionTest`, `InboxStaleLeaseTest` |
| `InboxMessageReplayed` | `InboxDeadLetterManager` | `InboxCommandsTest` |
| `WorkerStarted`, `WorkerStopping`, `TenantSkipped` | the workers | `OutboxWorkerTest`, `InboxWorkerTest`, `SeparateDbWorkerTest`, `SharedTenancyWorkerTest` |

A listener that throws does not change anything that committed and is not called twice: `ListenerExceptionIsolationTest`. The line `messaging.listener_failed` is logged.

A synchronous listener must close every transaction it opens on LRM's connection. One it leaves open is rolled back, with what the listener wrote in it, and `messaging.transaction_leak` is logged as CRITICAL: `ListenerLeavesTransactionOpenTest`.

**Toggle.** `observability.events.delivery_succeeded=false` stops `DeliverySucceeded` from being dispatched (the counters that mirror it are kept). Use it when a host has no listener and the volume matters.

**Fields added in P10** (findings I-84, I-93): `DeliverySucceeded::endToEndSeconds` (seconds from recording to success), `DeliveryDeadLettered::failureClass`, `InboxMessageDeadLettered::failureClass` (how the last attempt failed) and `InboxMessageProcessed::source`. All four are nullable and last, so code that constructs these events keeps working.

## Subscribing

```php
// AppServiceProvider::boot()
Event::listen(\Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered::class, function ($e) {
    Notification::route('slack', config('ops.slack'))->notify(new DeadLetterAlert($e->tenantId, $e->deliveryId));
});
```

## Stability

Event class names and their documented fields are public API (semver). New fields may be added in minor versions. Listeners must not depend on constructor positional order. Use named properties.
