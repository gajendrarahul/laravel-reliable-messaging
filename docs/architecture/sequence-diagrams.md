# Sequence Diagrams

All diagrams use the participant names from [architecture-overview §6](architecture-overview.md#6-naming-conventions).

## 1. Transactional Outbox recording

```mermaid
sequenceDiagram
    autonumber
    participant HostApp
    participant DB
    participant OutboxRecorder
    participant DeliveryPlanner
    participant Wakeup as WakeupNotifier (optional)
    HostApp->>DB: BEGIN (connection "tenant_x" or default)
    HostApp->>DB: INSERT orders … (business write)
    HostApp->>OutboxRecorder: Messaging::record(new OrderPlaced($order))
    OutboxRecorder->>OutboxRecorder: resolve TenantContext + connection
    OutboxRecorder->>DB: assert transactionLevel() > 0 on SAME connection (else throw OutboxTransactionRequired)
    OutboxRecorder->>OutboxRecorder: validate event type, serialize payload (≤256 KiB), hash, new UUIDv7
    OutboxRecorder->>DeliveryPlanner: plan(tenant, event type)
    DeliveryPlanner->>DB: SELECT endpoints WHERE tenant_id=? AND archived_at IS NULL
    DeliveryPlanner-->>OutboxRecorder: DeliveryPlan (matched endpoints sorted by id; n ≥ 0)
    OutboxRecorder->>DB: INSERT outbox_messages (status = n>0 ? pending : no_destinations, delivery_count=n) ON CONFLICT DO NOTHING / ON DUPLICATE KEY UPDATE id=id
    alt idempotency key already recorded
        OutboxRecorder->>DB: SELECT id, payload_hash WHERE (tenant, producer, key)
        OutboxRecorder->>DB: register afterCommit(MessageRecorded event, duplicate=true), no wake-up
        OutboxRecorder-->>HostApp: RecordedMessage(existing id, duplicate=true) — or throw IdempotencyConflict if hash differs
    else new message
        OutboxRecorder->>DB: INSERT outbox_deliveries (multi-row, one per planned endpoint)
        OutboxRecorder->>DB: register afterCommit(wake-up + MessageRecorded event) on this connection
        OutboxRecorder-->>HostApp: RecordedMessage(id, duplicate=false, deliveryCount=n)
    end
    HostApp->>DB: COMMIT
    DB-->>Wakeup: afterCommit callback fires → notify(tenant) (best effort)
```

Statement budget per `record()`: 1 SELECT (endpoints), 1 INSERT (message), 1 multi-row INSERT (deliveries, skipped when n = 0), plus 1 SELECT on a duplicate. On MySQL every message with an idempotency key needs that SELECT (a locking read, `FOR SHARE`), because the insert does not reliably say whether it inserted. The budget is therefore 3 statements for a new message, and 4 for one with a key on MySQL (I-20, I-28). `RecordQueryBudgetTest` asserts it.

## 2. Transaction rollback

```mermaid
sequenceDiagram
    autonumber
    participant HostApp
    participant DB
    participant OutboxRecorder
    participant Wakeup as WakeupNotifier
    HostApp->>DB: BEGIN
    HostApp->>DB: INSERT orders …
    HostApp->>OutboxRecorder: Messaging::record(OrderPlaced)
    OutboxRecorder->>DB: INSERT outbox_messages, outbox_deliveries
    OutboxRecorder->>DB: afterCommit(wake-up) registered
    HostApp->>HostApp: business rule fails → throw
    HostApp->>DB: ROLLBACK
    Note over DB: orders, outbox_messages, outbox_deliveries all rolled back together
    Note over Wakeup: afterCommit callbacks are discarded by Laravel on rollback → no wake-up, no event
    Note over OutboxRecorder: MessageRecorded event is buffered until commit → never dispatched
```

## 3. Message fan-out

```mermaid
sequenceDiagram
    autonumber
    participant OutboxRecorder
    participant DeliveryPlanner
    participant DB
    participant Worker as Worker A / B / C
    participant Endpoint as Endpoints E1 E2 E3
    OutboxRecorder->>DeliveryPlanner: plan(message m1: "order.placed")
    DeliveryPlanner->>DB: endpoints: E1["order.*"], E2["*"], E3["invoice.paid"], E4["order.placed"] (archived)
    DeliveryPlanner->>DB: INSERT deliveries d1(m1,E1), d2(m1,E2) — E3 not subscribed, E4 archived
    Note over DB: message m1 status=pending, delivery_count=2
    par independent deliveries
        Worker->>DB: claim d1 (Worker A)
        Worker->>Endpoint: POST E1 (webhook-id=m1, webhook-delivery-id=d1)
        Endpoint-->>Worker: 200
        Worker->>DB: d1 delivered; settle(m1) → still pending (d2 not terminal)
    and
        Worker->>DB: claim d2 (Worker B)
        Worker->>Endpoint: POST E2
        Endpoint-->>Worker: 503
        Worker->>DB: d2 pending (retry at +jitter); settle(m1) → pending
    end
    Worker->>DB: later: claim d2, POST E2 → 200, d2 delivered; settle(m1) → completed
```

A failure at E2 never delays or affects E1 (ADR-007).

## 4. HTTP delivery pipeline

```mermaid
sequenceDiagram
    autonumber
    participant Worker
    participant DeliveryPipeline
    participant DB
    participant CircuitBreaker
    participant SsrfGuard
    participant HttpTransport
    participant Endpoint
    Worker->>DeliveryPipeline: process(leased delivery d, lease token t)
    DeliveryPipeline->>DB: load message + endpoint (plain reads, no locks)
    alt endpoint archived
        DeliveryPipeline->>DB: d → cancelled (guard: lease t), settle
    else endpoint disabled
        DeliveryPipeline->>DB: defer d by endpoint_disabled_defer_seconds (no attempt)
    else
        DeliveryPipeline->>CircuitBreaker: acquire(endpoint)
        alt OPEN or probe held by another worker
            CircuitBreaker-->>DeliveryPipeline: Defer(until next_probe_at)
            DeliveryPipeline->>DB: defer d (deferral_count+1, no attempt)
        else Allow / AllowProbe(probe token)
            DeliveryPipeline->>DB: begin-attempt: attempt_count+1, renew lease (guard t)
            alt 0 rows
                DeliveryPipeline-->>Worker: lost lease → skip (no HTTP)
            else
                DeliveryPipeline->>DeliveryPipeline: BuildRequest: envelope (stored payload), then Sign: timestamp, HMAC signatures
                DeliveryPipeline->>SsrfGuard: resolve(url) → validated IP list
                alt blocked / invalid
                    SsrfGuard-->>DeliveryPipeline: security failure (no connection made)
                else
                    DeliveryPipeline->>HttpTransport: send(request, pinned IP)
                    HttpTransport->>Endpoint: POST over TLS (SNI = hostname, cert verified, no redirects)
                    Endpoint-->>HttpTransport: status + headers + body (read ≤ 64 KiB)
                    HttpTransport-->>DeliveryPipeline: TransportResult
                end
                DeliveryPipeline->>DeliveryPipeline: classify → success | transient | permanent | security | configuration
                DeliveryPipeline->>DB: T4 BEGIN; UPDATE d (guard t); INSERT attempt; breaker update; settle; COMMIT
                alt T4 matched 0 rows
                    DeliveryPipeline->>DeliveryPipeline: stale → discard result, emit StaleLeaseResultDiscarded
                end
                DeliveryPipeline-->>Worker: events dispatched after commit
            end
        end
    end
```

## 5. Incoming webhook and inbox processing

See [inbox-api](../api/inbox-api.md#incoming-webhook-lifecycle) (ingest) and [idempotency](../reliability/idempotency.md#inbox-idempotency) (processing).

## 6. Lease expiration, retry, replay and circuit breaker

- Lease expiration and recovery: [lease-management](../reliability/lease-management.md#lease-expiration-and-recovery)
- Retry lifecycle: [retry-policy](../reliability/retry-policy.md#retry-lifecycle)
- Dead-letter replay: [dead-letter-management](../reliability/dead-letter-management.md#replay-sequence)
- Circuit breaker: [circuit-breaker](../reliability/circuit-breaker.md#state-machine)
