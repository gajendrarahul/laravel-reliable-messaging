# Compatibility Matrix

Status: **planned**. P0 verifies the Composer resolution and P11 verifies the test results. Columns marked "planned" must be updated with real CI evidence before release.

Phase 11 evidence (2026-12-21). All rows were run on the tree that has the OD-25 fix. Each run is the whole suite in Docker with `scripts/matrix.sh` (images from `docker/php/Dockerfile`, no `intl` extension, Redis up, Toxiproxy not reachable so the 8 `NetworkFaultTest` cases skip), against PostgreSQL 18 and MySQL 8.4 unless a row says otherwise. Logs: `build/matrix/` (not committed).

| Run | Result |
|---|---|
| PHP 8.3.37, Laravel 13.48.0 | passed, 2522 tests, 25 skipped (8 Toxiproxy, 17 IDN tests that skip without `intl`), rerun 2026-12-21 on the tree after the OD-25 fix |
| PHP 8.4.28, Laravel 13.48.0 | passed, 2522 tests, 25 skipped (8 Toxiproxy, 17 IDN tests that skip without `intl`), rerun 2026-12-21 on the tree after the OD-25 fix |
| PHP 8.5.13, Laravel 13.48.0 | passed, 2522 tests, 25 skipped (8 Toxiproxy, 17 IDN tests that skip without `intl`), rerun 2026-12-21 on the tree after the OD-25 fix |
| PHP 8.4.28, Laravel 12.77.0 (stable dependencies) | passed, 2522 tests, 25 skipped (8 Toxiproxy, 17 IDN tests that skip without the `intl` extension). With `intl` (`lrm-php:8.4-intl`), `tests/Security` and `tests/Unit`: 1405 tests, 0 skipped |
| PHP 8.5.13, Laravel 12.77.0 (stable dependencies) | passed, 2522 tests, 25 skipped (same reasons). With `intl`, `tests/Security` and `tests/Unit`: 1405 tests, 0 skipped |
| PHP 8.6.0, Laravel 13 (host, `composer ci`, 2026-12-16) | passed, 2519 tests, 15 skipped |
| PHP 8.3.37, Laravel 12.77.0, lowest dependencies, no `intl` | passed, 2522 tests, 25 skipped (2026-12-21, after the OD-25 fix); PHPStan passes |
| PHP 8.3.37, Laravel 13.48.0, **PostgreSQL 15 and MySQL 9.7.4** | 1 failure, a test that only understood MySQL 8.4's EXPLAIN format; fixed, and that test file passes on both |

Fixed (OD-25): `UrlPolicy` used `function_exists('idn_to_ascii')`, which `symfony/polyfill-intl-idn` also defines, and the lowest set resolves that polyfill to v1.15.0, which accepts hosts that `intl` rejects (bad punycode, zero-width joiner, mixed right-to-left text). It now checks `extension_loaded('intl')`, so without the extension a non-ASCII host is refused. The IDN conversion tests skip without `intl`.

Not run in Phase 11: PostgreSQL 16 and 17, the lowest set against PostgreSQL 15 and MySQL 8.4 as CI does it (CI has not run this phase), and anything with `intl` installed or Toxiproxy reachable. The table below stays "planned" for every cell that was not run.

Local evidence so far (P1, 2026-12-11): the full suite passes on PHP 8.3 with Laravel 12.77.0 (lowest) and 13.46.0 (stable), and on PHP 8.6 with Laravel 13, each against PostgreSQL 15 and 18 and MySQL 8.4 and 9. CI has not run yet.

## Phase 12: fresh install (2026-12-24)

`scripts/fresh-install.sh` installs the package into a new Laravel application and sends one webhook from its outbox to its own inbox over HTTP, on PostgreSQL 18 and MySQL 8.4.

| Run | Result |
|---|---|
| Laravel 12.78.0, Guzzle 7.19.1, on PHP 8.3, 8.4 and 8.5 | passed |
| Laravel 13.49.0, Guzzle 8.8.1, on PHP 8.3, 8.4 and 8.5 | passed (plain `composer require`) |
| Laravel 13, PHP 8.6 | not run: the image of `docker/php/Dockerfile` does not build on `php:8.6-cli` |

All six were run on `9bcd460`, which has the fixes of the security reviews.

The script follows [getting started](../guides/getting-started.md) with that page's own samples.

Guzzle 7 and 8 are both supported (OD-26).

## Phase 12: PostgreSQL 16 and 17 (2026-12-24)

