# Health Checks

`messaging:health` ([artisan-commands](../api/artisan-commands.md#messaginghealth-p10)) and the programmatic `HealthChecker::run(?TenantContext): HealthReport` share one set of checks. Hosts can expose the report on an HTTP endpoint of their own. LRM does not register a public health route, because it would disclose internals.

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
| `outbox.deferred_age` | WARNING | The oldest `available_at` among pending rows with `deferral_count > 0` that were last deferred more than 1 h ago | Informational until OD-04 is decided |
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
