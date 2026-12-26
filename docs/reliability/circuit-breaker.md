# Circuit Breaker

Each endpoint has its own breaker, stored in `outbox_circuit_breakers` (one row per endpoint). It stops workers from spending attempts and time on an endpoint that is evidently down, and it limits recovery to a single probe.

## What counts

| Outcome | Effect on breaker |
|---|---|
| `delivered` | Success |
| `transient_failure` with a **network or HTTP** code (`http_5xx*`, `http_408`, `http_425`, `http_429`, `connect_timeout`, `request_timeout`, `connection_*`, `dns_*`, `tls_handshake_failed`) | Failure |
| `transient_failure` with `internal_error` | Ignored (LRM's bug, not the endpoint) |
| `abandoned` (`lease_expired`) | Ignored (the cause is unknown) |
| `permanent_failure`, `security_failure`, `configuration_failure` | Ignored for counting. A permanent **4xx** proves reachability, so in `half_open` it counts as a successful probe. |

## State machine

```mermaid
stateDiagram-v2
    [*] --> closed
    closed --> closed: success (reset failures if >0) / failure < threshold (failures+1)
    closed --> open: failure and failures+1 ≥ threshold\n(opened_at=now, trips=1, next_probe_at=now+open_seconds)
    open --> open: acquire before next_probe_at → Defer(next_probe_at − now)
    open --> half_open: acquire at/after next_probe_at — conditional UPDATE wins probe_token
    half_open --> half_open: other workers acquire → Defer(probe_expires_at − now or 5 s min)
    half_open --> closed: probe success (or permanent 4xx)\n(failures=0, trips=0, probe cleared)
    half_open --> open: probe counted failure\n(trips+1, next_probe_at = now + min(open_seconds × 2^(trips−1), max_open_seconds))
    half_open --> open: probe lease expired without outcome → next acquirer may take probe\n(probe_expires_at < now treated as re-acquirable)
```

## Transition SQL (database time)

**Acquire** (T12, autocommit, before begin-attempt):
```sql
-- 1. fast path: read state
SELECT state, next_probe_at, probe_expires_at FROM outbox_circuit_breakers WHERE endpoint_id = ? AND tenant_id = ?;
-- closed → Allow (no write)
-- open/half_open → try to win the probe:
UPDATE outbox_circuit_breakers
   SET state='half_open', probe_token=:new, probe_expires_at = db_now() + :probe_lease, updated_at = db_now()
 WHERE endpoint_id = ? AND tenant_id = ?
   AND ( (state='open' AND next_probe_at <= db_now())
      OR (state='half_open' AND probe_expires_at < db_now()) );
-- 1 row → AllowProbe(:new)   0 rows → read again: open → Defer(max(1, next_probe_at − db_now())), half_open → Defer(max(5, probe_expires_at − db_now()))
```

**Record outcome** (inside T4, after the delivery update, before settle):

A success on a circuit that `acquire` saw closed and without failures stops here: no read, no write (I-73). Otherwise the row is read with `FOR UPDATE`, the pure `CircuitTransitions` decides, and at most one UPDATE stores the result (I-74). The condition column is checked on the locked row, not in the UPDATE.

| Decision held | Outcome | Condition | Writes |
|---|---|---|---|
| Allow | success | `state='closed' AND consecutive_failures > 0` | failures=0, last_success_at. **No write when already 0**, so a healthy endpoint does no breaker writes. |
| Allow | counted failure | `state='closed'` | failures+1, last_failure_at. If it reaches the threshold: state=open, opened_at, trips=1, next_probe_at |
| Allow | counted failure | `state <> 'closed'` (another worker already opened it) | last_failure_at only |
| AllowProbe(t) | success or 4xx | `probe_token = t` | closed, failures=0, trips=0, probe cleared, last_success_at |
| AllowProbe(t) | counted failure | `probe_token = t` | open, trips+1, next_probe_at with backoff, probe cleared |
| AllowProbe(t) | ignored outcome | `probe_token = t` | Release the probe (`state='open'`, next_probe_at unchanged so a probe is acquirable now, probe cleared) |

**Why deferral does not consume attempts:** the delivery never reached the endpoint. Counting it would dead-letter the whole backlog during a long outage, which is the opposite of what the breaker is for (brief §4.8).

**Only one probe:** the conditional UPDATE is atomic, and only one transaction can turn `open` with an elapsed `next_probe_at` into `half_open`. A crashed prober's probe becomes re-acquirable after `probe_expires_at`.

**Thresholds:** `failure_threshold = 5`, `open_seconds = 60`, `max_open_seconds = 900`, `probe_lease_seconds = delivery.lease_seconds`. Cooldown sequence: 60, 120, 240, 480, then 900 s.

**Deferral target:** a deferred delivery gets `available_at = next_probe_at`, at least 1 s away (open), or `db_now() + max(5, remaining probe lease)` (half-open). Many deliveries deferred to the same `next_probe_at` all become eligible together. Most of them then defer again cheaply (a read plus a release), and only one probes. To spread this, each deferral adds a jitter of `random(0, 5)` seconds.

**Disabled breaker:** `circuit_breaker.enabled = false` makes `acquire` always return Allow and `recordOutcome` do nothing (for diagnostics only, and health reports WARNING).

## Interaction with retry

- The probe is a real attempt. It increments `attempt_count`, writes an attempt row, and follows RetryPolicy on failure.
- After the circuit closes, deferred deliveries proceed normally. Their attempt counts are unaffected by the outage.
- A delivery held back for `delivery.max_deferral_seconds` (7 days) with no attempt in between is dead-lettered with `deferral_expired` (OD-04). It uses no attempt, writes no attempt row and does not touch the breaker. This happens only when the circuit is open or the endpoint is disabled. While a probe is out, deliveries keep waiting: otherwise workers that return after a long stop would give up the backlog of an endpoint that works.

## Verification

- `CircuitTransitionsTest` (pure): every row above.
- `ProbeExclusivityTest`: 16 processes race to acquire on an open circuit past `next_probe_at`. Exactly 1 AllowProbe.
- `CircuitOpenDefersTest`: an open circuit defers without sending and without using an attempt.
- `DeferralExpiryTest`: the limit, that a probe suspends it, and what restarts it.
- `HealthyEndpointNoWritesTest`: successful deliveries produce 0 UPDATEs on `outbox_circuit_breakers` (query log).

## Implementation notes (P9)

- `CircuitTransitions` (pure) is the state machine; `DbCircuitBreaker` stores what it decides. The probe is won with the conditional UPDATE above, and a failure or probe outcome is recorded with a locking read followed by one write (consistency-review I-74).
- A healthy delivery costs one SELECT in `acquire` and nothing in T4 (I-73).
- Open circuits defer for `max(1, next_probe_at - now)` seconds, half-open ones for `max(5, remaining probe lease)`, plus 0 to 5 seconds of jitter (I-72).

