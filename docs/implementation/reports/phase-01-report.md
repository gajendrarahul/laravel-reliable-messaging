# Phase 01 Report

## Completed functionality
- **Schema:** 8 migrations plus the optional tenant claim index, for PostgreSQL and MySQL, published (not auto-loaded). Any other driver throws `UnsupportedDatabase`.
- **Safety checks:** `CapabilityDetector` refuses MariaDB, MySQL < 8.0.1, PostgreSQL < 9.5, non-ROW binlog, read-only servers and missing claim indexes; warns on uncertified versions and risky settings.
- **Database building blocks:** `SqlDialect` (PostgreSQL, MySQL), `TableNames` (validated prefix), `DbTransactionRunner` (READ COMMITTED, PostgreSQL timeouts, events published only after commit, refuses to nest).
- **Tenancy:** `TenantContext`, three modes, the four contracts and three defaults, `TenantScope` (guaranteed deactivation, connection identity check, connection purging), `TenantIterator` (round-robin, filters, shards, backoff).
- **Wiring:** `ConfigValidator` (database and tenancy keys), service-provider bindings, `LaravelEventPublisher`, `RamseyIdGenerator`, `SystemClock`.

## Files created / modified
Created: `src/Domain/**`, `src/Contracts/**`, `src/Infrastructure/{Clock,Id,Database,Tenancy}/**`, `src/Laravel/{ConfigValidator,Settings,LaravelEventPublisher}.php`, `database/migrations/**` (9 stubs), `tests/Support/**`, `tests/Fixtures/schema.php`, the tests listed below, `docs/adr/ADR-022-ramsey-uuid.md`.
Modified: `src/Laravel/ReliableMessagingServiceProvider.php`, `phpstan/Rules/TenantContextFirstParameterRule.php` (marker namespace), `deptrac.layers.yaml` (Ramsey layer), `tests/Integration/ServiceProviderBootTest.php`, README, consistency review, open decisions, compatibility matrix.

## Database changes
`2026_12_11_000001`…`000008`: `webhook_endpoints`, `outbox_circuit_breakers`, `outbox_messages`, `outbox_deliveries`, `outbox_attempts`, `inbox_messages`, `inbox_attempts`, `messaging_audit_log`. Optional `000009_add_tenant_claim_index`.

## Tests executed and results
| Run | Result |
|---|---|
| PHP 8.6, Laravel 13, `composer ci` with `LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9` | Pint, PHPStan level 9, deptrac (0 violations) clean; 211 tests, 1718 assertions, 0 skipped |
| PHP 8.3, Laravel 12.77.0, `--prefer-lowest`, all four servers | 211 tests pass; PHPStan clean |
| PHP 8.3, Laravel 13.46.0, `--prefer-stable`, all four servers | 211 tests pass; PHPStan clean |
| Infection on `src/Domain` (PHP 8.3) | 9 mutants, 7 killed, covered MSI 77% (survivors only reorder message text) |
| `composer validate --strict`, `composer audit` | valid; no advisories |

The PHP 8.3 runs preceded the last change (removing the upper version bound on "certified"), which was re-verified on PHP 8.6. A script confirmed that all 146 columns in `tests/Fixtures/schema.php` match the schema specification's names, order, types, nullability and defaults.

## Acceptance criteria
| Criterion | Evidence |
|---|---|
| Schema snapshot matches the spec on PostgreSQL 15/18 and MySQL 8.4/9 | `MigrationSchemaSnapshotTest` on all four |
| Unsafe servers and missing indexes are refused, with the exit code ready | `CapabilityParsingTest`, `MissingClaimIndexRefusalTest`, `ReadOnlyMySqlRefusalTest`, `UnsupportedDriverTest`; `UnsupportedDatabase::EXIT_CODE = 3` |
| TenantScope guarantees deactivation under exceptions | `TenantScopeTest`, `ConnectionIdentityMismatchTest` |

All tests named in phase-01 §11–13 exist. The deactivation-failure test is part of `TenantScopeTest`.

## Deviations and decisions
consistency-review I-10…I-18; open-decisions OD-12 (decided by implementer) and OD-13 (approved by the user: MySQL code columns are `ascii_bin`). The integration harness rebuilds the schema per test instead of truncating.

## Known issues and risks
- CI has never run on GitHub (no remote, nothing committed).
- PostgreSQL 16/17 are not in the compose file (I-07).
- MySQL below 8.4 is untested, and the migrations need ≥ 8.0.17 (OD-12).
- In `separate` mode the host must publish the migrations into its tenant migration path; P12 documentation must say so.

## Remaining work for later phases
Recording and repositories (P2, P3), claiming and MySQL worker session timeouts (P4), per-listener event isolation (P10).

## Ready for review: yes (approved 2026-12-11)
