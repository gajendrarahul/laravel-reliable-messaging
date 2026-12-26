# MySQL Strategy

Certified: MySQL 8.4 LTS and the current 9.x Innovation release. Hard floor: 8.0.1 (SKIP LOCKED). MySQL 8.0 is past end of life (technology fact V8). It is not certified but not refused, and startup logs a warning. **MariaDB is refused** (OD-03).

## Capability detection

`MySqlCapabilities::detect()` runs:
1. `SELECT VERSION()`. Refuse if the string contains `MariaDB` or the version is < 8.0.1. Mark certified for 8.4.x and ≥ 9.0.
2. `SELECT @@log_bin, @@binlog_format`. Refuse if `log_bin = 1` and `binlog_format <> 'ROW'`, because statements with `SKIP LOCKED` are unsafe for statement-based replication.
3. `SELECT @@innodb_lock_wait_timeout`. Warn if it is > 60. LRM sets `SET SESSION innodb_lock_wait_timeout` only for its own worker connections (`reliable-messaging.database.mysql.lock_wait_timeout`, default 5).
4. Refuse a read-only server (`@@read_only`, `@@super_read_only`) and a database without the claim indexes (`information_schema.STATISTICS`).

`PDO::MYSQL_ATTR_FOUND_ROWS` is not checked: LRM works the same with and without it (I-18, see "Affected rows" below).

Refusing means `outbox:work`, `inbox:work` and `outbox:recover-expired` exit with code 3. `messaging:health` reports CRITICAL. **There is no fallback claiming implementation.**

## Isolation

Every LRM-owned transaction runs `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` immediately before `START TRANSACTION`. Without the `SESSION` keyword, this applies only to the next transaction, so the host's connection settings are not changed. Reasons:
- **No gap or next-key locks** on the claim range scan. Under REPEATABLE READ, `FOR UPDATE` locks the gaps in the scanned index range, which blocks the concurrent INSERTs of new deliveries done by host recording transactions.
- **Fresh reads in the settle step.** Under REPEATABLE READ, the first consistent read fixes the snapshot, which could miss a sibling delivery that committed concurrently and leave the message stuck in `pending`.

## Claim

MySQL has no `UPDATE … RETURNING` and does not allow `LIMIT` in a multi-table UPDATE, so claiming takes three statements in one short transaction:

```sql
SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
START TRANSACTION;
SELECT id FROM outbox_deliveries
 WHERE status = 'pending' AND available_at <= UTC_TIMESTAMP(6)
 ORDER BY available_at
 LIMIT ?
 FOR UPDATE SKIP LOCKED;
UPDATE outbox_deliveries
   SET status = 'in_flight', lease_token = ?, leased_by = ?,
       lease_expires_at = UTC_TIMESTAMP(6) + INTERVAL ? SECOND,
       claimed_at = UTC_TIMESTAMP(6), attempt_started_at = NULL,
       updated_at = UTC_TIMESTAMP(6)
 WHERE id IN (/* ids from the SELECT */) AND status = 'pending';
SELECT * FROM outbox_deliveries WHERE id IN (...) AND lease_token = ?;
COMMIT;
```

- The UPDATE's `AND status = 'pending'` is defense in depth. The rows are already locked by this transaction, so it cannot fail unless there is a bug.
- `ORDER BY available_at` with `(status, available_at)` is an index range scan with no filesort. P4 verifies this with `EXPLAIN FORMAT=JSON` (`"using_filesort": false`, key `ix_deliveries_claim`).
- **InnoDB locking detail:** InnoDB locks the index records it *examines*, not only the ones it returns. With SKIP LOCKED, locked records are skipped, not waited on. The index keeps the examined set close to the returned set. Without the index, a claim would lock-scan the table, so the startup check also verifies that the claim index exists (`information_schema.STATISTICS`).
- **Deadlocks:** if InnoDB cancels a claim as the victim of a deadlock (error 1213), the whole transaction is rolled back and nothing is leased. The claim is then tried again, five times in all, before the error ends the worker. PostgreSQL claims (`40P01`) are retried the same way.

## Time

Always `UTC_TIMESTAMP(6)`, never `NOW()`. `NOW()` depends on the session `time_zone`, which the host may set to local time, and `DATETIME` stores no zone. Interval parameters are integers of seconds, or `INTERVAL ? MICROSECOND` for sub-second jitter values.

## Idempotent recording

```sql
INSERT INTO outbox_messages (...) VALUES (...)
ON DUPLICATE KEY UPDATE id = id;
```
- **Not `INSERT IGNORE`**: it downgrades *all* errors (including truncation and CHECK violations) to warnings.
- Detection: `ROW_COUNT()` returns 1 for an insert and 0 for "duplicate, nothing changed" (without `CLIENT_FOUND_ROWS`). With `CLIENT_FOUND_ROWS`, a duplicate returns 1, which is ambiguous. LRM therefore does not rely on the row count. After the statement it runs `SELECT id, payload_hash … WHERE tenant_id=? AND producer=? AND idempotency_key=? FOR SHARE` and compares the returned `id` with the generated id. That is unambiguous. The read is a locking one because under REPEATABLE READ a plain SELECT cannot see a key that was committed after the host's transaction took its snapshot (I-20). A message without a key needs no SELECT.
- `ON DUPLICATE KEY` takes an exclusive lock on the existing row. If two host transactions record the same key at the same time, the second one waits for the first to finish. This is correct and bounded by the host's transaction.

## Inbox ingest

```sql
INSERT INTO inbox_messages (...) VALUES (...)
ON DUPLICATE KEY UPDATE duplicate_count = duplicate_count + 1,
                        last_duplicate_at = UTC_TIMESTAMP(6),
                        updated_at = UTC_TIMESTAMP(6);
```
Followed by a SELECT on the unique key to obtain the stored id. A duplicate is detected by `stored id ≠ generated id`.

## Affected rows (conditional updates)

By default, PDO MySQL reports *changed* rows. Every LRM conditional update changes at least `updated_at` and either `status` or a lease column. A matched row is therefore always a changed row, and "0 affected" reliably means "not matched / lost ownership". This holds whether or not `MYSQL_ATTR_FOUND_ROWS` is enabled. **Rule for implementers:** every conditional UPDATE must set `updated_at = UTC_TIMESTAMP(6)` so this invariant holds. `ConditionalUpdateRuleTest` scans the repository SQL for it.

## Types

| Need | Choice |
|---|---|
| UUID | `CHAR(36) ascii_bin` (technology decision D5, OD-06) |
| Time | `DATETIME(6)` UTC. Not `TIMESTAMP`, which has a 2038 limit and session-zone conversion. |
| JSON | `JSON` for headers, subscriptions, metadata, context |
| Payload | `MEDIUMTEXT` utf8mb4 (16 MiB, which is above the 256 KiB limit) |
| Index key length | Every composite unique key stays ≤ 3072 bytes. The largest, `(tenant_id 64 ascii, producer 100×4, idempotency_key 191×4)`, is 1228 bytes. |

## Replication and HA

- Requires `binlog_format = ROW` when the binary log is enabled (checked).
- Group Replication / InnoDB Cluster: `SKIP LOCKED` works on the primary. Workers must connect to the **primary** (the writer endpoint). Pointing workers at read replicas is a misconfiguration. `messaging:health` detects `@@read_only = 1` or `@@super_read_only = 1` and returns CRITICAL.
