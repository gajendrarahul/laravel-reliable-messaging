# Migration Strategy

## Delivery mechanism

- LRM ships migrations as **publishable** files (`php artisan vendor:publish --tag=reliable-messaging-migrations`). It does not auto-load them. Hosts must choose *where* the tables go: the default connection, a configured connection, or tenant migration paths.
- Each migration reads `reliable-messaging.database.connection` (NULL means the default), unless it runs inside a tenant migration path, where the tenancy layer passes the connection.
- Each migration branches on `Schema::getConnection()->getDriverName()` (`pgsql` or `mysql`) for the engine-specific DDL: partial indexes, CHECK syntax, `ascii_bin` columns. Any other driver throws `UnsupportedDatabase` **at migration time**.

## File set (P1)

| File | Creates |
|---|---|
| `2026_12_11_000001_create_webhook_endpoints_table.php.stub` | `webhook_endpoints` |
| `2026_12_11_000002_create_outbox_circuit_breakers_table.php.stub` | `outbox_circuit_breakers` |
| `2026_12_11_000003_create_outbox_messages_table.php.stub` | `outbox_messages` |
| `2026_12_11_000004_create_outbox_deliveries_table.php.stub` | `outbox_deliveries` |
| `2026_12_11_000005_create_outbox_attempts_table.php.stub` | `outbox_attempts` |
| `2026_12_11_000006_create_inbox_messages_table.php.stub` | `inbox_messages` |
| `2026_12_11_000007_create_inbox_attempts_table.php.stub` | `inbox_attempts` |
| `2026_12_11_000008_create_messaging_audit_log_table.php.stub` | `messaging_audit_log` |
| `optional/2026_12_11_000009_add_tenant_claim_index.php.stub` (published with the tag `reliable-messaging-tenant-claim-index`) | The optional pinned-worker index (see indexes-and-constraints §3) |

The files are published without the `.stub` ending and with the names above, so publishing again does not create duplicates. The order puts parents before children.

## Tenancy modes

| Mode | Where migrations run |
|---|---|
| `single` | The configured LRM connection, through the standard `php artisan migrate` |
| `shared` | Same as single. One set of tables carries all tenants' rows. |
| `separate` | **Every tenant database.** The host adds LRM's migration path to its tenant migration path (for example `--path=database/migrations/tenant`) or calls `TenantDatabaseManager::migrate(TenantContext)`. See [separate-database](../tenancy/separate-database.md#provisioning). The central database gets no LRM tables. |

## Online-change rules for future versions

1. **Additive first.** Add columns as nullable or with defaults. Never change a column type in place on the hot tables (`outbox_deliveries`, `inbox_messages`).
2. **Index creation:** PostgreSQL uses `CREATE INDEX CONCURRENTLY` in a migration with `$withinTransaction = false`. MySQL uses `ALGORITHM=INPLACE, LOCK=NONE` and fails rather than silently locking.
3. **Status vocabulary changes:** add the value to the CHECK first (release N), write it in release N+1, and remove old values in a major release only.
4. **Expand/contract** for renames: add the column, dual-write, backfill in batches, switch reads, then drop in a major release.
5. Every migration must have a working `down()` **except** the destructive contract step, which throws `IrreversibleMigration` with a clear message.
6. Migrations never touch row data in the hot tables during `up()` unless the work is batched and resumable.

## Retention and pruning

Retention is not a migration concern, but it decides table size. See ADR-015 and `outbox:prune` / `inbox:prune` in [artisan-commands](../api/artisan-commands.md). Pruning deletes `outbox_attempts` → `outbox_deliveries` → `outbox_messages` for messages in `completed`/`no_destinations`, in batches of `--chunk` rows, each batch in its own short transaction.

## Verification (P1 acceptance)

- `migrate`, `migrate:rollback` and `migrate` again on every certified PostgreSQL and MySQL version in CI.
- A schema snapshot test: after migrating, read `information_schema` and the catalogs, and compare columns, nullability, defaults, indexes and CHECKs with a fixture generated from [schema-specification](schema-specification.md).
- A test that runs the migrations against an `sqlite` connection and expects `UnsupportedDatabase`.
