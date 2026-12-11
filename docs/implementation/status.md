# Where the work stands

Last updated: 2026-12-11.

## Done

| Phase | State | Report |
|---|---|---|
| 0: Foundation | approved, pushed | [phase-00](reports/phase-00-report.md) |
| 1: Database and tenancy | approved, pushed | [phase-01](reports/phase-01-report.md) |
| 2: Outbox core | pushed, CI passed | [phase-02](reports/phase-02-report.md) |
| 3: Endpoints and delivery planning | pushed, CI passed | [phase-03](reports/phase-03-report.md) |
| 4: Dispatcher and concurrency | approved, pushed | [phase-04](reports/phase-04-report.md) |
| 5: HTTP transport | approved, pushed | [phase-05](reports/phase-05-report.md) |
| 6: Retries and dead letters | approved, committed | [phase-06](reports/phase-06-report.md) |

## Next: Phase 7 (security)

Spec: [phase-07-security.md](phase-07-security.md). **No Phase 7 code has been written yet.**

If `git status` shows `main` ahead of `origin/main`, Phase 6 has not been pushed. Check CI on GitHub after the next push.

CI failed on PHP 8.3 after Phase 5: the test certificate helper set no key size, which PHP 8.3 requires. Fixed. Before finishing a phase, run the whole suite on PHP 8.3 too; a syntax check and the unit tests did not catch this.

Known issue, not fixed: with a new libcurl (seen with 8.23, not with 8.5 or 8.18), a connect timeout during the TLS handshake is recorded as `request_timeout` instead of `connect_timeout`, because `HttpTransportDriver` relies on `pretransfer_time` staying 0. Both are transient, so retries are unaffected. `TimeoutTest` fails there.

**Not releasable until P7b:** `BasicDestinationGuard` is interim, and rotation does not yet sign with both secrets.

## Waiting on the maintainer

- OD-02: which license.
- OD-04: how long a delivery may keep being deferred.
- I-48: whether to list `guzzlehttp/psr7` and `psr/http-message` in `composer.json` (needs an ADR).
- Review of choices made during implementation: OD-10, OD-12, OD-14, OD-15, OD-17, OD-18 and OD-19 in [open-decisions](../architecture/open-decisions.md).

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