The whole suite on the host (PHP 8.6, Laravel 13, Redis, Toxiproxy not used) with `LRM_TEST_DATABASES=pgsql16,pgsql17`: passed, 2674 tests, 35 skipped. This is the first run on these two versions. MySQL was not part of it.

## PHP × Laravel

| | PHP 8.3 | PHP 8.4 | PHP 8.5 | PHP 8.6 |
|---|---|---|---|---|
| Laravel 12 | lowest: passed (P11) | passed (P11, stable) | passed (P11, stable) | ✗ (not declared by Laravel) |
| Laravel 13 | passed (P11, 2026-12-17) | passed (P11) | passed (P11) | passed locally, allowed-failure in CI |

Laravel 11 is not supported. Its security support ended on 2026-03-12 and Composer refuses to install it by default (ACR-001, decided 2026-12-11).

## Databases

| Engine | Version | Status | Notes |
|---|---|---|---|
| PostgreSQL | 18 | Passed (P11) | |
| PostgreSQL | 17, 16 | Passed (P12, PHP 8.6 + Laravel 13 only) | Nightly matrix |
| PostgreSQL | 15 | Passed (P11, PHP 8.3 + Laravel 13 only) | Oldest certified. Community EOL in November 2027. |
| PostgreSQL | 9.5 – 14 | Runs with a WARNING | Not tested. 14 reached EOL in November 2026. |
| PostgreSQL | < 9.5 | **Refused** | No SKIP LOCKED |
| MySQL | 9.x (latest Innovation) | Passed (P11, 9.7.4, PHP 8.3 + Laravel 13 only) | EXPLAIN FORMAT=JSON defaults to format 2 here |
| MySQL | 8.4 LTS | Passed (P11) | |
| MySQL | 8.0.1 – 8.0.x | Runs with a WARNING | EOL April 2026, not tested |
| MySQL | < 8.0.1 | **Refused** | No SKIP LOCKED |
| MariaDB | any | **Refused** | OD-03 |
| SQLite, SQL Server | any | **Unsupported** (migrations throw) | ADR-012 |

Additional MySQL requirement: `binlog_format=ROW` when binary logging is enabled. Both engines need a writable primary.

## PHP extensions

| Extension | Required | Why |
|---|---|---|
| `pdo_pgsql` or `pdo_mysql` | Yes | Database |
| `curl` | Yes | Transport with `CURLOPT_RESOLVE` pinning (ADR-018). Boot fails with `TransportMisconfigured` without it. |
| `json`, `mbstring`, `openssl` | Yes | Serialization, redaction, encryption |
| `pcntl` | Recommended | Graceful shutdown on signals |
| `intl` | Optional | IDN hostnames (rejected without it) |
| `redis` | Optional | When using phpredis for wake-ups |

## Composer constraints (verified in P0, 2026-12-11)

This is the `composer.json` in the repository. Every constraint was resolved with `--prefer-lowest` and `--prefer-stable` for each Laravel major on PHP 8.3 and on that major's highest supported PHP. The results are in [the P0 report](../implementation/reports/phase-00-report.md).

```json
"require": {
  "php": "^8.3",
  "ext-curl": "*", "ext-json": "*", "ext-mbstring": "*", "ext-openssl": "*",
  "guzzlehttp/guzzle": "^7.19.1 || ^8.8.1",
  "illuminate/console":   "^12.0 || ^13.0",
  "illuminate/contracts": "^12.0 || ^13.0",
  "illuminate/database":  "^12.0 || ^13.0",
  "illuminate/http":      "^12.0 || ^13.0",
  "illuminate/support":   "^12.0 || ^13.0",
  "psr/log": "^3.0",
  "ramsey/uuid": "^4.7"
},
"require-dev": {
  "deptrac/deptrac": "^4.7",
  "larastan/larastan": "^3.9",
  "laravel/pint": "^1.24",
  "orchestra/testbench": "^10.0 || ^11.0",
  "phpstan/phpdoc-parser": "^2.1",
  "phpstan/phpstan": "^2.1.32",
  "phpunit/phpunit": "^11.5 || ^12.0"
}
```

Notes:
- `phpstan/phpdoc-parser: ^2.1` is a dev floor only. Without it, `--prefer-lowest` installs `phpdocumentor/type-resolver` 1.9, and deptrac crashes against the phpdoc-parser 2.x bundled in PHPStan (consistency-review I-03).
- PHPUnit 13 needs PHP ≥ 8.4.1, so it is not allowed while the floor is PHP 8.3.
- `ramsey/uuid: ^4.7` provides UUIDv7 generation ([ADR-022](../adr/ADR-022-ramsey-uuid.md)).
- Laravel 11 was dropped before 1.0 (ACR-001).
