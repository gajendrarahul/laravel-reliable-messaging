# Connection Management

## The same-connection rule

Atomicity requires LRM's statements to run on the **same `Illuminate\Database\Connection` instance (and therefore the same PDO)** as the host's business writes. Two connection names that point at the same database are two PDOs, two sessions and two transactions. They are **not** atomic.

How LRM chooses the recording connection, in order:
1. `RecordOptions::onConnection('name')`, passed explicitly.
2. In `separate` mode: `TenantContext::connectionName` from the resolver.
3. `reliable-messaging.database.connection`, or the default connection when that is NULL.

**Guard:** `OutboxRecorder` throws `OutboxTransactionRequired` when `DB::connection($name)->transactionLevel() === 0`. This catches the most common mistake: business writes inside `DB::connection('tenant')->transaction()` while LRM records on `mysql`. LRM's connection then has no open transaction, so the recorder throws and the host transaction rolls back when the exception propagates. The guard cannot detect the rarer case where *both* connections have open transactions. The docs state this explicitly, and `Messaging::transaction()` is the recommended way to start one:

```php
Messaging::transaction(function () { /* business writes + record() */ });     // uses LRM's resolved connection
```

## Worker connections

| Concern | Rule |
|---|---|
| Isolation level | Set per transaction (`SET TRANSACTION ISOLATION LEVEL READ COMMITTED`), never per session. Host connections are never altered. |
| MySQL lock wait | Worker processes set `SET SESSION innodb_lock_wait_timeout = 5` (`database.mysql.lock_wait_timeout`) **on their own connection only**. Workers are dedicated processes, so this does not affect web requests. **Inbox processors run on the inbox worker's connection and inherit this value.** Processors that legitimately wait on contended host rows should raise it (the inbox worker applies `inbox.mysql_lock_wait_timeout` when it is set, default = the outbox value). |
| PostgreSQL timeouts | `SET LOCAL lock_timeout`, `SET LOCAL statement_timeout` inside LRM-owned transactions only |
| Lost connection | `QueryException` with a lost-connection signature (Laravel `DetectsLostConnections`) → `DB::reconnect($name)` → continue. The in-flight item is abandoned and recovered through its lease. |
| Long-lived connections | Workers call `DB::connection($name)->disconnect()` when idle for longer than `delivery.idle_disconnect_seconds` (default 300). This releases server resources and avoids stale connections behind load balancers. |

## Separate-mode connection lifecycle

| Phase | Action |
|---|---|
| `activate(ctx)` | The host configures the connection if it is dynamic (for example it sets `database.connections.tenant.database = 'tenant_a'`), then `DB::purge('tenant')` so the next query reconnects to the right database. |
| Work | All LRM statements go through `DB::connection(ctx.connectionName)`. |
| `deactivate(ctx)` | **Dynamic single connection name** (`tenant` re-pointed per tenant): `DB::purge('tenant')` is mandatory, otherwise the next tenant would reuse a PDO connected to the previous database. **Static per-tenant names** (`tenant_a`, `tenant_b`): purging is optional and governed by `tenancy.purge_on_deactivate` (default `true` for safety, `false` lets the worker keep up to `tenancy.max_open_tenant_connections` connections, LRU-closed). |

**Safety check (mandatory):** after `activate`, the worker runs `SELECT current_database()` (PostgreSQL) or `SELECT DATABASE()` (MySQL) **once per activation** and compares it with `TenantDatabaseManager::expectedDatabaseName(ctx)` when the host implements it (optional method, default `null`, which skips the check). On mismatch the worker throws `TenantConnectionMismatch`, skips the tenant and logs CRITICAL. This makes a wrongly configured or stale connection detectable instead of silently writing to the wrong tenant.

## Connection budget

```
max_connections ≥ web_pool + Σ(workers × open tenant connections per worker) + admin headroom
```
Shared mode uses 1 connection per worker. Separate mode uses 1 (purge on) to `max_open_tenant_connections` (purge off) per worker. Document this sizing for operators in the [operational-runbook](../release/operational-runbook.md).
