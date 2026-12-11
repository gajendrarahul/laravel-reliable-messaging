# Lifecycle Events

The authoritative catalog of event classes and fields is in [event-contracts](../api/event-contracts.md). This document covers *how* events are produced and how hosts should consume them.

## Production rules

1. **Buffered until commit.** `TransactionRunner` collects events raised inside an LRM-owned transaction and passes them to `EventPublisher` after `COMMIT`. On rollback they are dropped. For host-owned transactions (recording), LRM registers `afterCommit` on the host connection. Laravel discards those callbacks on rollback.
2. **Ordering per item.** For one delivery, events are dispatched in transition order (`DeliveryAttemptFailed` → `DeliveryRetryScheduled`). There is no ordering across items or workers.
3. **Isolation from failures.** Each listener invocation is wrapped. An exception is logged (`messaging.listener_failed`, with the listener class and event class) and swallowed.
4. **Tenant context.** Workers dispatch inside `TenantScope`, so synchronous listeners run with the host's tenant state activated. Queued listeners must use `$event->tenantId`.
5. **Volume.** Per-item success events (`DeliverySucceeded`) can number millions per day. Hosts should avoid heavy synchronous listeners on them. `observability.events.delivery_succeeded` (default true) can disable that one event for high-volume deployments. Metrics remain.

## Event flow by phase of the lifecycle

```mermaid
flowchart LR
    R[MessageRecorded] --> A{attempt}
    A -->|2xx| S[DeliverySucceeded]
    A -->|fail| F[DeliveryAttemptFailed]
    F --> RS[DeliveryRetryScheduled]
    F --> DL[DeliveryDeadLettered]
    A -->|circuit/disabled| DF[DeliveryDeferred]
    LE[DeliveryLeaseExpired] --> RS
    LE --> DL
    DL --> RP[DeliveryReplayed] --> A
    DL --> C[DeliveryCancelled]
    S --> MC[MessageCompleted]
    DL --> MD[MessageDeadLettered]
```

## Recommended subscriptions

| Goal | Event | Notes |
|---|---|---|
| Notify tenants of failing endpoints | `DeliveryDeadLettered`, `CircuitOpened` | Debounce per endpoint in the listener |
| Audit or BI pipelines | `MessageRecorded`, `MessageCompleted` | Queued listeners |
| Incident tooling | `CircuitOpened`, `CircuitClosed` | |
| Security monitoring | `InboxRequestRejected` | Watch the rate per source |
| Capacity | Metrics, not events | |

## Testing events

`Event::fake([...])` works as usual because LRM dispatches through Laravel's dispatcher. In package tests, `RecordingEventPublisher` captures events and asserts after-commit semantics: a test rolls back and asserts that no events were captured.
