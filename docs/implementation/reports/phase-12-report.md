# Phase 12 Report: Documentation and Public Release

Status: **in progress, not ready for review**. Nothing is tagged or published. Date: 2026-12-24.

## Completed functionality

- User guides in `docs/guides/`. [Getting started](../../guides/getting-started.md) is a copy-paste walkthrough from a new application to a webhook received, with file paths, expected output and troubleshooting. The others cover recording, endpoints, receiving (PHP, Python and Node.js verification), the inbox, multi-tenancy, operations and upgrading. Every configuration sample is a whole section.
- `README.md` rewritten; `SECURITY.md` added (contact: GitHub private vulnerability reporting); changelog tidied.
- A `Documentation` test suite: every PHP, Python and JavaScript sample is run; `php artisan` lines are checked; configuration samples must list every key of their section.
- `scripts/fresh-install.sh`: does what the walkthrough says, in a new application.
- **Guzzle 8 support** (OD-26, decided by the maintainer on 2026-12-23). `HttpTransportDriver` is the only change in `src/`.

## Files created / modified

| Path | |
|---|---|
| `src/Infrastructure/Http/HttpTransportDriver.php`, `composer.json` | Guzzle 7 and 8 |
| `tests/Integration/ResponseLimitTest.php` | the stored error detail, which nothing covered |
| `docs/guides/*.md` (8 files), `SECURITY.md` | new |
| `tests/Documentation/*`, `tests/Support/DocExamples.php`, `tests/Support/Fixtures/PrometheusStub.php` | new |
| `scripts/fresh-install.sh`, `scripts/fresh-install/{run.sh,prepare.php}` | new |
| `README.md`, `CHANGELOG.md`, `docs/README.md`, `phpunit.xml.dist`, `docs/architecture/{open-decisions,technology-decisions}.md`, `docs/release/compatibility-matrix.md`, `docs/implementation/status.md` | modified |

## Database changes

None.

## Tests executed and results

| Run | Result |
|---|---|
| `composer ci` before any change (PHP 8.6, `pgsql18`, `mysql84`, Redis) | passed: 2520 tests, 32 skipped |
| `composer ci` on the final tree, Guzzle 7.18.0 | passed: 2547 tests, 32 skipped; Pint, PHPStan, deptrac clean |
| `composer ci` on the final tree, Guzzle 8.8.1 (throwaway copy) | passed: 2547 tests, 32 skipped; Pint, PHPStan, deptrac clean |
| Lowest dependencies (PHP 8.3, Laravel 12.77.0, `--prefer-lowest`, Guzzle 7) | passed: 2549 tests, 27 skipped; PHPStan clean |
| Fresh install, Laravel 12.78.0 (Guzzle 7) and 13.49.0 (Guzzle 8), both engines | passed; repeated on 2026-12-24 on `9bcd460` with PHP 8.3, 8.4 and 8.5 each, all six passed |
| The guide's GitHub install commands, new Laravel 12 application | passed (installs the pushed `main`) |

The Prometheus adapter runs against a stand-in for `promphp/prometheus_client_php`, so its calls to the real library are **not** verified. The tenancy samples use no third-party tenancy package.

## Found while writing

1. **OD-26, fixed:** a new Laravel 13 application could not install the package.
2. An application with an inbox source whose secret is empty does not boot, `composer install` included. This is the intended check; the guides say so.
3. A configuration section with keys left out is refused, so the guides show whole sections.
4. The `EndpointChanges` docblock shows `new EndpointChanges`, but the constructor is private. The guide uses `EndpointChanges::none()`; the docblock is not fixed.
5. **I-99, fixed:** the specification promised a check for open transactions after every item, and the outbox worker had none. A synchronous listener that left a transaction open made the worker send webhooks it could not record. `TransactionGuard` now rolls it back and logs it; `ListenerLeavesTransactionOpenTest` covers both engines.

## Acceptance criteria

| | Result |
|---|---|
| Release checklist complete | **No** (below) |
| Fresh-install test green on the matrix | Yes, 2026-12-24: PHP 8.3, 8.4 and 8.5 with Laravel 12 and 13, on PostgreSQL 18 and MySQL 8.4. PHP 8.6 (optional) not run |
| Docs match the behavior | The new guides are tested. The specification was compared with the code and corrected (task 2, I-98). The one bug it found, I-99, is fixed |

### Release checklist

