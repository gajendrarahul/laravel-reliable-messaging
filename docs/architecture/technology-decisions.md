# Technology Decisions

This document separates **verified facts** (checked against authoritative or reputable sources on 2026-12-11) from **engineering decisions** that LRM makes on top of them. P0 must re-verify every row marked *verify in P0* by running Composer resolution in CI. A web page is not sufficient for that check.

## 1. Verified facts

| # | Fact | Source | Consequence for LRM |
|---|---|---|---|
| V1 | Laravel 13 needs PHP ≥ 8.3 and supports PHP 8.3 to 8.5. It was released on 2026-03-17, with security fixes until 2028-03-17. | laravel.com/docs/13.x/releases | Matches the frozen PHP 8.3 minimum. |
| V2 | Laravel 12 supports PHP 8.2 to 8.5, with security fixes until 2027-02-24. | Laravel release support table (laravel-news.com) | LRM narrows this to 8.3+ through its own `php` constraint. |
| V3 | Laravel 11 supports PHP 8.2 to 8.4. Its **security fixes ended on 2026-03-12.** | Laravel release support table | Supporting an unsupported framework is a security risk, so Laravel 11 was dropped (ACR-001 in [open-decisions](open-decisions.md)). |
| V4 | Laravel 14 (unreleased) is expected to need PHP 8.4. | laravel-news.com (not final) | Out of scope for v1.0. Tracked as OD-05. |
| V5 | PHP 8.3 security support ends 2027-12-31. PHP 8.4 ends 2028-12-31. PHP 8.5 ends 2029-12-31. | php.net supported-versions / branches | The PHP 8.3 floor stays viable for the v1.x line until the end of 2027. |
| V6 | Orchestra Testbench 11.x supports Laravel 13. Testbench 10.x supports Laravel 12, and Testbench 9.x supports Laravel 11. **Verified in P0 by Composer resolution** (Testbench 9.19.0 / 10.13.0 / 11.3.1 at prefer-stable). | packagist.org/packages/orchestra/testbench; P0 report | Dev constraint: `orchestra/testbench: ^10.0 \|\| ^11.0` (Laravel 11 dropped, ACR-001). |
| V7 | Larastan 3.x allows Laravel 13 from v3.9.3. **Verified in P0:** `--prefer-lowest` with Laravel 13 resolves Larastan 3.9.3; prefer-stable resolves 3.16.0. | packagist.org larastan/larastan; P0 report | Dev constraint: `larastan/larastan: ^3.9`. |
| V8 | MySQL 8.0 reached **end of life in April 2026** (8.0.46). 8.4 is the current LTS. | Oracle MySQL blog / dev.mysql.com | LRM certifies 8.4 LTS and the latest 9.x Innovation release, not 8.0. |
| V9 | MySQL has supported `FOR UPDATE SKIP LOCKED` / `NOWAIT` since 8.0.1. | MySQL 8.0 reference manual, "Locking Read Concurrency with NOWAIT and SKIP LOCKED" | Hard floor 8.0.1. Statements that use SKIP LOCKED are flagged unsafe for statement-based replication, so LRM requires `binlog_format=ROW` (the default) when binary logging is on. |
| V10 | PostgreSQL has supported `SKIP LOCKED` since 9.5. Each major version is supported for 5 years. PostgreSQL 14 reached end of life in November 2026. | postgresql.org/support/versioning | LRM certifies PostgreSQL 15 to 18. |
| V11 | Laravel 11+ supports graceful encryption-key rotation through `APP_PREVIOUS_KEYS`. | Laravel 11 release notes / encryption docs | Endpoint secrets encrypted with Laravel `Crypt` survive `APP_KEY` rotation. See [secret-management](../security/secret-management.md). |
| V12 | `ramsey/uuid` ≥ 4.7 provides `Uuid::uuid7()`. `laravel/framework` 11+ requires `ramsey/uuid`, **but the `illuminate/*` components LRM requires do not** (`illuminate/support` only suggests it). Corrected in P0. | ramsey/uuid changelog; Packagist metadata of `illuminate/*` 11.0–13.46 | A UUIDv7 source must be declared explicitly. See OD-11. |
| V13 | Composer (verified with 2.10.2) blocks installing package versions with known security advisories by default (`COMPOSER_NO_BLOCKING=1` / `--no-blocking` disables it). On 2026-12-11, 35 advisories affect `laravel/framework` 11.57.2, the last 11.x release, with no 11.x fix. | Composer 2.10.2 output; packagist.org security-advisories API | Laravel 11 does not install with default settings, so it was dropped. See ACR-001 and consistency-review I-01. |

