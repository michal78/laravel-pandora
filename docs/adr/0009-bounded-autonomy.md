# ADR-0009: Autonomy is explicit, leashed and always attributable

- **Status:** accepted
- **Date:** 2026-08-05

## Context
Proactive behaviour — a daemon heartbeat that wakes, reads a checklist and acts without a prompt — is
a genuinely valuable capability of the reference products. It is also the single most dangerous thing
to install into a multi-user business application.

## Decision
Reproduce the capability, remove the ambiguity. Autonomy is modelled as: heartbeat automations, event
subscriptions, conditional automations, goal queues, pending observations and agent-proposed follow-up
work — each an inspectable database record. Every agent has an autonomy level: `observe_only`,
`suggest`, `act_with_approval`, `act_within_policy`. Every autonomous run records its trigger, its
policy decision and its budget. An agent can never schedule itself to wake without a configured,
bounded limit.

## Alternatives considered
- A free-running heartbeat that lets the agent decide when to act. Rejected: unattributable actions
  and unbounded cost in an application serving real customers.
- No proactive capability. Rejected: it is a real capability users want, and refusing it entirely is
  a worse answer than bounding it.

## Consequences
- Every autonomous action is attributable to a trigger and a policy decision, after the fact.
- Runaway cost is structurally impossible: autonomy consumes a budget, and exhausting it disables the
  automation and notifies an admin.
- Slightly more configuration than a checklist file. That is the trade we are making on purpose.

## Amendment — 2026-12-05 (v1 readiness): what is bounded, and what is not

The decision stands: autonomy is explicit, inspectable and clamped to a level. Three statements
above are stronger than what shipped, and an operator relying on them would be wrong.

- **A budget bounds an automation only if it has one.** `autonomy_budget_runs` is nullable, and
  `AutonomyBudget::assert()` treats null (or anything below 1) as *unlimited*. Automations created
  in the control center and observations promoted into automations start with
  `pandora.automation.autonomy.default_budget_runs` (24 per day), but the automation editor saves a
  blank budget as null, and a row created in host code without one has none. Event bindings
  registered in code with `Pandora::on()` have no budget at all — they are clamped by autonomy
  level, not counted. "Runaway cost is structurally impossible" is therefore true only of
  automations that carry a budget; for the rest, the bound is the run-level limits on the agent
  (iterations, tool calls, duration, token and cost budgets) and the spend budgets in
  `pandora.budgets`, which cap each run and each scope but not how often an automation wakes.
- **What the agent itself cannot do is unchanged.** An agent cannot schedule itself: the
  `propose_follow_up` tool records an observation, and only a human promoting it creates an
  automation — disabled, at `observe_only`, with the default budget. The leash on the *agent* holds;
  the leash on what an *operator* configures is the operator's.
- **"Notifies an admin" requires configuration.** Exhausting a budget (or the retry policy) disables
  the automation and writes an audit entry (`automation.budget_exhausted` or
  `automation.failure_limit_reached`). A notification is sent only if
  `pandora.automation.autonomy.notify` names a recipient, and it is empty by default.
- **What a run records.** An autonomous run records its trigger (`trigger_type`, `trigger_id`), its
  `automation_id`, and the `autonomy_level` it was clamped to; each tool decision, with the layer
  that made it, is a run step. The budget is not recorded on the run — it is on the automation, and
  the occurrence rows in `pandora_automation_runs` are what it is counted against. Until
  2026-12-05 `autonomy_level` and `automation_id` were written *after* dispatch, so a run on the
  `sync` queue driver (or `pandora:automation:run --sync`, or a `Pandora::on()` binding) executed
  its whole tool loop unclamped. They are now written by the insert that creates the run
  (`Security/SynchronousAutomationAutonomyTest`).
