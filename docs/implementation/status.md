# Where the work stands

Last updated: 2026-12-14 (Phase 9 pushed; Phase 10 committed locally in nine commits, not pushed, waiting for review).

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
| 10: Observability and developer experience | **committed locally (nine commits), not pushed, waiting for review** | [phase-10](reports/phase-10-report.md) |

## Next: review Phase 10, then Phase 11 after the maintainer approves it

**Phase 10 is committed on `main` in nine commits (`feat: add the metrics contract...` to `docs: add the Phase 10 report...`) and not pushed.** Each commit passed `composer ci` on its own (PHP 8.6, `pgsql18`, `mysql84`; the last has 2409 tests, 15 skipped). It has not been run on PHP 8.3, 8.4 or 8.5, or on `pgsql15` and `mysql9`. Commit as the repository owner, with no AI trailer. A review of the diff (`/code-review high`) found eight things, all fixed or documented (I-92 to I-97).

Phase 9 (circuit breaker, `outbox:status`) is pushed (`0a8219c`). Phase 10 added metrics, structured logging, `messaging:health`, `Messaging::fake()` and the test utilities, the correlation middleware and the Octane checks. Recorded decisions: I-78 to I-97, OD-22 (resolved) and OD-23.

Not done in Phase 10: PHP 8.3 to 8.5, the older database servers, Redis and Toxiproxy tests, an Infection run (`/code-review high` was run on the diff). `HealthCostTest` runs 100,000 rows by default; set `LRM_TEST_HEALTH_ROWS=1000000` for the full size (15 to 18 ms measured).

Phase 8 (inbox) is approved and pushed (`0efeb79`, CI passed on PHP 8.3 and 8.5 with `pgsql18` and `mysql84`).

Recorded decisions of Phase 8: OD-21, I-66 to I-70. `InboxRequestFactoryTest` and the security health checks came in Phase 10.

The package no longer has an interim guard. What remains before a release: the later phases (P11 production hardening, P12 release).

The nightly run on `main` failed on PHP 8.5 with the lowest dependencies, because `orchestra/testbench-core` 10.0.0 uses a constant PHP 8.5 deprecates. Fixed in `phpunit.xml.dist` (`ignoreIndirectDeprecations`, commit `cd498d4`, pushed).

Known issue, not fixed: with a new libcurl (seen with 8.23, not with 8.5 or 8.18), a connect timeout during the TLS handshake is recorded as `request_timeout` instead of `connect_timeout`, because `HttpTransportDriver` relies on `pretransfer_time` staying 0. Both are transient, so retries are unaffected. `TimeoutTest` fails there (also on the `php:8.3-cli-alpine` image).

Before finishing a phase, run the whole suite on PHP 8.3 too; it failed there once after Phase 5.

On this machine (WSL, Docker Desktop style networking) the Toxiproxy container is not reachable, so `NetworkFaultTest` errors when `LRM_TEST_TOXIPROXY_PORT` is set. Leave it unset to skip those tests. The `redis` PHP extension is not installed, so the Redis tests skip.

## Waiting on the maintainer

- OD-02: which license.
- OD-04: how long a delivery may keep being deferred (not built; `outbox.deferred_age` is INFO until it is decided).
- I-48: whether to list `guzzlehttp/psr7` and `psr/http-message` in `composer.json` (needs an ADR).
- Review of choices made during implementation: OD-23 (P10), OD-10, OD-12, OD-14, OD-15, OD-17, OD-18, OD-19 and OD-20 in [open-decisions](../architecture/open-decisions.md).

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
