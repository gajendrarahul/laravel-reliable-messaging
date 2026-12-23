# Failure Injection

Failure-injection tests prove the recovery table in [recovery-architecture](../architecture/recovery-architecture.md). Each crash point R1–R13 has a test.

## Techniques

| Technique | How | Used for |
|---|---|---|
| Process kill | `posix_kill($pid, SIGKILL)` on a worker process at a hook point. The hook points are seams that already exist, such as a transport that kills its own process. | R4–R7, R11 |
| Host transaction abort | Throw inside `Messaging::transaction()` after `record()` | R1 |
| Lost DB connection | Kill the backend from another connection: PostgreSQL `pg_terminate_backend(pid)`, MySQL `KILL <id>` | R8 |
| Network faults | Toxiproxy (Docker) between the worker and the receiver: latency, timeouts, reset, bandwidth limits | Transient classification, timeouts, partial responses |
| Endpoint behaviors | The scripted receiver: random 5xx, 429 with Retry-After, slow responses, huge bodies, redirects | Retry, circuit, limits |
| Clock-relevant | Rewrite `lease_expires_at`/`available_at`/`next_probe_at` | Expiry paths without waiting |
| Missing breaker row | Delete the row before delivery | R13 |
| Settle skipped | Change the rows so that a message is left unsettled | R12 (the sweep repairs it) |

There are no failpoints in `src/` (see the end of this page).

## Required scenarios

| ID | Scenario | Expected |
|---|---|---|
| FI-1 | kill -9 after begin-attempt, before HTTP | Attempt `abandoned`, retried, eventually delivered. The receiver got 0 or 1 extra requests. |
| FI-2 | kill -9 after the HTTP response, before T4 | The receiver got a duplicate `webhook-id`. Final state delivered. Attempts: abandoned + delivered. |
| FI-3 | kill -9 during T4 | Same as FI-2 |
| FI-4 | `pg_terminate_backend` / `KILL` during claim | No rows left `in_flight` with a NULL token. The rows are claimable. |
| FI-5 | Host rollback after record, 30% random, 10k iterations | Business rows == messages |
| FI-6 | Inbox: kill -9 inside the processor after its write | The business row is absent after the crash, present exactly once after recovery |
| FI-7 | Inbox: crash after commit, before the 202 is sent (a callback after the commit) | The sender retry gives a duplicate 202. Processed once. |
| FI-8 | Endpoint flaps (Toxiproxy timeout 50%) for 10 min with 4 workers | All delivered or dead-lettered within the horizon. Attempt counts ≤ max. The circuit opened and closed at least once. |
| FI-9 | All workers killed for longer than the lease. Only `outbox:recover-expired` from the scheduler runs. | Leases recovered. Health WARNING appears and then clears. |
| FI-10 | Chaos (S2): random kills every 2–10 s, 15 min, both engines | Drains to 0 non-terminal. Invariants hold. |
| FI-11 | Separate mode: one tenant database dropped mid-run | The worker skips that tenant with backoff. Other tenants are unaffected. |

## Where each scenario is tested (P11)

| ID | Test | Notes |
|---|---|---|
| FI-1 | `Failure/WorkerCrashTest` | The kill is at the send, through a test seam in the transport, not a failpoint (below). |
| FI-2, FI-3 | `Failure/CrashAfterResponseTest`, `Failure/WorkerCrashTest` | |
| FI-4 | `Failure/LostConnectionDuringClaimTest` | |
| FI-5 | `Failure/RecordingConsistencySoakTest` | 10,000 iterations by default, 30% host rollbacks. `LRM_TEST_SOAK_ITERATIONS`, `LRM_TEST_SEED`. |
| FI-6, FI-7 | `Failure/InboxCrashTest`, `Integration/InboxFailpointTest` | |
| FI-8 | `Failure/NetworkFlappingTest`, `Failure/FlappingEndpointTest`, `Failure/FlappingEndpointWithBreakerTest` | `NetworkFlappingTest` sends real HTTP from 4 workers through Toxiproxy: 20 s by default, `LRM_TEST_FLAP_SECONDS=600` for the 10 minutes, `LRM_TEST_SEED` repeats the timing. The network swallows every request for 4 to 7 s, then none for 4 to 7 s, instead of half of the requests at random, so that the circuit opens in a short run too. The other two use a scripted endpoint. `Failure/NetworkFaultTest` covers single network faults through Toxiproxy (both Toxiproxy tests skip without `LRM_TEST_TOXIPROXY_PORT`). |
| FI-9 | `Failure/AllWorkersDownTest` | |
| FI-10 | `Failure/ChaosTest`, `scripts/chaos.sh` | 40 s and 1,200 deliveries by default, about 85 s for both engines. `scripts/chaos.sh 900` is the 15 minutes of S2. A failing run prints its seed (`LRM_TEST_SEED`). |
| FI-11 | `Failure/TenantDatabaseDroppedMidRunTest` | |

**Failpoints.** `src/` has no `Failpoint::hit()` call. The tests inject failures through seams that already exist
(the transport, the audit log, the clock, process kills) and by changing rows, so there is no failpoint overhead to
measure and no production branch to compile out. The original plan had a `Failpoint` class; it was not needed.

