# Mutation testing baseline

Mutation testing (Infection) covers `src/Domain` only ([testing-strategy](testing-strategy.md)). The target of the plan
is a covered-code MSI of at least 75%.

**Infection is not installed since 2026-12-16** ([OD-24](../architecture/open-decisions.md)). It was the only thing that
brought in `colinodell/json5`, which has an advisory with no fix (PKSA-s9y9-sdrj-61sj, low severity), so
`composer audit` failed. The nightly `mutation` job and `composer mutation` went with it. The numbers below are the last
ones measured and do not move until it is back.

To restore it, once a fixed `colinodell/json5` is released: `composer require --dev "infection/infection:^0.35"`, then
put back `config.allow-plugins."infection/extension-installer"`, the `mutation` script in `composer.json` and the job in
`.github/workflows/ci.yml` (both are in the history). `infection.json5` is still here.

| | Value |
|---|---|
| Date | 2026-12-15 |
| Scope | `src/Domain` |
| Tests it runs | the `Unit` and `Security` suites (`infection.json5`): the suites that need no database |
| Mutants | 1,383 |
| Killed by tests | 1,205 |
| Escaped | 178 |
| Not covered | 0 |
| Covered-code MSI | **87%** (the first run, with `Unit` only, was 77% on 1,073 mutants) |
| PHP, Laravel | 8.3.37, 13.46.0 (the stable dependencies, in a Docker copy) |

The run needs a coverage driver. The development machine has none (no pcov, Xdebug or phpdbg), and the repository's
`vendor` directory is installed for PHP 8.6, so the run was made in a copy of the repository inside the
`lrm-php:8.3-pcov` image (`composer update`, then `vendor/bin/infection --threads=4`). `composer mutation` did the
same on a machine that has a driver.

The first run was 77%. Most of the survivors were not gaps in the domain's tests: `Security` was not in the suites
Infection ran, so the tests of the IP policy, URL policy, signing and redaction rules were not counted. With those in
the run it was 82%. The rest was closed with tests for what was really unspecified:

- `tests/Security/IpRangeMaskTest.php`: the network each prefix length leaves (all 33 IPv4 lengths and an IPv6 one that
  stops inside a byte), the edges of a range, and the reasons a bad range is refused.
- `tests/Unit/CircuitTransitionsBoundariesTest.php`: the instant a probe counts as lost, rounding of a wait, which
  transitions write, which timestamp wins, and the cooldown.
- `tests/Unit/EndpointPolicyBoundariesTest.php`: the last value each limit accepts and the first it refuses, and the
  defaults of `HealthThresholds`.

## What is left (178)

The survivors are mostly of these kinds, and none was judged worth a test of its own:

- error-message text built by concatenation, where the test checks the message's field and cause but not every word;
- one-off arithmetic on defaults of value objects (`SourceDefinition`, `RecordOptions`, `HealthStatus`);
- casts that strict types make equivalent (`(string) inet_pton(...)`), and `max(0, ...)` guards that cannot be reached;
- `Redactor` truncation edges and the partial-secret scan (20 survivors), the largest group that may deserve tests.

The list is in `build/infection.log` after a run. A release candidate that lowers the MSI by more than 2 points
should explain why.
