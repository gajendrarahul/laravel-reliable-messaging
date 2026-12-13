# Where the work stands

Last updated: 2026-12-13 (Phase 8 approved, pushed, CI passed).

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

## Next: Phase 9, after the maintainer approves it

Phase 7 is pushed and CI passed on `cd45948`. **Phase 8 (inbox) is approved and pushed as seven commits on top of it (`0efeb79`), and CI passed.** Each commit passed pint, PHPStan level 9, deptrac and the whole suite on `pgsql18` and `mysql84` on its own (1860, 1926, 2006, 2052, 2068 and 2074 tests; the last is also the final state). PHP 8.3 was run on the final state only: the two known `TimeoutTest` failures, nothing else (see the [report](reports/phase-08-report.md)).

CI on `0efeb79` passed: static analysis on PHP 8.3, and the test jobs on PHP 8.3 and 8.5, Laravel 12 and 13, `pgsql18` and `mysql84`. That run had no `pgsql15` or `mysql9` jobs, and the Domain mutation job did not run, so those are still untested. The `TimeoutTest` failure seen locally on PHP 8.3 did not happen in CI. Wait for the maintainer before starting Phase 9.

Not done in Phase 8, on purpose: `InboundRequestFactoryTest` as a separate unit test (the factory is used by every HTTP test and by the canary test), and the security health checks (P10). Recorded decisions: OD-21, I-66 to I-70.

The package no longer has an interim guard. What remains before a release: the security health checks (P10), then the later phases.

The nightly run on `main` failed on PHP 8.5 with the lowest dependencies, because `orchestra/testbench-core` 10.0.0 uses a constant PHP 8.5 deprecates. Fixed in `phpunit.xml.dist` (`ignoreIndirectDeprecations`, commit `cd498d4`, pushed).

Known issue, not fixed: with a new libcurl (seen with 8.23, not with 8.5 or 8.18), a connect timeout during the TLS handshake is recorded as `request_timeout` instead of `connect_timeout`, because `HttpTransportDriver` relies on `pretransfer_time` staying 0. Both are transient, so retries are unaffected. `TimeoutTest` fails there (also on the `php:8.3-cli-alpine` image).

Before finishing a phase, run the whole suite on PHP 8.3 too; it failed there once after Phase 5.

## Waiting on the maintainer

- OD-02: which license.
- OD-04: how long a delivery may keep being deferred.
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
