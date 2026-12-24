# Where the work stands

Last updated: 2026-12-24 (**Phase 12 is in progress; the work so far is pushed**; Phase 11 was accepted on 2026-12-22).

## Done

| Phase | State | Report |
|---|---|---|
| 0: Foundation | approved, pushed | [phase-00](reports/phase-00-report.md) |
| 1: Database and tenancy | approved, pushed | [phase-01](reports/phase-01-report.md) |
| 2: Outbox core | pushed, CI passed | [phase-02](reports/phase-02-report.md) |
| 3: Endpoints and delivery planning | pushed, CI passed | [phase-03](reports/phase-03-report.md) |
| 4: Dispatcher and concurrency | approved, pushed | [phase-04](reports/phase-04-report.md) |
| 5: HTTP transport | approved, pushed, CI passed | [phase-05](reports/phase-05-report.md) |
| 6: Retries and dead letters | approved, pushed, CI passed | [phase-06](reports/phase-06-report.md) |
| 7: Security | approved, pushed, CI passed | [phase-07](reports/phase-07-report.md) |
| 8: Inbox | approved, pushed, CI passed | [phase-08](reports/phase-08-report.md) |
| 9: Circuit breaker and `outbox:status` | pushed (`15cc07e..0a8219c`, five commits, each passed `composer ci`) | [phase-09](reports/phase-09-report.md) |
| 10: Observability and developer experience | approved (2026-12-23), pushed (`0a8219c..c359d6b`, nine commits, each passed `composer ci`) | [phase-10](reports/phase-10-report.md) |

## Phase 12 (in progress, pushed `8203ff0..672f46d`)

Report: [phase-12](reports/phase-12-report.md). Read it first. Guides, `README.md`, `SECURITY.md`, the `Documentation` test suite and `scripts/fresh-install.sh` are written; `composer ci` passes on Guzzle 7 and 8 (2547 tests, 32 skipped), and the lowest dependencies pass.

**Next: S16 on MySQL** (stopped here on 2026-12-24). S16 passes on PostgreSQL 18: 1,000,000 deliveries, 0% memory growth. MySQL 8.4 has not been run at that size. After `git pull` and `composer install`:

```bash
docker stop lrm-test-mysql84-1   # only if it is running: the script needs its port, 33084
scripts/memory-soak.sh mysql84 benchmarks/results/<date>-s16-<machine>
```

It took about 3 hours 40 minutes on PostgreSQL. Keep the machine awake: time asleep counts towards the 8 hour limit. Do not run other tests on that port meanwhile. It passes when `delivered` is 1,000,000 and `rss_growth` is below 5%. Then record it in `benchmarks/results/2026-12-24-s16-wsl2/README.md`, the phase-12 report and here.

Also check the first nightly CI run on `7faed4c` or later: it is the first with PostgreSQL 16 and 17.

**Done and open items**
1. OD-26 is done: Guzzle 7 and 8 both work, and a new Laravel 13 application installs the package from GitHub (checked 2026-12-23).
   - Guzzle advisory GHSA-jxpx-53gf-mvvw (2026-12-23): the package is not affected, because it always sets `proxy` (`PinnedConnectionTest` covers `$_SERVER['HTTP_PROXY']`). The minimums are now 7.19.1 and 8.8.1; pushed as `e4c6f7d`. `composer ci` passes on both, the lowest dependencies pass, and GitHub CI passed on `e4c6f7d` (2026-12-23). The full nightly matrix had not yet run on it.

Running `composer ci` here needs free memory (7.6 GB in WSL, `/tmp` and the test databases are in RAM). When memory runs out, the concurrency tests time out or MySQL is killed (exit 137).
2. Task 2 is done (2026-12-23): the specification describes the code (I-98). It found one bug, I-99, now fixed: a synchronous listener that left a transaction open made the outbox worker send webhooks it could not record.
3. The long chaos, soak and network flapping runs passed on `pgsql18` and `mysql84` (2026-12-23, phase-12 report); repeat them if the workers change or after 2026-12-30. The security reviews are done (2026-12-23): I-100 to I-102 are fixed in `8c0b240`, `d478254` and `00978b7`, with tests for T10 and T22 in `bb3a8b6`. They do not touch the workers, so the long runs still count. The fresh install passes on PHP 8.3, 8.4 and 8.5 with Laravel 12 and 13 (2026-12-24, `9bcd460`), and GitHub CI passed on that commit. Before tagging: the open items of the release checklist in the phase-12 report.
   - 2026-12-24: PostgreSQL 16 and 17 added and passing (I-07 resolved), line coverage meets S12 (94.6% overall), `composer audit` clean. Open before a release candidate: a nightly run on the current code, S11 (met or waived), S16 on MySQL, Infection (OD-24), benchmarks on the reference environment, I-48 and the open decisions below.
