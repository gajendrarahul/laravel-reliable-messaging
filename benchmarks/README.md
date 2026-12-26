# Benchmarks

The harness of docs/testing/performance-testing.md. Nothing here is part of the package: it is not
installed, not autoloaded, and uses the test fakes for the transport and DNS.

    docker compose up -d                  # the test databases
    php benchmarks/bench.php b1 b3 b7 b11 b12 b6 --server=pgsql18 --out=benchmarks/results/<date>-<env>
    scripts/bench-all.sh benchmarks/results/<date>-<env>      # every scenario, both engines (about an hour)

It **destroys the data of the test database** it is pointed at. Never point it at anything else.

| Scenario | What it runs | Where the figure comes from |
|---|---|---|
| B1, B2 | N processes looping `Messaging::transaction(insert a business row + record)`; endpoints 0/1/10/50, payload 1/16/240 KiB, processes 1/4/16 | rows added to `outbox_messages` and `outbox_deliveries` during the window |
| B3, B4 | W `OutboxWorker` processes against a pre-seeded backlog, W = 1/4/8/16/32, batch 1/10/50; lock waiters sampled once a second and the server's deadlock counter | rows added to `outbox_attempts` during the window |
| B5 | not here: asserted by tests (`RecordQueryBudgetTest`, `ClaimTest`, `HealthyEndpointNoWritesTest`) | |
| B6, S16 | one worker over N deliveries; resident memory read from `/proc/<pid>/status` every 10 s | the operating system |
| B7 | B3 with 50% of the sends answered 503, against 0% | attempts per second |
| B11, S15 | 8 processes claiming batches of 10 from 10,000 pending rows with 0 and N terminal rows; each claim timed | the process times the claim call only |
| B12 | `outbox:prune` over N finished messages, each with a delivery and an attempt | wall time of the command |

Procedure: a warm-up (`--warmup`, 5 s), then a window (`--window`, 15 s), repeated `--repeats` (3) times,
each time on freshly migrated tables. Every row of the CSV is one repeat; nothing is averaged for you.
`environment-<engine>.json` records the hardware, versions, database settings and the git SHA. The run is
flagged in the environment file if the database is not on its production durability settings.

## What is different from the plan, and what is not here

- The warm-up is 5 s (plan: 60 s), the window 15 s (plan: 5 minutes), and the terminal dataset 1M rows
  (plan: 10M) for B11 and B12. A longer run is `--warmup=60 --window=300 --terminal=10000000`.
- B6 runs 200,000 deliveries in the baseline (S16 says 1M); `scripts/memory-soak.sh` is the full run, on one engine.
- The transport is an in-process fake that answers immediately, so the figures are the database path and
  the PHP overhead, not network or TLS. The plan's local stub receiver is not used.
- The largest payload is 240 KiB, not 256 KiB: a 256 KiB body is over the package's own payload limit once
  it is wrapped in the JSON envelope.
- The database and the workers share one laptop under WSL2. **The databases' data directories are on a
  RAM-backed tmpfs** (docker-compose.test.yml), so a commit never waits for a disk even though the servers
  run with the production durability settings (`synchronous_commit=on`,
  `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`). Commit latency on a real disk is **not measured**,
  and every throughput figure is therefore what the database path allows when the disk costs nothing. The
  servers also run with their container defaults for memory (PostgreSQL `shared_buffers` 128 MB, InnoDB
  buffer pool 128 MB). This is not the NVMe reference environment of the plan: the figures say what this
  machine did, and S15 on the reference environment remains to be measured there.
- B6 in the baseline is one worker over 200,000 deliveries planned, and the PostgreSQL run stopped at
  178,958 because the laptop suspended and the wall clock passed the run's cap (`LRM_BENCH_MEMORY_MAX_SECONDS`).
  Memory did not move in either run. The 1,000,000 deliveries of S16 came later: `results/2026-12-24-s16-wsl2`
  (PostgreSQL) and `results/2026-12-26-s16-linux-i5-4210u` (MySQL).
- The worker of B6 uses a transport that keeps nothing. The test `FakeTransport` records every request, so it
  grows without limit and would read as a leak in the worker; B3 to B11 use that recording fake, which
  only costs memory, not time worth measuring against a database round trip, and B3 to B11 do not read memory.
- The harness aborts a run in which deliveries dead-letter when none should, or in which nothing is
  delivered. An earlier run of this harness used a placeholder secret that no endpoint could decrypt, every
  delivery dead-lettered, and its "attempts per second" counted failures. Those results were thrown away.
- B8 (tenant switching with 10/100/1,000 databases), B9 (inbox HTTP ingestion) and B10 (inbox processing)
  have no harness yet. B9 needs k6 or wrk, which this machine does not have.
- Seeded rows have hash-derived ids (random, not time ordered), unlike real UUIDv7 ids, which makes the
  seeded indexes somewhat worse than a real one would be.
