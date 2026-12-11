# Failure Injection

Failure-injection tests prove the recovery table in [recovery-architecture](../architecture/recovery-architecture.md). Each crash point R1–R13 has a test.

## Techniques

| Technique | How | Used for |
|---|---|---|
| Process kill | `posix_kill($pid, SIGKILL)` on a worker process at a hook point. Hooks are test-only `FailpointRegistry` checks (`Failpoint::hit('after_begin_attempt')`) compiled to no-ops unless `LRM_FAILPOINTS` is set. | R4–R7, R11 |
| Host transaction abort | Throw inside `Messaging::transaction()` after `record()` | R1 |
| Lost DB connection | Kill the backend from another connection: PostgreSQL `pg_terminate_backend(pid)`, MySQL `KILL <id>` | R8 |
| Network faults | Toxiproxy (Docker) between the worker and the receiver: latency, timeouts, reset, bandwidth limits | Transient classification, timeouts, partial responses |
| Endpoint behaviors | The scripted receiver: random 5xx, 429 with Retry-After, slow responses, huge bodies, redirects | Retry, circuit, limits |
| Clock-relevant | Rewrite `lease_expires_at`/`available_at`/`next_probe_at` | Expiry paths without waiting |
| Missing breaker row | Delete the row before delivery | R13 |
| Settle skipped | A failpoint that skips settle in T4 | R12 (the sweep repairs it) |

Failpoints exist only in `Testing\Failpoints` and are referenced by `src/` through a `Failpoint::hit()` static call that is a constant-false branch in production. P11 verifies with a benchmark that the overhead is negligible, or replaces it with a compile-time strategy.

## Required scenarios

| ID | Scenario | Expected |
|---|---|---|
| FI-1 | kill -9 after begin-attempt, before HTTP | Attempt `abandoned`, retried, eventually delivered. The receiver got 0 or 1 extra requests. |
| FI-2 | kill -9 after the HTTP response, before T4 | The receiver got a duplicate `webhook-id`. Final state delivered. Attempts: abandoned + delivered. |
| FI-3 | kill -9 during T4 | Same as FI-2 |
| FI-4 | `pg_terminate_backend` / `KILL` during claim | No rows left `in_flight` with a NULL token. The rows are claimable. |
| FI-5 | Host rollback after record, 30% random, 10k iterations | Business rows == messages |
| FI-6 | Inbox: kill -9 inside the processor after its write | The business row is absent after the crash, present exactly once after recovery |
| FI-7 | Inbox: crash after commit, before the 202 is sent (failpoint in the controller) | The sender retry gives a duplicate 202. Processed once. |
| FI-8 | Endpoint flaps (Toxiproxy timeout 50%) for 10 min with 4 workers | All delivered or dead-lettered within the horizon. Attempt counts ≤ max. The circuit opened and closed at least once. |
| FI-9 | All workers killed for longer than the lease. Only `outbox:recover-expired` from the scheduler runs. | Leases recovered. Health WARNING appears and then clears. |
| FI-10 | Chaos (S2): random kills every 2–10 s, 15 min, both engines | Drains to 0 non-terminal. Invariants hold. |
| FI-11 | Separate mode: one tenant database dropped mid-run | The worker skips that tenant with backoff. Other tenants are unaffected. |
