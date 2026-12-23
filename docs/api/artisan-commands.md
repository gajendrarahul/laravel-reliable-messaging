# Artisan Commands

All commands below are implemented. The phase that built each one is in its heading.

## Common conventions

**Exit codes** (all commands except `messaging:health`):

| Code | Meaning |
|---|---|
| 0 | Success. For workers: a graceful stop. |
| 1 | Runtime failure (an unexpected exception, or the database became unreachable during the run) |
| 2 | Invalid usage or configuration (bad options, `InvalidConfiguration`, a missing tenant scope) |
| 3 | Unsupported or unsafe database (capability check failed, read-only primary, missing claim index) |

`messaging:health` uses monitoring conventions: 0 OK, 1 WARNING, 2 CRITICAL, 3 UNKNOWN.

**Tenant options** (where applicable): `--tenant=ID` (repeatable), `--all-tenants`, `--exclude-tenant=ID` (repeatable, workers only), `--tenant-shard=K/N` (workers only, separate mode). In `shared` and `separate` modes, **mutating bulk commands** (retry, discard, prune, recover) require either `--tenant` or `--all-tenants`. Otherwise they exit 2. In `single` mode the tenant is implicitly `default`.

**Output:** human-readable by default. `outbox:recover-expired`, `outbox:status` and `messaging:health` also take `--json`. Every mutating command supports `--dry-run`, which prints what would change and exits 0 without writing.

**Actor:** mutating operator commands take `--actor=` (default `cli:{OS user}`). Replay and discard require `--reason=`.

---

## outbox:work (P4)

**Purpose:** a long-running outbound worker: claim, deliver, record, recover.

| Option | Default | Meaning |
|---|---|---|
| `--batch=` | `delivery.batch_size` (10) | Claim size, 1..500 |
| `--sleep-min=` / `--sleep-max=` | 250 / 5000 ms | Adaptive idle sleep (doubles while idle, resets on work) |
| `--max-jobs=` | 0 (unlimited) | Stop after N deliveries processed |
| `--max-time=` | 0 | Stop after N seconds (at a batch boundary) |
| `--memory=` | 128 (MB) | Stop when `memory_get_usage(true)` exceeds it |
| `--once` | off | Process a single claim cycle, then exit |
| `--stop-when-empty` | off | Exit 0 when a full cycle claims nothing |
| `--recovery-interval=` | 30 | Seconds between inline recoveries (0 disables; then the scheduled command is required) |
| `--name=` | n/a | Optional label appended to worker_id |
| `--db-retry-limit=` | 0 (forever) | Reconnect attempts before exiting 1 |
| tenant options | n/a | See above |

**Tenant behavior:** shared mode claims across tenants unless filtered. Separate mode does round-robin over `tenants()` (see [separate-database](../tenancy/separate-database.md)).
**Expected output:** start banner (worker id, driver, server version, tenancy mode, options). `-v` adds one line per delivery: `delivered|retry|dead|deferred|stale d=<id8> e=<id8> a=<n> <status> <ms>ms`. A summary on stop.
**Failure behavior:** a capability failure at start exits 3. Configuration invalid (including an unreadable `http.ca_bundle`), bad options, or a PHP without the curl extension exits 2. More than `delivery.max_consecutive_internal_errors` internal errors in a row exits 1. Lost database connection: retry the connection with backoff (1, 2, 4 … 30 s) while logging ERROR, and exit 1 after `--db-retry-limit` (default 0 = forever). A per-tenant failure in separate mode skips the tenant with backoff.
**Operational safety:** safe to run any number of instances. SIGTERM finishes the current attempt and releases unstarted items. Recommended supervisor `stopwaitsecs` ≥ `timeout + connect_timeout + 10` (30 s with the defaults).

## inbox:work (P8, done)

The same options and semantics as `outbox:work`, applied to `inbox_messages` and processors. Additional option: `--source=` (repeatable), which filters by source and adds `AND source IN (…)` to the claim. With the default indexes this filter is applied inside the range scan. Expected `-v` line: `processed|retry|dead|skipped|stale m=<id8> s=<source> t=<event_type> a=<n> <ms>ms`.
**Safety:** SIGTERM waits for the running processor (bounded by `inbox.lease_seconds`), then exits.

