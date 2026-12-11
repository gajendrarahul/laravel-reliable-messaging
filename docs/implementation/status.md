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

## Next: Phase 6 (retries and dead letters)

Spec: [phase-06-retry-dlq.md](phase-06-retry-dlq.md). **No Phase 6 code has been written yet.**

First, check that CI passed for the Phase 5 commits. It had not been checked when they were pushed, and the Toxiproxy step had never run there.

What Phase 5 left for later:

- **Not releasable until P7b:** `BasicDestinationGuard` is interim, and rotation does not yet sign with both secrets.
- P6 should obey `Retry-After`; it already reaches `RetryContext`, and the fixed-delay policy ignores it.

## Waiting on the maintainer

- OD-02: which license.
- OD-04: how long a delivery may keep being deferred.
- I-48: whether to list `guzzlehttp/psr7` and `psr/http-message` in `composer.json` (needs an ADR).
- Review of choices made during implementation: OD-10, OD-12, OD-14, OD-15, OD-17 and OD-18 in [open-decisions](../architecture/open-decisions.md).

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
