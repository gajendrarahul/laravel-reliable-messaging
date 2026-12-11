# P11: Testing, Performance and Production Hardening

## 1. Objective
Prove the guarantees under hostile conditions, establish reproducible performance baselines, and remove the weaknesses found. Nothing new is added to the product surface.

## 2. Scope
The long concurrency suite (nightly), the full failure-injection catalog FI-1…FI-11, the chaos run (S2) on both engines, the deadlock soak (C7), mutation testing (Infection on `src/Domain`, threshold 75% MSI), the benchmark harness B1–B12 and the first baselines on the documented reference environment, the failpoint overhead check, `EXPLAIN` regression snapshots, a review of every runbook procedure executed against a staging-like setup, a dependency audit, and an update of the [compatibility-matrix](../release/compatibility-matrix.md) with the actually tested versions.

## 3. Explicit non-scope
New features. Optimizations that change semantics.

## 4. Prerequisites
P10.

## 5. Architectural decisions applied
All of them. This phase verifies them.

## 6. Required components
`benchmarks/` harness, chaos scripts, Toxiproxy setup, results storage.

## 7. Required contracts
None new.

## 8. Database changes
Only if benchmarks justify an index change. That requires an update to [indexes-and-constraints](../database/indexes-and-constraints.md), a new migration (following the online-change rules) and user approval.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `benchmarks/*` | Scenario scripts, environment capture |
| `benchmarks/results/*` | Committed raw results |
| `tests/Failure/*`, `tests/Concurrency/Long*` | Suites |
| `scripts/chaos.sh` | Chaos driver |

## 10. Implementation tasks
1. Build the benchmark harness and environment capture. Run the baselines and commit the raw results. **Do not summarize numbers that were not produced by the harness.**
2. Implement the remaining failure-injection scenarios and the chaos run. Fix every defect found (each fix with a regression test).
3. Run mutation testing and raise test quality until the threshold is met.
4. Execute each runbook procedure and record the evidence.
5. Profile worker memory over 1M deliveries (S16).
6. Review all open decisions and escalate the unresolved ones.

## 11. Unit tests
Mutation-driven additions.

## 12. Integration tests
Re-run the full matrix (Laravel 12 and 13, per ACR-001).

## 13. Failure tests
FI-1…FI-11, the chaos run, the deadlock soak.

## 14. Security considerations
Run the full security suite, `composer audit`, and the threat-model review. Optionally run an external review.

## 15. Dependencies on other phases
P10. It blocks P12.

## 16. Deliverables
Baselines, suite results, a hardening report with the defects found and fixed.

## 17. Acceptance criteria
Success criteria S1–S19 are met or explicitly waived by the user in writing.

## 18. Definition of Done
Report with evidence links. Approval.

## 19. Known risks
Chaos tests are expensive in CI. Run them nightly and before releases, not on every PR.

## 20. AI-agent execution instructions
You may fix bugs, but you may not change documented semantics. If a test reveals that a documented guarantee cannot hold, stop and raise an ACR. Never record invented benchmark figures. If the harness could not run, say so.
