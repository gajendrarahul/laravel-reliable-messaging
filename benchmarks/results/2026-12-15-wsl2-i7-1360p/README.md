# Baseline of 2026-12-15, on a laptop

Raw output: `*-results.csv` (one row per repeat), `*-claim-latency-*.csv` (every claim time of B11), `*-memory-series.csv`
(B6), `*-explain-*.txt` (the plans of the claim, recovery and dead-letter queries, with the 0 and 1,000,000 terminal rows
of B11), `environment-*.json` (hardware, versions, settings, git SHA), `*-console.txt` (what the harness printed). The
tables below are made by `php benchmarks/summarise.php <engine>-results.csv`: median, minimum and maximum of the repeats.

**Read this before using a number.**

- This is **not the reference environment** of the plan. It is a 16-thread laptop (i7-1360p, 7.9 GB, WSL2) running
  the database and every worker on the same machine. Nothing here is a statement about production hardware.
- **The databases' data directories are RAM-backed (`tmpfs`, 3.8 GB)** and the servers run with their container
  defaults (PostgreSQL `shared_buffers` 128 MB, InnoDB buffer pool 128 MB). The durability settings are the
  production ones (`synchronous_commit=on`, `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`), but with the data
  on tmpfs a commit never waits for a disk. **Commit latency on a real disk is not measured.** Every throughput here
  is an upper bound for the disk effect, and the lower bound of nothing.
- The transport is an in-process fake that answers at once. The figures are the database path and the PHP work, not
  the network, TLS, or a receiver. B3 is therefore "deliveries per second when the receiver costs nothing".
- A 5 s warm-up, a 15 s window and 3 repeats (the plan: 60 s, 5 minutes and 3). 1,000,000 terminal rows (the plan:
  10,000,000). B6 is 200,000 deliveries (S16 asks for 1,000,000). B8, B9 and B10 have no harness.
- The working tree was not committed when this ran (`git_dirty` in the environment files), at `3e5f7dd`.
- The seeded rows have hash-derived ids, not time-ordered UUIDv7, so the seeded indexes are somewhat worse than real ones.
- "attempts per second" counts finished attempts (rows of `outbox_attempts`), and the harness fails a run in which a
  delivery dead-letters when none should, so a figure cannot be the speed of failing.

## What the numbers say, and what they do not

- **S15** (claim p95 below 20 ms with 8 workers, 1M terminal and 10k pending rows): on this machine the p95 is about 15 ms on
  PostgreSQL and 18 ms on MySQL (the worst repeat, 19.3 ms), against 11 and 18 ms with no terminal rows. It holds, on
  this machine, and on MySQL with little to spare. It has not been shown on the reference environment.
- **No deadlock and no lock waiter** was seen in B3 at 1 to 32 workers on either engine (B4). Waiters were sampled once a second.
- **B3** rises with the number of workers up to 32 on both engines (about 130 to 620 attempts per second on PostgreSQL, 115
  to 650 on MySQL), with 16 hardware threads shared with the database. Where it stops rising was not found.
- **Retries** (B7): with the circuit breaker off, 50% failures cost no throughput in attempts per second (the attempts are
  the work, and half of them fail). With the breaker on, 50% failures open it within a few attempts and the endpoint is left
  alone (about 0 attempts per second), which is the breaker working, not the cost of a retry.
- **B6** (S16): the worker's resident memory did not move over the run (a constant 74,980 KiB on PostgreSQL for 178,958
  deliveries, a constant 73,864 KiB on MySQL for 200,000). The PostgreSQL run ended at 178,958 because the laptop suspended
  and the wall clock passed the cap. S16 asks for 1,000,000, so it is shown for about a fifth of that, not for all of it.
- **B12**: pruning 1,000,000 finished messages with their deliveries and attempts: about 28,000 messages per second on PostgreSQL
  and 5,200 on MySQL, in chunks of 1,000 with no sleep. The plan asks for 10M rows and a replica.
- The B1 case of 50 endpoints plans about 21,000 (MySQL) to 27,500 (PostgreSQL) deliveries per second, from 430 to 550 messages per second.

## PostgreSQL 18.7

