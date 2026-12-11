# P0: Architecture and Repository Foundation

## 1. Objective
Create an empty but fully gated package repository. Every later phase plugs into CI that already enforces PHP 8.3+, three Laravel versions, two database engines, PHPStan level 9, Pint and the layer rules.

## 2. Scope
- `composer.json` with name `gajendrarahul/laravel-reliable-messaging` (OD-01, decided), PSR-4 `Gajendrarahul\ReliableMessaging\` → `src/`, `Gajendrarahul\ReliableMessaging\Tests\` → `tests/`.
- Directory skeleton matching [component-design](../architecture/component-design.md): `src/{Contracts,Domain,Application,Infrastructure,Laravel,Events,Testing}` with `.gitkeep` only.
- A `ReliableMessagingServiceProvider` **skeleton** that merges and publishes an empty-sections config file `config/reliable-messaging.php` (keys per [public-api](../api/public-api.md), values per [architecture-overview §7](../architecture/architecture-overview.md#7-default-configuration-values)). Package discovery in `extra.laravel`.
- Tooling: PHPUnit config (suites Unit, Architecture, Integration, Concurrency, Security, Failure), Testbench, PHPStan + Larastan level 9 (`phpstan.neon.dist`), Pint (`pint.json`, Laravel preset + `declare_strict_types`), deptrac (`deptrac.yaml` with the 5 layers), Infection config (Domain only).
- `docker-compose.test.yml`: postgres:15, postgres:18, mysql:8.4, mysql:9 (pinned digests), healthchecks, init scripts that create test databases and tenant databases.
- CI workflow: the matrix from [testing-strategy](../testing/testing-strategy.md#ci-matrix), `composer validate --strict`, `composer audit`, and the static analysis jobs.
- Custom PHPStan rules (stubs that pass on an empty `src/`): forbidden SQL keywords outside `Infrastructure\Database`, TenantContext-first parameter for `TenantAwareRepository` implementers, no `==` on `*signature*` variables.
- `Makefile` or composer scripts: `test`, `test:unit`, `test:integration`, `analyse`, `format`, `ci`.
- `LICENSE` placeholder (OD-02), `CHANGELOG.md` (Keep a Changelog), `CONTRIBUTING.md` pointing to the docs.

## 3. Explicit non-scope
No domain classes, contracts, migrations, commands or business logic. No production dependency beyond `illuminate/support`, `illuminate/database`, `illuminate/contracts`, `illuminate/console`, `illuminate/http`, `guzzlehttp/guzzle`, `psr/log`.

## 4. Prerequisites
OD-01 is decided (`gajendrarahul`). Docker available in CI.

## 5. Architectural decisions applied
Technology decisions D1, D8; F1 (versions); dependency rules.

## 6. Required components
Service provider skeleton, config file, tooling configs, CI.

## 7. Required contracts
None.

## 8. Database changes
None. The test containers only.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `composer.json` | Constraints. `php: ^8.3`; `illuminate/*: ^12.0 \|\| ^13.0` (ACR-001); `guzzlehttp/guzzle: ^7.8`; dev: `orchestra/testbench: ^10.0 \|\| ^11.0`, `larastan/larastan: ^3.9`, `phpunit/phpunit: ^11.5 \|\| ^12.0`, `laravel/pint`, `deptrac/deptrac`, `infection/infection` |
| `config/reliable-messaging.php` | All keys and defaults, commented |
| `src/Laravel/ReliableMessagingServiceProvider.php` | Config merge and publish only |
| `tests/Architecture/LayerTest.php` | Reflection-based layer assertions |
| `phpstan/Rules/*` | The custom rules |
| `.github/workflows/ci.yml` | Matrix |
| `docker-compose.test.yml` | Databases |

## 10. Implementation tasks
1. Run `composer init` with the constraints. **Verify every constraint by resolving it**: `composer update --prefer-lowest` and `--prefer-stable` for each Laravel major (`composer require illuminate/support:^11 -W`, and likewise for 12 and 13) on PHP 8.3 and 8.5. Record the outcomes in [technology-decisions](../architecture/technology-decisions.md) (V6, V7, V12) and in the [compatibility-matrix](../release/compatibility-matrix.md).
2. Create the skeleton and the provider. Test that the provider boots in Testbench on each Laravel version.
3. Add the tooling configs. Make PHPStan, Pint and deptrac pass on the empty tree.
4. Write the custom PHPStan rules with their own rule tests (`RuleTestCase`), each proving it flags a violating fixture.
5. Write the Docker Compose file. Add a `tests/Support/DatabaseAvailabilityTest` that connects to all four servers.
6. Write the CI workflow with the matrix. Exclude Laravel 13 × PHP < 8.3 (not applicable since the floor is 8.3). Laravel 11 was dropped (ACR-001).
7. Write the README stub linking to the docs.

## 11. Unit tests
Custom PHPStan rule tests; `ConfigDefaultsTest` (config file values equal [architecture-overview §7](../architecture/architecture-overview.md#7-default-configuration-values)).

## 12. Integration tests
`ServiceProviderBootTest` per Laravel version; `DatabaseAvailabilityTest` (connect to each engine and version).

## 13. Failure tests
A fixture class in `tests/Fixtures/LayerViolation` that imports `Illuminate\` into a Domain namespace must make deptrac and LayerTest fail (run as a meta-test that invokes deptrac on a fixture config).

## 14. Security considerations
`composer audit` in CI from day one. Pin GitHub Actions by SHA. No secrets in the repository.

## 15. Dependencies on other phases
None. It blocks everything.

## 16. Deliverables
A green CI on the full matrix with an empty `src/`. Verified version constraints recorded in the docs.

## 17. Acceptance criteria
- CI is green on every matrix cell.
- Composer resolution succeeds for each Laravel major on PHP 8.3 and the highest supported PHP.
- The custom rules and deptrac demonstrably fail on violation fixtures.

## 18. Definition of Done
Acceptance criteria are met. The docs are updated with verified versions. The phase report is written. Approval is requested.

## 19. Known risks
- Larastan or Testbench constraints may not support every Laravel and PHP combination. Resolve this by narrowing the matrix and record an ACR if any frozen version becomes untestable.
- deptrac's PHP 8.3 support must be checked. The alternative is `phpat/phpat`.

## 20. AI-agent execution instructions
Read [agent-handoff](agent-handoff.md), [technology-decisions](../architecture/technology-decisions.md) and [dependency-rules](../architecture/dependency-rules.md). Do not write any class beyond the provider skeleton. Do not "prepare" later phases by adding contracts. If a version constraint fails to resolve, stop and report. Do not lower the PHP floor or drop a Laravel version on your own.
