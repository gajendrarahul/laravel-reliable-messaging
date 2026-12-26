# Dead-Letter Management

A dead letter is a delivery (or inbox message) in status `dead_lettered`. LRM never processes it again automatically. It stays in the database, with its full attempt history, until an operator replays or discards it, or retention prunes it (only with an explicit `--include-dead-letters`).

## Entering the dead-letter state

| Path | Failure code (`last_failure_code`) |
|---|---|
| Attempts exhausted on transient failures | The last failure's code (for example `http_503`), with `attempt_count = max_attempts` |
| Permanent, security or configuration failure | That failure's code |
| Recovery of an abandoned final attempt | `lease_expired` |
| Inbox without a processor (policy `dead_letter`) | `no_processor` |
| Held back by an open circuit or a disabled endpoint for `delivery.max_deferral_seconds` with no attempt (OD-04) | `deferral_expired` |

The `reasonCode` of the dead-letter events is something else: why there are no more attempts (`attempts_exhausted`, `not_retryable`, `deferral_expired`, or a host policy's own), not how the last one failed (I-53).

## Inspection

| Need | Tool |
|---|---|
| Count, oldest, per endpoint | `outbox:status --tenant=X` |
| List with filters | `Messaging::deadLetters()->outbound($tenant, DeadLetterFilter, limit, cursor)` (keyset pagination on `(dead_lettered_at, id)`) |
| Attempt history | `Messaging::deadLetters()->outboundAttempts($tenant, $deliveryId)`. Ordered by attempt number, including `abandoned` rows. |
| Filtering | `endpointId`, `eventType` (joined through the message), `failureClass`, `failureCode`, `since`/`until` on `dead_lettered_at`, `messageId`, `aggregateType`+`aggregateId` |
| Who replayed or discarded what | `messaging_audit_log` (`subject_type='delivery'`) |

`DeadLetterView` contains: delivery id, message id, event type, endpoint id and name, attempts, last failure (class, code, http status, redacted message, excerpt), `dead_lettered_at`, replay count. **It contains no payload.** Fetching the payload is a separate, explicit call (`Messaging::deadLetters()->payload($tenant, $messageId)`) so that tools do not put payloads in UIs or logs by accident.

## Replay

Replay is controlled. It is **not** "reset and forget":

1. Selection: by explicit ids or by filter, bounded by `--limit` (≤ 10,000 per command).
2. For each selected delivery, in T10 batches of 100: `status = 'pending'`, `available_at = db_now() + i·spread/n`, `max_attempts = attempt_count + budget`, `replay_count + 1`, `dead_lettered_at = NULL`. Attempt rows are **kept**. New attempts continue the numbering, for example attempts 13, 14 and so on after 12.
3. One audit row per delivery (`delivery.replayed`, actor, reason, context with filter, budget and the previous failure code).
4. The message is settled and returns from `dead_lettered` to `pending`.
5. Events `DeliveryReplayed` are dispatched after commit.

The guard is `WHERE id IN (...) AND tenant_id = ? AND status = 'dead_lettered'`. A concurrent replay of the same rows affects them only once; the second operator sees them counted as skipped.

Dead letters of an **archived endpoint** are skipped too (`ReplayResult::$archivedEndpoint`): nothing can be sent to it, so they stay until they are discarded or pruned.

## Replay sequence

```mermaid
sequenceDiagram
    autonumber
    actor Operator
    participant CLI as outbox:retry-dead-letters
    participant DB
    participant Worker
    participant Endpoint
    Operator->>CLI: --tenant=acme --endpoint=erp --since=2026-12-10 --reason="ERP fixed" --spread=120
    CLI->>DB: SELECT dead letters matching filter (limit 100) — read-only
    CLI-->>Operator: "37 deliveries selected (first 20 ids). Replay them? [y/N]"
    Operator->>CLI: y
    loop batches of ≤100
        CLI->>DB: BEGIN; UPDATE … SET status='pending', available_at=now+offset_i, max_attempts=attempt_count+12, replay_count+1 WHERE id IN (…) AND status='dead_lettered'
        CLI->>DB: INSERT messaging_audit_log (delivery.replayed × n)
        CLI->>DB: settle(affected messages) ; COMMIT
    end
    CLI-->>Operator: 37 replayed, 0 skipped
    Worker->>DB: claim (as available_at arrives, spread over 120 s)
    Worker->>Endpoint: POST (webhook-id unchanged → receiver can dedupe)
    Endpoint-->>Worker: 200
    Worker->>DB: delivered; attempt #13 recorded; history 1–12 intact
```

## Discard

`outbox:discard-dead-letters` and `DeadLetterManager::discardOutbound()` move dead letters to `cancelled` with an audit row (`delivery.discarded`). The reason is required. This is irreversible in v1.0. The message settles to `completed` if no other dead or pending deliveries remain.

## Alerting guidance

- Alert on `increase(messaging_dead_letters_total[15m]) > 0` per `failure_class` (security and configuration usually need human action).
- `messaging:health --max-dead-letters=N` for simple monitoring.
- Listen to `DeliveryDeadLettered` for tenant-facing notifications ("your endpoint is failing").

## Verification

`ReplayPreservesHistoryTest`, `ReplayConcurrencyTest` (two replays on the same set give one effect), `ReplayAuditTest`, `DiscardSettlesMessageTest`, `ReplaySpreadTest` (available_at values are monotonic and within the spread).