| Scenario | Configuration | Metric | Median | Min | Max | Repeats | Unit |
|---|---|---|---:|---:|---:|---:|---|
| b1 | processes=1 endpoints=1 payload_kib=1 | messages_per_second | 407.57 | 322.07 | 409.05 | 3 | msg/s |
| b2 | processes=1 endpoints=1 payload_kib=1 | deliveries_planned_per_second | 407.57 | 322.07 | 409.05 | 3 | deliveries/s |
| b1 | processes=4 endpoints=1 payload_kib=1 | messages_per_second | 776.91 | 719.46 | 808.66 | 3 | msg/s |
| b2 | processes=4 endpoints=1 payload_kib=1 | deliveries_planned_per_second | 776.91 | 719.46 | 808.66 | 3 | deliveries/s |
| b1 | processes=16 endpoints=1 payload_kib=1 | messages_per_second | 1289.30 | 1274.01 | 1302.34 | 3 | msg/s |
| b2 | processes=16 endpoints=1 payload_kib=1 | deliveries_planned_per_second | 1289.30 | 1274.01 | 1302.34 | 3 | deliveries/s |
| b1 | processes=4 endpoints=0 payload_kib=1 | messages_per_second | 1069.09 | 933.82 | 1071.05 | 3 | msg/s |
| b2 | processes=4 endpoints=0 payload_kib=1 | deliveries_planned_per_second | 0.00 | 0.00 | 0.00 | 3 | deliveries/s |
| b1 | processes=4 endpoints=10 payload_kib=1 | messages_per_second | 739.86 | 735.03 | 742.10 | 3 | msg/s |
| b2 | processes=4 endpoints=10 payload_kib=1 | deliveries_planned_per_second | 7398.60 | 7350.30 | 7421.04 | 3 | deliveries/s |
| b1 | processes=4 endpoints=50 payload_kib=1 | messages_per_second | 550.62 | 545.54 | 558.37 | 3 | msg/s |
| b2 | processes=4 endpoints=50 payload_kib=1 | deliveries_planned_per_second | 27530.88 | 27277.16 | 27918.49 | 3 | deliveries/s |
| b1 | processes=4 endpoints=1 payload_kib=16 | messages_per_second | 691.30 | 683.00 | 727.93 | 3 | msg/s |
| b2 | processes=4 endpoints=1 payload_kib=16 | deliveries_planned_per_second | 691.30 | 683.00 | 727.93 | 3 | deliveries/s |
| b1 | processes=4 endpoints=1 payload_kib=240 | messages_per_second | 232.41 | 205.17 | 248.61 | 3 | msg/s |
| b2 | processes=4 endpoints=1 payload_kib=240 | deliveries_planned_per_second | 232.41 | 205.17 | 248.61 | 3 | deliveries/s |
| b3 | workers=1 batch=10 | delivered_when_the_window_ended | 2759.00 | 2505.00 | 2790.00 | 3 | deliveries |
| b3 | workers=1 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=1 batch=10 | attempts_per_second | 137.39 | 128.17 | 144.10 | 3 | attempts/s |
| b4 | workers=1 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=1 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=4 batch=10 | delivered_when_the_window_ended | 5151.00 | 5092.00 | 5607.00 | 3 | deliveries |
| b3 | workers=4 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=4 batch=10 | attempts_per_second | 266.87 | 253.12 | 282.30 | 3 | attempts/s |
| b4 | workers=4 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=4 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=8 batch=10 | delivered_when_the_window_ended | 6476.00 | 6423.00 | 6485.00 | 3 | deliveries |
| b3 | workers=8 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=8 batch=10 | attempts_per_second | 323.74 | 321.91 | 327.36 | 3 | attempts/s |
| b4 | workers=8 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=8 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=16 batch=10 | delivered_when_the_window_ended | 8942.00 | 8931.00 | 9016.00 | 3 | deliveries |
| b3 | workers=16 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=16 batch=10 | attempts_per_second | 452.65 | 450.61 | 455.94 | 3 | attempts/s |
| b4 | workers=16 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=16 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=32 batch=10 | delivered_when_the_window_ended | 12149.00 | 11622.00 | 12279.00 | 3 | deliveries |
| b3 | workers=32 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=32 batch=10 | attempts_per_second | 616.62 | 615.49 | 628.95 | 3 | attempts/s |
| b4 | workers=32 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=32 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=4 batch=1 | delivered_when_the_window_ended | 4384.00 | 4316.00 | 4527.00 | 3 | deliveries |
| b3 | workers=4 batch=1 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=4 batch=1 | attempts_per_second | 217.19 | 217.07 | 227.12 | 3 | attempts/s |
| b4 | workers=4 batch=1 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=4 batch=1 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=4 batch=50 | delivered_when_the_window_ended | 5131.00 | 5094.00 | 5160.00 | 3 | deliveries |
| b3 | workers=4 batch=50 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=4 batch=50 | attempts_per_second | 252.97 | 247.50 | 267.09 | 3 | attempts/s |
| b4 | workers=4 batch=50 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=4 batch=50 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b7 | workers=8 batch=10 failing=0% breaker=off | delivered_when_the_window_ended | 6572.00 | 6205.00 | 6778.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=0% breaker=off | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=0% breaker=off | attempts_per_second | 333.83 | 305.43 | 338.32 | 3 | attempts/s |
| b7 | workers=8 batch=10 failing=50% breaker=off | delivered_when_the_window_ended | 3445.00 | 3268.00 | 3466.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=off | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=off | attempts_per_second | 347.36 | 330.75 | 349.20 | 3 | attempts/s |
| b7 | workers=8 batch=10 failing=50% breaker=on | delivered_when_the_window_ended | 26.00 | 5.00 | 70.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=on | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=on | attempts_per_second | 0.00 | 0.00 | 0.00 | 3 | attempts/s |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claim_p50 | 8.15 | 7.93 | 8.72 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claim_p95 | 11.41 | 10.23 | 11.60 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claim_p99 | 15.35 | 15.11 | 16.72 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claims_per_second | 665.46 | 624.45 | 714.90 | 3 | claims/s |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claim_p50 | 9.41 | 8.65 | 11.38 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claim_p95 | 15.41 | 11.30 | 16.02 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claim_p99 | 28.33 | 14.43 | 33.62 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claims_per_second | 554.26 | 498.49 | 623.72 | 3 | claims/s |
| b12 | terminal_rows=1000000 chunk=1000 sleep_ms=0 | messages_per_second | 27962.41 | 27962.41 | 27962.41 | 1 | msg/s |
| b6 | workers=1 batch=50 deliveries=200000 | delivered | 178958.00 | 178958.00 | 178958.00 | 1 | deliveries |
| b6 | workers=1 batch=50 deliveries=200000 | rss_at_10_percent | 74980.00 | 74980.00 | 74980.00 | 1 | KiB |
| b6 | workers=1 batch=50 deliveries=200000 | rss_at_end | 74980.00 | 74980.00 | 74980.00 | 1 | KiB |
| b6 | workers=1 batch=50 deliveries=200000 | rss_growth | 0.00 | 0.00 | 0.00 | 1 | % |

