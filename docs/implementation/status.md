# Where the work stands

Last updated: 2026-12-13.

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
| 7: Security | approved, committed in eight commits, **not pushed** | [phase-07](reports/phase-07-report.md) |

## Next: push Phase 7, then Phase 8 (inbox)

Phase 7 is approved and committed as eight commits (address policies, SSRF guard, save-time check, dual signatures, redactor, inbound verifier, canary test, docs). They are **not pushed**. Each code commit passed pint, PHPStan, deptrac and PHPUnit (the last one 1782 tests on `pgsql18` and `mysql84`, PHP 8.4) on its own. The whole suite also passes on PHP 8.5 with all four databases. On PHP 8.3 (Docker, fresh `composer update`) the only failures are the two `TimeoutTest` cases of the libcurl issue below.

Push when asked, then check `gh run list --branch main` (PHP 8.3 and the other two databases run there). Phase 8 uses `InboundSignatureVerifier` and `InboundSecretProvider` and must extend `CanarySecretTest` to the inbound flow.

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