4. OD-02 is decided (2026-12-23): MIT, copyright Gajendra K Mahato.
5. The security contact is decided (2026-12-23): GitHub private vulnerability reporting, which is enabled on the repository.

## Phase 11 (accepted, 2026-12-22)

Report: [phase-11](reports/phase-11-report.md). Read it first. `3e5f7dd` (docs only) went out with it. Each commit passed `composer ci` on its own (PHP 8.6, `pgsql18`, `mysql84`, Redis): the replay lock-order fix, the `UrlPolicy` intl fix, two test commits, the Infection removal, the PHP images and `scripts/matrix.sh`, the benchmarks, then the docs.

Done: S1, S2, S3, C7 soaks, FI-9, FI-11, runbook rehearsal, EXPLAIN tests, mutation 87%, benchmarks B1 to B7, B11, B12 on both engines (`benchmarks/results/2026-12-15-wsl2-i7-1360p/`), PHPStan, Pint and deptrac clean. One product bug found and fixed: concurrent replays could deadlock on MySQL (`SqlDialect::lockInPrimaryKeyOrder`, `ReplayLockOrderTest`).

**Since then (2026-12-16):** `composer ci` passes on the final tree (2519 tests, 15 skipped). A first run failed because the laptop slept mid-soak; the two long tests now use the monotonic clock. Infection is removed until `colinodell/json5` is fixed (maintainer's decision, OD-24), so `composer audit` is clean.

**Matrix (2026-12-17, run with `scripts/matrix.sh`, logs in `build/matrix/`, not committed; the 2026-12-21 reruns are described below):** PHP 8.3, 8.4 and 8.5 with Laravel 13.48 all pass (2521 tests, 8 skipped for Toxiproxy) on `pgsql18` and `mysql84`. PHP 8.3 with Laravel 13 on `pgsql15` and `mysql9` had one failure, a test that only read MySQL 8.4's EXPLAIN JSON; fixed in `RecoveryAndDeadLetterExplainTest` and that file passes on both. PHP 8.3 with the lowest Laravel 12 (12.77) had **7 failures**: `UrlPolicy` treats `symfony/polyfill-intl-idn` as the `intl` extension, and the lowest set's v1.15.0 is too lenient. Recorded as OD-25 and **fixed on 2026-12-21** with option (a) (`extension_loaded('intl')` in `UrlPolicy`). The Laravel 13 rows were rerun after it and pass. The same run's 4 PHPStan errors (three test files) are fixed and PHPStan passes on the lowest set. `composer ci` passes on the tree with these test edits (2026-12-17, PHP 8.6, `pgsql18`, `mysql84`, Redis: 2519 tests, 15 skipped).

**Not done**
1. OD-25 is fixed (option a in `UrlPolicy`, commit `d140494`; maintainer to confirm) and Laravel 12 lowest passes (2026-12-21, 2522 tests, 25 skipped, PHPStan clean). Laravel 13 on PHP 8.3, 8.4 and 8.5 was rerun on the fixed tree and passes (2522 tests, 25 skipped). Laravel 12.77 with stable dependencies passes on PHP 8.4 and 8.5 (2522 tests, 25 skipped, 17 of them IDN tests that skip without `intl`; with `intl`, Security and Unit pass with 0 skipped; `MATRIX_REQUIRE='orchestra/testbench:^10.0' scripts/matrix.sh ...`, `pgsql18` and `mysql84`; 2026-12-21). Not run at all: PostgreSQL 16 and 17, anything with `intl` installed.
2. `docs/release/compatibility-matrix.md` lists the runs above; cells not run still say "planned".
3. S16 was run to about 179k to 200k deliveries, not 1M (since then run to 1M on PostgreSQL, see Phase 12).
4. Phase 11 is accepted. CI on `main` has not been checked yet.

Practical notes: the test containers (`lrm-test-*`) keep their data on tmpfs and stop when Docker or WSL restarts: `docker start lrm-test-pgsql18-1 lrm-test-mysql84-1 lrm-test-redis-1 lrm-test-toxiproxy-1`. Run phpunit with `</dev/null`. Do not run two database test runs at once.

## Phase 10 (approved, 2026-12-23)

**Phase 10 is pushed to `main` in nine commits (`0b126f4` to `c359d6b`).** Each commit passed `composer ci` on its own (PHP 8.6, `pgsql18`, `mysql84`; the last has 2409 tests, 15 skipped). It has not been run on PHP 8.3, 8.4 or 8.5, or on `pgsql15` and `mysql9`. Commit as the repository owner, with no AI trailer. A review of the diff (`/code-review high`) found eight things, all fixed or documented (I-92 to I-97).

Phase 9 (circuit breaker, `outbox:status`) is pushed (`0a8219c`). Phase 10 added metrics, structured logging, `messaging:health`, `Messaging::fake()` and the test utilities, the correlation middleware and the Octane checks. Recorded decisions: I-78 to I-97, OD-22 (resolved) and OD-23.

Not done in Phase 10: PHP 8.3 to 8.5, the older database servers, Redis and Toxiproxy tests, an Infection run (`/code-review high` was run on the diff). `HealthCostTest` runs 100,000 rows by default; set `LRM_TEST_HEALTH_ROWS=1000000` for the full size (15 to 18 ms measured).

Phase 8 (inbox) is approved and pushed (`0efeb79`, CI passed on PHP 8.3 and 8.5 with `pgsql18` and `mysql84`).

Recorded decisions of Phase 8: OD-21, I-66 to I-70. `InboxRequestFactoryTest` and the security health checks came in Phase 10.

The package no longer has an interim guard. What remains before a release: the later phases (P11 production hardening, P12 release).

The nightly run on `main` failed on PHP 8.5 with the lowest dependencies, because `orchestra/testbench-core` 10.0.0 uses a constant PHP 8.5 deprecates. Fixed in `phpunit.xml.dist` (`ignoreIndirectDeprecations`, commit `cd498d4`, pushed).

Known issue, not fixed: with a new libcurl (seen with 8.23, not with 8.5 or 8.18), a connect timeout during the TLS handshake is recorded as `request_timeout` instead of `connect_timeout`, because `HttpTransportDriver` relies on `pretransfer_time` staying 0. Both are transient, so retries are unaffected. `TimeoutTest` fails there (also on the `php:8.3-cli-alpine` image).

Before finishing a phase, run the whole suite on PHP 8.3 too; it failed there once after Phase 5.

On the WSL machine (Docker Desktop style networking) the Toxiproxy container is not reachable, so `NetworkFaultTest` and `NetworkFlappingTest` error when `LRM_TEST_TOXIPROXY_PORT` is set; leave it unset there to skip those tests. The `redis` PHP extension is not installed there either, so the Redis tests skip. On the native Linux machine both work: with `LRM_TEST_TOXIPROXY_PORT=8474`, all 8 `NetworkFaultTest` cases pass on `pgsql18` and `mysql84` (2026-12-23, PHP 8.4, Guzzle 8.8.1).

## Waiting on the maintainer

- OD-04: how long a delivery may keep being deferred (not built; `outbox.deferred_age` is INFO until it is decided).
- I-48: whether to list `guzzlehttp/psr7` and `psr/http-message` in `composer.json` (needs an ADR).
- Review of choices made during implementation: OD-10, OD-12, OD-14, OD-15, OD-17, OD-18, OD-19 and OD-20 in [open-decisions](../architecture/open-decisions.md).

## Setting up another machine

Needs PHP 8.3 or newer (with `curl`, `openssl`, `pdo_pgsql`, `pdo_mysql`, `pcntl`, `posix` and `sockets`; `redis` for the wake-up tests), Composer and Docker.

```bash
git clone git@github.com:gajendrarahul/laravel-reliable-messaging.git
cd laravel-reliable-messaging
composer install
docker compose -f docker-compose.test.yml up -d --wait
LRM_TEST_TOXIPROXY_PORT=8474 LRM_TEST_REDIS_PORT=63790 LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 composer ci
```

Set `git config user.name` and `user.email` before committing.

Four database servers need a few GB of memory. On a small machine, start only `pgsql18`, `mysql84`, `redis` and `toxiproxy` while working, and run all four databases before finishing a phase.
