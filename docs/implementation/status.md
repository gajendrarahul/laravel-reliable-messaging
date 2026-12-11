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

## Next: Phase 5 (HTTP transport)

Spec: [phase-05-http-transport.md](phase-05-http-transport.md). **No Phase 5 code has been written yet.**

What Phase 4 left for it:

- Bind a `TransportDriver`. Until then `outbox:work` exits 2 (OD-16).
- `TransportRequest` carries only URL, headers, body and timeouts, and every non-2xx result is treated as transient (I-33).
- The spec lists the archived and disabled endpoint gates and the lease clamp. Phase 4 already built them (`EndpointGate`, `EffectiveTimeouts`, I-34).

## Waiting on the maintainer

- OD-02: which license.
- OD-04: how long a delivery may keep being deferred.
- Review of choices made during implementation: OD-10, OD-12, OD-14, OD-15, OD-16 and OD-17 in [open-decisions](../architecture/open-decisions.md).

## Setting up another machine

Needs PHP 8.3 or newer (with `pdo_pgsql`, `pdo_mysql`, `pcntl` and `posix`; `redis` for the wake-up tests), Composer and Docker.

```bash
git clone git@github.com:gajendrarahul/laravel-reliable-messaging.git
cd laravel-reliable-messaging
composer install
docker compose -f docker-compose.test.yml up -d --wait
LRM_TEST_REDIS_PORT=63790 LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 composer ci
```

Set `git config user.name` and `user.email` before committing.

Four database servers need a few GB of memory. On a small machine, start only `pgsql18`, `mysql84` and `redis` while working, and run all four before finishing a phase.
