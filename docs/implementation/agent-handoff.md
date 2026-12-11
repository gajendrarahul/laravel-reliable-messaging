# Agent Handoff: How to Implement Laravel Reliable Messaging

This document is written for an AI coding agent (or a new engineer) assigned to a phase. Follow it literally.

## 1. Before you write any code

1. Read, in order:
   1. [docs/README.md](../README.md): the map and the precedence rules.
   2. [architecture-overview](../architecture/architecture-overview.md): frozen decisions, glossary, canonical statuses, default configuration. **Memorize the status vocabularies and defaults.**
   3. [master-roadmap](master-roadmap.md): where your phase sits and what it depends on.
   4. **Your phase file** (`phase-XX-*.md`), all 20 sections.
   5. Every document your phase file links to.
   6. [open-decisions](../architecture/open-decisions.md) and [consistency-review](../architecture/consistency-review.md): known open questions and resolutions.
2. Identify your assigned phase from the user's instruction. If it is ambiguous, ask. Never infer that you should "also do" the next phase.

## 2. Establish what is already done

1. `git log --oneline` and `git status`. Read `docs/implementation/reports/` for completed phase reports.
2. Run the full test suite (`composer ci`) **before** changing anything. If it is red, stop and report. Do not build on a broken base.
3. Check that the prerequisites in your phase file are complete (their reports exist and are approved).

## 3. Implement only your scope

- Section 2 (Scope) of your phase is the whole job. Section 3 (Non-scope) is forbidden even if it looks small.
- Do not create contracts, classes or config keys that belong to later phases. Use the seams your phase file names (for example the P2 `DeliveryPlanner` seam).
- Follow [dependency-rules](../architecture/dependency-rules.md). deptrac and PHPStan will fail you otherwise.
- SQL lives only in `src/Infrastructure/Database`. Use the dialect classes. Implement the SQL **as written** in [postgresql-strategy](../database/postgresql-strategy.md) and [mysql-strategy](../database/mysql-strategy.md).
- Every database-touching test runs on **both** engines.
- No Eloquent models inside the package.
- No new production Composer dependencies without an ADR approved by the user.

## 4. When the documentation is wrong or silent

1. **Contradiction between documents:** apply the precedence rules in docs/README.md, then record the issue in [consistency-review](../architecture/consistency-review.md) under "Implementation-time findings" with the proposed fix. If the precedence rules do not settle it, stop and ask.
2. **Gap (the docs are silent):** choose the option most consistent with the frozen decisions and the guarantees, record it as a new `OD-xx` in [open-decisions](../architecture/open-decisions.md) marked "decided by implementer, pending review", and mention it in your report.
3. **A frozen decision appears infeasible:** stop. Write an ACR in open-decisions and wait.

Never silently diverge.

## 5. Required checks before reporting

```
composer ci            # = pint --test, phpstan (level 9), deptrac, phpunit (all suites for your phase, both engines)
```
Plus the phase's acceptance criteria (section 17), each with evidence (test names, command output).

## 6. Report format

Create `docs/implementation/reports/phase-XX-report.md`:

```
# Phase XX Report
## Completed functionality
## Files created / modified          (paths, one line each)
## Database changes                  (none | migration names)
## Tests executed and results        (command + summary counts per engine; failures listed verbatim)
## Acceptance criteria               (each criterion → evidence)
## Deviations and decisions          (links to consistency-review / open-decisions entries)
## Known issues and risks
## Remaining work for later phases
## Ready for review: yes/no
```
Then **stop and wait for explicit approval** before starting another phase. Do not commit, push or tag unless the user asks you to.

## 7. Phase-specific traps (read the entry for your phase)

| Phase | Trap |
|---|---|
| P0 | Do not lower the PHP floor or drop a Laravel version because a tool resists. Report it instead. |
| P1 | The PostgreSQL partial unique index predicate must exactly match the `ON CONFLICT` target used in P2. |
| P2 | Never catch a unique violation on PostgreSQL inside the host transaction. Use `ON CONFLICT`. |
| P3 | Plan before inserting the message. Keep to one message INSERT with the final status. |
| P4 | Never increment `attempt_count` in the claim. Never perform I/O inside a transaction. |
| P5 | Do not follow redirects. Do not disable TLS verification in tests. Use the test CA. |
| P6 | Replay never deletes or renumbers attempts. |
| P7 | Write the attack test first. The interim guard must be deleted. |
| P8 | Return 202 only after commit. Never read the body for tenant resolution. |
| P9 | A healthy endpoint must produce zero breaker writes. Deferral never consumes attempts. |
| P10 | No high-cardinality labels. Events only after commit. |
| P11 | Never invent benchmark numbers. |
| P12 | Never publish without approval. |
