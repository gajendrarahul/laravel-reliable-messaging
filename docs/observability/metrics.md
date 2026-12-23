# Metrics

LRM emits metrics through the `MetricsRecorder` contract. It has **no** dependency on Prometheus or any other backend. The default recorder is `NullMetricsRecorder`. Hosts bind an adapter, for example one wrapping `promphp/prometheus_client_php`. A worked example adapter appears in the P12 documentation and is not shipped.

```php
interface MetricsRecorder
{
    /** @param array<string,string> $labels */
    public function increment(string $name, array $labels = [], float $by = 1): void;
    public function gauge(string $name, float $value, array $labels = []): void;
    public function observe(string $name, float $value, array $labels = []): void; // histogram/summary
}
```
Recorders must be non-blocking and must never throw. LRM wraps every call in try/catch and logs the first failure per minute at WARNING.

## Catalog

| Name | Type | Labels | Meaning |
|---|---|---|---|
| `messaging_outbox_messages_recorded_total` | counter | `duplicate` (true/false) | Recorded after commit (counted from the `MessageRecorded` dispatch) |
| `messaging_deliveries_planned_total` | counter | none | Deliveries planned |
| `messaging_delivery_attempts_total` | counter | `outcome`, `failure_class`, `status_class` (1xx–5xx/none) | Every attempt |
| `messaging_delivery_duration_seconds` | histogram | `outcome` | Begin-attempt to response |
| `messaging_delivery_end_to_end_seconds` | histogram | none | `delivered_at − recorded_at` |
| `messaging_deliveries_deferred_total` | counter | `reason` | Deferrals |
| `messaging_dead_letters_total` | counter | `direction`, `failure_class` | Entered DLQ |
| `messaging_replays_total` | counter | `direction` | Operator replays |
| `messaging_lease_expirations_total` | counter | `direction`, `attempt_started` | Recovery |
| `messaging_stale_results_discarded_total` | counter | `direction` | C3 triggered |
| `messaging_settle_repairs_total` | counter | none | Settle sweep fixes |
| `messaging_claim_batch_size` | histogram | `direction` | Rows per claim |
| `messaging_claim_duration_seconds` | histogram | `direction`, `driver` | T2 latency |
| `messaging_circuit_transitions_total` | counter | `to` | Breaker transitions |
| `messaging_inbox_requests_total` | counter | `source`, `result` (accepted, duplicate, rejected_signature, rejected_size, rejected_tenant, error) | Ingest |
| `messaging_inbox_processing_duration_seconds` | histogram | `source`, `outcome` | Processor runtime |
| `messaging_worker_internal_errors_total` | counter | `direction`, `stage` | Pipeline bugs |
| **Backlog gauges** (set by `BacklogCollector`) | | | |
| `messaging_outbox_backlog` | gauge | `status` (pending, in_flight, dead_lettered) | Row counts |
| `messaging_outbox_oldest_pending_age_seconds` | gauge | none | `db_now − min(available_at)` over eligible rows |
| `messaging_inbox_backlog` | gauge | `status` | |
| `messaging_inbox_oldest_pending_age_seconds` | gauge | none | |
| `messaging_circuits` | gauge | `state` | Endpoints per state |

## Cardinality rules

- **Forbidden labels:** `tenant_id`, `endpoint_id`, `message_id`, `delivery_id`, URL, `worker_id`, raw `http_status` (use `status_class`), `failure_code` (unbounded in future versions; use `failure_class`, and use logs for codes).
- `event_type` is opt-in via `observability.metric_labels.event_type = true`, only for producers with a small, fixed set of event types.
- `source` is allowed because sources are defined in config (bounded).
- Every label value comes from a closed enum, except `source` and the opt-in `event_type`.

## BacklogCollector

