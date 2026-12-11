# P1: Database and Tenancy Foundation

## 1. Objective
Deliver the complete schema on PostgreSQL and MySQL, the database-specific dialect and capability layers that refuse unsafe servers, and the tenancy contracts with their default implementations. Every later phase then writes SQL through tested building blocks and receives an explicit `TenantContext`.

## 2. Scope
- All 8 migrations exactly as specified in [schema-specification](../database/schema-specification.md), plus the optional tenant claim index migration.
- `SqlDialect` (`PostgresDialect`, `MySqlDialect`): `dbNow()`, `addSeconds(expr, ?)`, `isolationStatement()`, `lockTimeoutStatements()`, `upsertIgnore()`, `upsertIncrement()`.
- `DatabaseCapabilities` detection (both engines), `UnsupportedDatabase` refusal, certification warnings, claim-index presence check.
- `TransactionRunner` (`DbTransactionRunner`): runs a callback in an LRM-owned transaction with the isolation statement, `SET LOCAL` timeouts (PostgreSQL), the event buffer and after-commit dispatch.
- `TableNames` (prefix).
- Tenancy: `TenantContext`, `TenancyMode`, the contracts `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager`, `TenantAwareRepository`; the defaults `SingleTenantResolver`, `ConfigTenantConnectionResolver`, `NullTenantDatabaseManager`; `TenantScope`; `TenantIterator` (round-robin, shard filter, per-tenant backoff); the connection identity check.
- The Domain primitives needed here: `IdGenerator` (+ `RamseyIdGenerator`), `Clock`, `TenantContext` validation.
- The integration test harness (engines data provider, truncation, tenant databases).

## 3. Explicit non-scope
Repositories for messages and deliveries (P2/P3), claiming SQL (P4), any HTTP.

## 4. Prerequisites
P0 complete.

## 5. Architectural decisions applied
ADR-003, ADR-004 (capability refusal), ADR-012, ADR-019. Technology decisions D5, D6, D7.

## 6. Required components
Migrations, dialects, capabilities, TransactionRunner, tenancy contracts and defaults, TenantScope, TenantIterator.

## 7. Required contracts
`TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager`, `TenantAwareRepository`, `TransactionRunner`, `EventPublisher` (interface only; the Laravel implementation lives here too, because TransactionRunner needs it), `IdGenerator`, `Clock`.

## 8. Database changes
All tables, indexes and CHECKs per the spec. The column order in the migrations follows the spec tables.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `database/migrations/*.php.stub` | Published migrations, branching on the driver |
| `src/Infrastructure/Database/Dialect/*` | SQL fragments per engine |
| `src/Infrastructure/Database/Capabilities/*` | Detection and refusal |
| `src/Infrastructure/Database/DbTransactionRunner.php` | LRM transactions |
| `src/Domain/Tenancy/*` | `TenantContext`, `TenancyMode` |
| `src/Contracts/Tenancy/*` | The tenancy contracts |
| `src/Infrastructure/Tenancy/*` | Defaults, `TenantScope`, `TenantIterator` |
| `tests/Support/IntegrationTestCase.php` | The harness |

## 10. Implementation tasks
1. Write the migrations. Generate the schema snapshot fixture from the spec. Write `MigrationSchemaSnapshotTest`.
2. Implement the dialects and test each fragment by executing it on both engines (for example `SELECT {dbNow}` returns UTC with microseconds).
3. Implement capability detection with a `ServerInfoProvider` seam so tests can inject version strings (`8.0.0`, `8.4.3`, `11.4.2-MariaDB`, `9.6`, `PostgreSQL 14.12`).
4. Implement `DbTransactionRunner` and test that the isolation is READ COMMITTED inside it on MySQL (`SELECT @@transaction_isolation` inside the transaction) and that the host session is unchanged afterwards.
5. Implement the tenancy defaults, `TenantScope` and `TenantIterator`. In separate mode, test with two real tenant databases and a dynamic `tenant` connection.
6. Implement the connection identity check.
7. Implement `ConfigValidator` sections for database and tenancy.

## 11. Unit tests
`TenantContextTest` (id pattern), `TenantScopeTest`, `TenantIteratorTest` (round-robin, shard math, backoff), `CapabilityParsingTest` (version strings), `ConfigValidatorDatabaseTest`.

## 12. Integration tests
`MigrationSchemaSnapshotTest`, `MigrationRollbackTest`, `UnsupportedDriverTest`, `CapabilityDetectionTest` (live servers), `MissingClaimIndexRefusalTest`, `CheckConstraintTest`, `LeaseCoherenceCheckTest`, `DialectFragmentTest`, `TransactionRunnerIsolationTest`, `TransactionRunnerEventsAfterCommitTest`, `SeparateDbRoutingTest`, `ConnectionIdentityMismatchTest`.

## 13. Failure tests
A rollback inside `TransactionRunner` drops the buffered events. An exception in `deactivate` is logged and does not mask the original exception. A read-only MySQL (`SET GLOBAL super_read_only=ON` in a disposable container) is refused.

## 14. Security considerations
Tenant id validation (ASCII pattern) prevents injection into logs and keys. The connection identity check prevents cross-tenant writes caused by a mis-pointed connection.

## 15. Dependencies on other phases
P0. It blocks P2 and P7a (only for the harness).

## 16. Deliverables
Migrations, dialects, capabilities, TransactionRunner, tenancy layer, test harness, green CI.

## 17. Acceptance criteria
- The schema snapshot matches the spec on PostgreSQL 15/18 and MySQL 8.4/9.
- MariaDB, MySQL < 8.0.1, PostgreSQL < 9.5, statement-based binlog and missing indexes are refused with exit code semantics ready for the commands (the `UnsupportedDatabase` code).
- TenantScope guarantees deactivation under exceptions (tested).

## 18. Definition of Done
All tests are green on the matrix. PHPStan level 9 is clean. The docs are updated if any column or index changed (such a change requires an update to the schema spec first). The report is written. Approval is requested.

## 19. Known risks
- MySQL `CHECK` with `ascii` columns and collation interactions. Verify early.
- The PostgreSQL partial unique index on a nullable `idempotency_key` must be matched exactly by the `ON CONFLICT` target in P2 (the `WHERE` clause must be identical).

## 20. AI-agent execution instructions
Treat [schema-specification](../database/schema-specification.md) as law. If you believe a column is wrong, stop and file it in the consistency review rather than changing it. Do not use Eloquent models. Write SQL only inside `Infrastructure\Database`. Every test that touches the database runs on both engines.
