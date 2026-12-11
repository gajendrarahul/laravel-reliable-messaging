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
| `messaging.worker.started` / `stopping` / `stopped` | INFO | Lifecycle |
| `messaging.worker.capability_refused` | CRITICAL | Unsupported database |
| `messaging.worker.uncertified_database` | WARNING | Version warning |
| `messaging.worker.database_unreachable` | ERROR | Lost connection; the worker retries with backoff |
| `messaging.worker.reconnect_failed` | DEBUG | A reconnect attempt failed |
| `messaging.wakeup_unavailable` | WARNING (at most once a minute) | Redis cannot be reached; the worker polls |
| `messaging.delivery.succeeded` | DEBUG (INFO when `observability.log_level=info`) | 2xx |
| `messaging.delivery.failed` | WARNING (transient) / ERROR (others) | Failure |
| `messaging.delivery.dead_lettered` | WARNING | DLQ |
| `messaging.delivery.deferred` | DEBUG | Deferral |
| `messaging.delivery.stale_result_discarded` | WARNING | C3 triggered |
| `messaging.lease.recovered` | INFO (summary per run) / DEBUG (per item) | Recovery |
| `messaging.settle.repaired` | WARNING | The settle sweep found inconsistencies |
| `messaging.circuit.opened` / `half_opened` / `closed` | WARNING / INFO / INFO | Breaker |
| `messaging.endpoint.timeout_clamped` | WARNING | Lease clamp |
| `messaging.endpoint.host_not_found` | WARNING | An endpoint's host name does not exist in DNS |
| `messaging.inbox.rejected` | INFO (WARNING if the rate exceeds a threshold) | Verification failures, with the reason |
| `messaging.inbox.duplicate_payload_mismatch` | WARNING | Same key, different body |
| `messaging.inbox.lease_exceeded` | WARNING | Slow processor |
| `messaging.internal_error` | ERROR | Pipeline exception (class, stage, ids; stack trace at DEBUG) |
| `messaging.tenant.skipped` | ERROR | A tenant could not be served |
| `messaging.transaction_leak` | CRITICAL | Processor left a transaction open |
| `messaging.listener_failed` | ERROR | Event listener exception |

## Correlation

- `MessageContext` is created per HTTP request (by the optional `CorrelationMiddleware`, which reads `X-Correlation-Id` when `observability.trust_incoming_correlation=true`, default false, and otherwise generates a UUIDv7) or per inbox message (correlation inherited from the stored row, causation = the inbox message id).
- Recorded messages store it. The envelope carries it. Worker log lines include it. One correlation id therefore links the originating request, the outbound deliveries, and, through causation, the inbound processing.

## Volume guidance

At INFO, a healthy worker logs only lifecycle and per-run summaries (O(1) lines per minute). Per-item lines are at DEBUG. Failures are always logged.