## MySQL 8.4.13

| Scenario | Configuration | Metric | Median | Min | Max | Repeats | Unit |
|---|---|---|---:|---:|---:|---:|---|
| b1 | processes=1 endpoints=1 payload_kib=1 | messages_per_second | 392.70 | 340.60 | 409.51 | 3 | msg/s |
| b2 | processes=1 endpoints=1 payload_kib=1 | deliveries_planned_per_second | 392.70 | 340.60 | 409.51 | 3 | deliveries/s |
| b1 | processes=4 endpoints=1 payload_kib=1 | messages_per_second | 813.93 | 767.39 | 817.81 | 3 | msg/s |
| b2 | processes=4 endpoints=1 payload_kib=1 | deliveries_planned_per_second | 813.93 | 767.39 | 817.81 | 3 | deliveries/s |
| b1 | processes=16 endpoints=1 payload_kib=1 | messages_per_second | 1358.71 | 1324.66 | 1467.31 | 3 | msg/s |
| b2 | processes=16 endpoints=1 payload_kib=1 | deliveries_planned_per_second | 1358.71 | 1324.66 | 1467.31 | 3 | deliveries/s |
| b1 | processes=4 endpoints=0 payload_kib=1 | messages_per_second | 829.51 | 787.18 | 863.86 | 3 | msg/s |
| b2 | processes=4 endpoints=0 payload_kib=1 | deliveries_planned_per_second | 0.00 | 0.00 | 0.00 | 3 | deliveries/s |
| b1 | processes=4 endpoints=10 payload_kib=1 | messages_per_second | 643.15 | 603.86 | 695.36 | 3 | msg/s |
| b2 | processes=4 endpoints=10 payload_kib=1 | deliveries_planned_per_second | 6431.52 | 6038.57 | 6953.61 | 3 | deliveries/s |
| b1 | processes=4 endpoints=50 payload_kib=1 | messages_per_second | 426.75 | 365.18 | 450.20 | 3 | msg/s |
| b2 | processes=4 endpoints=50 payload_kib=1 | deliveries_planned_per_second | 21337.30 | 18259.04 | 22509.85 | 3 | deliveries/s |
| b1 | processes=4 endpoints=1 payload_kib=16 | messages_per_second | 528.22 | 487.29 | 660.83 | 3 | msg/s |
| b2 | processes=4 endpoints=1 payload_kib=16 | deliveries_planned_per_second | 528.22 | 487.29 | 660.83 | 3 | deliveries/s |
| b1 | processes=4 endpoints=1 payload_kib=240 | messages_per_second | 239.55 | 136.81 | 290.24 | 3 | msg/s |
| b2 | processes=4 endpoints=1 payload_kib=240 | deliveries_planned_per_second | 239.55 | 136.81 | 290.24 | 3 | deliveries/s |
| b3 | workers=1 batch=10 | delivered_when_the_window_ended | 2440.00 | 2282.00 | 2471.00 | 3 | deliveries |
| b3 | workers=1 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=1 batch=10 | attempts_per_second | 116.68 | 112.23 | 122.64 | 3 | attempts/s |
| b4 | workers=1 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=1 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=4 batch=10 | delivered_when_the_window_ended | 4529.00 | 4373.00 | 5449.00 | 3 | deliveries |
| b3 | workers=4 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=4 batch=10 | attempts_per_second | 231.30 | 224.50 | 283.41 | 3 | attempts/s |
| b4 | workers=4 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=4 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=8 batch=10 | delivered_when_the_window_ended | 7067.00 | 6916.00 | 7498.00 | 3 | deliveries |
| b3 | workers=8 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=8 batch=10 | attempts_per_second | 351.29 | 337.54 | 371.26 | 3 | attempts/s |
| b4 | workers=8 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=8 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=16 batch=10 | delivered_when_the_window_ended | 10335.00 | 10167.00 | 10343.00 | 3 | deliveries |
| b3 | workers=16 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=16 batch=10 | attempts_per_second | 511.37 | 509.96 | 518.29 | 3 | attempts/s |
| b4 | workers=16 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=16 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=32 batch=10 | delivered_when_the_window_ended | 12848.00 | 11057.00 | 13221.00 | 3 | deliveries |
| b3 | workers=32 batch=10 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=32 batch=10 | attempts_per_second | 648.17 | 575.90 | 657.34 | 3 | attempts/s |
| b4 | workers=32 batch=10 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=32 batch=10 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=4 batch=1 | delivered_when_the_window_ended | 4470.00 | 4368.00 | 4541.00 | 3 | deliveries |
| b3 | workers=4 batch=1 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=4 batch=1 | attempts_per_second | 222.23 | 217.31 | 225.39 | 3 | attempts/s |
| b4 | workers=4 batch=1 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=4 batch=1 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b3 | workers=4 batch=50 | delivered_when_the_window_ended | 5868.00 | 5651.00 | 6159.00 | 3 | deliveries |
| b3 | workers=4 batch=50 | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b3 | workers=4 batch=50 | attempts_per_second | 291.92 | 276.63 | 305.57 | 3 | attempts/s |
| b4 | workers=4 batch=50 | sessions_waiting_for_a_lock_max | 0.00 | 0.00 | 0.00 | 3 | sessions |
| b4 | workers=4 batch=50 | deadlocks | 0.00 | 0.00 | 0.00 | 3 | deadlocks |
| b7 | workers=8 batch=10 failing=0% breaker=off | delivered_when_the_window_ended | 8240.00 | 7680.00 | 8347.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=0% breaker=off | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=0% breaker=off | attempts_per_second | 406.88 | 370.49 | 414.76 | 3 | attempts/s |
| b7 | workers=8 batch=10 failing=50% breaker=off | delivered_when_the_window_ended | 4315.00 | 4190.00 | 4324.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=off | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=off | attempts_per_second | 426.70 | 408.87 | 428.63 | 3 | attempts/s |
| b7 | workers=8 batch=10 failing=50% breaker=on | delivered_when_the_window_ended | 7.00 | 5.00 | 54.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=on | dead_lettered_when_the_window_ended | 0.00 | 0.00 | 0.00 | 3 | deliveries |
| b7 | workers=8 batch=10 failing=50% breaker=on | attempts_per_second | 0.00 | 0.00 | 0.00 | 3 | attempts/s |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claim_p50 | 8.52 | 8.42 | 9.08 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claim_p95 | 17.85 | 15.78 | 18.55 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claim_p99 | 24.01 | 22.57 | 24.21 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=0 pending=10000 | claims_per_second | 586.73 | 586.65 | 586.96 | 3 | claims/s |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claim_p50 | 12.03 | 10.92 | 12.88 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claim_p95 | 17.92 | 17.56 | 19.30 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claim_p99 | 25.32 | 24.94 | 26.17 | 3 | ms |
| b11 | workers=8 batch=10 terminal_rows=1000000 pending=10000 | claims_per_second | 416.53 | 399.08 | 476.12 | 3 | claims/s |
| b12 | terminal_rows=1000000 chunk=1000 sleep_ms=0 | messages_per_second | 5161.53 | 5161.53 | 5161.53 | 1 | msg/s |
| b6 | workers=1 batch=50 deliveries=200000 | delivered | 200000.00 | 200000.00 | 200000.00 | 1 | deliveries |
| b6 | workers=1 batch=50 deliveries=200000 | rss_at_10_percent | 73864.00 | 73864.00 | 73864.00 | 1 | KiB |
| b6 | workers=1 batch=50 deliveries=200000 | rss_at_end | 73864.00 | 73864.00 | 73864.00 | 1 | KiB |
| b6 | workers=1 batch=50 deliveries=200000 | rss_growth | 0.00 | 0.00 | 0.00 | 1 | % |