## outbox:recover-expired (P4)

**Purpose:** run lease recovery once (and the settle sweep) for outbox and/or inbox.
Options: `--target=outbox|inbox|all` (default all), `--limit=` (default 1000 rows per database, so per tenant only in `separate` mode), `--dry-run`, tenant options.
**Output:** a table of tenant, target, released (unstarted), abandoned→retry, abandoned→dead, settled.
Also `--actor=` (default `cli:<OS user>`, written to the audit log) and `--json`.  With `--target=all` it recovers both and prints one table; `--json` has `tenants` (summed), `targets` and `failed`.
**Exit:** 0. 2 on bad options. 3 when the capability check fails. 1 on a database error, or when a tenant could not be recovered.
**Safety:** idempotent and concurrency-safe (SKIP LOCKED). Recommended schedule: every minute with `->withoutOverlapping()`. Overlap protection is not needed for correctness.

## outbox:status (P9, done)

**Purpose:** a read-only operational snapshot.
Options: `--tenant=` / `--all-tenants`, `--endpoint=` (id or name; tenant required), `--json`, `--exact` (exact terminal counts on MySQL), `--metrics` (sets the backlog gauges of [metrics](../observability/metrics.md#backlogcollector) from this report, totals over the tenants it covers, for recorders that push; in `separate` mode this is how the gauges are set, OD-23). Refused with exit 2 together with `--endpoint` or `--tenant`: the gauges are totals).
**Output (per tenant or global):** counts by delivery status; oldest pending age (`db_now - min(available_at)` for eligible rows); the in-flight count and how many have expired leases; dead letters (count, oldest); circuits by state with the endpoint names of the open ones; deferred deliveries with the oldest deferral age (OD-04); messages by status; inbox counts by status.
**Exit:** 0. 1 on a database error. 2 on bad options (including an unknown `--endpoint`). 3 when the capability check fails.
**JSON:** `{tenants: {<id>: {deliveries, oldest_pending_age_seconds, in_flight: {count, lease_expired}, dead_letters: {count, oldest_age_seconds}, circuits: {by_state, unhealthy_endpoints}, deferred: {count, oldest_age_seconds}, messages, inbox}}, estimated_finished, failed}`. With `--endpoint`, `messages` and `inbox` are left out. See consistency-review I-76 and I-77.
**Safety:** read-only. Uses only indexed queries (partial indexes on PostgreSQL). On MySQL, counting finished rows can be slow on huge tables, so without `--exact` the finished states are left out of the counts and one estimate for the whole database, from `information_schema`, is reported as `estimated_finished` (I-77).

## outbox:retry-dead-letters (P6)

**Purpose:** controlled replay of dead-lettered deliveries.
**Arguments:** `ids*` (optional delivery ids).
**Options:** `--endpoint=`, `--event-type=`, `--failure-class=`, `--failure-code=`, `--since=`, `--until=` (dead_lettered_at), `--limit=` (default 100, max 10000), `--attempt-budget=` (default `retry.max_attempts`), `--spread=` (seconds over which available_at is staggered, default 0), `--reason=` (required), `--actor=`, `--dry-run`, `--force` (skip the confirmation prompt), tenant options.
**Behavior:** select matching dead letters (ordered by `dead_lettered_at`), then in batches of 100 (each batch one T10 transaction): set `pending`, `available_at = db_now() + i × spread / n`, `max_attempts = attempt_count + budget`, `replay_count + 1`, clear `dead_lettered_at`, insert an audit row per delivery, and settle the affected messages.
**Output:** the number selected with the first 20 ids, then the number replayed and skipped.
**Selection:** delivery ids or filter options, not both. Ids need exactly one `--tenant` in shared and separate mode. `--endpoint` takes an id or a name, looked up within each tenant. `--limit` applies to the whole run, across tenants.
**Exit:** 0. 2 on bad options, including a missing `--reason` or tenant scope. 3 when the capability check fails. 1 on a database error, or when a tenant could not be processed.
**Safety:** shows the count and asks for confirmation unless `--force` or `--no-interaction` is given. Attempt history is never deleted. Replaying a large backlog to an endpoint with an open circuit just defers. Use `--spread` to avoid a thundering herd.

## outbox:discard-dead-letters (P6, additional)

The same filters as retry. Moves dead letters to `cancelled` with audit. Requires `--reason`. Irreversible.

## outbox:prune (P6)

**Purpose:** delete terminal outbound data past retention.
Options: `--delivered-days=` (default `retention.delivered_days` = 7), `--include-dead-letters` with `--dead-letter-days=` (required when included, no default), `--chunk=` (default 1000), `--sleep-ms=` (between chunks, default 50), `--max-runtime=` (seconds, default 300), `--dry-run`, tenant options.
**Behavior:** select messages in `completed`/`no_destinations` with `completed_at < cutoff`. For each chunk, in one transaction: delete their attempts, then deliveries, then messages. When `--include-dead-letters` is given, messages in `dead_lettered` whose deliveries are all terminal and whose `updated_at < dead-letter cutoff` are pruned the same way. Audit rows are never pruned by this command.
**Exit:** 0 (including when `--max-runtime` stops it early, with a note). 2 on bad options, such as `--include-dead-letters` without `--dead-letter-days` or the reverse. 3 when the capability check fails. 1 on error.
**Safety:** never touches `pending`/`in_flight` rows. Short chunk transactions limit lock time and replication lag.

## inbox:retry-dead-letters (P8, done)

The same as the outbox version, with filters `--source=`, `--event-type=`, `--failure-code=`, `--since=`, `--until=`, `ids*`, and the options `--limit=` (default 100, max 10000), `--attempt-budget=` (default `inbox.max_attempts`), `--spread=` (default 0), `--reason=` (required), `--actor=`, `--dry-run`, `--force` and the tenant options.

## inbox:discard-dead-letters · inbox:prune (P8, done; additional)

`inbox:discard-dead-letters` takes the same filters and options as the retry, without `--attempt-budget` and `--spread`. It moves dead letters to `skipped`, with an audit row. Irreversible.

`inbox:prune`: `--processed-days=` (default `retention.inbox_processed_days` = 30), `--chunk=` (default 1000), `--sleep-ms=` (default 50), `--max-runtime=` (default 300), `--dry-run`, tenant options. Deletes `processed`/`skipped` rows and their attempts. **Warning, printed every run:** after pruning, a re-sent duplicate with the same idempotency key is accepted and processed again. Retention must exceed the sender's retry horizon.

## messaging:health (P10, done)

**Purpose:** a monitoring probe. Read-only.
Options: `--json`, `--tenant=` / `--all-tenants`, `--profile=full|inbox` (default full; `inbox` runs only the readiness checks of a web node: reachable, writable, migrated), `--tenant-timeout=` (default 5 s per tenant; once a tenant has used its time, the checks that are left are not run and the tenant is UNKNOWN), `--max-backlog-age=` (default 300 s; WARNING over it, CRITICAL over twice it), `--max-dead-letters=` (default 0; WARNING when more), `--max-open-circuits=` (default 0; WARNING when more), `--recovery-interval=` (default 30; a lease that has been expired for more than five times this is reported, because nothing is recovering it).
**Checks:** the list and the severities are in [health-checks](../observability/health-checks.md). The report never contains a secret, a URL, an error message from the database or a stack trace; a failure is named by its exception class.
**Output:** text by default; `--json` prints the report of the health-checks document.
**Exit:** (a tenant asked for with `--tenant` that does not exist in `separate` mode is UNKNOWN, exit 3) 0 OK (INFO counts as OK), 1 WARNING, 2 CRITICAL, 3 UNKNOWN. Bad options also exit 3: a probe that could not run has not found the system healthy. A database that does not answer is CRITICAL (exit 2) and the other database checks are not run. In `separate` mode the exit code is the worst status across tenants, and the JSON has a breakdown per tenant. In `shared` mode a tenant must be chosen with `--tenant` or `--all-tenants`; `--all-tenants` judges the whole database as one entry, `--tenant` judges each tenant named on its own rows.
**Safety:** read-only. Every query uses an index or a limit and carries a server-side time limit. Measured on a table of 1,000,000 finished rows: 16 to 18 ms for the whole command on PostgreSQL 18 and MySQL 8.4 (`HealthCostTest`).
