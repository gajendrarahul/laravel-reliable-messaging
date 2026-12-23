# Performance Testing and Benchmark Plan

**No results are recorded in this document.** Results are produced by running the harness and are committed under `benchmarks/results/<date>-<env>/` with raw output. Optimizations must never weaken a guarantee: no skipped settles, no claim without SKIP LOCKED, no batching T4 across items in one transaction (a failure would roll back unrelated deliveries).

## Reference environment (to be fixed in P11 and recorded with every run)

| Item | Recorded value |
|---|---|
| Hardware | CPU model and cores, RAM, disk type (NVMe SSD required), same host or separate hosts for the DB and workers |
| OS / kernel | Version |
| PHP | Version, opcache on, JIT setting, extensions |
| Laravel | Version |
| PostgreSQL | Version, `shared_buffers`, `max_connections`, `synchronous_commit`, autovacuum settings |
| MySQL | Version, `innodb_buffer_pool_size`, `innodb_flush_log_at_trx_commit`, `binlog_format`, `sync_binlog` |
| Network | Latency between the worker and the receiver (the receiver is a fast local stub returning 200 in under 1 ms unless the scenario says otherwise) |
| Dataset | Pre-seeded terminal rows (0 / 1M / 10M) to measure index health under realistic table sizes |

Durability settings stay at production defaults (`synchronous_commit=on`, `innodb_flush_log_at_trx_commit=1`). Benchmarks with relaxed durability are invalid.

## Scenarios

| # | Metric | Harness | Parameters |
|---|---|---|---|
| B1 | Messages recorded per second | `bench:record`: N concurrent PHP processes, each looping `Messaging::transaction(insert business row + record)` | Endpoints per tenant 0/1/10; payload 1/16/256 KiB; processes 1/4/16 |
| B2 | Deliveries planned per second | Derived from B1 × fan-out, plus a dedicated fan-out run with 50 endpoints | n/a |
| B3 | Deliveries processed per second | `outbox:work` × W against the stub receiver with a pre-seeded backlog | W = 1/4/8/16/32; batch 1/10/50 |
| B4 | Multiple concurrent workers / lock contention | B3 plus DB metrics: `pg_stat_activity` wait events, `pg_locks`; MySQL `performance_schema.data_lock_waits`, `Innodb_row_lock_time` | Same |
| B5 | Database query counts | `DB::listen` counters per operation | Asserted, not just measured |
| B6 | Memory | `memory_get_peak_usage(true)` sampled every 10k deliveries over 1M deliveries | Asserts S16 (< 5% growth) |
| B7 | Retry overhead | B3 with the receiver returning 503 for 50% (forces rescheduling) | Throughput delta versus B3 |
| B8 | Tenant switching overhead | Separate mode: 10/100/1,000 tenant databases, evenly loaded, with `purge_on_deactivate` on and off | Deliveries/s and connection churn |
| B9 | Inbox ingestion throughput | An HTTP load generator (k6 or wrk) against `php artisan serve`-equivalent FPM/Octane, valid signed requests, 10% duplicates | Requests/s, p95 latency, DB write rate |
| B10 | Inbox processing | `inbox:work` × W with a trivial processor that writes one row | Messages/s |
| B11 | Claim latency at scale | B3 with 10M terminal rows present | p50/p95/p99 of T2 |
| B12 | Prune throughput | `outbox:prune` over 10M terminal rows | Rows/s, replication lag if a replica is present |

## Procedure

1. `docker compose -f docker-compose.test.yml up -d --wait` brings up the pinned container versions, and `scripts/bench-all.sh` runs every scenario that has a harness (see `benchmarks/README.md`, also for what differs from this plan).
2. Warm-up of 60 s, then a 5-minute measurement window. Repeat 3 times and report the median plus min and max.
3. Capture `EXPLAIN` plans for the claim, recovery and DLQ queries before and after each run, and store them with the results.
4. Raw CSV, environment JSON, and git SHA are committed together.

## Regression policy

After the first baseline (P11), a release candidate whose B1, B3 or B9 median is more than 15% worse than the previous release on the same environment blocks the release until it is explained.