Facts V1 to V7 and V13 come from vendor documentation and the Packagist listings. Facts V9 to V10 come from vendor manuals. If a later P0 Composer resolution disagrees with this table, update this table first and then the [compatibility-matrix](../release/compatibility-matrix.md).

## 2. Engineering decisions (proposed by this specification)

| # | Decision | Rationale | Alternatives rejected |
|---|---|---|---|
| D1 | Production dependencies are limited to `illuminate/*` (via `laravel/framework` components) and `guzzlehttp/guzzle` ^7.19.1 or ^8.8.1 (8 added in P12, OD-26; the minimums exclude versions with a security advisory). Its PSR-7 packages are listed too (ADR-023). | Guzzle already ships with Laravel and exposes curl options, which LRM needs for IP pinning. | Symfony HttpClient: it would be another client next to Laravel's own. |
| D2 | Workers are dedicated Artisan processes, not Laravel queue jobs. | Queue durability depends on the queue driver (often Redis). A job is a second copy of the delivery and would double the state. The database is already the queue. | Dispatching a job per delivery: it creates two authorities. |
| D3 | HTTP is sent through Guzzle with `CURLOPT_RESOLVE` pinning to an IP that `SsrfGuard` has already validated. | This is the only reliable defense against DNS rebinding while still verifying TLS against the hostname. | Validating the URL only: insufficient (see ADR-018). |
| D4 | The payload is stored as canonical JSON **text**, not as `jsonb`/`JSON`. | Bytes stay stable across retries and there is no normalization, so the stored hash equals the sent bytes. See ADR-017. | `jsonb`: it reorders keys and drops duplicate keys. |
| D5 | MySQL UUID columns are `CHAR(36) CHARACTER SET ascii COLLATE ascii_bin`. PostgreSQL uses native `uuid`. | Readable, no conversion bugs, and UUIDv7 keeps index locality. Revisit if benchmarks show index bloat (OD-06). | `BINARY(16)`: conversion in every query and operator friction. |
| D6 | `tenant_id` is `VARCHAR(64) NOT NULL`. Single-tenant installs use the literal `default`. | Unique keys that include a nullable column do not deduplicate NULLs on either engine. Hosts use integers, UUIDs or slugs. | A nullable `tenant_id`: it breaks uniqueness. |
| D7 | Every LRM-owned state transaction on MySQL runs at `READ COMMITTED`. | It avoids gap locks during claiming and gives fresh reads during message settlement. See [mysql-strategy](../database/mysql-strategy.md). | The default `REPEATABLE READ`: gap-lock contention and stale snapshots. |
| D8 | Tests use PHPUnit (`^11.5 \|\| ^12`) on Orchestra Testbench. Layering is checked by deptrac (`deptrac/deptrac`, dev only, verified in P0). | Pest 5 needs PHP 8.4, which conflicts with the 8.3 floor. | Pest: version split across the PHP range. |
| D9 | Signatures follow the *Standard Webhooks* v1 scheme (`webhook-id`, `webhook-timestamp`, `webhook-signature: v1,<base64>`). | Receivers get an interoperable format. The specification publishes no fixed secret and signature pair, so P7 validated the implementation with inputs from the specification and signatures computed independently from its formula (I-56). | A proprietary header format. |
| D10 | The optional Redis integration uses Laravel's Redis connection (phpredis or predis, whichever the host has configured). | No new dependency. | A dedicated Redis client. |

## 3. Local environment observation

The machine this specification was written on runs PHP 8.6.0 CLI. PHP 8.6 is **not** in Laravel 13's declared range (8.3–8.5). CI must test 8.3, 8.4 and 8.5. 8.6 may run as an allowed-failure job until Laravel declares support.