| Item | State |
|---|---|
| CI matrix green | The push matrix passed on `7803ca4`. The nightly matrix, now with PostgreSQL 16 and 17, passed on `026622b` on 2026-12-24 and 2026-12-26. On 2026-12-25 one job (PHP 8.4, Laravel 13, `mysql9`) failed on the same commit before any test ran: port 33090 was already in use on the runner |
| Long concurrency, failure and chaos runs within 7 days | Yes, 2026-12-23, PostgreSQL 18 and MySQL 8.4 ("Long runs" below). Valid until 2026-12-30, or until the worker code changes |
| Security suite, canary | Pass (in `composer ci`) |
| `composer audit` clean | Yes, 2026-12-24, after `composer update` of the local lock file |
| PHPStan, Pint, deptrac | Pass |
| Mutation MSI ≥ 75% | 87% in P11; Infection is still removed (OD-24) |
| Coverage thresholds (S12) | Met, 2026-12-24: line coverage `src/Domain` 96.4%, `src/Application` 93.6%, overall 94.6% (PHP 8.3, pcov, PostgreSQL 18 and MySQL 8.4; code run only in child processes is not counted) |
| S1–S19 | S11 partly met. S16 met on PostgreSQL 18 (2026-12-24: 1,000,000 deliveries, 0% growth, [results](../../../benchmarks/results/2026-12-24-s16-wsl2/README.md)); and on MySQL 8.4 (2026-12-26: 1,000,000 deliveries, no growth; the machine swapped, so read the [notes](../../../benchmarks/results/2026-12-26-s16-linux-i5-4210u/README.md)). No written waiver for S11 |
| Open implementation findings | I-48 (I-07 resolved 2026-12-24) |
| Open decisions | Those listed in `status.md` |
| Benchmarks on the reference environment | No |
| README guarantees, receiver guide against the real signer, CHANGELOG | Done |
| SECURITY.md contact | Done: GitHub private vulnerability reporting, enabled on the repository |
| Docs reconciled | Done, 2026-12-23 (I-98) |
| Threat model, SSRF vector and Standard Webhooks reviews | Done, 2026-12-23 ("Security reviews" below) |
| Version, tag, Packagist, release notes | Not started; each needs approval |

## Deviations and decisions

[OD-26](../../architecture/open-decisions.md), and D1 in technology-decisions now allows Guzzle 8.

## Known issues and risks

The `guzzlehttp/guzzle` constraint still allows versions with an advisory (PKSA-m2sm-vwsc-j9wy, below 7.19.1 and 8.8.1, proxy header on CLI). The transport always sets the `proxy` option, but whether that fully avoids it has not been checked. Decide whether to raise the floors.

CI's "stable" jobs now resolve Guzzle 8 with Laravel 13; CI has not run on this tree.

## Long runs (2026-12-23)

Native Linux, 4 cores, PHP 8.4, Guzzle 8.8.1. Product code as of `20e10ec`, which has the I-99 fix. The two engines ran at the same time, one test per server; the load average peaked at 17.9.

| Run | PostgreSQL 18 | MySQL 8.4 |
|---|---|---|
| Chaos, 900 s (S2, FI-10) | passed, 15:36, 91,407 assertions | passed, 15:26, 92,793 assertions |
| Deadlock soak, 600 s (C7) | passed, 22:54, no deadlock | passed, 29:01, no deadlock |
| Network flapping, 600 s (FI-8) | passed, 10:10, 52,228 assertions | passed, 10:12, 52,384 assertions |

FI-8 had only been covered with a scripted endpoint. `NetworkFlappingTest` is new and is its first run through Toxiproxy. FI-1 to FI-7, FI-9 and FI-11 ran in `composer ci` the same day. PostgreSQL 15 and MySQL 9 were not part of the long runs.

## Security reviews (2026-12-23)

| Review | Result |
|---|---|
| Threat model against the code | Two gaps, fixed: I-101 (a key from an unsigned header) and I-102 (a secret shared by tenants). T10 and T22 had no test of their own and now do |
| SSRF vectors against published bypasses and the IANA registries | I-100, fixed: address forms that were taken for public, and cloud platform addresses inside an allowed range |
| Standard Webhooks interoperability | No difference from the reference libraries (PHP: 18,000 checks; Python: 200 signatures and the 8 fixture vectors). Run by hand, not in the test suite |

I-100 to I-102 can stop an application that started before, or block an address it used; `CHANGELOG.md` says what to change. Commits: `8c0b240`, `d478254`, `00978b7` (fixes) and `bb3a8b6` (tests). Each of the four passed Pint, PHPStan, deptrac and every test suite on its own (PHP 8.4, Redis, Toxiproxy), with `pgsql18` and `mysql84` as separate runs. On `bb3a8b6` that is 2,139 tests per engine; the only skip is a MySQL-only test in the PostgreSQL run.

## Remaining work

The open items of the release checklist above, then the release candidate.

## Ready for review: no
