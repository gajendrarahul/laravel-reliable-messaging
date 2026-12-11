# Where the work stands

Last updated: 2026-12-11.

## Done

| Phase | State | Report |
|---|---|---|
| 0: Foundation | approved, pushed | [phase-00](reports/phase-00-report.md) |
| 1: Database and tenancy | approved, pushed | [phase-01](reports/phase-01-report.md) |
| 2: Outbox core | pushed, CI passed | [phase-02](reports/phase-02-report.md) |
| 3: Endpoints and delivery planning | pushed, CI passed | [phase-03](reports/phase-03-report.md) |

## Next: Phase 4 (dispatcher and concurrency)

Spec: [phase-04-dispatcher.md](phase-04-dispatcher.md). The maintainer agreed to start it. **No Phase 4 code has been written yet.**

Suggested commit order:

1. Claim strategies for both engines and their factory (`ClaimTest`, `ClaimTenantFilterTest`, `ClaimExplainTest`)
2. Begin-attempt, complete and release
3. `RetryPolicy` contract and `FixedDelayRetryPolicy`
4. Delivery pipeline skeleton and `FakeTransport`
5. Lease recovery, settle sweep and `outbox:recover-expired`
6. The `outbox:work` loop
7. Separate-database tenant iteration
8. Redis wake-up
9. Concurrency tests C1–C5

Noticed while reading the spec, not decided yet (record as findings when implementing):

- `MessageClaimStrategy::supports(DatabaseCapabilities)` cannot be declared in `Contracts`: `DatabaseCapabilities` is in Infrastructure, which deptrac forbids. The Application layer also needs a contract for the claim strategy factory.
- postgresql-strategy asks `ClaimExplainTest` to seed 1M delivered rows, which is heavy for a test that runs on every push.
- `MySqlDialect` sets no lock timeout (I-15), so the worker has to set it on its own session.
- A delivery for an archived endpoint can stay `pending` (I-27). The send-time check must cancel it, and `ArchiveDuringRecordingTest` must then change. I-27 assigns this to Phase 5, but Phase 4's `EndpointGate` stage may be the natural place.

## Waiting on the maintainer

- OD-02: which license.
- OD-04: how long a delivery may keep being deferred.
- Review of choices made during implementation: OD-10, OD-12, OD-14 and OD-15 in [open-decisions](../architecture/open-decisions.md).

## Setting up another machine

Needs PHP 8.3 or newer (with `pdo_pgsql`, `pdo_mysql` and `pcntl`), Composer and Docker.

```bash
git clone git@github.com:gajendrarahul/laravel-reliable-messaging.git
cd laravel-reliable-messaging
composer install
docker compose -f docker-compose.test.yml up -d --wait
LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 composer ci
```

Set `git config user.name` and `user.email` before committing.

Four database servers need a few GB of memory. On a small machine, start only `pgsql18` and `mysql84` while working, and run all four before finishing a phase.
