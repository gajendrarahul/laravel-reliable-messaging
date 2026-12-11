# Delivery Guarantees

## Guaranteed

| Guarantee | Precise statement | Holds under |
|---|---|---|
| **Atomic recording** | A message and its deliveries exist if and only if the host transaction that recorded them committed. | Host crash at any point, database failover with synchronous commit |
| **At-least-once delivery** | Every delivery planned from a committed message is eventually either sent with a 2xx response, dead-lettered, or cancelled (endpoint archived or operator discard), provided at least one worker runs and the database is reachable. | Worker crashes (lease recovery), network failures (retry), endpoint outages (retry, circuit breaker) |
| **No silent loss** | A delivery never leaves the database without a terminal status and an attempt history. | Always. Pruning removes only terminal rows older than retention. |
| **Bounded attempts** | No delivery is attempted more than `max_attempts` times per replay budget. | Crashes included, because attempts are counted before I/O |
| **Inbound durability** | A 202 response is sent only after the inbox row is committed. | Process crash after commit (the sender may still retry, and that is deduplicated) |
| **Inbound effective-once processing** | For processors whose effects are writes on the processing connection, those effects are committed exactly once per inbox message. | Worker crash, lease expiry, duplicate receipt |

## Not guaranteed (and never advertised)

- **Exactly-once network delivery.** Example: the receiver processes the request and replies 200, the worker crashes before T4 commits, the lease expires, the attempt is recorded as `abandoned`, and the delivery is retried. The receiver gets the same `webhook-id` again. **Receivers must deduplicate on `webhook-id`.** The documentation for receivers says so prominently.
- **Ordering.** Deliveries for the same aggregate or endpoint can arrive in any order (ADR-014). Receivers that need order should use `occurred_at` plus their own versioning, or fetch the current state.
- **Bounded latency.** Latency depends on worker capacity, retry schedule, circuit state and deferrals.
- **Inbox effects outside the transaction.** If a processor sends email or calls an API directly, a crash between that call and the commit leads to a repeat. Processors should record outbound messages through the outbox instead, in the same transaction (see [idempotency](../reliability/idempotency.md#limitations)).
- **Delivery to endpoints created after recording.** Planning happens at recording time (ADR-021). There is no backfill in v1.0.

## Duplicate sources (exhaustive list)

| # | Cause | Receiver sees |
|---|---|---|
| 1 | Crash or timeout after the receiver accepted but before T4 committed | The same `webhook-id` and `webhook-delivery-id`, with a higher `webhook-attempt` |
| 2 | HTTP timeout where the receiver completed after the client gave up | The same as 1 |
| 3 | Operator replay of a dead letter that the receiver actually processed (for example it returned 500 after committing) | The same ids |
| 4 | The producer records the same fact twice **without** an idempotency key | **Different** `webhook-id` values. LRM cannot detect this. Hosts should supply `idempotencyKey()`. |

## Verification

- `CrashAfterResponseTest` (P11 failure injection): kill -9 the worker between transport return and T4. Assert that the delivery is eventually delivered with two attempts (`abandoned` and `delivered`) and that the fake receiver got 2 requests with the same `webhook-id`.
- `RollbackTest` (P2): the host transaction throws after `record()`. Assert 0 messages and 0 deliveries.
- `InboxCrashTest` (P8): the processor writes a row, then the worker is killed before commit. Assert the business row is absent, the message is later processed, and the business row exists exactly once.
