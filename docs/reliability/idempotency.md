# Idempotency

## Identifier catalog

| Identifier | Scope of uniqueness | Purpose | Enforced by |
|---|---|---|---|
| `outbox_messages.id` (UUIDv7) | Global | The receiver's dedup key (`webhook-id`) | PK |
| `outbox_messages.idempotency_key` | `(tenant_id, producer, key)` | Producer-side dedup of the same fact recorded twice | Unique index + upsert |
| `outbox_deliveries.id` | Global | Identifies one message→endpoint obligation (`webhook-delivery-id`) | PK |
| `(message_id, endpoint_id)` | Global | Planning cannot duplicate deliveries | Unique |
| `(delivery_id, attempt_number)` | Global | Each attempt is recorded once | Unique |
| `inbox_messages.idempotency_key` | `(tenant_id, source, key)` | Inbound dedup | Unique + upsert |
| `(inbox_message_id, attempt_number)` | Global | Each processing attempt is recorded once | Unique |

## Outbound: producer idempotency

`OutboxableEvent::idempotencyKey()` should identify the **fact**, not the attempt to record it, for example `order.placed:42` or `payment.captured:{gateway_txn_id}`. Behavior:

| Situation | Result |
|---|---|
| New key | Inserted |
| Same key, same `payload_hash` | `RecordedMessage(duplicate: true)` with the existing id. No new deliveries. The host transaction continues. |
| Same key, different hash | `IdempotencyConflict`. The host transaction should roll back, because two different facts claim the same identity. |
| Same key recorded concurrently in two open transactions | The second blocks on the unique index until the first ends. If the first commits, the second gets the duplicate. If it rolls back, the second inserts. |
| Key `null` | No dedup. Every call creates a message. |

Producer keys live as long as the message row. After pruning (7 days for completed messages by default), the same key can be recorded again. Hosts that need longer dedup windows must raise `retention.delivered_days`.

## Outbound: receiver idempotency (the host's documentation for its webhook consumers)

Receivers **must** treat `webhook-id` as an idempotency key. Recommended receiver pattern: in their transaction, insert `webhook-id` into a processed-ids table with a unique constraint, and treat a conflict as "already done, return 200". LRM's own inbox implements exactly this for senders that use LRM or Standard Webhooks.

## Inbox idempotency

### Key derivation (per source)

| Strategy | Key | When to use |
|---|---|---|
| `header` | The value of the configured header (for Standard Webhooks, `webhook-id`), ≤ 191 chars. A missing header gives 400. | Senders with message ids (Standard Webhooks, most SaaS) |
| `payload_path` | The value at a dot path in the JSON body (for example `id`), stringified | Senders that put the id in the body |
| `body_hash` | `sha256(body)` | **Opt-in only** (OD-07). Two legitimately identical events would collapse into one. |

There is no default: every source names its strategy, and boot fails without one (OD-21).

The key is taken **after** signature verification, so an attacker cannot pre-claim keys without the secret.

### Processing transaction

```mermaid
sequenceDiagram
    autonumber
    participant Sender
    participant InboxController
    participant DB
    participant InboxWorker
    participant InboxProcessor
    Sender->>InboxController: POST (webhook-id = X)
    InboxController->>DB: INSERT inbox (tenant, source, key=X) ON CONFLICT → duplicate_count+1
    InboxController-->>Sender: 202 accepted
    Sender->>InboxController: POST again (sender retry, key=X)
    InboxController->>DB: conflict → duplicate_count=1 (status untouched)
    InboxController-->>Sender: 202 duplicate (no new processing)
    InboxWorker->>DB: claim row (status processing, token tW)
    InboxWorker->>DB: BEGIN
    InboxWorker->>DB: SELECT … FROM inbox_messages WHERE id=? AND lease_token=tW AND status='processing' FOR UPDATE
    alt row not returned (lease lost)
        InboxWorker->>DB: ROLLBACK — do not call processor
    else row locked
        InboxWorker->>InboxProcessor: process(message, ctx)
        InboxProcessor->>DB: INSERT payments … (same connection, same transaction)
        InboxProcessor->>DB: Messaging::record(PaymentApplied) (outbox, same transaction)
        InboxWorker->>DB: UPDATE inbox SET status='processed', processed_at, token=NULL
        InboxWorker->>DB: INSERT inbox_attempts (processed)
        InboxWorker->>DB: COMMIT — business effects + processed mark atomically
    end
```

**Why this is effective-once for database effects:**
1. Dedup at ingest gives one row per key.
2. Only the lease holder can enter T8 (token check under a row lock).
3. Business writes and `status='processed'` commit together, or neither commits.
4. A crash inside T8 rolls back both. Recovery re-queues the message and it is processed again from a clean state.
5. Recovery uses SKIP LOCKED, so it cannot steal a row that a live T8 holds.

### Limitations

- **External side effects** (HTTP calls, emails, files, cache writes) performed directly inside a processor are **not** covered. A crash after the side effect but before commit repeats it. Mitigation: record an outbound message (`Messaging::record`) inside the processor, so the side effect becomes an outbox delivery committed atomically with the processing. Alternatively, make the external call idempotent with a key derived from `inboxMessageId`.
- **Other connections:** writes the processor makes on a *different* database connection are not part of T8.
- **Retention:** after `inbox:prune` removes a row, a re-sent message with the same key is processed again. Keep `retention.inbox_processed_days` above the sender's retry horizon (30 days by default, well above common horizons of 3 days or less).
- **Payload drift:** a duplicate key with a different body is acknowledged as a duplicate, and the new body is **not** stored or processed. It is logged at WARNING `messaging.inbox.duplicate_payload_mismatch` (hash comparison) and counted.

## Verification

`IdempotentRecordingTest` (same hash gives duplicate, different hash gives conflict, both engines). `ConcurrentIdempotentRecordingTest` (20 processes give 1 row). `InboxDedupConcurrencyTest` (50 parallel identical POSTs give 1 row, `duplicate_count = 49`, all responses 202). `InboxCrashTest`. `InboxStaleLeaseTest` (a stale worker never calls the processor). `ProcessorOutboxChainingTest` (causation id = inbox id, atomic with processing).
