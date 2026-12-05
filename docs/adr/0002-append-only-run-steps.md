# ADR-0002: Append-only run steps, not event sourcing

- **Status:** accepted
- **Date:** 2026-08-05

## Context
Every run must be fully inspectable. Event sourcing gives that by construction but costs replay
determinism, projections and conceptual weight (ADR-0001).

## Decision
Adopt the append-only half of event sourcing and reject the projection half. `pandora_run_steps` is
immutable and ordered: rows are inserted, never updated or deleted (outside retention pruning). Run
state is a column on `pandora_runs`, maintained transactionally — not derived by replay.

## Alternatives considered
- Mutable step rows updated in place. Rejected: destroys the audit trail and makes concurrent writes
  ambiguous.
- Full event sourcing. Rejected in ADR-0001.

## Consequences
- The step list *is* the trace; nothing can quietly rewrite history.
- Immutability is enforced by a model trait that throws on update, plus an architecture test — not by
  convention.
- Some duplication between step payloads and current run state. Accepted deliberately: it is what
  makes each readable on its own.

## Amendment — 2026-12-05 (v1 readiness): what shipped

The decision stands. Two statements above describe more than was built, and are corrected here
rather than left to overstate the guarantee.

- **There is no retention pruner.** The Decision's "outside retention pruning" and the old
  `pandora.retention.*` configuration keys describe a component that was never written: nothing
  in `src/` read those keys and nothing calls `markForPruning()`. Run steps, audit logs and usage
  records are kept until an operator deletes them, and `pandora:flush` — a manual, whole-table
  (or whole-tenant) delete issued as a query, not through the models — is the only deletion path
  the package ships. The dead `retention` keys were removed from `config/pandora.php` on this
  date. A pruner, if one is built, needs its own decision about what an audit floor means.
- **Immutability is a model-level guarantee, not a database one.** The `Immutable` trait
  (`src/Support/Concerns/Immutable.php`, used by `RunStep`, `AuditLog` and `UsageRecord`) throws on
  an Eloquent `updating` or `deleting` event. A query-builder `update()` or `delete()` fires no
  model event and is not stopped; neither is direct SQL. Package code writes these tables only
  through the models (and `pandora:flush`), so the guarantee holds for Pandora itself and for host
  code that uses the models; it is not a defence against code that bypasses them. The test is
  `tests/Unit/RunStepImmutabilityTest.php`, a unit test of the trait — there is no architecture
  test for this, as the Consequences claimed.
