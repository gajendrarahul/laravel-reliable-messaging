# Compatibility Matrix

Status: **planned**. P0 verifies the Composer resolution and P11 verifies the test results. Columns marked "planned" must be updated with real CI evidence before release.

Local evidence so far (P1, 2026-12-11): the full suite passes on PHP 8.3 with Laravel 12.77.0 (lowest) and 13.46.0 (stable), and on PHP 8.6 with Laravel 13, each against PostgreSQL 15 and 18 and MySQL 8.4 and 9. CI has not run yet.

## PHP × Laravel

| | PHP 8.3 | PHP 8.4 | PHP 8.5 | PHP 8.6 |
|---|---|---|---|---|
| Laravel 12 | planned | planned | planned | ✗ (not declared by Laravel) |
| Laravel 13 | planned | planned | planned | allowed-failure CI only |

Laravel 11 is not supported. Its security support ended on 2026-03-12 and Composer refuses to install it by default (ACR-001, decided 2026-12-11).

## Databases

| Engine | Version | Status | Notes |
|---|---|---|---|
| PostgreSQL | 18 | Certified (planned) | |
| PostgreSQL | 17, 16 | Certified (planned) | Nightly matrix |
| PostgreSQL | 15 | Certified (planned) | Oldest certified. Community EOL in November 2027. |
| PostgreSQL | 9.5 – 14 | Runs with a WARNING | Not tested. 14 reached EOL in November 2026. |
| PostgreSQL | < 9.5 | **Refused** | No SKIP LOCKED |
| MySQL | 9.x (latest Innovation) | Certified (planned) | |
| MySQL | 8.4 LTS | Certified (planned) | |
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
  "guzzlehttp/guzzle": "^7.8",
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
  "infection/infection": "^0.35",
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
