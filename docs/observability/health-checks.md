# Health Checks

`messaging:health` ([artisan-commands](../api/artisan-commands.md#messaginghealth-p10-done)) and the programmatic `HealthChecker::run(?array $tenants, HealthProfile $profile, HealthThresholds $thresholds): HealthReport` (null = every tenant) share one set of checks. Hosts can expose the report on an HTTP endpoint of their own. LRM does not register a public health route, because it would disclose internals.

## Checks

| Check id | Severity on failure | Query / method | Threshold |
|---|---|---|---|
| `database.reachable` | CRITICAL | `SELECT 1` | Timeout 2 s |
| `database.capabilities` | CRITICAL | The capability detector ([postgresql-strategy](../database/postgresql-strategy.md), [mysql-strategy](../database/mysql-strategy.md)) | Supported engine and version, ROW binlog |
| `database.certified` | WARNING | Same | A certified version |
| `database.writable` | CRITICAL | `pg_is_in_recovery()` / `@@read_only`, `@@super_read_only` | false |
| `database.migrations` | CRITICAL | All 8 tables plus claim indexes exist | n/a |
| `clock.skew` | WARNING | `abs(php_now − db_now)` | > 30 s |
| `outbox.backlog_age` | WARNING / CRITICAL | `min(available_at)` over eligible pending | > `--max-backlog-age` / > 2× |
| `outbox.expired_leases` | WARNING | Count of `in_flight` with `lease_expires_at < db_now − 5 × recovery_interval` | > 0 (recovery not running) |
| `outbox.dead_letters` | WARNING | DLQ count (`LIMIT threshold+1`) | > `--max-dead-letters` |
| `outbox.deferred_age` | INFO | The age, from `created_at`, of the oldest pending row with `deferral_count > 0` | > 1 h. Informational: a delivery that waits too long becomes a dead letter, which is a WARNING (I-79) |
| `circuits.open` | WARNING | Count of `state <> 'closed'` | > `--max-open-circuits` |
| `inbox.backlog_age`, `inbox.expired_leases`, `inbox.dead_letters` | as outbox | as outbox | as outbox |
| `secrets.decryptable` | CRITICAL | Decrypt `secret_encrypted` of up to 5 random non-archived endpoints | Any failure |
| `security.insecure_http` | WARNING | `security.allow_insecure_http = true` | n/a |
| `security.proxy` | WARNING | `http.proxy` set | n/a |
| `security.allowed_cidrs` | INFO | Non-empty allowlist | n/a |
| `circuit_breaker.disabled` | WARNING | `circuit_breaker.enabled = false` | n/a |
| `redis.reachable` | WARNING (never CRITICAL) | `PING`, if enabled | Timeout 1 s |

## Report format (`--json`)

```json
{
  "status": "WARNING",
  "checked_at": "2026-12-11T10:00:00Z",
  "tenants": {
    "acme": {
      "status": "WARNING",
      "checks": [
        {"id": "outbox.backlog_age", "status": "WARNING", "value": 412, "threshold": 300, "unit": "seconds"},
        {"id": "database.capabilities", "status": "OK", "detail": "mysql 8.4.3, binlog ROW"}
      ]
    }
  }
}
```

## Cost bounds

Each check uses indexed queries with LIMIT. The total database time per tenant is designed to be under 1 s on the reference environment, and P10 measures and asserts it with 1M rows. In separate mode with `--all-tenants`, checks run tenant by tenant with `--tenant-timeout` (default 5 s), and an overrun gives UNKNOWN for that tenant.

## Liveness versus readiness

- **Worker liveness:** use the process supervisor (exit codes, restarts) plus `outbox.expired_leases` and `outbox.backlog_age`. LRM does not keep a heartbeat table in v1.0, because backlog age is the user-visible symptom that matters.
- **Readiness of web nodes for inbox traffic:** `database.reachable` + `database.writable` + `database.migrations` (the "inbox" profile: `messaging:health --profile=inbox`).

## Implementation notes (P10)

- **Order and ids.** The checks run in the order of the table, and the JSON lists them in that order. A database that does not answer (`database.reachable` CRITICAL) stops the other database checks; the configuration checks (`security.*`, `circuit_breaker.disabled`) still run. A check that fails on its own is UNKNOWN with the exception class; `tenant.timeout` (UNKNOWN) is added when a tenant used up `--tenant-timeout` (finding I-81).
- **`tenant.selected`** (UNKNOWN) is added for a tenant that was asked for with `--tenant` and was not found in `separate` mode, and for a run that found no tenant at all, so a typo cannot read as healthy (I-92).
- **Redis.** The ping is bounded by the Redis connection's own `read_timeout` and `timeout`, not by `--tenant-timeout` (I-97).
- **Statuses.** OK, INFO (counts as OK for the exit code), WARNING, UNKNOWN, CRITICAL. The worst wins, in the order OK < WARNING < UNKNOWN < CRITICAL, and the exit codes are 0, 1, 3, 2 as in the command's specification.
- **Details are safe.** A detail text never holds a database message, a URL, an endpoint id or a secret. `secrets.decryptable` says how many of the sampled secrets failed and not which.
- **`outbox.deferred_age`** is INFO, not WARNING, because `outbox.dead_letters` reports a delivery that waited past `delivery.max_deferral_seconds` (OD-04). It measures from `created_at` (I-79).
- **`outbox.dead_letters`, `circuits.open`** count up to one past the limit: the verdict does not need the total.
- **`database.migrations`** reports the missing tables and the missing claim indexes.
- **`database.capabilities`** judges the version and the binlog format; read-only and missing indexes have their own checks, so one problem is not reported twice.
- **Cost.** 1,000,000 finished rows: 16 to 18 ms for the whole command on both engines. `HealthCostTest` runs 100,000 rows by default and 1,000,000 with `LRM_TEST_HEALTH_ROWS=1000000`.