Backlog gauges come from database counts, so they are collected seldom and only when somebody reads them. A worker in `single` or `shared` mode that serves every tenant collects them once per `observability.backlog_collect_interval_seconds` (default 30), and only when a metrics recorder is configured. Several workers may each run the same counts; they set the same totals. In `separate` mode workers do not collect them: schedule `outbox:status --metrics`, which pushes the gauges to the bound `MetricsRecorder` (I-85, OD-23). `messaging:health` does not set gauges. In multi-process PHP deployments, a shared metrics registry (for example a Redis-backed promphp storage) makes the gauges visible to the exporter. That Redis use is metrics-only and is not authoritative (ADR-016). Counts use the partial or composite claim and DLQ indexes. On MySQL only the working statuses are counted, because counting finished rows is slow there (I-77).

## Example alerts

| Alert | Expression (PromQL) |
|---|---|
| Delivery backlog stale | `messaging_outbox_oldest_pending_age_seconds > 300` for 5m |
| Dead letters appearing | `increase(messaging_dead_letters_total[15m]) > 0` |
| Circuits open | `messaging_circuits{state="open"} > 0` for 10m |
| Workers losing leases | `rate(messaging_stale_results_discarded_total[10m]) > 0` |
| Internal errors | `increase(messaging_worker_internal_errors_total[5m]) > 0` |
| Inbox signature failures spike | `rate(messaging_inbox_requests_total{result="rejected_signature"}[5m]) > 1` |

## Implementation notes (P10)

- **Guard.** Everything LRM emits goes through `GuardedMetrics`, which refuses a metric that is not in the catalog above, a label that the catalog does not list for it, and a call of the wrong kind (`gauge` on a counter). `event_type` is allowed on `messaging_outbox_messages_recorded_total` only, and only when `observability.metric_labels.event_type` is `true`. The guard catches whatever the recorder throws and logs at most one WARNING a minute (`messaging.metrics_failed`, `messaging.metrics_rejected`). `MetricLabelGuardTest` also checks that this catalog and `MetricCatalog` list the same metrics, types and labels.
- **Where each is recorded.** Counters and histograms that mirror an event are recorded when the event is published, so after commit and only for work that committed (`EventMetrics`). The rest are recorded where they happen: claims (`messaging_claim_*`, around the claim statement), `messaging_worker_internal_errors_total` (the pipeline's catch), `messaging_settle_repairs_total` (the settle sweep), the backlog gauges (below).
- **`messaging_inbox_requests_total`.** `source` is a configured source name or `unknown` (a request for a source that is not configured must not create a label value). `result`: `accepted`, `duplicate`, `rejected_signature` (`unauthorized`), `rejected_size` (`payload_too_large`), `rejected_tenant` (`unknown_tenant`, `unknown_source`), and `error` for every other rejection (`invalid_payload`, `missing_idempotency_key`, `unsupported_media_type`).
- **`messaging_inbox_processing_duration_seconds`.** `outcome` is `processed`: the event that carries the time is the successful run.
- **`messaging_delivery_end_to_end_seconds`** is observed when a delivery succeeds, once per delivery, from `DeliverySucceeded::endToEndSeconds`: the process's clock minus the message's `recorded_at` (the database's time), never below 0. A skewed application clock shows in it; `messaging:health` reports skew (I-93).
- **`direction=inbound`.** `messaging_lease_expirations_total` is counted by `InboxLeaseRecovery` once its batch committed, and `messaging_worker_internal_errors_total` by `InboxProcessorRunner` when the outcome of a run could not be stored (`stage=record_outcome`) (I-94).
- **`observability.events.delivery_succeeded=false`.** `DeliverySucceeded` is not dispatched to listeners, but `messaging_delivery_attempts_total` and the duration histogram still count it.
- **Backlog gauges.** `BacklogCollector` sets them: the outbox and inbox backlog by status, the oldest eligible pending age of each, and the circuits by state. They are totals over the tenants of the database (there is no tenant label). A worker in `single` or `shared` mode that serves every tenant (no `--tenant`, no `--exclude-tenant`) sets them once per `observability.backlog_collect_interval_seconds`, and only when `observability.metrics_recorder` is set, so a default installation makes no extra query. In `separate` mode, run `outbox:status --metrics` on a schedule (OD-23). `outbox:status --metrics` is refused with `--endpoint` and with `--tenant`, because the gauges are totals (I-95). On MySQL the counts are of the working statuses only, which is all the gauges need.

