# Logging

## Standard context keys

| Key | Present when |
|---|---|
| `messaging.direction` | always (`outbound` / `inbound` / `system`) |
| `tenant_id` | Whenever a tenant is known |
| `message_id`, `delivery_id`, `endpoint_id` | Outbound items |
| `inbox_message_id`, `source` | Inbound items |
| `attempt` | Attempt-related lines |
| `worker_id` | Worker processes |
| `correlation_id`, `causation_id` | When known |
| `event_type` | Item lines |
| `lease` | First 8 chars of the lease token (debug lines only) |
| `duration_ms`, `http_status`, `failure_class`, `failure_code` | Outcome lines |

## Message catalog (constant strings)

| Message | Level | When |
|---|---|---|
| `messaging.worker.started`, `messaging.worker.stopping`, `messaging.worker.stopped` | INFO | Lifecycle of an outbox worker |
| `messaging.inbox_worker.started`, `messaging.inbox_worker.stopping` | INFO | Lifecycle of an inbox worker |
| `messaging.inbox_worker.database_unreachable` / `messaging.inbox_worker.reconnect_failed` | ERROR / DEBUG | As the outbox worker's lines of the same name |
| `messaging.worker.capability_refused` | CRITICAL | Unsupported database |
| `messaging.database_warning: <text>` | WARNING | The database works but is not a certified version, or has a setting to look at. The text says which |
| `messaging.worker.database_unreachable` | ERROR | Lost connection; the worker retries with backoff |
| `messaging.worker.reconnect_failed` | DEBUG | A reconnect attempt failed |
| `messaging.wakeup_unavailable` | WARNING (at most once a minute) | Redis cannot be reached; the worker polls |
| `messaging.delivery.succeeded` | DEBUG (INFO when `observability.log_level=info`) | 2xx |
| `messaging.delivery.failed` | WARNING (transient) / ERROR (others) | Failure |
| `messaging.delivery.dead_lettered` | WARNING | DLQ |
| `messaging.delivery.deferred` | DEBUG | Deferral |
| `messaging.delivery.stale_result_discarded` | WARNING | C3 triggered |
| `messaging.lease.recovered` | INFO | Recovery summary per run |
| `messaging.settle.repaired` | WARNING | The settle sweep found inconsistencies |
| `messaging.endpoint.timeout_clamped` | WARNING | Lease clamp |
| `messaging.endpoint.host_not_found` | WARNING | An endpoint's host name does not exist in DNS |
| `messaging.inbox.rejected` | WARNING | Verification failures, with the reason. Other refusals (size, content type, unknown source or tenant, unreadable body, no key) are counted and published as `InboxRequestRejected`, not logged |
| `messaging.inbox.duplicate_payload_mismatch` | WARNING | Same key, different body |
| `messaging.inbox.lease_exceeded` | WARNING | Slow processor |
| `messaging.internal_error` | ERROR | Pipeline exception (class, stage, ids; stack trace at DEBUG) |
| `messaging.tenant.skipped` | ERROR | A tenant could not be served |
| `messaging.listener_failed` | ERROR | Event listener exception |
| `messaging.transaction_leak` | CRITICAL | Host code, usually an event listener, left a transaction open on LRM's connection. It was rolled back; `after` names the event class or the step that ran just before |
| `messaging.wakeup_failed` | WARNING | A Redis wake-up could not be sent after a commit; the worker's poll covers it |
| `messaging.tenant_connection_mismatch` | CRITICAL | A tenant's connection reached another tenant's database; the tenant is not served |
| `messaging.tenant_deactivation_failed` | ERROR | A tenant's connection could not be released |
| `messaging.internal_error.trace` | DEBUG | The stack trace for the `messaging.internal_error` line before it |
| `messaging.inbox.store_failed` / `messaging.inbox.verifier_failed` / `messaging.inbox.event_failed` | ERROR | The inbox endpoint could not store a message, a verifier threw, or an event listener threw. The request still gets a safe answer |
| `messaging.inbox.lease_recovered` | INFO | Inbox recovery summary per run |
| `messaging.inbox.lease_lost_before_run` / `messaging.inbox.lease_lost_during_run` | WARNING | The lease changed hands, so the result was not stored |
| `messaging.inbox.stale_result_discarded` | WARNING | A processor result arrived after its lease was lost (C3 for the inbox) |
| `messaging.inbox.outcome_not_stored` | ERROR | The processor's outcome could not be written |
| `messaging.inbox.processed` | DEBUG | A message was processed |
| `messaging.inbox.failed` | WARNING | A run failed and will be retried |
| `messaging.inbox.dead_lettered` | WARNING (transient, attempts used up) / ERROR (others) | A message was dead-lettered. A processor that broke its transaction is here with `failure_code = transaction_leak` |
| `messaging.metric` | DEBUG | One metric, written by `LogMetricsRecorder` |
| `messaging.metrics_failed` / `messaging.metrics_rejected` | WARNING (at most once a minute) | The metrics recorder threw, or a metric or label was not in the catalog |

- **Circuit changes are not logged.** Use the `Circuit*` events or `messaging_circuit_transitions_total`.
- **Sizes are not secrets.** A number under a key that ends in `_bytes`, `_count`, `_size`, `_length`, `_seconds` or `_ms` is logged even if the key contains a word such as `payload` (I-96).

## Correlation

- `MessageContext` is created per HTTP request (by the optional `CorrelationMiddleware`, route alias `messaging.correlation`, which reads `X-Correlation-Id` when `observability.trust_incoming_correlation=true`, default false, and otherwise generates a UUIDv7) or per inbox message (correlation inherited from the stored row, causation = the inbox message id).
- Recorded messages store it. The envelope carries it. Worker log lines include it. One correlation id therefore links the originating request, the outbound deliveries, and, through causation, the inbound processing.

## Volume guidance

At INFO, a healthy worker logs only lifecycle and per-run summaries (O(1) lines per minute). Per-item lines are at DEBUG. Failures are always logged.
