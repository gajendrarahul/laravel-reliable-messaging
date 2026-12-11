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

Backlog gauges come from database counts, which are expensive at scale, so **workers never collect them**. Collecting in workers would need coordination to avoid N workers running the same counts. They are collected by `outbox:status --metrics` (pushes the gauges to the bound `MetricsRecorder`) or by `messaging:health`. Run either from the scheduler every `observability.backlog_collect_interval_seconds` (default 30) or from the scrape handler. In multi-process PHP deployments, a shared metrics registry (for example a Redis-backed promphp storage) makes the gauges visible to the exporter. That Redis use is metrics-only and is not authoritative (ADR-016). Counts use the partial or composite claim and DLQ indexes. On MySQL, the `pending` and `in_flight` counts are bounded by `LIMIT 100001` and reported as `100000+` beyond that.

## Example alerts

| Alert | Expression (PromQL) |
|---|---|
| Delivery backlog stale | `messaging_outbox_oldest_pending_age_seconds > 300` for 5m |
| Dead letters appearing | `increase(messaging_dead_letters_total[15m]) > 0` |
| Circuits open | `messaging_circuits{state="open"} > 0` for 10m |
| Workers losing leases | `rate(messaging_stale_results_discarded_total[10m]) > 0` |
| Internal errors | `increase(messaging_worker_internal_errors_total[5m]) > 0` |
| Inbox signature failures spike | `rate(messaging_inbox_requests_total{result="rejected_signature"}[5m]) > 1` |
